<?php

namespace Okay\Modules\Format\CoreSync\Core;

use Okay\Core\Config;
use Okay\Core\EntityFactory;
use Okay\Core\Settings;
use Okay\Modules\Format\CoreSync\Core\Apply\Applier;
use Okay\Modules\Format\CoreSync\Core\Apply\ApplyStats;
use Okay\Modules\Format\CoreSync\Core\Exceptions\CoreSyncException;
use Okay\Modules\Format\CoreSync\Core\Exceptions\ManifestException;
use Okay\Modules\Format\CoreSync\Core\Exceptions\Sha256MismatchException;
use Okay\Modules\Format\CoreSync\Core\Exceptions\UnsupportedSchemaVersionException;
use Okay\Modules\Format\CoreSync\Core\Update\SchemaUpgrader;
use Okay\Modules\Format\CoreSync\Core\Update\SchemaMigrationCatalog;
use Okay\Modules\Format\CoreSync\Core\Update\Updater;
use Okay\Modules\Format\CoreSync\Core\Update\RetentionManager;
use Okay\Modules\Format\CoreSync\Entities\CoreSyncJobFilesEntity;
use Okay\Modules\Format\CoreSync\Entities\CoreSyncJobsEntity;
use Okay\Modules\Format\CoreSync\Core\Exceptions\FeatureLifecycleConflict;
use Okay\Modules\Format\CoreSync\Entities\CoreSyncImagesEntity;
use Okay\Modules\Format\CoreSync\Entities\CoreSyncCategoryImagesEntity;
use Psr\Log\LoggerInterface;

/**
 * Единая точка прогона синхронизации (M1: манифест → валидация → version-гейт → скачивание+sha256).
 * Вызывается (а) Schedule-callback (крон, свежесть «часы»), (б) AJAX «Запустить сейчас».
 * Flock-lock поверх scheduler-overlap: второй запуск при живом lock → тихий пропуск.
 * Применение данных в БД витрины — M2/M3.
 */
class SyncRunner
{
    /**
     * Исходы {@see run()}. Общий вход обеих трасс обмена отвечает тем, ЧТО случилось: метод ничего
     * не бросает и до этой правки не возвращал ничего, поэтому снаружи «прогон пошёл» и «прогон не
     * пошёл» были неразличимы, а кнопка «Запустить сейчас» рапортовала успех на всех трёх исходах.
     * Callers, которым исход не нужен (приёмник пинка, планировщик витрины), возврат законно
     * игнорируют: набор исходов закрыт этими четырьмя константами.
     */
    const OUTCOME_STARTED = 'started';
    const OUTCOME_DISABLED = 'disabled';
    const OUTCOME_LOCK_BUSY = 'lock_busy';
    const OUTCOME_LOCK_UNAVAILABLE = 'lock_unavailable';
    /** Тик крона пропущен: обмен запускает ядро (настройка run_trigger = core), {@see runScheduled()}. */
    const OUTCOME_DISABLED_BY_TRIGGER = 'disabled_by_trigger';

    /** Жёсткий кап добор-прогонов на один вызов run() (против livelock при потоке пингов). */
    private const PING_FOLLOWUP_MAX_ITERATIONS = 3;

    /**
     * Добор-прогон начинается, только если с начала run() прошло меньше этого, секунды. Иначе цепочка
     * длинных проходов (ewo: 30-35 минут каждый) выходит за предел планировщика
     * ({@see SyncSchedule::TIMEOUT}) и не доходит до обновления и уборок в конце run(). Отложенный
     * пинок остаётся взведённым, его берёт следующий тик крона.
     */
    const PING_FOLLOWUP_START_WINDOW = 1800;

    /** @var Settings */
    private $settings;
    /** @var SnapshotHttpClient */
    private $http;
    /** @var ManifestValidator */
    private $manifestValidator;
    /** @var SnapshotDownloader */
    private $downloader;
    /** @var ReportClient */
    private $reportClient;
    /** @var Applier */
    private $applier;
    /** @var EntityFactory */
    private $entityFactory;
    /** @var LockHelper */
    private $lockHelper;
    /** @var Config */
    private $config;
    /** @var LoggerInterface|null */
    private $logger;
    /** @var Updater|null Самообновление модуля (фаза 1). null — шаг обновления выключен (напр. в unit-тестах). */
    private $updater;
    /** @var SchemaUpgrader|null Догон схемы таблиц. null — шаг выключен (напр. в unit-тестах). */
    private $schemaUpgrader;
    /** @var RetentionManager|null Bounded post-cycle cleanup under the same lifetime lock. */
    private $retention;
    /** @var ExchangeRetentionManager|null Verified exchange staging rotation under the same lock. */
    private $exchangeRetention;
    private $schemaMigrationCatalog;
    /** @var ChangeJournal|null */
    private $changeJournal;

    /** Пустая очередь картинок: категорийная на schema major 1 не существует и не читается. */
    const EMPTY_IMAGE_QUEUE = ['pending' => 0, 'failed_retryable' => 0, 'exhausted' => 0];

    public function __construct(
        Settings $settings,
        SnapshotHttpClient $http,
        ManifestValidator $manifestValidator,
        SnapshotDownloader $downloader,
        ReportClient $reportClient,
        Applier $applier,
        EntityFactory $entityFactory,
        LockHelper $lockHelper,
        Config $config,
        ?LoggerInterface $logger = null,
        ?Updater $updater = null,
        ?SchemaUpgrader $schemaUpgrader = null,
        ?RetentionManager $retention = null,
        ?ExchangeRetentionManager $exchangeRetention = null,
        ?SchemaMigrationCatalog $schemaMigrationCatalog = null,
        ?ChangeJournal $changeJournal = null
    ) {
        $this->changeJournal = $changeJournal;
        $this->settings = $settings;
        $this->http = $http;
        $this->manifestValidator = $manifestValidator;
        $this->downloader = $downloader;
        $this->reportClient = $reportClient;
        $this->applier = $applier;
        $this->entityFactory = $entityFactory;
        $this->lockHelper = $lockHelper;
        $this->config = $config;
        $this->logger = $logger;
        $this->updater = $updater;
        $this->schemaUpgrader = $schemaUpgrader;
        $this->retention = $retention;
        $this->exchangeRetention = $exchangeRetention;
        $this->schemaMigrationCatalog = $schemaMigrationCatalog;
    }

    /**
     * Точка входа (крон/AJAX). Ошибки прогона не пробрасываются наружу (витрина не затрагивается) —
     * фиксируются в job'е и логах.
     *
     * @return string один из OUTCOME_* — пошёл ли прогон вообще, и если нет, то почему. Различение
     *                «замок занят» / «замок недоступен» берётся у самого замка
     *                ({@see LockHelper::lastFailure()}): второго гейта здесь не появляется, иначе у
     *                причины отказа стало бы два источника истины, расходящихся при первой же правке.
     */
    public function run(): string
    {
        // Стоп-кран (SATGO-1 §A), вход «крон» + бэкстоп для любого будущего звонящего. Стоит ДО
        // lock: выключенный модуль не трогает ни lock, ни job'ы, ни ядро. Уровень info, не warning —
        // «выключено» это норма оператора, а не сбой; failed-job тут не заводим по той же причине
        // (он врал бы о поломке). Уже БЕГУЩИЙ прогон гейт не убивает: он на входе, а не в цикле —
        // выключение останавливает СЛЕДУЮЩИЕ прогоны.
        if (!Contract::isEnabled($this->settings->get(Contract::SETTINGS_KEY))) {
            $this->info('CoreSync: модуль выключен в настройках — прогон пропущен');

            return self::OUTCOME_DISABLED;
        }

        if (!$this->lockHelper->acquire()) {
            // Строка лога прежняя (исход «замок недоступен» печатает сам LockHelper своей
            // error-строкой, {@see LockHelper::logUnavailable()}) — меняется только то, что исход
            // стал виден ВЫЗЫВАЮЩЕМУ, а не одному журналу. Умолчание fail-closed: «занято»
            // называется, только когда замок его назвал; всё прочее — недоступность, потому что
            // «жду чужой прогон» на самом деле сломанном замке это и есть тихий пропуск тиков.
            $this->info('CoreSync: прогон уже идёт (lock), пропуск');

            return $this->lockHelper->lastFailure() === LockHelper::FAILURE_BUSY
                ? self::OUTCOME_LOCK_BUSY
                : self::OUTCOME_LOCK_UNAVAILABLE;
        }

        $startedAt = $this->monotonicSeconds();
        try {
            // Сироты (1.10.10) — до догона схемы: под замком строка running/applying не может
            // принадлежать живому прогону, её процесс погиб без итога (SIGKILL, рестарт apache).
            // Лимит памяти (1.10.10) — тоже до любой работы: run() общий вход coresync:run, задач
            // планировщика и inline-прогона по пинку, все они идут php с лимитом хоста.
            $this->raiseMemoryLimit();
            $this->closeOrphanedRuns();
            // Догон схемы — ПЕРВЫМ шагом тика (под lock, за стоп-краном), ДО применения данных: если
            // прошлый тик свапнул новую версию модуля (файлы), этот свежий процесс сперва догоняет
            // схему таблиц под неё. Провал миграции → не трогаем витрину и не тянем новый код до
            // следующего тика (fail-closed): стейл-схема не должна принимать данные/расширять разрыв.
            if (!$this->maybeUpgradeSchema()) {
                return self::OUTCOME_STARTED;
            }
            $this->doRun();
            $this->drainPendingPings($startedAt);
            $this->maybeCheckForUpdate();
            $this->maybeCleanupRetention();
            $this->maybeCleanupExchangeRetention();
            $this->maybeCleanupChangeJournal();
        } catch (\Throwable $e) {
            $this->error('CoreSync: непойманная ошибка прогона: ' . $e->getMessage());
        } finally {
            $this->lockHelper->release();
        }

        // Замок взят, тик состоялся. Что именно случилось ВНУТРИ тика (применено/held/failed),
        // фиксируют job и отчёт — этот возврат отвечает только на вопрос «прогон пошёл или нет».
        return self::OUTCOME_STARTED;
    }

    /**
     * Вход тянущей задачи крона ({@see SyncSchedule::build()}). В режиме `cron` это ровно run(). В
     * режиме `core` (обмен запускает пинок ядра) тик снимки сам не тянет: run() идёт только как
     * страховка, при отложенном пинке или строке running/applying ({@see recoverCoreRun()}), иначе
     * OUTCOME_DISABLED_BY_TRIGGER без pull, обновления, уборки и замка. Задача остаётся
     * зарегистрированной, чтобы обратное переключение на `cron` не требовало переустановки модуля.
     */
    public function runScheduled(): string
    {
        if (Contract::runTrigger($this->settings->get(Contract::SETTINGS_KEY)) === Contract::RUN_TRIGGER_CORE) {
            return $this->recoverCoreRun();
        }

        return $this->run();
    }

    /**
     * Вход минутной задачи восстановления ({@see SyncSchedule::buildRecovery()}). Только режим `core`:
     * та же страховка, что у тянущей задачи, но каждую минуту. В режиме `cron` ничего не делает,
     * снимки тянет задача раз в 30 минут.
     */
    public function runRecoveryTick(): string
    {
        if (Contract::runTrigger($this->settings->get(Contract::SETTINGS_KEY)) !== Contract::RUN_TRIGGER_CORE) {
            return self::OUTCOME_DISABLED_BY_TRIGGER;
        }

        return $this->recoverCoreRun();
    }

    /**
     * Страховка режима `core` (1.10.10). Фоновый прогон живёт в cgroup apache и гибнет при его
     * рестарте, оставляя строку applying; пинок, пришедший в этот момент, остаётся отложенным. Тик
     * крона поднимает прогон, если стоит отложенный пинок или есть строка running/applying. Живой
     * прогон держит замок, и run() вернёт OUTCOME_LOCK_BUSY; сироту run() закроет под замком.
     * Без этих событий тик снимки не тянет.
     */
    private function recoverCoreRun(): string
    {
        // Флаг ставит другой процесс: кэш настроек перечитывается, как в consumePingPending().
        $this->settings->initSettings();
        $pending = !empty($this->settings->get(Contract::SETTINGS_PING_PENDING_KEY));
        /** @var CoreSyncJobsEntity $jobsEntity */
        $jobsEntity = $this->entityFactory->get(CoreSyncJobsEntity::class);
        if (!$pending && !$jobsEntity->hasActiveRun()) {
            $this->info('CoreSync: обмен запускает ядро (run_trigger=core), тик крона пропущен');

            return self::OUTCOME_DISABLED_BY_TRIGGER;
        }

        $this->info('CoreSync: run_trigger=core, тик крона запускает прогон: '
            . ($pending ? 'отложенный пинок' : 'строка незавершённого прогона'));

        return $this->run();
    }

    /**
     * Поднять memory_limit процесса до лимита прогона ({@see Contract::runMemoryLimit()}), если
     * текущий ниже. -1 и больший лимит не трогаются. Неразбираемая настройка = дефолт и warning.
     */
    private function raiseMemoryLimit(): void
    {
        [$target, $invalid] = Contract::runMemoryLimit($this->settings->get(Contract::SETTINGS_KEY));
        if ($invalid) {
            $this->warning('CoreSync: настройка ' . Contract::SETTINGS_RUN_MEMORY_LIMIT_FIELD
                . ' не разобрана, лимит памяти прогона ' . $target . ' по умолчанию');
        }
        $current = (string) ini_get('memory_limit');
        $raised = Contract::raisedMemoryLimit($current, $target);
        if ($raised === null) {
            return;
        }
        if (ini_set('memory_limit', $raised) === false) {
            $this->warning('CoreSync: не удалось поднять memory_limit с ' . $current . ' до ' . $raised);

            return;
        }
        $this->info('CoreSync: memory_limit прогона поднят с ' . $current . ' до ' . $raised);
    }

    /**
     * Закрыть строки running/applying, оставшиеся от процесса, погибшего без итога. Зовётся только
     * под замком прогона: живой прогон держал бы замок, поэтому каждая такая строка чужая и мёртвая.
     * Статус failed, понятный текст, отчёт failed по каждой закрытой версии (phase из строки) той же
     * формой, что прочие failed. Дальше прогон штатный: та же версия продолжается resume
     * (findResumable включает failed), старая уступает свежему снимку.
     */
    private function closeOrphanedRuns(): void
    {
        /** @var CoreSyncJobsEntity $jobsEntity */
        $jobsEntity = $this->entityFactory->get(CoreSyncJobsEntity::class);
        $orphans = $jobsEntity->findActiveRuns();
        if ($orphans === []) {
            return;
        }

        $now = $this->now();
        $message = 'прерван: процесс прогона завершился без итога (обнаружено ' . $now . ')';
        $cfg = $this->readConfig();
        $reported = [];
        foreach ($orphans as $orphan) {
            $version = isset($orphan->snapshot_version) ? (int) $orphan->snapshot_version : 0;
            $phase = (string) ($orphan->phase ?? '');
            if ($phase === '') {
                $phase = ($orphan->status ?? null) === Contract::STATUS_APPLYING
                    ? Contract::PHASE_APPLY
                    : Contract::PHASE_DOWNLOAD;
            }
            $jobsEntity->update($orphan->id, [
                'status'        => Contract::STATUS_FAILED,
                'error_message' => $message,
                'finished_at'   => $now,
            ]);
            $this->warning('CoreSync: прерванный прогон закрыт failed — job #' . $orphan->id
                . ', версия ' . $version . ', статус был ' . ($orphan->status ?? '?') . ', фаза ' . $phase);

            if ($cfg === null || $version <= 0 || isset($reported[$version])) {
                continue;
            }
            $reported[$version] = true;
            $this->reportClient->send(
                $cfg['core_url'],
                $cfg['channel_code'],
                $cfg['token'],
                Contract::REPORT_FAILED,
                ['phase' => $phase, 'snapshot_version' => $version],
                $message
            );
        }
    }

    /**
     * Шаг догона схемы таблиц (D-SAT-UPDATE-SCHEMA-MIGRATE) — НА СТАРТЕ тика, в свежем процессе, где
     * загружен актуальный код модуля. Сверяет module.json c modules.version и прогоняет недостающие
     * update_X_Y_Z fail-closed ({@see SchemaUpgrader}).
     *
     * ⚠ Мина same-process: сознательно НЕ после swap. Swap живёт в maybeCheckForUpdate() (конец
     * тика); в том же процессе после swap загружен СТАРЫЙ Init ⇒ догон здесь гонял бы старые миграции
     * / поднял бы маркер без прогона. Схему догоняет только СЛЕДУЮЩИЙ (свежий) процесс — этим самым
     * шагом на его старте.
     *
     * @return bool true — схема актуальна (апгрейд/no-op) ⇒ тик продолжается; false — миграция
     *              провалилась ⇒ тик сворачивается (маркер не поднят, повтор следующим проходом).
     */
    private function maybeUpgradeSchema(): bool
    {
        if ($this->schemaUpgrader !== null && !$this->schemaUpgrader->upgrade()) {
            return false;
        }
        if ($this->schemaMigrationCatalog !== null) {
            $this->schemaMigrationCatalog->ensureCategoryFeatureSettings($this->settings);
        }

        return true;
    }

    /**
     * Шаг самообновления модуля (пре-спека фаза 1) — ПОСЛЕ snapshot-прохода, всё ещё под lock и уже
     * за пройденным стоп-краном (тот же вход run()). Выключенный модуль сюда не доходит (ранний
     * return в run()) ⇒ стоп-кран останавливает и обновление. Ошибки обновления не роняют тик:
     * Updater ловит их сам; здесь дополнительный бэкстоп на случай сбоя до входа в try внутри Updater.
     */
    private function maybeCheckForUpdate(): void
    {
        if ($this->updater === null) {
            return;
        }
        $cfg = $this->readConfig();
        if ($cfg === null) {
            return;
        }
        $installedVersion = $this->updater->checkAndUpdate(
            $cfg['core_url'],
            $cfg['channel_code'],
            $cfg['token']
        );
        if ($installedVersion === null) {
            $this->warning('CoreSync: inventory-report пропущен — не читается live module.json');

            return;
        }

        try {
            $this->reportClient->sendInventory(
                $cfg['core_url'],
                $cfg['channel_code'],
                $cfg['token'],
                Updater::MODULE_NAME,
                $installedVersion
            );
        } catch (\Throwable $e) {
            // ReportClient сам best-effort, этот бэкстоп не даёт неожиданной transport-ошибке
            // изменить исход sync и не отражает ни token, ни body/exception message в лог.
            $this->warning('CoreSync: inventory-report не доставлен — повторит следующий тик');
        }
    }

    private function maybeCleanupRetention(): void
    {
        if ($this->retention === null) { return; }
        try {
            $result = $this->retention->cleanup();
            if ($result['errors'] !== []) {
                $this->warning('CoreSync retention: cleanup completed with separate warnings');
            }
        } catch (\Throwable $e) {
            // Housekeeping never changes the result of the completed snapshot/update cycle.
            $this->warning('CoreSync retention: cleanup skipped safely: ' . $e->getMessage());
        }
    }

    private function maybeCleanupExchangeRetention(): void
    {
        if ($this->exchangeRetention === null) { return; }
        try {
            // Настройки прочитаны в начале длинного прохода, "перепринять полностью" могли нажать позже.
            $this->settings->initSettings();
            $this->exchangeRetention->cleanupTick();
        } catch (\Throwable $e) {
            $this->warning('CoreSync exchange retention: cleanup refused safely');
        }
    }

    private function maybeCleanupChangeJournal(): void
    {
        if ($this->changeJournal === null) { return; }
        try {
            $this->changeJournal->cleanup();
        } catch (\Throwable $e) {
            $this->warning('CoreSync: старые строки журнала изменений не удалены: ' . $e->getMessage());
        }
    }

    /**
     * Добор отложенных пингов (SAT-RT §0.2, D-SAT-PING-PENDING-UNREAD). Пинок, пришедший ВО ВРЕМЯ
     * прогона, не запускает второй прогон (PingController видит активный job), а взводит флаг
     * PING_PENDING. Раньше этот флаг никто не читал — пинок терялся, а изменение в ядре ждало
     * следующего тика крона (до получаса). Здесь, всё ещё держа lock, обслуживаем накопленный пинок:
     * потребляем флаг (читаем + сбрасываем) и делаем добор-прогон.
     *
     * Пинок, пришедший во ВРЕМЯ добора, снова взводит флаг (job активен) и не теряется — его берёт
     * следующая итерация. Жёсткий кап против livelock: непрерывный поток пингов не держит воркер
     * вечно, остаток обслужит крон/следующий пинок при простое. Выключение модуля между итерациями
     * останавливает добор (тот же стоп-кран, что на входе). После окна
     * {@see PING_FOLLOWUP_START_WINDOW} новый добор не начинается, флаг не потребляется.
     */
    private function drainPendingPings(float $startedAt): void
    {
        $iterations = 0;
        while (
            $iterations < self::PING_FOLLOWUP_MAX_ITERATIONS
            && $this->monotonicSeconds() - $startedAt < self::PING_FOLLOWUP_START_WINDOW
            && $this->consumePingPending()
            && Contract::isEnabled($this->settings->get(Contract::SETTINGS_KEY))
        ) {
            $iterations++;
            $this->info('CoreSync: добор отложенного пинка (итерация ' . $iterations . ')');
            $this->doRun();
        }
    }

    /** Монотонные часы: перевод системного времени не меняет длительность. Seam для тестов. */
    protected function monotonicSeconds(): float
    {
        return hrtime(true) / 1e9;
    }

    /**
     * Атомарно (в рамках одного процесса) потребить флаг отложенного пинка: прочитать и сразу
     * сбросить в 0. Возвращает, был ли флаг взведён. Взвод, случившийся ПОСЛЕ чтения, флагом
     * останется и будет замечен следующей проверкой (не теряется).
     */
    private function consumePingPending(): bool
    {
        // Settings Okay читает таблицу один раз в конструкторе. Флаг ставит ДРУГОЙ процесс (пинок во
        // время прогона, проигравший гонку coresync:run), поэтому перед проверкой настройки
        // перечитываются из БД: иначе держатель замка не увидит флаг и пинок ждал бы следующего.
        // Перечитанный кэш заодно даёт set(…, 0) реально записать сброс (set сравнивает с кэшем).
        $this->settings->initSettings();
        $pending = !empty($this->settings->get(Contract::SETTINGS_PING_PENDING_KEY));
        if ($pending) {
            $this->settings->set(Contract::SETTINGS_PING_PENDING_KEY, 0);
        }

        return $pending;
    }

    private function doRun(): void
    {
        /** @var CoreSyncJobsEntity $jobsEntity */
        $jobsEntity = $this->entityFactory->get(CoreSyncJobsEntity::class);

        $cfg = $this->readConfig();
        if ($cfg === null) {
            $jobsEntity->add([
                'status'        => Contract::STATUS_FAILED,
                'phase'         => Contract::PHASE_MANIFEST,
                'error_message' => 'Не заданы адрес ядра / канал / токен',
                'started_at'    => $this->now(),
                'finished_at'   => $this->now(),
            ]);
            $this->error('CoreSync: прогон невозможен — неполные настройки (адрес/канал/токен)');

            return;
        }

        // --- Манифест: получение + валидация ---
        try {
            $raw = $this->http->fetchManifest($cfg['core_url'], $cfg['channel_code'], $cfg['token']);
            $manifest = $this->manifestValidator->validate($this->manifestValidator->parse($raw));
            // Pin the manifest-selected consumer branch once. v2/v3 additionally require an exact,
            // operator-configured satellite namespace before any file can reach staging.
            $schemaMajor = $this->manifestValidator->major($manifest);
            if (Contract::isSnapshotStructuralV2Plus($schemaMajor)
                && !Contract::isValidSourceInstance($cfg['source_instance'])) {
                throw new ManifestException(
                    'Для snapshot v2/v3 не задан безопасный source_instance'
                );
            }
            if ($this->exchangeRetention !== null
                && $this->exchangeRetention->noteValidatedManifest($manifest, $cfg) === false) {
                throw new ManifestException('Validated exchange manifest conflicts with retained staging identity');
            }
        } catch (UnsupportedSchemaVersionException $e) {
            // Fail-closed по мажору: ничего не скачиваем, шлём apply-report failed.
            $jobsEntity->add([
                'status'        => Contract::STATUS_FAILED,
                'phase'         => Contract::PHASE_MANIFEST,
                'error_message' => $e->getMessage(),
                'started_at'    => $this->now(),
                'finished_at'   => $this->now(),
            ]);
            $this->reportClient->send(
                $cfg['core_url'],
                $cfg['channel_code'],
                $cfg['token'],
                Contract::REPORT_FAILED,
                ['phase' => Contract::PHASE_MANIFEST],
                $e->getMessage()
            );
            $this->error('CoreSync fail-closed (schema_version): ' . $e->getMessage());

            return;
        } catch (CoreSyncException $e) {
            // Битый токен/канал/манифест: витрина не затронута, apply-report не шлём.
            $jobsEntity->add([
                'status'        => Contract::STATUS_FAILED,
                'phase'         => Contract::PHASE_MANIFEST,
                'error_message' => $e->getMessage(),
                'started_at'    => $this->now(),
                'finished_at'   => $this->now(),
            ]);
            $this->error('CoreSync: манифест недоступен/некорректен: ' . $e->getMessage());

            return;
        }

        // --- Version-гейт (применённой считается только версия applied). Force-reapply обходит NOOP. ---
        $incoming = (int) ($manifest['snapshot_version'] ?? 0);
        $last = $jobsEntity->getLastAppliedVersion();
        $forceReapply = $this->isForceReapply();
        $action = VersionGate::decide($incoming, $last);

        if ($action === VersionGate::ACTION_NOOP && !$forceReapply) {
            // Документы, отложенные лимитом байт, доезжают и при той же версии снимка: иначе первая
            // большая доставка встала бы на первой порции до следующего изменения каталога в ядре.
            $this->catchUpDeferredDocuments($jobsEntity, $manifest, $schemaMajor, $cfg, $incoming);
            /** @var CoreSyncImagesEntity $imagesEntity */
            $imagesEntity = $this->entityFactory->get(CoreSyncImagesEntity::class);
            // Хвост картинок добирается, пока в очереди есть pending ЛИБО failed в пределах капа
            // попыток (D-CORESYNC-FAILED-TAIL-NOT-RETRIED): одна транзиентная неудача скачивания
            // больше не откладывает строку до новой версии снапшота, а исчерпанная (attempts >= капа)
            // не переигрывается каждым тиком крона.
            $images = $this->imageQueueCounts($imagesEntity);
            $categoryImagesEntity = null;
            $categoryImages = self::EMPTY_IMAGE_QUEUE;
            if (Contract::isSnapshotStructuralV2Plus($schemaMajor)) {
                /** @var CoreSyncCategoryImagesEntity $categoryImagesEntity */
                $categoryImagesEntity = $this->entityFactory->get(CoreSyncCategoryImagesEntity::class);
                $categoryImages = $this->imageQueueCounts($categoryImagesEntity);
            }
            if ($this->hasImageTailToRetry($images) || $this->hasImageTailToRetry($categoryImages)) {
                $message = 'CoreSync: добор хвоста картинок: товарные ' . $this->describeImageQueue($images);
                if ($categoryImagesEntity !== null) {
                    $message .= ', категорийные ' . $this->describeImageQueue($categoryImages);
                }
                $this->info($message);
                $stats = new ApplyStats();
                $this->applier->applyPendingImages(static function (): bool {
                    return false;
                }, $stats, $schemaMajor);
                $remaining = $this->imageQueueCounts($imagesEntity);
                $this->info(
                    'CoreSync: итог добора: downloaded=' . $stats->imagesDownloaded
                    . ' failed=' . $stats->imagesFailed
                    . ' ' . $this->describeImageQueue($remaining)
                );
                if ($categoryImagesEntity !== null) {
                    $remainingCategory = $this->imageQueueCounts($categoryImagesEntity);
                    $this->info(
                        'CoreSync: итог категорийного добора: attempted=' . $stats->categoryImagesPending
                        . ' failed=' . $stats->categoryImagesFailed
                        . ' ' . $this->describeImageQueue($remainingCategory)
                    );
                }

                return;
            }
            $this->info('CoreSync: версия ' . $incoming . ' уже применена — no-op');

            return;
        }
        if ($action === VersionGate::ACTION_IGNORE) {
            // Откат назад не переприменяем даже по force-флагу.
            $this->warning('CoreSync: версия манифеста ' . $incoming . ' < последней применённой ' . $last . ' — игнор');

            return;
        }
        if ($forceReapply) {
            $this->info('CoreSync: полное перепринятие версии ' . $incoming . ' (сброс applied_hash)');
        }

        // --- sync_mode-гейт: поддерживаются full и price_stock; иначе fail-closed (не молчаливый full) ---
        $syncMode = (string) ($manifest['sync_mode'] ?? '');
        if ($syncMode !== Contract::SYNC_MODE_FULL && $syncMode !== Contract::SYNC_MODE_PRICE_STOCK) {
            $message = 'sync_mode "' . $syncMode . '" не поддерживается модулем';
            $jobsEntity->add([
                'status'           => Contract::STATUS_FAILED,
                'snapshot_version' => $incoming,
                'phase'            => Contract::PHASE_MANIFEST,
                'error_message'    => $message,
                'started_at'       => $this->now(),
                'finished_at'      => $this->now(),
            ]);
            $this->reportClient->send(
                $cfg['core_url'],
                $cfg['channel_code'],
                $cfg['token'],
                Contract::REPORT_FAILED,
                ['phase' => Contract::PHASE_MANIFEST, 'snapshot_version' => $incoming, 'sync_mode' => $syncMode],
                $message
            );
            $this->error('CoreSync fail-closed (sync_mode): ' . $message);

            return;
        }

        if ($forceReapply) {
            $this->clearForceReapply();
        }

        // --- Прогон скачивания (RUN) ---
        $files = is_array($manifest['files']) ? array_values($manifest['files']) : [];
        /** @var CoreSyncJobFilesEntity $jobFilesEntity */
        $jobFilesEntity = $this->entityFactory->get(CoreSyncJobFilesEntity::class);

        $resumable = $jobsEntity->findResumable($incoming);
        if ($resumable !== null) {
            // Resume той же версии: переиспользуем job и его чекпоинты (verified скипнутся).
            $jobId = $resumable->id;
            $jobsEntity->update($jobId, [
                'status'           => Contract::STATUS_RUNNING,
                'phase'            => Contract::PHASE_DOWNLOAD,
                'cancel_requested' => 0,
                'error_message'    => null,
                'finished_at'      => null,
            ]);
            $this->info('CoreSync: докачка версии ' . $incoming . ' (job #' . $jobId . ')');
        } else {
            $jobId = $jobsEntity->add([
                'status'           => Contract::STATUS_RUNNING,
                'snapshot_version' => $incoming,
                'phase'            => Contract::PHASE_DOWNLOAD,
                'files_total'      => count($files),
                'files_done'       => 0,
                'bytes_done'       => 0,
                'cancel_requested' => 0,
                'started_at'       => $this->now(),
            ]);
            $jobFilesEntity->seedFiles($jobId, $files);
        }

        $checkpoints = new JobFilesCheckpointStore($jobFilesEntity, $jobId);
        $stagingDir = $this->stagingDir($incoming);
        $isCancelled = function () use ($jobsEntity, $jobId) {
            return $jobsEntity->isCancelRequested($jobId);
        };

        $documentsMode = $schemaMajor >= 4 ? Contract::productDocumentsMode($manifest) : null;
        try {
            if ($documentsMode === Contract::PRODUCT_DOCUMENTS_MODE_STORE) {
                $status = $this->downloadStorePackage($cfg, $manifest, $files, $stagingDir, $checkpoints, $isCancelled);
            } else {
                $status = $this->downloader->download(
                    $cfg['core_url'],
                    $cfg['channel_code'],
                    $cfg['token'],
                    $files,
                    $stagingDir,
                    $checkpoints,
                    $isCancelled,
                    $documentsMode
                );
            }
        } catch (Sha256MismatchException $e) {
            $jobsEntity->update($jobId, [
                'status'        => Contract::STATUS_FAILED,
                'phase'         => Contract::PHASE_DOWNLOAD,
                'files_done'    => $jobFilesEntity->countVerified($jobId),
                'error_message' => $e->getMessage(),
                'finished_at'   => $this->now(),
            ]);
            $this->reportClient->send(
                $cfg['core_url'],
                $cfg['channel_code'],
                $cfg['token'],
                Contract::REPORT_FAILED,
                ['phase' => Contract::PHASE_DOWNLOAD, 'snapshot_version' => $incoming],
                $e->getMessage()
            );
            $this->error('CoreSync: sha256-провал, набор не готов: ' . $e->getMessage());

            return;
        }

        $verified = $jobFilesEntity->countVerified($jobId);

        // A (D-CORESYNC-FILES-DONE-ZERO, замечено на канарейке Grundfos: прогон #3, applied,
        // «файлов 0/5»). add() заводит job с files_done=0 и до сих пор он переносился только на
        // путях failed/cancelled (чуть ниже и выше) — успешный путь уходил в applyPhase() молча.
        // Пишем ЗДЕСЬ, одинаково для applied/held/bound: applyPhase() дальше меняет только
        // status/phase/finished_at, к files_done не возвращается.
        $jobsEntity->update($jobId, ['files_done' => $verified]);

        if ($status === Contract::STATUS_CANCELLED) {
            $jobsEntity->update($jobId, [
                'status'      => Contract::STATUS_CANCELLED,
                'phase'       => Contract::PHASE_DOWNLOAD,
                'files_done'  => $verified,
                'finished_at' => $this->now(),
            ]);
            $this->info('CoreSync: прогон отменён — докачает при следующем запуске');

            return;
        }

        // Полный сверенный набор → фаза применения в БД витрины.
        $this->applyPhase(
            $jobsEntity,
            $checkpoints,
            $isCancelled,
            $jobId,
            $incoming,
            $manifest,
            $stagingDir,
            $cfg,
            $schemaMajor
        );
    }

    /**
     * Пакет store качается в два шага: сначала данные (ndjson), затем только документы, нужные
     * витрине (ready-документы товаров, которые на ней есть: в price_stock только связанные).
     * Файлы документов чужих для витрины товаров не качаются ни в этом обмене, ни в следующих.
     *
     * @param array{core_url:string,channel_code:string,token:string} $cfg
     * @param array<string, mixed> $manifest
     * @param array<int, array<string, mixed>> $files
     */
    private function downloadStorePackage(
        array $cfg,
        array $manifest,
        array $files,
        string $stagingDir,
        FileCheckpointStore $checkpoints,
        callable $isCancelled
    ): string {
        $data = array_values(array_filter($files, static function ($file): bool {
            return !is_array($file) || ($file['role'] ?? null) !== 'product_document';
        }));
        $status = $this->downloader->download($cfg['core_url'], $cfg['channel_code'], $cfg['token'], $data,
            $stagingDir, $checkpoints, $isCancelled, Contract::PRODUCT_DOCUMENTS_MODE_STORE);
        if ($status !== Contract::STATUS_DOWNLOADED) {
            return $status;
        }
        try {
            $documents = $this->applier->neededDocumentFiles($manifest, $stagingDir);
        } catch (CoreSyncException $e) {
            // Битые строки отклонит проверка применения; документы в этом обмене не качаем.
            $this->warning('CoreSync: документы не скачаны, строки товаров не прошли проверку: ' . $e->getMessage());
            $documents = [];
        }
        if ($documents === []) {
            return $status;
        }

        return $this->downloader->download($cfg['core_url'], $cfg['channel_code'], $cfg['token'], $documents,
            $stagingDir, $checkpoints, $isCancelled, Contract::PRODUCT_DOCUMENTS_MODE_STORE);
    }

    /**
     * Догон отложенных документов применённой версии (store): качаются только файлы пакета, которых
     * ещё нет в хранилище (в пределах лимита), затем документы товаров довязываются по уже
     * применённым строкам staging. Каталог, цены и остатки повторно не применяются, job не создаётся.
     *
     * @param CoreSyncJobsEntity $jobsEntity
     * @param array<string, mixed> $manifest
     * @param array{core_url:string,channel_code:string,token:string} $cfg
     */
    private function catchUpDeferredDocuments($jobsEntity, array $manifest, int $schemaMajor, array $cfg, int $version): void
    {
        if ($schemaMajor < 4 || Contract::productDocumentsMode($manifest) !== Contract::PRODUCT_DOCUMENTS_MODE_STORE) {
            return;
        }
        $stagingDir = $this->stagingDir($version);
        try {
            $deferred = $this->applier->deferredDocumentFiles($manifest, $stagingDir);
        } catch (\Throwable $e) {
            $this->error('CoreSync: догон документов не выполнен: ' . $e->getMessage());

            return;
        }
        if ($deferred === []) {
            return;
        }
        $job = $jobsEntity->findOne(['snapshot_version' => $version, 'status' => Contract::STATUS_APPLIED]);
        if (!$job || empty($job->id)) {
            $this->warning('CoreSync: догон документов пропущен, нет применённого job версии ' . $version);

            return;
        }
        $this->info('CoreSync: догон документов версии ' . $version . ': отложено файлов ' . count($deferred));
        /** @var CoreSyncJobFilesEntity $jobFilesEntity */
        $jobFilesEntity = $this->entityFactory->get(CoreSyncJobFilesEntity::class);
        $checkpoints = new JobFilesCheckpointStore($jobFilesEntity, $job->id);
        try {
            $status = $this->downloader->download(
                $cfg['core_url'],
                $cfg['channel_code'],
                $cfg['token'],
                $deferred,
                $stagingDir,
                $checkpoints,
                function () use ($jobsEntity, $job) {
                    return $jobsEntity->isCancelRequested($job->id);
                },
                Contract::PRODUCT_DOCUMENTS_MODE_STORE
            );
            if ($status === Contract::STATUS_CANCELLED) {
                return;
            }
            $stats = new ApplyStats();
            $this->applier->applyDeferredDocuments($manifest, $stagingDir, $stats, $schemaMajor, $checkpoints);
        } catch (\Throwable $e) {
            $this->error('CoreSync: догон документов не выполнен: ' . $e->getMessage());

            return;
        }
        $this->info(sprintf(
            'CoreSync: итог догона документов: файлов принято %d, отложено %d, привязано %d, снято %d, убрано файлов %d',
            $stats->documentFilesDownloaded,
            $stats->documentFilesDeferred,
            $stats->documentsLinked,
            $stats->documentsUnlinked,
            $stats->documentFilesRemoved
        ));
    }

    /**
     * Фаза применения снапшота: applying → applied | held | failed | cancelled + apply-report.
     *
     * @param CoreSyncJobsEntity $jobsEntity сущность прогонов (без строгого типа — как принято в Okay)
     * @param array<string, mixed>                       $manifest
     * @param array{core_url:string,channel_code:string,token:string} $cfg
     */
    private function applyPhase(
        $jobsEntity,
        FileCheckpointStore $checkpoints,
        callable $isCancelled,
        $jobId,
        int $incoming,
        array $manifest,
        string $stagingDir,
        array $cfg,
        int $schemaMajor
    ): void {
        $this->reportClient->send(
            $cfg['core_url'],
            $cfg['channel_code'],
            $cfg['token'],
            Contract::REPORT_STARTED,
            ['snapshot_version' => $incoming],
            null
        );

        $jobsEntity->update($jobId, [
            'status' => Contract::STATUS_APPLYING,
            'phase'  => Contract::PHASE_APPLY,
        ]);

        $stats = new ApplyStats();
        if ($this->changeJournal !== null) {
            $this->changeJournal->begin((int) $jobId, $incoming);
        }
        try {
            $result = $this->applier->apply(
                $manifest,
                $stagingDir,
                $checkpoints,
                $isCancelled,
                $stats,
                $schemaMajor,
                $cfg['source_instance']
            );
        } catch (\Throwable $e) {
            $error = $e instanceof FeatureLifecycleConflict ? $e->jobMessage() : $e->getMessage();
            $failure = ['phase'=>Contract::PHASE_APPLY, 'snapshot_version'=>$incoming];
            if ($e instanceof FeatureLifecycleConflict) {
                $failure += $e->reportFields() + $stats->toArray();
            }
            $jobsEntity->update($jobId, [
                'status'        => Contract::STATUS_FAILED,
                'phase'         => Contract::PHASE_APPLY,
                'error_message' => $error,
                'finished_at'   => $this->now(),
            ]);
            $this->reportClient->send(
                $cfg['core_url'],
                $cfg['channel_code'],
                $cfg['token'],
                Contract::REPORT_FAILED,
                $failure,
                $error
            );
            $this->error('CoreSync apply: непойманная ошибка применения: ' . $error);

            return;
        } finally {
            // Отменённый или упавший обмен тоже: уже применённое остаётся в журнале.
            if ($this->changeJournal !== null) {
                $this->changeJournal->finish();
            }
        }

        if ($result === Contract::STATUS_CANCELLED) {
            $jobsEntity->update($jobId, [
                'status'      => Contract::STATUS_CANCELLED,
                'phase'       => Contract::PHASE_APPLY,
                'finished_at' => $this->now(),
            ]);
            $this->info('CoreSync apply: отменён — продолжит при следующем запуске');

            return;
        }

        if ($result === Contract::STATUS_FAILED) {
            $jobsEntity->update($jobId, [
                'status'        => Contract::STATUS_FAILED,
                'phase'         => Contract::PHASE_APPLY,
                'error_message' => 'применение остановлено порогом ошибок/валюты/битого файла',
                'finished_at'   => $this->now(),
            ]);
            $this->reportClient->send(
                $cfg['core_url'],
                $cfg['channel_code'],
                $cfg['token'],
                Contract::REPORT_FAILED,
                array_merge(['snapshot_version' => $incoming], $stats->toArray()),
                'apply failed'
            );
            $this->error('CoreSync apply: версия ' . $incoming . ' не применена (fail)');

            return;
        }

        if ($result === Contract::STATUS_BOUND) {
            // Bind-фаза: карта связана по SKU, каталог не писался. Следующий прогон применяет каталог
            // (bind отмечен выполненным в карте — bound больше НЕ терминальное состояние канала).
            if (!$this->confirmTerminalJobAndReport(
                $jobsEntity,
                $jobId,
                $incoming,
                $cfg,
                Contract::STATUS_BOUND,
                Contract::REPORT_BOUND,
                array_merge(['snapshot_version' => $incoming], $stats->bindToArray()),
            )) {
                return;
            }
            $message = sprintf(
                'CoreSync bind: версия %d — связано %d, не найдено %d, конфликтов %d',
                $incoming,
                $stats->bound,
                $stats->unmatched,
                $stats->conflicts
            );
            if ($stats->bound === 0) {
                // Связали 0 из N — рабочий, но особый исход: витрина получит каталог ядра как НОВЫЙ
                // (следующим прогоном), а не подтянет цены к своим товарам. info прятал это за успехом.
                $this->warning($message . ' — ни один SKU витрины не совпал; каталог ядра будет применён как новый');
            } else {
                $this->info($message);
            }

            return;
        }

        if ($result === Contract::STATUS_HELD) {
            if (!$this->confirmTerminalJobAndReport(
                $jobsEntity,
                $jobId,
                $incoming,
                $cfg,
                Contract::STATUS_HELD,
                Contract::REPORT_HELD,
                [
                    'snapshot_version' => $incoming,
                    'absent_count'     => $stats->absentCount,
                    'threshold'        => Contract::ABSENT_MAX_RATIO,
                ],
            )) {
                return;
            }
            $this->warning('CoreSync apply: версия ' . $incoming . ' применена частично (held: absent > порога)');

            return;
        }

        // applied
        if (!$this->confirmTerminalJobAndReport(
            $jobsEntity,
            $jobId,
            $incoming,
            $cfg,
            Contract::STATUS_APPLIED,
            Contract::REPORT_APPLIED,
            array_merge(['snapshot_version' => $incoming], $stats->toArray()),
        )) {
            return;
        }
        $this->info('CoreSync apply: версия ' . $incoming . ' применена');
    }

    /**
     * Terminal reports are truthful only after the Okay job row can be read back in that status.
     *
     * @param mixed $jobsEntity CoreSyncJobsEntity-compatible Okay entity
     * @param mixed $jobId
     * @param array{core_url:string,channel_code:string,token:string} $cfg
     * @param array<string,mixed> $payload
     */
    private function confirmTerminalJobAndReport(
        $jobsEntity,
        $jobId,
        int $incoming,
        array $cfg,
        string $jobStatus,
        string $reportStatus,
        array $payload
    ): bool {
        if (!$this->updateJobStatusVerified($jobsEntity, $jobId, $jobStatus, [
            'phase' => Contract::PHASE_DONE,
            'finished_at' => $this->now(),
        ])) {
            $message = 'CoreSync terminal job update was not confirmed'
                . ' job_id=' . $jobId . ' expected=' . $jobStatus;
            if ($this->updateJobStatusVerified($jobsEntity, $jobId, Contract::STATUS_FAILED, [
                'phase' => Contract::PHASE_APPLY,
                'error_message' => $message,
                'finished_at' => $this->now(),
            ])) {
                $this->reportClient->send(
                    $cfg['core_url'],
                    $cfg['channel_code'],
                    $cfg['token'],
                    Contract::REPORT_FAILED,
                    ['phase' => Contract::PHASE_APPLY, 'snapshot_version' => $incoming],
                    $message
                );
            }

            return false;
        }

        $this->reportClient->send(
            $cfg['core_url'],
            $cfg['channel_code'],
            $cfg['token'],
            $reportStatus,
            $payload,
            null
        );

        return true;
    }

    /**
     * @param mixed $jobsEntity CoreSyncJobsEntity-compatible Okay entity
     * @param mixed $jobId
     * @param array<string,mixed> $fields
     */
    private function updateJobStatusVerified(
        $jobsEntity,
        $jobId,
        string $expectedStatus,
        array $fields
    ): bool {
        $jobsEntity->update($jobId, ['status' => $expectedStatus] + $fields);
        $job = $jobsEntity->get($jobId);
        $actualStatus = is_object($job) ? (string) ($job->status ?? '') : 'missing';
        if ($actualStatus !== $expectedStatus) {
            $this->error(
                'CoreSync terminal job update was not persisted'
                . ' job_id=' . $jobId . ' expected=' . $expectedStatus . ' actual=' . $actualStatus
            );

            return false;
        }

        return true;
    }

    /**
     * @return array{core_url: string, channel_code: string, token: string, source_instance: string}|null
     */
    private function readConfig(): ?array
    {
        $raw = $this->settings->get(Contract::SETTINGS_KEY);
        $data = is_array($raw) ? $raw : [];

        $coreUrl = trim((string) ($data['core_url'] ?? ''));
        $channel = trim((string) ($data['channel_code'] ?? ''));
        $token = (string) ($data['token'] ?? '');
        $sourceInstance = trim((string) ($data[Contract::SETTINGS_SOURCE_INSTANCE_FIELD] ?? ''));

        if ($coreUrl === '' || $channel === '' || $token === '') {
            return null;
        }

        return [
            'core_url' => $coreUrl,
            'channel_code' => $channel,
            'token' => $token,
            'source_instance' => $sourceInstance,
        ];
    }

    /**
     * Очередь картинок глазами тика: pending + failed, разделённые капом попыток.
     *
     * @param CoreSyncImagesEntity|CoreSyncCategoryImagesEntity $entity
     * @return array{pending:int, failed_retryable:int, exhausted:int}
     */
    private function imageQueueCounts($entity): array
    {
        $counts = $entity->countByState();
        $retryable = (int) $entity->countRetryableFailed(Contract::IMAGE_TICK_RETRY_MAX_ATTEMPTS);
        $failed = (int) ($counts[Contract::IMAGE_STATE_FAILED] ?? 0);

        return [
            'pending' => (int) ($counts[Contract::IMAGE_STATE_PENDING] ?? 0),
            'failed_retryable' => $retryable,
            'exhausted' => max(0, $failed - $retryable),
        ];
    }

    /** @param array{pending:int, failed_retryable:int, exhausted:int} $queue */
    private function hasImageTailToRetry(array $queue): bool
    {
        return $queue['pending'] > 0 || $queue['failed_retryable'] > 0;
    }

    /** @param array{pending:int, failed_retryable:int, exhausted:int} $queue */
    private function describeImageQueue(array $queue): string
    {
        return 'pending=' . $queue['pending']
            . ' failed_retryable=' . $queue['failed_retryable']
            . ' exhausted=' . $queue['exhausted'];
    }

    private function isForceReapply(): bool
    {
        return !empty($this->settings->get(Contract::SETTINGS_FORCE_REAPPLY_KEY));
    }

    private function clearForceReapply(): void
    {
        $this->settings->set(Contract::SETTINGS_FORCE_REAPPLY_KEY, 0);
    }

    private function stagingDir(int $version): string
    {
        $root = rtrim((string) $this->config->get('root_dir'), '/\\');

        return $root . '/files/coresync/' . $version;
    }

    private function now(): string
    {
        return date('Y-m-d H:i:s');
    }

    private function info(string $message): void
    {
        if ($this->logger !== null) {
            $this->logger->info($message);
        }
    }

    private function warning(string $message): void
    {
        if ($this->logger !== null) {
            $this->logger->warning($message);
        }
    }

    private function error(string $message): void
    {
        if ($this->logger !== null) {
            $this->logger->error($message);
        }
    }
}
