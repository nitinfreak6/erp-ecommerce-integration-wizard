<?php

namespace Tests\Feature;

use Tests\Support\FakeOdoo;
use Tests\TestCase;

/**
 * Odoo bundles: kits (Manufacturing "Kit" bills of materials) and combo products (Odoo 18+).
 * Odoo is replaced by an in-memory fake, so no network is used.
 */
class OdooBundleTest extends TestCase
{
    private ?FakeOdoo $odoo = null;

    /** A product.product row (a variant, or a product without variants). */
    private function product(int $id, int $templateId, string $name, ?string $sku, array $extra = []): array
    {
        return $extra + ['id' => $id, 'name' => $name, 'default_code' => $sku ?? false, 'type' => 'consu', 'lst_price' => 10.0, 'standard_price' => 4.0,
            'barcode' => false, 'weight' => 0, 'description_sale' => false, 'categ_id' => false, 'active' => true, 'sale_ok' => true,
            'product_tmpl_id' => [$templateId, $name], 'product_template_variant_value_ids' => [], 'qty_available' => 0.0];
    }

    /** The parts every test uses: Mug (product 101) and Poster (102). */
    private function parts(): array
    {
        return [
            $this->product(101, 1, 'Mug', 'MUG', ['qty_available' => 12.0]),
            $this->product(102, 2, 'Poster', 'POSTER', ['qty_available' => 7.0]),
        ];
    }

    public function test_a_combo_product_is_flagged_and_its_choices_are_listed(): void
    {
        $db = [
            'product.product' => [...$this->parts(), $this->product(104, 4, 'Gift Box', 'GIFT-COMBO', ['type' => 'combo', 'description_sale' => 'A box.'])],
            'product.template' => [['id' => 4, 'combo_ids' => [9]]],
            'product.combo.item' => [
                ['id' => 1, 'combo_id' => [9, 'Pick one'], 'product_id' => [101, '[MUG] Mug']],
                ['id' => 2, 'combo_id' => [9, 'Pick one'], 'product_id' => [102, '[POSTER] Poster']],
            ],
            'mrp.bom' => [],
        ];
        [$mug, $poster, $box] = FakeOdoo::connector($db)->fetch('products', 10);

        $this->assertArrayNotHasKey('bundle', $mug, 'an ordinary product is untouched');
        $this->assertArrayNotHasKey('note', $mug);

        $this->assertSame('combo', $box['bundle']);
        $this->assertSame([['sku' => 'MUG', 'name' => 'Mug', 'quantity' => 1.0], ['sku' => 'POSTER', 'name' => 'Poster', 'quantity' => 1.0]], $box['components']);
        $this->assertSame("A box.\n\nChoose from: Mug, Poster", $box['description']);
        $this->assertStringContainsString('Combo product', $box['note']);
    }

    public function test_a_kit_lists_its_parts_with_quantities(): void
    {
        $db = [
            'product.product' => [...$this->parts(), $this->product(103, 3, 'Gift Set', 'SET-KIT')],
            'mrp.bom' => [['id' => 50, 'type' => 'phantom', 'active' => true, 'product_tmpl_id' => [3, 'Gift Set'], 'bom_line_ids' => [71, 72]]],
            'mrp.bom.line' => [
                ['id' => 71, 'bom_id' => [50, 'x'], 'product_id' => [101, '[MUG] Mug'], 'product_qty' => 2.0],
                ['id' => 72, 'bom_id' => [50, 'x'], 'product_id' => [102, '[POSTER] Poster'], 'product_qty' => 1.0],
            ],
        ];
        [, , $kit] = FakeOdoo::connector($db)->fetch('products', 10);

        $this->assertSame('kit', $kit['bundle']);
        $this->assertSame('Includes: 2 × Mug, Poster', $kit['description']);
        $this->assertSame(2.0, $kit['components'][0]['quantity']);
        $this->assertStringContainsString('Bundle (kit)', $kit['note']);
    }

    public function test_an_odoo_17_combo_reads_its_choices_from_point_of_sale(): void
    {
        $db = [
            'product.product' => [...$this->parts(), $this->product(104, 4, 'Gift Box', 'GIFT-COMBO', ['type' => 'combo'])],
            'product.template' => [['id' => 4, 'combo_ids' => [9]]],
            // Odoo 17 has no product.combo.item: asking for it throws, as a missing model does.
            'pos.combo.line' => [
                ['id' => 1, 'combo_id' => [9, 'Pick one'], 'product_id' => [101, '[MUG] Mug']],
                ['id' => 2, 'combo_id' => [9, 'Pick one'], 'product_id' => [102, '[POSTER] Poster']],
            ],
            'mrp.bom' => [],
        ];

        $box = FakeOdoo::connector($db)->fetch('products', 10)[2];

        $this->assertSame('combo', $box['bundle']);
        $this->assertSame(['MUG', 'POSTER'], array_column($box['components'], 'sku'));
    }

    public function test_a_combo_whose_contents_cannot_be_read_does_not_stop_the_product_read(): void
    {
        $db = [
            'product.product' => [...$this->parts(), $this->product(104, 4, 'Gift Box', 'GIFT-COMBO', ['type' => 'combo'])],
            'product.template' => [['id' => 4, 'combo_ids' => [9]]],
            'mrp.bom' => [],
        ];

        $records = FakeOdoo::connector($db)->fetch('products', 10);

        $this->assertCount(3, $records);
        $this->assertSame('combo', $records[2]['bundle']);
        $this->assertSame([], $records[2]['components']);
        $this->assertStringContainsString('Combo product', $records[2]['note']);
    }

    public function test_a_long_kit_description_is_capped(): void
    {
        $lines = $products = [];
        foreach (range(1, 12) as $i) {
            $lines[] = ['id' => 300 + $i, 'bom_id' => [50, 'x'], 'product_id' => [400 + $i, "[P{$i}] Part {$i}"], 'product_qty' => 1.0];
            $products[] = $this->product(400 + $i, 100 + $i, "Part {$i}", "P{$i}");
        }
        $db = [
            'product.product' => [$this->product(200, 3, 'Big Kit', 'KIT'), ...$products],
            'mrp.bom' => [['id' => 50, 'type' => 'phantom', 'active' => true, 'product_tmpl_id' => [3, 'Big Kit'], 'bom_line_ids' => array_column($lines, 'id')]],
            'mrp.bom.line' => $lines,
        ];
        [$kit] = FakeOdoo::connector($db)->fetch('products', 1);

        $this->assertCount(12, $kit['components'], 'all parts are kept on the record');
        $this->assertStringEndsWith('Part 8 and 4 more', $kit['description'], 'the text shows eight and says how many more');
    }

    public function test_without_the_manufacturing_app_products_still_read_and_are_not_asked_again(): void
    {
        $connector = FakeOdoo::connector(['product.product' => $this->parts()], $odoo);   // no 'mrp.bom' model

        $first = $connector->fetch('products', 10);
        $connector->fetch('products', 10, 0);

        $this->assertCount(2, $first);
        $this->assertArrayNotHasKey('bundle', $first[0]);
        $this->assertSame(1, count(array_filter($odoo->calls, fn ($c) => $c === 'mrp.bom')), 'the missing app is looked up once');
    }

    public function test_kit_stock_is_counted_from_the_parts_and_added_after_real_stock(): void
    {
        $db = [
            'product.product' => [...$this->parts(), $this->product(103, 3, 'Gift Set', 'SET-KIT', ['qty_available' => 6.9])],
            'mrp.bom' => [['id' => 50, 'type' => 'phantom', 'active' => true, 'product_tmpl_id' => [3, 'Gift Set'], 'bom_line_ids' => []]],
            'stock.quant' => [
                ['id' => 1, 'product_id' => [101, '[MUG] Mug'], 'location_id' => [8, 'WH/Stock'], 'quantity' => 12.0],
                ['id' => 2, 'product_id' => [102, '[POSTER] Poster'], 'location_id' => [8, 'WH/Stock'], 'quantity' => 7.0],
            ],
        ];
        $c = FakeOdoo::connector($db);

        $this->assertSame(3, $c->count('inventory'), 'two stock lines plus the kit');

        $all = $c->fetch('inventory', 10);
        $this->assertSame(['MUG', 'POSTER', 'SET-KIT'], array_column($all, 'sku'));
        $this->assertSame(6.0, $all[2]['quantity'], '6.9 complete kits is 6, never rounded up');
        $this->assertSame('kit', $all[2]['bundle']);
        $this->assertSame('kit:103', $all[2]['source_ref']);

        // Paging: a page that stops inside the real stock has no kit; a later page starts at the kit.
        $this->assertSame(['MUG'], array_column($c->fetch('inventory', 1, 0), 'sku'));
        $this->assertSame(['POSTER'], array_column($c->fetch('inventory', 1, 1), 'sku'));
        $this->assertSame(['SET-KIT'], array_column($c->fetch('inventory', 1, 2), 'sku'));
        $this->assertSame(['POSTER', 'SET-KIT'], array_column($c->fetch('inventory', 5, 1), 'sku'));
    }

    public function test_every_variant_of_a_kit_gets_its_own_stock_line(): void
    {
        $db = [
            'product.product' => [
                $this->product(201, 3, 'Set', 'SET-S', ['qty_available' => 4.0]),
                $this->product(202, 3, 'Set', 'SET-M', ['qty_available' => 2.0]),
            ],
            'mrp.bom' => [['id' => 50, 'type' => 'phantom', 'active' => true, 'product_tmpl_id' => [3, 'Set'], 'bom_line_ids' => []]],
            'stock.quant' => [],
        ];
        $c = FakeOdoo::connector($db);

        $this->assertSame(2, $c->count('inventory'));
        $this->assertSame(['SET-S' => 4.0, 'SET-M' => 2.0], array_column($c->fetch('inventory', 10), 'quantity', 'sku'));
    }

    public function test_stock_is_unchanged_when_there_are_no_kits(): void
    {
        $db = [
            'mrp.bom' => [],
            'stock.quant' => [['id' => 1, 'product_id' => [101, '[MUG] Mug'], 'location_id' => [8, 'WH/Stock'], 'quantity' => 12.0]],
            'product.product' => $this->parts(),
        ];
        $c = FakeOdoo::connector($db);

        $this->assertSame(1, $c->count('inventory'));
        $this->assertSame(['MUG'], array_column($c->fetch('inventory', 10), 'sku'));
    }

    public function test_an_unsellable_kit_is_left_out_of_stock(): void
    {
        $db = [
            'product.product' => [$this->product(103, 3, 'Gift Set', 'SET-KIT', ['sale_ok' => false, 'qty_available' => 5.0])],
            'mrp.bom' => [['id' => 50, 'type' => 'phantom', 'active' => true, 'product_tmpl_id' => [3, 'Gift Set'], 'bom_line_ids' => []]],
            'stock.quant' => [],
        ];

        $this->assertSame(0, FakeOdoo::connector($db)->count('inventory'));
    }
}
