<?php

namespace Tests\Modules\Format\CoreSync;

use Okay\Modules\Format\CoreSync\Core\Apply\Applier;
use Okay\Modules\Format\CoreSync\Core\Contract;
use Okay\Modules\Format\CoreSync\Core\VariantIdentifiersStore;
use PHPUnit\Framework\TestCase;
use Tests\Modules\Format\CoreSync\Support\BuildsApplierEnv;

final class VariantIdentifiersApplyTest extends TestCase
{
    use BuildsApplierEnv;

    protected function setUp(): void
    {
        $this->initStaging();
    }

    protected function tearDown(): void
    {
        $this->cleanupStaging();
    }

    public function testPriceStockKeepsMappedSkuAndMoneyHashOnIdentifierOnlyChange(): void
    {
        $env = $this->buildEnv();
        $this->stageVariant('old-content', $this->variant('123', 'PD10016708', '10.00', 3));
        $this->runApply($env, $this->productsManifest());
        $mapped = $env->map->findOne(['entity_type' => 'variant', 'external_id' => '123']);
        $localId = (int) $mapped->local_id;

        $store = $this->createMock(VariantIdentifiersStore::class);
        $store->expects($this->once())->method('reconcile')->with($localId, 'DAB-JET-102', null);
        $this->installStore($env->applier, $store);
        $env->var->updateCalls = [];
        $this->stageVariant('new-content', $this->variant('123', 'PDDAB-JET-102', '10.00', 3)
            + ['variant_sku' => 'DAB-JET-102', 'variant_code' => null]);

        [$status] = $this->runApply($env, $this->productsManifest('price_stock'));
        $this->assertSame(Contract::STATUS_APPLIED, $status);
        $this->assertSame([], $env->var->updateCalls);
        $this->assertSame('PD10016708', $env->var->rows[$localId]['sku']);
        $this->assertSame($mapped->applied_hash, $env->map->findOne([
            'entity_type' => 'variant', 'external_id' => '123',
        ])->applied_hash);
    }

    public function testFullWritesOnlyChangedSkuAndPreservesVariantIdentity(): void
    {
        $env = $this->buildEnv();
        $this->stageVariant('old-content', $this->variant('123', 'PD10016708', '10.00', 3));
        $this->runApply($env, $this->productsManifest());
        $mapped = $env->map->findOne(['entity_type' => 'variant', 'external_id' => '123']);
        $localId = (int) $mapped->local_id;

        $store = $this->createMock(VariantIdentifiersStore::class);
        $store->expects($this->once())->method('reconcile')->with($localId, 'DAB-JET-102', '10016708');
        $this->installStore($env->applier, $store);
        $env->var->updateCalls = [];
        $this->stageVariant('new-content', $this->variant('123', 'PDDAB-JET-102', '10.00', 3)
            + ['variant_sku' => 'DAB-JET-102', 'variant_code' => '10016708']);

        $this->runApply($env, $this->productsManifest());
        $this->runApply($env, $this->productsManifest());
        $this->assertSame([[$localId, ['sku' => 'PDDAB-JET-102']]], $env->var->updateCalls);
        $this->assertCount(1, $env->var->rows);
        $this->assertSame($localId, (int) $env->map->findOne([
            'entity_type' => 'variant', 'external_id' => '123',
        ])->local_id);
    }

    public function testLegacyMoneyProjectionSurvivesFullSkuChangeBeforePriceStock(): void
    {
        $env = $this->buildEnv();
        $this->stageVariant('old-content', $this->variant('123', 'PD10016708', '10.00', 3));
        $this->runApply($env, $this->productsManifest());
        $mapped = $env->map->findOne(['entity_type' => 'variant', 'external_id' => '123']);
        $localId = (int) $mapped->local_id;

        $store = $this->getMockBuilder(VariantIdentifiersStore::class)->disableOriginalConstructor()
            ->setMethods(['reconcile', 'rememberLegacyPriceStock', 'matchesLegacyPriceStock'])->getMock();
        $baseline = null;
        $store->method('rememberLegacyPriceStock')->willReturnCallback(
            static function ($id, $legacyHash, $priceStockHash) use (&$baseline): void {
                $baseline = [$id, $legacyHash, $priceStockHash];
            }
        );
        $store->method('matchesLegacyPriceStock')->willReturnCallback(
            static function ($id, $legacyHash, $priceStockHash) use (&$baseline): bool {
                return $baseline === [$id, $legacyHash, $priceStockHash];
            }
        );
        $this->installStore($env->applier, $store);
        $variant = $this->variant('123', 'DAB-JET-102', '10.00', 3)
            + ['variant_sku' => 'DAB-JET-102', 'variant_code' => 'PD10016708'];
        $this->stageVariant('new-full', $variant);
        $this->runApply($env, $this->productsManifest());

        $env->var->rows[$localId]['price'] = '12.00';
        $env->var->updateCalls = [];
        $this->stageVariant('new-price-stock', $variant);
        $this->runApply($env, $this->productsManifest('price_stock'));
        $this->assertSame([], $env->var->updateCalls);
        $this->assertSame($mapped->applied_hash, $env->map->findOne([
            'entity_type' => 'variant', 'external_id' => '123',
        ])->applied_hash);

        $variant['price']['amount'] = '11.00';
        $this->stageVariant('new-price', $variant);
        $this->runApply($env, $this->productsManifest('price_stock'));
        $this->assertSame([[$localId, ['price' => '11.00']]], $env->var->updateCalls);
    }

    private function stageVariant(string $contentHash, array $variant): void
    {
        $this->gz('products-0001.ndjson.gz', [
            $this->productLine('1', 'p1', $contentHash, [$variant]),
        ]);
    }

    private function installStore(Applier $applier, VariantIdentifiersStore $store): void
    {
        $property = new \ReflectionProperty(Applier::class, 'variantIdentifiersStore');
        $property->setAccessible(true);
        $property->setValue($applier, $store);
    }
}
