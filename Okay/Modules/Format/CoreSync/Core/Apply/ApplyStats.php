<?php

namespace Okay\Modules\Format\CoreSync\Core\Apply;

use Okay\Modules\Format\CoreSync\Core\Contract;

/**
 * Счётчики apply-прогона (payload apply-report по контракту).
 * full: upserted/updated/skipped/deactivated/errors/imagesPending/imagesFailed + наблюдаемость
 * усыновления по содержимому (imagesAdopted/imagesAdoptionNoHash/imagesAdoptionMissed/imagesDownloaded)
 * и сохранённых клиентских позиций (positionsPreserved).
 * price_stock: updated/skipped/stockZeroed/skippedNewProducts/skippedNewVariants/variantsPriceHeld.
 * variant_old_price (full и price_stock, только при ключе манифеста): old_price_written/old_price_cleared.
 * bind: bound/unmatched/conflicts (+ conflictSamples — сэмпл SKU в error-детали).
 */
class ApplyStats
{
    /** @var int созданные записи */
    public $upserted = 0;
    /** @var int обновлённые записи */
    public $updated = 0;
    /** @var int пропущенные (hash совпал) */
    public $skipped = 0;
    /** @var int деактивированные варианты/товары (stock=0 / visible=0) */
    public $deactivated = 0;
    /** @var int ошибки строк */
    public $errors = 0;
    /** @var int товары с картинками, отложенными на фазу картинок */
    public $imagesPending = 0;
    /** @var int картинки, которые не удалось скачать (ретрай в следующем прогоне) */
    public $imagesFailed = 0;
    /** @var int клиентские позиции галереи, сохранённые при изменении durable sort */
    public $positionsPreserved = 0;
    /** @var int прежние строки галереи, сохранённые без доказанного единоличного durable-владения */
    public $oldImagesPreserved = 0;
    /**
     * Наблюдаемость усыновления (без неё «ноль скачиваний» неотличимо от невыполненной фазы:
     * {@see \Okay\Modules\Format\CoreSync\Core\Apply\Applier::runImagesPhase} при отсутствии загрузчика
     * возвращается сразу, оставляя строки в pending).
     *
     * @var int строки, усыновившие УЖЕ ЛЕЖАЩИЙ файл галереи витрины по совпадению содержимого
     */
    public $imagesAdopted = 0;
    /** @var int строки, не усыновлённые из-за отсутствия/негодности content-хеша в снапшоте */
    public $imagesAdoptionNoHash = 0;
    /** @var int строки с годным хешем, у которых у ЭТОГО товара нет файла с таким содержимым */
    public $imagesAdoptionMissed = 0;
    /** @var int картинки, реально скачанные загрузчиком в фазе картинок */
    public $imagesDownloaded = 0;
    /**
     * @var int исчерпанные failed-строки товарных картинок (attempts >= капа), которые фаза не стала
     *      качать (тик: все; полный проход: сверх бюджета). imagesFailed считает только реальные неудачи
     *      попыток этого прогона и без этого счётчика скрыл бы хвост мёртвых ссылок.
     */
    public $imagesExhaustedSkipped = 0;
    /** @var int v2 category images attempted from their independent durable queue */
    public $categoryImagesPending = 0;
    /** @var int v2 category images left failed for a later retry */
    public $categoryImagesFailed = 0;
    /** @var int исчерпанные failed-строки категорийных картинок, пропущенные фазой без попытки */
    public $categoryImagesExhaustedSkipped = 0;
    /** @var int записи карты, отсутствующие в снапшоте (для held-отчёта) */
    public $absentCount = 0;

    public $variantInventoryIssuesCount = 0;
    public $variantInventoryIssuesSamples = [];

    /** @var int товары снимка, чья карточка удалена на витрине: пропущены, не созданы заново */
    public $deletedLocalProducts = 0;
    /** @var int варианты снимка, удалённые на витрине: пропущены, не созданы заново */
    public $deletedLocalVariants = 0;
    /** @var list<array{type: string, external_id: string}> */
    public $deletedLocalSamples = [];

    public $textFieldsOmittedCount = 0;
    public $textFieldsOmittedSamples = [];

    public $featureLinksAdded = 0;
    public $featureLinksRemoved = 0;
    public $featureLinksProtected = 0;
    public $featureLinksAdopted = 0;

    // --- price_stock ---
    /** @var int связанные варианты, пропавшие из снапшота → stock=0 */
    public $stockZeroed = 0;
    /** @var int новые товары снапшота, не создаваемые в price_stock */
    public $skippedNewProducts = 0;
    /** @var int новые варианты существующих товаров, не создаваемые в price_stock */
    public $skippedNewVariants = 0;
    /** @var int связанные варианты с удержанной ценой (price_action hold): остаток применён, цена нет */
    public $variantsPriceHeld = 0;

    // --- документы из ядра, своё хранилище (product_documents_store) ---
    /** @var int вставленные или изменённые привязки документов к товарам */
    public $documentsLinked = 0;
    /** @var int снятые привязки (нет в списке товара или режим disabled) */
    public $documentsUnlinked = 0;
    /** @var int файлы, принятые в хранилище в этом обмене */
    public $documentFilesDownloaded = 0;
    /** @var int файлы пакета, не доехавшие в этот обмен (лимит байт): их документы ждут как pending */
    public $documentFilesDeferred = 0;
    /** @var int файлы хранилища, удалённые без ссылок */
    public $documentFilesRemoved = 0;
    /** @var int документы pending и ready без доехавшего файла: имеющееся по ним не тронуто */
    public $documentsPending = 0;

    // --- старая цена варианта (variant_old_price 1.0.0) ---
    /** @var bool манифест нёс ключ variant_old_price: счётчики ниже идут в отчёт */
    public $variantOldPrice = false;
    /** @var int варианты, которым записана старая цена (compare_price = amount) */
    public $oldPriceWritten = 0;
    /** @var int варианты, которым старая цена стёрта (old_price: null) */
    public $oldPriceCleared = 0;

    /**
     * @var array<string, mixed>|null блок filter_seo (контракт filter-seo/v1, apply-report.schema.json);
     *      null — в манифесте не было ключа filter_seo, блок в отчёт не идёт
     */
    public $filterSeo;

    /** @var array{status: string, warning: string}|null Outcome of a held category projection. */
    public $categoryFeatureSettings;

    // --- bind ---
    /** @var int связанные пары (товар/вариант) */
    public $bound = 0;
    /** @var int SKU снапшота без совпадения в каталоге */
    public $unmatched = 0;
    /** @var int конфликты связывания (дубль SKU / варианты разъехались) */
    public $conflicts = 0;
    /** @var list<string> сэмпл проблемных SKU (до BIND_CONFLICT_SAMPLE_MAX) */
    public $conflictSamples = [];

    /**
     * Полный/price_stock payload apply-report (аддитивные ключи — контракт «обнови модуль» не ломается; счётчики пропущенных исчерпанных картинок появляются только при значении > 0, чтобы байты отчёта без них не менялись).
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'upserted'             => $this->upserted,
            'updated'              => $this->updated,
            'skipped'              => $this->skipped,
            'deactivated'          => $this->deactivated,
            'errors'               => $this->errors,
            'feature_links_added'   => $this->featureLinksAdded,
            'feature_links_removed' => $this->featureLinksRemoved,
            'feature_links_protected' => $this->featureLinksProtected,
            'feature_links_adopted'   => $this->featureLinksAdopted,
            'images_pending'       => $this->imagesPending,
            'images_failed'        => $this->imagesFailed,
            'positions_preserved'  => $this->positionsPreserved,
            'old_images_preserved' => $this->oldImagesPreserved,
            'images_adopted'       => $this->imagesAdopted,
            'images_adoption_no_hash' => $this->imagesAdoptionNoHash,
            'images_adoption_missed'  => $this->imagesAdoptionMissed,
            'images_downloaded'    => $this->imagesDownloaded,
            'category_images_pending' => $this->categoryImagesPending,
            'category_images_failed' => $this->categoryImagesFailed,
            'stock_zeroed'         => $this->stockZeroed,
            'skipped_new_products' => $this->skippedNewProducts,
            'skipped_new_variants' => $this->skippedNewVariants,
            'variants_price_held'  => $this->variantsPriceHeld,
            'documents_linked'          => $this->documentsLinked,
            'documents_unlinked'        => $this->documentsUnlinked,
            'document_files_downloaded' => $this->documentFilesDownloaded,
            'document_files_deferred'   => $this->documentFilesDeferred,
            'document_files_removed'    => $this->documentFilesRemoved,
            'documents_pending'         => $this->documentsPending,
        ] + ($this->imagesExhaustedSkipped > 0 ? ['images_exhausted_skipped' => $this->imagesExhaustedSkipped] : [])
            + ($this->categoryImagesExhaustedSkipped > 0
                ? ['category_images_exhausted_skipped' => $this->categoryImagesExhaustedSkipped] : [])
            + ($this->variantInventoryIssuesCount > 0 ? ['variant_inventory_issues' => [
            'count' => $this->variantInventoryIssuesCount, 'samples' => $this->variantInventoryIssuesSamples,
        ]] : []) + ($this->deletedLocalProducts + $this->deletedLocalVariants > 0 ? ['skipped_deleted_local' => [
            'products' => $this->deletedLocalProducts,
            'variants' => $this->deletedLocalVariants,
            'samples'  => $this->deletedLocalSamples,
        ]] : []) + ($this->textFieldsOmittedCount > 0 ? ['text_fields_omitted' => [
            'count' => $this->textFieldsOmittedCount, 'samples' => $this->textFieldsOmittedSamples,
        ]] : []) + ($this->variantOldPrice ? [
            'old_price_written' => $this->oldPriceWritten,
            'old_price_cleared' => $this->oldPriceCleared,
        ] : []) + ($this->filterSeo !== null ? [Contract::MANIFEST_FILTER_SEO_KEY => $this->filterSeo] : [])
            + ($this->categoryFeatureSettings !== null
                ? [Contract::MANIFEST_CATEGORY_FEATURE_SETTINGS_KEY => $this->categoryFeatureSettings] : []);
    }

    public function recordDeletedLocalTarget(string $entityType, string $externalId): void
    {
        if ($entityType === Contract::ENTITY_PRODUCT) {
            $this->deletedLocalProducts++;
        } else {
            $this->deletedLocalVariants++;
        }
        if (count($this->deletedLocalSamples) < 20) {
            $this->deletedLocalSamples[] = ['type' => $entityType, 'external_id' => $externalId];
        }
    }

    /**
     * Payload bind-отчёта. `outcome` делает исход РАЗЛИЧИМЫМ для оператора в ядре: до этого «связано 0
     * из N» и «связано всё» приезжали одинаково успешным bound с одними счётчиками, на которые никто не
     * смотрит (у прочих фаз есть пороги, у bind — нет). Ключ аддитивный и едет внутри свободного stats:
     * контракт apply-report (snapshot_version/status/stats/error_message) не меняется.
     *
     * @return array<string, mixed>
     */
    public function bindToArray(): array
    {
        return [
            'bound'            => $this->bound,
            'unmatched'        => $this->unmatched,
            'conflicts'        => $this->conflicts,
            'conflict_samples' => $this->conflictSamples,
            'outcome'          => $this->bound > 0
                ? Contract::BIND_OUTCOME_LINKED
                : Contract::BIND_OUTCOME_NOTHING_LINKED,
        ];
    }
}
