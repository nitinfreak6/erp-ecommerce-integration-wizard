<?php

namespace App\Connectors\Cin7;

use App\Connectors\Support\SafeHtml;
use App\Connectors\Contracts\SuppliesProductUpdates;
use App\Connectors\Contracts\UpdatesProducts;
use App\Connectors\ConnectionResult;
use App\Connectors\ConnectorException;
use App\Connectors\Contracts\Connector;
use App\Connectors\Support\PlansOrders;
use App\Connectors\Support\PlansProducts;
use App\Connectors\Support\PlansShipments;
use App\Connectors\Support\StockElsewhere;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Cin7 Core (formerly DEAR Inventory), external API v2, authenticated with an Account ID and an API
 * Application Key sent as headers. The address is fixed, so a visitor cannot point this at another host.
 *
 * Reads: products, stock levels (summed per SKU by the engine), orders and shipments (with tracking).
 * Writes (create-only, except that existing products are updated when the visitor asks: UpdatesCin7Products):
 *  - products, and a first stock count (a stock adjustment into the chosen location);
 *  - orders, as sales with a DRAFT order, so nothing is reserved, invoiced or posted to the books. A customer who
 *    is not there yet is created with the account's own payment term and accounts. Amounts are never converted, so
 *    an order in another currency is refused;
 *  - shipments, as a line added to the order's note with the carrier and tracking. A real Cin7 fulfilment is not
 *    made: it needs the order authorised, picked and packed, which takes the goods out of stock, and the stock
 *    count moved by this wizard already reflects that they left.
 *
 * Run against a real Cin7 Core trial account on 2026-11-25: all four reads, product and stock writes, with
 * Odoo, Shopify and WooCommerce. What only the live run showed: a new product needs a Status; stock needs a unit
 * cost of at least 0.0001; and a shipped order's status is FULFILLED, not AUTHORISED.
 * A stock count is booked to the first account named "adjust..." (a new account has "Historical Adjustment"),
 * else cost of goods sold. An accountant may prefer another one.
 *
 * Cin7 allows 60 calls a minute per application; a 429 answer is waited out and retried.
 */
class Cin7Connector implements Connector, SuppliesProductUpdates, UpdatesProducts
{
    use UpdatesCin7Products;
    use PlansOrders;
    use PlansProducts;
    use PlansShipments;

    private const BASE = 'https://inventory.dearsystems.com/ExternalApi/v2/';

    private const KG = ['kg' => 1.0, 'g' => 0.001, 'lb' => 0.45359237, 'lbs' => 0.45359237, 'oz' => 0.028349523];

    private const MAX_PAGES = 30;

    /** Cin7 refuses stock with a lower unit cost than this (seen on a live account). */
    private const MIN_UNIT_COST = 0.0001;

    public const NO_COST_NOTE = 'Cin7 Core needs a cost for stock and this product has none yet, so it is counted at 0.0001. Change it in Cin7 Core if you need a real value.';

    /** Sale statuses that are not real orders yet (or any more). */
    private const NOT_ORDERS = ['VOIDED', 'DRAFT', 'QUOTE', 'QUOTED'];

    /**
     * Order statuses that mean there is no order yet. Everything else is one: Cin7 moves a confirmed order on from
     * AUTHORISED (a shipped one reads FULFILLED, seen on a live account), so naming the good ones would lose orders.
     */
    private const NO_ORDER_YET = ['DRAFT', 'VOIDED', 'NOT AVAILABLE'];

    /** @var array<string,string>|null lower-case SKU => SKU, for every product that already exists in Cin7 */
    private ?array $skus = null;

    /** @var array<string,array{id:string,cost:float}> lower-case SKU => product id and average cost */
    private array $productInfo = [];

    /**
     * @param  array<string,mixed>  $credentials  account_id, application_key
     * @param  array<string,mixed>  $context      role, entities
     */
    public function __construct(private readonly array $credentials, private readonly array $context = []) {}

    public static function credentialFields(): array
    {
        return [
            ['key' => 'account_id', 'label' => 'Account ID', 'type' => 'text', 'required' => true,
                'question' => "What's your Cin7 Core Account ID?", 'placeholder' => 'Paste it here',
                'help' => 'In Cin7 Core, open Integrations, then API, and create an API application. The Account ID is shown there.'],
            ['key' => 'application_key', 'label' => 'Application key', 'type' => 'password', 'required' => true,
                'question' => 'Paste your API application key', 'placeholder' => 'Paste it here',
                'help' => 'It is shown once, next to the Account ID, when you create the API application.'],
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

    public function mappingFields(array $entities): array
    {
        $fields = [];
        if (in_array('inventory', $entities, true)) {
            $fields[] = ['key' => 'warehouse', 'label' => 'Location that receives the stock', 'lookup' => 'warehouses', 'required' => true,
                'help' => 'Stock is counted into this Cin7 Core location.'];
        }
        if (in_array('orders', $entities, true)) {
            $fields[] = ['key' => 'tax_code', 'label' => 'Tax rule for imported orders', 'lookup' => 'tax_codes', 'required' => true,
                'help' => 'Cin7 Core needs a tax rule on every order. Prices are copied as they are, as amounts before tax.'];
        }

        return $fields;
    }

    /** @var array<string,mixed>|null */
    private ?array $lookups = null;

    public function lookups(): array
    {
        if ($this->lookups !== null) {
            return $this->lookups;   // asked for once per stock line, and Cin7 allows only 60 calls a minute
        }

        $locations = [];
        foreach ((array) ($this->get('ref/location', ['Page' => 1, 'Limit' => 200])['LocationList'] ?? []) as $l) {
            if (! ($l['IsDeprecated'] ?? false)) {
                $locations[(string) $l['ID']] = (string) $l['Name'];
            }
        }

        $taxes = [];
        try {
            foreach ($this->taxRules() as $name => $rate) {
                $taxes[$name] = $name.' ('.rtrim(rtrim(number_format($rate, 2, '.', ''), '0'), '.').'%)';
            }
        } catch (ConnectorException) {
            // No access to the tax rules: the choice simply does not appear, and stock still works.
        }

        return $this->lookups = ['warehouses' => $locations, 'price_lists' => [], 'tax_codes' => $taxes, 'channels' => []];
    }

    // ── Connection test ──────────────────────────────────────────────────

    public function testConnection(): ConnectionResult
    {
        try {
            $me = $this->get('me');

            return ConnectionResult::success('Connected to Cin7 Core.', ['company' => (string) ($me['Company'] ?? '')]);
        } catch (ConnectorException $e) {
            return ConnectionResult::failure($e->getMessage());
        } catch (ConnectionException) {
            return ConnectionResult::failure('We could not reach Cin7 Core. Please try again in a moment.');
        } catch (\Throwable $e) {
            report($e);

            return ConnectionResult::failure('Something went wrong while connecting to Cin7 Core.');
        }
    }

    // ── Reading ──────────────────────────────────────────────────────────

    public function count(string $entity): int
    {
        return match ($entity) {
            'products' => (int) ($this->get('product', ['Page' => 1, 'Limit' => 1])['Total'] ?? 0),
            'inventory' => (int) ($this->get('ref/productavailability', ['Page' => 1, 'Limit' => 1])['Total'] ?? 0),
            'orders' => iterator_count($this->orderRows()),   // the list also holds quotes and drafts, which are not moved
            'fulfilment' => iterator_count($this->shippedSales()),
            default => throw new ConnectorException("Cin7 Core cannot read {$entity}."),
        };
    }

    public function fetch(string $entity, int $limit, int $offset = 0): array
    {
        return match ($entity) {
            'products' => $this->fetchProducts($limit, $offset),
            'inventory' => $this->fetchInventory($limit, $offset),
            'orders' => $this->fetchOrders($limit, $offset),
            'fulfilment' => $this->fetchShipments($limit, $offset),
            default => throw new ConnectorException("Cin7 Core cannot read {$entity}."),
        };
    }

    /**
     * The pages of a paged endpoint, a page at a time, as far as the caller reads.
     *
     * @return \Generator<int,array<string,mixed>> the rows
     */
    private function rows(string $path, string $root, int $perPage = 100): \Generator
    {
        for ($page = 1; $page <= self::MAX_PAGES; $page++) {
            $data = $this->get($path, ['Page' => $page, 'Limit' => $perPage]);
            $rows = (array) ($data[$root] ?? []);
            yield from $rows;
            if (count($rows) < $perPage) {
                return;
            }
        }
    }

    private function fetchProducts(int $limit, int $offset): array
    {
        $out = [];
        foreach ($this->rows('product', 'Products', min(1000, max(1, $offset + $limit))) as $i => $p) {
            $out[] = $this->canonicalProduct($p);
            if (count($out) >= $offset + $limit) {
                break;
            }
        }

        return array_slice($out, $offset, $limit);
    }

    /** @param array<string,mixed> $p */
    private function canonicalProduct(array $p): array
    {
        $unit = strtolower((string) ($p['WeightUnits'] ?? 'kg'));
        $weight = ($p['Weight'] ?? null) === null || (float) $p['Weight'] == 0.0 ? null : round((float) $p['Weight'] * (self::KG[$unit] ?? 1.0), 4);

        return [
            'source_ref' => (string) $p['ID'],
            'sku' => $this->text($p['SKU'] ?? null),
            'name' => $this->text($p['Name'] ?? null),
            'price' => isset($p['PriceTier1']) ? (float) $p['PriceTier1'] : null,
            'cost' => isset($p['AverageCost']) ? (float) $p['AverageCost'] : null,
            'barcode' => $this->text($p['Barcode'] ?? null),
            'weight' => $weight,
            'description' => SafeHtml::text((string) ($p['Description'] ?? '') ?: (string) ($p['ShortDescription'] ?? '')),
            'category' => $this->text($p['Category'] ?? null),
        ];
    }

    private function fetchInventory(int $limit, int $offset): array
    {
        $out = [];
        foreach ($this->rows('ref/productavailability', 'ProductAvailabilityList', 1000) as $r) {
            $out[] = [
                'source_ref' => (string) ($r['ID'] ?? $r['SKU']).'|'.(string) ($r['Location'] ?? ''),
                'sku' => $this->text($r['SKU'] ?? null),
                'name' => $this->text($r['Name'] ?? null),
                'location' => $this->text($r['Location'] ?? null),
                'quantity' => isset($r['OnHand']) ? (float) $r['OnHand'] : null,
            ];
            if (count($out) >= $offset + $limit) {
                break;
            }
        }

        return array_slice($out, $offset, $limit);
    }

    /** Sale list rows that are real orders. */
    private function orderRows(): \Generator
    {
        foreach ($this->rows('saleList', 'SaleList') as $row) {
            $status = strtoupper((string) ($row['Status'] ?? ''));
            $order = strtoupper((string) ($row['OrderStatus'] ?? ''));
            if (in_array($status, self::NOT_ORDERS, true) || in_array($order, self::NO_ORDER_YET, true)) {
                continue;
            }
            yield $row;
        }
    }

    /** Sale list rows that have shipped. */
    private function shippedSales(): \Generator
    {
        foreach ($this->orderRows() as $row) {
            if (in_array(strtoupper((string) ($row['CombinedShippingStatus'] ?? '')), ['SHIPPED', 'PARTIALLY SHIPPED'], true)) {
                yield $row;
            }
        }
    }

    private function fetchOrders(int $limit, int $offset): array
    {
        $out = [];
        foreach ($this->orderRows() as $row) {
            $detail = $this->get('sale', ['ID' => $row['SaleID']]);
            $lines = (array) ($detail['Order']['Lines'] ?? []);

            $out[] = [
                'source_ref' => (string) $row['SaleID'],
                'reference' => $this->referenceOf($row, $detail),
                'date' => $this->text($row['OrderDate'] ?? null),
                'state' => $this->text($row['Status'] ?? null),
                'currency' => $this->text($row['CustomerCurrency'] ?? ($detail['CustomerCurrency'] ?? null)),
                'total' => isset($detail['Order']['Total']) ? (float) $detail['Order']['Total'] : (isset($row['InvoiceAmount']) ? (float) $row['InvoiceAmount'] : null),
                'customer' => [
                    'name' => $this->text($detail['Customer'] ?? ($row['Customer'] ?? null)),
                    'email' => $this->text($detail['Email'] ?? null),
                ],
                'lines' => array_map(fn ($l) => [
                    'sku' => $this->text($l['SKU'] ?? null),
                    'name' => $this->text($l['Name'] ?? null),
                    'quantity' => (float) ($l['Quantity'] ?? 0),
                    'price' => isset($l['Price']) ? (float) $l['Price'] : null,
                ], $lines),
            ];
            if (count($out) >= $offset + $limit) {
                break;
            }
        }

        return array_slice($out, $offset, $limit);
    }

    /** One record per shipped fulfilment, with the tracking number and carrier from its shipment line. */
    private function fetchShipments(int $limit, int $offset): array
    {
        $out = [];
        foreach ($this->shippedSales() as $row) {
            $detail = $this->get('sale', ['ID' => $row['SaleID']]);

            foreach ((array) ($detail['Fulfilments'] ?? []) as $f) {
                $ship = array_values(array_filter((array) ($f['Ship']['Lines'] ?? []), fn ($l) => ($l['IsShipped'] ?? false) || filled($l['TrackingNumber'] ?? null)));
                if ($ship === []) {
                    continue;
                }
                $first = $ship[0];
                $out[] = [
                    'source_ref' => (string) ($f['TaskID'] ?? $row['SaleID']),
                    'order_reference' => $this->referenceOf($row, $detail),
                    'date' => $this->text($first['ShipmentDate'] ?? null),
                    'tracking' => $this->text($first['TrackingNumber'] ?? null),
                    'carrier' => $this->text($first['Carrier'] ?? null),
                    'state' => 'shipped',
                ];
            }
            if (count($out) >= $offset + $limit) {
                break;
            }
        }

        return array_slice($out, $offset, $limit);
    }

    // ── Writing (products) ───────────────────────────────────────────────

    public function existingKeys(string $entity, array $keys): array
    {
        if ($entity === 'orders') {
            return array_values(array_filter($keys, fn ($k) => trim((string) $k) !== '' && $this->saleByReference((string) $k) !== null));
        }
        if ($entity !== 'products') {
            throw new ConnectorException("Cin7 Core cannot check duplicates for {$entity}.");
        }

        // One pass over the product list is cheaper than a call per SKU (Cin7 allows 60 calls a minute).
        if ($this->skus === null) {
            $this->skus = [];
            foreach ($this->rows('product', 'Products', 1000) as $p) {
                $this->skus[strtolower((string) ($p['SKU'] ?? ''))] = (string) ($p['SKU'] ?? '');
                $this->productInfo[strtolower((string) ($p['SKU'] ?? ''))] = ['id' => (string) ($p['ID'] ?? ''), 'cost' => (float) ($p['AverageCost'] ?? 0)];
            }
        }

        return array_values(array_filter(
            array_map(fn ($k) => $this->skus[strtolower($k)] ?? null, array_filter($keys, 'strlen'))
        ));
    }

    public function plan(string $entity, array $records, array $mapping = []): array
    {
        return match ($entity) {
            'products' => $this->planProducts($records),
            'inventory' => $this->planStock($records, $mapping),
            'orders' => $this->planSales($records, $mapping),
            'fulfilment' => $this->planShipments($records),
            default => throw new ConnectorException("Creating {$entity} in Cin7 Core is not available yet."),
        };
    }

    public function create(string $entity, array $record, array $mapping = []): string
    {
        if ($entity === 'inventory') {
            return $this->setStock($record, $mapping);
        }
        if ($entity === 'orders') {
            return $this->createSale($record, $mapping);
        }
        if ($entity === 'fulfilment') {
            return $this->addShipmentNote($record);
        }
        if ($entity !== 'products') {
            throw new ConnectorException("Creating {$entity} in Cin7 Core is not available yet.");
        }

        $body = array_filter([
            'SKU' => $record['sku'],
            'Name' => $record['name'],
            'Category' => $this->categoryFor($record['category'] ?? null),
            'Type' => 'Stock',
            'Status' => 'Active',   // required (Cin7 has no draft status for products)
            'CostingMethod' => 'FIFO',
            'UOM' => $this->unit(),
            'Barcode' => $record['barcode'] ?? null,
            'PriceTier1' => isset($record['price']) ? (float) $record['price'] : null,
            'Description' => $record['description'] ?? null,
            'Weight' => ! empty($record['weight']) ? (float) $record['weight'] : null,   // Cin7 holds weight in kilograms
        ], fn ($v) => $v !== null && $v !== '');

        $created = $this->send('POST', 'product', [], $body);
        $id = $created['ID'] ?? $created['Products'][0]['ID'] ?? null;
        if ($id === null) {
            throw new ConnectorException('Cin7 Core accepted the product but did not say what it was called.');
        }

        $this->skus[strtolower((string) $record['sku'])] = (string) $record['sku'];
        // Its cost, if the source had one, is what a stock count in this same transfer is valued at.
        $this->productInfo[strtolower((string) $record['sku'])] = ['id' => (string) $id, 'cost' => (float) ($record['cost'] ?? 0)];

        return (string) $id;
    }

    // ── Writing (a first stock count) ────────────────────────────────────

    /** @var array<string,float>|null lower-case "sku|location name" => on hand */
    private ?array $onHand = null;

    /** @return array{id:string,name:string} */
    private function locationFrom(array $mapping): array
    {
        $id = (string) ($mapping['warehouse'] ?? '');
        $name = $this->lookups()['warehouses'][$id] ?? null;
        if ($id === '' || $name === null) {
            throw new ConnectorException('Choose the Cin7 Core location that should receive the stock.');
        }

        return ['id' => $id, 'name' => $name];
    }

    private function planStock(array $records, array $mapping): array
    {
        $location = $this->locationFrom($mapping);
        $this->existingKeys('products', []);   // loads the product list once
        if ($this->onHand === null) {
            $this->onHand = [];
            foreach ($this->rows('ref/productavailability', 'ProductAvailabilityList', 1000) as $r) {
                // Added up: one location can have several lines (batches, bins).
                $at = (string) ($r['Location'] ?? '');
                $this->onHand[strtolower((string) ($r['SKU'] ?? ''))][$at] = ($this->onHand[strtolower((string) ($r['SKU'] ?? ''))][$at] ?? 0) + (float) ($r['OnHand'] ?? 0);
            }
        }

        $plan = [];
        foreach ($records as $r) {
            $ref = (string) $r['source_ref'];
            $sku = trim((string) ($r['sku'] ?? ''));
            $qty = $r['quantity'] ?? null;
            $have = 0.0;
            $elsewhere = [];
            foreach ($this->onHand[strtolower($sku)] ?? [] as $at => $quantity) {
                if (strcasecmp((string) $at, $location['name']) === 0) {
                    $have += $quantity;
                } elseif ($quantity > 0) {
                    $elsewhere[(string) $at] = $quantity;
                }
            }

            $plan[$ref] = match (true) {
                $sku === '' => ['action' => 'fail', 'reason' => 'The stock line has no SKU.'],
                $qty === null || $qty < 0 => ['action' => 'fail', 'reason' => 'The quantity is missing or negative.'],
                (float) $qty === 0.0 => ['action' => 'skip', 'reason' => 'There is no stock to count in: the quantity is 0.'],
                // missing_product lets the engine accept this when the same transfer is creating the product, and
                // note_if_created is what to say about it then (the new product has no cost in Cin7 yet).
                ! isset($this->productInfo[strtolower($sku)]) => ['action' => 'fail', 'reason' => 'No product with this SKU exists in Cin7 Core. Transfer products first.', 'missing_product' => true, 'note_if_created' => $this->costNote($r, ['cost' => 0.0])],
                $have > 0 => ['action' => 'skip', 'reason' => "Already has stock in {$location['name']}."],
                $elsewhere !== [] => StockElsewhere::skip($elsewhere),
                default => ['action' => 'create', 'reason' => $this->costNote($r, $this->productInfo[strtolower($sku)])],
            };
        }

        return $plan;
    }

    /**
     * What one unit is worth: the cost the source sent with the stock line, else what Cin7 knows about the product.
     * A product moved earlier without stock has no cost in Cin7, so the source's figure is the one that counts.
     *
     * @param  array<string,mixed>  $line
     * @param  array{id:string,cost:float}  $product
     */
    private function unitCost(array $line, array $product): float
    {
        return (float) ($line['cost'] ?? 0) > 0 ? (float) $line['cost'] : $product['cost'];
    }

    /**
     * What a person should know about the value this stock will get, if anything. A cost in another currency is
     * used as it is (never converted), so that is said on the dry run and the results.
     *
     * @param  array<string,mixed>  $line
     * @param  array{cost:float}  $product
     */
    private function costNote(array $line, array $product): ?string
    {
        if ($this->unitCost($line, $product) < self::MIN_UNIT_COST) {
            return self::NO_COST_NOTE;
        }
        $currency = strtoupper(trim((string) ($line['cost_currency'] ?? '')));
        if ((float) ($line['cost'] ?? 0) > 0 && $currency !== '' && $this->baseCurrency() !== '' && $currency !== $this->baseCurrency()) {
            return "Not converted: stock costs in {$currency} keep the same numbers but count as {$this->baseCurrency()}, your Cin7 Core account's currency, so check the stock value in Cin7 Core.";
        }

        return null;
    }

    /** A first count only: the plan skips anything that already has stock, so existing stock is never changed. */
    private function setStock(array $r, array $mapping): string
    {
        $location = $this->locationFrom($mapping);
        $sku = trim((string) ($r['sku'] ?? ''));
        $this->existingKeys('products', []);
        $product = $this->productInfo[strtolower($sku)] ?? null;
        if ($product === null) {
            throw new ConnectorException('No product with this SKU exists in Cin7 Core. Transfer products first.');
        }

        $body = array_filter([
            'Status' => 'COMPLETED',
            'EffectiveDate' => gmdate('Y-m-d\TH:i:s.000'),
            'Reference' => 'Free Sync Wizard first count',
            'Account' => $this->adjustmentAccount(),
            'Lines' => [[
                'ProductID' => $product['id'], 'SKU' => $sku, 'LocationID' => $location['id'], 'Location' => $location['name'],
                'Quantity' => (float) $r['quantity'], 'UnitCost' => max(self::MIN_UNIT_COST, $this->unitCost($r, $product)),
            ]],
        ], fn ($v) => $v !== null);

        $created = $this->send('POST', 'stockadjustment', [], $body);
        $id = $created['TaskID'] ?? null;
        if ($id === null) {
            throw new ConnectorException('Cin7 Core accepted the stock count but did not say what it was called.');
        }

        return (string) $id;
    }

    private bool $accountKnown = false;

    private ?string $account = null;

    /** The account Cin7 books a stock adjustment against: one named for adjustments, else cost of goods. */
    private function adjustmentAccount(): ?string
    {
        if (! $this->accountKnown) {
            $this->accountKnown = true;
            $accounts = (array) ($this->get('ref/account', ['Page' => 1, 'Limit' => 500])['AccountsList'] ?? []);
            foreach (['/adjust/i', '/cost of (goods|sales)/i'] as $pattern) {
                foreach ($accounts as $a) {
                    if (($a['Status'] ?? 'ACTIVE') !== 'DEPRECATED' && preg_match($pattern, (string) ($a['Name'] ?? ''))) {
                        return $this->account = (string) $a['Code'];
                    }
                }
            }
        }

        return $this->account;
    }

    /** @var array<string,string> */
    private array $categories = [];

    private ?string $unitName = null;

    /** Cin7 insists the category exists, so make it if it does not. */
    private function categoryFor(?string $name): string
    {
        $name = mb_substr(trim((string) $name) ?: 'General', 0, 50);
        $key = strtolower($name);

        if (! isset($this->categories[$key])) {
            $found = (array) ($this->get('ref/category', ['Page' => 1, 'Limit' => 1, 'Name' => $name])['CategoryList'] ?? []);
            foreach ($found as $c) {
                if (strcasecmp((string) $c['Name'], $name) === 0) {
                    return $this->categories[$key] = (string) $c['Name'];
                }
            }
            $this->send('POST', 'ref/category', [], ['Name' => $name]);
            $this->categories[$key] = $name;
        }

        return $this->categories[$key];
    }

    /** Products need a unit of measure that exists: "Item" if there is one, otherwise the first. */
    private function unit(): string
    {
        if ($this->unitName === null) {
            $units = array_map(fn ($u) => (string) $u['Name'], (array) ($this->get('ref/unit', ['Page' => 1, 'Limit' => 100])['UnitList'] ?? []));
            $this->unitName = in_array('Item', $units, true) ? 'Item' : ($units[0] ?? 'Item');
        }

        return $this->unitName;
    }

    // ── Writing (orders, as drafts) ──────────────────────────────────────

    /** The start of the note this wizard puts on every order it imports. */
    private const IMPORTED = 'Imported by Free Sync Wizard';

    private const SHIPPED_BY_US = 'Moved by Free Sync Wizard';

    /** @var array<string,array<string,mixed>|null> lower-case order number => the sale that has it, or null */
    private array $salesByReference = [];

    /**
     * The sale that carries this number: as the customer's reference (an order this wizard imported keeps its
     * original number there) or as Cin7's own order number. A voided sale does not count.
     *
     * @return array<string,mixed>|null a sale list row
     */
    private function saleByReference(string $reference): ?array
    {
        $reference = trim($reference);
        $key = strtolower($reference);
        if (! array_key_exists($key, $this->salesByReference)) {
            $found = null;
            $rows = (array) ($this->get('saleList', ['Page' => 1, 'Limit' => 100, 'Search' => $reference])['SaleList'] ?? []);
            foreach (['CustomerReference', 'OrderNumber'] as $field) {
                foreach ($rows as $row) {
                    // The search also matches parts of names and numbers: only the exact number counts.
                    if ($found === null && strtoupper((string) ($row['Status'] ?? '')) !== 'VOIDED' && strcasecmp(trim((string) ($row[$field] ?? '')), $reference) === 0) {
                        $found = $row;
                    }
                }
            }
            $this->salesByReference[$key] = $found;
        }

        return $this->salesByReference[$key];
    }

    private ?string $baseCurrency = null;

    private function baseCurrency(): string
    {
        return $this->baseCurrency ??= strtoupper((string) ($this->get('me')['Currency'] ?? ''));
    }

    /** @var array<string,float>|null active sales tax rules, name => percent */
    private ?array $taxRules = null;

    /** @return array<string,float> */
    private function taxRules(): array
    {
        if ($this->taxRules === null) {
            $rules = [];
            foreach ($this->listIn($this->get('ref/tax', ['Page' => 1, 'Limit' => 200])) as $t) {
                if (($t['IsActive'] ?? true) && ($t['IsTaxForSale'] ?? false)) {
                    $rules[(string) $t['Name']] = (float) ($t['TaxPercent'] ?? 0);
                }
            }
            $this->taxRules = $rules;
        }

        return $this->taxRules;
    }

    /** @return array{0:string,1:float} the chosen tax rule and its percent */
    private function taxRuleFrom(array $mapping): array
    {
        $name = (string) ($mapping['tax_code'] ?? '');
        $rules = $this->taxRules();
        if ($name === '' || ! array_key_exists($name, $rules)) {
            throw new ConnectorException('Choose the Cin7 Core tax rule to put on imported orders.');
        }

        return [$name, $rules[$name]];
    }

    /** The rows of an answer that holds one list next to its paging numbers. */
    private function listIn(array $answer): array
    {
        foreach ($answer as $value) {
            if (is_array($value)) {
                return array_values(array_filter($value, 'is_array'));
            }
        }

        return [];
    }

    private function otherCurrency(array $order): ?string
    {
        $currency = strtoupper(trim((string) ($order['currency'] ?? '')));

        return $currency !== '' && $this->baseCurrency() !== '' && $currency !== $this->baseCurrency() ? $currency : null;
    }

    /**
     * An order can go in when it is new, in the account's currency, and every line is a product Cin7 already has
     * (a Cin7 order line cannot be free text). missing_skus lets the engine accept an order whose products the
     * same transfer is creating.
     */
    private function planSales(array $records, array $mapping): array
    {
        $this->taxRuleFrom($mapping);
        $plan = $this->planOrders($records);
        $this->existingKeys('products', []);   // loads the product list once

        foreach ($records as $r) {
            $ref = (string) $r['source_ref'];
            if (($plan[$ref]['action'] ?? '') !== 'create') {
                continue;
            }
            $skus = array_map(fn ($l) => trim((string) ($l['sku'] ?? '')), (array) $r['lines']);
            $missing = array_values(array_unique(array_filter($skus, fn ($s) => $s !== '' && ! isset($this->productInfo[strtolower($s)]))));

            if ($currency = $this->otherCurrency($r)) {
                $plan[$ref] = ['action' => 'fail', 'reason' => "This order is in {$currency}, but this Cin7 Core account works in {$this->baseCurrency()}. Amounts are not converted, so it was not copied."];
            } elseif (in_array('', $skus, true)) {
                $plan[$ref] = ['action' => 'fail', 'reason' => 'A line on this order has no SKU, and Cin7 Core only takes order lines for its own products.'];
            } elseif ($missing !== []) {
                $plan[$ref] = ['action' => 'fail', 'reason' => 'Not a product in Cin7 Core yet: '.implode(', ', array_slice($missing, 0, 5)).'. Transfer products first.', 'missing_skus' => $missing];
            }
        }

        return $plan;
    }

    private function createSale(array $order, array $mapping): string
    {
        [$rule, $percent] = $this->taxRuleFrom($mapping);
        if ($currency = $this->otherCurrency($order)) {
            throw new ConnectorException("This order is in {$currency}, but this Cin7 Core account works in {$this->baseCurrency()}.");
        }
        $this->existingKeys('products', []);

        // Every line is checked before anything is made, so a bad order leaves nothing behind.
        $lines = [];
        foreach ((array) ($order['lines'] ?? []) as $l) {
            $sku = trim((string) ($l['sku'] ?? ''));
            $product = $this->productInfo[strtolower($sku)] ?? null;
            if ($sku === '' || $product === null) {
                throw new ConnectorException('Not a product in Cin7 Core yet: '.($sku !== '' ? $sku : 'a line with no SKU').'. Transfer products first.');
            }
            $quantity = (float) $l['quantity'];
            $price = round((float) ($l['price'] ?? 0), 4);
            $total = round($quantity * $price, 2);
            $lines[] = [
                'ProductID' => $product['id'], 'SKU' => $sku, 'Name' => (string) (($l['name'] ?? '') ?: $sku),
                'Quantity' => $quantity, 'Price' => $price, 'Tax' => round($total * $percent / 100, 2), 'TaxRule' => $rule, 'Total' => $total,
            ];
        }

        $reference = (string) $order['reference'];
        $sale = $this->send('POST', 'sale', [], array_filter([
            'CustomerID' => $this->customerFor((array) ($order['customer'] ?? []), $rule),
            'CustomerReference' => $reference,
            'SaleOrderDate' => filled($order['date'] ?? null) ? \Illuminate\Support\Carbon::parse($order['date'])->utc()->format('Y-m-d\TH:i:s') : null,
            'Note' => $this->importNote($order),
        ], fn ($v) => $v !== null));

        $id = (string) ($sale['ID'] ?? '');
        if ($id === '') {
            throw new ConnectorException('Cin7 Core did not say which sale it created.');
        }

        try {
            $this->send('POST', 'sale/order', [], ['SaleID' => $id, 'Status' => 'DRAFT', 'Lines' => $lines]);
        } catch (ConnectorException $e) {
            // The sale without its lines would count as "already exists" next time, so it is voided.
            try {
                $this->send('DELETE', 'sale', ['ID' => $id, 'Void' => 'true']);
            } catch (ConnectorException) {
                throw new ConnectorException($e->getMessage().' An empty sale for order '.$reference.' was left in Cin7 Core: void it there before trying again.');
            }
            throw $e;
        }

        $this->salesByReference[strtolower(trim($reference))] = ['SaleID' => $id, 'CustomerReference' => $reference];

        return $id;
    }

    /** @var array<string,string> lower-case customer name => id */
    private array $customers = [];

    /** @var array{PaymentTerm:string,AccountReceivable:string,RevenueAccount:string}|null */
    private ?array $customerDefaults = null;

    /** The customer with this name, otherwise a new one (Cin7 Core keeps customer names unique). */
    private function customerFor(array $customer, string $taxRule): string
    {
        $email = trim((string) ($customer['email'] ?? ''));
        $name = mb_substr(trim((string) ($customer['name'] ?? '')) ?: ($email ?: 'Online customer'), 0, 100);
        $key = mb_strtolower($name);
        if (isset($this->customers[$key])) {
            return $this->customers[$key];
        }

        foreach ((array) ($this->get('customer', ['Page' => 1, 'Limit' => 100, 'Name' => $name])['CustomerList'] ?? []) as $c) {
            if (strcasecmp(trim((string) ($c['Name'] ?? '')), $name) === 0) {
                $theirs = strtoupper((string) ($c['Currency'] ?? ''));
                if ($theirs !== '' && $this->baseCurrency() !== '' && $theirs !== $this->baseCurrency()) {
                    throw new ConnectorException("The Cin7 Core customer {$name} is set up in {$theirs}, so this order was not added to them.");
                }

                return $this->customers[$key] = (string) $c['ID'];
            }
        }

        $body = ['Name' => $name, 'Status' => 'Active', 'Currency' => $this->baseCurrency(), 'TaxRule' => $taxRule] + $this->customerDefaults();
        if ($email !== '') {
            $body['Contacts'] = [['Name' => $name, 'Email' => $email, 'Default' => true]];
        }

        $made = $this->send('POST', 'customer', [], $body);
        $id = (string) ($made['CustomerList'][0]['ID'] ?? $made['ID'] ?? '');
        if ($id === '') {
            throw new ConnectorException('Cin7 Core did not say which customer it created.');
        }

        return $this->customers[$key] = $id;
    }

    /**
     * What Cin7 Core insists on for a new customer, taken from the account itself: its default (else first active)
     * payment term, its accounts receivable account, and its sales account.
     *
     * @return array{PaymentTerm:string,AccountReceivable:string,RevenueAccount:string}
     */
    private function customerDefaults(): array
    {
        if ($this->customerDefaults !== null) {
            return $this->customerDefaults;
        }

        $terms = array_values(array_filter($this->listIn($this->get('ref/paymentterm', ['Page' => 1, 'Limit' => 100])), fn ($t) => $t['IsActive'] ?? true));
        $term = collect($terms)->firstWhere('IsDefault', true) ?? $terms[0] ?? null;

        $accounts = array_values(array_filter(
            (array) ($this->get('ref/account', ['Page' => 1, 'Limit' => 500])['AccountsList'] ?? []),
            fn ($a) => strtoupper((string) ($a['Status'] ?? 'ACTIVE')) === 'ACTIVE' && filled($a['Code'] ?? null),
        ));
        $first = fn (callable ...$tests) => collect($tests)->map(fn ($test) => collect($accounts)->first($test))->filter()->first();

        $receivable = $first(
            fn ($a) => strcasecmp((string) ($a['SystemAccount'] ?? ''), 'Accounts receivable') === 0,
            fn ($a) => preg_match('/accounts? receivable/i', (string) ($a['Name'] ?? '')) === 1,
        );
        $revenue = $first(
            fn ($a) => strtoupper((string) ($a['Type'] ?? '')) === 'REVENUE' && strcasecmp((string) ($a['Name'] ?? ''), 'Sales') === 0,
            fn ($a) => strtoupper((string) ($a['Type'] ?? '')) === 'REVENUE',
        );

        if ($term === null || $receivable === null || $revenue === null) {
            throw new ConnectorException('To create a customer, Cin7 Core needs a payment term, an accounts receivable account and a sales account. Set these up in Cin7 Core and try again.');
        }

        return $this->customerDefaults = [
            'PaymentTerm' => (string) $term['Name'], 'AccountReceivable' => (string) $receivable['Code'], 'RevenueAccount' => (string) $revenue['Code'],
        ];
    }

    // ── Writing (shipments, as a note on the order) ──────────────────────

    /** @var array<string,array{id:string,shipped:bool}> */
    private array $shippable = [];

    protected function findShippableOrders(array $references): array
    {
        $found = [];
        foreach (array_unique($references) as $reference) {
            $row = $this->saleByReference((string) $reference);
            if ($row === null) {
                continue;
            }
            $id = (string) $row['SaleID'];
            $shipped = str_contains(strtoupper((string) ($row['CombinedShippingStatus'] ?? '')), 'SHIPPED')
                && strtoupper((string) $row['CombinedShippingStatus']) !== 'NOT SHIPPED';
            if (! $shipped) {
                $shipped = str_contains((string) ($this->get('sale', ['ID' => $id])['Note'] ?? ''), self::SHIPPED_BY_US);
            }
            $found[strtolower((string) $reference)] = ['id' => $id, 'shipped' => $shipped];
        }
        $this->shippable = $found + $this->shippable;

        return $found;
    }

    /** Adds the shipment to the order's note. What the note already says is kept, and nothing else is touched. */
    private function addShipmentNote(array $shipment): string
    {
        $reference = trim((string) ($shipment['order_reference'] ?? ''));
        $info = $this->shippable[strtolower($reference)] ?? $this->findShippableOrders([$reference])[strtolower($reference)] ?? null;
        if ($info === null) {
            throw new ConnectorException('No order with this number exists in Cin7 Core. Transfer orders first.');
        }

        $sale = $this->get('sale', ['ID' => $info['id']]);
        $customer = (string) ($sale['CustomerID'] ?? '');
        if ($customer === '') {
            throw new ConnectorException('Cin7 Core did not return the order, so its note was left alone.');
        }
        $note = trim((string) ($sale['Note'] ?? ''));

        // Cin7 wants the customer named on any change to a sale; sending the same one changes only the note.
        $this->send('PUT', 'sale', [], [
            'ID' => $info['id'], 'CustomerID' => $customer, 'Note' => ($note === '' ? '' : $note."\n").$this->shipmentText($shipment),
        ]);
        $this->shippable[strtolower($reference)]['shipped'] = true;

        return $info['id'];
    }

    /** An order this wizard imported is known by the number it arrived with, so it is recognised on the way back. */
    private function referenceOf(array $row, array $sale): ?string
    {
        $original = $this->text($sale['CustomerReference'] ?? null);

        return $original !== null && str_starts_with((string) ($sale['Note'] ?? ''), self::IMPORTED)
            ? $original
            : $this->text($row['OrderNumber'] ?? null);
    }

    // ── HTTP ─────────────────────────────────────────────────────────────

    private function text(mixed $v): ?string
    {
        return ($v === null || $v === '') ? null : (string) $v;
    }

    /** @return array<string,mixed> */
    private function get(string $path, array $query = []): array
    {
        return $this->send('GET', $path, $query);
    }

    /**
     * @param  array<string,mixed>  $query
     * @param  array<string,mixed>|null  $body
     * @return array<string,mixed>
     */
    private function send(string $method, string $path, array $query = [], ?array $body = null): array
    {
        $id = trim((string) ($this->credentials['account_id'] ?? ''));
        $key = trim((string) ($this->credentials['application_key'] ?? ''));
        if ($id === '' || $key === '') {
            throw new ConnectorException('Please fill in the Account ID and the application key.');
        }
        // Both are GUIDs. Anything else cannot be a real key, and must never reach a header.
        if (! preg_match('/^[A-Za-z0-9-]{8,64}$/', $id) || ! preg_match('/^[A-Za-z0-9-]{8,64}$/', $key)) {
            throw new ConnectorException('The Account ID or application key does not look right. Copy them again from Cin7 Core.');
        }

        $url = self::BASE.$path.($query === [] ? '' : '?'.http_build_query($query));

        for ($attempt = 0; $attempt <= 2; $attempt++) {
            $request = Http::withHeaders(['api-auth-accountid' => $id, 'api-auth-applicationkey' => $key])
                ->acceptJson()->withoutRedirecting()->timeout((int) config('connectors.cin7.timeout', 30))->connectTimeout(10);

            $response = match ($method) {
                'GET' => $request->get($url),
                'PUT' => $request->asJson()->put($url, $body ?? []),
                'DELETE' => $request->delete($url),
                default => $request->asJson()->post($url, $body ?? []),
            };

            // Cin7 allows 60 calls a minute. Wait a little and try again.
            if ($response->status() === 429 && $attempt < 2) {
                sleep((int) config('connectors.cin7.retry_seconds', 10));

                continue;
            }
            break;
        }

        if ($message = $this->failureFor($response)) {
            throw new ConnectorException($message);
        }

        $data = $response->json();

        return is_array($data) ? $data : [];
    }

    private function failureFor(Response $response): ?string
    {
        $status = $response->status();
        if ($status >= 200 && $status < 300) {
            return null;
        }

        // On a 400 Cin7 explains what it did not like (a missing field, a name that must be unique).
        $json = $response->json();
        $remote = is_array($json) ? ($json['Exception'] ?? $json[0]['Exception'] ?? $json['Message'] ?? $json[0]['Message'] ?? $json['ErrorMessage'] ?? '') : '';
        $remote = mb_substr(trim(strip_tags((string) $remote)), 0, 200);

        return match (true) {
            $status === 403 || $status === 401 => 'Cin7 Core rejected the Account ID or application key. Check both, and that the API application is active.',
            $status === 404 => 'Cin7 Core could not find that. Please try again.',
            $status === 429 => 'Cin7 Core is busy right now (it allows 60 requests a minute). Please try again in a minute.',
            $status === 400 && $remote !== '' => 'Cin7 Core said: '.$remote,
            $status >= 300 && $status < 400 => 'Cin7 Core redirected the request unexpectedly.',
            default => 'Cin7 Core returned an error ('.$status.'). Please try again.',
        };
    }
}
