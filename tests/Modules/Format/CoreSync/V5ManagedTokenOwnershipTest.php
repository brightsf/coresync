<?php

declare(strict_types=1);

namespace Tests\Modules\Format\CoreSync;

use Okay\Core\Languages;
use Okay\Modules\Format\CoreSync\Core\Apply\Applier;
use Okay\Modules\Format\CoreSync\Core\Apply\ApplyStats;
use Okay\Modules\Format\CoreSync\Core\Apply\FeatureValueIdentity;
use Okay\Modules\Format\CoreSync\Core\Apply\FeatureValueTranslit;
use Okay\Modules\Format\CoreSync\Core\Apply\MapGateway;
use Okay\Modules\Format\CoreSync\Core\Contract;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use Tests\Modules\Format\CoreSync\Support\FeaturesEntityStub;
use Tests\Modules\Format\CoreSync\Support\LocalizedFeatureValuesStub;
use Tests\Modules\Format\CoreSync\Support\MapEntityStub;

require_once __DIR__ . '/Support/ApplierStubs.php';
require_once __DIR__ . '/Support/LocalizedFeatureValuesStub.php';

/**
 * An existing managed value keeps its URL token. A source option with a smaller ID and another
 * text gets the collision suffix instead; when two existing values share a token, the one with
 * more product links keeps it, ties go to the smaller local ID.
 */
final class V5ManagedTokenOwnershipTest extends TestCase
{
    private const FEATURE = 7;

    public function testUnusedOlderSourceOptionDoesNotTakeTheTokenOfALiveValue(): void
    {
        self::assertSame('optima', FeatureValueTranslit::fromValue('Оптима'));
        [$applier, $map, $fv] = $this->environment();
        $fv->seed(500, self::FEATURE, 'optima', ['ru' => 'Optima', 'uk' => 'Optima']);
        $fv->productValues[] = ['product_id' => 101, 'value_id' => 500];
        $map->recordCreate(Contract::ENTITY_FEATURE_VALUE, '58:10', 500, 'old');
        $line = $this->line(['2' => 'Оптима', '10' => 'Optima']);

        $tokens = $this->tokens($applier, $line);
        self::assertSame('optima', $tokens['58:10']);
        self::assertSame(FeatureValueIdentity::collisionToken('Оптима', 'optima'), $tokens['58:2']);

        // Only the live option is selected: the full feature pass keeps its row and URL.
        $this->apply($applier, $line, ['58:10' => true]);
        self::assertSame(500, $map->localId(Contract::ENTITY_FEATURE_VALUE, '58:10'));
        self::assertSame('optima', $fv->rows[500]['translit']);
        self::assertSame([], $fv->addCalls);
    }

    /** @dataProvider liveCollisions */
    public function testRealCollisionKeepsTheTokenForTheValueWithMoreLinks(int $cyrillicLinks, int $latinLinks, string $winner): void
    {
        [$applier, $map, $fv] = $this->environment();
        $fv->seed(600, self::FEATURE, 'afina', ['ru' => 'Афина', 'uk' => 'Афина']);
        $fv->seed(700, self::FEATURE, 'afina', ['ru' => 'AFINA', 'uk' => 'AFINA']);
        foreach ([600 => $cyrillicLinks, 700 => $latinLinks] as $id => $links) {
            for ($i = 0; $i < $links; $i++) {
                $fv->productValues[] = ['product_id' => $id + $i, 'value_id' => $id];
            }
        }
        $map->recordCreate(Contract::ENTITY_FEATURE_VALUE, '58:2', 600, 'old');
        $map->recordCreate(Contract::ENTITY_FEATURE_VALUE, '58:10', 700, 'old');

        $tokens = $this->tokens($applier, $this->line(['2' => 'Афина', '10' => 'AFINA']));
        $loser = $winner === '58:2' ? '58:10' : '58:2';
        self::assertSame('afina', $tokens[$winner]);
        self::assertSame(FeatureValueIdentity::collisionToken($winner === '58:2' ? 'AFINA' : 'Афина', 'afina'), $tokens[$loser]);
        self::assertSame([[600, 700]], $fv->countCalls);
    }

    public function liveCollisions(): array
    {
        return [
            'latin has more links' => [2, 3, '58:10'],
            'cyrillic has more links' => [3, 2, '58:2'],
            'only cyrillic is linked' => [1, 0, '58:2'],
            'tie goes to the smaller local id' => [2, 2, '58:2'],
            'unlinked tie goes to the smaller local id' => [0, 0, '58:2'],
        ];
    }

    public function testNewValuesKeepTheOlderSourceRule(): void
    {
        [$applier, , $fv] = $this->environment();
        $tokens = $this->tokens($applier, $this->line(['2' => 'Оптима', '10' => 'Optima']));
        self::assertSame('optima', $tokens['58:2']);
        self::assertSame(FeatureValueIdentity::collisionToken('Optima', 'optima'), $tokens['58:10']);
        self::assertSame([], $fv->countCalls);
    }

    public function testUncontestedManagedTokensDoNotCountLinks(): void
    {
        [$applier, $map, $fv] = $this->environment();
        $fv->seed(500, self::FEATURE, 'optima', ['ru' => 'Optima', 'uk' => 'Optima']);
        $map->recordCreate(Contract::ENTITY_FEATURE_VALUE, '58:10', 500, 'old');
        $tokens = $this->tokens($applier, $this->line(['2' => 'Оптима', '10' => 'Optima']));
        self::assertSame('optima', $tokens['58:10']);
        self::assertSame([], $fv->countCalls);
    }

    private function tokens(Applier $applier, array $line): array
    {
        $this->set($applier, 'v5Features', ['58' => $line]);
        $method = new ReflectionMethod(Applier::class, 'prepareV5OptionTokens');
        $method->setAccessible(true);
        $method->invoke($applier);
        $tokens = new ReflectionProperty(Applier::class, 'v5OptionTokens');
        $tokens->setAccessible(true);

        return $tokens->getValue($applier);
    }

    private function apply(Applier $applier, array $line, array $required): void
    {
        $this->set($applier, 'v5Features', ['58' => $line]);
        $this->set($applier, 'v5RequiredOptionKeys', $required);
        $preflight = new ReflectionMethod(Applier::class, 'preflightV5Ownership');
        $preflight->setAccessible(true);
        $preflight->invoke($applier);
        $method = new ReflectionMethod(Applier::class, 'applyFeatureV5Line');
        $method->setAccessible(true);
        $stats = new ApplyStats();
        $method->invoke($applier, $line, $stats);
        self::assertSame(0, $stats->errors);
    }

    private function environment(): array
    {
        $state = (object) ['lang' => 1];
        $languages = $this->createMock(Languages::class);
        $languages->method('getLangId')->willReturnCallback(static function () use ($state): int {
            return $state->lang;
        });
        $languages->method('setLangId')->willReturnCallback(static function ($id) use ($state): void {
            $state->lang = (int) $id;
        });
        $features = new FeaturesEntityStub();
        $features->rows[self::FEATURE] = ['id' => self::FEATURE, 'name' => 'Серия', 'url' => 'seriya',
            'external_id' => '58', 'in_filter' => 1, 'visible' => 1];
        $fv = new LocalizedFeatureValuesStub(static function () use ($state): int {
            return $state->lang;
        });
        $map = new MapGateway(new MapEntityStub());
        $map->recordCreate(Contract::ENTITY_FEATURE, '58', self::FEATURE, 'feature-hash');
        $applier = (new ReflectionClass(Applier::class))->newInstanceWithoutConstructor();
        foreach (['map' => $map, 'languages' => $languages, 'featuresEntity' => $features,
            'featuresValuesEntity' => $fv, 'v5LinkLanguageIds' => ['ru' => 1, 'uk' => 2],
            'schemaMajor' => 5, 'manifestLanguage' => 'ru', 'productContentLanguageIds' => ['ru' => 1, 'uk' => 2],
        ] as $key => $value) {
            $this->set($applier, $key, $value);
        }

        return [$applier, $map, $fv];
    }

    private function set(Applier $applier, string $key, $value): void
    {
        $property = new ReflectionProperty(Applier::class, $key);
        $property->setAccessible(true);
        $property->setValue($applier, $value);
    }

    /** @param array<string, string> $options source option ID => Russian base value */
    private function line(array $options): array
    {
        $records = [];
        foreach ($options as $id => $value) {
            $records[] = ['external_id' => (string) $id, 'value' => $value,
                'translations' => [['language' => 'ru', 'value' => $value], ['language' => 'uk', 'value' => $value]]];
        }

        return ['external_id' => '58', 'hash' => 'feature-hash', 'data' => [
            'name' => 'Серия', 'type' => 'list', 'unit' => null, 'filterable' => true,
            'translations' => [['language' => 'ru', 'name' => 'Серия'], ['language' => 'uk', 'name' => 'Серія']],
            'option_records' => $records,
        ]];
    }
}
