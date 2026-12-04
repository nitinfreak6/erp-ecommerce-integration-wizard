<?php

namespace Tests\Feature;

use App\Connectors\Contracts\MatchesCategories;
use App\Connectors\Contracts\ProvidesCategoryGroups;
use App\Connectors\Shopify\ShopifyConnector;
use App\Models\Lead;
use App\Models\Platform;
use App\Models\SyncSession;
use App\Models\User;
use App\Services\SyncEngine;
use Database\Seeders\PlatformSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\FakeConnector;
use Tests\Support\FakeOdoo;
use Tests\TestCase;

/** A pretend pair that both sides of category matching can be tried with. */
class CategoryFakeConnector extends FakeConnector implements MatchesCategories, ProvidesCategoryGroups
{
    public const SHIRTS = 'gid://shopify/TaxonomyCategory/aa-1-13-7';

    public const CLOTHING = 'gid://shopify/TaxonomyCategory/aa-1';

    /** @var array<string,array<mixed>> the mapping the target was last asked to plan with */
    public static array $plannedWith = [];

    public function mainCategories(): array
    {
        return [['id' => 'gid://shopify/TaxonomyCategory/aa', 'name' => 'Apparel & Accessories']];
    }

    public function searchCategories(string $words): array
    {
        return stripos('Apparel & Accessories > Clothing Tops > Shirts', $words) === false ? [] : [['id' => self::SHIRTS, 'name' => 'Apparel & Accessories > Clothing Tops > Shirts']];
    }

    public function categoryNames(array $ids): array
    {
        return array_intersect_key([self::SHIRTS => 'Apparel & Accessories > Clothing Tops > Shirts', self::CLOTHING => 'Apparel & Accessories > Clothing'], array_flip($ids));
    }

    public function plan(string $entity, array $records, array $mapping = []): array
    {
        self::$plannedWith = $mapping;

        return parent::plan($entity, $records, $mapping);
    }
}

class CategoryMatchTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Lead $lead;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PlatformSeeder::class);
        FakeConnector::reset();
        CategoryFakeConnector::$plannedWith = [];
        config(['connectors.platforms.odoo.connector' => CategoryFakeConnector::class, 'connectors.platforms.shopify.connector' => CategoryFakeConnector::class]);
        Platform::where('slug', 'shopify')->update(['status' => Platform::STATUS_ACTIVE]);

        $this->user = User::create(['name' => 'Sam Lee', 'email' => 'sam@acme.test', 'company' => 'Acme', 'job_title' => 'COO']);
        $this->user->forceFill(['email_verified_at' => now(), 'web_session_token' => 'tok'])->save();
        $this->lead = Lead::create(['user_id' => $this->user->id, 'name' => 'Sam Lee', 'email' => 'sam@acme.test', 'company' => 'Acme', 'job_title' => 'COO', 'status' => 'new']);
    }

    private function product(int $i, ?array $group, ?string $sku = null): array
    {
        return array_filter(['source_ref' => (string) $i, 'sku' => $sku ?? "SKU-$i", 'name' => "Product $i", 'price' => 5.0, 'category_match' => $group], fn ($v) => $v !== null);
    }

    /** @param array<string,string> $path key => name, the main category first */
    private static function at(array $path, string $kind = 'category'): array
    {
        return ['kind' => $kind, 'path' => array_map(fn ($key, $name) => ['key' => $key, 'name' => $name], array_keys($path), array_values($path))];
    }

    private function catalogue(): void
    {
        $goods = self::at(['cat:1' => 'Goods']);
        $web = self::at(['web:4' => 'Clothing', 'web:9' => 'Shirts'], 'website');
        FakeConnector::$data = ['products' => [
            $this->product(1, $goods), $this->product(2, $goods), $this->product(3, $web),
            $this->product(4, self::at(['cat:2' => 'Donations']), ''),   // cannot be copied
            $this->product(5, self::at(['cat:3' => 'Old stuff'])),        // already in the target
            $this->product(6, null),
            $this->product(7, self::at(['cat:4' => 'Beyond the choice'])),
        ]];
        FakeConnector::$existing = ['SKU-5'];
    }

    private function sessionAtStep5(): SyncSession
    {
        $session = SyncSession::create(['user_id' => $this->user->id, 'lead_id' => $this->lead->id,
            'source_platform_id' => Platform::where('slug', 'odoo')->value('id'), 'target_platform_id' => Platform::where('slug', 'shopify')->value('id'),
            'entities' => ['products'], 'current_step' => 5, 'last_activity_at' => now()]);
        $session->forceFill(['source_credentials' => ['host' => 'https://a.test', 'token' => 'good-token'], 'target_credentials' => ['host' => 'https://b.test', 'token' => 'good-token'],
            'source_verified_at' => now(), 'target_verified_at' => now()])->save();
        $this->actingAs($this->user)->withSession(['wizard_token' => 'tok', 'wizard_sessions' => [$session->uuid]]);

        return $session;
    }

    private function choose(SyncSession $session, int $products = 6): \Illuminate\Testing\TestResponse
    {
        return $this->post(route('wizard.select', $session), ['counts' => ['products' => $products]]);
    }

    public function test_after_the_records_the_visitor_matches_only_the_groups_of_new_products(): void
    {
        $this->catalogue();
        $session = $this->sessionAtStep5();

        $this->choose($session)->assertRedirect(route('wizard.categories', $session));
        $this->get(route('wizard.categories', $session))->assertOk()
            ->assertSee('Match your categories')
            ->assertSeeInOrder(['Odoo category', 'Shopify category', 'title="Product 1, Product 2"', 'Goods', '(2 products)', 'Select category',
                'Clothing', '(1 product)', 'Website category', 'Select category', 'Set sub-categories separately (1)', 'Shirts', 'Same as Clothing'], false)
            ->assertDontSee('Donations')->assertDontSee('Old stuff')->assertDontSee('Beyond the choice')
            ->assertSee('data-category-box', false)->assertSee('placeholder="Search categories"', false);
        $this->assertSame(['cat:1', 'web:4'], array_column($session->fresh()->selection['category_groups'], 'key'));
    }

    public function test_a_match_is_saved_with_the_name_the_target_gives_and_used_by_the_dry_run(): void
    {
        $this->catalogue();
        $session = $this->sessionAtStep5();
        $this->choose($session);
        $this->get(route('wizard.categories', $session));

        $this->post(route('wizard.categories.save', $session), ['categories' => [0 => CategoryFakeConnector::SHIRTS, 1 => '', 7 => 'gid://shopify/TaxonomyCategory/zz']])
            ->assertSessionHasNoErrors()->assertRedirect(route('wizard.step', [$session, 6]));

        $this->assertSame(['cat:1' => ['id' => CategoryFakeConnector::SHIRTS, 'name' => 'Apparel & Accessories > Clothing Tops > Shirts']], $session->fresh()->mapping['categories']);
        $this->get(route('wizard.step', [$session, 6]))->assertOk()
            ->assertSeeInOrder(['Category matches', 'Goods', 'Apparel &amp; Accessories &gt; Clothing Tops &gt; Shirts', 'Clothing', 'No Shopify category'], false)
            ->assertDontSee('except below')
            ->assertSee('Change category matches');

        $this->post(route('wizard.dryrun', $session));
        $this->assertSame(CategoryFakeConnector::SHIRTS, CategoryFakeConnector::$plannedWith['categories']['cat:1']['id']);
    }

    public function test_a_main_category_lists_the_sub_categories_its_new_products_are_in(): void
    {
        $men = ['cat:10' => 'Clothing', 'cat:11' => 'Men'];
        FakeConnector::$data = ['products' => [
            $this->product(1, self::at($men + ['cat:12' => 'Shirts'])),
            $this->product(2, self::at(['cat:10' => 'Clothing'])),
            $this->product(3, self::at($men)),
            $this->product(4, self::at(['cat:10' => 'Clothing', 'cat:13' => 'Kids', 'cat:14' => 'Caps'])),
            $this->product(5, self::at($men + ['cat:12' => 'Shirts'])),
        ]];
        $session = $this->sessionAtStep5();
        $this->choose($session, 5);
        $this->get(route('wizard.categories', $session))->assertOk()->assertSee('Set sub-categories separately (3)')
            ->assertDontSee('<details class="group mt-2"  open', false);

        $group = $session->fresh()->selection['category_groups'][0];
        $this->assertSame([0, 'cat:10', 'Clothing', 5], [$group['row'], $group['key'], $group['label'], $group['count']], 'everything under it is counted');
        // "above" is the row each one follows when empty: Kids has no products of its own, so Caps follows the main one.
        $this->assertSame([
            ['row' => 1, 'key' => 'cat:14', 'label' => 'Kids / Caps', 'above' => 'Clothing', 'count' => 1],
            ['row' => 2, 'key' => 'cat:11', 'label' => 'Men', 'above' => 'Clothing', 'count' => 1],
            ['row' => 3, 'key' => 'cat:12', 'label' => 'Men / Shirts', 'above' => 'Men', 'count' => 2],
        ], $group['subs']);

        $this->post(route('wizard.categories.save', $session), ['categories' => [3 => CategoryFakeConnector::SHIRTS]])->assertSessionHasNoErrors();
        $this->assertSame(['cat:12'], array_keys($session->fresh()->mapping['categories']));
        $this->get(route('wizard.step', [$session, 6]))->assertOk()
            ->assertSeeInOrder(['Category matches', 'Clothing', 'No Shopify category, except below', 'Men / Shirts', 'Apparel &amp; Accessories &gt; Clothing Tops &gt; Shirts'], false)
            ->assertDontSee('Kids / Caps');

        $this->post(route('wizard.categories.save', $session), ['categories' => [0 => CategoryFakeConnector::CLOTHING, 3 => CategoryFakeConnector::SHIRTS]]);
        $this->assertSame(['cat:10', 'cat:12'], array_keys($session->fresh()->mapping['categories']));
        // A saved sub-category choice opens the list again.
        $this->get(route('wizard.categories', $session))->assertOk()->assertSee('<details class="group mt-2"  open', false);
    }

    public function test_an_id_the_target_does_not_know_is_refused(): void
    {
        $this->catalogue();
        $session = $this->sessionAtStep5();
        $this->choose($session);
        $this->get(route('wizard.categories', $session));

        $this->from(route('wizard.categories', $session))->post(route('wizard.categories.save', $session), ['categories' => [0 => 'gid://shopify/Product/1']])
            ->assertSessionHasErrors(['categories.0' => 'Pick a category from the list.']);
        $this->assertArrayNotHasKey('categories', (array) $session->fresh()->mapping);
    }

    public function test_matches_come_back_when_the_records_are_chosen_again_and_changing_them_needs_a_new_dry_run(): void
    {
        $this->catalogue();
        $session = $this->sessionAtStep5();
        $this->choose($session);
        $this->get(route('wizard.categories', $session));
        $this->post(route('wizard.categories.save', $session), ['categories' => [0 => CategoryFakeConnector::SHIRTS]]);
        $this->post(route('wizard.dryrun', $session));
        $before = app(SyncEngine::class)->fingerprint($session->fresh());

        $this->choose($session, 3);
        $this->get(route('wizard.categories', $session))->assertOk()
            ->assertSee('value="'.CategoryFakeConnector::SHIRTS.'"', false)
            // The closed box shows the short name; the whole path is there on hover.
            ->assertSee('title="Apparel &amp; Accessories &gt; Clothing Tops &gt; Shirts"', false)
            ->assertSeeInOrder(['data-category-text class="truncate ">Shirts</span>'], false);

        $this->post(route('wizard.categories.save', $session), ['categories' => [0 => '', 1 => '']]);
        $this->assertArrayNotHasKey('categories', (array) $session->fresh()->mapping, 'emptied');
        $this->assertNull($session->fresh()->selection['dry_run_hash']);
        $this->assertNotSame($before, app(SyncEngine::class)->fingerprint($session->fresh()));
    }

    public function test_there_is_no_matching_screen_when_there_is_nothing_to_match(): void
    {
        FakeConnector::$data = ['products' => FakeConnector::products(2)];   // no groups
        $session = $this->sessionAtStep5();
        $this->choose($session, 2);
        $this->get(route('wizard.categories', $session))->assertRedirect(route('wizard.step', [$session, 6]));
    }

    public function test_systems_without_categories_go_straight_to_review(): void
    {
        config(['connectors.platforms.odoo.connector' => FakeConnector::class, 'connectors.platforms.shopify.connector' => FakeConnector::class]);
        $this->catalogue();
        $session = $this->sessionAtStep5();

        $this->choose($session)->assertRedirect(route('wizard.step', [$session, 6]));
        $this->get(route('wizard.step', [$session, 6]))->assertOk()->assertDontSee('Category matches');
    }

    public function test_the_search_answers_only_its_own_visitor(): void
    {
        $this->catalogue();
        $session = $this->sessionAtStep5();
        $this->getJson(route('wizard.categories.search', $session).'?q=shirt')->assertNotFound();   // records not chosen yet
        $this->choose($session);

        $this->getJson(route('wizard.categories.search', $session).'?q=shirt')->assertOk()
            ->assertJsonPath('categories.0.id', CategoryFakeConnector::SHIRTS);
        $this->getJson(route('wizard.categories.search', $session).'?q=zzzz')->assertOk()->assertExactJson(['categories' => []]);
        $this->getJson(route('wizard.categories.search', $session).'?q=s')->assertStatus(422);
        // A dropdown that has just been opened: nothing typed, so the main categories.
        $this->getJson(route('wizard.categories.search', $session).'?q=')->assertOk()
            ->assertExactJson(['categories' => [['id' => 'gid://shopify/TaxonomyCategory/aa', 'name' => 'Apparel & Accessories']]]);

        $other = User::create(['name' => 'Eve', 'email' => 'eve@other.test', 'company' => 'Other', 'job_title' => 'x']);
        $other->forceFill(['email_verified_at' => now(), 'web_session_token' => 'tok2'])->save();
        $this->actingAs($other)->withSession(['wizard_token' => 'tok2'])->getJson(route('wizard.categories.search', $session).'?q=shirt')->assertNotFound();
        $this->get(route('wizard.categories', $session))->assertNotFound();
        $this->post(route('wizard.categories.save', $session), [])->assertNotFound();
    }

    // ── The real connectors ──────────────────────────────────────────────

    /** One product.product row: its product category, and website categories in the order Odoo gives them. */
    private function odooRow(int $id, array|false $category, array $web = []): array
    {
        return ['id' => $id, 'name' => "P$id", 'default_code' => "S$id", 'categ_id' => $category, 'public_categ_ids' => $web, 'product_tmpl_id' => [$id, "P$id"]];
    }

    private function tree(int $id, string $name, string $path): array
    {
        return ['id' => $id, 'name' => $name, 'parent_path' => $path];
    }

    public function test_odoo_gives_the_path_from_the_main_category_down(): void
    {
        $odoo = FakeOdoo::connector([
            'product.product' => [
                $this->odooRow(1, [1, 'Goods'], [9, 4]),
                $this->odooRow(2, [22, 'Clothing / Men / Shirts']),
                $this->odooRow(3, false),
            ],
            'product.template' => [],
            'product.public.category' => [$this->tree(4, 'Sale', '4/'), $this->tree(9, 'Shirts', '5/9/'), $this->tree(5, 'Clothing', '5/')],
            'product.category' => [$this->tree(1, 'Goods', '1/'), $this->tree(20, 'Clothing', '20/'), $this->tree(21, 'Men', '20/21/'), $this->tree(22, 'Shirts', '20/21/22/')],
        ], $fake);
        $fake->fields = ['product.product' => ['public_categ_ids']];

        $rows = $odoo->fetch('products', 10);

        // Several website categories: the first one only, under its main category.
        $this->assertSame(self::at(['web:5' => 'Clothing', 'web:9' => 'Shirts'], 'website'), $rows[0]['category_match']);
        $this->assertSame(self::at(['cat:20' => 'Clothing', 'cat:21' => 'Men', 'cat:22' => 'Shirts']), $rows[1]['category_match']);
        $this->assertArrayNotHasKey('category_match', $rows[2]);
        $this->assertSame('Goods', $rows[0]['category'], 'the product type stays the Odoo category');
    }

    public function test_the_containers_odoo_makes_itself_are_not_main_categories(): void
    {
        $odoo = FakeOdoo::connector([
            'product.product' => [$this->odooRow(1, [3, 'x']), $this->odooRow(2, [4, 'x']), $this->odooRow(3, [2, 'x']), $this->odooRow(4, [1, 'All']), $this->odooRow(5, [5, 'x'])],
            'product.template' => [],
            'product.category' => [
                $this->tree(1, 'All', '1/'), $this->tree(2, 'Saleable', '1/2/'), $this->tree(3, 'Furniture', '1/2/3/'),
                $this->tree(4, 'Chairs', '1/2/3/4/'), $this->tree(5, 'Expenses', '1/5/'),
            ],
        ]);

        $paths = array_map(fn ($r) => array_column($r['category_match']['path'], 'name'), $odoo->fetch('products', 10));

        $this->assertSame([['Furniture'], ['Furniture', 'Chairs'], ['Saleable'], ['All'], ['Expenses']], $paths);
    }

    public function test_without_the_category_tree_each_category_stands_on_its_own(): void
    {
        // product.category cannot be read here.
        $odoo = FakeOdoo::connector(['product.product' => [$this->odooRow(1, [7, 'Clothing / Shirts'])], 'product.template' => []]);

        $this->assertSame(self::at(['cat:7' => 'Clothing / Shirts']), $odoo->fetch('products', 10)[0]['category_match']);
    }

    public function test_a_choice_covers_what_is_under_it_until_something_nearer_is_chosen(): void
    {
        $shop = new ShopifyConnector(['shop' => 'acme', 'access_token' => 't'], ['role' => 'target', 'entities' => ['products']]);
        $matched = new \ReflectionMethod($shop, 'matchedCategory');
        $shirt = ['category_match' => self::at(['cat:1' => 'Clothing', 'cat:2' => 'Men', 'cat:3' => 'Shirts'])];
        $choices = fn (string ...$keys) => ['categories' => array_combine($keys, array_map(fn ($k) => ['id' => $k, 'name' => $k], $keys))];
        $for = fn (array $mapping) => $matched->invoke($shop, $shirt, $mapping)['id'] ?? null;

        $this->assertSame('cat:1', $for($choices('cat:1')), 'the main choice covers it');
        $this->assertSame('cat:2', $for($choices('cat:1', 'cat:2')), 'the nearer one wins');
        $this->assertSame('cat:3', $for($choices('cat:1', 'cat:2', 'cat:3')), 'its own wins over all');
        $this->assertNull($for($choices('cat:9')));
        $this->assertNull($for([]));
        $this->assertNull($matched->invoke($shop, [], $choices('cat:1')), 'a record without categories');
    }

    public function test_shopify_sets_the_matched_category_and_keeps_the_product_type(): void
    {
        $sent = [];
        Http::swap(new Factory());
        Http::fake(function (Request $request) use (&$sent) {
            $query = (string) ($request->data()['query'] ?? '');
            $sent[] = $request->data();
            if (str_contains($query, 'taxonomy')) {
                return Http::response(['data' => ['taxonomy' => ['categories' => ['nodes' => [['id' => CategoryFakeConnector::SHIRTS, 'fullName' => 'Apparel > Shirts']]]]]]);
            }
            if (str_contains($query, 'nodes(ids:')) {
                return Http::response(['data' => ['nodes' => [['id' => CategoryFakeConnector::SHIRTS, 'fullName' => 'Apparel > Shirts'], null]]]);
            }
            if (str_contains($query, 'productVariants')) {
                return Http::response(['data' => ['productVariants' => ['nodes' => []]]]);
            }

            return Http::response(['data' => ['productSet' => ['product' => ['id' => 'gid://shopify/Product/1'], 'userErrors' => []]]]);
        });
        $shop = new ShopifyConnector(['shop' => 'acme', 'access_token' => 't'], ['role' => 'target', 'entities' => ['products']]);

        $this->assertSame([['id' => CategoryFakeConnector::SHIRTS, 'name' => 'Apparel > Shirts']], $shop->mainCategories());
        $this->assertStringNotContainsString('search:', end($sent)['query'], 'the main categories are not a search');
        $this->assertSame([['id' => CategoryFakeConnector::SHIRTS, 'name' => 'Apparel > Shirts']], $shop->searchCategories('shirt'));
        $this->assertSame([CategoryFakeConnector::SHIRTS => 'Apparel > Shirts'], $shop->categoryNames([CategoryFakeConnector::SHIRTS, 'gid://shopify/Product/1', 'gid://shopify/TaxonomyCategory/zz-9']));
        $this->assertNotContains('gid://shopify/Product/1', end($sent)['variables']['ids'], 'only category ids are asked about');

        $record = ['source_ref' => '1', 'sku' => 'A', 'name' => 'A', 'price' => 1, 'category' => 'Goods', 'category_match' => self::at(['cat:1' => 'Goods'])];
        $other = ['source_ref' => '2', 'sku' => 'B', 'name' => 'B', 'price' => 1, 'category' => 'Food', 'category_match' => self::at(['cat:2' => 'Food'])];
        $mapping = ['categories' => ['cat:1' => ['id' => CategoryFakeConnector::SHIRTS, 'name' => 'Apparel > Shirts']]];

        $plan = $shop->plan('products', [$record, $other], $mapping);
        $this->assertSame('Shopify category: Apparel > Shirts.', $plan['1']['add_note']);
        $this->assertArrayNotHasKey('add_note', $plan['2']);

        $shop->create('products', $record, $mapping);
        $this->assertSame([CategoryFakeConnector::SHIRTS, 'Goods'], [end($sent)['variables']['input']['category'], end($sent)['variables']['input']['productType']]);
        $shop->create('products', $other, $mapping);
        $this->assertArrayNotHasKey('category', end($sent)['variables']['input'], 'left empty: no category is set');
    }
}
