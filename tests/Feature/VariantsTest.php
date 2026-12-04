<?php

namespace Tests\Feature;

use App\Connectors\Support\Variants;
use Tests\Support\FakeOdoo;
use Tests\TestCase;

/** Products with sizes or colours: one record per variant, each with its own SKU, price and name. */
class VariantsTest extends TestCase
{
    private function row(int $id, int $templateId, string $name, ?string $sku, float $price, array $valueIds = [], array $extra = []): array
    {
        return $extra + ['id' => $id, 'name' => $name, 'default_code' => $sku ?? false, 'type' => 'consu', 'lst_price' => $price, 'standard_price' => 4.0,
            'barcode' => false, 'weight' => 0, 'description_sale' => false, 'categ_id' => false, 'active' => true, 'sale_ok' => true,
            'product_tmpl_id' => [$templateId, $name], 'product_template_variant_value_ids' => $valueIds];
    }

    private function odoo(array $extra = []): array
    {
        return $extra + [
            'product.product' => [
                $this->row(1, 1, 'Mug', 'MUG', 9.5),
                $this->row(2, 2, 'Hoodie', 'HOODIE-S', 40.0, [11]),
                $this->row(3, 2, 'Hoodie', 'HOODIE-M', 42.0, [12]),
                $this->row(4, 2, 'Hoodie', null, 40.0, [13]),
                $this->row(5, 3, 'Tee', 'TEE-M-RED', 20.0, [14, 15]),
            ],
            'product.template.attribute.value' => [
                ['id' => 11, 'name' => 'S', 'attribute_id' => [1, 'Size']], ['id' => 12, 'name' => 'M', 'attribute_id' => [1, 'Size']], ['id' => 13, 'name' => 'L', 'attribute_id' => [1, 'Size']],
                ['id' => 14, 'name' => 'Medium', 'attribute_id' => [2, 'Fit']], ['id' => 15, 'name' => 'Red', 'attribute_id' => [3, 'Colour']],
            ],
            'mrp.bom' => [],
        ];
    }

    public function test_odoo_reads_one_record_per_variant_with_its_own_sku_price_and_name(): void
    {
        $records = FakeOdoo::connector($this->odoo())->fetch('products', 10);

        $this->assertSame(['MUG', 'HOODIE-S', 'HOODIE-M', null, 'TEE-M-RED'], array_column($records, 'sku'));
        $this->assertSame(['Mug', 'Hoodie - S', 'Hoodie - M', 'Hoodie - L', 'Tee - Medium, Red'], array_column($records, 'name'));
        $this->assertSame([9.5, 40.0, 42.0, 40.0, 20.0], array_column($records, 'price'), 'the price is the variant\'s, extras included');
        $this->assertSame(['1', '2', '3', '4', '5'], array_column($records, 'source_ref'), 'a record per variant, so refs do not collide');
    }

    public function test_odoo_variants_say_which_product_they_belong_to(): void
    {
        $records = FakeOdoo::connector($this->odoo())->fetch('products', 10);

        $this->assertArrayNotHasKey('group', $records[0], 'an ordinary product has no group');
        $this->assertSame(['ref' => 'odoo:2', 'title' => 'Hoodie', 'size' => 3, 'options' => ['Size' => 'S']], $records[1]['group']);
        $this->assertSame(['Size' => 'L'], $records[3]['group']['options']);
        $this->assertSame('odoo:2', $records[2]['group']['ref']);
        $this->assertSame(['Fit' => 'Medium', 'Colour' => 'Red'], $records[4]['group']['options']);
        $this->assertSame(1, $records[4]['group']['size'], 'a product whose only variant is this one is not groupable');
        $this->assertNull(Variants::groupOf($records[4]));
        $this->assertNotNull(Variants::groupOf($records[1]));
    }

    public function test_an_ordinary_product_is_not_a_variant(): void
    {
        [$mug, $small] = FakeOdoo::connector($this->odoo())->fetch('products', 2);

        $this->assertArrayNotHasKey('variant', $mug);
        $this->assertArrayNotHasKey('note', $mug);
        $this->assertSame('S', $small['variant']);
        $this->assertSame(Variants::NOTE, $small['note']);
    }

    public function test_the_product_count_counts_variants_and_paging_works(): void
    {
        $c = FakeOdoo::connector($this->odoo());

        $this->assertSame(5, $c->count('products'));
        $this->assertSame(['HOODIE-M', null], array_column($c->fetch('products', 2, 2), 'sku'));
    }

    public function test_a_variant_without_a_sku_fails_with_a_message_that_says_so(): void
    {
        $records = FakeOdoo::connector($this->odoo())->fetch('products', 10);
        $plan = FakeOdoo::connector(['product.product' => []])->plan('products', $records);   // an empty target

        $this->assertSame('create', $plan['2']['action']);
        $this->assertSame('fail', $plan['4']['action']);
        $this->assertSame('This variant has no SKU, so we cannot tell whether it already exists. Every variant needs its own SKU.', $plan['4']['reason']);
        $this->assertStringContainsString('Give it a SKU', app(\App\Services\FixList::class)->suggest($plan['4']['reason'], 'Odoo', 'Shopify'));
    }

    public function test_a_product_without_variants_keeps_the_old_no_sku_message(): void
    {
        $records = FakeOdoo::connector(['product.product' => [$this->row(1, 1, 'Mug', null, 9.5)], 'mrp.bom' => []])->fetch('products', 5);

        $this->assertSame('The product has no SKU, so we cannot tell whether it already exists.', FakeOdoo::connector(['product.product' => []])->plan('products', $records)['1']['reason']);
    }

    public function test_a_variant_that_is_also_a_bundle_carries_both_notes(): void
    {
        $db = $this->odoo([
            'mrp.bom' => [['id' => 50, 'type' => 'phantom', 'active' => true, 'product_tmpl_id' => [2, 'Hoodie'], 'bom_line_ids' => [71]]],
            'mrp.bom.line' => [['id' => 71, 'bom_id' => [50, 'x'], 'product_id' => [1, '[MUG] Mug'], 'product_qty' => 1.0]],
        ]);
        $records = FakeOdoo::connector($db)->fetch('products', 10);

        $this->assertStringContainsString('Bundle (kit)', $records[1]['note']);
        $this->assertStringContainsString('Variant.', $records[1]['note']);
        $this->assertSame('Hoodie - S', $records[1]['name']);
    }
}
