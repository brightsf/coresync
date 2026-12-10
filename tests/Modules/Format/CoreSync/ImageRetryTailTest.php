<?php

namespace Tests\Modules\Format\CoreSync;

use Okay\Modules\Format\CoreSync\Core\Apply\ApplyStats;
use Okay\Modules\Format\CoreSync\Core\Contract;
use PHPUnit\Framework\TestCase;
use Tests\Modules\Format\CoreSync\Support\BuildsApplierEnv;
use Tests\Modules\Format\CoreSync\Support\FakeCategoryImageDownloader;

require_once __DIR__ . '/Support/BuildsApplierEnv.php';

/**
 * Кап попыток на пути ТИКА (D-CORESYNC-FAILED-TAIL-NOT-RETRIED, половина 2).
 *
 * Тик (applyPendingImages) переигрывает failed-строку, пока attempts < Contract::IMAGE_TICK_RETRY_MAX_ATTEMPTS,
 * и НЕ трогает исчерпанную вовсе: не качает, не считает попыткой, не пишет строку — иначе мёртвая
 * ссылка донора (404) переигрывается каждым тиком крона вечно. С 1.11.2 кап действует и на полном
 * проходе (иначе 603 мёртвые картинки качались заново каждым обменом), но полный проход
 * переигрывает исчерпанные строки (с наименьшим attempts вперёд), пока неудач не больше
 * Contract::IMAGE_FULL_PASS_EXHAUSTED_REPLAY_BUDGET (успех бюджет не тратит): так хвост самовосстанавливается после временного сбоя хоста, не тормозя обмен.
 */
class ImageRetryTailTest extends TestCase
{
    use BuildsApplierEnv;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initStaging();
    }

    protected function tearDown(): void
    {
        $this->cleanupStaging();
        parent::tearDown();
    }

    /** B1. Тик: исчерпанная товарная строка не трогается байт-в-байт, retryable рядом — качается. */
    public function testTickSkipsExhaustedProductImageAndStillRetriesTheOneUnderTheCap(): void
    {
        $env = $this->buildEnv();
        $env->prod->rows[1] = ['id' => 1, 'visible' => 1, 'main_image_id' => null];
        $env->prod->rows[2] = ['id' => 2, 'visible' => 1, 'main_image_id' => null];
        $exhaustedId = (int) $env->csimg->add($this->durableRow(
            '1',
            1,
            'https://cdn/exhausted.jpg',
            Contract::IMAGE_TICK_RETRY_MAX_ATTEMPTS
        ));
        $retryableId = (int) $env->csimg->add($this->durableRow(
            '2',
            2,
            'https://cdn/retryable.jpg',
            Contract::IMAGE_TICK_RETRY_MAX_ATTEMPTS - 1
        ));
        $exhaustedBefore = $env->csimg->rows[$exhaustedId];

        $stats = new ApplyStats();
        $status = $env->applier->applyPendingImages(static function (): bool {
            return false;
        }, $stats);

        self::assertSame(Contract::STATUS_APPLIED, $status);
        self::assertSame(
            ['https://cdn/retryable.jpg'],
            $env->downloader->requested,
            'исчерпанная строка тиком не скачивается, retryable рядом — скачивается'
        );
        self::assertSame(
            $exhaustedBefore,
            $env->csimg->rows[$exhaustedId],
            'исчерпанная строка не изменена: ни attempts, ни state, ни error_code'
        );
        self::assertSame(0, $stats->imagesFailed, 'исчерпанная строка не считается неудачной попыткой');
        self::assertSame(1, $stats->imagesDownloaded);
        self::assertSame(Contract::IMAGE_STATE_DONE, $env->csimg->rows[$retryableId]['state']);
        self::assertSame(
            Contract::IMAGE_TICK_RETRY_MAX_ATTEMPTS,
            (int) $env->csimg->rows[$retryableId]['attempts'],
            'удачный ретрай под капом считает свою попытку'
        );
    }

    /** B2. То же для КАТЕГОРИЙНОЙ очереди (schema major 2, своя выборка pending+failed). */
    public function testTickSkipsExhaustedCategoryImageAndStillRetriesTheOneUnderTheCap(): void
    {
        $categoryDownloader = new FakeCategoryImageDownloader();
        $env = $this->buildEnv(['UAH' => 7], null, null, true, $categoryDownloader);
        $exhaustedCategoryId = (int) $env->cat->add([
            'external_id' => '900',
            'url' => 'nasosy',
            'parent_id' => 0,
            'name' => 'Насосы',
        ]);
        $retryableCategoryId = (int) $env->cat->add([
            'external_id' => '901',
            'url' => 'truby',
            'parent_id' => 0,
            'name' => 'Трубы',
        ]);
        $exhaustedId = (int) $env->cscatimg->add($this->durableCategoryRow(
            '900',
            $exhaustedCategoryId,
            'https://cdn/category-exhausted.jpg',
            Contract::IMAGE_TICK_RETRY_MAX_ATTEMPTS
        ));
        $retryableId = (int) $env->cscatimg->add($this->durableCategoryRow(
            '901',
            $retryableCategoryId,
            'https://cdn/category-retryable.jpg',
            Contract::IMAGE_TICK_RETRY_MAX_ATTEMPTS - 1
        ));
        $exhaustedBefore = $env->cscatimg->rows[$exhaustedId];

        $stats = new ApplyStats();
        $status = $env->applier->applyPendingImages(static function (): bool {
            return false;
        }, $stats, 2);

        self::assertSame(Contract::STATUS_APPLIED, $status);
        self::assertCount(1, $categoryDownloader->requested, 'исчерпанная категорийная строка не скачивается');
        self::assertSame(
            'https://cdn/category-retryable.jpg',
            $categoryDownloader->requested[0]['descriptor']['url']
        );
        self::assertSame(
            $exhaustedBefore,
            $env->cscatimg->rows[$exhaustedId],
            'исчерпанная категорийная строка не изменена'
        );
        self::assertSame(1, $stats->categoryImagesPending, 'исчерпанная строка не попадает в attempted');
        self::assertSame(0, $stats->categoryImagesFailed);
        self::assertSame(Contract::IMAGE_STATE_DONE, $env->cscatimg->rows[$retryableId]['state']);
    }

    /**
     * B3. Полный проход соблюдает кап: исчерпанная строка сверх бюджета не качается, не считается
     * попыткой, не пишется; пропуск виден счётчиком, а coarse-маркер товара и main_image от пропуска
     * не меняются. Исчерпанных строк на одну больше бюджета, пропускается строка с наибольшим attempts.
     */
    public function testFullApplySkipsExhaustedProductImageBeyondBudgetAndKeepsItVisible(): void
    {
        $total = Contract::IMAGE_FULL_PASS_EXHAUSTED_REPLAY_BUDGET + 1;
        $env = $this->buildEnv();
        $lines = [];
        for ($i = 1; $i <= $total; $i++) {
            $lines[] = $this->productLine((string) $i, 'p' . $i, 'h' . $i, [$this->variant('v' . $i, 'SKU-' . $i, '10.00', 1)], [
                $this->image('https://cdn/' . $i . '.jpg', 'hash' . $i, 0),
            ]);
        }
        $this->gz('products-0001.ndjson.gz', $lines);
        $this->runApply($env, $this->productsManifest());

        $env->downloader->failUrls = [];
        $n = 0;
        $skippedId = 0;
        foreach (array_keys($env->csimg->rows) as $id) {
            $env->csimg->rows[$id]['state'] = Contract::IMAGE_STATE_FAILED;
            $env->csimg->rows[$id]['attempts'] = Contract::IMAGE_TICK_RETRY_MAX_ATTEMPTS + $n;
            $env->csimg->rows[$id]['error_code'] = 'http_status';
            $env->csimg->rows[$id]['image_id'] = null;
            $env->csimg->rows[$id]['filename'] = null;
            $env->downloader->failUrls[] = $env->csimg->rows[$id]['url'];
            $skippedId = (int) $id; // последняя = наибольший attempts
            $n++;
        }
        foreach (array_keys($env->map->rows) as $mapId) {
            $env->map->rows[$mapId]['image_state'] = Contract::IMAGE_STATE_FAILED;
        }
        $skippedBefore = $env->csimg->rows[$skippedId];
        $skippedProductLocalId = (int) $skippedBefore['product_local_id'];
        $mapBefore = $env->map->rows;
        $requestsBefore = count($env->downloader->requested);
        $prodUpdatesBefore = count($env->prod->updateCalls);

        [$status, $stats] = $this->runApply($env, $this->productsManifest());

        self::assertSame(Contract::STATUS_APPLIED, $status);
        self::assertSame(
            $requestsBefore + Contract::IMAGE_FULL_PASS_EXHAUSTED_REPLAY_BUDGET,
            count($env->downloader->requested),
            'качается ровно бюджет'
        );
        self::assertNotContains($skippedBefore['url'], array_slice($env->downloader->requested, $requestsBefore));
        self::assertSame($skippedBefore, $env->csimg->rows[$skippedId], 'ни попытки, ни записи');
        self::assertSame(1, $stats->imagesExhaustedSkipped, 'пропущенная исчерпанная строка видна в отчёте');
        self::assertSame(1, $stats->toArray()['images_exhausted_skipped']);
        self::assertSame(
            Contract::IMAGE_FULL_PASS_EXHAUSTED_REPLAY_BUDGET,
            $stats->imagesFailed,
            'images_failed считает реальные неудачи, пропущенная в них не входит'
        );
        self::assertSame($mapBefore, $env->map->rows, 'coarse image_state товаров не меняется');
        foreach (array_slice($env->prod->updateCalls, $prodUpdatesBefore) as $call) {
            self::assertFalse(
                (int) $call[0] === $skippedProductLocalId && array_key_exists('main_image_id', $call[1]),
                'main_image пропущенного товара не трогается'
            );
        }
    }

    /**
     * B3b. Бюджет самовосстановления: за полный проход переигрывается не больше
     * IMAGE_FULL_PASS_EXHAUSTED_REPLAY_BUDGET исчерпанных строк, первыми с наименьшим attempts;
     * строки под капом идут как раньше и бюджет не тратят; очередь вращается (попытка растит attempts).
     */
    public function testFullApplyReplaysOnlyBudgetedExhaustedRowsLowestAttemptsFirst(): void
    {
        $budget = Contract::IMAGE_FULL_PASS_EXHAUSTED_REPLAY_BUDGET;
        $exhaustedTotal = $budget + 3;
        $env = $this->buildEnv();
        $lines = [];
        for ($i = 1; $i <= $exhaustedTotal + 1; $i++) {
            $lines[] = $this->productLine((string) $i, 'p' . $i, 'h' . $i, [$this->variant('v' . $i, 'SKU-' . $i, '10.00', 1)], [
                $this->image('https://cdn/' . $i . '.jpg', 'hash' . $i, 0),
            ]);
        }
        $this->gz('products-0001.ndjson.gz', $lines);
        $this->runApply($env, $this->productsManifest());

        $urls = [];
        $ids = array_keys($env->csimg->rows);
        $env->downloader->failUrls = [];
        // Строки 0..budget+2 исчерпаны с растущим attempts (в обратном порядке id, чтобы порядок не совпал с id);
        // последняя строка под капом.
        foreach ($ids as $n => $id) {
            $urls[$id] = $env->csimg->rows[$id]['url'];
            $env->csimg->rows[$id]['state'] = Contract::IMAGE_STATE_FAILED;
            $env->csimg->rows[$id]['error_code'] = 'http_status';
            $env->csimg->rows[$id]['attempts'] = $n < $exhaustedTotal
                ? Contract::IMAGE_TICK_RETRY_MAX_ATTEMPTS + ($exhaustedTotal - $n)
                : Contract::IMAGE_TICK_RETRY_MAX_ATTEMPTS - 1;
        }
        $env->downloader->failUrls = array_values($urls);
        $underCapId = $ids[$exhaustedTotal];
        $before = $env->csimg->rows;
        $expectedReplayed = $this->lowestAttemptsExhausted($env, $budget);
        $env->downloader->requested = [];

        [, $stats] = $this->runApply($env, $this->productsManifest());

        $requestedIds = [];
        foreach ($env->downloader->requested as $url) {
            $requestedIds[] = array_search($url, $urls, true);
        }
        sort($requestedIds);
        $expectedWithUnderCap = array_merge($expectedReplayed, [$underCapId]);
        sort($expectedWithUnderCap);
        self::assertSame($expectedWithUnderCap, $requestedIds, 'бюджет исчерпанных строк (наименьший attempts первыми) плюс строка под капом');
        self::assertSame(3, $stats->imagesExhaustedSkipped);
        self::assertSame($budget + 1, $stats->imagesFailed);
        foreach ($ids as $id) {
            if (in_array($id, $expectedWithUnderCap, true)) {
                self::assertSame((int) $before[$id]['attempts'] + 1, (int) $env->csimg->rows[$id]['attempts']);
            } else {
                self::assertSame($before[$id], $env->csimg->rows[$id], 'пропущенная строка не тронута');
            }
        }

        // Очередь вращается: следующий проход берёт снова строки с наименьшим attempts из текущих.
        $expectedNext = $this->lowestAttemptsExhausted($env, $budget);
        $env->downloader->requested = [];
        $this->runApply($env, $this->productsManifest());
        $nextIds = [];
        foreach ($env->downloader->requested as $url) {
            $nextIds[] = array_search($url, $urls, true);
        }
        // Строка под капом упала в прошлом проходе и сама стала исчерпанной: теперь она в общей очереди.
        sort($nextIds);
        sort($expectedNext);
        self::assertSame($expectedNext, $nextIds);
    }

    /**
     * Seeds $count products with one image each through a real full apply, then turns every row into an
     * exhausted failed row. $attempts(int $n): attempts of the n-th row (0-based).
     *
     * @return array<int, int> row id => n
     */
    private function seedExhausted(object $env, int $count, callable $attempts): array
    {
        $lines = [];
        for ($i = 1; $i <= $count; $i++) {
            $lines[] = $this->productLine((string) $i, 'p' . $i, 'h' . $i, [$this->variant('v' . $i, 'SKU-' . $i, '10.00', 1)], [
                $this->image('https://cdn/' . $i . '.jpg', 'hash' . $i, 0),
            ]);
        }
        $this->gz('products-0001.ndjson.gz', $lines);
        $this->runApply($env, $this->productsManifest());
        $ids = [];
        $n = 0;
        foreach (array_keys($env->csimg->rows) as $id) {
            $env->csimg->rows[$id]['state'] = Contract::IMAGE_STATE_FAILED;
            $env->csimg->rows[$id]['attempts'] = $attempts($n);
            $env->csimg->rows[$id]['error_code'] = 'http_status';
            $env->csimg->rows[$id]['image_id'] = null;
            $env->csimg->rows[$id]['filename'] = null;
            $ids[(int) $id] = $n++;
        }
        $env->downloader->requested = [];

        return $ids;
    }

    /** Бюджет считает НЕУДАЧИ: ожил хост, весь исчерпанный хвост (30 строк) докачан за один проход. */
    public function testSuccessfulReplaysDoNotSpendTheBudget(): void
    {
        $env = $this->buildEnv();
        $ids = $this->seedExhausted($env, 30, static function (int $n): int {
            return Contract::IMAGE_TICK_RETRY_MAX_ATTEMPTS + $n;
        });

        [, $stats] = $this->runApply($env, $this->productsManifest());

        self::assertCount(30, $env->downloader->requested);
        self::assertSame(30, $stats->imagesDownloaded);
        self::assertSame(0, $stats->imagesFailed);
        self::assertSame(0, $stats->imagesExhaustedSkipped);
        foreach (array_keys($ids) as $id) {
            self::assertSame(Contract::IMAGE_STATE_DONE, $env->csimg->rows[$id]['state']);
        }
    }

    /** Мёртвый хост: из 30 исчерпанных ровно 10 попыток, 20 пропущены и видны в отчёте. */
    public function testDeadHostStopsAfterTenFailedReplays(): void
    {
        $env = $this->buildEnv();
        $ids = $this->seedExhausted($env, 30, static function (int $n): int {
            return Contract::IMAGE_TICK_RETRY_MAX_ATTEMPTS + $n;
        });
        foreach ($env->csimg->rows as $row) {
            $env->downloader->failUrls[] = $row['url'];
        }

        [, $stats] = $this->runApply($env, $this->productsManifest());

        self::assertCount(Contract::IMAGE_FULL_PASS_EXHAUSTED_REPLAY_BUDGET, $env->downloader->requested);
        self::assertSame(10, $stats->imagesFailed);
        self::assertSame(20, $stats->imagesExhaustedSkipped);
        // ровно строки с наименьшим attempts
        $tried = [];
        foreach ($env->csimg->rows as $id => $row) {
            if ((int) $row['attempts'] > Contract::IMAGE_TICK_RETRY_MAX_ATTEMPTS + $ids[$id]) {
                $tried[] = $ids[$id];
            }
        }
        sort($tried);
        self::assertSame(range(0, 9), $tried);
    }

    /** 12 мёртвых с attempts 50 и 5 живых с attempts 5: живые идут раньше и докачаны в том же проходе. */
    public function testLiveExhaustedRowsAreNotStarvedByDeadOnes(): void
    {
        $env = $this->buildEnv();
        $ids = $this->seedExhausted($env, 17, static function (int $n): int {
            return $n < 12 ? 50 : Contract::IMAGE_TICK_RETRY_MAX_ATTEMPTS;
        });
        $liveIds = [];
        foreach ($env->csimg->rows as $id => $row) {
            if ($ids[$id] < 12) {
                $env->downloader->failUrls[] = $row['url'];
            } else {
                $liveIds[] = $id;
            }
        }

        [, $stats] = $this->runApply($env, $this->productsManifest());

        foreach ($liveIds as $id) {
            self::assertSame(Contract::IMAGE_STATE_DONE, $env->csimg->rows[$id]['state'], 'живые докачаны в этом же проходе');
        }
        self::assertSame(5, $stats->imagesDownloaded);
        self::assertSame(10, $stats->imagesFailed);
        self::assertSame(2, $stats->imagesExhaustedSkipped);
        self::assertCount(15, $env->downloader->requested);
    }

    /**
     * Приёмка 1.11.2: у товара больше 10 мёртвых исчерпанных картинок не должны вставать в очередь
     * навсегда. Внутри товара обычные строки идут первыми, исчерпанные по возрастанию attempts, а группы
     * с исчерпанными строками последними: мёртвые строки вращаются, живые и чужие товары не голодают.
     */
    public function testManyDeadImagesInOneProductDoNotStarveOthers(): void
    {
        $env = $this->buildEnv();
        $imgs = [];
        for ($i = 0; $i < 14; $i++) {
            $imgs[] = $this->image('https://cdn/a' . $i . '.jpg', str_repeat('q', $i + 1), $i);
        }
        $this->gz('products-0001.ndjson.gz', [
            $this->productLine('1', 'p1', 'h1', [$this->variant('v1', 'S1', '10.00', 1)], $imgs),
            $this->productLine('2', 'p2', 'h2', [$this->variant('v2', 'S2', '10.00', 1)], [$this->image('https://cdn/b.jpg', 'hb', 0)]),
        ]);
        $this->runApply($env, $this->productsManifest());
        foreach (array_keys($env->csimg->rows) as $id) {
            $env->csimg->rows[$id]['state'] = Contract::IMAGE_STATE_FAILED;
            $env->csimg->rows[$id]['attempts'] = strpos($env->csimg->rows[$id]['url'], '/a') !== false
                ? Contract::IMAGE_TICK_RETRY_MAX_ATTEMPTS : Contract::IMAGE_TICK_RETRY_MAX_ATTEMPTS + 1;
            $env->csimg->rows[$id]['image_id'] = null;
            $env->csimg->rows[$id]['filename'] = null;
        }
        // a0..a11 мёртвые, a12, a13 и товар 2 живые.
        $env->downloader->failUrls = array_map(static function (int $i): string {
            return 'https://cdn/a' . $i . '.jpg';
        }, range(0, 11));

        for ($pass = 1; $pass <= 5; $pass++) {
            $this->runApply($env, $this->productsManifest());
        }

        $state = [];
        $attempts = [];
        foreach ($env->csimg->rows as $row) {
            $state[basename($row['url'])] = $row['state'];
            $attempts[basename($row['url'])] = (int) $row['attempts'];
        }
        foreach (['a12.jpg', 'a13.jpg', 'b.jpg'] as $live) {
            self::assertSame(Contract::IMAGE_STATE_DONE, $state[$live], $live . ' докачана за несколько проходов');
        }
        $dead = [];
        for ($i = 0; $i < 12; $i++) {
            $dead[] = $attempts['a' . $i . '.jpg'];
        }
        self::assertLessThanOrEqual(1, max($dead) - min($dead), 'мёртвые строки вращаются, а не сидят на первых десяти');
    }

    /**
     * Позиция в галерее и main_image считаются из sort и не зависят от порядка обхода: строки
     * скачиваются в порядке "обычные, затем исчерпанные по attempts", а галерея остаётся по sort.
     */
    public function testReplayOrderDoesNotChangeGalleryPositionsOrMainImage(): void
    {
        $env = $this->buildEnv();
        $this->gz('products-0001.ndjson.gz', [
            $this->productLine('1', 'p1', 'h1', [$this->variant('v1', 'S1', '10.00', 1)], [
                $this->image('https://cdn/s0.jpg', 'h0', 0),
                $this->image('https://cdn/s1.jpg', 'h1', 1),
                $this->image('https://cdn/s2.jpg', 'h2', 2),
            ]),
        ]);
        $this->runApply($env, $this->productsManifest());
        $env->img->rows = [];
        $env->prod->rows[1] = ['id' => 1, 'visible' => 1, 'main_image_id' => null];
        $byUrl = [];
        foreach ($env->csimg->rows as $id => $row) {
            $byUrl[basename($row['url'])] = $id;
            $env->csimg->rows[$id]['image_id'] = null;
            $env->csimg->rows[$id]['filename'] = null;
            $env->csimg->rows[$id]['state'] = Contract::IMAGE_STATE_FAILED;
        }
        // s2 обычная (под капом), s1 исчерпана с 5, s0 исчерпана с 9: порядок обхода s2, s1, s0.
        $env->csimg->rows[$byUrl['s2.jpg']]['attempts'] = 0;
        $env->csimg->rows[$byUrl['s1.jpg']]['attempts'] = Contract::IMAGE_TICK_RETRY_MAX_ATTEMPTS;
        $env->csimg->rows[$byUrl['s0.jpg']]['attempts'] = Contract::IMAGE_TICK_RETRY_MAX_ATTEMPTS + 4;
        $env->downloader->requested = [];

        $this->runApply($env, $this->productsManifest());

        self::assertSame(
            ['https://cdn/s2.jpg', 'https://cdn/s1.jpg', 'https://cdn/s0.jpg'],
            $env->downloader->requested,
            'порядок обхода: обычные, затем исчерпанные по возрастанию attempts'
        );
        $positionByUrlSort = [];
        foreach ($env->csimg->rows as $row) {
            self::assertSame(Contract::IMAGE_STATE_DONE, $row['state']);
            $positionByUrlSort[(int) $row['sort']] = (int) $env->img->rows[(int) $row['image_id']]['position'];
        }
        self::assertSame([0 => 1, 1 => 2, 2 => 3], $positionByUrlSort, 'позиции галереи пишутся из sort');
        self::assertSame(
            (int) $env->csimg->rows[$byUrl['s0.jpg']]['image_id'],
            (int) $env->prod->rows[1]['main_image_id'],
            'main_image = картинка с минимальным sort'
        );
    }

    /**
     * B3c. Пути переигровки не сломаны капом: смена URL (новая строка, attempts=0), «перепринять
     * полностью» (resetStatesToPending) и сброс ошибок (resetFailedAttempts) снимают исчерпанность, и
     * полный проход качает строку.
     */
    public function testChangedUrlAndResetPathsStillReplayOnFullApply(): void
    {
        $env = $this->buildEnv();
        $this->gz('products-0001.ndjson.gz', [
            $this->productLine('1', 'phone', 'h1', [$this->variant('v1', 'SKU-A', '10.00', 1)], [
                $this->image('https://cdn/old.jpg', 'hashOld', 0),
            ]),
        ]);
        $this->runApply($env, $this->productsManifest());
        $rowId = (int) array_keys($env->csimg->rows)[0];
        $exhaust = static function () use ($env, $rowId): void {
            $env->csimg->rows[$rowId]['state'] = Contract::IMAGE_STATE_FAILED;
            $env->csimg->rows[$rowId]['attempts'] = Contract::IMAGE_TICK_RETRY_MAX_ATTEMPTS + 40;
            $env->csimg->rows[$rowId]['error_code'] = 'http_status';
        };

        // 1) смена URL: новый url_hash = новая строка с attempts=0, она качается.
        $exhaust();
        $this->gz('products-0001.ndjson.gz', [
            $this->productLine('1', 'phone', 'h2', [$this->variant('v1', 'SKU-A', '10.00', 1)], [
                $this->image('https://cdn/new.jpg', 'hashNew', 0),
            ]),
        ]);
        $env->downloader->requested = [];
        $this->runApply($env, $this->productsManifest());
        self::assertContains('https://cdn/new.jpg', $env->downloader->requested, 'смена URL переигрывает');

        // 2) reset-пути. SQL этих сбросов закреплён в ImageCountByStateTest (resetStatesToPending:
        //    state=pending, attempts=0; resetFailedAttempts: attempts=0 у failed); здесь их результат
        //    применяется к строке, и полный проход обязан её скачать.
        $newId = 0;
        foreach ($env->csimg->rows as $id => $row) {
            if ($row['url'] === 'https://cdn/new.jpg') {
                $newId = (int) $id;
            }
        }
        $resets = [
            'resetStatesToPending' => ['state' => Contract::IMAGE_STATE_PENDING, 'attempts' => 0, 'error_code' => null],
            'resetFailedAttempts' => ['attempts' => 0, 'error_code' => null],
        ];
        foreach ($resets as $reset => $patch) {
            $env->csimg->rows[$newId]['state'] = Contract::IMAGE_STATE_FAILED;
            $env->csimg->rows[$newId]['attempts'] = Contract::IMAGE_TICK_RETRY_MAX_ATTEMPTS + 40;
            $env->csimg->rows[$newId]['error_code'] = 'http_status';
            $env->csimg->rows[$newId] = array_merge($env->csimg->rows[$newId], $patch);
            $env->downloader->requested = [];
            [, $stats] = $this->runApply($env, $this->productsManifest());
            self::assertContains('https://cdn/new.jpg', $env->downloader->requested, $reset . ' переигрывает строку');
            self::assertSame(0, $stats->imagesExhaustedSkipped, $reset);
        }
    }

    /** @return list<int> id исчерпанных failed-строк с наименьшим attempts (при равенстве меньший id), не больше $limit */
    private function lowestAttemptsExhausted(object $env, int $limit): array
    {
        $rows = [];
        foreach ($env->csimg->rows as $id => $row) {
            if ($row['state'] === Contract::IMAGE_STATE_FAILED
                && (int) $row['attempts'] >= Contract::IMAGE_TICK_RETRY_MAX_ATTEMPTS) {
                $rows[] = [(int) $row['attempts'], (int) $id];
            }
        }
        sort($rows);

        return array_column(array_slice($rows, 0, $limit), 1);
    }

    /** B4. Неудача на тике считает попытку; на кап-й неудаче строка становится exhausted и следующий тик её не берёт. */
    public function testTickFailureBurnsAnAttemptAndTheCapClosesTheRowForLaterTicks(): void
    {
        $url = 'https://cdn/dead-link.jpg';
        $env = $this->buildEnv();
        $env->prod->rows[1] = ['id' => 1, 'visible' => 1, 'main_image_id' => null];
        $env->downloader->failUrls = [$url];
        $rowId = (int) $env->csimg->add($this->durableRow(
            '1',
            1,
            $url,
            Contract::IMAGE_TICK_RETRY_MAX_ATTEMPTS - 1
        ));

        $failingStats = new ApplyStats();
        $env->applier->applyPendingImages(static function (): bool {
            return false;
        }, $failingStats);

        self::assertSame([$url], $env->downloader->requested, 'последняя попытка под капом ещё делается');
        self::assertSame(1, $failingStats->imagesFailed);
        self::assertSame(
            Contract::IMAGE_TICK_RETRY_MAX_ATTEMPTS,
            (int) $env->csimg->rows[$rowId]['attempts'],
            'неудача тика сжигает попытку'
        );
        self::assertSame(Contract::IMAGE_STATE_FAILED, $env->csimg->rows[$rowId]['state']);
        $exhaustedRow = $env->csimg->rows[$rowId];

        // Донор «починился», но строка уже исчерпана: следующий тик её не трогает.
        $env->downloader->failUrls = [];
        $nextTickStats = new ApplyStats();
        $env->applier->applyPendingImages(static function (): bool {
            return false;
        }, $nextTickStats);

        self::assertSame([$url], $env->downloader->requested, 'исчерпанная строка больше не качается тиком');
        self::assertSame(0, $nextTickStats->imagesDownloaded);
        self::assertSame(0, $nextTickStats->imagesFailed);
        self::assertSame($exhaustedRow, $env->csimg->rows[$rowId]);
    }

    /**
     * E (резюм r2, находка приёмки LOW-1). Состояние тика не протекает в следующий полный apply
     * ТОГО ЖЕ инстанса Applier (SyncRunner::run() зовёт doRun(), затем drainPendingPings() на том же
     * $this->applier). Тик переигрывает 0 исчерпанных строк, полный проход обязан получить свой
     * бюджет заново: иначе самовосстановление хвоста на полном проходе молча пропало бы.
     */
    public function testTickStateDoesNotLeakIntoTheNextFullApplyOfTheSameApplierInstance(): void
    {
        $env = $this->buildEnv();
        $this->gz('products-0001.ndjson.gz', [
            $this->productLine('1', 'phone', 'h1', [$this->variant('v1', 'SKU-A', '10.00', 1)], [
                $this->image('https://cdn/a.jpg', 'hashA', 0),
            ]),
        ]);
        $this->runApply($env, $this->productsManifest());

        $rowId = (int) array_keys($env->csimg->rows)[0];
        $env->csimg->rows[$rowId]['state'] = Contract::IMAGE_STATE_FAILED;
        $env->csimg->rows[$rowId]['attempts'] = Contract::IMAGE_TICK_RETRY_MAX_ATTEMPTS + 2;
        $env->csimg->rows[$rowId]['error_code'] = 'download_failed';
        $requestsBeforeTick = count($env->downloader->requested);

        $tickStats = new ApplyStats();
        $env->applier->applyPendingImages(static function (): bool {
            return false;
        }, $tickStats);
        $afterTick = $env->csimg->rows[$rowId];

        self::assertSame($requestsBeforeTick, count($env->downloader->requested), 'тик исчерпанную строку не берёт');
        self::assertSame(0, $tickStats->imagesDownloaded);
        self::assertSame(Contract::IMAGE_STATE_FAILED, $afterTick['state']);

        [$status, $stats] = $this->runApply($env, $this->productsManifest());

        self::assertSame(Contract::STATUS_APPLIED, $status);
        self::assertSame(
            $requestsBeforeTick + 1,
            count($env->downloader->requested),
            'полный apply того же инстанса после тика переигрывает исчерпанную строку в рамках бюджета'
        );
        self::assertSame(1, $stats->imagesDownloaded);
        self::assertSame(0, $stats->imagesExhaustedSkipped);
        self::assertSame(Contract::IMAGE_STATE_DONE, $env->csimg->rows[$rowId]['state']);
        self::assertSame((int) $afterTick['attempts'] + 1, (int) $env->csimg->rows[$rowId]['attempts']);
    }

    /** @return array<string, mixed> */
    private function durableRow(string $productExternalId, int $productLocalId, string $url, int $attempts): array
    {
        return [
            'product_external_id' => $productExternalId,
            'product_local_id' => $productLocalId,
            'url' => $url,
            'url_hash' => str_pad('hash' . $productExternalId, 64, '0'),
            'sort' => 0,
            'state' => Contract::IMAGE_STATE_FAILED,
            'attempts' => $attempts,
            'filename' => null,
            'image_id' => null,
            'content_sha256' => null,
            'error_code' => 'download_failed',
        ];
    }

    /** @return array<string, mixed> */
    private function durableCategoryRow(
        string $categoryExternalId,
        int $categoryLocalId,
        string $url,
        int $attempts
    ): array {
        return [
            'category_external_id' => $categoryExternalId,
            'category_local_id' => $categoryLocalId,
            'source_instance' => 'grundfos',
            'source_id' => $categoryExternalId,
            'url' => $url,
            'sha256' => str_repeat('b', 64),
            'mime' => 'image/jpeg',
            'bytes' => 123,
            'state' => Contract::IMAGE_STATE_FAILED,
            'attempts' => $attempts,
            'filename' => null,
            'error_code' => 'download_failed',
        ];
    }
}
