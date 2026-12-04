<?php

namespace App\Connectors\Brightpearl;

use App\Connectors\Contracts\SuppliesProductUpdates;
use App\Connectors\Contracts\UpdatesProducts;
use App\Connectors\Support\SafeHtml;
use App\Connectors\ConnectionResult;
use App\Connectors\ConnectorException;
use App\Connectors\Contracts\Connector;
use App\Connectors\Support\PlansProducts;
use App\Connectors\Support\StockElsewhere;
use App\Connectors\Support\Variants;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Brightpearl public API ({api domain}/public-api/{account code}/{service}/...).
 *
 * Reads: products (one record per variant), stock levels per warehouse, sales orders, and shipped goods-out notes
 * with their tracking reference and carrier.
 * Writes: products (with prices) and a first stock count. Orders and shipments are not written: a Brightpearl
 * order needs a contact with a postal address, a status and a price list, and a shipment needs a pick, pack,
 * ship chain, and none of that can be built safely without an account to try it on.
 *
 * Written from Brightpearl's published API reference and tested with faked responses only. It has NOT been run
 * against a real Brightpearl account (there is no free trial). What the reference does not spell out, and this
 * code therefore assumes, is listed here so the first live test knows where to look:
 *   - the account token login (headers brightpearl-app-ref and brightpearl-account-token), and that the server
 *     name is typed in by the visitor (the reference only shows ws-eu1.brightpearl.com as an example);
 *   - search answers shaped as response.results (a list per row) with response.metaData.columns and
 *     morePagesAvailable, paged with firstResult and pageSize;
 *   - sales orders being order type 1 in order-search (each order is checked again as type "SO" when read);
 *   - the product-price read used for prices, and stock-correction not needing a location id.
 * The server name is checked against a fixed pattern, so a visitor cannot point this at another host.
 */
class BrightpearlConnector implements Connector, SuppliesProductUpdates, UpdatesProducts
{
    use UpdatesBrightpearlProducts;
    use PlansProducts;

    private const MAX_PAGES = 30;

    private const GET_CHUNK = 100;

    /** @var array<string,array<string,mixed>> lower-case SKU => ['id' => int, 'tracked' => bool] */
    private array $found = [];

    /** @var array<string,string>|null category id => name */
    private ?array $categories = null;

    /** @var array<string,string>|null shipping method id => name */
    private ?array $shippingMethods = null;

    /** @var list<array<string,mixed>>|null */
    private ?array $priceLists = null;

    /** @param array<string,mixed> $credentials api_domain, account_code, app_ref, account_token */
    public function __construct(private readonly array $credentials, private readonly array $context = []) {}

    public static function credentialFields(): array
    {
        return [
            ['key' => 'api_domain', 'label' => 'Brightpearl server', 'type' => 'text', 'required' => true,
                'question' => 'Which Brightpearl server is your account on?', 'placeholder' => 'ws-eu1.brightpearl.com',
                'help' => 'The API address for your account, for example ws-eu1.brightpearl.com. Brightpearl support can tell you yours.'],
            ['key' => 'account_code', 'label' => 'Account code', 'type' => 'text', 'required' => true,
                'question' => "What's your Brightpearl account code?", 'placeholder' => 'mycompany',
                'help' => 'The short name for your company that you sign in with.'],
            ['key' => 'app_ref', 'label' => 'App reference', 'type' => 'text', 'required' => true,
                'question' => 'Paste your app reference', 'placeholder' => 'Paste it here',
                'help' => 'The reference of the Brightpearl app that this connection uses.'],
            ['key' => 'account_token', 'label' => 'Account token', 'type' => 'password', 'required' => true,
                'question' => 'Paste your account token', 'placeholder' => 'Paste it here',
                'help' => 'The token that goes with that app for your account.'],
        ];
    }

    public function readableEntities(): array
    {
        return ['products', 'inventory', 'orders', 'fulfilment'];
    }

    public function writableEntities(): array
    {
        return ['products', 'inventory'];
    }

    public function mappingFields(array $entities): array
    {
        $fields = [];
        if (in_array('products', $entities, true)) {
            $fields[] = ['key' => 'tax_code', 'label' => 'Sales tax for new products', 'lookup' => 'tax_codes', 'required' => false,
                'help' => 'Brightpearl needs a tax code on every product. Leave empty to use the first one on your account.'];
        }
        if (in_array('inventory', $entities, true)) {
            $fields[] = ['key' => 'warehouse', 'label' => 'Warehouse that receives the stock', 'lookup' => 'warehouses', 'required' => true,
                'help' => 'Stock is counted into this warehouse.'];
        }

        return $fields;
    }

    public function lookups(): array
    {
        $warehouses = $this->warehouseNames();

        $taxes = [];
        foreach ($this->list('accounting-service/tax-code/') as $t) {
            $taxes[(string) $t['id']] = trim(($t['code'] ?? '').' '.(isset($t['rate']) ? '('.rtrim(rtrim((string) $t['rate'], '0'), '.').'%)' : ''));
        }

        return ['warehouses' => $warehouses, 'price_lists' => [], 'tax_codes' => $taxes, 'channels' => []];
    }

    // ── Connection test ──────────────────────────────────────────────────

    public function testConnection(): ConnectionResult
    {
        try {
            $this->get('product-service/price-list/');

            return ConnectionResult::success('Connected to Brightpearl.');
        } catch (ConnectorException $e) {
            return ConnectionResult::failure($e->getMessage());
        } catch (ConnectionException) {
            return ConnectionResult::failure('We could not reach Brightpearl. Check the server name and try again.');
        } catch (\Throwable $e) {
            report($e);

            return ConnectionResult::failure('Something went wrong while connecting to Brightpearl.');
        }
    }

    // ── Reading ──────────────────────────────────────────────────────────

    public function count(string $entity): int
    {
        return match ($entity) {
            'products', 'inventory' => $this->total('product-service/product-search'),   // an upper bound for stock: untracked products have none
            'orders', 'fulfilment' => $this->total('order-service/order-search', ['orderTypeId' => 1]),
            default => throw new ConnectorException("Brightpearl cannot read {$entity}."),
        };
    }

    public function fetch(string $entity, int $limit, int $offset = 0): array
    {
        return match ($entity) {
            'products' => $this->fetchProducts($limit, $offset),
            'inventory' => $this->fetchStock($limit, $offset),
            'orders' => $this->fetchOrders($limit, $offset),
            'fulfilment' => $this->fetchShipments($limit, $offset),
            default => throw new ConnectorException("Brightpearl cannot read {$entity}."),
        };
    }

    /** @return list<int> */
    private function ids(string $path, string $column, array $query, int $limit, int $offset): array
    {
        $ids = [];
        foreach ($this->searchRows($path, $query + ['sort' => $column.'.ASC'], 200) as $i => $row) {
            if ($i < $offset) {
                continue;
            }
            $ids[] = (int) $row[$column];
            if (count($ids) >= $limit) {
                break;
            }
        }

        return $ids;
    }

    private function fetchProducts(int $limit, int $offset): array
    {
        $out = [];
        foreach (array_chunk($this->ids('product-service/product-search', 'productId', [], $limit, $offset), self::GET_CHUNK) as $chunk) {
            $products = $this->get('product-service/product/'.implode(',', $chunk));
            $prices = $this->pricesFor($chunk);

            foreach ($products as $p) {
                $out[] = $this->canonicalProduct($p, $prices[(int) $p['id']] ?? []);
            }
        }

        return $out;
    }

    /** @param array{price?:?float,cost?:?float} $price */
    private function canonicalProduct(array $p, array $price): array
    {
        $channel = (array) (($p['salesChannels'] ?? [])[0] ?? []);
        $categoryId = (string) ((($channel['categories'] ?? [])[0]['categoryCode'] ?? ''));
        $variations = array_values(array_filter((array) ($p['variations'] ?? []), fn ($v) => filled($v['optionValue'] ?? null)));

        $record = [
            'source_ref' => (string) $p['id'],
            'sku' => $this->text($p['identity']['sku'] ?? null),
            'name' => $this->text($channel['productName'] ?? null),
            'price' => $price['price'] ?? null,
            'cost' => $price['cost'] ?? null,
            'barcode' => $this->text($p['identity']['barcode'] ?? ($p['identity']['ean'] ?? null)),
            'weight' => isset($p['stock']['weight']['magnitude']) && (float) $p['stock']['weight']['magnitude'] > 0 ? round((float) $p['stock']['weight']['magnitude'], 4) : null,
            'description' => SafeHtml::text((string) ($channel['description']['text'] ?? '')),
            'category' => $categoryId !== '' ? ($this->categoryNames()[$categoryId] ?? null) : null,
        ];

        // Each variant is a product of its own in Brightpearl too. It is carried over as one, with its options in the name.
        if ($variations !== []) {
            $record['variant'] = implode(', ', array_map(fn ($v) => (string) $v['optionValue'], $variations));
            $record['note'] = Variants::NOTE;
        }

        return $record;
    }

    private function fetchStock(int $limit, int $offset): array
    {
        $out = [];
        $skip = $offset;
        $batch = [];

        foreach ($this->searchRows('product-service/product-search', ['stockTracked' => 'true', 'sort' => 'productId.ASC'], 200) as $row) {
            // Checked as well as asked for: only stock-tracked products have stock.
            if (! filter_var($row['stockTracked'] ?? true, FILTER_VALIDATE_BOOLEAN)) {
                continue;
            }
            $batch[] = $row;
            if (count($batch) >= self::GET_CHUNK) {
                $this->stockBatch($batch, $out, $skip, $limit);
                $batch = [];
                if (count($out) >= $limit) {
                    return $out;
                }
            }
        }
        if ($batch !== [] && count($out) < $limit) {
            $this->stockBatch($batch, $out, $skip, $limit);
        }

        return $out;
    }

    /**
     * @param  list<array<string,mixed>>  $products  rows of the product search
     * @param  list<array<string,mixed>>  $out
     */
    private function stockBatch(array $products, array &$out, int &$skip, int $limit): void
    {
        $ids = array_map(fn ($r) => (int) $r['productId'], $products);
        $names = [];
        foreach ($products as $r) {
            $names[(int) $r['productId']] = ['sku' => $this->text($r['SKU'] ?? null), 'name' => $this->text($r['productName'] ?? null)];
        }
        $warehouses = $this->warehouseNames();
        $availability = $this->get('warehouse-service/product-availability/'.implode(',', $ids));

        foreach ($availability as $productId => $block) {
            foreach ((array) ($block['warehouses'] ?? []) as $warehouseId => $w) {
                if ($skip > 0) {
                    $skip--;

                    continue;
                }
                if (count($out) >= $limit) {
                    return;
                }
                $out[] = [
                    'source_ref' => $productId.'|'.$warehouseId,
                    'sku' => $names[(int) $productId]['sku'] ?? null,
                    'name' => $names[(int) $productId]['name'] ?? null,
                    'location' => $warehouses[(string) $warehouseId] ?? (string) $warehouseId,
                    'quantity' => isset($w['onHand']) ? (float) $w['onHand'] : null,
                ];
            }
        }
    }

    /** @return list<array<string,mixed>> sales orders, in full */
    private function salesOrders(int $limit, int $offset): array
    {
        $out = [];
        foreach (array_chunk($this->ids('order-service/order-search', 'orderId', ['orderTypeId' => 1], $limit, $offset), self::GET_CHUNK) as $chunk) {
            foreach ($this->get('order-service/order/'.implode(',', $chunk)) as $order) {
                // Checked again: only sales orders are moved, whatever the search matched.
                if (strtoupper((string) ($order['orderTypeCode'] ?? 'SO')) === 'SO') {
                    $out[] = $order;
                }
            }
        }

        return $out;
    }

    private function fetchOrders(int $limit, int $offset): array
    {
        return array_map(function (array $o) {
            $customer = (array) ($o['parties']['customer'] ?? []);

            return [
                'source_ref' => (string) $o['id'],
                'reference' => $this->text($o['reference'] ?? null) ?? (string) $o['id'],
                'date' => $this->text($o['placedOn'] ?? ($o['createdOn'] ?? null)),
                'state' => $this->text($o['orderStatus']['name'] ?? null),
                'currency' => $this->text($o['currency']['orderCurrencyCode'] ?? null),
                'total' => isset($o['totalValue']['total']) ? (float) $o['totalValue']['total'] : null,
                'customer' => [
                    'name' => $this->text($customer['addressFullName'] ?? ($customer['companyName'] ?? null)),
                    'email' => $this->text($customer['email'] ?? null),
                ],
                'lines' => array_values(array_map(function ($row) {
                    $qty = (float) ($row['quantity']['magnitude'] ?? 0);
                    $net = isset($row['rowValue']['rowNet']['value']) ? (float) $row['rowValue']['rowNet']['value'] : null;

                    return [
                        'sku' => $this->text($row['productSku'] ?? null),
                        'name' => $this->text($row['productName'] ?? null),
                        'quantity' => $qty,
                        'price' => $net !== null && $qty > 0 ? round($net / $qty, 4) : null,
                    ];
                }, (array) ($o['orderRows'] ?? []))),
            ];
        }, $this->salesOrders($limit, $offset));
    }

    /** One record per shipped goods-out note, with its tracking reference and the carrier of its shipping method. */
    private function fetchShipments(int $limit, int $offset): array
    {
        $out = [];
        $seen = 0;

        // Orders are read a page at a time until enough shipped notes are found.
        for ($page = 0; $page < self::MAX_PAGES && count($out) < $limit; $page++) {
            $orders = $this->salesOrders(50, $page * 50);
            if ($orders === []) {
                break;
            }
            foreach ($orders as $order) {
                $notes = (array) $this->get('warehouse-service/order/'.$order['id'].'/goods-note/goods-out/');
                foreach ($notes as $noteId => $n) {
                    if (! ($n['status']['shipped'] ?? false)) {
                        continue;
                    }
                    if ($seen++ < $offset) {
                        continue;
                    }
                    $out[] = [
                        'source_ref' => (string) $noteId,
                        'order_reference' => $this->text($order['reference'] ?? null) ?? (string) $order['id'],
                        'date' => $this->text($n['status']['shippedOn'] ?? ($n['releaseDate'] ?? null)),
                        'tracking' => $this->text($n['shipping']['reference'] ?? null),
                        'carrier' => $this->shippingMethods()[(string) ($n['shipping']['shippingMethodId'] ?? '')] ?? null,
                        'state' => 'shipped',
                    ];
                    if (count($out) >= $limit) {
                        break 2;
                    }
                }
            }
            if (count($orders) < 50) {
                break;
            }
        }

        return $out;
    }

    // ── Writing ──────────────────────────────────────────────────────────

    public function existingKeys(string $entity, array $keys): array
    {
        if ($entity !== 'products') {
            throw new ConnectorException("Brightpearl cannot check duplicates for {$entity}.");
        }
        $found = [];
        foreach (array_filter($keys, 'strlen') as $sku) {
            if ($this->productBySku($sku) !== null) {
                $found[] = $sku;
            }
        }

        return $found;
    }

    /** @return array{id:int,tracked:bool}|null */
    private function productBySku(string $sku): ?array
    {
        $key = strtolower($sku);
        if (! array_key_exists($key, $this->found)) {
            $this->found[$key] = null;
            foreach ($this->searchRows('product-service/product-search', ['SKU' => $sku], 50) as $row) {
                // The filter is checked, never trusted: only an exact SKU counts.
                if (strcasecmp((string) ($row['SKU'] ?? ''), $sku) === 0) {
                    $this->found[$key] = ['id' => (int) $row['productId'], 'tracked' => filter_var($row['stockTracked'] ?? false, FILTER_VALIDATE_BOOLEAN)];
                    break;
                }
            }
        }

        return $this->found[$key];
    }

    public function plan(string $entity, array $records, array $mapping = []): array
    {
        return match ($entity) {
            'products' => $this->planProducts($records),
            'inventory' => $this->planStock($records, $mapping),
            default => throw new ConnectorException("Creating {$entity} in Brightpearl is not available yet."),
        };
    }

    public function create(string $entity, array $record, array $mapping = []): string
    {
        return match ($entity) {
            'products' => $this->createProduct($record, $mapping),
            'inventory' => $this->setStock($record, $mapping),
            default => throw new ConnectorException("Creating {$entity} in Brightpearl is not available yet."),
        };
    }

    private function createProduct(array $r, array $mapping): string
    {
        $brand = array_key_first($this->idNames('product-service/brand/'));
        if ($brand === null) {
            throw new ConnectorException('Brightpearl needs at least one brand before it can hold products. Add one in Brightpearl and try again.');
        }
        $taxId = filled($mapping['tax_code'] ?? null) ? (int) $mapping['tax_code'] : (int) (array_key_first($this->idNames('accounting-service/tax-code/', 'id', 'code')) ?? 0);
        if ($taxId === 0) {
            throw new ConnectorException('Brightpearl has no tax codes to give this product. Add one in Brightpearl and try again.');
        }
        $category = $this->categoryFor($r['category'] ?? null);
        if ($category === null) {
            throw new ConnectorException('Brightpearl has no product categories yet. Add one in Brightpearl and try again.');
        }

        $channel = array_filter([
            'salesChannelName' => 'Brightpearl',
            'productName' => $r['name'],
            'productCondition' => 'new',
            'categories' => [['categoryCode' => (string) $category]],
            'description' => filled($r['description'] ?? null) ? ['languageCode' => 'en', 'text' => (string) $r['description']] : null,
        ], fn ($v) => $v !== null);

        $body = [
            'brandId' => (int) $brand,
            'financialDetails' => ['taxCode' => ['id' => $taxId]],
            'identity' => array_filter(['sku' => $r['sku'], 'barcode' => $r['barcode'] ?? null], fn ($v) => filled($v)),
            'stock' => array_filter([
                'stockTracked' => true,
                'weight' => ! empty($r['weight']) ? ['magnitude' => (float) $r['weight']] : null,
            ], fn ($v) => $v !== null),
            'salesChannels' => [$channel],
        ];

        $id = $this->send('POST', 'product-service/product/', [], $body);
        if (! is_numeric($id)) {
            throw new ConnectorException('Brightpearl accepted the product but did not say what it was called.');
        }

        $this->found[strtolower((string) $r['sku'])] = ['id' => (int) $id, 'tracked' => true];
        $this->writePrices((int) $id, (string) $r['sku'], $r);

        return (string) $id;
    }

    /** The product exists by now. Prices are a courtesy: a price that is refused is mentioned, never fatal. */
    private function writePrices(int $id, string $sku, array $r): void
    {
        $lists = [];
        foreach ($this->priceLists() as $pl) {
            $type = strtoupper((string) ($pl['priceListTypeCode'] ?? ''));
            $value = $type === 'SELL' ? ($r['price'] ?? null) : ($type === 'BUY' ? ($r['cost'] ?? null) : null);
            if ($value !== null && ! isset($lists[$type])) {
                $lists[$type] = ['priceListId' => (int) $pl['id'], 'sku' => $sku, 'quantityPrice' => ['1' => number_format((float) $value, 4, '.', '')]];
            }
        }
        if ($lists !== []) {
            $this->send('PUT', "product-service/product-price/{$id}/price-list", [], ['priceLists' => array_values($lists)]);
        }
    }

    /** @return array<string,array{price?:?float,cost?:?float}> product id => prices */
    private function pricesFor(array $ids): array
    {
        $out = [];
        try {
            $sell = $this->firstList('SELL');
            $buy = $this->firstList('BUY');
            foreach (['price' => $sell, 'cost' => $buy] as $key => $list) {
                if ($list === null) {
                    continue;
                }
                $rows = $this->get('product-service/product-price/'.implode(',', $ids).'/price-list/'.$list['id']);
                foreach ($rows as $row) {
                    $first = (array) ($row['quantityPrice'] ?? []);
                    if (isset($row['productId']) && $first !== []) {
                        $out[(int) $row['productId']][$key] = (float) reset($first);
                    }
                }
            }
        } catch (ConnectorException) {
            // Prices are left empty rather than stopping the product read.
        }

        return $out;
    }

    private function firstList(string $type): ?array
    {
        foreach ($this->priceLists() as $pl) {
            if (strtoupper((string) ($pl['priceListTypeCode'] ?? '')) === $type) {
                return $pl;
            }
        }

        return null;
    }

    /** @return list<array<string,mixed>> */
    private function priceLists(): array
    {
        return $this->priceLists ??= array_values($this->list('product-service/price-list/'));
    }

    private function categoryFor(?string $name): ?string
    {
        $all = $this->categoryNames();
        if ($name !== null && $name !== '') {
            foreach ($all as $id => $n) {
                if (strcasecmp($n, $name) === 0) {
                    return (string) $id;
                }
            }
        }

        return $all === [] ? null : (string) array_key_first($all);
    }

    /** @return array<string,string> */
    private function categoryNames(): array
    {
        if ($this->categories === null) {
            $this->categories = [];
            try {
                foreach ($this->searchRows('product-service/brightpearl-category-search', ['sort' => 'id.ASC'], 200) as $c) {
                    $this->categories[(string) $c['id']] = (string) ($c['name'] ?? $c['id']);
                }
            } catch (ConnectorException) {
            }
        }

        return $this->categories;
    }

    /** @return array<string,string> shipping method id => name */
    private function shippingMethods(): array
    {
        if ($this->shippingMethods === null) {
            $this->shippingMethods = [];
            try {
                foreach ($this->list('warehouse-service/shipping-method/') as $m) {
                    $this->shippingMethods[(string) $m['id']] = (string) ($m['name'] ?? $m['code'] ?? $m['id']);
                }
            } catch (ConnectorException) {
            }
        }

        return $this->shippingMethods;
    }

    /** @return array<string,string> */
    private function warehouseNames(): array
    {
        $names = [];
        foreach ($this->searchRows('warehouse-service/warehouse-search', ['sort' => 'name.ASC'], 200) as $r) {
            $names[(string) $r['id']] = (string) ($r['name'] ?? $r['id']);
        }

        return $names;
    }

    /** @return array<string,string> id => name */
    private function idNames(string $path, string $id = 'id', string $name = 'name'): array
    {
        $out = [];
        foreach ($this->list($path) as $row) {
            $out[(string) $row[$id]] = (string) ($row[$name] ?? $row[$id]);
        }

        return $out;
    }

    // ── Stock ────────────────────────────────────────────────────────────

    private function planStock(array $records, array $mapping): array
    {
        $warehouse = $this->warehouseFrom($mapping);
        $plan = [];

        foreach ($records as $r) {
            $ref = (string) $r['source_ref'];
            $sku = trim((string) ($r['sku'] ?? ''));
            $qty = $r['quantity'] ?? null;
            $product = $sku === '' ? null : $this->productBySku($sku);

            if ($sku === '') {
                $plan[$ref] = ['action' => 'fail', 'reason' => 'The stock line has no SKU.'];
            } elseif ($qty === null || $qty < 0) {
                $plan[$ref] = ['action' => 'fail', 'reason' => 'The quantity is missing or negative.'];
            } elseif ((float) $qty === 0.0) {
                $plan[$ref] = ['action' => 'skip', 'reason' => 'There is no stock to count in: the quantity is 0.'];
            } elseif ($product === null) {
                // missing_product lets the engine accept this when the same transfer is creating the product.
                $plan[$ref] = ['action' => 'fail', 'reason' => 'No product with this SKU exists in Brightpearl. Transfer products first.', 'missing_product' => true];
            } elseif (! $product['tracked']) {
                $plan[$ref] = ['action' => 'fail', 'reason' => 'Brightpearl is not tracking stock for this product.'];
            } elseif (($held = $this->onHand($product['id']))[$warehouse] ?? 0) {
                $plan[$ref] = ['action' => 'skip', 'reason' => 'Already has stock in this warehouse.'];
            } elseif ($held !== []) {
                $names = $this->lookups()['warehouses'] ?? [];
                $elsewhere = [];
                foreach ($held as $id => $quantity) {
                    $elsewhere[(string) ($names[$id] ?? "warehouse {$id}")] = $quantity;
                }
                $plan[$ref] = StockElsewhere::skip($elsewhere);
            } else {
                $plan[$ref] = ['action' => 'create', 'reason' => null];
            }
        }

        return $plan;
    }

    /** @return array<int,float> warehouse id => stock on hand, only the warehouses that hold some */
    private function onHand(int $productId): array
    {
        $block = (array) (($this->get("warehouse-service/product-availability/{$productId}"))[(string) $productId] ?? []);

        $held = [];
        foreach ((array) ($block['warehouses'] ?? []) as $id => $stock) {
            if ((float) ($stock['onHand'] ?? 0) > 0) {
                $held[(int) $id] = (float) $stock['onHand'];
            }
        }

        return $held;
    }

    private function warehouseFrom(array $mapping): int
    {
        $id = (int) ($mapping['warehouse'] ?? 0);
        if ($id <= 0) {
            throw new ConnectorException('Choose the warehouse that should receive the stock.');
        }

        return $id;
    }

    /** A first count only: the plan skips anything that already has stock, so existing stock is never changed. */
    private function setStock(array $r, array $mapping): string
    {
        $warehouse = $this->warehouseFrom($mapping);
        $sku = trim((string) ($r['sku'] ?? ''));
        $product = $sku === '' ? null : $this->productBySku($sku);
        if ($product === null) {
            throw new ConnectorException('No product with this SKU exists in Brightpearl. Transfer products first.');
        }

        $currency = (string) ($this->priceLists()[0]['currencyCode'] ?? 'GBP');
        $ids = $this->send('POST', "warehouse-service/warehouse/{$warehouse}/stock-correction", [], ['corrections' => [[
            'productId' => $product['id'],
            'quantity' => (float) $r['quantity'],
            'reason' => 'Free Sync Wizard first count',
            'cost' => ['currency' => $currency, 'value' => 0],
        ]]]);

        return (string) (is_array($ids) ? ($ids[0] ?? $product['id']) : $product['id']);
    }

    // ── HTTP ─────────────────────────────────────────────────────────────

    private function text(mixed $v): ?string
    {
        return ($v === null || $v === '') ? null : (string) $v;
    }

    /** The "response" part of an answer. */
    private function get(string $path, array $query = []): mixed
    {
        return $this->send('GET', $path, $query);
    }

    /** @return list<array<string,mixed>> a plain list answer (brands, tax codes, price lists ...) */
    private function list(string $path): array
    {
        $data = $this->get($path);

        return is_array($data) ? array_values(array_filter($data, 'is_array')) : [];
    }

    private function total(string $path, array $query = []): int
    {
        $data = $this->get($path, $query + ['pageSize' => 1]);

        return (int) ($data['metaData']['resultsAvailable'] ?? count((array) ($data['results'] ?? [])));
    }

    /**
     * The rows of a search, one at a time, as far as the caller reads. A search answers with a list of values per
     * row and the names of the columns, so each row is rebuilt as column name => value.
     *
     * @return \Generator<int,array<string,mixed>>
     */
    private function searchRows(string $path, array $query = [], int $pageSize = 200): \Generator
    {
        $i = 0;
        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            $data = $this->get($path, $query + ['firstResult' => $page * $pageSize + 1, 'pageSize' => $pageSize]);
            $columns = array_map(fn ($c) => is_array($c) ? ($c['name'] ?? '') : (string) $c, (array) ($data['metaData']['columns'] ?? []));
            $rows = (array) ($data['results'] ?? []);

            foreach ($rows as $row) {
                yield $i++ => (array_is_list($row) && $columns !== [] && count($columns) === count($row)) ? array_combine($columns, $row) : (array) $row;
            }
            if ($rows === [] || ! ($data['metaData']['morePagesAvailable'] ?? count($rows) >= $pageSize)) {
                return;
            }
        }
    }

    /** @return array{0:string,1:string} base url and the headers that carry the login */
    private function target(): array
    {
        $domain = strtolower(trim((string) ($this->credentials['api_domain'] ?? '')));
        $domain = rtrim((string) preg_replace('#^https?://#', '', $domain), '/');
        $account = trim((string) ($this->credentials['account_code'] ?? ''));
        $ref = trim((string) ($this->credentials['app_ref'] ?? ''));
        $token = trim((string) ($this->credentials['account_token'] ?? ''));
        $bearer = trim((string) ($this->credentials['access_token'] ?? ''));

        if ($domain === '' || $account === '' || ($bearer === '' && ($ref === '' || $token === ''))) {
            throw new ConnectorException('Please fill in the server, the account code, the app reference and the account token.');
        }
        // A fixed pattern for the server name, so this can only ever call Brightpearl.
        if (! preg_match('/^(ws-[a-z0-9]+\.brightpearl\.com|[a-z0-9]+\.brightpearlconnect\.com)$/', $domain)) {
            throw new ConnectorException('The server should look like ws-eu1.brightpearl.com. Check it and try again.');
        }
        if (! preg_match('/^[A-Za-z0-9_-]{2,60}$/', $account)) {
            throw new ConnectorException('The account code does not look right. It is the short company name you sign in with.');
        }
        $secret = '/^[A-Za-z0-9+\/=._-]{6,300}$/';
        if ($bearer !== '' ? ! preg_match($secret, $bearer) : (! preg_match($secret, $ref) || ! preg_match($secret, $token))) {
            throw new ConnectorException('The app reference or account token does not look right. Copy them again from Brightpearl.');
        }

        $headers = $bearer !== '' ? ['Authorization' => 'Bearer '.$bearer] : ['brightpearl-app-ref' => $ref, 'brightpearl-account-token' => $token];

        return ["https://{$domain}/public-api/{$account}/", $headers];
    }

    /**
     * @param  array<string,mixed>  $query
     * @param  array<string,mixed>|null  $body
     */
    private function send(string $method, string $path, array $query = [], ?array $body = null): mixed
    {
        [$base, $headers] = $this->target();
        $url = $base.ltrim($path, '/').($query === [] ? '' : '?'.http_build_query($query));

        for ($attempt = 0; $attempt <= 2; $attempt++) {
            $request = Http::withHeaders($headers)->acceptJson()->withoutRedirecting()
                ->timeout((int) config('connectors.brightpearl.timeout', 30))->connectTimeout(10);

            $response = match ($method) {
                'GET' => $request->get($url),
                'PUT' => $request->asJson()->put($url, $body ?? []),
                default => $request->asJson()->post($url, $body ?? []),
            };

            // A busy answer: wait a little and try again.
            if (in_array($response->status(), [429, 503], true) && $attempt < 2) {
                sleep((int) config('connectors.brightpearl.retry_seconds', 5));

                continue;
            }
            break;
        }

        if ($message = $this->failureFor($response)) {
            throw new ConnectorException($message);
        }

        $json = $response->json();

        return is_array($json) ? ($json['response'] ?? []) : [];
    }

    private function failureFor(Response $response): ?string
    {
        $status = $response->status();
        if ($status >= 200 && $status < 300) {
            return null;
        }

        // Brightpearl explains what it did not like: {"errors":[{"code":"...","message":"..."}]}.
        $json = $response->json();
        $remote = is_array($json) ? ($json['errors'][0]['message'] ?? '') : '';
        $remote = mb_substr(trim(strip_tags((string) $remote)), 0, 200);

        return match (true) {
            $status === 401 || $status === 403 => 'Brightpearl rejected the app reference or account token. Check both, and that the app may use this account.',
            $status === 404 => 'Brightpearl could not find that. Check the server name and the account code.',
            in_array($status, [429, 503], true) => 'Brightpearl is busy right now. Please try again in a minute.',
            $status === 400 && $remote !== '' => 'Brightpearl said: '.$remote,
            $remote !== '' => 'Brightpearl said: '.$remote,
            $status >= 300 && $status < 400 => 'Brightpearl redirected the request unexpectedly.',
            default => 'Brightpearl returned an error ('.$status.'). Please try again.',
        };
    }
}
