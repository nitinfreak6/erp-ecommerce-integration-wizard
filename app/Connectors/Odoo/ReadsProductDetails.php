<?php

namespace App\Connectors\Odoo;

use App\Connectors\ConnectorException;
use App\Connectors\Support\SafeHtml;

/**
 * Everything about a product beyond its name, SKU and price: shop details, shipping details, notes and pictures.
 * Many of these fields come with optional Odoo apps (eCommerce, delivery), so each one is asked for only when
 * this Odoo has it.
 */
trait ReadsProductDetails
{
    private const DETAIL_FIELDS = [
        'volume', 'volume_uom_name', 'weight_uom_name', 'hs_code', 'country_of_origin', 'is_published',
        'description_ecommerce', 'website_meta_title', 'website_meta_description', 'compare_list_price',
        'product_tag_ids', 'public_categ_ids', 'allow_out_of_stock_order', 'is_storable', 'sale_delay',
        'description_pickingin', 'description_pickingout', 'description_purchase', 'description', 'seller_ids',
    ];

    private const POUND_IN_KG = 0.45359237;

    private const MAX_PICTURE_BYTES = 20 * 1024 * 1024;

    /** @var array<string,list<string>> which of the wanted fields each model really has */
    private array $present = [];

    /**
     * @param  list<string>  $wanted
     * @return list<string>
     */
    private function presentFields(string $model, array $wanted): array
    {
        $key = $model.':'.implode(',', $wanted);
        if (! isset($this->present[$key])) {
            try {
                $found = $this->client()->executeKw($model, 'fields_get', [$wanted], ['attributes' => ['type']]);
            } catch (ConnectorException) {
                $found = [];
            }
            $this->present[$key] = array_values(array_intersect($wanted, array_keys((array) $found)));
        }

        return $this->present[$key];
    }

    /**
     * The extra keys of each product record, by product.product id.
     *
     * @param  list<array<string,mixed>>  $rows  product.product rows holding product_tmpl_id and the detail fields
     * @return array<int,array<string,mixed>>
     */
    private function productDetails(array $rows): array
    {
        $countries = $this->namesOf('res.country', $this->idsIn($rows, 'country_of_origin'), 'code');
        $tags = $this->namesOf('product.tag', $this->idsIn($rows, 'product_tag_ids'));
        $shopCategories = $this->namesOf('product.public.category', $this->idsIn($rows, 'public_categ_ids'));
        $shopTrails = $this->categoryTrails('product.public.category', $this->idsInList($rows, 'public_categ_ids'));
        $ownTrails = $this->categoryTrails('product.category', $this->idsIn($rows, 'categ_id'));
        [$media, $variantMedia] = $this->productPictures($rows);
        $vendors = $this->productVendors($rows);

        $out = [];
        foreach ($rows as $r) {
            $weight = $this->number($r['weight'] ?? null);
            if ($weight !== null && preg_match('/^lb/i', (string) ($r['weight_uom_name'] ?? ''))) {
                $weight = round($weight * self::POUND_IN_KG, 4);
            }
            $volume = (float) ($r['volume'] ?? 0);
            $country = $this->idsIn([$r], 'country_of_origin')[0] ?? null;
            $named = fn (string $field, array $names) => array_values(array_filter(array_map(fn ($id) => $names[$id] ?? null, $this->idsIn([$r], $field))));

            $out[(int) $r['id']] = array_filter([
                'weight' => $weight,
                'volume' => $volume > 0 ? ['value' => $volume, 'unit' => preg_match('/ft/i', (string) ($r['volume_uom_name'] ?? '')) ? 'CUBIC_FEET' : 'CUBIC_METERS'] : null,
                'hs_code' => $this->text($r['hs_code'] ?? null),
                'origin_country' => $country !== null ? ($countries[$country] ?? null) : null,
                'published' => array_key_exists('is_published', $r) ? (bool) $r['is_published'] : null,
                'long_description' => SafeHtml::clean($this->text($r['description_ecommerce'] ?? null)),
                'seo_title' => $this->text($r['website_meta_title'] ?? null),
                'seo_description' => $this->text($r['website_meta_description'] ?? null),
                'compare_price' => (float) ($r['compare_list_price'] ?? 0) > 0 ? (float) $r['compare_list_price'] : null,
                'tags' => array_values(array_unique(array_merge($named('product_tag_ids', $tags), $named('public_categ_ids', $shopCategories)))) ?: null,
                'sell_out_of_stock' => array_key_exists('allow_out_of_stock_order', $r) ? (bool) $r['allow_out_of_stock_order'] : null,
                // A product Odoo does not count stock for must not be counted in the shop either.
                'tracked' => array_key_exists('is_storable', $r) ? (bool) $r['is_storable'] : null,
                'requires_shipping' => ($r['type'] ?? null) === 'service' ? false : null,
                'details' => array_filter([
                    'delivery_time_days' => (int) ($r['sale_delay'] ?? 0) ?: null,
                    'receipt_note' => $this->plain($r['description_pickingin'] ?? null),
                    'delivery_note' => $this->plain($r['description_pickingout'] ?? null),
                    'purchase_note' => $this->plain($r['description_purchase'] ?? null),
                    'internal_notes' => $this->plain($r['description'] ?? null),
                ], fn ($v) => $v !== null) ?: null,
                'category_match' => $this->categoryGroup($r, $shopCategories, $shopTrails, $ownTrails),
                'vendor' => $vendors[(int) $r['id']] ?? null,
                'media' => $media[(int) $r['id']] ?? null,
                'variant_media' => $variantMedia[(int) $r['id']] ?? null,
            ], fn ($v) => $v !== null);
        }

        return $out;
    }

    /**
     * Where a product sits among its Odoo categories, for matching them to target categories: its first website
     * category (as Odoo orders them) when it has any, otherwise its product category. The path runs from the
     * main category down to the product's own.
     *
     * @param  array<int,string>  $shopNames  website category id => name
     * @param  array<int,list<array{id:int,name:string}>>  $shopTrails
     * @param  array<int,list<array{id:int,name:string}>>  $ownTrails
     * @return array{kind:string,path:list<array{key:string,name:string}>}|null
     */
    private function categoryGroup(array $r, array $shopNames, array $shopTrails, array $ownTrails): ?array
    {
        $step = fn (string $prefix, array $trail) => array_map(fn ($c) => ['key' => $prefix.$c['id'], 'name' => $c['name']], $trail);

        foreach ($this->idsInList([$r], 'public_categ_ids') as $id) {
            $trail = $shopTrails[$id] ?? (isset($shopNames[$id]) ? [['id' => $id, 'name' => $shopNames[$id]]] : null);
            if ($trail !== null) {
                return ['kind' => 'website', 'path' => $step('web:', $trail)];
            }
        }

        $own = $r['categ_id'] ?? null;
        if (! is_array($own) || ! isset($own[1])) {
            return null;
        }
        $trail = $ownTrails[(int) $own[0]] ?? [['id' => (int) $own[0], 'name' => (string) $own[1]]];

        // "All", and "Saleable" right under it, are containers Odoo makes itself: what is inside them is the
        // shop's own first level. A product sitting in the container itself keeps it.
        if (count($trail) > 1 && $trail[0]['name'] === 'All') {
            array_shift($trail);
            if (count($trail) > 1 && $trail[0]['name'] === 'Saleable') {
                array_shift($trail);
            }
        }

        return ['kind' => 'category', 'path' => $step('cat:', $trail)];
    }

    /**
     * Each category with the ones above it, topmost first. Odoo keeps that chain in parent_path ("1/5/9/").
     *
     * @param  list<int>  $ids
     * @return array<int,list<array{id:int,name:string}>>
     */
    private function categoryTrails(string $model, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        try {
            $names = $chains = [];
            $read = function (array $wanted) use ($model, &$names, &$chains) {
                foreach ($this->client()->searchRead($model, [['id', 'in', $wanted]], ['name', 'parent_path']) as $row) {
                    $names[(int) $row['id']] = (string) $row['name'];
                    $chains[(int) $row['id']] = array_values(array_filter(array_map('intval', explode('/', (string) ($this->text($row['parent_path'] ?? null) ?? '')))));
                }
            };
            $read(array_values($ids));

            $above = array_values(array_diff(array_unique(array_merge([], ...array_values($chains))), array_keys($names)));
            if ($above !== []) {
                $read($above);
            }
        } catch (ConnectorException) {
            return [];   // each category then counts as a main one of its own
        }

        $out = [];
        foreach ($ids as $id) {
            if (! isset($names[$id])) {
                continue;
            }
            $chain = $chains[$id] ?: [$id];
            $out[$id] = array_values(array_map(fn ($c) => ['id' => $c, 'name' => $names[$c]], array_filter($chain, fn ($c) => isset($names[$c]))));
        }

        return $out;
    }

    /**
     * The vendor of each product: the first line of its Purchase tab, as Odoo orders them. A line made for one
     * variant counts for that variant only and comes before the lines for the whole product. Lines that have
     * ended or not yet started are passed over.
     *
     * @param  list<array<string,mixed>>  $rows
     * @return array<int,string> product.product id => vendor name
     */
    private function productVendors(array $rows): array
    {
        $ids = [];
        foreach ($rows as $r) {
            // A list of ids: two of them must not be read as [id, name].
            $ids = array_merge($ids, array_map('intval', (array) ($r['seller_ids'] ?? [])));
        }
        if ($ids === []) {
            return [];
        }
        try {
            $lines = $this->client()->searchRead('product.supplierinfo', [['id', 'in', array_values(array_unique($ids))]],
                ['partner_id', 'sequence', 'product_id', 'date_start', 'date_end']);
        } catch (ConnectorException) {
            return [];   // no access to purchase details: the product goes without a vendor
        }

        $today = now()->toDateString();
        $byId = [];
        foreach ($lines as $line) {
            // Odoo sends false for an empty date.
            $from = $this->text($line['date_start'] ?? null);
            $until = $this->text($line['date_end'] ?? null);
            $ended = $until !== null && $until < $today;
            $early = $from !== null && $from > $today;
            if (! $ended && ! $early && is_array($line['partner_id'] ?? null)) {
                $byId[(int) $line['id']] = $line;
            }
        }

        $out = [];
        foreach ($rows as $r) {
            $own = [];
            foreach ((array) ($r['seller_ids'] ?? []) as $id) {
                $line = $byId[(int) $id] ?? null;
                $variant = is_array($line['product_id'] ?? null) ? (int) $line['product_id'][0] : null;
                if ($line !== null && ($variant === null || $variant === (int) $r['id'])) {
                    $own[] = [$variant === null ? 1 : 0, (int) ($line['sequence'] ?? 0), (int) $line['id'], (string) $line['partner_id'][1]];
                }
            }
            if ($own !== []) {
                sort($own);
                $out[(int) $r['id']] = $own[0][3];
            }
        }

        return $out;
    }

    private function plain(mixed $v): ?string
    {
        return SafeHtml::text($this->text($v));
    }

    /**
     * The ids held by a many2one or many2many field across rows.
     *
     * @param  list<array<string,mixed>>  $rows
     * @return list<int>
     */
    private function idsIn(array $rows, string $field): array
    {
        $ids = [];
        foreach ($rows as $r) {
            $v = $r[$field] ?? null;
            if (! is_array($v) || $v === []) {
                continue;
            }
            if (count($v) === 2 && isset($v[1]) && is_string($v[1])) {
                $ids[] = (int) $v[0];   // many2one: [id, name]

                continue;
            }
            foreach ($v as $id) {
                $ids[] = (int) $id;
            }
        }

        return array_values(array_unique($ids));
    }

    /** @return array<int,string> */
    private function namesOf(string $model, array $ids, string $field = 'name'): array
    {
        if ($ids === []) {
            return [];
        }
        try {
            $rows = $this->client()->searchRead($model, [['id', 'in', $ids]], [$field]);
        } catch (ConnectorException) {
            return [];
        }
        $out = [];
        foreach ($rows as $r) {
            if (filled($r[$field] ?? null)) {
                $out[(int) $r['id']] = (string) $r[$field];
            }
        }

        return $out;
    }

    /**
     * Which pictures each product has: the main one, then the extra media of the eCommerce page in its order,
     * and separately a picture that belongs to one variant only. Only small thumbnails are read here.
     *
     * @param  list<array<string,mixed>>  $rows
     * @return array{0:array<int,list<array<string,string>>>,1:array<int,array<string,string>>}
     */
    private function productPictures(array $rows): array
    {
        $templateOf = [];
        foreach ($rows as $r) {
            if (is_array($r['product_tmpl_id'] ?? null)) {
                $templateOf[(int) $r['id']] = (int) $r['product_tmpl_id'][0];
            }
        }
        if ($templateOf === []) {
            return [[], []];
        }

        $hasExtras = $this->presentFields('product.template', ['product_template_image_ids']) !== [];
        try {
            $templates = $this->client()->searchRead('product.template', [['id', 'in', array_values(array_unique($templateOf))]],
                array_merge(['image_128'], $hasExtras ? ['product_template_image_ids'] : []));
        } catch (ConnectorException) {
            return [[], []];
        }

        $extras = [];
        $extraIds = $this->idsInList($templates, 'product_template_image_ids');
        if ($extraIds !== []) {
            try {
                foreach ($this->client()->searchRead('product.image', [['id', 'in', $extraIds]], ['name', 'video_url', 'sequence']) as $image) {
                    $extras[(int) $image['id']] = $image;
                }
            } catch (ConnectorException) {
                $extras = [];
            }
        }

        $byTemplate = [];
        foreach ($templates as $t) {
            $list = [];
            if (! empty($t['image_128'])) {
                $list[] = ['ref' => 'product.template:'.(int) $t['id'].':image_1920'];
            }
            $own = array_values(array_filter(array_map(fn ($id) => $extras[(int) $id] ?? null, (array) ($t['product_template_image_ids'] ?? []))));
            usort($own, fn ($a, $b) => [(int) ($a['sequence'] ?? 0), (int) $a['id']] <=> [(int) ($b['sequence'] ?? 0), (int) $b['id']]);
            foreach ($own as $image) {
                $alt = (string) ($this->text($image['name'] ?? null) ?? '');
                $list[] = filled($this->text($image['video_url'] ?? null))
                    ? ['video' => (string) $image['video_url'], 'alt' => $alt]
                    : ['ref' => 'product.image:'.(int) $image['id'].':image_1920', 'alt' => $alt];
            }
            $byTemplate[(int) $t['id']] = $list;
        }

        $media = [];
        foreach ($templateOf as $id => $template) {
            if (($byTemplate[$template] ?? []) !== []) {
                $media[$id] = $byTemplate[$template];
            }
        }

        $variantMedia = [];
        if ($this->presentFields('product.product', ['image_variant_128']) !== []) {
            try {
                foreach ($this->client()->searchRead('product.product', [['id', 'in', array_keys($templateOf)]], ['image_variant_128']) as $v) {
                    if (! empty($v['image_variant_128'])) {
                        $variantMedia[(int) $v['id']] = ['ref' => 'product.product:'.(int) $v['id'].':image_variant_1920'];
                    }
                }
            } catch (ConnectorException) {
                $variantMedia = [];
            }
        }

        return [$media, $variantMedia];
    }

    /** Like idsIn, for a field that is always a list (two ids must not be read as [id, name]). */
    private function idsInList(array $rows, string $field): array
    {
        $ids = [];
        foreach ($rows as $r) {
            foreach ((array) ($r[$field] ?? []) as $id) {
                $ids[] = (int) $id;
            }
        }

        return array_values(array_unique($ids));
    }

    public function mediaFile(string $ref): ?array
    {
        if (! preg_match('/^(product\.template|product\.product|product\.image):(\d+):(image_1920|image_variant_1920)$/', $ref, $m)) {
            return null;
        }
        $rows = $this->client()->searchRead($m[1], [['id', '=', (int) $m[2]]], [$m[3]]);
        $value = $rows[0][$m[3]] ?? null;
        // Newer Odoo versions wrap a file as {content, filename, size}; older ones send the base64 text itself.
        $name = is_array($value) ? (string) ($value['filename'] ?? '') : '';
        $value = is_array($value) ? ($value['content'] ?? null) : $value;
        if (! is_string($value) || $value === '') {
            return null;
        }

        $bytes = $this->pictureType($value) !== null ? $value : (string) base64_decode($value, true);
        $type = $this->pictureType($bytes);
        if ($type === null || strlen($bytes) > self::MAX_PICTURE_BYTES) {
            return null;
        }
        $base = preg_replace('/[^A-Za-z0-9_-]+/', '-', pathinfo($name, PATHINFO_FILENAME)) ?: str_replace('.', '-', $m[1]).'-'.$m[2];

        return ['filename' => trim($base, '-').'.'.$type[1], 'mime' => $type[0], 'bytes' => $bytes];
    }

    /** @return array{0:string,1:string}|null mime type and file ending, from the first bytes of the file */
    private function pictureType(string $bytes): ?array
    {
        return match (true) {
            str_starts_with($bytes, "\x89PNG\r\n") => ['image/png', 'png'],
            str_starts_with($bytes, "\xFF\xD8\xFF") => ['image/jpeg', 'jpg'],
            str_starts_with($bytes, 'GIF87a'), str_starts_with($bytes, 'GIF89a') => ['image/gif', 'gif'],
            str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP' => ['image/webp', 'webp'],
            default => null,
        };
    }
}
