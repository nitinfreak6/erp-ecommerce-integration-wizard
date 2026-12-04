<?php

namespace App\Connectors\Odoo;

use App\Connectors\ConnectionResult;
use App\Connectors\ConnectorException;
use App\Connectors\Contracts\Connector;
use App\Connectors\Contracts\ProvidesCategoryGroups;
use App\Connectors\Contracts\ProvidesMedia;
use App\Connectors\Contracts\SuppliesProductUpdates;
use App\Connectors\Contracts\UpdatesProducts;
use App\Connectors\Support\PlansOrders;
use App\Connectors\Support\PlansProducts;
use App\Connectors\Support\PlansShipments;
use App\Connectors\Support\SafeHtml;
use App\Connectors\Support\StockElsewhere;
use App\Connectors\Support\Variants;

/**
 * Odoo (v16+ via XML-RPC, authenticated with a user API key).
 *
 * Reads: products (one record per variant), inventory, orders, fulfilment.
 * Writes (create-only, never edits or deletes):
 *  - products, which can hold stock;
 *  - inventory: a first count at the chosen warehouse's stock location, for a product that has none there yet;
 *  - orders, which arrive as quotations, so nothing is confirmed, delivered or invoiced;
 *  - fulfilment: an internal note on the order with the carrier and tracking. A real delivery is not created,
 *    because that would need the order confirmed.
 */
class OdooConnector implements Connector, ProvidesCategoryGroups, ProvidesMedia, SuppliesProductUpdates, UpdatesProducts
{
    use UpdatesOdooProducts;
    use PlansOrders;
    use PlansProducts;
    use PlansShipments;
    use ReadsProductDetails;

    private ?OdooClient $client = null;

    /** Set once a look-up shows that Odoo has no Manufacturing app (so no kits). */
    private bool $kitsUnavailable = false;

    /** product.product ids of the sellable kits, found on first use. @var list<int>|null */
    private ?array $kitIds = null;

    /**
     * @param  array<string,mixed>  $credentials  url, db, username, api_key
     * @param  array<string,mixed>  $context      role and entities; Odoo needs neither for its test
     */
    public function __construct(private readonly array $credentials, private readonly array $context = []) {}

    public static function credentialFields(): array
    {
        return [
            ['key' => 'url', 'label' => 'Odoo URL', 'type' => 'url', 'required' => true,
                'question' => 'Where do you open Odoo?', 'placeholder' => 'https://yourcompany.odoo.com',
                'help' => 'The address you type into your browser to use Odoo.'],
            ['key' => 'db', 'label' => 'Database name', 'type' => 'text', 'required' => true,
                'question' => "What's your database name?", 'placeholder' => 'yourcompany',
                'help' => 'On Odoo Online this is usually the first part of your address.'],
            ['key' => 'username', 'label' => 'Username (email)', 'type' => 'text', 'required' => true,
                'question' => 'Which user should we log in as?', 'placeholder' => 'you@yourcompany.com',
                'help' => 'The email you sign in to Odoo with.'],
            ['key' => 'api_key', 'label' => 'API key', 'type' => 'password', 'required' => true,
                'question' => 'Paste your Odoo API key', 'placeholder' => 'Paste it here',
                'help' => 'In Odoo, open your profile, then Account Security, then New API Key.'],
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

    private function client(): OdooClient
    {
        foreach (['url', 'db', 'username', 'api_key'] as $required) {
            if (blank($this->credentials[$required] ?? null)) {
                throw new ConnectorException('Please fill in every Odoo field.');
            }
        }

        return $this->client ??= new OdooClient(
            (string) $this->credentials['url'],
            (string) $this->credentials['db'],
            (string) $this->credentials['username'],
            (string) $this->credentials['api_key'],
        );
    }

    public function testConnection(): ConnectionResult
    {
        try {
            $client = $this->client();
            $version = $client->version();
            $client->authenticate();

            // Prove the user can read what the wizard needs, not just log in.
            $products = $client->searchCount('product.product', $this->productDomain());

            return ConnectionResult::success('Connected to Odoo.', [
                'server_version' => $version['server_version'] ?? null,
                'products' => $products,
            ]);
        } catch (ConnectorException $e) {
            return ConnectionResult::failure($e->getMessage());
        } catch (\Throwable $e) {
            report($e);

            return ConnectionResult::failure('Something went wrong while connecting to Odoo.');
        }
    }

    // ── Reading ──────────────────────────────────────────────────────────

    public function count(string $entity): int
    {
        $c = $this->client();

        return match ($entity) {
            'products' => $c->searchCount('product.product', $this->productDomain()),
            'inventory' => $c->searchCount('stock.quant', $this->quantDomain()) + count($this->kitProductIds()),
            'orders' => $c->searchCount('sale.order', $this->orderDomain()),
            'fulfilment' => $c->searchCount('stock.picking', $this->fulfilmentDomain()),
            default => throw new ConnectorException("Odoo cannot read {$entity}."),
        };
    }

    public function fetch(string $entity, int $limit, int $offset = 0): array
    {
        return match ($entity) {
            'products' => $this->fetchProducts($limit, $offset),
            'inventory' => $this->fetchInventory($limit, $offset),
            'orders' => $this->fetchOrders($limit, $offset),
            'fulfilment' => $this->fetchFulfilment($limit, $offset),
            default => throw new ConnectorException("Odoo cannot read {$entity}."),
        };
    }

    private function productDomain(): array
    {
        return [['active', '=', true], ['sale_ok', '=', true]];
    }

    private function quantDomain(): array
    {
        return [['location_id.usage', '=', 'internal']];
    }

    /** Real orders only: confirmed or done. Quotations and cancelled ones are not orders yet. */
    private function orderDomain(): array
    {
        return [['state', 'in', ['sale', 'done']]];
    }

    private function fulfilmentDomain(): array
    {
        return [['state', '=', 'done'], ['picking_type_code', '=', 'outgoing']];
    }

    private function fetchProducts(int $limit, int $offset): array
    {
        // One record per variant (product.product): the SKU, barcode and price belong to the variant, and a
        // product with sizes or colours would otherwise arrive as a single record with no SKU. This is also
        // how the Shopify and WooCommerce connectors read their products.
        $rows = $this->client()->searchRead('product.product', $this->productDomain(), array_merge([
            'name', 'default_code', 'barcode', 'lst_price', 'standard_price',
            'weight', 'description_sale', 'categ_id', 'type', 'product_tmpl_id', 'product_template_variant_value_ids',
        ], $this->presentFields('product.product', self::DETAIL_FIELDS)), ['limit' => $limit, 'offset' => $offset, 'order' => 'product_tmpl_id asc, id asc']);
        $details = $this->productDetails($rows);

        $templateOf = fn (array $r): int => is_array($r['product_tmpl_id'] ?? null) ? (int) $r['product_tmpl_id'][0] : 0;
        $kits = $this->kitComponents(array_values(array_unique(array_map($templateOf, $rows))));
        $combos = $this->comboChoices(array_values(array_unique(array_map($templateOf, array_filter($rows, fn ($r) => ($r['type'] ?? null) === 'combo')))));
        $choices = $this->variantChoices($rows);
        $sizes = $this->variantCounts(array_values(array_unique(array_map($templateOf, array_filter($rows, fn ($r) => ($choices[(int) $r['id']] ?? []) !== [])))));

        return array_map(function (array $r) use ($kits, $combos, $choices, $sizes, $templateOf, $details) {
            $template = $templateOf($r);
            $name = $this->text($r['name'] ?? null);
            $options = $choices[(int) $r['id']] ?? [];
            $values = array_values($options);
            $notes = [];
            if ($values !== []) {
                $name = trim(($name ?? '').' - '.implode(', ', $values), ' -');
                $notes[] = Variants::NOTE;
            }

            $record = [
                'source_ref' => (string) $r['id'],
                'sku' => $this->text($r['default_code'] ?? null),
                'name' => $name,
                'price' => $this->number($r['lst_price'] ?? null),
                'cost' => $this->number($r['standard_price'] ?? null),
                'barcode' => $this->text($r['barcode'] ?? null),
                'weight' => $this->number($r['weight'] ?? null),
                'description' => $this->text(trim((string) ($r['description_sale'] ?? ''))),
                'category' => $this->relationName($r['categ_id'] ?? null),
            ];
            $record = array_merge($record, $details[(int) $r['id']] ?? []);
            if ($values !== []) {
                $record['variant'] = implode(', ', $values);
                $record['group'] = Variants::group('odoo:'.$template, (string) $this->text($r['name'] ?? ''), $sizes[$template] ?? 1, $options);
            }

            // Neither Shopify nor WooCommerce has a built-in bundle, so a bundle travels as one ordinary
            // product. Its contents go into the description and a note says what was and was not copied.
            if (isset($kits[$template])) {
                $record['bundle'] = 'kit';
                $record['components'] = $kits[$template];
                $record['description'] = $this->withContents($record['description'], 'Includes', $this->describeComponents($record['components'], true));
                array_unshift($notes, 'Bundle (kit). It is created as one product with its contents listed in the description. The parts are not linked to it.');
            } elseif (($r['type'] ?? null) === 'combo') {
                $record['bundle'] = 'combo';
                $record['components'] = $combos[$template] ?? [];
                $record['description'] = $this->withContents($record['description'], 'Choose from', $this->describeComponents($record['components'], false));
                array_unshift($notes, 'Combo product (the customer picks the items). It is created as one product with the choices listed in the description. The choices are not linked to it.');
            }
            if ($notes !== []) {
                $record['note'] = implode(' ', $notes);
            }

            // The shop page shows the short description and then the long one. Targets that only take plain
            // text get the short one, or the long one's words when there is no short one.
            if ($long = $record['long_description'] ?? null) {
                $short = $record['description'] === null ? '' : '<p>'.nl2br(e($record['description'])).'</p>';
                $record['description_html'] = $short.$long;
                $record['description'] ??= SafeHtml::text($long);
            }
            unset($record['long_description']);

            return $record;
        }, $rows);
    }

    /**
     * The attribute values that make each variant what it is, by product.product id:
     * [12 => ['Size' => 'M', 'Colour' => 'Red']]. A product with no attributes has none, and is not a variant.
     *
     * @param  list<array<string,mixed>>  $rows
     * @return array<int,array<string,string>>
     */
    private function variantChoices(array $rows): array
    {
        $valueIds = array_values(array_unique(array_merge([], ...array_map(fn ($r) => (array) ($r['product_template_variant_value_ids'] ?? []), $rows))));
        if ($valueIds === []) {
            return [];
        }

        $values = [];
        foreach ($this->client()->searchRead('product.template.attribute.value', [['id', 'in', $valueIds]], ['name', 'attribute_id']) as $v) {
            $values[(int) $v['id']] = [
                'attribute' => $this->plainName($this->relationName($v['attribute_id'] ?? null)) ?? 'Option',
                'value' => (string) $v['name'],
            ];
        }

        $out = [];
        foreach ($rows as $r) {
            $options = [];
            foreach ((array) ($r['product_template_variant_value_ids'] ?? []) as $id) {
                if (isset($values[(int) $id])) {
                    $options[$values[(int) $id]['attribute']] = $values[(int) $id]['value'];
                }
            }
            $out[(int) $r['id']] = $options;
        }

        return $out;
    }

    /**
     * How many sellable variants each product has in Odoo, so a group knows when it is complete.
     *
     * @param  list<int>  $templateIds
     * @return array<int,int>
     */
    private function variantCounts(array $templateIds): array
    {
        if ($templateIds === []) {
            return [];
        }

        $counts = [];
        foreach ($this->client()->searchRead('product.product', array_merge($this->productDomain(), [['product_tmpl_id', 'in', $templateIds]]), ['product_tmpl_id']) as $p) {
            $id = is_array($p['product_tmpl_id'] ?? null) ? (int) $p['product_tmpl_id'][0] : 0;
            $counts[$id] = ($counts[$id] ?? 0) + 1;
        }

        return $counts;
    }

    /** "Includes: 2 × Mug, Poster" appended to the description, so the new product still says what it contains. */
    private function withContents(?string $description, string $label, string $contents): ?string
    {
        if ($contents === '') {
            return $description;
        }

        return trim(($description ? $description."\n\n" : '').$label.': '.$contents);
    }

    /** @param list<array{sku:?string,name:?string,quantity:float}> $parts */
    private function describeComponents(array $parts, bool $withQuantity): string
    {
        $shown = array_map(function (array $p) use ($withQuantity) {
            $label = (string) ($p['name'] ?: $p['sku']);

            return ($withQuantity && $p['quantity'] != 1.0 ? rtrim(rtrim(number_format($p['quantity'], 2, '.', ''), '0'), '.').' × ' : '').$label;
        }, array_slice($parts, 0, 8));

        return implode(', ', $shown).(count($parts) > 8 ? ' and '.(count($parts) - 8).' more' : '');
    }

    /**
     * Kits are Odoo Manufacturing "Kit" bills of materials. The Manufacturing app is optional, and without it
     * the model does not exist, so a failed look-up means "no kits" and is remembered for this run.
     *
     * @param  list<int>  $templateIds
     * @return array<int,list<array{sku:?string,name:?string,quantity:float}>> product template id => parts
     */
    private function kitComponents(array $templateIds): array
    {
        if ($templateIds === [] || $this->kitsUnavailable) {
            return [];
        }

        try {
            $boms = $this->client()->searchRead('mrp.bom', [['type', '=', 'phantom'], ['active', '=', true], ['product_tmpl_id', 'in', $templateIds]], [
                'product_tmpl_id', 'bom_line_ids',
            ]);
            $lineIds = array_merge([], ...array_map(fn ($b) => $b['bom_line_ids'] ?? [], $boms));
            $lines = $lineIds === [] ? [] : $this->client()->searchRead('mrp.bom.line', [['id', 'in', $lineIds]], ['bom_id', 'product_id', 'product_qty']);
        } catch (ConnectorException) {
            $this->kitsUnavailable = true;

            return [];
        }

        $skus = $this->skusFor(array_map(fn ($l) => is_array($l['product_id'] ?? null) ? $l['product_id'][0] : 0, $lines));
        $byBom = [];
        foreach ($lines as $l) {
            $pid = is_array($l['product_id'] ?? null) ? (int) $l['product_id'][0] : 0;
            $bomId = is_array($l['bom_id'] ?? null) ? (int) $l['bom_id'][0] : 0;
            $byBom[$bomId][] = ['sku' => $skus[$pid] ?? null, 'name' => $this->plainName($this->relationName($l['product_id'] ?? null)), 'quantity' => (float) ($l['product_qty'] ?? 1)];
        }

        $out = [];
        foreach ($boms as $b) {
            $tmplId = is_array($b['product_tmpl_id'] ?? null) ? (int) $b['product_tmpl_id'][0] : 0;
            $out[$tmplId] ??= $byBom[(int) $b['id']] ?? [];   // the first kit wins when a product has several
        }

        return $out;
    }

    /**
     * Combo products offer choices, each a list of products. Odoo 18 and later keep the choices in
     * product.combo.item; Odoo 17 (with Point of Sale) keeps them in pos.combo.line. When neither can be read the
     * product is still moved, as a combo with its contents unknown.
     *
     * @param  list<int>  $templateIds
     * @return array<int,list<array{sku:?string,name:?string,quantity:float}>>
     */
    private function comboChoices(array $templateIds): array
    {
        if ($templateIds === []) {
            return [];
        }

        try {
            $templates = $this->client()->searchRead('product.template', [['id', 'in', $templateIds]], ['combo_ids']);
        } catch (ConnectorException) {
            return [];
        }
        $comboIds = array_values(array_unique(array_merge([], ...array_map(fn ($t) => $t['combo_ids'] ?? [], $templates))));
        $itemsByCombo = [];
        if ($comboIds !== []) {
            $items = $this->comboItems($comboIds);
            $skus = $this->skusFor(array_map(fn ($i) => is_array($i['product_id'] ?? null) ? $i['product_id'][0] : 0, $items));
            foreach ($items as $i) {
                $pid = is_array($i['product_id'] ?? null) ? (int) $i['product_id'][0] : 0;
                $comboId = is_array($i['combo_id'] ?? null) ? (int) $i['combo_id'][0] : 0;
                $itemsByCombo[$comboId][] = ['sku' => $skus[$pid] ?? null, 'name' => $this->plainName($this->relationName($i['product_id'] ?? null)), 'quantity' => 1.0];
            }
        }

        $out = [];
        foreach ($templates as $t) {
            $parts = [];
            foreach ($t['combo_ids'] ?? [] as $comboId) {
                $parts = array_merge($parts, $itemsByCombo[(int) $comboId] ?? []);
            }
            $out[(int) $t['id']] = $parts;
        }

        return $out;
    }

    /**
     * @param  list<int>  $comboIds
     * @return list<array<string,mixed>>
     */
    private function comboItems(array $comboIds): array
    {
        foreach (['product.combo.item', 'pos.combo.line'] as $model) {
            try {
                return $this->client()->searchRead($model, [['combo_id', 'in', $comboIds]], ['combo_id', 'product_id']);
            } catch (ConnectorException) {
                // Not on this version: try the other one.
            }
        }

        return [];
    }

    /**
     * SKUs live on product.product.
     *
     * @param  list<int>  $productIds
     * @return array<int,?string>
     */
    private function skusFor(array $productIds): array
    {
        $productIds = array_values(array_unique(array_filter($productIds)));
        $skus = [];
        if ($productIds !== []) {
            foreach ($this->client()->searchRead('product.product', [['id', 'in', $productIds]], ['default_code']) as $p) {
                $skus[(int) $p['id']] = $this->text($p['default_code'] ?? null);
            }
        }

        return $skus;
    }

    private function fetchInventory(int $limit, int $offset): array
    {
        $quants = $this->client()->searchRead('stock.quant', $this->quantDomain(), [
            'product_id', 'location_id', 'quantity',
        ], ['limit' => $limit, 'offset' => $offset, 'order' => 'id asc']);

        // search_read gives product ids only; the SKU and the unit cost live on product.product.
        $productIds = array_values(array_unique(array_filter(array_map(
            fn ($q) => is_array($q['product_id'] ?? null) ? (int) $q['product_id'][0] : 0,
            $quants
        ))));
        $products = [];
        if ($productIds !== []) {
            foreach ($this->client()->searchRead('product.product', [['id', 'in', $productIds]], ['default_code', 'standard_price']) as $p) {
                $products[(int) $p['id']] = $p;
            }
        }

        $rows = array_map(function (array $q) use ($products) {
            $pid = is_array($q['product_id'] ?? null) ? $q['product_id'][0] : null;
            $cost = (float) ($products[$pid]['standard_price'] ?? 0);

            // A target that values stock (Cin7 Core) needs the cost with the count. Left out when Odoo has none.
            return ($cost > 0 ? ['cost' => $cost] : []) + [
                'source_ref' => (string) $q['id'],
                'sku' => $this->text($products[$pid]['default_code'] ?? null),
                'name' => $this->relationName($q['product_id'] ?? null),
                'location' => $this->relationName($q['location_id'] ?? null),
                'quantity' => $this->number($q['quantity'] ?? 0),
            ];
        }, $quants);

        // A kit holds no stock of its own: the stock lines come after the real ones, one per kit.
        $kitIds = $this->kitProductIds();
        $room = $limit - count($rows);
        if ($kitIds !== [] && $room > 0) {
            $quantTotal = $this->client()->searchCount('stock.quant', $this->quantDomain());
            $rows = array_merge($rows, $this->kitStockRows(array_slice($kitIds, max(0, $offset - $quantTotal), $room)));
        }

        return $rows;
    }

    /**
     * The kit's stock is what Odoo itself reports for it: how many complete kits its parts can make.
     *
     * @param  list<int>  $productIds  product.product ids of kits
     * @return list<array<string,mixed>>
     */
    private function kitStockRows(array $productIds): array
    {
        $rows = [];
        foreach ($this->client()->searchRead('product.product', [['id', 'in', $productIds]], ['default_code', 'qty_available', 'product_tmpl_id'], ['order' => 'id asc']) as $p) {
            $rows[] = [
                'source_ref' => 'kit:'.$p['id'],
                'sku' => $this->text($p['default_code'] ?? null),
                'name' => $this->plainName($this->relationName($p['product_tmpl_id'] ?? null)),
                'location' => 'Kit (counted from its parts)',
                'quantity' => max(0.0, floor((float) ($p['qty_available'] ?? 0))),
                'bundle' => 'kit',
                'note' => 'Bundle stock is the number of complete kits its parts can make.',
            ];
        }

        return $rows;
    }

    /**
     * Sellable products (variants) whose product has a kit bill of materials, as product.product ids.
     * Empty when the Manufacturing app is not installed.
     *
     * @return list<int>
     */
    private function kitProductIds(): array
    {
        if ($this->kitsUnavailable) {
            return [];
        }
        if ($this->kitIds !== null) {
            return $this->kitIds;
        }

        try {
            $templateIds = array_values(array_filter(array_unique(array_map(
                fn ($b) => is_array($b['product_tmpl_id'] ?? null) ? (int) $b['product_tmpl_id'][0] : 0,
                $this->client()->searchRead('mrp.bom', [['type', '=', 'phantom'], ['active', '=', true]], ['product_tmpl_id'])
            ))));
            $sellable = $templateIds === [] ? [] : $this->client()->searchRead('product.product', array_merge($this->productDomain(), [['product_tmpl_id', 'in', $templateIds]]), ['id'], ['order' => 'id asc']);
        } catch (ConnectorException) {
            $this->kitsUnavailable = true;

            return [];
        }

        return $this->kitIds = array_map(fn ($p) => (int) $p['id'], $sellable);
    }

    private function fetchOrders(int $limit, int $offset): array
    {
        $c = $this->client();
        $orders = $c->searchRead('sale.order', $this->orderDomain(), [
            'name', 'client_order_ref', 'date_order', 'state', 'amount_total', 'currency_id', 'partner_id', 'order_line',
        ], ['limit' => $limit, 'offset' => $offset, 'order' => 'id asc']);

        $lineIds = array_merge(...array_map(fn ($o) => $o['order_line'] ?? [], $orders) ?: [[]]);
        $lines = [];
        if ($lineIds !== []) {
            $rows = $c->searchRead('sale.order.line', [['id', 'in', $lineIds]], [
                'order_id', 'product_id', 'name', 'product_uom_qty', 'price_unit', 'display_type',
            ]);

            // The SKU lives on product.product, not on the line.
            $productIds = array_values(array_unique(array_filter(array_map(
                fn ($l) => is_array($l['product_id'] ?? null) ? $l['product_id'][0] : null, $rows
            ))));
            $skus = [];
            if ($productIds !== []) {
                foreach ($c->searchRead('product.product', [['id', 'in', $productIds]], ['default_code']) as $p) {
                    $skus[$p['id']] = $this->text($p['default_code'] ?? null);
                }
            }

            foreach ($rows as $l) {
                if (empty($l['display_type'])) {   // skip section and note lines
                    $pid = is_array($l['product_id'] ?? null) ? $l['product_id'][0] : 0;
                    $lines[$l['order_id'][0] ?? 0][] = $l + ['_sku' => $skus[$pid] ?? null];
                }
            }
        }

        $partnerIds = array_values(array_unique(array_filter(array_map(
            fn ($o) => is_array($o['partner_id'] ?? null) ? $o['partner_id'][0] : null, $orders
        ))));
        $emails = [];
        if ($partnerIds !== []) {
            foreach ($c->searchRead('res.partner', [['id', 'in', $partnerIds]], ['email']) as $p) {
                $emails[$p['id']] = $this->text($p['email'] ?? null);
            }
        }

        return array_map(function (array $o) use ($lines, $emails) {
            $pid = is_array($o['partner_id'] ?? null) ? $o['partner_id'][0] : null;

            return [
                'source_ref' => (string) $o['id'],
                // An order imported from another system carries that system's number here; keep using it.
                'reference' => $this->text($o['client_order_ref'] ?? null) ?? $this->text($o['name'] ?? null),
                'date' => $this->text($o['date_order'] ?? null),
                'state' => $this->text($o['state'] ?? null),
                'currency' => $this->relationName($o['currency_id'] ?? null),
                'total' => $this->number($o['amount_total'] ?? null),
                'customer' => [
                    'name' => $this->relationName($o['partner_id'] ?? null),
                    'email' => $emails[$pid] ?? null,
                ],
                'lines' => array_map(fn ($l) => [
                    'sku' => $l['_sku'],
                    'name' => $this->text($l['name'] ?? null),
                    'quantity' => $this->number($l['product_uom_qty'] ?? null),
                    'price' => $this->number($l['price_unit'] ?? null),
                ], $lines[$o['id']] ?? []),
            ];
        }, $orders);
    }

    private function fetchFulfilment(int $limit, int $offset): array
    {
        $options = ['limit' => $limit, 'offset' => $offset, 'order' => 'id asc'];
        $base = ['name', 'origin', 'date_done', 'state'];

        try {
            // The tracking number and carrier only exist when Odoo's Delivery app is installed.
            $rows = $this->client()->searchRead('stock.picking', $this->fulfilmentDomain(), [...$base, 'carrier_tracking_ref', 'carrier_id'], $options);
        } catch (ConnectorException) {
            $rows = $this->client()->searchRead('stock.picking', $this->fulfilmentDomain(), $base, $options);
        }

        // origin is the Odoo order number (S00001). An order that came from another system is known by
        // the number it arrived with, so that is the number to report.
        $origins = array_values(array_unique(array_filter(array_map(fn ($r) => $this->text($r['origin'] ?? null), $rows))));
        $numbers = [];
        if ($origins !== []) {
            foreach ($this->client()->searchRead('sale.order', [['name', 'in', $origins]], ['name', 'client_order_ref']) as $o) {
                $numbers[$o['name']] = $this->text($o['client_order_ref'] ?? null) ?? (string) $o['name'];
            }
        }

        return array_map(function (array $r) use ($numbers) {
            $origin = $this->text($r['origin'] ?? null);

            return [
                'source_ref' => (string) $r['id'],
                'order_reference' => $origin === null ? null : ($numbers[$origin] ?? $origin),
                'date' => $this->text($r['date_done'] ?? null),
                'tracking' => $this->text($r['carrier_tracking_ref'] ?? null),
                'carrier' => $this->relationName($r['carrier_id'] ?? null),
                'state' => $this->text($r['state'] ?? null),
            ];
        }, $rows);
    }

    // ── Mapping choices ──────────────────────────────────────────────────

    public function lookups(): array
    {
        return [
            'warehouses' => $this->namedList('stock.warehouse', []),
            'price_lists' => $this->namedList('product.pricelist', []),
            'tax_codes' => $this->namedList('account.tax', [['type_tax_use', '=', 'sale'], ['active', '=', true]]),
            'channels' => $this->namedList('crm.team', []), // sales teams; empty if CRM/Sales teams are not installed
        ];
    }

    /** @return array<string,string> */
    private function namedList(string $model, array $domain): array
    {
        try {
            $out = [];
            foreach ($this->client()->searchRead($model, $domain, ['name'], ['limit' => 200, 'order' => 'name asc']) as $r) {
                $out[(string) $r['id']] = (string) $r['name'];
            }

            return $out;
        } catch (ConnectorException) {
            return []; // model not installed or no access: the choice simply does not appear
        }
    }

    public function mappingFields(array $entities): array
    {
        // Only what create() applies. Warehouse, price list and channel are not used
        // when creating products, so they are not offered.
        $fields = [];
        if (in_array('products', $entities, true)) {
            $fields[] = ['key' => 'tax_code', 'label' => 'Sales tax for new products', 'lookup' => 'tax_codes', 'required' => false,
                'help' => 'Leave empty to create products without a default sales tax.'];
        }
        if (in_array('inventory', $entities, true)) {
            $fields[] = ['key' => 'warehouse', 'label' => 'Warehouse that receives the stock', 'lookup' => 'warehouses', 'required' => true,
                'help' => 'Stock is counted into this warehouse\'s main stock location.'];
        }

        return $fields;
    }

    // ── Writing ──────────────────────────────────────────────────────────

    public function plan(string $entity, array $records, array $mapping = []): array
    {
        return match ($entity) {
            'products' => $this->planProducts($records),
            'orders' => $this->warnOtherCurrency($records, $this->planOrders($records), fn () => $this->companyCurrency(), "your Odoo company's"),
            'inventory' => $this->planStock($records, $mapping),
            'fulfilment' => $this->planShipments($records),
            default => throw new ConnectorException("Creating {$entity} in Odoo is not available yet."),
        };
    }

    /**
     * The currency of the signed-in user's company, which is what an order created here is counted in: createOrder()
     * sets no currency or price list. (A customer who has their own price list in another currency would differ.)
     */
    private function companyCurrency(): string
    {
        $c = $this->client();
        $user = $c->searchRead('res.users', [['id', '=', $c->uid()]], ['company_id'], ['limit' => 1]);
        $company = $c->searchRead('res.company', [['id', '=', (int) ($user[0]['company_id'][0] ?? 0)]], ['currency_id'], ['limit' => 1]);

        return (string) $this->relationName($company[0]['currency_id'] ?? null);
    }

    public function existingKeys(string $entity, array $keys): array
    {
        $keys = array_values(array_filter($keys, 'strlen'));
        if ($keys === []) {
            return [];
        }

        if ($entity === 'orders') {
            // An order is known by the number it had where it came from (client_order_ref)
            // or by Odoo's own number, so an order that went to another system and back is recognised.
            $found = [];
            foreach (array_chunk($keys, 200) as $chunk) {
                $rows = $this->client()->searchRead('sale.order', ['|', ['client_order_ref', 'in', $chunk], ['name', 'in', $chunk]], ['name', 'client_order_ref']);
                foreach ($rows as $r) {
                    foreach (['client_order_ref', 'name'] as $f) {
                        if (in_array($r[$f] ?? null, $chunk, true)) {
                            $found[] = (string) $r[$f];
                        }
                    }
                }
            }

            return array_values(array_unique($found));
        }

        if ($entity !== 'products') {
            throw new ConnectorException("Odoo cannot check duplicates for {$entity}.");
        }

        $found = [];
        foreach (array_chunk($keys, 200) as $chunk) {
            foreach ($this->client()->searchRead('product.product', [['default_code', 'in', $chunk]], ['default_code']) as $r) {
                $found[] = (string) $r['default_code'];
            }
        }

        return array_values(array_unique($found));
    }

    public function create(string $entity, array $record, array $mapping = []): string
    {
        if ($entity === 'orders') {
            return $this->createOrder($record);
        }
        if ($entity === 'inventory') {
            return $this->setStock($record, $mapping);
        }
        if ($entity === 'fulfilment') {
            return $this->createShipment($record);
        }
        if ($entity !== 'products') {
            throw new ConnectorException("Creating {$entity} in Odoo is not available yet.");
        }
        if (blank($record['name'] ?? null)) {
            throw new ConnectorException('The product has no name.');
        }

        $values = array_filter([
            'name' => $record['name'],
            'default_code' => $record['sku'] ?? null,
            'barcode' => $record['barcode'] ?? null,
            'list_price' => $record['price'] ?? null,
            'standard_price' => $record['cost'] ?? null,
            'weight' => $record['weight'] ?? null,
            'description_sale' => $record['description'] ?? null,
        ], fn ($v) => $v !== null && $v !== '');

        $values['sale_ok'] = true;
        $values += $this->storableValues();

        if (! blank($mapping['tax_code'] ?? null)) {
            $values['taxes_id'] = [[6, 0, [(int) $mapping['tax_code']]]];
        }

        return (string) $this->client()->create('product.template', $values);
    }

    // ── Stock ────────────────────────────────────────────────────────────

    /** @var array<string,array<string,mixed>|null> */
    private array $fieldChecks = [];

    /** @return array<string,mixed>|null what Odoo says about a field, or null when the model has no such field */
    private function fieldInfo(string $model, string $field): ?array
    {
        $key = "{$model}.{$field}";
        if (! array_key_exists($key, $this->fieldChecks)) {
            $found = (array) $this->client()->executeKw($model, 'fields_get', [[$field]], ['attributes' => ['type', 'selection']]);
            $this->fieldChecks[$key] = isset($found[$field]) ? (array) $found[$field] : null;
        }

        return $this->fieldChecks[$key];
    }

    private function hasField(string $model, string $field): bool
    {
        return $this->fieldInfo($model, $field) !== null;
    }

    private function offersChoice(string $model, string $field, string $value): bool
    {
        return in_array($value, array_column((array) ($this->fieldInfo($model, $field)['selection'] ?? []), 0), true);
    }

    /**
     * What makes a new product able to hold stock, so a later stock transfer works. Odoo 18 and later tick
     * "Track inventory"; Odoo 16 and 17 choose the "Storable Product" type. Both are added by the Inventory app:
     * without it there is nothing to set (and asking for it would make Odoo refuse the product).
     *
     * @return array<string,mixed>
     */
    private function storableValues(): array
    {
        if ($this->hasField('product.template', 'is_storable')) {
            return ['type' => 'consu', 'is_storable' => true];
        }
        if ($this->hasField('product.template', 'detailed_type')) {
            return $this->offersChoice('product.template', 'detailed_type', 'product') ? ['detailed_type' => 'product'] : [];
        }

        return $this->offersChoice('product.template', 'type', 'product') ? ['type' => 'product'] : [];
    }

    /** @var array<string,array{id:int,name:string}> */
    private array $stockLocations = [];

    /** The main stock location of the chosen warehouse. */
    private function stockLocation(array $mapping): array
    {
        $warehouse = (int) ($mapping['warehouse'] ?? 0);
        if ($warehouse === 0) {
            throw new ConnectorException('Choose which Odoo warehouse should receive the stock.');
        }

        if (! isset($this->stockLocations[$warehouse])) {
            $rows = $this->client()->searchRead('stock.warehouse', [['id', '=', $warehouse]], ['name', 'lot_stock_id']);
            $loc = $rows[0]['lot_stock_id'] ?? null;
            if (! is_array($loc)) {
                throw new ConnectorException('That Odoo warehouse could not be found. Choose another one.');
            }
            $this->stockLocations[$warehouse] = ['id' => (int) $loc[0], 'name' => (string) $loc[1]];
        }

        return $this->stockLocations[$warehouse];
    }

    /**
     * Products by SKU, with how much of each is already in the location and whether Odoo tracks their stock.
     *
     * @param  list<string>  $skus
     * @return array<string,array{id:int,tracked:bool,onHand:float}> keyed by lower-case SKU
     */
    private function productsWithStock(array $skus, int $locationId): array
    {
        $skus = array_values(array_unique(array_filter(array_map('trim', $skus), 'strlen')));
        $storable = $this->hasField('product.product', 'is_storable');
        $found = [];

        foreach (array_chunk($skus, 200) as $chunk) {
            $rows = $this->client()->searchRead('product.product', [['default_code', 'in', $chunk]],
                ['default_code', 'qty_available', $storable ? 'is_storable' : 'type'],
                ['context' => ['location' => $locationId]]);
            foreach ($rows as $p) {
                $found[strtolower((string) $p['default_code'])] = [
                    'id' => (int) $p['id'],
                    'tracked' => $storable ? (bool) ($p['is_storable'] ?? false) : (($p['type'] ?? '') === 'product'),
                    'onHand' => (float) ($p['qty_available'] ?? 0),
                ];
            }
        }

        return $found;
    }

    /** @var array<string,array{id:int,tracked:bool,onHand:float}> */
    private array $stockProducts = [];

    private function planStock(array $records, array $mapping): array
    {
        $location = $this->stockLocation($mapping);
        $this->stockProducts = $this->productsWithStock(array_map(fn ($r) => (string) ($r['sku'] ?? ''), $records), $location['id']);

        $plan = [];
        foreach ($records as $r) {
            $ref = (string) $r['source_ref'];
            $sku = trim((string) ($r['sku'] ?? ''));
            $info = $this->stockProducts[strtolower($sku)] ?? null;
            $qty = $r['quantity'] ?? null;

            $plan[$ref] = match (true) {
                $sku === '' => ['action' => 'fail', 'reason' => 'The stock line has no SKU.'],
                $qty === null || $qty < 0 => ['action' => 'fail', 'reason' => 'The quantity is missing or negative.'],
                (float) $qty === 0.0 => ['action' => 'skip', 'reason' => 'There is no stock to count in: the quantity is 0.'],
                // missing_product lets the engine accept this when the same transfer is creating the product.
                $info === null => ['action' => 'fail', 'reason' => 'No product with this SKU exists in Odoo. Transfer products first.', 'missing_product' => true],
                ! $info['tracked'] => ['action' => 'fail', 'reason' => 'Odoo is not tracking inventory for this product.'],
                $info['onHand'] > 0 => ['action' => 'skip', 'reason' => 'Already has '.rtrim(rtrim(number_format($info['onHand'], 2, '.', ''), '0'), '.')." in stock in {$location['name']}."],
                default => ['action' => 'create', 'reason' => null],
            };
        }

        // The numbers above are for the chosen warehouse only. The lines that would be counted in are checked
        // against every other stock location too.
        $new = [];   // source_ref => product id
        foreach ($records as $r) {
            $ref = (string) $r['source_ref'];
            if (($plan[$ref]['action'] ?? null) === 'create') {
                $new[$ref] = $this->stockProducts[strtolower(trim((string) $r['sku']))]['id'];
            }
        }
        $held = $this->stockByLocation(array_values(array_unique($new)));
        foreach ($new as $ref => $id) {
            if (($held[$id] ?? []) !== []) {
                $plan[$ref] = StockElsewhere::skip($held[$id]);
            }
        }

        return $plan;
    }

    /**
     * @param  list<int>  $productIds
     * @return array<int,array<string,float>> product id => location name => stock, only places that hold some
     */
    private function stockByLocation(array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }
        $out = [];
        foreach ($this->client()->searchRead('stock.quant', [['product_id', 'in', $productIds], ['location_id.usage', '=', 'internal']],
            ['product_id', 'location_id', 'quantity']) as $quant) {
            $id = (int) ($quant['product_id'][0] ?? 0);
            $place = (string) ($quant['location_id'][1] ?? 'another location');
            $out[$id][$place] = ($out[$id][$place] ?? 0) + (float) ($quant['quantity'] ?? 0);
        }

        return array_map(fn (array $places) => array_filter($places, fn (float $quantity) => $quantity > 0), $out);
    }

    /**
     * Count the stock in as an inventory adjustment at the warehouse's stock location. Stock that is already
     * there is never changed: the plan skips those products, so this only ever adds a first count.
     */
    private function setStock(array $r, array $mapping): string
    {
        $location = $this->stockLocation($mapping);
        $sku = trim((string) ($r['sku'] ?? ''));
        $info = $this->stockProducts[strtolower($sku)] ?? $this->productsWithStock([$sku], $location['id'])[strtolower($sku)] ?? null;
        if ($info === null) {
            throw new ConnectorException('No product with this SKU exists in Odoo. Transfer products first.');
        }
        if (! $info['tracked']) {
            throw new ConnectorException('Odoo is not tracking inventory for this product.');
        }

        $qty = (float) $r['quantity'];
        $c = $this->client();
        $quant = $c->executeKw('stock.quant', 'create', [['product_id' => $info['id'], 'location_id' => $location['id'], 'inventory_quantity' => $qty]], ['context' => ['inventory_mode' => true]]);

        try {
            $c->executeKw('stock.quant', 'action_apply_inventory', [[(int) $quant]]);
        } catch (ConnectorException $e) {
            // Odoo applies the count but answers with something XML-RPC cannot carry, so look at the stock itself.
            $now = $c->searchRead('product.product', [['id', '=', $info['id']]], ['qty_available'], ['context' => ['location' => $location['id']]]);
            if (abs((float) ($now[0]['qty_available'] ?? 0) - $qty) > 0.0001) {
                throw $e;
            }
        }

        return (string) $quant;
    }

    // ── Shipments ────────────────────────────────────────────────────────

    /**
     * The orders in Odoo for these numbers (the number the order arrived with, or Odoo's own), and whether each
     * is already shipped: it has a finished delivery, or this wizard already wrote a shipment note on it.
     *
     * @param  list<string>  $references
     */
    protected function findShippableOrders(array $references): array
    {
        $found = [];
        foreach (array_chunk(array_values(array_unique($references)), 200) as $chunk) {
            $rows = $this->client()->searchRead('sale.order', ['|', ['client_order_ref', 'in', $chunk], ['name', 'in', $chunk]], ['name', 'client_order_ref']);
            foreach ($rows as $o) {
                foreach (['client_order_ref', 'name'] as $f) {
                    $key = strtolower((string) ($o[$f] ?? ''));
                    if ($key !== '' && in_array($o[$f], $chunk, true) && ! isset($found[$key])) {
                        $found[$key] = ['id' => (int) $o['id'], 'shipped' => false];
                    }
                }
            }
        }
        if ($found === []) {
            return [];
        }

        $ids = array_values(array_unique(array_column($found, 'id')));
        $shipped = [];
        try {
            foreach ($this->client()->searchRead('stock.picking', [['sale_id', 'in', $ids], ['picking_type_code', '=', 'outgoing'], ['state', '=', 'done']], ['sale_id']) as $p) {
                $shipped[(int) $p['sale_id'][0]] = true;
            }
        } catch (ConnectorException) {
            // No Inventory app: no deliveries to look at.
        }
        foreach ($this->client()->searchRead('mail.message', [['model', '=', 'sale.order'], ['res_id', 'in', $ids], ['body', 'ilike', 'Moved by Free Sync Wizard']], ['res_id']) as $m) {
            $shipped[(int) $m['res_id']] = true;
        }

        foreach ($found as $key => $o) {
            $found[$key]['shipped'] = isset($shipped[$o['id']]);
        }
        $this->shippable = $found + $this->shippable;

        return $found;
    }

    /** @var array<string,array{id:int,shipped:bool}> */
    private array $shippable = [];

    /**
     * Odoo has no shipment to create for an order that was only imported as a quotation, and confirming it would
     * start a real delivery. So the shipment goes on the order as an internal note: the order's status, stock and
     * invoices are left alone.
     */
    private function createShipment(array $s): string
    {
        $ref = strtolower(trim((string) ($s['order_reference'] ?? '')));
        $info = $this->shippable[$ref] ?? $this->findShippableOrders([(string) $s['order_reference']])[$ref] ?? null;
        if ($info === null) {
            throw new ConnectorException('No order with this number exists in Odoo. Transfer orders first.');
        }

        $this->client()->executeKw('sale.order', 'message_post', [[$info['id']]], [
            'body' => $this->noteBody($this->shipmentText($s)),
            'message_type' => 'comment',
            'subtype_xmlid' => 'mail.mt_note',
        ]);

        return (string) $info['id'];
    }

    private ?int $majorVersion = null;

    /** 16 for "16.0", 17 for "saas~17.4"; 0 when Odoo does not say. */
    private function majorVersion(): int
    {
        return $this->majorVersion ??= preg_match('/\d+/', (string) ($this->client()->version()['server_version'] ?? ''), $m) ? (int) $m[0] : 0;
    }

    /**
     * Odoo 17 and later escape a plain-text note themselves. Odoo 16 and older store it as HTML, so there it is
     * escaped here: a tracking number or carrier name from another system must never become markup.
     */
    private function noteBody(string $text): string
    {
        $major = $this->majorVersion();

        return $major > 0 && $major < 17 ? nl2br(e($text), false) : $text;
    }

    /** A quotation for the customer, with one line per ordered item. Nothing is confirmed or invoiced. */
    private function createOrder(array $order): string
    {
        $lines = [];
        foreach ((array) ($order['lines'] ?? []) as $l) {
            $line = [
                'name' => (string) (($l['name'] ?? '') ?: (($l['sku'] ?? '') ?: 'Item')),
                'product_uom_qty' => (float) $l['quantity'],
                'price_unit' => (float) ($l['price'] ?? 0),
            ];
            // Link to the Odoo product when the SKU matches; otherwise keep the line as text.
            if (filled($l['sku'] ?? null) && ($id = $this->productIdFor((string) $l['sku']))) {
                $line['product_id'] = $id;
            }
            $lines[] = [0, 0, $line];
        }

        $values = [
            'partner_id' => $this->partnerFor((array) ($order['customer'] ?? [])),
            'client_order_ref' => (string) $order['reference'],
            'note' => $this->importNote($order),
            'order_line' => $lines,
        ];
        if (filled($order['date'] ?? null)) {
            $values['date_order'] = \Illuminate\Support\Carbon::parse($order['date'])->utc()->format('Y-m-d H:i:s');
        }

        return (string) $this->client()->create('sale.order', $values);
    }

    /** The customer's contact: matched by email, otherwise created. */
    private function partnerFor(array $customer): int
    {
        $c = $this->client();
        $email = trim((string) ($customer['email'] ?? ''));
        $name = trim((string) ($customer['name'] ?? ''));

        if ($email !== '') {
            $found = $c->searchRead('res.partner', [['email', '=ilike', $email]], ['id'], ['limit' => 1]);
            if ($found !== []) {
                return (int) $found[0]['id'];
            }
        }

        return $c->create('res.partner', array_filter([
            'name' => $name !== '' ? $name : ($email !== '' ? $email : 'Online customer'),
            'email' => $email !== '' ? $email : null,
        ], fn ($v) => $v !== null));
    }

    /** @var array<string,int|null> */
    private array $productIds = [];

    private function productIdFor(string $sku): ?int
    {
        if (! array_key_exists($sku, $this->productIds)) {
            $rows = $this->client()->searchRead('product.product', [['default_code', '=', $sku]], ['id'], ['limit' => 1]);
            $this->productIds[$sku] = $rows === [] ? null : (int) $rows[0]['id'];
        }

        return $this->productIds[$sku];
    }

    // ── Odoo returns false for empty values ──────────────────────────────

    private function text(mixed $v): ?string
    {
        return ($v === false || $v === null || $v === '') ? null : (string) $v;
    }

    private function number(mixed $v): ?float
    {
        return ($v === false || $v === null || $v === '') ? null : (float) $v;
    }

    /** Odoo shows a product as "[SKU] Name"; the SKU is kept separately, so drop that prefix. */
    private function plainName(?string $name): ?string
    {
        return $name === null ? null : (preg_replace('/^\[[^\]]*\]\s*/', '', $name) ?: $name);
    }

    /** many2one fields arrive as [id, "Name"] or false. */
    private function relationName(mixed $v): ?string
    {
        return is_array($v) && isset($v[1]) ? (string) $v[1] : null;
    }
}
