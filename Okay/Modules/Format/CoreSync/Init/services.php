<?php

namespace Okay\Modules\Format\CoreSync\Init;

use Aura\Sql\ExtendedPdo;
use Okay\Core\Config;
use Okay\Core\Design;
use Okay\Core\Modules\Modules;
use Okay\Core\EntityFactory;
use Okay\Core\Languages;
use Okay\Core\Managers;
use Okay\Core\OkayContainer\Reference\ServiceReference as SR;
use Okay\Core\Settings;
use Okay\Modules\Format\CoreSync\Core\Apply\Applier;
use Okay\Modules\Format\CoreSync\Core\Apply\CategoryFeatureSettingsResolver;
use Okay\Modules\Format\CoreSync\Core\Apply\CategoryFeatureSettingsStore;
use Okay\Modules\Format\CoreSync\Frontend\CategoryFeaturePlatformAdapter;
use Okay\Modules\Format\CoreSync\Frontend\CategoryFeatureSettingsExtender;
use Okay\Modules\Format\CoreSync\Frontend\Okay421CategoryFeatureAdapter;
use Okay\Modules\Format\CoreSync\Frontend\Okay452CategoryFeatureAdapter;
use Okay\Modules\Format\CoreSync\Core\ChangeJournal;
use Okay\Modules\Format\CoreSync\Core\StaffAccess;
use Okay\Modules\Format\CoreSync\Core\StaffBlock;
use Okay\Modules\Format\CoreSync\Core\VariantInventoryStore;
use Okay\Modules\Format\CoreSync\Core\VariantIdentifiersStore;
use Okay\Modules\Format\CoreSync\Extenders\StaffListExtender;
use Okay\Modules\Format\CoreSync\Extenders\VariantIdentifiersProductExtender;
use Okay\Modules\Format\CoreSync\Core\Apply\FeatureLinkAdoptionTransaction;
use Okay\Modules\Format\CoreSync\Core\Apply\FeatureValueAliasMerger;
use Okay\Modules\Format\CoreSync\Core\Apply\FeatureLifecycleLock;
use Okay\Modules\Format\CoreSync\Core\Apply\CurlImageDownloader;
use Okay\Modules\Format\CoreSync\Core\Apply\CategoryImageDownloader;
use Okay\Modules\Format\CoreSync\Core\Apply\ImageDownloader;
use Okay\Modules\Format\CoreSync\Core\Apply\GalleryAdoptionPlanReader;
use Okay\Modules\Format\CoreSync\Core\Apply\GalleryContentAdopter;
use Okay\Modules\Format\CoreSync\Core\Apply\GalleryFileProbe;
use Okay\Modules\Format\CoreSync\Core\Apply\LegacyGalleryAdopter;
use Okay\Modules\Format\CoreSync\Core\Apply\ProductDocumentStore;
use Okay\Modules\Format\CoreSync\Core\Apply\ProductDocumentStoreFiles;
use Okay\Modules\Format\CoreSync\Core\Apply\ProductDocumentStoreRepository;
use Okay\Core\Database;
use Okay\Core\QueryFactory;
use Okay\Modules\Format\CoreSync\Core\BackgroundRun;
use Okay\Modules\Format\CoreSync\Core\Describer;
use Okay\Modules\Format\CoreSync\Core\FilterSeoCapability;
use Okay\Modules\Format\CoreSync\Core\Apply\FilterSeoApplier;
use Okay\Modules\Format\CoreSync\Core\Apply\FilterSeoSiteReader;
use Okay\Modules\Format\CoreSync\Core\ExchangeRetentionEvidence;
use Okay\Modules\Format\CoreSync\Core\ExchangeRetentionManager;
use Okay\Modules\Format\CoreSync\Core\CategoryV2Validator;
use Okay\Modules\Format\CoreSync\Core\LockHelper;
use Okay\Modules\Format\CoreSync\Core\Orders\AckService;
use Okay\Modules\Format\CoreSync\Core\Orders\EventPingClient;
use Okay\Modules\Format\CoreSync\Core\Orders\OrderPullProvider;
use Okay\Modules\Format\CoreSync\Core\Orders\OrdersStatusMarker;
use Okay\Modules\Format\CoreSync\Core\Orders\OrdersSyncGateway;
use Okay\Modules\Format\CoreSync\Core\Orders\RequestPullProvider;
use Okay\Modules\Format\CoreSync\Core\Ops\ResetCeremony;
use Okay\Modules\Format\CoreSync\Extenders\OrdersHelperExtender;
use Okay\Modules\Format\CoreSync\Extenders\ProductDocumentsDesignExtender;
use Okay\Modules\Format\CoreSync\Core\ManifestValidator;
use Okay\Modules\Format\CoreSync\Core\NdjsonGzReader;
use Okay\Modules\Format\CoreSync\Core\ProductContentLanguageCatalog;
use Okay\Modules\Format\CoreSync\Core\ProductV3Validator;
use Okay\Modules\Format\CoreSync\Core\ProductV4Validator;
use Okay\Modules\Format\CoreSync\Core\ProductV5Validator;
use Okay\Modules\Format\CoreSync\Core\FeatureV5Validator;
use Okay\Modules\Format\CoreSync\Core\ReportClient;
use Okay\Modules\Format\CoreSync\Core\SnapshotDownloader;
use Okay\Modules\Format\CoreSync\Core\SnapshotHttpClient;
use Okay\Modules\Format\CoreSync\Core\SyncRunner;
use Okay\Modules\Format\CoreSync\Core\Update\ArtifactDownloader;
use Okay\Modules\Format\CoreSync\Core\Update\ModuleSwapper;
use Okay\Modules\Format\CoreSync\Core\Update\RetentionManager;
use Okay\Modules\Format\CoreSync\Core\Update\SchemaMarker;
use Okay\Modules\Format\CoreSync\Core\Update\SchemaMigrationCatalog;
use Okay\Modules\Format\CoreSync\Core\Update\SchemaUpgrader;
use Okay\Modules\Format\CoreSync\Core\Update\TarSafeExtractor;
use Okay\Modules\Format\CoreSync\Core\Update\Updater;
use Psr\Log\LoggerInterface;

$useOkay421Adapter = class_exists(Okay421CategoryFeatureAdapter::class)
    && ((new \ReflectionClass(Config::class))->getDefaultProperties()['version'] ?? null) === '4.2.1';

return [
    CategoryFeatureSettingsStore::class => [
        'class' => CategoryFeatureSettingsStore::class,
        'arguments' => [new SR(Database::class), new SR(QueryFactory::class), new SR(ExtendedPdo::class), new SR(Config::class)],
    ],
    CategoryFeatureSettingsResolver::class => [
        'class' => CategoryFeatureSettingsResolver::class,
        'arguments' => [new SR(Settings::class), new SR(CategoryFeatureSettingsStore::class)],
    ],
    CategoryFeaturePlatformAdapter::class => $useOkay421Adapter
        ? ['class' => Okay421CategoryFeatureAdapter::class,
            'arguments' => [new SR(EntityFactory::class), new SR(Settings::class)]]
        : ['class' => Okay452CategoryFeatureAdapter::class, 'arguments' => [new SR(EntityFactory::class)]],
    CategoryFeatureSettingsExtender::class => [
        'class' => CategoryFeatureSettingsExtender::class,
        'arguments' => [new SR(CategoryFeatureSettingsResolver::class), new SR(CategoryFeaturePlatformAdapter::class),
            new SR(Design::class)],
    ],
    SnapshotHttpClient::class => [
        'class' => SnapshotHttpClient::class,
        'arguments' => [
            new SR(LoggerInterface::class),
        ],
    ],
    // Готовность Format/SeoFilter для способности filter_seo: ExchangeApi берётся лениво через
    // ServiceLocator (сервис есть только у запущенного модуля), поэтому аргументов нет.
    FilterSeoCapability::class => [
        'class' => FilterSeoCapability::class,
        'arguments' => [],
    ],
    FilterSeoSiteReader::class => [
        'class' => FilterSeoSiteReader::class,
        'arguments' => [
            new SR(EntityFactory::class),
            new SR(ProductContentLanguageCatalog::class),
            new SR(CategoryFeatureSettingsResolver::class),
            new SR(Modules::class),
            new SR(Config::class),
            new SR(Settings::class),
        ],
    ],
    FilterSeoApplier::class => [
        'class' => FilterSeoApplier::class,
        'arguments' => [
            new SR(FilterSeoCapability::class),
            new SR(FilterSeoSiteReader::class),
            new SR(LoggerInterface::class),
        ],
    ],
    ManifestValidator::class => [
        'class' => ManifestValidator::class,
        'arguments' => [],
    ],
    ProductContentLanguageCatalog::class => [
        'class' => ProductContentLanguageCatalog::class,
        'arguments' => [
            new SR(Languages::class),
        ],
    ],
    ProductV3Validator::class => [
        'class' => ProductV3Validator::class,
        'arguments' => [],
    ],
    ProductV4Validator::class => [
        'class' => ProductV4Validator::class,
        'arguments' => [new SR(ProductV3Validator::class)],
    ],
    FeatureV5Validator::class => [
        'class' => FeatureV5Validator::class,
        'arguments' => [],
    ],
    ProductV5Validator::class => [
        'class' => ProductV5Validator::class,
        'arguments' => [new SR(ProductV4Validator::class)],
    ],
    ProductDocumentStoreRepository::class => [
        'class' => ProductDocumentStoreRepository::class,
        'arguments' => [
            new SR(Database::class),
            new SR(QueryFactory::class),
        ],
    ],
    ProductDocumentStoreFiles::class => [
        'class' => ProductDocumentStoreFiles::class,
        'arguments' => [
            new SR(Config::class),
        ],
    ],
    ProductDocumentStore::class => [
        'class' => ProductDocumentStore::class,
        'arguments' => [
            new SR(ProductDocumentStoreRepository::class),
            new SR(ProductDocumentStoreFiles::class),
            new SR(Settings::class),
        ],
    ],
    ProductDocumentsDesignExtender::class => [
        'class' => ProductDocumentsDesignExtender::class,
        'arguments' => [
            new SR(ProductDocumentStoreRepository::class),
            new SR(ProductDocumentStoreFiles::class),
        ],
    ],
    Describer::class => [
        'class' => Describer::class,
        'arguments' => [
            new SR(Settings::class),
            new SR(ManifestValidator::class),
            new SR(ProductContentLanguageCatalog::class),
            new SR(BackgroundRun::class),
            new SR(FilterSeoCapability::class),
        ],
    ],
    BackgroundRun::class => [
        'class' => BackgroundRun::class,
        'arguments' => [
            new SR(Config::class),
            new SR(LockHelper::class),
            new SR(Settings::class),
            new SR(LoggerInterface::class),
        ],
    ],
    SnapshotDownloader::class => [
        'class' => SnapshotDownloader::class,
        'arguments' => [
            new SR(SnapshotHttpClient::class),
            new SR(LoggerInterface::class),
            new SR(ProductDocumentStore::class),
        ],
    ],
    ReportClient::class => [
        'class' => ReportClient::class,
        'arguments' => [
            new SR(LoggerInterface::class),
        ],
    ],
    LockHelper::class => [
        'class' => LockHelper::class,
        'arguments' => [
            new SR(Config::class),
            new SR(LoggerInterface::class),
        ],
    ],
    NdjsonGzReader::class => [
        'class' => NdjsonGzReader::class,
        'arguments' => [],
    ],
    CategoryV2Validator::class => [
        'class' => CategoryV2Validator::class,
        'arguments' => [],
    ],
    CurlImageDownloader::class => [
        'class' => CurlImageDownloader::class,
        'arguments' => [
            new SR(Config::class),
            new SR(LoggerInterface::class),
        ],
    ],
    ImageDownloader::class => [
        'class' => CurlImageDownloader::class,
        'arguments' => [
            new SR(Config::class),
            new SR(LoggerInterface::class),
        ],
    ],
    GalleryAdoptionPlanReader::class => [
        'class' => GalleryAdoptionPlanReader::class,
        'arguments' => [],
    ],
    // Единственный набор проверок файла галереи, общий для подписанного плана и автоматического
    // усыновления по содержимому (второй набор писать нельзя).
    GalleryFileProbe::class => [
        'class' => GalleryFileProbe::class,
        'arguments' => [
            new SR(Config::class),
        ],
    ],
    GalleryContentAdopter::class => [
        'class' => GalleryContentAdopter::class,
        'arguments' => [
            new SR(GalleryFileProbe::class),
            new SR(LoggerInterface::class),
        ],
    ],
    LegacyGalleryAdopter::class => [
        'class' => LegacyGalleryAdopter::class,
        'arguments' => [
            new SR(EntityFactory::class),
            new SR(Database::class),
            new SR(QueryFactory::class),
            new SR(Config::class),
            new SR(LoggerInterface::class),
            new SR(GalleryFileProbe::class),
        ],
    ],
    CategoryImageDownloader::class => [
        'class' => CategoryImageDownloader::class,
        'arguments' => [
            new SR(Config::class),
            new SR(LoggerInterface::class),
        ],
    ],
    FeatureValueAliasMerger::class => [
        'class' => FeatureValueAliasMerger::class,
        'arguments' => [new SR(Database::class), new SR(QueryFactory::class), new SR(ExtendedPdo::class),
            new SR(Config::class), new SR(FilterSeoCapability::class)],
    ],
    FeatureLinkAdoptionTransaction::class => [
        'class' => FeatureLinkAdoptionTransaction::class,
        'arguments' => [
            new SR(ExtendedPdo::class), new SR(Database::class), new SR(QueryFactory::class), new SR(Config::class),
        ],
    ],
    FeatureLifecycleLock::class => [
        'class' => FeatureLifecycleLock::class,
        'arguments' => [new SR(ExtendedPdo::class)],
    ],
    VariantInventoryStore::class => [
        'class' => VariantInventoryStore::class,
        'arguments' => [new SR(Database::class), new SR(QueryFactory::class)],
    ],
    ChangeJournal::class => [
        'class' => ChangeJournal::class,
        'arguments' => [new SR(Database::class), new SR(QueryFactory::class), new SR(Settings::class), new SR(LoggerInterface::class)],
    ],
    StaffAccess::class => [
        'class' => StaffAccess::class,
        'arguments' => [new SR(EntityFactory::class), new SR(Managers::class)],
    ],
    StaffBlock::class => [
        'class' => StaffBlock::class,
        'arguments' => [new SR(Settings::class), new SR(VariantInventoryStore::class), new SR(StaffAccess::class)],
    ],
    StaffListExtender::class => [
        'class' => StaffListExtender::class,
        'arguments' => [new SR(StaffBlock::class)],
    ],
    VariantIdentifiersStore::class => [
        'class' => VariantIdentifiersStore::class,
        'arguments' => [new SR(Database::class), new SR(QueryFactory::class)],
    ],
    VariantIdentifiersProductExtender::class => [
        'class' => VariantIdentifiersProductExtender::class,
        'arguments' => [new SR(VariantIdentifiersStore::class)],
    ],
    Applier::class => [
        'class' => Applier::class,
        'arguments' => [
            new SR(EntityFactory::class),
            new SR(Settings::class),
            new SR(NdjsonGzReader::class),
            new SR(Languages::class),
            new SR(LoggerInterface::class),
            new SR(ImageDownloader::class),
            new SR(CategoryV2Validator::class),
            new SR(CategoryImageDownloader::class),
            new SR(GalleryContentAdopter::class),
            new SR(ProductContentLanguageCatalog::class),
            new SR(ProductV3Validator::class),
            new SR(ProductV4Validator::class),
            new SR(FeatureV5Validator::class),
            new SR(ProductV5Validator::class),
            new SR(FeatureLinkAdoptionTransaction::class),
            new SR(FeatureLifecycleLock::class),
            null,
            null,
            new SR(VariantInventoryStore::class),
            new SR(ProductDocumentStore::class),
            new SR(FilterSeoApplier::class),
            new SR(VariantIdentifiersStore::class),
            new SR(CategoryFeatureSettingsResolver::class),
            new SR(FilterSeoSiteReader::class),
            new SR(FeatureValueAliasMerger::class),
            new SR(ChangeJournal::class),
        ],
    ],
    ArtifactDownloader::class => [
        'class' => ArtifactDownloader::class,
        'arguments' => [],
    ],
    TarSafeExtractor::class => [
        'class' => TarSafeExtractor::class,
        'arguments' => [],
    ],
    ModuleSwapper::class => [
        'class' => ModuleSwapper::class,
        'arguments' => [
            new SR(Config::class),
            new SR(LoggerInterface::class),
            new SR(RetentionManager::class),
        ],
    ],
    RetentionManager::class => [
        'class' => RetentionManager::class,
        'arguments' => [
            new SR(Config::class),
            new SR(SchemaMarker::class),
            new SR(SchemaMigrationCatalog::class),
            new SR(LoggerInterface::class),
        ],
    ],
    Updater::class => [
        'class' => Updater::class,
        'arguments' => [
            new SR(SnapshotHttpClient::class),
            new SR(ArtifactDownloader::class),
            new SR(TarSafeExtractor::class),
            new SR(ModuleSwapper::class),
            new SR(Settings::class),
            new SR(Config::class),
            new SR(LoggerInterface::class),
            new SR(RetentionManager::class),
        ],
    ],
    SchemaMarker::class => [
        'class' => SchemaMarker::class,
        'arguments' => [
            new SR(EntityFactory::class),
        ],
    ],
    SchemaMigrationCatalog::class => [
        'class' => SchemaMigrationCatalog::class,
        'arguments' => [
            new SR(EntityFactory::class),
            new SR(Config::class),
        ],
    ],
    SchemaUpgrader::class => [
        'class' => SchemaUpgrader::class,
        'arguments' => [
            new SR(SchemaMarker::class),
            new SR(SchemaMigrationCatalog::class),
            new SR(Settings::class),
            new SR(LoggerInterface::class),
        ],
    ],
    OrderPullProvider::class => [
        'class' => OrderPullProvider::class,
        'arguments' => [
            new SR(Database::class),
            new SR(QueryFactory::class),
            new SR(EntityFactory::class),
            new SR(LoggerInterface::class),
        ],
    ],
    RequestPullProvider::class => [
        'class' => RequestPullProvider::class,
        'arguments' => [
            new SR(Database::class),
            new SR(QueryFactory::class),
            new SR(EntityFactory::class),
            new SR(LoggerInterface::class),
        ],
    ],
    OrdersStatusMarker::class => [
        'class' => OrdersStatusMarker::class,
        'arguments' => [
            new SR(EntityFactory::class),
            new SR(Settings::class),
            new SR(LoggerInterface::class),
        ],
    ],
    AckService::class => [
        'class' => AckService::class,
        'arguments' => [
            new SR(EntityFactory::class),
            new SR(OrdersStatusMarker::class),
            new SR(LoggerInterface::class),
        ],
    ],
    OrdersSyncGateway::class => [
        'class' => OrdersSyncGateway::class,
        'arguments' => [
            new SR(OrderPullProvider::class),
            new SR(RequestPullProvider::class),
            new SR(AckService::class),
        ],
    ],
    EventPingClient::class => [
        'class' => EventPingClient::class,
        'arguments' => [
            new SR(Settings::class),
            new SR(LoggerInterface::class),
        ],
    ],
    OrdersHelperExtender::class => [
        'class' => OrdersHelperExtender::class,
        'arguments' => [
            new SR(EventPingClient::class),
        ],
    ],
    ResetCeremony::class => [
        'class' => ResetCeremony::class,
        'arguments' => [
            new SR(EntityFactory::class),
            new SR(Settings::class),
            new SR(LoggerInterface::class),
        ],
    ],
    ExchangeRetentionEvidence::class => [
        'class' => ExchangeRetentionEvidence::class,
        'arguments' => [
            new SR(EntityFactory::class), new SR(ProductDocumentStore::class),
        ],
    ],
    ExchangeRetentionManager::class => [
        'class' => ExchangeRetentionManager::class,
        'arguments' => [
            new SR(Config::class), new SR(Settings::class),
            new SR(ExchangeRetentionEvidence::class), new SR(LoggerInterface::class),
        ],
    ],
    SyncRunner::class => [
        'class' => SyncRunner::class,
        'arguments' => [
            new SR(Settings::class),
            new SR(SnapshotHttpClient::class),
            new SR(ManifestValidator::class),
            new SR(SnapshotDownloader::class),
            new SR(ReportClient::class),
            new SR(Applier::class),
            new SR(EntityFactory::class),
            new SR(LockHelper::class),
            new SR(Config::class),
            new SR(LoggerInterface::class),
            new SR(Updater::class),
            new SR(SchemaUpgrader::class),
            new SR(RetentionManager::class),
            new SR(ExchangeRetentionManager::class),
            new SR(SchemaMigrationCatalog::class),
            new SR(ChangeJournal::class),
        ],
    ],
];
