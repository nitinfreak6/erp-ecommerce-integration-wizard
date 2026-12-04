<?php

use App\Connectors\Brightpearl\BrightpearlConnector;
use App\Connectors\Cin7\Cin7Connector;
use App\Connectors\Odoo\OdooConnector;
use App\Connectors\Shopify\ShopifyConnector;
use App\Connectors\WooCommerce\WooCommerceConnector;

/*
|--------------------------------------------------------------------------
| Connector registry
|--------------------------------------------------------------------------
|
| One block per platform. To add a platform:
|   1. Write a class implementing App\Connectors\Contracts\Connector.
|   2. Add one block here.
|   3. Add a row for it in the platforms table (admin can then switch it
|      on / coming soon / hidden). PlatformSeeder seeds the defaults.
|
| The wizard and admin read everything about a platform from here, so no
| controller or view needs to change.
|
*/

return [

    'platforms' => [

        'odoo' => [
            'label' => 'Odoo',
            'type' => 'erp',
            'connector' => OdooConnector::class,
            'entities' => ['products', 'inventory', 'orders', 'fulfilment'],
        ],

        // Reads products; writes products (as drafts) and stock.
        'shopify' => [
            'label' => 'Shopify',
            'type' => 'ecom',
            'connector' => ShopifyConnector::class,
            'entities' => ['products', 'inventory', 'orders', 'fulfilment'],
        ],

        // Reads products; writes products (as drafts) and stock. Tried against a real WooCommerce shop.
        'woocommerce' => [
            'label' => 'WooCommerce',
            'type' => 'ecom',
            'connector' => WooCommerceConnector::class,
            'entities' => ['products', 'inventory', 'orders', 'fulfilment'],
        ],

        // Tried on a real Cin7 Core trial account. It starts as "coming soon" on a fresh install: switch it on in
        // the admin when you want visitors to use it.
        'cin7' => [
            'label' => 'Cin7 Core',
            'type' => 'erp',
            'connector' => Cin7Connector::class,
            'seed_status' => 'coming_soon',
            'entities' => ['products', 'inventory', 'orders', 'fulfilment'],
        ],

        // Reads all four; writes products and a first stock count. Tested with faked responses only. It starts as
        // "coming soon" on a fresh install: switch it on in the admin once it has been tried against a real
        // Brightpearl account (there is no free trial, so this needs a customer or partner account).
        'brightpearl' => [
            'label' => 'Brightpearl',
            'type' => 'erp',
            'connector' => BrightpearlConnector::class,
            'seed_status' => 'coming_soon',
            'entities' => ['products', 'inventory', 'orders', 'fulfilment'],
        ],
    ],

    // Shopify Admin API. Versions are retired about a year after release,
    // so keep this current (SHOPIFY_API_VERSION in .env overrides it).
    'shopify' => [
        'api_version' => env('SHOPIFY_API_VERSION', '2026-04'),
        'timeout' => (int) env('SHOPIFY_TIMEOUT', 20),
        // New products arrive as drafts, so nothing reaches a storefront that was not already public:
        // a product the source shows to shoppers (Odoo "Published") is published in Shopify as well.
        'product_status' => env('SHOPIFY_PRODUCT_STATUS', 'DRAFT'),
        'publish_when_published' => (bool) env('SHOPIFY_PUBLISH_WHEN_PUBLISHED', true),
    ],

    // Brightpearl public API.
    'brightpearl' => [
        'timeout' => (int) env('BRIGHTPEARL_TIMEOUT', 30),
        'retry_seconds' => (int) env('BRIGHTPEARL_RETRY_SECONDS', 5),
    ],

    // WooCommerce REST API. New products arrive as drafts so a free test never publishes anything.
    'woocommerce' => [
        'timeout' => (int) env('WOOCOMMERCE_TIMEOUT', 25),
        'product_status' => env('WOOCOMMERCE_PRODUCT_STATUS', 'draft'),
    ],

    // Cin7 Core API. It allows 60 calls a minute; a busy answer is waited out and retried.
    'cin7' => [
        'timeout' => (int) env('CIN7_TIMEOUT', 30),
        'retry_seconds' => (int) env('CIN7_RETRY_SECONDS', 10),
    ],

    // Odoo XML-RPC behaviour. Retries are short because a visitor is waiting
    // on the page; a background run can raise these.
    'odoo' => [
        'timeout' => (int) env('ODOO_TIMEOUT', 30),
        'retry_delays' => array_map('intval', explode(',', env('ODOO_RETRY_DELAYS', '1,3'))),
    ],
];
