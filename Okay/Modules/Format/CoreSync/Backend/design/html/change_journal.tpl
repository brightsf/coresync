{$meta_title = 'Журнал изменений' scope=global}

<style>
    .coresync-journal-table td, .coresync-journal-table th { padding: 8px 10px; vertical-align: top; text-align: left; }
    .coresync-journal-table tbody tr { border-top: 1px solid #e6e6e6; }
    .coresync-journal-value { white-space: nowrap; }
    .coresync-journal-new { font-weight: 600; }
</style>

<div class="row">
    <div class="col-lg-12">
        <div class="wrap_heading">
            <div class="box_heading heading_page">Журнал изменений{if $journal_total} - {$journal_total}{if $journal_total_more} и больше{/if}{/if}</div>
        </div>
        <p class="text-muted">Что поменял обмен с b2bCRM. Время московское, строки хранятся {$journal_days} дней.</p>
    </div>
</div>

{if $journal_error}
    <div class="boxed boxed_warning">Журнал сейчас не читается. Обмен при этом работает. Сообщите администратору сайта.</div>
{elseif !$journal_enabled}
    <div class="boxed boxed_attention">Журнал выключен, новые изменения не записываются. Включить: страница "Синхронизация сателлита", вкладка "Настройки".</div>
{/if}
{if $journal_limit}
    <div class="boxed boxed_warning">{$journal_limit.time|escape}, обмен {$journal_limit.version}: изменений было слишком много, в журнал не попало строк: {$journal_limit.lost}. Цены и остатки обновились полностью.</div>
{/if}

<div class="boxed">
    <form method="get" class="row">
        <input type="hidden" name="controller" value="Format.CoreSync.CoreSyncJournalAdmin">
        <div class="col-lg-3 col-md-6 form-group">
            <label for="journal_query">Товар или артикул</label>
            <input class="form-control" id="journal_query" name="query" type="text" value="{$journal_filter.query|escape}">
        </div>
        <div class="col-lg-2 col-md-6 form-group">
            <label for="journal_kind">Что изменилось</label>
            <select class="form-control" id="journal_kind" name="kind">
                <option value="">Всё</option>
                {foreach $journal_kinds as $code => $label}<option value="{$code|escape}"{if $journal_filter.kind == $code} selected{/if}>{$label|escape}</option>{/foreach}
            </select>
        </div>
        <div class="col-lg-2 col-md-6 form-group">
            <label for="journal_supplier">Поставщик</label>
            <select class="form-control" id="journal_supplier" name="supplier">
                <option value="">Все</option>
                {foreach $journal_suppliers as $name}<option value="{$name|escape}"{if $journal_filter.supplier == $name} selected{/if}>{$name|escape}</option>{/foreach}
            </select>
        </div>
        <div class="col-lg-2 col-md-6 form-group">
            <label for="journal_from">С даты</label>
            <input class="form-control" id="journal_from" name="from" type="date" value="{$journal_filter.from|escape}">
        </div>
        <div class="col-lg-2 col-md-6 form-group">
            <label for="journal_to">По дату</label>
            <input class="form-control" id="journal_to" name="to" type="date" value="{$journal_filter.to|escape}">
        </div>
        <div class="col-lg-1 col-md-12 form-group">
            <label>&nbsp;</label>
            <button type="submit" class="btn btn_small btn_blue">Найти</button>
            {if $journal_filtered}<a href="{url controller='Format.CoreSync.CoreSyncJournalAdmin' query=null kind=null supplier=null from=null to=null page=null}">Сбросить</a>{/if}
        </div>
    </form>

    {if $journal_rows}
        <div class="table-responsive">
            <table class="coresync-journal-table" style="width:100%">
                <thead><tr><th>Время</th><th>Товар</th><th>Что изменилось</th><th>Было</th><th>Стало</th><th>Поставщик</th><th>Склад</th><th>Обмен</th></tr></thead>
                <tbody>
                {foreach $journal_rows as $row}
                    <tr>
                        <td class="coresync-journal-value">{$row.time|escape}</td>
                        <td>
                            {if $row.product_id}<a href="{url controller='ProductAdmin' id=$row.product_id query=null kind=null supplier=null from=null to=null page=null}">{$row.product|escape}</a>{else}{$row.product|escape}{/if}
                            {if $row.sku !== ''}<div class="text-muted">{$row.sku|escape}</div>{/if}
                        </td>
                        <td>{$row.kind|escape}</td>
                        <td>{$row.old|escape}</td>
                        <td class="coresync-journal-new">{$row.new|escape}</td>
                        <td>{$row.supplier|escape}</td>
                        <td>{$row.warehouse|escape}</td>
                        <td>{$row.version}</td>
                    </tr>
                {/foreach}
                </tbody>
            </table>
        </div>
        <div class="col-lg-12 txt_center">{include file='pagination.tpl'}</div>
    {elseif !$journal_error}
        <div class="heading_box text_grey">{if $journal_filtered}По этим условиям изменений нет{else}Изменений пока нет{/if}</div>
    {/if}
</div>
