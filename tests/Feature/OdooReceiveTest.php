<?php

namespace Tests\Feature;

use App\Connectors\ConnectorException;
use Tests\Support\FakeOdoo;
use Tests\TestCase;

/** Odoo as a target for stock (a first count in a warehouse) and shipments (a note on the order). */
class OdooReceiveTest extends TestCase
{
    private function stock(array $overrides = []): array
    {
        return $overrides + ['source_ref' => 's1', 'sku' => 'MUG', 'name' => 'Mug', 'quantity' => 7.0];
    }

    private function odoo(array $products = [], array $extra = []): array
    {
        return $extra + [
            'stock.warehouse' => [['id' => 1, 'name' => 'Main', 'lot_stock_id' => [6, 'WH/Stock']]],
            'product.product' => $products ?: [['id' => 10, 'default_code' => 'MUG', 'qty_available' => 0.0, 'is_storable' => true]],
            'stock.quant' => [],
        ];
    }

    private const MAP = ['warehouse' => '1'];

    public function test_odoo_can_receive_everything_and_asks_which_warehouse_gets_the_stock(): void
    {
        $c = FakeOdoo::connector($this->odoo());

        $this->assertSame(['products', 'inventory', 'orders', 'fulfilment'], $c->writableEntities());
        $fields = $c->mappingFields(['products', 'inventory']);
        $this->assertSame(['tax_code', 'warehouse'], array_column($fields, 'key'));
        $this->assertTrue($fields[1]['required']);
        $this->assertSame('warehouses', $fields[1]['lookup']);
        $this->assertSame([], $c->mappingFields(['orders']));
        $this->assertSame(['warehouse'], array_column($c->mappingFields(['inventory']), 'key'));
    }

    public function test_the_stock_plan_decides_per_line(): void
    {
        $c = FakeOdoo::connector($this->odoo([
            ['id' => 10, 'default_code' => 'MUG', 'qty_available' => 0.0, 'is_storable' => true],
            ['id' => 11, 'default_code' => 'HAS', 'qty_available' => 12.0, 'is_storable' => true],
            ['id' => 12, 'default_code' => 'UNTRACKED', 'qty_available' => 0.0, 'is_storable' => false],
        ]), $fake);

        $plan = $c->plan('inventory', [
            $this->stock(),
            $this->stock(['source_ref' => 's2', 'sku' => 'HAS']),
            $this->stock(['source_ref' => 's3', 'sku' => 'UNTRACKED']),
            $this->stock(['source_ref' => 's4', 'sku' => 'NOPE']),
            $this->stock(['source_ref' => 's5', 'sku' => '']),
            $this->stock(['source_ref' => 's6', 'quantity' => -2.0]),
            $this->stock(['source_ref' => 's7', 'quantity' => null]),
        ], self::MAP);

        $this->assertSame(['create', 'skip', 'fail', 'fail', 'fail', 'fail', 'fail'], array_column($plan, 'action'));
        $this->assertSame('Already has 12 in stock in WH/Stock.', $plan['s2']['reason']);
        $this->assertSame('Odoo is not tracking inventory for this product.', $plan['s3']['reason']);
        $this->assertTrue($plan['s4']['missing_product'], 'lets the engine accept it when this transfer creates the product');
        $this->assertStringContainsString('no SKU', $plan['s5']['reason']);
        $this->assertStringContainsString('negative', $plan['s6']['reason']);
        $this->assertSame(['location' => 6], $fake->options['product.product']['context'], 'on-hand is asked for the warehouse, not the whole company');
    }

    public function test_a_stock_plan_needs_a_warehouse_that_exists(): void
    {
        $c = FakeOdoo::connector($this->odoo());
        try {
            $c->plan('inventory', [$this->stock()], []);
            $this->fail('no warehouse chosen');
        } catch (ConnectorException $e) {
            $this->assertSame('Choose which Odoo warehouse should receive the stock.', $e->getMessage());
        }

        $this->expectException(ConnectorException::class);
        $this->expectExceptionMessage('could not be found');
        $c->plan('inventory', [$this->stock()], ['warehouse' => '99']);
    }

    public function test_stock_is_counted_in_at_the_warehouse_location(): void
    {
        $c = FakeOdoo::connector($this->odoo(), $fake);
        $c->plan('inventory', [$this->stock()], self::MAP);

        $id = $c->create('inventory', $this->stock(), self::MAP);

        [$create] = $fake->executedWith('create', 'stock.quant');
        $this->assertSame(['product_id' => 10, 'location_id' => 6, 'inventory_quantity' => 7.0], $create['args'][0]);
        $this->assertSame(['inventory_mode' => true], $create['kwargs']['context']);
        $this->assertCount(1, $fake->executedWith('action_apply_inventory'));
        $this->assertSame('100', $id);
    }

    public function test_an_apply_error_is_fine_when_the_stock_is_there_and_an_error_when_it_is_not(): void
    {
        // Odoo applies the count but answers with something XML-RPC cannot carry.
        $c = FakeOdoo::connector($this->odoo(), $fake);
        $fake->applyFails = true;
        $fake->onApply = function () use ($fake) { $fake->db['product.product'][0]['qty_available'] = 7.0; };
        $this->assertSame('100', $c->create('inventory', $this->stock(), self::MAP));

        // The same error with no stock to show for it is a real failure.
        $c = FakeOdoo::connector($this->odoo(), $fake);
        $fake->applyFails = true;
        $this->expectException(ConnectorException::class);
        $c->create('inventory', $this->stock(), self::MAP);
    }

    public function test_stock_for_a_product_that_cannot_hold_stock_is_refused_not_forced(): void
    {
        $c = FakeOdoo::connector($this->odoo([['id' => 12, 'default_code' => 'UNTRACKED', 'qty_available' => 0.0, 'is_storable' => false]]), $fake);

        try {
            $c->create('inventory', $this->stock(['sku' => 'UNTRACKED']), self::MAP);
            $this->fail('should refuse');
        } catch (ConnectorException $e) {
            $this->assertSame('Odoo is not tracking inventory for this product.', $e->getMessage());
        }
        $this->assertSame([], $fake->executedWith('create', 'stock.quant'), 'nothing was written');
    }

    /**
     * What each version really says about the fields (from Odoo's source): the "Storable Product" choice and
     * "Track inventory" are both added by the Inventory app.
     *
     * @return array<string,array{0:list<string>,1:array<string,list<string>>,2:array<string,mixed>}>
     */
    public static function odooVersions(): array
    {
        return [
            '18 and later with Inventory' => [['type', 'is_storable'], ['type' => ['consu', 'service', 'combo']], ['type' => 'consu', 'is_storable' => true]],
            '18 and later without Inventory' => [['type'], ['type' => ['consu', 'service', 'combo']], []],
            '16 or 17 with Inventory' => [['type', 'detailed_type'], ['type' => ['consu', 'service', 'product'], 'detailed_type' => ['consu', 'service', 'product']], ['detailed_type' => 'product']],
            '16 or 17 without Inventory' => [['type', 'detailed_type'], ['type' => ['consu', 'service'], 'detailed_type' => ['consu', 'service']], []],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('odooVersions')]
    public function test_a_new_product_can_hold_stock_whatever_the_odoo_version(array $fields, array $choices, array $expected): void
    {
        $c = FakeOdoo::connector($this->odoo(), $fake);
        $fake->fields = ['product.template' => $fields];
        foreach ($choices as $field => $values) {
            $fake->selections["product.template.{$field}"] = $values;
        }

        $c->create('products', ['name' => 'Mug', 'sku' => 'MUG', 'price' => 5.0]);

        $values = $fake->executedWith('create', 'product.template')[0]['args'][0];
        $this->assertEquals($expected, array_intersect_key($values, array_flip(['type', 'detailed_type', 'is_storable'])),
            'only what this version offers is ever asked for');
        $this->assertSame('Mug', $values['name']);
    }

    public function test_on_odoo_16_and_17_stock_tracking_is_read_from_the_product_type(): void
    {
        $c = FakeOdoo::connector($this->odoo([
            ['id' => 10, 'default_code' => 'MUG', 'qty_available' => 0.0, 'type' => 'product'],
            ['id' => 11, 'default_code' => 'CONSUMABLE', 'qty_available' => 0.0, 'type' => 'consu'],
        ]), $fake);
        $fake->fields = ['product.product' => ['type']];

        $plan = $c->plan('inventory', [$this->stock(), $this->stock(['source_ref' => 's2', 'sku' => 'CONSUMABLE'])], self::MAP);

        $this->assertSame('create', $plan['s1']['action']);
        $this->assertSame('Odoo is not tracking inventory for this product.', $plan['s2']['reason']);
    }

    // ── Shipments ────────────────────────────────────────────────────────

    private function orders(array $extra = []): array
    {
        return $extra + [
            'sale.order' => [
                ['id' => 1, 'name' => 'S00001', 'client_order_ref' => 'SHOP-1001'],
                ['id' => 2, 'name' => 'S00002', 'client_order_ref' => false],
                ['id' => 3, 'name' => 'S00003', 'client_order_ref' => 'SHOP-1003'],
                ['id' => 4, 'name' => 'S00004', 'client_order_ref' => 'SHOP-1004'],
            ],
            'stock.picking' => [['id' => 7, 'sale_id' => [3, 'S00003'], 'picking_type_code' => 'outgoing', 'state' => 'done']],
            'mail.message' => [['id' => 9, 'model' => 'sale.order', 'res_id' => 4, 'body' => '<p>Shipped. Moved by Free Sync Wizard.</p>']],
        ];
    }

    private function ship(string $ref, array $extra = []): array
    {
        return $extra + ['source_ref' => 'sh-'.$ref, 'order_reference' => $ref, 'date' => '2026-11-20 10:00:00', 'carrier' => 'DHL', 'tracking' => 'TRK1'];
    }

    public function test_the_shipment_plan_finds_orders_by_either_number_and_knows_what_is_shipped(): void
    {
        $c = FakeOdoo::connector($this->orders());

        $plan = $c->plan('fulfilment', [
            $this->ship('SHOP-1001'),   // the number it arrived with
            $this->ship('S00002'),      // Odoo's own number
            $this->ship('SHOP-1003'),   // a delivery is already done
            $this->ship('SHOP-1004'),   // this wizard already noted it
            $this->ship('NOPE-1'),
            ['source_ref' => 'x', 'order_reference' => ''],
        ]);

        $this->assertSame(['create', 'create', 'skip', 'skip', 'fail', 'fail'], array_column($plan, 'action'));
        $this->assertSame('This order is already marked as shipped.', $plan['sh-SHOP-1003']['reason']);
        $this->assertTrue($plan['sh-NOPE-1']['missing_order'], 'lets the engine accept it when this transfer creates the order');
    }

    public function test_a_shipment_is_an_internal_note_and_changes_nothing_else(): void
    {
        $c = FakeOdoo::connector($this->orders(), $fake);
        $ship = $this->ship('SHOP-1001');
        $c->plan('fulfilment', [$ship]);

        $id = $c->create('fulfilment', $ship);

        $this->assertSame('1', $id);
        $this->assertSame([], array_merge($fake->executedWith('write'), $fake->executedWith('action_confirm'), $fake->executedWith('button_validate')), 'no status, delivery or stock change');
        [$post] = $fake->executedWith('message_post', 'sale.order');
        $this->assertSame([[1]], $post['args']);
        $this->assertSame('mail.mt_note', $post['kwargs']['subtype_xmlid'], 'an internal note: the customer is not emailed');
        $this->assertSame('Shipped on 2026-11-20 with DHL. Tracking number: TRK1. Moved by Free Sync Wizard.', $post['kwargs']['body'], 'plain text: Odoo escapes it itself');
    }

    public function test_text_from_another_system_goes_in_as_plain_text_never_as_markup(): void
    {
        $c = FakeOdoo::connector($this->orders(), $fake);
        $ship = $this->ship('SHOP-1001', ['carrier' => '<script>alert(1)</script>']);
        $c->plan('fulfilment', [$ship]);
        $c->create('fulfilment', $ship);

        // A plain string is escaped by Odoo when it stores the note, so it can never run as HTML.
        $body = $fake->executedWith('message_post')[0]['kwargs']['body'];
        $this->assertStringStartsWith('Shipped', $body);
        $this->assertStringNotContainsString('<p>', $body, 'no markup of our own, so nothing is escaped twice');
    }

    public function test_odoo_16_shows_notes_as_html_so_the_text_is_escaped_there(): void
    {
        foreach (['16.0', '16.0+e', '15.0'] as $version) {
            $c = FakeOdoo::connector($this->orders(), $fake);
            $fake->serverVersion = $version;
            $ship = $this->ship('SHOP-1001', ['carrier' => '<img src=x onerror=alert(1)>', 'tracking' => 'A&B']);
            $c->plan('fulfilment', [$ship]);
            $c->create('fulfilment', $ship);

            $body = $fake->executedWith('message_post')[0]['kwargs']['body'];
            $this->assertStringNotContainsString('<img', $body, $version);
            $this->assertStringContainsString('&lt;img src=x', $body, $version);
            $this->assertStringContainsString('A&amp;B', $body, $version);
            $this->assertStringContainsString('Moved by Free Sync Wizard', $body, 'still recognised as already shipped');
        }
    }

    public function test_later_odoo_versions_get_plain_text_so_nothing_is_escaped_twice(): void
    {
        foreach (['17.0', 'saas~17.4', '18.0', '20.0', ''] as $version) {
            $c = FakeOdoo::connector($this->orders(), $fake);
            $fake->serverVersion = $version;
            $ship = $this->ship('SHOP-1001', ['tracking' => 'A&B']);
            $c->plan('fulfilment', [$ship]);
            $c->create('fulfilment', $ship);

            $this->assertStringContainsString('A&B', $fake->executedWith('message_post')[0]['kwargs']['body'], $version ?: 'unknown');
        }
    }

    public function test_an_order_in_another_currency_still_goes_in_and_says_its_numbers_are_not_converted(): void
    {
        $c = FakeOdoo::connector($this->orders([
            'res.users' => [['id' => 1, 'company_id' => [9, 'Other Co']], ['id' => 2, 'company_id' => [1, 'My Co']]],
            'res.company' => [['id' => 9, 'currency_id' => [3, 'EUR']], ['id' => 1, 'currency_id' => [20, 'INR']]],
        ]), $fake);

        $order = fn (string $ref, string $number, ?string $currency) => ['source_ref' => $ref, 'reference' => $number, 'currency' => $currency,
            'lines' => [['sku' => 'A', 'name' => 'Mug', 'quantity' => 1, 'price' => 23]]];
        $plan = $c->plan('orders', [$order('1', 'N-1', 'USD'), $order('2', 'N-2', 'INR'), $order('3', 'N-3', null), $order('4', 'SHOP-1001', 'USD')]);

        $this->assertSame(['create', 'create', 'create', 'skip'], array_column($plan, 'action'), 'a warning, not a refusal');
        $this->assertSame("Not converted: orders in USD keep the same numbers but show as INR, your Odoo company's currency, so check their values. Each order's note keeps the original total.", $plan['1']['reason']);
        $this->assertNull($plan['2']['reason'], 'the signed-in user\'s company, not another one');
        $this->assertNull($plan['3']['reason']);
        $this->assertStringNotContainsString('Not converted', $plan['4']['reason']);
        $this->assertSame(1, count(array_keys($fake->calls, 'res.company', true)), 'asked once');
    }

    public function test_a_shipment_for_a_missing_order_is_refused(): void
    {
        $c = FakeOdoo::connector($this->orders(), $fake);

        $this->expectException(ConnectorException::class);
        $this->expectExceptionMessage('No order with this number exists in Odoo');
        $c->create('fulfilment', $this->ship('NOPE-1'));
    }

    public function test_without_the_inventory_app_an_order_is_simply_not_shipped_yet(): void
    {
        $db = $this->orders();
        unset($db['stock.picking']);   // no deliveries to look at
        $plan = FakeOdoo::connector($db)->plan('fulfilment', [$this->ship('SHOP-1003')]);

        $this->assertSame('create', $plan['sh-SHOP-1003']['action']);
    }
}
