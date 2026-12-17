<?php

namespace Okay\Modules\Format\CoreSync\Backend\Controllers;

use Okay\Admin\Controllers\IndexAdmin;
use Okay\Core\EntityFactory;
use Okay\Core\Settings;
use Okay\Entities\CurrenciesEntity;
use Okay\Entities\ProductsEntity;
use Okay\Modules\Format\CoreSync\Core\ChangeJournal;
use Okay\Modules\Format\CoreSync\Core\ChangeJournalView;
use Okay\Modules\Format\CoreSync\Core\Contract;

/** Журнал изменений "было / стало", только чтение. Право "products" задано в Init::registerJournalPage(). */
class CoreSyncJournalAdmin extends IndexAdmin
{
    public function fetch(ChangeJournal $journal, Settings $settings, EntityFactory $entityFactory)
    {
        $filter = [];
        foreach (['query', 'kind', 'supplier', 'from', 'to'] as $field) {
            $value = $this->request->get($field);
            $filter[$field] = is_string($value) ? trim($value) : '';
        }
        $data = ['total' => 0, 'rows' => []];
        $suppliers = [];
        $limit = null;
        $error = false;
        $page = max(1, (int) $this->request->get('page', 'integer'));
        if ($settings->get(ChangeJournal::READY)) {
            try {
                $data = $journal->page($filter, $page);
                $suppliers = $journal->suppliers();
                $limit = $journal->lastLimit();
            } catch (\Throwable $e) {
                $error = true;
            }
        }

        $names = [];
        $productIds = array_values(array_unique(array_filter(array_map('intval', array_column($data['rows'], 'product_id')))));
        if ($productIds !== []) {
            foreach ($entityFactory->get(ProductsEntity::class)->find(['id' => $productIds, 'limit' => count($productIds)]) as $product) {
                $names[(int) $product->id] = (string) $product->name;
            }
        }
        $currencies = [];
        foreach ($entityFactory->get(CurrenciesEntity::class)->find() as $currency) {
            $currencies[(string) (int) $currency->id] = (string) $currency->code;
        }

        $this->design->assign('journal_rows', ChangeJournalView::rows($data['rows'], $names, $currencies));
        $this->design->assign('journal_total', $data['total']);
        $this->design->assign('journal_total_more', $data['total'] >= ChangeJournal::MAX_LISTED);
        $this->design->assign('journal_kinds', ChangeJournalView::KINDS);
        $this->design->assign('journal_suppliers', $suppliers);
        $this->design->assign('journal_filter', $filter);
        $this->design->assign('journal_filtered', array_filter($filter, 'strlen') !== []);
        $this->design->assign('journal_enabled', Contract::changeJournal($settings->get(Contract::SETTINGS_KEY)));
        $this->design->assign('journal_error', $error);
        $this->design->assign('journal_limit', $limit === null ? null : [
            'lost' => (int) $limit->new_value, 'time' => ChangeJournalView::moscow($limit->created), 'version' => (int) $limit->snapshot_version,
        ]);
        $this->design->assign('journal_days', ChangeJournal::RETENTION_DAYS);
        $this->design->assign('pages_count', (int) ceil($data['total'] / ChangeJournal::PAGE_SIZE));
        $this->design->assign('current_page', $page);
        $this->response->setContent($this->design->fetch('change_journal.tpl'));
    }
}
