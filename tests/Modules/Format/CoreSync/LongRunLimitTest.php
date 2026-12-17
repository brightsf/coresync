<?php

namespace Tests\Modules\Format\CoreSync;

use Okay\Core\Config;
use Okay\Core\EntityFactory;
use Okay\Core\Settings;
use Okay\Modules\Format\CoreSync\Core\Apply\Applier;
use Okay\Modules\Format\CoreSync\Core\Contract;
use Okay\Modules\Format\CoreSync\Core\ExchangeRetentionEvidence;
use Okay\Modules\Format\CoreSync\Core\ExchangeRetentionManager;
use Okay\Modules\Format\CoreSync\Core\LockHelper;
use Okay\Modules\Format\CoreSync\Core\ManifestValidator;
use Okay\Modules\Format\CoreSync\Core\ReportClient;
use Okay\Modules\Format\CoreSync\Core\SnapshotDownloader;
use Okay\Modules\Format\CoreSync\Core\SnapshotHttpClient;
use Okay\Modules\Format\CoreSync\Core\SyncRunner;
use Okay\Modules\Format\CoreSync\Core\SyncSchedule;
use Okay\Modules\Format\CoreSync\Entities\CoreSyncCategoryImagesEntity;
use Okay\Modules\Format\CoreSync\Entities\CoreSyncImagesEntity;
use Okay\Modules\Format\CoreSync\Entities\CoreSyncJobFilesEntity;
use Okay\Modules\Format\CoreSync\Entities\CoreSyncJobsEntity;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;
use Tests\Modules\Format\CoreSync\Support\JobFilesEntityStub;
use Tests\Modules\Format\CoreSync\Support\JobsEntityStub;

require_once __DIR__ . '/Support/JobsEntityStub.php';
require_once __DIR__ . '/Support/JobFilesEntityStub.php';

/**
 * Длинный живой прогон не обрывается и не признаётся зависшим, погибший по-прежнему подхватывается
 * (ewo-ua.com, 17.12.2026: проход 30-35 минут, до 4 проходов в одном запуске, предел планировщика
 * час; второй проход убивался, уборка пакетов не выполнялась).
 */
final class LongRunLimitTest extends TestCase
{
    /** Самый длинный проход, который наблюдали на витрине, секунды. */
    private const LONGEST_PASS = 110 * 60;

    /** @var string */
    private $root;
    /** @var JobsEntityStub */
    private $jobs;
    /** @var object clock: текущая секунда, pass: длительность прохода, fetches, pending, again: пинок в каждом проходе */
    private $state;
    /** @var string */
    private $trigger = Contract::RUN_TRIGGER_CORE;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir() . '/coresync_long_' . uniqid('', true);
        mkdir($this->root, 0775, true);
        $this->jobs = new JobsEntityStub();
        $this->jobs->lastAppliedVersion = $this->manifest()['snapshot_version'];
        $this->state = (object) ['clock' => 100000.0, 'pass' => 0, 'fetches' => 0, 'pending' => 0, 'again' => false,
            'forceDuringPass' => false, 'forceDb' => 0, 'forceCache' => 0];
    }

    protected function tearDown(): void
    {
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($this->root);
        parent::tearDown();
    }

    public function testSchedulerLimitCoversTheFollowupWindowAndOneMoreLongestPass(): void
    {
        foreach ([SyncSchedule::build($this->root), SyncSchedule::buildRecovery($this->root)] as $schedule) {
            $task = $schedule->buildTask(new LockFactory(new FlockStore($this->root)));
            self::assertGreaterThan(
                SyncRunner::PING_FOLLOWUP_START_WINDOW + self::LONGEST_PASS,
                $task->getTimeout()
            );
        }
        foreach (glob($this->root . '/*.lock') ?: [] as $file) {
            unlink($file);
        }
    }

    /**
     * Ядро пинает чаще, чем идёт проход. Уборка настоящая: пакет должен исчезнуть с диска.
     *
     * @dataProvider triggers
     */
    public function testLongPassLeavesThePingToTheNextTickAndOldPackageIsDeleted(string $trigger, string $tick): void
    {
        $this->trigger = $trigger;
        $this->state->pass = 35 * 60;
        $this->state->again = true;
        $package = $this->oldPackage();

        self::assertSame(SyncRunner::OUTCOME_STARTED, $this->runner()->run());
        self::assertSame(1, $this->state->fetches, 'второй длинный проход в этом запуске не начинается');
        self::assertSame(1, $this->state->pending, 'пинок не потерян');
        self::assertDirectoryDoesNotExist($package);

        $this->state->again = false;
        self::assertSame(SyncRunner::OUTCOME_STARTED, $this->runner()->{$tick}(), 'пинок берёт следующий тик');
        self::assertSame(2, $this->state->fetches);
    }

    /** @return array<string, array{0:string,1:string}> */
    public function triggers(): array
    {
        return [
            'core' => [Contract::RUN_TRIGGER_CORE, 'runRecoveryTick'],
            'cron' => [Contract::RUN_TRIGGER_CRON, 'runScheduled'],
        ];
    }

    /** Вне прогона (предпросмотр в админке) отложенный пинок по-прежнему удерживает пакеты. */
    public function testPendingPingStillHoldsPackagesOutsideTheRun(): void
    {
        $this->oldPackage();
        $this->state->pending = 1;
        $retention = $this->retention($this->settings());

        self::assertSame('pending_replay', $retention->preview(null)['items'][0]['reason']);
        $retention->cleanupTick();
        $this->oldPackage();
        self::assertSame('pending_replay', $retention->preview(null)['items'][0]['reason'], 'после тика защита на месте');
    }

    /** "Перепринять полностью" нажали посреди длинного прохода: уборка видит флаг и пакеты держит. */
    public function testForceReapplySetDuringLongPassHoldsPackages(): void
    {
        $this->state->pass = 35 * 60;
        $this->state->forceDuringPass = true;
        $package = $this->oldPackage();

        $this->runner()->run();

        self::assertDirectoryExists($package);
    }

    public function testShortPassesStillServePendingPingsInOneRun(): void
    {
        $this->state->pass = 60;
        $this->state->pending = 1;

        $this->runner()->run();

        self::assertSame(2, $this->state->fetches, 'проход и добор');
        self::assertSame(0, $this->state->pending);
    }

    /** Замок занят: строка с любым возрастом принадлежит живому прогону, её не закрывают и не дублируют. */
    public function testLongLivingRunIsNotTreatedAsDead(): void
    {
        $job = $this->seedApplyingSince('2020-01-01 00:00:00');
        $holder = $this->startHolder();
        try {
            self::assertSame(SyncRunner::OUTCOME_LOCK_BUSY, $this->runner()->runRecoveryTick());
            self::assertSame(Contract::STATUS_APPLYING, $this->jobs->get($job)->status);
            self::assertSame([], $this->jobs->updateCalls);
            self::assertSame(0, $this->state->fetches);
        } finally {
            $this->killHolder($holder);
        }
    }

    /** Процесс убит (SIGKILL): ОС снимает flock, ближайший тик закрывает строку и поднимает прогон. */
    public function testKilledRunIsPickedUpByTheNextTick(): void
    {
        $job = $this->seedApplyingSince(date('Y-m-d H:i:s'));
        $this->killHolder($this->startHolder());

        self::assertSame(SyncRunner::OUTCOME_STARTED, $this->runner()->runRecoveryTick());
        self::assertSame(Contract::STATUS_FAILED, $this->jobs->get($job)->status);
        self::assertSame(1, $this->state->fetches);
    }

    private function seedApplyingSince(string $startedAt): int
    {
        return $this->jobs->seedRow([
            'status' => Contract::STATUS_APPLYING, 'phase' => Contract::PHASE_APPLY,
            'snapshot_version' => $this->manifest()['snapshot_version'], 'started_at' => $startedAt,
        ]);
    }

    /** Отдельный процесс, который держит файл замка прогона. @return resource */
    private function startHolder()
    {
        $lock = $this->lock();
        self::assertTrue($lock->acquire(), 'файл замка создан самим модулем');
        $lock->release();
        $files = glob($this->root . '/files/coresync/locks/*') ?: [];
        self::assertCount(1, $files);
        $process = proc_open(
            [PHP_BINARY, '-n', '-r', '$f = fopen($argv[1], "c+"); flock($f, LOCK_EX); echo "locked\n"; sleep(60);', $files[0]],
            [1 => ['pipe', 'w']],
            $pipes
        );
        self::assertIsResource($process);
        self::assertSame("locked\n", fgets($pipes[1]));
        self::assertTrue($this->lock()->isBusy());

        return $process;
    }

    /** @param resource $process */
    private function killHolder($process): void
    {
        proc_terminate($process, 9);
        proc_close($process);
    }

    private function config(): Config
    {
        $config = $this->createMock(Config::class);
        $config->method('get')->willReturnCallback(function (string $key) {
            return $key === 'root_dir' ? $this->root . '/' : null;
        });

        return $config;
    }

    private function lock(): LockHelper
    {
        return new LockHelper($this->config());
    }

    /** Пакет применённой версии месячной давности. */
    private function oldPackage(): string
    {
        $dir = $this->root . '/files/coresync/10';
        mkdir($dir, 0775, true);
        file_put_contents($dir . '/products-0001.ndjson.gz', 'rows');

        return $dir;
    }

    private function retention(Settings $settings): ExchangeRetentionManager
    {
        $evidence = $this->createMock(ExchangeRetentionEvidence::class);
        $evidence->method('currentAppliedVersions')->willReturn([12, 11]);
        $evidence->method('statusSummary')->willReturnCallback(static function (array $versions): array {
            return array_fill_keys($versions, Contract::STATUS_APPLIED);
        });
        $evidence->method('facts')->willReturn([
            'status' => Contract::STATUS_APPLIED, 'phase' => Contract::PHASE_DONE, 'job_id' => 5, 'error' => null,
            'finished_at' => gmdate('Y-m-d H:i:s', time() - 30 * 86400),
            'files' => [['name' => 'products-0001.ndjson.gz', 'sha256' => hash('sha256', 'rows'), 'bytes' => 4,
                'status' => Contract::FILE_APPLIED]],
        ]);

        return new ExchangeRetentionManager($this->config(), $settings, $evidence);
    }

    /** @return Settings */
    private function settings()
    {
        $state = $this->state;
        $trigger = $this->trigger;
        $settings = $this->createMock(Settings::class);
        $settings->method('get')->willReturnCallback(static function (string $key) use ($state, $trigger) {
            if ($key === ExchangeRetentionManager::POLICY_KEY) {
                return [
                    'enabled' => true, 'diagnostic_days' => 30,
                    'applied' => ['max_age_days' => 2, 'max_count' => 20, 'max_bytes' => 2147483648],
                    'failed' => ['max_age_days' => 7, 'max_count' => 10, 'max_bytes' => 1073741824],
                ];
            }
            if ($key === Contract::SETTINGS_KEY) {
                return [
                    'core_url' => 'https://core.example', 'channel_code' => '42', 'token' => 'fixture',
                    'source_instance' => 'store-fixture', 'run_trigger' => $trigger,
                ];
            }

            if ($key === Contract::SETTINGS_FORCE_REAPPLY_KEY) {
                return $state->forceCache;
            }

            return $key === Contract::SETTINGS_PING_PENDING_KEY ? $state->pending : null;
        });
        $settings->method('initSettings')->willReturnCallback(static function () use ($state): void {
            $state->forceCache = $state->forceDb;
        });
        $settings->method('set')->willReturnCallback(static function (string $key, $value) use ($state): void {
            if ($key === Contract::SETTINGS_PING_PENDING_KEY) {
                $state->pending = (int) $value;
            }
        });

        return $settings;
    }

    private function runner(): SyncRunner
    {
        $state = $this->state;
        $manifest = (string) json_encode($this->manifest());
        $settings = $this->settings();
        $http = $this->createMock(SnapshotHttpClient::class);
        $http->method('fetchManifest')->willReturnCallback(static function () use ($state, $manifest): string {
            $state->fetches++;
            $state->clock += $state->pass;
            if ($state->forceDuringPass) {
                $state->forceDb = 1;
            }
            if ($state->again) {
                $state->pending = 1; // пинок во время прохода
            }

            return $manifest;
        });
        $applier = $this->createMock(Applier::class);
        $applier->method('deferredDocumentFiles')->willReturn([]);
        $images = $this->createMock(CoreSyncImagesEntity::class);
        $images->method('countByState')->willReturn(array_fill_keys(Contract::IMAGE_STATES, 0));
        $images->method('countRetryableFailed')->willReturn(0);
        $categoryImages = $this->createMock(CoreSyncCategoryImagesEntity::class);
        $categoryImages->method('countByState')->willReturn(array_fill_keys(Contract::IMAGE_STATES, 0));
        $categoryImages->method('countRetryableFailed')->willReturn(0);
        $entities = [
            CoreSyncJobsEntity::class => $this->jobs, CoreSyncJobFilesEntity::class => new JobFilesEntityStub(),
            CoreSyncImagesEntity::class => $images, CoreSyncCategoryImagesEntity::class => $categoryImages,
        ];
        $factory = $this->createMock(EntityFactory::class);
        $factory->method('get')->willReturnCallback(static function (string $class) use ($entities) {
            return $entities[$class];
        });
        $runner = new class(
            $settings, $http, new ManifestValidator(), $this->createMock(SnapshotDownloader::class),
            $this->createMock(ReportClient::class), $applier, $factory, $this->lock(), $this->config(),
            null, null, null, null, $this->retention($settings)
        ) extends SyncRunner {
            /** @var object */
            public $state;

            protected function monotonicSeconds(): float
            {
                return $this->state->clock;
            }
        };
        $runner->state = $state;

        return $runner;
    }

    /** @return array<string, mixed> */
    private function manifest(): array
    {
        return json_decode((string) file_get_contents(
            __DIR__ . '/fixtures/golden-documents-store/store/manifest.json'
        ), true);
    }
}
