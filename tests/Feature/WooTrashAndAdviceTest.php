<?php

namespace Tests\Feature;

use App\Connectors\WooCommerce\WooCommerceConnector;
use App\Services\FixList;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WooTrashAndAdviceTest extends TestCase
{
    /** @return array<string,array<string,mixed>> */
    private function planProducts(array $trashAnswer, array &$trashQueries = []): array
    {
        Http::swap(new Factory());
        Http::fake(function (Request $request) use ($trashAnswer, &$trashQueries) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            if (($query['status'] ?? '') !== 'trash') {
                return Http::response([], 200);   // the ordinary search does not see the Trash
            }
            $trashQueries[] = $query;

            return Http::response($trashAnswer, 200);
        });

        $connector = new WooCommerceConnector(
            ['url' => 'https://shop.test', 'consumer_key' => 'ck_1', 'consumer_secret' => 'cs_1'],
            ['role' => 'target', 'entities' => ['products']],
        );

        return $connector->plan('products', [
            ['source_ref' => '1', 'name' => 'Binned', 'sku' => 'AC-001'],
            ['source_ref' => '2', 'name' => 'New', 'sku' => 'NEW-1'],
            ['source_ref' => '3', 'name' => 'No code', 'sku' => ''],
        ]);
    }

    public function test_the_dry_run_says_when_a_sku_is_held_by_a_trashed_product(): void
    {
        $queries = [];
        $plan = $this->planProducts([['sku' => 'ac-001', 'status' => 'trash']], $queries);

        $this->assertSame(['action' => 'fail', 'reason' => WooCommerceConnector::TRASHED], $plan['1']);
        $this->assertSame('create', $plan['2']['action']);
        $this->assertSame('fail', $plan['3']['action']);
        $this->assertCount(1, $queries);
        $this->assertSame('AC-001,NEW-1', $queries[0]['sku'], 'only SKUs about to be created are looked for');
    }

    public function test_a_shop_that_ignores_the_trash_filter_does_not_block_new_products(): void
    {
        $plan = $this->planProducts([['sku' => 'NEW-1', 'status' => 'publish']]);

        $this->assertSame('create', $plan['2']['action']);
    }

    public function test_advice_for_a_trashed_sku_points_at_the_trash(): void
    {
        foreach ([WooCommerceConnector::TRASHED, 'WooCommerce said: The product with SKU (AC-001) you are trying to insert is already present in the lookup table'] as $message) {
            $advice = app(FixList::class)->suggest($message, 'Cin7 Core', 'WooCommerce');

            $this->assertStringContainsString('Trash', $advice);
            $this->assertStringContainsString('WooCommerce', $advice);
        }
    }

    public function test_advice_for_a_currency_refusal_does_not_ask_to_correct_anything(): void
    {
        foreach ([
            'This order is in USD, but this Cin7 Core account works in INR. Amounts are not converted, so it was not copied.',
            'The Cin7 Core customer Asha is set up in USD, so this order was not added to them.',
        ] as $message) {
            $advice = app(FixList::class)->suggest($message, 'WooCommerce', 'Cin7 Core');

            $this->assertStringContainsString('nothing to correct in WooCommerce', $advice);
            $this->assertStringNotContainsString('run again', $advice);
        }
    }
}
