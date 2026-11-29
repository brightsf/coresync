<?php

use Okay\Core\Modules\Extender\ChainExtender;
use Okay\Core\Router;
use Okay\Core\ServiceLocator;
use Okay\Core\Settings;
use Okay\Helpers\CatalogHelper;
use Okay\Helpers\CategoriesHelper;
use Okay\Helpers\FilterHelper;
use Okay\Modules\Format\CoreSync\Frontend\CategoryFeatureSettingsExtender;

$okayRoot = $argv[2];
foreach (['AbstractExtender', 'ChainExtender', 'QueueExtender', 'ExtenderFacade'] as $class) {
    require $okayRoot . '/Okay/Core/Modules/Extender/' . $class . '.php';
}
foreach (['CatalogHelper', 'CategoriesHelper', 'FilterHelper'] as $class) {
    require $okayRoot . '/Okay/Helpers/' . $class . '.php';
}
ServiceLocator::$services[CategoryFeatureSettingsExtender::class] = $extender;
(new ChainExtender())->newExtension(CategoriesHelper::class, 'getCatalogFeatures', CategoryFeatureSettingsExtender::class, 'catalogFeatures');
$native->rows[0]->url = 'series';
$native->rows[1]->url = 'availability';
$native->rows[2]->url = 'length';
$catalogHelper = new class($oldFacets) extends CatalogHelper {
    private $facets;

    public function __construct(array $facets)
    {
        $this->facets = $facets;
    }

    public function getCatalogFeaturesFilter(): array
    {
        return ['visible' => 1, 'in_filter' => 1];
    }

    public function getCatalogFeatures(?array $filter = null): array
    {
        return $this->facets;
    }
};
foreach (['category', 'category_features'] as $route) {
    Router::$name = $route;
    $filterHelper = new class extends FilterHelper {
        public function __construct() {}

        public function getFeaturesValues(array $filter)
        {
            return [(object) ['feature_id' => 10, 'id' => 11, 'translit' => 'zero']];
        }
    };
    $helper = new CategoriesHelper($catalogHelper, $factory, new Settings(), $design, $filterHelper);
    $features = $helper->getCatalogFeatures((object) ['id' => 5]);
    same([10, 20], array_keys($features), "$route invokes the actual registered extender");
    $filterHelper->setFeatures($features);
    same([10 => [11 => 'zero']], $filterHelper->getCurrentFeatures('length-zero'), "$route recognizes a facet with global flag off");
    same(false, $filterHelper->getCurrentFeatures('availability-instock'), "$route rejects a removed facet before rendering");
}
fwrite(STDOUT, "OK Pedrollo 4.5.2 actual chain dispatch and URL parser (ordinary and deferred)\n");

require $okayRoot . '/vendor/smarty/smarty/libs/Smarty.class.php';
$smarty = new Smarty();
$smarty->setCompileDir('/tmp/category-feature-smarty');
$smarty->setTemplateDir($module . '/design/html');
$smarty->enableSecurity();
$smarty->security_policy->php_modifiers = ['escape'];
$smarty->security_policy->php_functions = ['empty', 'isset'];
$smarty->assign('coresync_preview_product', $result[1]);
$html = $smarty->fetch('category_feature_preview.tpl');
same(true, strpos($html, '<dt>Довжина &lt;м&gt;</dt><dd>&lt;30 &amp; 50&gt;, 0</dd>') !== false, 'localized names and values are HTML-escaped');
$smarty->assign('coresync_preview_product', $result[2]);
same('', trim($smarty->fetch('category_feature_preview.tpl')), 'managed empty list renders no HTML');
$smarty->assign('coresync_preview_product', $legacy[0]);
same('', trim($smarty->fetch('category_feature_preview.tpl')), 'unmanaged list renders no HTML');
fwrite(STDOUT, "OK Pedrollo Smarty 3.1 security-mode preview HTML\n");

if (isset($argv[3])) {
    $smarty->registerPlugin('function', 'get_design_block', static function (array $params, Smarty_Internal_Template $template): string {
        same('coresync_category_feature_preview', $params['block'], 'theme invokes the registered block');
        $block = $template->smarty->createTemplate('category_feature_preview.tpl');
        $block->assign($params['vars']);

        return $block->fetch();
    });
    foreach (['product_list.tpl', 'product_grid.tpl'] as $name) {
        $theme = file_get_contents($argv[3] . '/design/pedrollo-ua/html/' . $name);
        $found = preg_match('/\{if isset\(\$product->coresync_category_feature_preview\)\}\s*\{get_design_block[^}]+\}\s*\{\/if\}/', $theme, $match);
        same(1, $found, "$name has the guarded slot");
        $template = $smarty->createTemplate('string:' . $match[0]);
        $template->assign('product', $result[1]);
        same(1, substr_count($template->fetch(), '<dt>Довжина &lt;м&gt;</dt>'), "$name renders the managed preview once");
        $template->assign('product', $legacy[0]);
        same('', trim($template->fetch()), "$name keeps the unmanaged tile unchanged");
        fwrite(STDOUT, "OK Pedrollo $name committed slot calls the Smarty block\n");
    }
}
