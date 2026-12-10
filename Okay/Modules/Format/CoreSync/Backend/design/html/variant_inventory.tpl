{if $coresync_variant_inventory_groups}
    {literal}
    <style>
        .coresync-inventory { flex: 1 1 0; min-width: 0; margin: .5rem 0 .75rem; }
        .coresync-inventory__scroll { overflow-x: auto; border: 1px solid #dce2e7; border-radius: 6px; }
        .coresync-inventory__table { width: 100%; min-width: 760px; border-collapse: collapse; }
        .coresync-inventory__table caption { caption-side: top; padding: .65rem .85rem; color: #263443; font-weight: 600; text-align: left; }
        .coresync-inventory__table th, .coresync-inventory__table td { padding: .45rem .85rem; text-align: left; vertical-align: middle; }
        .coresync-inventory__table thead th { background: #f2f5f7; color: #425469; font-size: .875em; }
        .coresync-inventory__table .coresync-inventory__group th { border-top: 1px solid #dce2e7; background: #f8fafb; color: #263443; font-weight: 600; }
        .coresync-inventory__table td { border-top: 1px solid #e8edf1; background: #fff; }
        .coresync-inventory__table .coresync-inventory__qty { text-align: right; white-space: nowrap; font-variant-numeric: tabular-nums; }
        .coresync-inventory__table .coresync-inventory__money { white-space: nowrap; font-variant-numeric: tabular-nums; }
        .coresync-inventory__table .coresync-inventory__date { white-space: nowrap; color: #546475; font-variant-numeric: tabular-nums; }
        .coresync-inventory__table a { color: #245995; text-decoration: underline; }
    </style>
    {/literal}
    <div class="coresync-inventory">
        <div class="coresync-inventory__scroll">
            <table class="coresync-inventory__table">
                <caption>Остатки по поставщикам и складам</caption>
                <thead>
                    <tr>
                        <th scope="col">Склад</th>
                        <th scope="col">Артикул</th>
                        <th scope="col" class="coresync-inventory__qty">Доступно</th>
                        <th scope="col">Закупка</th>
                        <th scope="col">Обновлено (UTC)</th>
                        <th scope="col">Страница у поставщика</th>
                    </tr>
                </thead>
                {foreach $coresync_variant_inventory_groups as $group}
                    <tbody>
                        <tr class="coresync-inventory__group">
                            <th scope="rowgroup" colspan="6">{$group.source|escape}</th>
                        </tr>
                        {foreach $group.rows as $row}
                            <tr>
                                <td>{if $coresync_inventory_origin && $row.core_path}<a href="{$coresync_inventory_origin|escape}{$row.core_path|escape}" target="_blank" rel="noopener noreferrer" title="В b2bCRM">{$row.warehouse_label|escape}</a>{else}{$row.warehouse_label|escape}{/if}</td>
                                <td>{if $row.supplier_sku !== null && $row.supplier_sku !== ''}{$row.supplier_sku|escape}{else}—{/if}</td>
                                <td class="coresync-inventory__qty">{if $row.quantity !== null}{$row.quantity|escape}{else}—{/if}</td>
                                <td class="coresync-inventory__money">{if $row.purchase_label !== null}{$row.purchase_label|escape}{else}—{/if}</td>
                                <td class="coresync-inventory__date">
                                    {if $row.observed_at !== null}
                                        <time datetime="{$row.observed_at|escape}">{$row.observed_label|escape}</time>
                                    {else}—{/if}
                                </td>
                                <td>{if $row.offer_url}<a href="{$row.offer_url|escape}" target="_blank" rel="noopener noreferrer nofollow">Открыть</a>{else}—{/if}</td>
                            </tr>
                        {/foreach}
                    </tbody>
                {/foreach}
            </table>
        </div>
    </div>
{/if}
