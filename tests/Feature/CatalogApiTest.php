<?php

namespace Tests\Feature;

use App\Services\CatalogImageSearch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CatalogApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('dolibarr.url', 'http://erp.test/api/index.php');
        config()->set('dolibarr.key', 'test-key');
        config()->set('shop', [
            'profit_percentage' => 25,
            'usd_iqd_rate' => 1320,
            'rounding_increment' => 250,
            'cost_currency' => 'USD',
            'hide_out_of_stock' => true,
            'low_stock_threshold' => 5,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function erpProduct(array $overrides = []): array
    {
        return array_merge([
            'id' => '15752',
            'ref' => 'DS3200GS',
            'label' => 'DS3200GS',
            'status' => '1',
            'description' => 'SHOCK ABSORBER',
            'note_public' => '',
            'cost_price' => 24.01,
            'pmp' => '20.00000000',
            'price' => '30.00000000',
            'stock_reel' => 12,
        ], $overrides);
    }

    public function test_it_returns_products_priced_in_iqd(): void
    {
        Http::fake(['erp.test/*' => Http::response([$this->erpProduct()])]);

        $response = $this->getJson('/api/products?limit=1');

        $response->assertOk()
            ->assertJsonPath('currency', 'IQD')
            ->assertJsonPath('data.0.ref', 'DS3200GS')
            ->assertJsonPath('data.0.label', 'DS3200GS')
            ->assertJsonPath('data.0.price', 39750)
            ->assertJsonPath('data.0.currency', 'IQD')
            ->assertJsonPath('data.0.stock_status', 'in_stock')
            ->assertJsonPath('data.0.is_sellable', true);
    }

    public function test_search_logs_snapshot_the_returned_parts_for_guests_even_on_cache_hits(): void
    {
        Http::fake(['erp.test/*' => Http::response([$this->erpProduct()])]);
        $this->getJson('/api/products?q=DS3200GS')->assertOk();
        $this->getJson('/api/products?q=DS3200GS')->assertOk();
        $this->assertDatabaseCount('search_logs', 2);
        $log = DB::table('search_logs')->first();
        $this->assertNull($log->user_id);
        $this->assertSame(1, $log->result_count);
        $this->assertSame('DS3200GS', json_decode($log->results, true)[0]['ref']);
        $this->assertArrayNotHasKey('dealer_price', json_decode($log->results, true)[0]);
    }

    public function test_it_asks_the_erp_to_exclude_unpriceable_and_out_of_stock_parts(): void
    {
        Http::fake(['erp.test/*' => Http::response([])]);

        $this->getJson('/api/products')->assertOk();

        Http::assertSent(function (Request $request): bool {
            $filters = $request->data()['sqlfilters'] ?? '';

            return str_contains($filters, '(t.cost_price:>:0)')
                && str_contains($filters, '(t.stock:>:0)');
        });
    }

    public function test_a_search_term_is_sent_to_the_erp_as_a_ref_or_label_filter(): void
    {
        Http::fake(['erp.test/*' => Http::response([])]);

        $this->getJson('/api/products?q=BS012')->assertOk();

        Http::assertSent(fn (Request $request): bool => str_contains(
            $request->data()['sqlfilters'] ?? '',
            "((t.ref:like:'%BS012%') or (t.label:like:'%BS012%'))",
        ));
    }

    public function test_storefront_search_ranks_exact_references_and_searches_translations(): void
    {
        Http::fake(['erp.test/*' => Http::response([
            $this->erpProduct(['id' => '15753', 'ref' => 'DS3200GS-KIT']),
            $this->erpProduct(['label' => 'ممتص صدمات', 'multilangs' => [
                'en_US' => ['label' => 'Shock absorber'],
                'ku_IQ' => ['label' => 'هەڵمژی شۆک'],
            ]]),
        ])]);

        $this->getJson('/api/products?'.http_build_query(['q' => 'DS3200GS', 'sort' => 'featured', 'locale' => 'en']))
            ->assertOk()
            ->assertJsonPath('data.0.ref', 'DS3200GS')
            ->assertJsonPath('data.0.name', 'Shock absorber')
            ->assertJsonPath('data.1.ref', 'DS3200GS-KIT');

        $this->getJson('/api/products?q=DS-3200GS&sort=featured')->assertOk()
            ->assertJsonPath('data.0.ref', 'DS3200GS');

        $this->getJson('/api/products?'.http_build_query(['q' => 'هەڵمژی', 'sort' => 'featured', 'locale' => 'ar']))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'ممتص صدمات');
    }

    public function test_ai_search_uses_openrouter_terms_to_find_real_catalog_items(): void
    {
        config()->set(['services.openrouter.key' => 'fake-key', 'services.openrouter.model' => 'test/model']);
        Http::fake([
            'https://openrouter.ai/api/v1/chat/completions' => Http::response([
                'choices' => [['message' => ['content' => '{"terms":["front brake pads"]}']]],
            ]),
            'erp.test/*' => Http::response([
                $this->erpProduct(['ref' => 'PAD-1', 'label' => 'Front brake pads']),
                $this->erpProduct(['id' => '15753', 'ref' => 'PAD-2', 'label' => 'Rear brake pads']),
            ]),
        ]);

        $url = '/api/products?'.http_build_query(['q' => 'pads for the brakes up front', 'sort' => 'featured']);
        $this->getJson($url)->assertOk()->assertJsonCount(0, 'data');
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $this->getJson($url.'&ai=1')->assertOk()
                ->assertJsonPath('ai_expanded', true)
                ->assertJsonCount(1, 'data')
                ->assertJsonPath('data.0.ref', 'PAD-1');
        }

        $requests = Http::recorded(static fn (Request $request): bool => str_starts_with($request->url(), 'https://openrouter.ai/'));
        $this->assertCount(1, $requests);
        $request = $requests->first()[0];
        $this->assertTrue($request->hasHeader('Authorization', 'Bearer fake-key'));
        $this->assertSame('pads for the brakes up front', $request['messages'][1]['content']);
    }

    public function test_ai_search_falls_back_to_keyword_results_when_the_provider_fails(): void
    {
        config()->set(['services.openrouter.key' => 'fake-key', 'services.openrouter.model' => 'test/model']);
        Http::fake([
            'https://openrouter.ai/api/v1/chat/completions' => Http::response([], 503),
            'erp.test/*' => Http::response([$this->erpProduct()]),
        ]);

        $this->getJson('/api/products?q=DS3200GS&sort=featured&ai=1')->assertOk()
            ->assertJsonPath('ai_expanded', false)
            ->assertJsonPath('data.0.ref', 'DS3200GS');
    }

    public function test_uploaded_photo_ranks_catalog_products_by_image_similarity(): void
    {
        config()->set(['services.openrouter.key' => 'fake-key', 'services.openrouter.image_model' => 'test/photo-'.uniqid()]);
        $target = array_pad([1.0, 0.0], 768, 0.0);
        $other = array_pad([0.0, 1.0], 768, 0.0);
        Http::fake([
            'https://openrouter.ai/api/v1/embeddings' => Http::sequence()
                ->push(['data' => [['embedding' => $target]]])
                ->push(['data' => [['embedding' => $other]]])
                ->push(['data' => [['embedding' => $target]]]),
            'erp.test/*' => Http::response([
                $this->erpProduct(['id' => '15753', 'ref' => 'OTHER']),
                $this->erpProduct(['ref' => 'TARGET']),
            ]),
        ]);

        $search = app(CatalogImageSearch::class);
        $photo = UploadedFile::fake()->image('unlabeled.png', 32, 32);
        $jpeg = $search->thumbnail($photo->get());
        try {
            $search->indexBatch([
                ['id' => 15752, 'ref' => 'TARGET', 'jpeg' => $jpeg],
                ['id' => 15753, 'ref' => 'OTHER', 'jpeg' => $jpeg],
            ]);
            $this->postJson('/api/products/image-search', ['image' => $photo])->assertOk()
                ->assertJsonPath('data.0.ref', 'TARGET')
                ->assertJsonPath('data.1.ref', 'OTHER');
            Http::assertSent(static fn (Request $request): bool => $request->url() === 'https://openrouter.ai/api/v1/embeddings'
                && str_starts_with($request['input'][0]['content'][0]['image_url']['url'], 'data:image/jpeg;base64,'));
        } finally {
            File::deleteDirectory($search->directory());
        }
    }

    public function test_storefront_price_sort_uses_sale_prices_across_erp_pages(): void
    {
        $firstBatch = array_map(fn (int $id): array => $this->erpProduct(['id' => (string) $id, 'ref' => 'PART-'.$id]), range(201, 2));
        Http::fake([
            'erp.test/api/index.php/products?*' => fn (Request $request) => Http::response(
                (int) $request->data()['page'] === 0 ? $firstBatch : [$this->erpProduct(['id' => '1', 'ref' => 'SALE-1'])],
            ),
            'erp.test/*' => Http::response([], 404),
        ]);
        DB::table('product_overrides')->insert(['erp_product_id' => 1, 'sale_price' => 2000]);

        $this->getJson('/api/products?limit=1&sort=price-asc')
            ->assertOk()
            ->assertJsonPath('data.0.ref', 'SALE-1')
            ->assertJsonPath('data.0.sale_price', 2000)
            ->assertJsonPath('has_more', true);

        $this->getJson('/api/products?limit=1&sort=price-asc&page=1')
            ->assertOk()
            ->assertJsonPath('data.0.ref', 'PART-201');
    }

    public function test_a_brand_is_sent_to_the_erp_as_a_category(): void
    {
        Http::fake(['erp.test/*' => Http::response([])]);

        $this->getJson('/api/products?brand=10')->assertOk();

        Http::assertSent(fn (Request $request): bool => ($request->data()['category'] ?? null) == 10);
    }

    public function test_quote_characters_cannot_break_out_of_the_erp_filter(): void
    {
        Http::fake(['erp.test/*' => Http::response([])]);

        // Rejected by validation before it can reach the ERP at all.
        $this->getJson('/api/products?q='.urlencode("a') or (1:=:1"))->assertStatus(422);

        Http::assertNothingSent();
    }

    public function test_it_hides_a_part_the_erp_reports_as_out_of_stock(): void
    {
        Http::fake(['erp.test/*' => Http::response([
            $this->erpProduct(['stock_reel' => 0, 'stock_warehouse' => []]),
        ])]);

        $this->getJson('/api/products')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_it_hides_a_part_that_has_no_cost_to_price_from(): void
    {
        Http::fake(['erp.test/*' => Http::response([
            $this->erpProduct(['cost_price' => 0, 'pmp' => '0.00000000']),
        ])]);

        $this->getJson('/api/products')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_low_stock_is_flagged_separately_from_in_stock(): void
    {
        Http::fake(['erp.test/*' => Http::response([$this->erpProduct(['stock_reel' => 3])])]);

        $this->getJson('/api/products')
            ->assertOk()
            ->assertJsonPath('data.0.stock_status', 'low_stock');
    }

    public function test_it_prefers_a_real_name_over_a_label_that_repeats_the_reference(): void
    {
        Http::fake(['erp.test/*' => Http::response([
            $this->erpProduct(['label' => 'DS3200GS', 'note_public' => 'SHOCK ABSORBER']),
        ])]);

        $this->getJson('/api/products')
            ->assertOk()
            ->assertJsonPath('data.0.name', 'SHOCK ABSORBER');
    }

    public function test_a_genuine_label_is_used_as_the_name(): void
    {
        Http::fake(['erp.test/*' => Http::response([
            $this->erpProduct(['label' => 'بوش طبلة اسفل رام']),
        ])]);

        $this->getJson('/api/products')
            ->assertOk()
            ->assertJsonPath('data.0.name', 'بوش طبلة اسفل رام');
    }

    public function test_a_part_with_no_usable_text_falls_back_to_its_reference(): void
    {
        Http::fake(['erp.test/*' => Http::response([
            $this->erpProduct(['label' => 'DS3200GS', 'note_public' => '', 'description' => '']),
        ])]);

        $this->getJson('/api/products')
            ->assertOk()
            ->assertJsonPath('data.0.name', 'DS3200GS');
    }

    public function test_has_more_is_false_once_a_short_page_comes_back(): void
    {
        Http::fake(['erp.test/*' => Http::response([$this->erpProduct()])]);

        $this->getJson('/api/products?limit=50')
            ->assertOk()
            ->assertJsonPath('has_more', false);
    }

    /**
     * Every visitor asks for the same first pages, and each one costs the ERP
     * the better part of a second.
     */
    public function test_a_catalog_page_is_fetched_from_the_erp_once_a_minute(): void
    {
        Http::fake(['erp.test/*' => Http::response([$this->erpProduct()])]);
        $catalogRequests = fn (): int => Http::recorded(fn (Request $request): bool => str_contains($request->url(), '/products?'))->count();

        $this->getJson('/api/products?limit=1')->assertOk();
        $this->getJson('/api/products?limit=1')->assertOk();
        $this->assertSame(1, $catalogRequests());

        $this->travel(61)->seconds();
        $this->getJson('/api/products?limit=1')->assertOk();
        $this->assertSame(2, $catalogRequests());
    }

    /**
     * Carts fetch parts one by one; repeated lookups (several tabs, a busy
     * cart) must not each reach the ERP.
     */
    public function test_a_single_product_is_fetched_from_the_erp_once_per_30_seconds(): void
    {
        Http::fake(['erp.test/*' => Http::response($this->erpProduct())]);

        $this->getJson('/api/products/15752')->assertOk();
        $this->getJson('/api/products/15752')->assertOk();
        $productRequests = fn (): int => Http::recorded(fn (Request $request): bool => parse_url($request->url(), PHP_URL_PATH) === '/api/index.php/products/15752')->count();
        $this->assertSame(1, $productRequests());

        $this->travel(31)->seconds();
        $this->getJson('/api/products/15752')->assertOk();
        $this->assertSame(2, $productRequests());
    }

    public function test_a_single_product_is_priced_the_same_way_as_the_listing(): void
    {
        Http::fake(['erp.test/*' => Http::response($this->erpProduct())]);

        $this->getJson('/api/products/15752')
            ->assertOk()
            ->assertJsonPath('price', 39750)
            ->assertJsonPath('ref', 'DS3200GS');
    }

    public function test_a_hidden_product_is_not_reachable_by_id(): void
    {
        Http::fake(['erp.test/*' => Http::response($this->erpProduct(['stock_reel' => 0]))]);

        $this->getJson('/api/products/15752')->assertNotFound();
    }

    public function test_product_details_include_assigned_parts_brands_and_logos(): void
    {
        Http::fake([
            'erp.test/api/index.php/products/15752/categories' => Http::response([
                ['id' => '10', 'label' => 'ETS'], ['id' => '11', 'label' => 'FBK'],
            ]),
            'erp.test/api/index.php/products/15752*' => Http::response($this->erpProduct()),
        ]);

        $this->getJson('/api/products/15752')->assertOk()->assertJsonPath('parts_brands', [
            ['id' => 10, 'name' => 'ETS', 'image_url' => '/api/brands/10/image'],
            ['id' => 11, 'name' => 'FBK', 'image_url' => '/api/brands/11/image'],
        ]);
        $this->getJson('/api/products/15752')->assertOk()->assertJsonCount(2, 'parts_brands');
        Http::assertSentCount(2);
    }

    public function test_unassigned_product_details_do_not_invent_a_parts_brand(): void
    {
        Http::fake([
            'erp.test/api/index.php/products/15752/categories' => Http::response([]),
            'erp.test/api/index.php/products/15752*' => Http::response($this->erpProduct()),
        ]);

        $this->getJson('/api/products/15752')->assertOk()->assertJsonPath('parts_brands', []);
    }

    public function test_brand_lookup_outage_does_not_hide_an_available_product(): void
    {
        Http::fake([
            'erp.test/api/index.php/products/15752/categories' => Http::response([], 503),
            'erp.test/api/index.php/products/15752*' => Http::response($this->erpProduct()),
        ]);

        $this->getJson('/api/products/15752')->assertOk()->assertJsonPath('parts_brands', []);
    }

    public function test_brands_come_from_product_categories(): void
    {
        Http::fake(['erp.test/*' => Http::response([
            ['id' => '10', 'label' => 'TEKNOROT'],
            ['id' => '11', 'label' => 'KAUTEK'],
        ])]);

        $this->getJson('/api/brands')
            ->assertOk()
            ->assertJsonPath('data.0', ['id' => 10, 'name' => 'TEKNOROT', 'image_url' => '/api/brands/10/image'])
            ->assertJsonPath('data.1', ['id' => 11, 'name' => 'KAUTEK', 'image_url' => '/api/brands/11/image']);
    }

    public function test_an_erp_outage_is_reported_as_service_unavailable(): void
    {
        Http::fake(fn () => throw new ConnectionException('offline'));

        $this->getJson('/api/products')->assertStatus(503);
    }

    public function test_an_erp_error_is_not_leaked_to_the_browser(): void
    {
        Http::fake(['erp.test/*' => Http::response(['error' => 'SQL syntax'], 500)]);

        $this->getJson('/api/products')
            ->assertStatus(502)
            ->assertJsonPath('message', 'The catalog request failed.');
    }

    public function test_an_oversized_page_is_rejected(): void
    {
        Http::fake(['erp.test/*' => Http::response([])]);

        $this->getJson('/api/products?limit=5000')->assertStatus(422);
    }
}
