{strip}
    {if !empty($coresync_preview_product->coresync_category_feature_preview)}
        <dl class="coresync-category-feature-preview">
            {foreach $coresync_preview_product->coresync_category_feature_preview as $feature}
                <dt>{$feature.name|escape}</dt>
                <dd>{foreach $feature.values as $value}{if !$value@first}, {/if}{$value|escape}{/foreach}</dd>
            {/foreach}
        </dl>
    {/if}
{/strip}
