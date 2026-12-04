<?php

namespace Tests\Feature;

use App\Connectors\Contracts\ProvidesMedia;
use App\Connectors\Shopify\ShopifyConnector;
use App\Connectors\Support\SafeHtml;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\FakeOdoo;
use Tests\TestCase;

/** Odoo -> Shopify: pictures, shop details, shipping details and publishing. */
class ProductDetailsTest extends TestCase
{
    private const PNG = "\x89PNG\r\n\x1a\nfake-picture";

    private const UPLOAD = 'https://shopify-staged-uploads.storage.googleapis.com/slot';

    /** @var list<array{url:string,query:string,variables:array<mixed>,token:bool}> */
    private array $sent = [];

    private function shirt(array $extra = []): array
    {
        return $extra + [
            'id' => 12, 'name' => 'Shirts', 'default_code' => '#001', 'barcode' => '#000151515', 'lst_price' => 500.0, 'standard_price' => 400.0,
            'weight' => 250.0, 'weight_uom_name' => 'kg', 'volume' => 102.0, 'volume_uom_name' => 'm³', 'hs_code' => '554454',
            'country_of_origin' => [104, 'India'], 'is_published' => true, 'description_sale' => "Short Description\n",
            'description_ecommerce' => '<div data-oe-version="2.0">Long <b onclick="x()">Description</b><script>alert(1)</script></div>',
            'compare_list_price' => 650.0, 'product_tag_ids' => [3, 4], 'public_categ_ids' => [9], 'allow_out_of_stock_order' => true,
            'is_storable' => true, 'sale_delay' => 5, 'description_pickingin' => 'Check the box', 'description_pickingout' => false,
            'description_purchase' => false, 'description' => '<p>Only for us</p>', 'website_meta_title' => 'Buy shirts', 'website_meta_description' => false,
            'categ_id' => [1, 'Goods'], 'type' => 'consu', 'seller_ids' => [31, 32], 'product_tmpl_id' => [7, 'Shirts'], 'product_template_variant_value_ids' => [],
        ];
    }

    private function odoo(array $product, ?FakeOdoo &$fake = null): \App\Connectors\Odoo\OdooConnector
    {
        $connector = FakeOdoo::connector([
            'product.product' => [$product],
            'product.template' => [['id' => 7, 'image_128' => 'dGh1bWI=', 'product_template_image_ids' => [2, 3]]],
            'product.image' => [
                ['id' => 3, 'name' => 'Film', 'video_url' => 'https://www.youtube.com/watch?v=abc', 'sequence' => 20],
                ['id' => 2, 'name' => 'Back view', 'video_url' => false, 'sequence' => 10],
            ],
            'res.country' => [['id' => 104, 'code' => 'IN']],
            'product.supplierinfo' => [
                ['id' => 31, 'partner_id' => [8, 'Second Supplier'], 'sequence' => 2, 'product_id' => false, 'date_start' => false, 'date_end' => false],
                ['id' => 32, 'partner_id' => [9, 'Acme Textiles'], 'sequence' => 1, 'product_id' => false, 'date_start' => false, 'date_end' => false],
            ],
            'product.tag' => [['id' => 3, 'name' => 'Summer'], ['id' => 4, 'name' => 'Cotton']],
            'product.public.category' => [['id' => 9, 'name' => 'Clothing']],
        ], $fake);
        $fake->fields = [
            'product.product' => array_keys($product),
            'product.template' => ['product_template_image_ids'],
        ];

        return $connector;
    }

    public function test_odoo_reads_every_shop_and_shipping_detail_of_a_product(): void
    {
        $r = $this->odoo($this->shirt())->fetch('products', 10)[0];

        $this->assertSame('Short Description', $r['description']);
        $this->assertSame('<p>Short Description</p><div>Long <b>Description</b></div>', $r['description_html']);
        $this->assertSame(['value' => 102.0, 'unit' => 'CUBIC_METERS'], $r['volume']);
        $this->assertSame(['554454', 'IN', true, 650.0], [$r['hs_code'], $r['origin_country'], $r['published'], $r['compare_price']]);
        $this->assertSame(['Summer', 'Cotton', 'Clothing'], $r['tags']);
        $this->assertSame([true, true], [$r['sell_out_of_stock'], $r['tracked']]);
        $this->assertSame(['delivery_time_days' => 5, 'receipt_note' => 'Check the box', 'internal_notes' => 'Only for us'], $r['details']);
        $this->assertSame('Buy shirts', $r['seo_title']);
        $this->assertSame('Acme Textiles', $r['vendor'], 'the first line of the Purchase tab, in its own order');
        $this->assertSame([
            ['ref' => 'product.template:7:image_1920'],
            ['ref' => 'product.image:2:image_1920', 'alt' => 'Back view'],
            ['video' => 'https://www.youtube.com/watch?v=abc', 'alt' => 'Film'],
        ], $r['media'], 'the main picture first, then the extra media in its own order');
    }

    public function test_a_vendor_line_for_one_variant_wins_for_it_and_old_lines_are_passed_over(): void
    {
        $line = fn (int $id, string $name, int $order, array $over = []) => $over + ['id' => $id, 'partner_id' => [$id, $name], 'sequence' => $order, 'product_id' => false, 'date_start' => false, 'date_end' => false];
        $vendor = function (array $lines) {
            $odoo = $this->odoo($this->shirt(['seller_ids' => array_column($lines, 'id')]), $fake);
            $fake->db['product.supplierinfo'] = $lines;

            return $odoo->fetch('products', 10)[0]['vendor'] ?? null;
        };

        $this->assertSame('Mine', $vendor([$line(1, 'Everyone', 1), $line(2, 'Mine', 5, ['product_id' => [12, 'Shirts']])]));
        $this->assertSame('Current', $vendor([$line(1, 'Ended', 1, ['date_end' => '2000-01-01']), $line(2, 'Later', 2, ['date_start' => '2999-01-01']), $line(3, 'Current', 3)]));
        $this->assertNull($vendor([$line(1, 'Other variant', 1, ['product_id' => [99, 'Other']])]));
        $this->assertNull($vendor([]));
    }

    public function test_odoo_turns_pounds_into_kilograms_and_works_without_the_optional_apps(): void
    {
        $r = $this->odoo($this->shirt(['weight' => 10.0, 'weight_uom_name' => 'lb']))->fetch('products', 10)[0];
        $this->assertSame(4.5359, $r['weight']);

        $bare = $this->odoo($this->shirt(), $fake);
        $fake->fields = ['product.product' => [], 'product.template' => []];
        $fake->db['product.product'] = [array_intersect_key($this->shirt(), array_flip(['id', 'name', 'default_code', 'lst_price', 'weight', 'description_sale', 'categ_id', 'type', 'product_tmpl_id']))];
        $r = $bare->fetch('products', 10)[0];
        $this->assertArrayNotHasKey('published', $r, 'no eCommerce app: nothing is known about publishing');
        $this->assertArrayNotHasKey('hs_code', $r);
        $this->assertArrayNotHasKey('description_html', $r);
    }

    public function test_odoo_hands_over_a_picture_file_and_refuses_anything_else(): void
    {
        $odoo = $this->odoo($this->shirt(), $fake);
        foreach ([base64_encode(self::PNG), ['content' => base64_encode(self::PNG), 'filename' => 'my shirt.jpg', 'size' => 20]] as $stored) {
            $fake->db['product.image'] = [['id' => 2, 'image_1920' => $stored]];
            $file = $odoo->mediaFile('product.image:2:image_1920');
            $this->assertSame(['image/png', self::PNG], [$file['mime'], $file['bytes']]);
            $this->assertStringEndsWith('.png', $file['filename']);
        }

        $fake->db['product.image'] = [['id' => 2, 'image_1920' => base64_encode('<svg></svg>')]];
        $this->assertNull($odoo->mediaFile('product.image:2:image_1920'));
        $this->assertNull($odoo->mediaFile('res.users:2:password'), 'only product pictures can be asked for');
    }

    public function test_descriptions_are_cleaned_before_they_reach_a_storefront(): void
    {
        $this->assertSame('<p>Hi <a href="https://x.test/a">there</a> <a>bad</a></p>',
            SafeHtml::clean('<p style="x" onmouseover="y()">Hi <a href="https://x.test/a" onclick="z()">there</a> <a href="javascript:alert(1)">bad</a><img src=x onerror=alert(1)></p><style>p{}</style>'));
        $this->assertNull(SafeHtml::clean('<div data-oe-version="2.0"><br></div>'));
    }

    // ── Shopify ──────────────────────────────────────────────────────────

    private function shopify(): ShopifyConnector
    {
        return new ShopifyConnector(['shop' => 'acme', 'access_token' => 'shpat_x'], ['role' => 'target', 'entities' => ['products']]);
    }

    private function fakeShopify(array $options = []): void
    {
        $options += ['scopes' => ['write_products', 'read_publications', 'write_publications'], 'publishError' => null, 'refuseFiles' => false];
        $this->sent = [];
        $uploads = 0;
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(function (Request $request) use ($options, &$uploads) {
            $url = $request->url();
            $body = $request->isJson() ? $request->data() : [];
            $query = (string) ($body['query'] ?? '');
            $this->sent[] = ['url' => $url, 'query' => $query, 'variables' => (array) ($body['variables'] ?? []), 'token' => $request->hasHeader('X-Shopify-Access-Token')];

            if ($url === self::UPLOAD) {
                return Http::response('', 201);
            }
            if (str_contains($url, 'access_scopes')) {
                return Http::response(['access_scopes' => array_map(fn ($s) => ['handle' => $s], $options['scopes'])]);
            }
            if (str_contains($query, 'stagedUploadsCreate')) {
                $uploads++;

                return Http::response(['data' => ['stagedUploadsCreate' => ['stagedTargets' => [['url' => self::UPLOAD, 'resourceUrl' => self::UPLOAD."/file$uploads", 'parameters' => [['name' => 'key', 'value' => 'k']]]], 'userErrors' => []]]]);
            }
            if (str_contains($query, 'productSet')) {
                $input = $body['variables']['input'];
                if ($options['refuseFiles'] && isset($input['files'])) {
                    return Http::response(['data' => ['productSet' => ['product' => null, 'userErrors' => [['field' => ['input', 'files'], 'message' => 'File is not usable']]]]]);
                }
                $variants = array_map(fn ($v, $i) => ['id' => 'gid://shopify/ProductVariant/'.(70 + $i), 'sku' => $v['sku'], 'inventoryItem' => ['id' => 'gid://shopify/InventoryItem/'.(80 + $i), 'tracked' => true]], $input['variants'], array_keys($input['variants']));

                return Http::response(['data' => ['productSet' => ['product' => ['id' => 'gid://shopify/Product/55', 'variants' => ['nodes' => $variants]], 'userErrors' => []]]]);
            }
            if (str_contains($query, 'publishablePublish')) {
                return $options['publishError']
                    ? Http::response(['errors' => [['message' => $options['publishError']]]])
                    : Http::response(['data' => ['publishablePublish' => ['userErrors' => []]]]);
            }
            if (str_contains($query, 'publications')) {
                return Http::response(['data' => ['publications' => ['nodes' => [['id' => 'gid://shopify/Publication/1', 'name' => 'Point of Sale', 'catalog' => null], ['id' => 'gid://shopify/Publication/2', 'name' => 'Online Store', 'catalog' => null]]]]]);
            }
            if (str_contains($query, 'productVariants')) {
                return Http::response(['data' => ['productVariants' => ['nodes' => []]]]);
            }

            return Http::response([], 500);
        });
    }

    private function pictures(): ProvidesMedia
    {
        return new class implements ProvidesMedia
        {
            public function mediaFile(string $ref): ?array
            {
                // Every picture has its own content, except the one that stands for "the same file again".
                $content = str_contains($ref, 'copy') ? 'product.template:7:image_1920' : $ref;

                return ['filename' => 'p.png', 'mime' => 'image/png', 'bytes' => "\x89PNG\r\n\x1a\n".$content];
            }
        };
    }

    /** @return list<array{url:string,query:string,variables:array<mixed>,token:bool}> */
    private function requests(string $needle): array
    {
        return array_values(array_filter($this->sent, fn ($s) => str_contains($s['query'].' '.$s['url'], $needle)));
    }

    public function test_a_published_product_goes_live_with_its_pictures_and_details(): void
    {
        $record = $this->odoo($this->shirt())->fetch('products', 10)[0];
        $this->fakeShopify();
        $shop = $this->shopify();
        $shop->useMediaFrom($this->pictures());

        $this->assertSame('55', $shop->create('products', $record));

        $input = $this->requests('productSet')[0]['variables']['input'];
        $this->assertSame('ACTIVE', $input['status']);
        $this->assertSame('Acme Textiles', $input['vendor']);
        $this->assertSame('<p>Short Description</p><div>Long <b>Description</b></div>', $input['descriptionHtml']);
        $this->assertSame(['Summer', 'Cotton', 'Clothing'], $input['tags']);
        $this->assertSame(['title' => 'Buy shirts'], $input['seo']);
        $variant = $input['variants'][0];
        $this->assertSame(['650.00', 'CONTINUE'], [$variant['compareAtPrice'], $variant['inventoryPolicy']]);
        $this->assertSame(['554454', 'IN', 'KILOGRAMS', 250.0], [$variant['inventoryItem']['harmonizedSystemCode'], $variant['inventoryItem']['countryCodeOfOrigin'], $variant['inventoryItem']['measurement']['weight']['unit'], (float) $variant['inventoryItem']['measurement']['weight']['value']]);
        $meta = array_column($input['metafields'], 'value', 'key');
        $this->assertSame(['value' => 102, 'unit' => 'CUBIC_METERS'], json_decode($meta['volume'], true));
        $this->assertSame(['5', 'Check the box', 'Only for us'], [$meta['delivery_time_days'], $meta['receipt_note'], $meta['internal_notes']]);
        $this->assertSame(['IMAGE', 'IMAGE', 'EXTERNAL_VIDEO'], array_column($input['files'], 'contentType'));
        $this->assertSame([self::UPLOAD.'/file1', self::UPLOAD.'/file2', 'https://www.youtube.com/watch?v=abc'], array_column($input['files'], 'originalSource'));

        $this->assertCount(2, $uploads = array_filter($this->sent, fn ($s) => $s['url'] === self::UPLOAD));
        foreach ($uploads as $upload) {
            $this->assertFalse($upload['token'], 'the access token never goes to the upload address');
        }
        $this->assertSame(['id' => 'gid://shopify/Product/55', 'input' => [['publicationId' => 'gid://shopify/Publication/2']]], $this->requests('publishablePublish')[0]['variables']);
        $this->assertStringContainsString('Published on your Shopify Online Store', $shop->takeNote('12'));
        $this->assertNull($shop->takeNote('12'));
    }

    public function test_an_unpublished_product_stays_a_draft(): void
    {
        $record = $this->odoo($this->shirt(['is_published' => false, 'hs_code' => '12']))->fetch('products', 10)[0];
        $this->fakeShopify();
        $shop = $this->shopify();
        $shop->useMediaFrom($this->pictures());
        $shop->create('products', $record);

        $input = $this->requests('productSet')[0]['variables']['input'];
        $this->assertSame('DRAFT', $input['status']);
        $this->assertSame('Acme Textiles', $input['vendor']);
        $this->assertArrayNotHasKey('harmonizedSystemCode', $input['variants'][0]['inventoryItem']);
        $this->assertSame([], $this->requests('publish'));
        $this->assertStringContainsString('HS code was not copied', $shop->takeNote('12'));
    }

    public function test_without_publish_permission_the_product_is_kept_and_the_visitor_is_told(): void
    {
        $this->fakeShopify(['publishError' => 'Access denied for publishablePublish field. Required access: `write_publications` access scope.']);
        $shop = $this->shopify();

        $this->assertSame('55', $shop->create('products', ['source_ref' => '1', 'sku' => 'A', 'name' => 'A', 'price' => 1, 'published' => true]));
        $this->assertStringContainsString('read_publications and write_publications', $shop->takeNote('1'));
    }

    public function test_pictures_shopify_refuses_do_not_stop_the_product(): void
    {
        $this->fakeShopify(['refuseFiles' => true]);
        $shop = $this->shopify();
        $shop->useMediaFrom($this->pictures());

        $this->assertSame('55', $shop->create('products', ['source_ref' => '1', 'sku' => 'A', 'name' => 'A', 'price' => 1, 'media' => [['ref' => 'product.image:2:image_1920']]]));
        $this->assertCount(2, $this->requests('productSet'));
        $this->assertStringContainsString('pictures were not copied: File is not usable', $shop->takeNote('1'));
    }

    public function test_the_same_picture_held_twice_is_copied_once(): void
    {
        $this->fakeShopify();
        $shop = $this->shopify();
        $shop->useMediaFrom($this->pictures());
        $shop->create('products', ['source_ref' => '1', 'sku' => 'A', 'name' => 'A', 'price' => 1, 'media' => [
            ['ref' => 'product.template:7:image_1920'], ['ref' => 'product.image:copy:image_1920'], ['ref' => 'product.image:5:image_1920'],
        ]]);

        $this->assertCount(2, $this->requests('productSet')[0]['variables']['input']['files']);
        $this->assertCount(2, array_filter($this->sent, fn ($s) => $s['url'] === self::UPLOAD));
    }

    public function test_variants_keep_their_own_volume_and_picture(): void
    {
        $this->fakeShopify();
        $shop = $this->shopify();
        $shop->useMediaFrom($this->pictures());
        $variant = fn (string $ref, string $size) => ['source_ref' => $ref, 'sku' => "T-$size", 'name' => "Tee - $size", 'price' => 5, 'published' => false,
            'volume' => ['value' => 2.0, 'unit' => 'CUBIC_METERS'], 'media' => [['ref' => 'product.template:7:image_1920']],
            'variant_media' => ['ref' => "product.product:$ref:image_variant_1920"],
            'group' => ['ref' => 'odoo:7', 'title' => 'Tee', 'size' => 2, 'options' => ['Size' => $size]]];

        $shop->createGroup([$variant('1', 'S'), $variant('2', 'M')]);

        $input = $this->requests('productSet')[0]['variables']['input'];
        $this->assertCount(3, $input['files'], 'the shared picture once, and one per variant');
        $this->assertSame([self::UPLOAD.'/file2', self::UPLOAD.'/file3'], array_map(fn ($v) => $v['file']['originalSource'], $input['variants']));
        $this->assertSame(['volume', 'volume'], array_map(fn ($v) => $v['metafields'][0]['key'], $input['variants']));
        $this->assertSame('DRAFT', $input['status']);
    }

    public function test_the_dry_run_says_which_products_will_go_live(): void
    {
        $records = [['source_ref' => '1', 'sku' => 'A', 'name' => 'A', 'published' => true], ['source_ref' => '2', 'sku' => 'B', 'name' => 'B', 'published' => false]];

        $this->fakeShopify();
        $plan = $this->shopify()->plan('products', $records);
        $this->assertStringContainsString('shoppers can see it', $plan['1']['add_note']);
        $this->assertArrayNotHasKey('add_note', $plan['2']);

        $this->fakeShopify(['scopes' => ['write_products']]);
        $this->assertStringContainsString('cannot be added to your Online Store', $this->shopify()->plan('products', $records)['1']['add_note']);
    }
}
