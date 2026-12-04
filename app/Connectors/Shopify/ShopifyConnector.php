<?php

namespace App\Connectors\Shopify;

use App\Connectors\ConnectionResult;
use App\Connectors\ConnectorException;
use App\Connectors\Contracts\AcceptsMedia;
use App\Connectors\Contracts\Connector;
use App\Connectors\Contracts\GroupsVariants;
use App\Connectors\Contracts\MatchesCategories;
use App\Connectors\Contracts\SuppliesProductUpdates;
use App\Connectors\Contracts\UpdatesProducts;
use App\Connectors\Support\PlansOrders;
use App\Connectors\Support\PlansProducts;
use App\Connectors\Support\PlansShipments;
use App\Connectors\Support\SafeHtml;
use App\Connectors\Support\StockElsewhere;
use App\Connectors\Support\Variants;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Shopify Admin API (GraphQL). The connect screen asks for the store address and
 * an Admin API access token. The connector can also exchange an app's client ID +
 * secret for a token (client credentials grant); the screen does not ask for
 * those, but connections saved with them keep working. No OAuth redirect is
 * involved.
 *
 * Reads: products (one record per variant, because the SKU lives on the variant),
 *        inventory (tracked variants, the quantity available across locations), orders (Shopify only
 *        lets an app without extra approval see the last 60 days) and fulfilment (fulfilments with tracking).
 * Writes: products with their pictures and details (as DRAFT, unless the source already shows them to shoppers),
 *         inventory (sets the available quantity at one chosen location) and orders
 *         (as historical records: no emails to the customer, no stock movement).
 *
 * The host is forced to *.myshopify.com, so a visitor cannot aim this at an
 * internal address, and redirects are never followed.
 */
class ShopifyConnector implements AcceptsMedia, Connector, GroupsVariants, MatchesCategories, SuppliesProductUpdates, UpdatesProducts
{
    use PlansOrders;
    use PlansProducts;
    use PlansShipments;
    use WritesProductDetails;
    use MatchesShopifyCategories;
    use UpdatesShopifyProducts;

    /** Scopes needed per entity: [read scopes, write scopes]. A write scope also grants read. */
    private const SCOPES = [
        'products' => [['read_products'], ['write_products']],
        'inventory' => [['read_inventory', 'read_locations'], ['write_inventory', 'read_locations']],
        'orders' => [['read_orders'], ['write_orders']],
        // Shipping an order goes through its fulfilment orders, which need these scopes (and the order itself).
        'fulfilment' => [['read_merchant_managed_fulfillment_orders', 'read_orders'], ['write_merchant_managed_fulfillment_orders', 'read_orders']],
    ];

    /** Tag on every imported order, followed by the order's original number. */
    private const TAG_PREFIX = 'sw:';

    private const KG = ['KILOGRAMS' => 1.0, 'GRAMS' => 0.001, 'POUNDS' => 0.45359237, 'OUNCES' => 0.028349523];

    /** Shopify withholds order data from an app until it is approved for "protected customer data". */
    private const NOT_APPROVED = 'Shopify has not approved this app to work with orders yet. Check that the app behind your access token has '
        .'"Protected customer data access" for orders, then try again.';

    private ?string $token = null;

    private ?string $hostName = null;

    /** @var array<string,array{item:string,tracked:bool,available:?int}> lower-case SKU => variant info */
    private array $variants = [];

    /**
     * @param  array<string,mixed>  $credentials  shop, and either client_id + client_secret or access_token
     * @param  array<string,mixed>  $context      role (source|target), entities
     */
    public function __construct(private readonly array $credentials, private readonly array $context = []) {}

    public static function credentialFields(): array
    {
        return [
            ['key' => 'shop', 'label' => 'Store address', 'type' => 'text', 'required' => true,
                'question' => "What's your Shopify store address?", 'placeholder' => 'yourstore.myshopify.com',
                'help' => 'Your store name (for example yourstore) or the address that ends in .myshopify.com.'],
            ['key' => 'access_token', 'label' => 'Admin API access token', 'type' => 'password', 'required' => true,
                'question' => 'Paste your access token', 'placeholder' => 'shpat_…',
                'help' => "From the custom app set up for your store. It usually starts with shpat_."],
        ];
    }

    public function readableEntities(): array
    {
        return ['products', 'inventory', 'orders', 'fulfilment'];
    }

    public function writableEntities(): array
    {
        return ['products', 'inventory', 'orders', 'fulfilment'];
    }

    /** Scope handles the token must hold for this role and data. */
    public static function requiredScopes(string $role, array $entities): array
    {
        $index = $role === 'target' ? 1 : 0;
        $scopes = [];
        foreach ($entities as $entity) {
            $scopes = array_merge($scopes, self::SCOPES[$entity][$index] ?? []);
        }

        return array_values(array_unique($scopes));
    }

    // ── Connection test ──────────────────────────────────────────────────

    public function testConnection(): ConnectionResult
    {
        try {
            $host = $this->host();
            $http = $this->http($host);

            $shop = $http->get("https://{$host}/admin/api/{$this->version()}/shop.json");
            if ($failure = $this->failureFor($shop->status())) {
                return ConnectionResult::failure($failure);
            }

            $granted = $this->grantedScopes($http, $host);
            $role = ($this->context['role'] ?? 'source') === 'target' ? 'target' : 'source';
            $missing = array_values(array_filter(
                self::requiredScopes($role, (array) ($this->context['entities'] ?? ['products'])),
                fn (string $scope) => ! $this->has($granted, $scope),
            ));

            if ($missing !== []) {
                return ConnectionResult::failure(
                    'The token works, but it is missing these Shopify permissions: '.implode(', ', $missing)
                    .'. Add them to your app, reinstall it, and copy the new token.'
                );
            }

            // Order data is gated separately from the scopes above, so check it now rather than half-way through a transfer.
            if (in_array('orders', (array) ($this->context['entities'] ?? []), true)) {
                $this->gql('{ orders(first: 1) { nodes { id } } }');
            }

            return ConnectionResult::success('Connected to Shopify.', [
                'shop' => (string) $shop->json('shop.name'),
            ]);
        } catch (ConnectorException $e) {
            return ConnectionResult::failure($e->getMessage());
        } catch (ConnectionException) {
            return ConnectionResult::failure('We could not reach Shopify. Please try again in a moment.');
        } catch (\Throwable $e) {
            report($e);

            return ConnectionResult::failure('Something went wrong while connecting to Shopify.');
        }
    }

    // ── Reading (products) ───────────────────────────────────────────────

    public function count(string $entity): int
    {
        if ($entity === 'orders') {
            return (int) ($this->gql('{ ordersCount { count } }')['ordersCount']['count'] ?? 0);
        }
        if ($entity === 'fulfilment') {
            return (int) ($this->gql('{ ordersCount(query: "fulfillment_status:shipped") { count } }')['ordersCount']['count'] ?? 0);
        }
        $this->requireProducts($entity === 'inventory' ? 'products' : $entity, 'read');

        return (int) ($this->gql('{ productVariantsCount { count } }')['productVariantsCount']['count'] ?? 0);
    }

    public function fetch(string $entity, int $limit, int $offset = 0): array
    {
        if ($entity === 'orders') {
            return $this->fetchOrders($limit, $offset);
        }
        if ($entity === 'fulfilment') {
            return $this->fetchShipments($limit, $offset);
        }
        if ($entity === 'inventory') {
            return $this->fetchStock($limit, $offset);
        }
        $this->requireProducts($entity, 'read');

        // GraphQL pages by cursor, not offset, so walk the pages up to what is needed.
        $need = $offset + $limit;
        $nodes = [];
        $after = null;
        do {
            $data = $this->gql(<<<'GQL'
                query ($first: Int!, $after: String) {
                  productVariants(first: $first, after: $after) {
                    nodes {
                      id sku barcode price title
                      selectedOptions { name value }
                      inventoryItem { unitCost { amount } measurement { weight { value unit } } }
                      product { id title descriptionHtml productType variantsCount { count } }
                    }
                    pageInfo { hasNextPage endCursor }
                  }
                }
                GQL, ['first' => min(250, max(1, $need - count($nodes))), 'after' => $after])['productVariants'] ?? [];

            $nodes = array_merge($nodes, $data['nodes'] ?? []);
            $after = $data['pageInfo']['endCursor'] ?? null;
            $more = (bool) ($data['pageInfo']['hasNextPage'] ?? false);
        } while ($more && count($nodes) < $need);

        return array_map(fn (array $v) => $this->canonicalProduct($v), array_slice($nodes, $offset, $limit));
    }

    /**
     * One stock line per variant that Shopify tracks, with the quantity available across all locations.
     * A variant that is not tracked has no count to move.
     */
    private function fetchStock(int $limit, int $offset): array
    {
        $need = $offset + $limit;
        $records = [];
        $after = null;

        do {
            $data = $this->gql(<<<'GQL'
                query ($first: Int!, $after: String) {
                  productVariants(first: $first, after: $after) {
                    nodes {
                      id sku title inventoryQuantity
                      inventoryItem { tracked unitCost { amount currencyCode } }
                      product { title }
                    }
                    pageInfo { hasNextPage endCursor }
                  }
                }
                GQL, ['first' => 100, 'after' => $after])['productVariants'] ?? [];

            foreach ($data['nodes'] ?? [] as $v) {
                if (! ($v['inventoryItem']['tracked'] ?? false) || ! is_numeric($v['inventoryQuantity'] ?? null)) {
                    continue;
                }
                $title = (string) ($v['product']['title'] ?? '');
                $variant = (string) ($v['title'] ?? '');
                $record = [
                    'source_ref' => $this->numericId((string) $v['id']),
                    'sku' => $this->text($v['sku'] ?? null),
                    'name' => ($variant === '' || $variant === 'Default Title') ? $title : "{$title} - {$variant}",
                    'location' => 'Shopify',
                    'quantity' => (float) $v['inventoryQuantity'],
                ];
                // What one unit cost, for a target that values its stock. Only when the shop has a figure.
                $cost = $v['inventoryItem']['unitCost'] ?? null;
                if ((float) ($cost['amount'] ?? 0) > 0) {
                    $record['cost'] = (float) $cost['amount'];
                    $record['cost_currency'] = $this->text($cost['currencyCode'] ?? null);
                }
                $records[] = $record;
            }
            $after = $data['pageInfo']['endCursor'] ?? null;
            $more = (bool) ($data['pageInfo']['hasNextPage'] ?? false);
        } while ($more && count($records) < $need);

        return array_slice($records, $offset, $limit);
    }

    /**
     * A shipment is a fulfilment of an order, with its tracking. Oldest orders first, one record per fulfilment
     * that went through; the shipment planner keeps the first one per order.
     */
    private function fetchShipments(int $limit, int $offset): array
    {
        $need = $offset + $limit;
        $records = [];
        $after = null;

        do {
            $data = $this->gql(<<<'GQL'
                query ($first: Int!, $after: String) {
                  orders(first: $first, after: $after, sortKey: CREATED_AT, query: "fulfillment_status:shipped") {
                    nodes {
                      id name tags
                      fulfillments(first: 5) { id createdAt status trackingInfo { number company } }
                    }
                    pageInfo { hasNextPage endCursor }
                  }
                }
                GQL, ['first' => 50, 'after' => $after])['orders'] ?? [];

            foreach ($data['nodes'] ?? [] as $o) {
                foreach ((array) ($o['fulfillments'] ?? []) as $f) {
                    if (($f['status'] ?? 'SUCCESS') !== 'SUCCESS') {
                        continue;
                    }
                    $info = (array) (($f['trackingInfo'] ?? [])[0] ?? []);
                    $records[] = [
                        'source_ref' => $this->numericId((string) $f['id']),
                        'order_reference' => $this->orderReference($o),
                        'date' => $this->text($f['createdAt'] ?? null),
                        'tracking' => $this->text($info['number'] ?? null),
                        'carrier' => $this->text($info['company'] ?? null),
                        'state' => 'success',
                    ];
                }
            }
            $after = $data['pageInfo']['endCursor'] ?? null;
            $more = (bool) ($data['pageInfo']['hasNextPage'] ?? false);
        } while ($more && count($records) < $need);

        return array_slice($records, $offset, $limit);
    }

    /**
     * The order's number as the other systems know it: an order this wizard imported carries its original
     * number as a tag, so it is recognised on the way back.
     *
     * @param  array<string,mixed>  $o
     */
    private function orderReference(array $o): string
    {
        $reference = (string) ($o['name'] ?? '');
        foreach ((array) ($o['tags'] ?? []) as $tag) {
            if (str_starts_with((string) $tag, self::TAG_PREFIX)) {
                $reference = substr((string) $tag, strlen(self::TAG_PREFIX));
            }
        }

        return $reference;
    }

    /** Oldest first. Customer fields need Shopify's "protected customer data" approval; without it the orders still come, minus the customer. */
    private function fetchOrders(int $limit, int $offset): array
    {
        $need = $offset + $limit;
        $nodes = [];
        $after = null;
        $withCustomer = true;
        $more = true;   // a retry after a denied field jumps straight to the loop condition

        do {
            $customer = $withCustomer ? 'email customer { displayName email }' : '';
            $query = 'query ($first: Int!, $after: String) { orders(first: $first, after: $after, sortKey: CREATED_AT) { nodes {'
                .' id name createdAt tags currencyCode displayFinancialStatus currentTotalPriceSet { shopMoney { amount } } '.$customer
                .' lineItems(first: 100) { nodes { sku name quantity originalUnitPriceSet { shopMoney { amount } } } } }'
                .' pageInfo { hasNextPage endCursor } } }';

            try {
                $data = $this->gql($query, ['first' => min(50, max(1, $need - count($nodes))), 'after' => $after])['orders'] ?? [];
            } catch (ConnectorException $e) {
                if ($withCustomer && preg_match('/protected|access.?denied|not approved/i', $e->getMessage())) {
                    $withCustomer = false;   // try again without the customer fields

                    continue;
                }
                throw $e;
            }

            $nodes = array_merge($nodes, $data['nodes'] ?? []);
            $after = $data['pageInfo']['endCursor'] ?? null;
            $more = (bool) ($data['pageInfo']['hasNextPage'] ?? false);
        } while ($more && count($nodes) < $need);

        return array_map(fn (array $o) => $this->canonicalOrder($o), array_slice($nodes, $offset, $limit));
    }

    /** @param array<string,mixed> $o */
    private function canonicalOrder(array $o): array
    {
        // An order this wizard imported carries its original number as a tag; use that, so it is recognised on the way back.
        $reference = (string) ($o['name'] ?? '');
        foreach ((array) ($o['tags'] ?? []) as $tag) {
            if (str_starts_with((string) $tag, self::TAG_PREFIX)) {
                $reference = substr((string) $tag, strlen(self::TAG_PREFIX));
            }
        }

        return [
            'source_ref' => $this->numericId((string) $o['id']),
            'reference' => $reference,
            'date' => $this->text($o['createdAt'] ?? null),
            'state' => $this->text($o['displayFinancialStatus'] ?? null),
            'currency' => $this->text($o['currencyCode'] ?? null),
            'total' => isset($o['currentTotalPriceSet']['shopMoney']['amount']) ? (float) $o['currentTotalPriceSet']['shopMoney']['amount'] : null,
            'customer' => [
                'name' => $this->text($o['customer']['displayName'] ?? null),
                'email' => $this->text($o['email'] ?? ($o['customer']['email'] ?? null)),
            ],
            'lines' => array_map(fn ($l) => [
                'sku' => $this->text($l['sku'] ?? null),
                'name' => $this->text($l['name'] ?? null),
                'quantity' => (float) ($l['quantity'] ?? 0),
                'price' => isset($l['originalUnitPriceSet']['shopMoney']['amount']) ? (float) $l['originalUnitPriceSet']['shopMoney']['amount'] : null,
            ], (array) ($o['lineItems']['nodes'] ?? [])),
        ];
    }

    /** @param array<string,mixed> $v */
    private function canonicalProduct(array $v): array
    {
        $title = (string) ($v['product']['title'] ?? '');
        $variant = (string) ($v['title'] ?? '');
        $weight = $v['inventoryItem']['measurement']['weight'] ?? null;

        $isVariant = $variant !== '' && $variant !== 'Default Title';

        $record = [
            'source_ref' => $this->numericId((string) $v['id']),
            'sku' => $this->text($v['sku'] ?? null),
            'name' => $isVariant ? "{$title} - {$variant}" : $title,
            'price' => isset($v['price']) ? (float) $v['price'] : null,
            'cost' => isset($v['inventoryItem']['unitCost']['amount']) ? (float) $v['inventoryItem']['unitCost']['amount'] : null,
            'barcode' => $this->text($v['barcode'] ?? null),
            'weight' => is_array($weight) ? round((float) $weight['value'] * (self::KG[$weight['unit']] ?? 1.0), 4) : null,
            'description' => SafeHtml::text((string) ($v['product']['descriptionHtml'] ?? '')),   // keeps the line breaks
            'category' => $this->text($v['product']['productType'] ?? null),
        ];
        if ($isVariant) {
            $record['variant'] = $variant;
            $record['note'] = Variants::NOTE;

            $options = [];
            foreach ((array) ($v['selectedOptions'] ?? []) as $o) {
                if (filled($o['name'] ?? null) && filled($o['value'] ?? null)) {
                    $options[(string) $o['name']] = (string) $o['value'];
                }
            }
            if ($options !== [] && filled($v['product']['id'] ?? null)) {
                $record['group'] = Variants::group('shopify:'.$this->numericId((string) $v['product']['id']), $title, (int) ($v['product']['variantsCount']['count'] ?? 1), $options);
            }
        }

        return $record;
    }

    // ── Mapping choices ──────────────────────────────────────────────────

    public function lookups(): array
    {
        $locations = [];
        foreach ($this->gql('{ locations(first: 100) { nodes { id name isActive } } }')['locations']['nodes'] ?? [] as $l) {
            if ($l['isActive'] ?? true) {
                $locations[(string) $l['id']] = (string) $l['name'];
            }
        }

        // Shopify has no price lists or tax codes to map for these entities.
        return ['warehouses' => $locations, 'price_lists' => [], 'tax_codes' => [], 'channels' => []];
    }

    public function mappingFields(array $entities): array
    {
        return in_array('inventory', $entities, true)
            ? [['key' => 'warehouse', 'label' => 'Shopify location for the stock', 'lookup' => 'warehouses', 'required' => true,
                'help' => 'Stock quantities are set at this location.']]
            : [];
    }

    // ── Writing ──────────────────────────────────────────────────────────

    public function existingKeys(string $entity, array $keys): array
    {
        if ($entity === 'orders') {
            return $this->importedOrderNumbers($keys);
        }
        $this->requireProducts($entity, 'check');

        return array_values(array_map(fn ($v) => $v['sku'], $this->findVariants($keys)));
    }

    public function plan(string $entity, array $records, array $mapping = []): array
    {
        if ($entity === 'products') {
            return $this->announceCategories($records, $this->announcePublishing($records, $this->planProducts($records)), $mapping);
        }
        if ($entity === 'orders') {
            return $this->warnOtherCurrency($records, $this->planOrders($records, wholeQuantities: true), fn () => $this->shopCurrency(), "your Shopify store's");
        }
        if ($entity === 'fulfilment') {
            return $this->planShipments($records);
        }
        if ($entity !== 'inventory') {
            throw new ConnectorException("Creating {$entity} in Shopify is not available yet.");
        }

        $location = (string) ($mapping['warehouse'] ?? '');
        if ($location === '') {
            throw new ConnectorException('Choose which Shopify location should receive the stock.');
        }

        $found = $this->findVariants(array_map(fn ($r) => (string) ($r['sku'] ?? ''), $records), $location);

        $plan = [];
        foreach ($records as $r) {
            $ref = (string) $r['source_ref'];
            $sku = trim((string) ($r['sku'] ?? ''));
            $info = $found[strtolower($sku)] ?? null;
            $qty = $r['quantity'] ?? null;

            $plan[$ref] = match (true) {
                $sku === '' => ['action' => 'fail', 'reason' => 'The stock line has no SKU.'],
                $qty === null || $qty < 0 => ['action' => 'fail', 'reason' => 'The quantity is missing or negative.'],
                (float) $qty === 0.0 => ['action' => 'skip', 'reason' => 'There is no stock to count in: the quantity is 0.'],
                // missing_product lets the engine accept this when the same transfer is creating the product.
                $info === null => ['action' => 'fail', 'reason' => 'No product with this SKU exists in Shopify. Transfer products first.', 'missing_product' => true],
                ! $info['tracked'] => ['action' => 'fail', 'reason' => 'Shopify is not tracking inventory for this product.'],
                ($info['available'] ?? 0) > 0 => ['action' => 'skip', 'reason' => "Already has {$info['available']} in stock at this location."],
                default => ['action' => 'create', 'reason' => null],
            };
        }

        return $this->leaveStockedProducts($records, $plan, $found, $location);
    }

    /**
     * The lines that would be counted in are checked again across every location of the shop.
     *
     * @param  list<array<string,mixed>>  $records
     * @param  array<string,array<string,mixed>>  $plan
     * @param  array<string,array<string,mixed>>  $found  variants by lower-case SKU
     * @return array<string,array<string,mixed>>
     */
    private function leaveStockedProducts(array $records, array $plan, array $found, string $location): array
    {
        $items = [];   // source_ref => inventory item id
        foreach ($records as $r) {
            $ref = (string) $r['source_ref'];
            if (($plan[$ref]['action'] ?? null) === 'create') {
                $items[$ref] = (string) $found[strtolower(trim((string) $r['sku']))]['item'];
            }
        }
        if ($items === []) {
            return $plan;
        }

        $levels = $this->stockLevels(array_values(array_unique($items)));
        foreach ($items as $ref => $item) {
            $elsewhere = [];
            foreach ($levels[$item] ?? [] as $level) {
                if ($level['quantity'] <= 0) {
                    continue;
                }
                if ($level['location'] === $location) {
                    // None free to sell, but some on the shelf: that is stock too.
                    $plan[$ref] = ['action' => 'skip', 'reason' => "Already has {$level['quantity']} in stock at this location."];

                    continue 2;
                }
                $elsewhere[$level['name']] = $level['quantity'];
            }
            if ($elsewhere !== []) {
                $plan[$ref] = StockElsewhere::skip($elsewhere);
            }
        }

        return $plan;
    }

    /**
     * What each inventory item holds at every location: the larger of "available" and "on hand", so stock that
     * is only set aside for orders counts too. Asked for a few items at a time to stay within Shopify's query limit.
     *
     * @param  list<string>  $items  inventory item ids
     * @return array<string,list<array{location:string,name:string,quantity:int}>>
     */
    private function stockLevels(array $items): array
    {
        $fields = 'pageInfo { hasNextPage endCursor } nodes { location { id name } quantities(names: ["available", "on_hand"]) { name quantity } }';
        $out = [];
        foreach (array_chunk($items, 5) as $chunk) {
            $nodes = $this->gql(
                'query ($ids: [ID!]!) { nodes(ids: $ids) { ... on InventoryItem { id inventoryLevels(first: 30) { '.$fields.' } } } }',
                ['ids' => $chunk],
            )['nodes'] ?? [];

            foreach ($nodes as $node) {
                $id = (string) ($node['id'] ?? '');
                $page = (array) ($node['inventoryLevels'] ?? []);
                for ($turn = 0; $turn < 20; $turn++) {
                    foreach ((array) ($page['nodes'] ?? []) as $level) {
                        $out[$id][] = [
                            'location' => (string) ($level['location']['id'] ?? ''),
                            'name' => (string) ($level['location']['name'] ?? 'another location'),
                            'quantity' => (int) max([0, ...array_column((array) ($level['quantities'] ?? []), 'quantity')]),
                        ];
                    }
                    if (! ($page['pageInfo']['hasNextPage'] ?? false)) {
                        break;
                    }
                    $page = (array) ($this->gql(
                        'query ($id: ID!, $after: String) { node(id: $id) { ... on InventoryItem { inventoryLevels(first: 50, after: $after) { '.$fields.' } } } }',
                        ['id' => $id, 'after' => $page['pageInfo']['endCursor'] ?? null],
                    )['node']['inventoryLevels'] ?? []);
                }
            }
        }

        return $out;
    }

    public function create(string $entity, array $record, array $mapping = []): string
    {
        return match ($entity) {
            'products' => $this->createProduct($record, $mapping),
            'inventory' => $this->setStock($record, (string) ($mapping['warehouse'] ?? '')),
            'orders' => $this->createOrder($record),
            'fulfilment' => $this->createShipment($record),
            default => throw new ConnectorException("Creating {$entity} in Shopify is not available yet."),
        };
    }

    // ── Shipments ────────────────────────────────────────────────────────

    /** @var array<string,array<string,mixed>> */
    private array $shippable = [];

    /**
     * Find orders by the number they have in the shop or the original number the wizard tagged them with,
     * and whether anything is still waiting to be shipped.
     *
     * @param  list<string>  $references
     */
    protected function findShippableOrders(array $references): array
    {
        $references = array_values(array_unique(array_filter(array_map('trim', $references), 'strlen')));
        $quote = fn (string $v) => '"'.str_replace(['\\', '"'], ['\\\\', '\\"'], $v).'"';
        $found = [];

        foreach (array_chunk($references, 40) as $chunk) {
            $search = implode(' OR ', array_merge(
                array_map(fn (string $n) => 'tag:'.$quote(self::TAG_PREFIX.$n), $chunk),
                array_map(fn (string $n) => 'name:'.$quote($n), $chunk),
            ));
            $nodes = $this->gql('query ($q: String!) { orders(first: 250, query: $q) { nodes { id name tags fulfillmentOrders(first: 10) { nodes { id status } } } } }', ['q' => $search])['orders']['nodes'] ?? [];

            foreach ($nodes as $o) {
                $open = array_values(array_map(
                    fn ($f) => (string) $f['id'],
                    array_filter((array) ($o['fulfillmentOrders']['nodes'] ?? []), fn ($f) => in_array($f['status'] ?? '', ['OPEN', 'IN_PROGRESS'], true)),
                ));
                $info = ['id' => (string) $o['id'], 'shipped' => $open === [], 'fulfillment_orders' => $open];

                $keys = [(string) ($o['name'] ?? '')];
                foreach ((array) ($o['tags'] ?? []) as $tag) {
                    if (str_starts_with((string) $tag, self::TAG_PREFIX)) {
                        $keys[] = substr((string) $tag, strlen(self::TAG_PREFIX));
                    }
                }
                foreach ($keys as $k) {
                    if ($k !== '' && in_array($k, $chunk, true)) {
                        $found[strtolower($k)] = $this->shippable[strtolower($k)] = $info;
                    }
                }
            }
        }

        return $found;
    }

    /** Marks the order as shipped, with its tracking number. The customer is not emailed. */
    private function createShipment(array $s): string
    {
        $ref = strtolower(trim((string) ($s['order_reference'] ?? '')));

        $info = $this->shippable[$ref] ?? null;
        // An order created moments ago can take a few seconds to show up in Shopify's search.
        for ($try = 0; $info === null && $try < 4; $try++) {
            $try === 0 ?: sleep(2);
            $info = $this->findShippableOrders([(string) $s['order_reference']])[$ref] ?? null;
        }
        if ($info === null) {
            throw new ConnectorException('No order with this number exists in Shopify. Transfer orders first.');
        }
        if ($info['fulfillment_orders'] === []) {
            throw new ConnectorException('This order has nothing left to ship in Shopify.');
        }

        $input = [
            'notifyCustomer' => false,
            'lineItemsByFulfillmentOrder' => array_map(fn ($id) => ['fulfillmentOrderId' => $id], $info['fulfillment_orders']),
        ];
        if (filled($s['tracking'] ?? null)) {
            $input['trackingInfo'] = array_filter(['number' => (string) $s['tracking'], 'company' => $this->text($s['carrier'] ?? null)]);
        }

        $data = $this->gql(<<<'GQL'
            mutation ($fulfillment: FulfillmentInput!) {
              fulfillmentCreate(fulfillment: $fulfillment) {
                fulfillment { id }
                userErrors { field message }
              }
            }
            GQL, ['fulfillment' => $input])['fulfillmentCreate'] ?? [];

        $this->throwUserErrors($data);

        return $this->numericId((string) ($data['fulfillment']['id'] ?? ''));
    }

    // ── Orders ───────────────────────────────────────────────────────────

    /**
     * Which of these order numbers already exist: by the tag we put on imported orders, or by the shop's own number.
     *
     * @param  list<string>  $numbers
     * @return list<string>
     */
    private function importedOrderNumbers(array $numbers): array
    {
        $numbers = array_values(array_unique(array_filter(array_map('trim', $numbers), 'strlen')));
        $found = [];

        $quote = fn (string $v) => '"'.str_replace(['\\', '"'], ['\\\\', '\\"'], $v).'"';

        foreach (array_chunk($numbers, 40) as $chunk) {
            // Imported by this wizard (tag), or an order that has this number in the shop itself.
            $search = implode(' OR ', array_merge(
                array_map(fn (string $n) => 'tag:'.$quote(self::TAG_PREFIX.$n), $chunk),
                array_map(fn (string $n) => 'name:'.$quote($n), $chunk),
            ));
            $nodes = $this->gql('query ($q: String!) { orders(first: 250, query: $q) { nodes { name tags } } }', ['q' => $search])['orders']['nodes'] ?? [];

            foreach ($nodes as $o) {
                if (in_array((string) ($o['name'] ?? ''), $chunk, true)) {
                    $found[] = (string) $o['name'];
                }
                foreach ((array) ($o['tags'] ?? []) as $tag) {
                    if (str_starts_with((string) $tag, self::TAG_PREFIX) && in_array(substr((string) $tag, strlen(self::TAG_PREFIX)), $chunk, true)) {
                        $found[] = substr((string) $tag, strlen(self::TAG_PREFIX));
                    }
                }
            }
        }

        return array_values(array_unique($found));
    }

    private ?string $currency = null;

    private function shopCurrency(): string
    {
        return $this->currency ??= (string) ($this->gql('{ shop { currencyCode } }')['shop']['currencyCode'] ?? 'USD');
    }

    /**
     * Imported as a historical order: no receipt or fulfilment email goes to the customer and no stock moves.
     * Amounts are taken as they are in the shop's currency; the original currency and total go in the note.
     */
    private function createOrder(array $o): string
    {
        $currency = $this->shopCurrency();

        $input = array_filter([
            'email' => $this->text($o['customer']['email'] ?? null),
            'note' => $this->importNote($o),
            'tags' => ['sync-wizard', self::TAG_PREFIX.$o['reference']],
            'currency' => $currency,
            'processedAt' => filled($o['date'] ?? null) ? \Illuminate\Support\Carbon::parse($o['date'])->utc()->format('Y-m-d\TH:i:s\Z') : null,
            'lineItems' => array_map(fn ($l) => array_filter([
                'title' => (string) (($l['name'] ?? '') ?: (($l['sku'] ?? '') ?: 'Item')),
                'sku' => $this->text($l['sku'] ?? null),
                'quantity' => (int) round((float) $l['quantity']),
                'priceSet' => ['shopMoney' => ['amount' => number_format((float) ($l['price'] ?? 0), 2, '.', ''), 'currencyCode' => $currency]],
                'requiresShipping' => true,
                'taxable' => false,
            ], fn ($v) => $v !== null), (array) $o['lines']),
        ], fn ($v) => $v !== null && $v !== '');

        $data = $this->gql(<<<'GQL'
            mutation ($order: OrderCreateOrderInput!, $options: OrderCreateOptionsInput) {
              orderCreate(order: $order, options: $options) {
                order { id }
                userErrors { field message }
              }
            }
            GQL, ['order' => $input, 'options' => ['inventoryBehaviour' => 'BYPASS', 'sendReceipt' => false, 'sendFulfillmentReceipt' => false]])['orderCreate'] ?? [];

        $this->throwUserErrors($data);

        return $this->numericId((string) ($data['order']['id'] ?? ''));
    }

    /**
     * @param  list<array{optionName:string,name:string}>  $optionValues
     * @return array<string,mixed> one variant of a ProductSetInput
     */
    private function variantInput(array $r, array $optionValues): array
    {
        $weight = (float) ($r['weight'] ?? 0);

        $country = strtoupper((string) ($r['origin_country'] ?? ''));
        $inventoryItem = array_filter([
            'tracked' => $r['tracked'] ?? true,
            'cost' => isset($r['cost']) ? number_format((float) $r['cost'], 2, '.', '') : null,
            'measurement' => $weight > 0 ? ['weight' => ['value' => $weight, 'unit' => 'KILOGRAMS']] : null,
            'requiresShipping' => $r['requires_shipping'] ?? null,
            'harmonizedSystemCode' => $this->tariffCode($r),
            'countryCodeOfOrigin' => preg_match('/^[A-Z]{2}$/', $country) ? $country : null,
        ], fn ($v) => $v !== null);

        return array_filter([
            'optionValues' => $optionValues,
            'sku' => $r['sku'] ?? null,
            'barcode' => $r['barcode'] ?? null,
            'price' => number_format((float) ($r['price'] ?? 0), 2, '.', ''),
            'compareAtPrice' => ! empty($r['compare_price']) ? number_format((float) $r['compare_price'], 2, '.', '') : null,
            'inventoryPolicy' => isset($r['sell_out_of_stock']) ? ($r['sell_out_of_stock'] ? 'CONTINUE' : 'DENY') : null,
            'inventoryItem' => $inventoryItem,
        ], fn ($v) => $v !== null && $v !== '');
    }

    // ── Variants as one product ──────────────────────────────────────────

    /** Shopify allows three options on a product and a limited number of variants per call. */
    private const MAX_OPTIONS = 3;

    private const MAX_VARIANTS = 250;

    public function groupingProblem(array $records): ?string
    {
        if (count($records) > self::MAX_VARIANTS) {
            return 'it has more than '.self::MAX_VARIANTS.' variants.';
        }

        $names = null;
        $seen = [];
        foreach ($records as $r) {
            $options = Variants::groupOf($r)['options'] ?? [];
            $keys = array_keys($options);
            sort($keys);
            if ($options === [] || ($names !== null && $keys !== $names)) {
                return 'its variants do not all use the same options.';
            }
            if (count($options) > self::MAX_OPTIONS) {
                return 'Shopify allows at most '.self::MAX_OPTIONS.' options on a product.';
            }
            $names = $keys;

            ksort($options);
            $signature = json_encode($options);
            if (isset($seen[$signature])) {
                return 'two of its variants have the same option values.';
            }
            $seen[$signature] = true;
        }

        return null;
    }

    /** One product with its options and one variant per record, in a single call: all or nothing. */
    public function createGroup(array $records, array $mapping = []): array
    {
        $first = $records[0];
        $group = Variants::groupOf($first) ?? [];

        $values = [];
        foreach ($records as $r) {
            foreach (Variants::groupOf($r)['options'] as $name => $value) {
                $values[$name][$value] = true;
            }
        }

        $variants = array_map(function ($r) {
            $input = $this->variantInput($r, array_map(
                fn ($name, $value) => ['optionName' => (string) $name, 'name' => (string) $value],
                array_keys(Variants::groupOf($r)['options']), array_values(Variants::groupOf($r)['options'])
            ));
            $volume = $this->metafields($r, withVolume: true, withNotes: false);

            return $volume === [] ? $input : $input + ['metafields' => $volume];
        }, $records);

        [$files, $variantFiles, $problems] = $this->productFiles($records);
        $notes = $this->metafields($first, withVolume: false, withNotes: true);

        $input = array_filter([
            'title' => $group['title'] ?? $first['name'],
            'productOptions' => array_map(
                fn ($name, $vals) => ['name' => (string) $name, 'values' => array_map(fn ($v) => ['name' => (string) $v], array_keys($vals))],
                array_keys($values), array_values($values)
            ),
            'variants' => $variants,
            'metafields' => $notes === [] ? null : $notes,
        ], fn ($v) => $v !== null && $v !== '') + $this->productDetailsInput($first, $mapping);

        $product = $this->saveProduct($records, $input, $files, $variantFiles, $problems);

        $made = [];
        foreach ((array) ($product['variants']['nodes'] ?? []) as $v) {
            if (filled($v['sku'] ?? null)) {
                $made[strtolower((string) $v['sku'])] = $v;
            }
        }

        $out = [];
        foreach ($records as $r) {
            $v = $made[strtolower(trim((string) ($r['sku'] ?? '')))] ?? null;
            if ($v === null) {
                $out[(string) $r['source_ref']] = new ConnectorException('Shopify did not return this variant.');

                continue;
            }
            $out[(string) $r['source_ref']] = $this->numericId((string) $v['id']);
            // Stock can be set at once, without waiting for Shopify's search to know the new product.
            $this->variants[strtolower((string) $v['sku'])] = ['item' => (string) ($v['inventoryItem']['id'] ?? ''), 'tracked' => (bool) ($v['inventoryItem']['tracked'] ?? true), 'available' => null];
        }

        return $out;
    }

    private function createProduct(array $r, array $mapping = []): string
    {
        $variant = $this->variantInput($r, [['optionName' => 'Title', 'name' => 'Default Title']]);
        [$files, $variantFiles, $problems] = $this->productFiles([$r]);
        $metafields = $this->metafields($r, withVolume: true, withNotes: true);

        $input = array_filter([
            'title' => $r['name'],
            'productOptions' => [['name' => 'Title', 'values' => [['name' => 'Default Title']]]],
            'variants' => [$variant],
            'metafields' => $metafields === [] ? null : $metafields,
        ], fn ($v) => $v !== null && $v !== '') + $this->productDetailsInput($r, $mapping);

        // A single product has one variant with no choices, so its own picture is simply a product picture.
        $product = $this->saveProduct([$r], $input, $files, [], $problems);

        return $this->numericId((string) ($product['id'] ?? ''));
    }

    private function setStock(array $r, string $location): string
    {
        if ($location === '') {
            throw new ConnectorException('Choose which Shopify location should receive the stock.');
        }

        $sku = trim((string) ($r['sku'] ?? ''));
        $info = $this->variants[strtolower($sku)] ?? null;
        // A product created moments ago can take a few seconds to show up in Shopify's search.
        for ($try = 0; $info === null && $try < 4; $try++) {
            $try === 0 ?: sleep(2);
            $info = $this->findVariants([$sku], $location)[strtolower($sku)] ?? null;
        }
        if ($info === null) {
            throw new ConnectorException('No product with this SKU exists in Shopify. Transfer products first.');
        }

        // Make the item available at the location first; a no-op if it already is.
        $this->throwUserErrors($this->gql(<<<'GQL'
            mutation ($item: ID!, $loc: ID!, $key: String!) {
              inventoryActivate(inventoryItemId: $item, locationId: $loc) @idempotent(key: $key) {
                inventoryLevel { id }
                userErrors { field message }
              }
            }
            GQL, ['item' => $info['item'], 'loc' => $location, 'key' => (string) Str::uuid()])['inventoryActivate'] ?? []);

        $data = $this->gql(<<<'GQL'
            mutation ($input: InventorySetQuantitiesInput!, $key: String!) {
              inventorySetQuantities(input: $input) @idempotent(key: $key) {
                inventoryAdjustmentGroup { id }
                userErrors { field message }
              }
            }
            GQL, ['key' => (string) Str::uuid(), 'input' => [
            'name' => 'available',
            'reason' => 'correction',
            // Refuses to overwrite stock someone else changed since we looked.
            'quantities' => [[
                'inventoryItemId' => $info['item'], 'locationId' => $location,
                'quantity' => (int) round((float) $r['quantity']), 'changeFromQuantity' => (int) ($info['available'] ?? 0),
            ]],
        ]])['inventorySetQuantities'] ?? [];

        $this->throwUserErrors($data);

        return $this->numericId((string) ($data['inventoryAdjustmentGroup']['id'] ?? $info['item']));
    }

    /**
     * Look variants up by SKU, 50 at a time. With a location, also report the stock there.
     *
     * @param  list<string>  $skus
     * @return array<string,array{sku:string,item:string,tracked:bool,available:?int}> keyed by lower-case SKU
     */
    private function findVariants(array $skus, ?string $location = null): array
    {
        $skus = array_values(array_unique(array_filter(array_map('trim', $skus), 'strlen')));
        $found = [];

        foreach (array_chunk($skus, 50) as $chunk) {
            $search = implode(' OR ', array_map(
                fn (string $s) => 'sku:"'.str_replace(['\\', '"'], ['\\\\', '\\"'], $s).'"', $chunk
            ));

            $levels = $location ? 'inventoryLevel(locationId: $loc) { quantities(names: ["available"]) { name quantity } }' : '';
            $data = $this->gql(
                'query ($q: String!'.($location ? ', $loc: ID!' : '').') { productVariants(first: 250, query: $q) { nodes { sku inventoryItem { id tracked '.$levels.' } } } }',
                array_filter(['q' => $search, 'loc' => $location]),
            )['productVariants']['nodes'] ?? [];

            foreach ($data as $v) {
                $sku = (string) ($v['sku'] ?? '');
                // The search is fuzzy; only an exact SKU counts.
                if ($sku === '' || ! in_array(strtolower($sku), array_map('strtolower', $chunk), true)) {
                    continue;
                }
                $available = null;
                foreach ($v['inventoryItem']['inventoryLevel']['quantities'] ?? [] as $q) {
                    if (($q['name'] ?? '') === 'available') {
                        $available = (int) $q['quantity'];
                    }
                }
                $found[strtolower($sku)] = $this->variants[strtolower($sku)] = [
                    'sku' => $sku,
                    'item' => (string) $v['inventoryItem']['id'],
                    'tracked' => (bool) ($v['inventoryItem']['tracked'] ?? false),
                    'available' => $available,
                ];
            }
        }

        return $found;
    }

    // ── Internals ────────────────────────────────────────────────────────

    private function requireProducts(string $entity, string $verb): void
    {
        if ($entity !== 'products') {
            throw new ConnectorException("Shopify cannot {$verb} {$entity} yet.");
        }
    }

    private function version(): string
    {
        return (string) config('connectors.shopify.api_version');
    }

    private function text(mixed $v): ?string
    {
        return ($v === null || $v === '') ? null : (string) $v;
    }

    private function numericId(string $gid): string
    {
        return (string) preg_replace('#^.*/#', '', $gid);
    }

    /** @param array<string,mixed> $payload a mutation result carrying userErrors */
    private function throwUserErrors(array $payload): void
    {
        $errors = $payload['userErrors'] ?? [];
        if ($errors !== []) {
            throw new ConnectorException('Shopify said: '.implode(' ', array_map(fn ($e) => (string) ($e['message'] ?? 'unknown error'), $errors)));
        }
    }

    /**
     * @param  array<string,mixed>  $variables
     * @return array<string,mixed> the response "data"
     */
    private function gql(string $query, array $variables = []): array
    {
        $host = $this->host();
        $attempt = 0;

        while (true) {
            $response = $this->http($host)->asJson()->post(
                "https://{$host}/admin/api/{$this->version()}/graphql.json",
                ['query' => $query, 'variables' => $variables === [] ? new \stdClass : $variables],
            );

            $throttled = $response->status() === 429
                || str_contains((string) json_encode($response->json('errors') ?? ''), 'THROTTLED');
            if ($throttled && ++$attempt <= 2) {
                sleep(1);

                continue;
            }
            if ($throttled) {
                throw new ConnectorException('Shopify is busy right now. Please try again in a minute.');
            }
            if ($failure = $this->failureFor($response->status())) {
                throw new ConnectorException($failure);
            }
            if ($errors = $response->json('errors')) {
                $first = is_array($errors) ? ($errors[0]['message'] ?? 'unknown error') : (string) $errors;
                if (stripos($first, 'not approved to access') !== false) {
                    throw new ConnectorException(self::NOT_APPROVED);
                }
                throw new ConnectorException('Shopify rejected the request: '.$first);
            }

            return (array) $response->json('data', []);
        }
    }

    /** Accepts "store", "store.myshopify.com" or a pasted URL; anything else is refused. */
    private function host(): string
    {
        if ($this->hostName !== null) {
            return $this->hostName;
        }

        $raw = strtolower(trim((string) ($this->credentials['shop'] ?? '')));
        $hasToken = filled($this->credentials['access_token'] ?? null);
        $hasApp = filled($this->credentials['client_id'] ?? null) && filled($this->credentials['client_secret'] ?? null);
        if ($raw === '' || (! $hasToken && ! $hasApp)) {
            throw new ConnectorException('Enter your store address and your Admin API access token.');
        }

        $raw = preg_replace('#^https?://#', '', $raw);
        $raw = explode('/', $raw, 2)[0];
        if (! str_contains($raw, '.')) {
            $raw .= '.myshopify.com';
        }

        if (! preg_match('/^[a-z0-9][a-z0-9-]*\.myshopify\.com$/', $raw)) {
            throw new ConnectorException('Use your .myshopify.com address, for example yourstore.myshopify.com.');
        }

        return $this->hostName = $raw;
    }

    private function base(): PendingRequest
    {
        return Http::acceptJson()
            ->withoutRedirecting()
            ->timeout((int) config('connectors.shopify.timeout'))
            ->connectTimeout(10);
    }

    private function http(string $host): PendingRequest
    {
        return $this->base()->withHeaders(['X-Shopify-Access-Token' => $this->token($host)]);
    }

    /**
     * Apps made in the Shopify Dev Dashboard have no copyable token: the client ID and
     * secret are exchanged for one that lasts 24 hours. Older custom apps still hand
     * out a permanent token. Either way this connector holds it only in memory.
     */
    private function token(string $host): string
    {
        if ($this->token !== null) {
            return $this->token;
        }
        if (filled($this->credentials['access_token'] ?? null)) {
            return $this->token = (string) $this->credentials['access_token'];
        }

        $response = $this->base()->asForm()->post("https://{$host}/admin/oauth/access_token", [
            'grant_type' => 'client_credentials',
            'client_id' => (string) $this->credentials['client_id'],
            'client_secret' => (string) $this->credentials['client_secret'],
        ]);

        if (! $response->successful() || blank($response->json('access_token'))) {
            throw new ConnectorException(
                'Shopify did not accept the Client ID and secret. Check them, and make sure the app is installed on this store '
                .'and was created in the same Shopify organisation as the store.'
            );
        }

        return $this->token = (string) $response->json('access_token');
    }

    private function failureFor(int $status): ?string
    {
        return match (true) {
            $status >= 200 && $status < 300 => null,
            $status === 401 => 'Shopify rejected the access token. Check that you copied the whole token.',
            $status === 403 => 'The token is not allowed to read this store. Check the app is installed and has permissions.',
            $status === 404 => 'We could not find that store. Check the .myshopify.com address.',
            $status === 402, $status === 423 => 'That store is unavailable (frozen or locked), so we cannot connect to it.',
            $status === 429 => 'Shopify is busy right now. Please try again in a minute.',
            $status >= 300 && $status < 400 => 'Shopify redirected the request. Check the .myshopify.com address.',
            default => 'Shopify returned an error ('.$status.'). Please try again.',
        };
    }

    /** @return list<string> */
    private function grantedScopes(PendingRequest $http, string $host): array
    {
        $response = $http->get("https://{$host}/admin/oauth/access_scopes.json");
        if (! $response->successful()) {
            throw new ConnectorException('We connected, but could not read which permissions the token has.');
        }

        return array_values(array_filter(array_map(
            fn ($row) => is_array($row) ? ($row['handle'] ?? null) : null,
            (array) $response->json('access_scopes', []),
        )));
    }

    /** A write_x scope also grants read_x. */
    private function has(array $granted, string $scope): bool
    {
        return in_array($scope, $granted, true)
            || (str_starts_with($scope, 'read_') && in_array('write_'.substr($scope, 5), $granted, true));
    }
}
