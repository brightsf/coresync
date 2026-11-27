<?php

namespace Tests\Modules\Format\CoreSync;

use PHPUnit\Framework\TestCase;

/**
 * Выражения над `$product->images` в живых `design/*\/html/product.tpl` хоста переживают товар без
 * картинок (SATGO-1 §B, продолжение {@see ProductImagesNullGuardTest}).
 *
 * Тест проверяет ТЕМЫ ХОСТА, а не код модуля: CoreSync не поставляет product.tpl. Защищённые темы
 * живут в репозитории витрин-сателлитов (коммит ea2f28a), в стоковых темах OkayCMS 4.2.1 и 4.5.x
 * и в клиентских темах artaz.ru/azs-evrokub.ru `count(null)` не защищён. Поэтому класс внесён в
 * tools/php74-suite/skip-list.txt с причиной и выполняется на хосте с защищёнными темами.
 */
class ProductImagesHostThemesNullGuardTest extends TestCase
{
    /** @var string */
    private $compileDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->compileDir = sys_get_temp_dir() . '/coresync-smarty-host-' . getmypid();
        if (!is_dir($this->compileDir)) {
            mkdir($this->compileDir, 0777, true);
        }
    }

    /**
     * @return array<string, array{0:string}>
     */
    public function productTemplates(): array
    {
        $cases = [];
        foreach (glob(dirname(__DIR__, 4) . '/design/*/html/product.tpl') ?: [] as $path) {
            $theme = basename(dirname(dirname($path)));
            $cases[$theme] = [$path];
        }

        return $cases;
    }

    /**
     * @dataProvider productTemplates
     */
    public function testProductPageExpressionsSurviveProductWithoutImages(string $path): void
    {
        $source = (string) file_get_contents($path);

        // Каждое живое выражение над $product->images: от `$product->images|` до конца smarty-тега.
        // Даёт и `count == 1`, и `count > 4`, и голый `count` из {assign}.
        preg_match_all('/\$product->images\|[^}]*/', $source, $matches);
        $expressions = array_values(array_unique(array_map('trim', $matches[0])));

        $this->assertNotEmpty(
            $expressions,
            'в ' . basename(dirname(dirname($path))) . '/product.tpl нет выражений над $product->images — '
                . 'проверь регулярку, иначе тест зелен вхолостую'
        );

        $product = new \stdClass();
        $product->images = null; // товар в окне догоняющей фазы картинок

        foreach ($expressions as $expr) {
            $smarty = new \Smarty();
            $smarty->setCompileDir($this->compileDir);
            $smarty->setCacheDir($this->compileDir);
            $smarty->assign('product', $product);

            // Выражение живёт в булевом контексте — ровно как в теме ({if …} / {assign …}).
            $rendered = $smarty->fetch('string:{if ' . $expr . '}yes{else}no{/if}');

            $this->assertContains(
                $rendered,
                ['yes', 'no'],
                'выражение `' . $expr . '` в ' . $path . ' не пережило товар без картинок'
            );
        }
    }
}
