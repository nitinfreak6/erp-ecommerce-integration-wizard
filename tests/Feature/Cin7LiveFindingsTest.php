<?php

namespace Tests\Feature;

use App\Connectors\Cin7\Cin7Connector;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\FakeOdoo;
use Tests\TestCase;

/** What the first run against a real Cin7 Core account showed, and the faked tests before it could not. */
class Cin7LiveFindingsTest extends TestCase
{
    /** @var list<Request> */
    private array $sent = [];

    private function connector(): Cin7Connector
    {
        return new Cin7Connector(['account_id' => '704ef231-cd93-49c9-a201-26b4b5d0d35b', 'application_key' => '0342a546-e0c2-0dff-f0be-6a5e17154033']);
    }

    /** @param array<string,mixed> $answers path => answer */
    private function fake(array $answers): void
    {
        $this->sent = [];
        Http::swap(new Factory());
        Http::fake(function (Request $request) use ($answers) {
            $this->sent[] = $request;
            $path = ltrim(substr((string) parse_url($request->url(), PHP_URL_PATH), strlen('/ExternalApi/v2')), '/');
            $answer = $answers[$request->method().' '.$path] ?? $answers[$path] ?? null;

            return $answer === null ? Http::response([], 404) : Http::response($answer);
        });
    }

    /** @return list<Request> */
    private function sentTo(string $method, string $path): array
    {
        return array_values(array_filter($this->sent, fn ($r) => $r->method() === $method && str_ends_with((string) parse_url($r->url(), PHP_URL_PATH), "/v2/$path")));
    }

    public function test_a_new_product_says_it_is_active_because_cin7_requires_a_status(): void
    {
        $this->fake([
            'ref/category' => ['CategoryList' => [['ID' => '1', 'Name' => 'General']]], 'ref/unit' => ['UnitList' => [['ID' => '1', 'Name' => 'Item']]],
            'POST product' => ['Products' => [['ID' => 'p-1']]],
        ]);

        $this->connector()->create('products', ['sku' => 'A-1', 'name' => 'A']);

        $this->assertSame('Active', $this->sentTo('POST', 'product')[0]->data()['Status']);
    }

    public function test_a_shipped_order_is_still_an_order_and_the_count_matches_what_is_read(): void
    {
        $sale = fn (string $id, string $status, string $orderStatus, string $shipping = 'NOT SHIPPED') => [
            'SaleID' => $id, 'OrderNumber' => "SO-$id", 'Status' => $status, 'OrderStatus' => $orderStatus, 'CombinedShippingStatus' => $shipping, 'CustomerCurrency' => 'INR',
        ];
        $this->fake([
            // The statuses a live account really sends, plus the ones that are not orders.
            'saleList' => ['Total' => 6, 'SaleList' => [
                $sale('1', 'INVOICING', 'FULFILLED', 'SHIPPED'),
                $sale('2', 'ORDERED', 'AUTHORISED'),
                $sale('3', 'COMPLETED', 'CLOSED', 'SHIPPED'),
                $sale('4', 'ORDERING', 'DRAFT'),
                $sale('5', 'ESTIMATING', 'NOT AVAILABLE'),
                $sale('6', 'VOIDED', 'VOIDED'),
            ]],
            'sale' => ['Order' => ['Lines' => [], 'Total' => 1], 'Fulfilments' => [
                ['TaskID' => 't-1', 'Ship' => ['Lines' => [['IsShipped' => true, 'TrackingNumber' => 'TRK', 'Carrier' => 'DHL', 'ShipmentDate' => '2026-11-25T00:00:00']]]],
            ]],
        ]);
        $c = $this->connector();

        $this->assertSame(['SO-1', 'SO-2', 'SO-3'], array_column($c->fetch('orders', 20), 'reference'));
        $this->assertSame(3, $c->count('orders'), 'quotes, drafts and voids are neither counted nor read');
        $this->assertSame(['SO-1', 'SO-3'], array_column($c->fetch('fulfilment', 20), 'order_reference'));
        $this->assertSame(2, $c->count('fulfilment'));
    }

    /** @return array<string,mixed> a Cin7 with one location and one product that has no cost yet */
    private function stockAnswers(float $averageCost = 0.0): array
    {
        return [
            'ref/location' => ['LocationList' => [['ID' => 'loc-1', 'Name' => 'Main Warehouse']]],
            'product' => ['Total' => 1, 'Products' => [['ID' => 'p-1', 'SKU' => 'A-1', 'AverageCost' => $averageCost]]],
            'ref/productavailability' => ['Total' => 0, 'ProductAvailabilityList' => []],
            'ref/account' => ['AccountsList' => [['Code' => '840', 'Name' => 'Historical Adjustment', 'Status' => 'ACTIVE']]],
            'POST stockadjustment' => ['TaskID' => 'task-1'],
        ];
    }

    /** @return array{note:?string,cost:float} what the plan said and the unit cost that was sent */
    private function countStock(array $line, float $averageCost = 0.0): array
    {
        $this->fake($this->stockAnswers($averageCost));
        $c = $this->connector();
        $line += ['source_ref' => 's', 'sku' => 'A-1', 'quantity' => 5.0];
        $plan = $c->plan('inventory', [$line], ['warehouse' => 'loc-1'])['s'];
        $c->create('inventory', $line, ['warehouse' => 'loc-1']);

        return ['note' => $plan['reason'], 'cost' => (float) $this->sentTo('POST', 'stockadjustment')[0]->data()['Lines'][0]['UnitCost']];
    }

    public function test_stock_with_no_known_cost_uses_cin7s_minimum_and_says_so(): void
    {
        $this->assertSame(['note' => Cin7Connector::NO_COST_NOTE, 'cost' => 0.0001], $this->countStock([]));
    }

    public function test_the_cost_sent_with_the_stock_line_wins_even_when_cin7_has_none(): void
    {
        $this->assertSame(['note' => null, 'cost' => 7.25], $this->countStock(['cost' => 7.25]));
        $this->assertSame(['note' => null, 'cost' => 7.25], $this->countStock(['cost' => 7.25], averageCost: 3.0));
        $this->assertSame(['note' => null, 'cost' => 3.0], $this->countStock([], averageCost: 3.0), 'else what Cin7 knows');
    }

    public function test_a_cost_in_another_currency_is_used_as_it_is_and_says_so(): void
    {
        $answers = ['me' => ['Currency' => 'INR']] + $this->stockAnswers();
        $plan = function (array $line) use ($answers): array {
            $this->fake($answers);

            return $this->connector()->plan('inventory', [$line + ['source_ref' => 's', 'sku' => 'A-1', 'quantity' => 5.0]], ['warehouse' => 'loc-1'])['s'];
        };

        $usd = $plan(['cost' => 40.0, 'cost_currency' => 'USD']);
        $this->assertSame('create', $usd['action']);
        $this->assertSame("Not converted: stock costs in USD keep the same numbers but count as INR, your Cin7 Core account's currency, so check the stock value in Cin7 Core.", $usd['reason']);
        $this->assertNull($plan(['cost' => 40.0, 'cost_currency' => 'inr'])['reason'], 'same currency');
        $this->assertNull($plan(['cost' => 40.0])['reason'], 'currency not known');
        $this->assertSame(Cin7Connector::NO_COST_NOTE, $plan(['cost_currency' => 'USD'])['reason'], 'no cost to warn about');

        // A product Cin7 does not have yet: the note waits for the engine, in case the same transfer makes it.
        $new = $plan(['sku' => 'NEW-1', 'cost' => 40.0, 'cost_currency' => 'USD']);
        $this->assertSame([true, $usd['reason']], [$new['missing_product'], $new['note_if_created']]);
        $this->assertSame(Cin7Connector::NO_COST_NOTE, $plan(['sku' => 'NEW-1'])['note_if_created']);

        $this->fake($answers);
        $c = $this->connector();
        $c->create('inventory', ['source_ref' => 's', 'sku' => 'A-1', 'quantity' => 5.0, 'cost' => 40.0, 'cost_currency' => 'USD'], ['warehouse' => 'loc-1']);
        $this->assertSame(40.0, (float) $this->sentTo('POST', 'stockadjustment')[0]->data()['Lines'][0]['UnitCost'], 'the number is not converted');
    }

    public function test_the_locations_are_asked_for_once_not_for_every_stock_line(): void
    {
        $this->fake($this->stockAnswers(2.0));
        $c = $this->connector();
        $lines = array_map(fn ($i) => ['source_ref' => "s$i", 'sku' => 'A-1', 'quantity' => 1.0], range(1, 5));

        $c->plan('inventory', $lines, ['warehouse' => 'loc-1']);
        foreach ($lines as $line) {
            $c->create('inventory', $line, ['warehouse' => 'loc-1']);
        }

        $this->assertCount(1, $this->sentTo('GET', 'ref/location'), 'Cin7 allows only 60 calls a minute');
        $this->assertCount(1, $this->sentTo('GET', 'ref/account'));
    }

    public function test_odoo_sends_the_unit_cost_with_a_stock_line_only_when_it_has_one(): void
    {
        $odoo = FakeOdoo::connector([
            'stock.quant' => [
                ['id' => 1, 'product_id' => [10, '[MUG] Mug'], 'location_id' => [8, 'WH/Stock'], 'quantity' => 4.0],
                ['id' => 2, 'product_id' => [11, '[PEN] Pen'], 'location_id' => [8, 'WH/Stock'], 'quantity' => 9.0],
            ],
            'product.product' => [['id' => 10, 'default_code' => 'MUG', 'standard_price' => 4.5], ['id' => 11, 'default_code' => 'PEN', 'standard_price' => 0.0]],
        ]);

        $rows = $odoo->fetch('inventory', 10);

        $this->assertSame(['MUG', 'PEN'], array_column($rows, 'sku'));
        $this->assertSame(4.5, $rows[0]['cost']);
        $this->assertArrayNotHasKey('cost', $rows[1]);
    }
}
