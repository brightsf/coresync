<?php

namespace Tests\Modules\Format\CoreSync;

use Okay\Modules\Format\CoreSync\Core\Exceptions\ManifestException;
use Okay\Modules\Format\CoreSync\Core\ProductV3Validator;
use Okay\Modules\Format\CoreSync\Core\ProductV4Validator;
use Okay\Modules\Format\CoreSync\Core\ProductV5Validator;
use Okay\Modules\Format\CoreSync\Core\VariantIdentifiersStore;
use Okay\Modules\Format\CoreSync\Extenders\VariantIdentifiersProductExtender;
use PHPUnit\Framework\TestCase;

final class VariantIdentifiersContractTest extends TestCase
{
    public function testAcceptedProductRowPreservesPairAndLegacyRow(): void
    {
        $fixture = $this->fixture();
        $legacy = $fixture['product_row'];
        $this->assertSame($legacy, $this->validate($fixture, $legacy));

        foreach (['10016708', null] as $code) {
            $row = $legacy;
            $row['data']['variants'][0]['external_id'] = '123';
            $row['data']['variants'][0]['sku'] = 'PD10016708';
            $row['data']['variants'][0]['variant_sku'] = 'DAB-JET-102';
            $row['data']['variants'][0]['variant_code'] = $code;
            $this->assertSame($row, $this->validate($fixture, $row));
        }
    }

    /** @dataProvider invalidVariantIdentifiers */
    public function testMalformedPairIsRejected(array $fields): void
    {
        $fixture = $this->fixture();
        $row = $fixture['product_row'];
        $row['data']['variants'][0] += $fields;
        $this->expectException(ManifestException::class);
        $this->validate($fixture, $row);
    }

    public function invalidVariantIdentifiers(): array
    {
        return [
            'sku only' => [['variant_sku' => 'DAB-JET-102']],
            'code only' => [['variant_code' => null]],
            'empty sku' => [['variant_sku' => '', 'variant_code' => null]],
            'numeric code' => [['variant_sku' => 'DAB-JET-102', 'variant_code' => 10016708]],
            'empty code' => [['variant_sku' => 'DAB-JET-102', 'variant_code' => '']],
            'embedded null' => [['variant_sku' => "DAB\0JET", 'variant_code' => null]],
        ];
    }

    public function testV4AndV5AcceptIdentifiersOverTheVendoredBaseSchema(): void
    {
        $fixture = $this->fixture();
        $row = $fixture['product_row'];
        $row['data']['feature_values'] = [];
        $row['data']['documents'] = [];
        $row['data']['variants'][0]['variant_sku'] = 'DAB-JET-102';
        $row['data']['variants'][0]['variant_code'] = null;

        foreach ([new ProductV4Validator(), new ProductV5Validator()] as $validator) {
            $this->assertSame($row, $validator->validate(
                $row,
                $fixture['product_content_languages'],
                array_column($fixture['satellite_languages'], 'id', 'href_lang'),
                [],
                (string) json_encode($row)
            ));
        }
    }

    public function testProductHookProvidesBothSourceValuesForEachVariant(): void
    {
        $store = $this->createMock(VariantIdentifiersStore::class);
        $store->expects($this->once())->method('forVariants')->with([1, 2, 3])->willReturn([
            1 => ['variant_sku' => 'SAME', 'variant_code' => 'SAME'],
            2 => ['variant_sku' => 'MPN-2', 'variant_code' => null],
        ]);
        $product = (object) ['variants' => [
            1 => (object) ['id' => 1, 'sku' => 'CHANNEL-SAME'],
            2 => (object) ['id' => 2, 'sku' => 'CHANNEL-MPN-2'],
            3 => (object) ['id' => 3, 'sku' => 'LEGACY-3'],
        ]];
        $this->assertSame($product, (new VariantIdentifiersProductExtender($store))->attachVariantIdentifiers($product));
        $this->assertSame('SAME', $product->variants[1]->coresync_variant_sku);
        $this->assertSame('SAME', $product->variants[1]->coresync_variant_code);
        $this->assertSame('MPN-2', $product->variants[2]->coresync_variant_sku);
        $this->assertNull($product->variants[2]->coresync_variant_code);
        $this->assertSame('CHANNEL-SAME', $product->variants[1]->sku);
        $this->assertFalse(property_exists($product->variants[3], 'coresync_variant_sku'));
    }

    private function fixture(): array
    {
        return json_decode((string) file_get_contents((string) getenv('SATELLITE_I18N_CONTRACT')), true);
    }

    private function validate(array $fixture, array $row): array
    {
        return (new ProductV3Validator())->validate(
            $row,
            $fixture['product_content_languages'],
            array_column($fixture['satellite_languages'], 'id', 'href_lang'),
            (string) json_encode($row)
        );
    }
}
