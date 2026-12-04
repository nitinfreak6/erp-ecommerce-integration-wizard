<?php

namespace App\Connectors\WooCommerce;

use App\Connectors\ConnectionResult;
use App\Connectors\ConnectorException;
use App\Connectors\Contracts\Connector;
use App\Connectors\Contracts\GroupsVariants;
use App\Connectors\Contracts\SuppliesProductUpdates;
use App\Connectors\Contracts\UpdatesProducts;
use App\Connectors\Support\PlansOrders;
use App\Connectors\Support\PlansProducts;
use App\Connectors\Support\PlansShipments;
use App\Connectors\Support\SafeHtml;
use App\Connectors\Support\SafeUrl;
use App\Connectors\Support\Variants;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * WooCommerce REST API (wc/v3), authenticated with a consumer key and secret.
 *
 * Reads: products (simple products are one record each; every variation of a variable
 *        product is one record; grouped and external products are skipped), inventory (products and
 *        variations that manage their own stock), orders, and fulfilment (completed orders, with the
 *        Shipment Tracking extension's carrier and number when the shop has it).
 * Writes: products (as drafts, so nothing goes live by surprise), inventory (sets the
 *        stock of a simple product that has none yet) and orders (as "pending payment"
 *        so no customer email is triggered).
 *
 * The store URL is visitor-supplied, so it goes through SafeUrl (https outside
 * local development, no private addresses, the resolved IP is pinned) and
 * redirects are never followed.
 *
 * Tried against a real WooCommerce 11 shop: connection, read, create, stock, and
 * both directions with Odoo and Shopify.
 */
class WooCommerceConnector implements Connector, GroupsVariants, SuppliesProductUpdates, UpdatesProducts
{
    use UpdatesWooProducts;
    use PlansOrders;
    use PlansProducts;
    use PlansShipments;

    private const KG = ['kg' => 1.0, 'g' => 0.001, 'lbs' => 0.45359237, 'oz' => 0.028349523];

    private const MAX_PAGES = 30;

    /** Order meta that holds the number an imported order had where it came from. */
    private const REF_META = '_sync_wizard_ref';

    /** @var array{url:string,scheme:string,host:string,port:int,ip:?string}|null */
    private ?array $target = null;

    /** False when the site has no pretty permalinks, so /wp-json/ is not routed. */
    private bool $pretty = true;

    private ?string $weightUnit = null;

    /** @var array<string,array{id:int,type:string,manage_stock:bool,stock:?int}> lower-case SKU => product */
    private array $products = [];

    /**
     * @param  array<string,mixed>  $credentials  url, consumer_key, consumer_secret
     * @param  array<string,mixed>  $context      role (source|target), entities
     */
    public function __construct(private readonly array $credentials, private readonly array $context = []) {}

    public static function credentialFields(): array
    {
        return [
            ['key' => 'url', 'label' => 'Store URL', 'type' => 'url', 'required' => true,
                'question' => "What's your shop's address?", 'placeholder' => 'https://yourshop.com',
                'help' => 'The web address of your WooCommerce shop.'],
            ['key' => 'consumer_key', 'label' => 'Consumer key', 'type' => 'text', 'required' => true,
                'question' => 'Paste your consumer key', 'placeholder' => 'ck_…',
                'help' => 'In WordPress, go to WooCommerce, Settings, Advanced, REST API and add a key with Read/Write access.'],
            ['key' => 'consumer_secret', 'label' => 'Consumer secret', 'type' => 'password', 'required' => true,
                'question' => 'And the consumer secret', 'placeholder' => 'cs_…',
                'help' => 'WooCommerce shows it once, right next to the key.'],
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

    // ── Connection test ──────────────────────────────────────────────────

    public function testConnection(): ConnectionResult
    {
        try {
            $this->json($this->send('GET', 'products', ['per_page' => 1]));

            if (($this->context['role'] ?? 'source') === 'target' && ! $this->canWrite()) {
                return ConnectionResult::failure(
                    'The keys can read your shop but not change it. Create a key with Read/Write access (WooCommerce → Settings → Advanced → REST API).'
                );
            }

            return ConnectionResult::success('Connected to WooCommerce.');
        } catch (ConnectorException $e) {
            return ConnectionResult::failure($e->getMessage());
        } catch (ConnectionException) {
            return ConnectionResult::failure('We could not reach your shop. Check the address and try again.');
        } catch (\Throwable $e) {
            report($e);

            return ConnectionResult::failure('Something went wrong while connecting to WooCommerce.');
        }
    }

    /** An empty batch writes nothing, but is only allowed for keys that may create products. */
    private function canWrite(): bool
    {
        $response = $this->send('POST', 'products/batch', [], [], false);

        return ! in_array($response->status(), [401, 403], true);
    }

    // ── Reading ──────────────────────────────────────────────────────────

    public function count(string $entity): int
    {
        if ($entity === 'orders') {
            $page = $this->send('GET', 'orders', ['per_page' => 1]);
            $this->json($page);

            return (int) $page->header('X-WP-Total');
        }
        if ($entity === 'fulfilment') {
            // A shipment is an order that has been completed.
            $page = $this->send('GET', 'orders', ['per_page' => 1, 'status' => 'completed']);
            $this->json($page);

            return (int) $page->header('X-WP-Total');
        }
        $this->requireProducts($entity === 'inventory' ? 'products' : $entity, 'read');

        $simple = $this->send('GET', 'products', ['type' => 'simple', 'per_page' => 1]);
        $this->json($simple);
        $total = (int) $simple->header('X-WP-Total');

        foreach ($this->parents(['variable']) as $parent) {
            $total += count((array) ($parent['variations'] ?? []));
        }

        return $total;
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

        $need = $offset + $limit;
        $records = [];
        foreach ($this->parents(['simple', 'variable']) as $parent) {
            if (($parent['type'] ?? '') === 'variable') {
                foreach ($this->variations((int) $parent['id']) as $variation) {
                    $records[] = $this->canonicalProduct($variation, $parent);
                }
            } else {
                $records[] = $this->canonicalProduct($parent);
            }
            if (count($records) >= $need) {
                break;
            }
        }

        return array_slice($records, $offset, $limit);
    }

    /** Oldest first, any status except trash. */
    private function fetchOrders(int $limit, int $offset): array
    {
        return array_map(fn ($o) => $this->canonicalOrder($o), $this->orderRows($limit, $offset));
    }

    /**
     * Raw orders, oldest first, a page at a time.
     *
     * @param  array<string,mixed>  $filter  extra query, such as ['status' => 'completed']
     * @return list<array<string,mixed>>
     */
    private function orderRows(int $limit, int $offset, array $filter = []): array
    {
        $perPage = min(100, max(1, $limit));
        $page = intdiv($offset, $perPage) + 1;
        $skip = $offset - ($page - 1) * $perPage;
        $records = [];

        while (count($records) < $skip + $limit && $page <= self::MAX_PAGES) {
            $rows = $this->json($this->send('GET', 'orders', ['per_page' => $perPage, 'page' => $page, 'orderby' => 'id', 'order' => 'asc'] + $filter));
            foreach ($rows as $o) {
                $records[] = $o;
            }
            if (count($rows) < $perPage) {
                break;
            }
            $page++;
        }

        return array_slice($records, $skip, $limit);
    }

    /**
     * The order's number as the other systems know it: an order this wizard imported carries its original
     * number, so it is recognised on the way back.
     *
     * @param  array<string,mixed>  $o
     */
    private function orderReference(array $o): string
    {
        $reference = (string) ($o['number'] ?? $o['id']);
        foreach ((array) ($o['meta_data'] ?? []) as $m) {
            if (($m['key'] ?? '') === self::REF_META && filled($m['value'] ?? null)) {
                $reference = (string) $m['value'];
            }
        }

        return $reference;
    }

    // ── Stock and shipments, read ─────────────────────────────────────────

    /**
     * One stock line per product or variation that manages its own stock. A variation that shares its parent's
     * stock has no count of its own, so it is left out.
     */
    private function fetchStock(int $limit, int $offset): array
    {
        $need = $offset + $limit;
        $records = [];

        $add = function (array $row, ?array $parent = null) use (&$records): void {
            if (($row['manage_stock'] ?? false) !== true || ! is_numeric($row['stock_quantity'] ?? null)) {
                return;
            }
            $product = $this->canonicalProduct($row, $parent);
            $records[] = [
                'source_ref' => (string) $row['id'],
                'sku' => $product['sku'],
                'name' => $product['name'],
                'location' => 'WooCommerce',
                'quantity' => (float) $row['stock_quantity'],
            ];
        };

        foreach ($this->parents(['simple', 'variable']) as $parent) {
            if (($parent['type'] ?? '') === 'variable') {
                foreach ($this->variations((int) $parent['id']) as $variation) {
                    $add($variation, $parent);
                }
            } else {
                $add($parent);
            }
            if (count($records) >= $need) {
                break;
            }
        }

        return array_slice($records, $offset, $limit);
    }

    /**
     * WooCommerce has no shipment record of its own. A completed order is a shipped order, and the tracking
     * comes from the Shipment Tracking extension when the shop has it.
     */
    private function fetchShipments(int $limit, int $offset): array
    {
        return array_map(function (array $o) {
            $tracking = null;
            foreach ((array) ($o['meta_data'] ?? []) as $m) {
                if (($m['key'] ?? '') === '_wc_shipment_tracking_items' && is_array($m['value'] ?? null) && $m['value'] !== []) {
                    $tracking = array_values($m['value'])[0];
                }
            }

            $date = $this->text($o['date_completed_gmt'] ?? null) ? $o['date_completed_gmt'].'Z' : $this->text($o['date_completed'] ?? null);
            if (is_array($tracking) && is_numeric($tracking['date_shipped'] ?? null)) {
                $date = gmdate('Y-m-d\TH:i:s\Z', (int) $tracking['date_shipped']);
            }

            return [
                'source_ref' => (string) $o['id'],
                'order_reference' => $this->orderReference($o),
                'date' => $date,
                'tracking' => is_array($tracking) ? $this->text($tracking['tracking_number'] ?? null) : null,
                'carrier' => is_array($tracking) ? ($this->text($tracking['custom_tracking_provider'] ?? null) ?? $this->text($tracking['tracking_provider'] ?? null)) : null,
                'state' => 'completed',
            ];
        }, $this->orderRows($limit, $offset, ['status' => 'completed']));
    }

    /** @param array<string,mixed> $o */
    private function canonicalOrder(array $o): array
    {
        $reference = $this->orderReference($o);

        $name = trim(($o['billing']['first_name'] ?? '').' '.($o['billing']['last_name'] ?? ''));

        return [
            'source_ref' => (string) $o['id'],
            'reference' => $reference,
            'date' => $this->text($o['date_created_gmt'] ?? null) ? $o['date_created_gmt'].'Z' : $this->text($o['date_created'] ?? null),
            'state' => $this->text($o['status'] ?? null),
            'currency' => $this->text($o['currency'] ?? null),
            'total' => ($o['total'] ?? '') !== '' ? (float) $o['total'] : null,
            'customer' => ['name' => $name !== '' ? $name : null, 'email' => $this->text($o['billing']['email'] ?? null)],
            'lines' => array_map(fn ($l) => [
                'sku' => $this->text($l['sku'] ?? null),
                'name' => $this->text($l['name'] ?? null),
                'quantity' => (float) ($l['quantity'] ?? 0),
                'price' => isset($l['price']) ? (float) $l['price'] : null,
            ], (array) ($o['line_items'] ?? [])),
        ];
    }

    /**
     * Parent products of the given type(s), oldest first. Pages are fetched only as far as
     * the caller reads, so asking for 5 products does not load the whole catalogue.
     *
     * @param  list<string>  $types
     * @return \Generator<int,array<string,mixed>>
     */
    private function parents(array $types): \Generator
    {
        for ($page = 1; $page <= self::MAX_PAGES; $page++) {
            $rows = $this->json($this->send('GET', 'products', ['per_page' => 100, 'page' => $page, 'orderby' => 'id', 'order' => 'asc']));
            foreach ($rows as $row) {
                if (in_array($row['type'] ?? '', $types, true)) {
                    yield $row;
                }
            }
            if (count($rows) < 100) {
                return;
            }
        }
    }

    /**
     * Every variation of a product, oldest first. WooCommerce hands out at most 100 a page.
     *
     * @return list<array<string,mixed>>
     */
    private function variations(int $productId): array
    {
        $all = [];
        for ($page = 1; $page <= self::MAX_PAGES; $page++) {
            $rows = $this->json($this->send('GET', "products/{$productId}/variations", ['per_page' => 100, 'page' => $page, 'orderby' => 'id', 'order' => 'asc']));
            array_push($all, ...array_values($rows));
            if (count($rows) < 100) {
                break;
            }
        }

        return $all;
    }

    /**
     * @param  array<string,mixed>  $p       the product or variation
     * @param  array<string,mixed>|null  $parent  set for a variation
     */
    private function canonicalProduct(array $p, ?array $parent = null): array
    {
        $name = (string) ($parent['name'] ?? $p['name'] ?? '');
        if ($parent !== null) {
            $options = array_values(array_filter(array_map(fn ($a) => $a['option'] ?? null, (array) ($p['attributes'] ?? []))));
            $name = $options === [] ? $name : $name.' - '.implode(', ', $options);
        }

        $source = $parent ?? $p;
        $description = $p['description'] ?? '';
        if ($description === '' && $parent !== null) {
            $description = $parent['description'] ?? '';
        }
        $weight = ($p['weight'] ?? '') === '' ? null : (float) $p['weight'] * (self::KG[$this->weightUnit()] ?? 1.0);

        $record = [
            'source_ref' => (string) $p['id'],
            'sku' => $this->text($p['sku'] ?? null),
            'name' => $name,
            'price' => ($p['regular_price'] ?? '') !== '' ? (float) $p['regular_price'] : (($p['price'] ?? '') !== '' ? (float) $p['price'] : null),
            'cost' => null,   // WooCommerce core has no cost field
            'barcode' => $this->text($p['global_unique_id'] ?? null),
            'weight' => $weight === null ? null : round($weight, 4),
            'description' => SafeHtml::text((string) $description),   // keeps the line breaks between paragraphs
            'category' => $this->category($source),
        ];
        if ($parent !== null) {
            $record['variant'] = ($options ?? []) === [] ? 'Variation' : implode(', ', $options);
            $record['note'] = Variants::NOTE;

            // Which product it belongs to, and which option values make it this variant. A variation that is
            // "any size" has no value to group on, so it stays a single product.
            $attributes = (array) ($p['attributes'] ?? []);
            $named = [];
            foreach ($attributes as $a) {
                if (filled($a['name'] ?? null) && filled($a['option'] ?? null)) {
                    $named[(string) $a['name']] = (string) $a['option'];
                }
            }
            if ($attributes !== [] && count($named) === count($attributes)) {
                $record['group'] = Variants::group('woo:'.$parent['id'], (string) ($parent['name'] ?? ''), count((array) ($parent['variations'] ?? [])), $named);
            }
        }

        return $record;
    }

    /** The first real category. WooCommerce files everything under "Uncategorized" by default, which is not a category. */
    private function category(array $product): ?string
    {
        foreach ((array) ($product['categories'] ?? []) as $c) {
            if (($c['slug'] ?? '') !== 'uncategorized' && filled($c['name'] ?? null)) {
                return (string) $c['name'];
            }
        }

        return null;
    }

    // ── Mapping choices ──────────────────────────────────────────────────

    public function lookups(): array
    {
        $classes = [];
        try {
            foreach ($this->json($this->send('GET', 'taxes/classes')) as $c) {
                $classes[(string) $c['slug']] = (string) $c['name'];
            }
        } catch (ConnectorException) {
            // No access to tax settings: the choice simply does not appear.
        }

        return ['warehouses' => [], 'price_lists' => [], 'tax_codes' => $classes, 'channels' => []];
    }

    public function mappingFields(array $entities): array
    {
        return in_array('products', $entities, true)
            ? [['key' => 'tax_code', 'label' => 'Tax class for new products', 'lookup' => 'tax_codes', 'required' => false,
                'help' => 'Leave empty to use your shop default.']]
            : [];
    }

    // ── Writing ──────────────────────────────────────────────────────────

    public function existingKeys(string $entity, array $keys): array
    {
        if ($entity === 'orders') {
            return $this->importedOrderNumbers($keys);
        }
        $this->requireProducts($entity, 'check');

        return array_values(array_map(fn ($p) => $p['sku'], $this->findBySku($keys)));
    }

    public const TRASHED = 'A product with this SKU is in the WooCommerce Trash, and WooCommerce keeps its SKU reserved.';

    /**
     * An ordinary search does not see the Trash, but WooCommerce still refuses to reuse a trashed product's SKU
     * (seen on a real shop). So the SKUs about to be created are also looked for there, and the dry run says so
     * instead of promising a create that would fail.
     *
     * @param  list<array<string,mixed>>  $records
     * @param  array<string,array<string,mixed>>  $plan
     * @return array<string,array<string,mixed>>
     */
    private function markTrashed(array $records, array $plan): array
    {
        $wanted = [];
        foreach ($records as $r) {
            if (($plan[(string) $r['source_ref']]['action'] ?? '') === 'create' && filled($r['sku'] ?? null)) {
                $wanted[(string) $r['source_ref']] = trim((string) $r['sku']);
            }
        }

        $trashed = [];
        foreach (array_chunk(array_values($wanted), 50) as $chunk) {
            foreach ($this->json($this->send('GET', 'products', ['sku' => implode(',', $chunk), 'status' => 'trash', 'per_page' => 100])) as $p) {
                if (($p['status'] ?? '') === 'trash') {   // checked, in case a shop ignores the filter
                    $trashed[strtolower((string) ($p['sku'] ?? ''))] = true;
                }
            }
        }

        foreach ($wanted as $ref => $sku) {
            if (isset($trashed[strtolower($sku)])) {
                $plan[$ref] = ['action' => 'fail', 'reason' => self::TRASHED];
            }
        }

        return $plan;
    }

    public function plan(string $entity, array $records, array $mapping = []): array
    {
        if ($entity === 'products') {
            return $this->markTrashed($records, $this->planProducts($records));
        }
        if ($entity === 'orders') {
            return $this->planOrders($records, wholeQuantities: true);
        }
        if ($entity === 'fulfilment') {
            return $this->planShipments($records);
        }
        if ($entity !== 'inventory') {
            throw new ConnectorException("Creating {$entity} in WooCommerce is not available yet.");
        }

        $found = $this->findBySku(array_map(fn ($r) => (string) ($r['sku'] ?? ''), $records));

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
                $info === null => ['action' => 'fail', 'reason' => 'No product with this SKU exists in WooCommerce. Transfer products first.', 'missing_product' => true],
                ! in_array($info['type'], ['simple', 'variation'], true) => ['action' => 'fail', 'reason' => 'Stock for variable products is not supported yet. Set it on each variation.'],
                $info['manage_stock'] && ($info['stock'] ?? 0) > 0 => ['action' => 'skip', 'reason' => "Already has {$info['stock']} in stock."],
                default => ['action' => 'create', 'reason' => null],
            };
        }

        return $plan;
    }

    public function create(string $entity, array $record, array $mapping = []): string
    {
        return match ($entity) {
            'products' => $this->createProduct($record, $mapping),
            'inventory' => $this->setStock($record),
            'orders' => $this->createOrder($record),
            'fulfilment' => $this->createShipment($record),
            default => throw new ConnectorException("Creating {$entity} in WooCommerce is not available yet."),
        };
    }

    // ── Shipments ────────────────────────────────────────────────────────

    /** Order meta that holds the tracking line once an order has been marked as shipped. */
    private const SHIPPED_META = '_sync_wizard_shipment';

    /** @var array<string,array<string,mixed>> */
    private array $shippable = [];

    /**
     * Look through the newest orders for these numbers (the shop's own, or the original number of an order
     * the wizard imported) and note which already carry a shipment.
     *
     * @param  list<string>  $references
     */
    protected function findShippableOrders(array $references): array
    {
        $wanted = array_flip(array_map('strtolower', array_filter(array_map('trim', $references), 'strlen')));
        $found = [];

        for ($page = 1; $page <= 5; $page++) {
            $rows = $this->json($this->send('GET', 'orders', ['per_page' => 100, 'page' => $page, 'orderby' => 'id', 'order' => 'desc']));
            foreach ($rows as $o) {
                $shipped = ($o['status'] ?? '') === 'completed';
                $keys = [(string) ($o['number'] ?? $o['id'])];
                foreach ((array) ($o['meta_data'] ?? []) as $m) {
                    if (($m['key'] ?? '') === self::REF_META && filled($m['value'] ?? null)) {
                        $keys[] = (string) $m['value'];
                    }
                    if (($m['key'] ?? '') === self::SHIPPED_META) {
                        $shipped = true;
                    }
                }
                foreach ($keys as $k) {
                    if (isset($wanted[strtolower($k)]) && ! isset($found[strtolower($k)])) {
                        $found[strtolower($k)] = $this->shippable[strtolower($k)] = ['id' => (int) $o['id'], 'shipped' => $shipped];
                    }
                }
            }
            if (count($rows) < 100 || count($found) >= count($wanted)) {
                break;
            }
        }

        return $found;
    }

    /**
     * WooCommerce has no built-in shipment record. The tracking goes in a private order note and on the order,
     * and the status is left alone: completing an order emails the customer, and a free test must not do that.
     */
    private function createShipment(array $s): string
    {
        $ref = strtolower(trim((string) ($s['order_reference'] ?? '')));
        $info = $this->shippable[$ref] ?? $this->findShippableOrders([(string) $s['order_reference']])[$ref] ?? null;
        if ($info === null) {
            throw new ConnectorException('No order with this number exists in WooCommerce. Transfer orders first.');
        }

        $text = $this->shipmentText($s);
        $this->json($this->send('POST', "orders/{$info['id']}/notes", [], ['note' => $text, 'customer_note' => false]));
        $this->json($this->send('PUT', "orders/{$info['id']}", [], ['meta_data' => [['key' => self::SHIPPED_META, 'value' => $text]]]));

        return (string) $info['id'];
    }

    // ── Orders ───────────────────────────────────────────────────────────

    /**
     * Which of these order numbers already exist: orders with that number in this shop, or imported by this
     * wizard from it. WooCommerce cannot search order meta, so look through the newest orders (an import is a
     * new record, so it is among the latest).
     *
     * @param  list<string>  $numbers
     * @return list<string>
     */
    private function importedOrderNumbers(array $numbers): array
    {
        $wanted = array_flip(array_map('strtolower', array_filter(array_map('trim', $numbers), 'strlen')));
        $found = [];

        for ($page = 1; $page <= 5 && $wanted !== []; $page++) {
            $rows = $this->json($this->send('GET', 'orders', ['per_page' => 100, 'page' => $page, 'orderby' => 'id', 'order' => 'desc']));
            foreach ($rows as $o) {
                // The shop's own number, or the original number of an order this wizard imported.
                $own = (string) ($o['number'] ?? $o['id']);
                if (isset($wanted[strtolower($own)])) {
                    $found[] = $own;
                }
                foreach ((array) ($o['meta_data'] ?? []) as $m) {
                    if (($m['key'] ?? '') === self::REF_META && isset($wanted[strtolower((string) $m['value'])])) {
                        $found[] = (string) $m['value'];
                    }
                }
            }
            if (count($rows) < 100) {
                break;
            }
        }

        return array_values(array_unique($found));
    }

    /**
     * "Pending payment": WooCommerce sends no customer email for it, and nothing is charged. The order keeps
     * its own currency and the number it had. WooCommerce stamps it with the import time (its API ignores a
     * supplied date), so the original date goes in the private note that says where the order came from.
     */
    private function createOrder(array $o): string
    {
        $lines = [];
        foreach ((array) $o['lines'] as $l) {
            $qty = (int) round((float) $l['quantity']);
            $total = number_format($qty * (float) ($l['price'] ?? 0), 2, '.', '');
            $line = ['quantity' => $qty, 'subtotal' => $total, 'total' => $total];

            $product = filled($l['sku'] ?? null) ? ($this->findBySku([(string) $l['sku']])[strtolower((string) $l['sku'])] ?? null) : null;
            if ($product !== null) {
                $line['product_id'] = $product['id'];
            } else {
                // WooCommerce insists on a product ID or a SKU even for a free-text line; it does not keep the SKU.
                $line['name'] = (string) (($l['name'] ?? '') ?: (($l['sku'] ?? '') ?: 'Item'));
                $line['sku'] = filled($l['sku'] ?? null) ? (string) $l['sku'] : 'sync-wizard-line';
            }
            $lines[] = $line;
        }

        $name = trim((string) ($o['customer']['name'] ?? ''));
        [$first, $last] = array_pad(explode(' ', $name, 2), 2, '');
        $body = array_filter([
            'status' => 'pending',
            'set_paid' => false,
            'currency' => preg_match('/^[A-Za-z]{3}$/', (string) ($o['currency'] ?? '')) ? strtoupper($o['currency']) : null,
            'billing' => array_filter(['first_name' => $first, 'last_name' => $last, 'email' => $o['customer']['email'] ?? null]),
            'line_items' => $lines,
            'meta_data' => [['key' => self::REF_META, 'value' => (string) $o['reference']]],
        ], fn ($v) => $v !== null && $v !== [] && $v !== '');

        $created = $this->json($this->send('POST', 'orders', [], $body));
        $id = (string) ($created['id'] ?? '');

        // A private note (not shown to the customer). Failing to add it must not fail the order.
        try {
            $this->send('POST', "orders/{$id}/notes", [], ['note' => $this->importNote($o), 'customer_note' => false]);
        } catch (ConnectorException) {
        }

        return $id;
    }

    private function createProduct(array $r, array $mapping): string
    {
        $body = array_filter([
            'name' => $r['name'],
            'type' => 'simple',
            // Drafts are not visible in the shop: a free test must not publish anything.
            'status' => config('connectors.woocommerce.product_status', 'draft'),
            'sku' => $r['sku'] ?? null,
            'regular_price' => number_format((float) ($r['price'] ?? 0), 2, '.', ''),
            'description' => filled($r['description'] ?? null) ? nl2br(e($r['description'])) : null,
            'global_unique_id' => $r['barcode'] ?? null,
            'weight' => $this->weightInStoreUnit($r['weight'] ?? null),
            'manage_stock' => false,
        ], fn ($v) => $v !== null && $v !== '');

        if (($mapping['tax_code'] ?? '') !== '') {
            $body['tax_status'] = 'taxable';
            $body['tax_class'] = $mapping['tax_code'] === 'standard' ? '' : $mapping['tax_code'];
        }

        $created = $this->json($this->send('POST', 'products', [], $body));

        return (string) ($created['id'] ?? '');
    }

    // ── Variants as one product ──────────────────────────────────────────

    public function groupingProblem(array $records): ?string
    {
        $names = null;
        $seen = [];
        foreach ($records as $r) {
            $options = Variants::groupOf($r)['options'] ?? [];
            $keys = array_keys($options);
            sort($keys);
            if ($options === [] || ($names !== null && $keys !== $names)) {
                return 'its variants do not all use the same options.';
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

    /**
     * One variable product (a draft, so nothing reaches the storefront) and one variation per variant.
     * A variation that WooCommerce refuses fails on its own; the others are kept.
     */
    public function createGroup(array $records, array $mapping = []): array
    {
        $first = $records[0];
        $group = Variants::groupOf($first) ?? [];

        $attributes = [];
        foreach ($records as $r) {
            foreach (Variants::groupOf($r)['options'] as $name => $value) {
                $attributes[$name][$value] = true;
            }
        }

        $body = array_filter([
            'name' => $group['title'] ?? $first['name'],
            'type' => 'variable',
            'status' => config('connectors.woocommerce.product_status', 'draft'),
            'description' => filled($first['description'] ?? null) ? nl2br(e($first['description'])) : null,
            'attributes' => array_map(
                fn ($name, $values) => ['name' => (string) $name, 'visible' => true, 'variation' => true, 'options' => array_map('strval', array_keys($values))],
                array_keys($attributes), array_values($attributes)
            ),
        ], fn ($v) => $v !== null && $v !== '');

        if (($mapping['tax_code'] ?? '') !== '') {
            $body['tax_status'] = 'taxable';
            $body['tax_class'] = $mapping['tax_code'] === 'standard' ? '' : $mapping['tax_code'];
        }

        $parent = (int) ($this->json($this->send('POST', 'products', [], $body))['id'] ?? 0);
        if ($parent === 0) {
            throw new ConnectorException('WooCommerce did not create the product.');
        }

        $out = [];
        foreach (array_chunk($records, 100) as $chunk) {
            $items = array_map(fn ($r) => array_filter([
                'sku' => $r['sku'] ?? null,
                'regular_price' => number_format((float) ($r['price'] ?? 0), 2, '.', ''),
                'global_unique_id' => $r['barcode'] ?? null,
                'weight' => $this->weightInStoreUnit($r['weight'] ?? null),
                'attributes' => array_map(fn ($name, $value) => ['name' => (string) $name, 'option' => (string) $value],
                    array_keys(Variants::groupOf($r)['options']), array_values(Variants::groupOf($r)['options'])),
            ], fn ($v) => $v !== null && $v !== ''), $chunk);

            $result = (array) ($this->json($this->send('POST', "products/{$parent}/variations/batch", [], ['create' => $items]))['create'] ?? []);
            foreach ($chunk as $i => $r) {
                $made = $result[$i] ?? [];
                $ref = (string) $r['source_ref'];
                if (isset($made['id']) && ! isset($made['error'])) {
                    $out[$ref] = (string) $made['id'];
                    if (filled($r['sku'] ?? null)) {
                        $this->products[strtolower((string) $r['sku'])] = ['id' => (int) $made['id'], 'parent' => $parent, 'sku' => (string) $r['sku'],
                            'type' => 'variation', 'manage_stock' => false, 'stock' => null];
                    }
                } else {
                    $out[$ref] = new ConnectorException($this->variationError($made));
                }
            }
        }

        return $out;
    }

    /** @param array<string,mixed> $made one failed entry of a batch response */
    private function variationError(array $made): string
    {
        $remote = trim(strip_tags((string) ($made['error']['message'] ?? '')));

        return $remote === '' ? 'WooCommerce did not create this variation.' : 'WooCommerce said: '.mb_substr($remote, 0, 300);
    }

    private function setStock(array $r): string
    {
        $sku = trim((string) ($r['sku'] ?? ''));
        $info = $this->products[strtolower($sku)] ?? null;
        // A product created moments ago might not be cached yet.
        for ($try = 0; $info === null && $try < 3; $try++) {
            $try === 0 ?: sleep(1);
            $info = $this->findBySku([$sku])[strtolower($sku)] ?? null;
        }
        if ($info === null) {
            throw new ConnectorException('No product with this SKU exists in WooCommerce. Transfer products first.');
        }

        $path = ($info['type'] ?? '') === 'variation' && ($info['parent'] ?? 0) > 0
            ? "products/{$info['parent']}/variations/{$info['id']}"
            : "products/{$info['id']}";
        $this->json($this->send('PUT', $path, [], [
            'manage_stock' => true,
            'stock_quantity' => (int) round((float) $r['quantity']),
        ]));

        return (string) $info['id'];
    }

    /**
     * @param  list<string>  $skus
     * @return array<string,array{id:int,parent:int,sku:string,type:string,manage_stock:bool,stock:?int}> keyed by lower-case SKU
     */
    private function findBySku(array $skus): array
    {
        $skus = array_values(array_unique(array_filter(array_map('trim', $skus), 'strlen')));
        $found = [];

        foreach (array_chunk($skus, 50) as $chunk) {
            $rows = $this->json($this->send('GET', 'products', ['sku' => implode(',', $chunk), 'per_page' => 100]));
            foreach ($rows as $p) {
                $sku = (string) ($p['sku'] ?? '');
                if ($sku === '' || ! in_array(strtolower($sku), array_map('strtolower', $chunk), true)) {
                    continue;   // only an exact SKU counts
                }
                $found[strtolower($sku)] = $this->products[strtolower($sku)] = [
                    'id' => (int) $p['id'],
                    'parent' => (int) ($p['parent_id'] ?? 0),
                    'sku' => $sku,
                    'type' => (string) ($p['type'] ?? 'simple'),
                    'manage_stock' => (bool) ($p['manage_stock'] ?? false),
                    'stock' => isset($p['stock_quantity']) ? (int) $p['stock_quantity'] : null,
                ];
            }
        }

        return $found;
    }

    // ── Weight units ─────────────────────────────────────────────────────

    /** The shop's weight unit (kg, g, lbs or oz). Defaults to kg if it cannot be read. */
    private function weightUnit(): string
    {
        if ($this->weightUnit === null) {
            try {
                $unit = (string) ($this->json($this->send('GET', 'settings/products/woocommerce_weight_unit'))['value'] ?? 'kg');
            } catch (ConnectorException) {
                $unit = 'kg';
            }
            $this->weightUnit = isset(self::KG[$unit]) ? $unit : 'kg';
        }

        return $this->weightUnit;
    }

    private function weightInStoreUnit(mixed $kg): ?string
    {
        if (! is_numeric($kg) || (float) $kg <= 0) {
            return null;
        }

        return (string) round((float) $kg / self::KG[$this->weightUnit()], 4);
    }

    // ── HTTP ─────────────────────────────────────────────────────────────

    private function requireProducts(string $entity, string $verb): void
    {
        if ($entity !== 'products') {
            throw new ConnectorException("WooCommerce cannot {$verb} {$entity} yet.");
        }
    }

    private function text(mixed $v): ?string
    {
        return ($v === null || $v === '') ? null : (string) $v;
    }

    /**
     * @param  array<string,mixed>  $query
     * @param  array<string,mixed>|null  $body  JSON body for POST and PUT
     */
    private function send(string $method, string $path, array $query = [], ?array $body = null, bool $failOnError = true): Response
    {
        $target = $this->target();

        for ($attempt = 0; $attempt < 2; $attempt++) {
            $request = $this->pending($target);
            $query = array_filter($query, fn ($v) => $v !== null);
            if ($target['scheme'] === 'http') {
                // Basic auth needs https. Plain http (local development only) falls back to the query string,
                // which WooCommerce itself only accepts on a connection it treats as secure.
                $query += ['consumer_key' => (string) $this->credentials['consumer_key'], 'consumer_secret' => (string) $this->credentials['consumer_secret']];
            }

            // Build the whole URL ourselves: an array of query params would replace ?rest_route=.
            $url = $this->pretty
                ? "{$target['url']}/wp-json/wc/v3/{$path}"
                : "{$target['url']}/?rest_route=".rawurlencode("/wc/v3/{$path}");
            if ($query !== []) {
                $url .= ($this->pretty ? '?' : '&').http_build_query($query);
            }

            $response = match ($method) {
                'GET' => $request->get($url),
                'POST' => $request->asJson()->post($url, $body ?? []),
                'PUT' => $request->asJson()->put($url, $body ?? []),
                default => throw new \InvalidArgumentException($method),
            };

            // No pretty permalinks: WordPress serves the API at ?rest_route= instead of /wp-json/.
            if ($response->status() === 404 && $this->pretty && $attempt === 0 && ! $this->looksLikeWooError($response)) {
                $this->pretty = false;

                continue;
            }

            break;
        }

        if ($failOnError && ($message = $this->failureFor($response))) {
            throw new ConnectorException($message);
        }

        return $response;
    }

    /** @return array{url:string,scheme:string,host:string,port:int,ip:?string} */
    private function target(): array
    {
        if ($this->target === null) {
            if (blank($this->credentials['url'] ?? null) || blank($this->credentials['consumer_key'] ?? null) || blank($this->credentials['consumer_secret'] ?? null)) {
                throw new ConnectorException('Please fill in the store URL, consumer key and consumer secret.');
            }
            $this->target = SafeUrl::resolve((string) $this->credentials['url']);
        }

        return $this->target;
    }

    private function pending(array $target): PendingRequest
    {
        $curl = [CURLOPT_FOLLOWLOCATION => false];   // a redirect could point at an internal host
        if ($target['ip'] !== null) {
            $curl[CURLOPT_RESOLVE] = ["{$target['host']}:{$target['port']}:{$target['ip']}"];
        }

        $request = Http::acceptJson()
            ->withoutRedirecting()
            ->withOptions(['curl' => $curl])
            ->timeout((int) config('connectors.woocommerce.timeout'))
            ->connectTimeout(10);

        return $target['scheme'] === 'https'
            ? $request->withBasicAuth((string) $this->credentials['consumer_key'], (string) $this->credentials['consumer_secret'])
            : $request;
    }

    /** A WooCommerce error body has a "code" such as woocommerce_rest_* or rest_no_route. */
    private function looksLikeWooError(Response $response): bool
    {
        $code = (string) $response->json('code');

        return str_starts_with($code, 'woocommerce_') || ($code !== '' && $code !== 'rest_no_route');
    }

    /** @return array<string,mixed>|list<array<string,mixed>> */
    private function json(Response $response): array
    {
        $data = $response->json();
        if (! is_array($data)) {
            throw new ConnectorException('That address did not answer like a WooCommerce shop. Check the URL, and that WooCommerce is active.');
        }

        return $data;
    }

    private function failureFor(Response $response): ?string
    {
        $status = $response->status();
        if ($status >= 200 && $status < 300) {
            return null;
        }

        // WooCommerce explains its own refusals (duplicate SKU, bad value, ...).
        $remote = trim(strip_tags((string) $response->json('message')));
        $remote = mb_substr($remote, 0, 200);

        return match (true) {
            $status === 401 => 'WooCommerce rejected the API keys. Check the consumer key and secret, and that the key has Read/Write access.',
            $status === 403 => 'These keys are not allowed to do that. Create a key with Read/Write access.',
            $status === 404 => 'We could not find the WooCommerce API at this address. Check the URL, and that WooCommerce is installed and active.',
            $status === 429 => 'Your shop is busy right now. Please try again in a minute.',
            $status >= 300 && $status < 400 => 'The shop redirected the request. Use the exact address of your shop, including https://.',
            $status >= 400 && $status < 500 && $remote !== '' => 'WooCommerce said: '.$remote,
            default => 'WooCommerce returned an error ('.$status.'). Please try again.',
        };
    }
}
