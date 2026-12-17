{coresync_staff_block var=coresync_staff}{if $coresync_staff}
{literal}<style>
.coresync-staff { box-sizing: border-box; width: 100%; margin: 14px 0; padding: 12px 14px; border: 1px solid #dfe3e8; border-radius: 6px; background: #f8f9fb; color: inherit; font-size: 14px; line-height: 1.45; text-align: left; }
.coresync-staff *, .coresync-staff *::before, .coresync-staff *::after { box-sizing: border-box; }
.coresync-staff__title { margin: 0 0 8px; font-size: 13px; font-weight: 600; letter-spacing: .02em; text-transform: uppercase; color: #5b6673; }
.coresync-staff__variant[hidden] { display: none; }
.coresync-staff__name { margin: 0 0 8px; font-weight: 600; overflow-wrap: anywhere; }
.coresync-staff__empty { margin: 0; color: #5b6673; }
.coresync-staff__mrc { display: grid; grid-template-columns: repeat(auto-fit, minmax(130px, 1fr)); gap: 8px 16px; padding-bottom: 10px; border-bottom: 1px solid #e3e6ea; }
.coresync-staff__supplier { margin: 12px 0 4px; font-weight: 600; overflow-wrap: anywhere; }
.coresync-staff__row { padding: 8px 0; border-top: 1px solid #e8ebef; }
.coresync-staff__supplier + .coresync-staff__row { border-top: 0; }
.coresync-staff__wh { margin: 0 0 4px; overflow-wrap: anywhere; }
.coresync-staff__facts { display: grid; grid-template-columns: repeat(auto-fit, minmax(140px, 1fr)); gap: 4px 16px; margin: 0; }
.coresync-staff__fact { min-width: 0; margin: 0; }
.coresync-staff__label { display: block; margin: 0; font-size: 12px; color: #5b6673; }
.coresync-staff__value { display: block; margin: 0; overflow-wrap: anywhere; font-variant-numeric: tabular-nums; }
.coresync-staff__value--main { font-size: 18px; font-weight: 600; }
.coresync-staff time { white-space: nowrap; }
.coresync-staff a { color: #245995; text-decoration: underline; }
</style>{/literal}
<div class="coresync-staff" data-coresync-staff>
    <p class="coresync-staff__title">МРЦ, закупка и остатки</p>
    {foreach $coresync_staff.variants as $item}
        <div class="coresync-staff__variant" data-coresync-staff-variant="{$item.id|escape}"{if $item.id != $coresync_staff.selected} hidden{/if}>
            {if $coresync_staff.many}<p class="coresync-staff__name">Вариант: {$item.label|escape}</p>{/if}
            {if !$item.view}
                <p class="coresync-staff__empty">Данных из b2bCRM нет</p>
            {else}
                <dl class="coresync-staff__mrc">
                    <div class="coresync-staff__fact"><dt class="coresync-staff__label">МРЦ</dt><dd class="coresync-staff__value coresync-staff__value--main">{if $item.view.mrc.amount !== null}{$item.view.mrc.amount|escape}{else}—{/if}</dd></div>
                    <div class="coresync-staff__fact"><dt class="coresync-staff__label">Поставщик-источник</dt><dd class="coresync-staff__value">{if $item.view.mrc.source !== null}{$item.view.mrc.source|escape}{else}—{/if}</dd></div>
                    <div class="coresync-staff__fact"><dt class="coresync-staff__label">Дата расчёта</dt><dd class="coresync-staff__value">{if $item.view.mrc.calculated_at !== null}{$item.view.mrc.calculated_at|escape}{else}—{/if}</dd></div>
                </dl>
                {foreach $item.view.groups as $group}
                    <p class="coresync-staff__supplier">{$group.source|escape}</p>
                    {if !$group.rows}<p class="coresync-staff__empty">—</p>{/if}
                    {foreach $group.rows as $row}
                        <div class="coresync-staff__row">
                            {if $row.warehouse_label !== null}<p class="coresync-staff__wh">{$row.warehouse_label|escape}</p>{/if}
                            <dl class="coresync-staff__facts">
                                <div class="coresync-staff__fact"><dt class="coresync-staff__label">Артикул</dt><dd class="coresync-staff__value">{if $row.supplier_sku !== null}{$row.supplier_sku|escape}{else}—{/if}</dd></div>
                                <div class="coresync-staff__fact"><dt class="coresync-staff__label">Количество</dt><dd class="coresync-staff__value coresync-staff__qty">{if $row.quantity_label !== null}{$row.quantity_label|escape}{else}—{/if}</dd></div>
                                <div class="coresync-staff__fact"><dt class="coresync-staff__label">Закупка</dt><dd class="coresync-staff__value">{if $row.purchase_label !== null}{$row.purchase_label|escape}{else}—{/if}</dd></div>
                                <div class="coresync-staff__fact"><dt class="coresync-staff__label">Обновлено</dt><dd class="coresync-staff__value">{if $row.observed_label !== null}<time datetime="{$row.observed_at|escape}">{$row.observed_label|escape}</time>{else}—{/if}</dd></div>
                                <div class="coresync-staff__fact"><dt class="coresync-staff__label">У поставщика</dt><dd class="coresync-staff__value">{if $row.offer_url}<a href="{$row.offer_url|escape}" target="_blank" rel="noopener noreferrer nofollow">Открыть</a>{else}—{/if}</dd></div>
                            </dl>
                        </div>
                    {/foreach}
                {/foreach}
            {/if}
        </div>
    {/foreach}
</div>
{literal}<script>
(function () {
    function show(id) {
        // Cards of other products on the page use the same .fn_variant: their variants are not in the block.
        if (!document.querySelector('[data-coresync-staff-variant="' + parseInt(id, 10) + '"]')) { return; }
        var parts = document.querySelectorAll('[data-coresync-staff-variant]');
        for (var i = 0; i < parts.length; i++) {
            parts[i].hidden = parts[i].getAttribute('data-coresync-staff-variant') !== String(id);
        }
    }
    function init() {
        var variants = document.querySelectorAll('.fn_variant');
        for (var i = 0; i < variants.length; i++) {
            var input = variants[i];
            if (input.tagName === 'SELECT' || input.checked) { show(input.value); }
        }
        document.addEventListener('change', function (event) {
            var target = event.target;
            if (target && target.classList && target.classList.contains('fn_variant') && (target.type !== 'radio' || target.checked)) {
                show(target.value);
            }
        });
        // select2 and the theme scripts trigger change through jQuery only.
        if (window.jQuery) {
            window.jQuery(document).on('change', '.fn_variant', function () {
                if (this.type !== 'radio' || this.checked) { show(this.value); }
            });
        }
    }
    if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', init); } else { init(); }
})();
</script>{/literal}{/if}