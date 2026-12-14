<?php

namespace Tests\Feature;

use App\Models\ProductOverride;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class VehicleFiltersTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('dolibarr.url', 'http://erp.test/api/index.php');
        config()->set('dolibarr.key', 'test-key');
        Http::preventStrayRequests();
    }

    public function test_missing_erp_vehicle_column_returns_empty_options(): void
    {
        Http::fake(['*' => Http::response(['error' => ['message' => "Unknown column 'ef.car_brand' in 'where clause'"]], 503)]);

        $this->getJson('/api/vehicle-filters')->assertOk()->assertJson(['makes' => [], 'models' => [], 'years' => []]);
    }

    /** @return array<int, array<string, mixed>> */
    private function products(): array
    {
        return [
            ['id' => '11', 'ref' => 'MULTI-CAR', 'label' => 'Multi-car part', 'status' => 1, 'cost_price' => 10, 'stock_reel' => 8, 'array_options' => [
                'options_car_brand' => 'TOYOTA; FORD',
                'options_car_model' => 'TOYOTA CAMRY; TOYOTA COROLLA; FORD FOCUS',
                'options_car_year' => '2007-2011; 2018-2020; 2022',
                'options_car_applications' => "TOYOTA CAMRY (XV40) | 01.2007 - 12.2011\nTOYOTA COROLLA | 2018-2020\nFORD FOCUS | 2022",
            ]],
            ['id' => '12', 'ref' => 'CAMRY-NEW', 'label' => 'Camry part', 'status' => 1, 'cost_price' => 10, 'stock_reel' => 8, 'array_options' => [
                'options_car_brand' => 'TOYOTA',
                'options_car_model' => 'CAMRY',
                'options_car_year' => '2018-2020',
                'options_car_applications' => 'TOYOTA CAMRY (XV70) | 2018-2020',
            ]],
            ['id' => '13', 'ref' => 'OPEN-END', 'label' => 'Ford part', 'status' => 1, 'cost_price' => 10, 'stock_reel' => 8, 'array_options' => [
                'options_car_brand' => 'FORD',
                'options_car_model' => 'FIESTA',
                'options_car_applications' => 'FORD FIESTA | 2011- & 6th Gen (Year Only: 2011-2013)',
            ]],
            ['id' => '14', 'ref' => 'MANUAL', 'label' => 'Manual fitment', 'status' => 1, 'cost_price' => 10, 'stock_reel' => 8, 'array_options' => [
                'options_car_brand' => 'Toyota',
                'options_car_model' => 'Yaris',
                'options_car_year' => '2024',
            ]],
        ];
    }

    private function fakeCatalog(): void
    {
        Http::fake([
            'erp.test/api/index.php/products*' => function (Request $request) {
                $data = $request->data();
                if (isset($data['properties'])) {
                    return Http::response(array_map(static fn (array $p): array => array_intersect_key($p, array_flip(['id', 'array_options'])), $this->products()));
                }
                $products = $this->products();
                if (preg_match('/t.rowid:in:([\d,]+)/', $data['sqlfilters'] ?? '', $matches)) {
                    $ids = explode(',', $matches[1]);
                    $products = array_values(array_filter($products, static fn (array $p): bool => in_array($p['id'], $ids, true)));
                }

                return Http::response(array_slice($products, ($data['page'] ?? 0) * ($data['limit'] ?? 24), $data['limit'] ?? 24));
            },
            'erp.test/api/index.php/documents*' => Http::response([]),
        ]);
    }

    public function test_make_brands_require_a_matching_product_in_each_category(): void
    {
        Http::fake([
            'erp.test/api/index.php/categories*' => Http::response([
                ['id' => '7', 'label' => 'Toyota supplier'],
                ['id' => '8', 'label' => 'Ford supplier'],
                ['id' => '9', 'label' => 'Second Toyota supplier'],
            ]),
            'erp.test/api/index.php/products*' => function (Request $request) {
                $data = $request->data();
                if (isset($data['properties'])) {
                    return Http::response($this->products());
                }
                $category = (int) ($data['category'] ?? 0);
                $this->assertSame(1, (int) $data['limit']);
                $this->assertStringContainsString('(t.rowid:in:11,12,14)', $data['sqlfilters']);
                $this->assertStringContainsString('(t.stock:>:0)', $data['sqlfilters']);
                $this->assertStringContainsString('(t.cost_price:>:0)', $data['sqlfilters']);

                return Http::response(in_array($category, [7, 9]) ? [$this->products()[1]] : []);
            },
        ]);

        $this->getJson('/api/brands?car_make=Toyota')->assertOk()->assertJsonPath('data.*.id', [7, 9]);
        $this->getJson('/api/brands?car_make=UNKNOWN')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/brands?car_make=TOYOTA')->assertOk()->assertJsonPath('data.*.id', [7, 9]);
        Http::assertSentCount(5);
    }

    public function test_brand_options_are_filtered_by_erp_category_and_cached_separately(): void
    {
        Http::fake([
            'erp.test/api/index.php/products*' => function (Request $request) {
                $category = (int) ($request->data()['category'] ?? 0);
                $products = $this->products();

                return Http::response($category === 7 ? [$products[1]] : ($category === 8 ? [$products[2]] : $products));
            },
        ]);

        $this->getJson('/api/vehicle-filters?brand=7')->assertOk()->assertJsonPath('makes', ['TOYOTA']);
        $this->getJson('/api/vehicle-filters?brand=8')->assertOk()->assertJsonPath('makes', ['FORD']);
        $this->getJson('/api/vehicle-filters')->assertOk()->assertJsonPath('makes', ['FORD', 'TOYOTA']);
        $this->getJson('/api/vehicle-filters?brand=7')->assertOk()->assertJsonPath('makes', ['TOYOTA']);
        Http::assertSentCount(3);
    }

    public function test_invalid_brand_is_rejected_before_loading_vehicle_options(): void
    {
        $this->getJson('/api/vehicle-filters?brand=-1')->assertUnprocessable();
        Http::assertNothingSent();
    }

    public function test_options_depend_on_the_make_and_model_and_keep_year_gaps(): void
    {
        $this->fakeCatalog();

        $this->getJson('/api/vehicle-filters?car_make=TOYOTA&car_model=CAMRY')
            ->assertOk()
            ->assertExactJson([
                'makes' => ['FORD', 'TOYOTA'],
                'models' => ['CAMRY', 'COROLLA', 'YARIS'],
                'years' => [2020, 2019, 2018, 2011, 2010, 2009, 2008, 2007],
            ]);
        Http::assertSent(fn (Request $request): bool => ($request->data()['properties'] ?? '') === 'id,array_options');
    }

    public function test_years_and_models_must_match_the_same_vehicle_application_before_pagination(): void
    {
        $this->fakeCatalog();

        $this->getJson('/api/products?car_make=TOYOTA&car_model=CAMRY&car_year=2019')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', 12)->assertJsonPath('has_more', false);
        Http::assertSent(fn (Request $request): bool => str_contains($request->data()['sqlfilters'] ?? '', '(t.rowid:in:12)'));
    }

    public function test_a_year_in_a_gap_returns_no_parts_instead_of_all_parts(): void
    {
        $this->fakeCatalog();

        $this->getJson('/api/products?car_make=TOYOTA&car_model=CAMRY&car_year=2015')
            ->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('has_more', false);
        Http::assertNotSent(fn (Request $request): bool => ! isset($request->data()['properties']) && str_contains($request->url(), '/products?'));
    }

    public function test_vehicle_filters_keep_search_brand_and_pagination(): void
    {
        $this->fakeCatalog();

        $this->getJson('/api/products?car_make=TOYOTA&car_model=CAMRY&brand=10&q=CAMRY&limit=1&page=1')
            ->assertOk()->assertJsonPath('data.0.id', 12)->assertJsonPath('page', 1);
        Http::assertSent(fn (Request $request): bool => ($request->data()['category'] ?? null) == 10
            && ($request->data()['page'] ?? null) == 1
            && str_contains($request->data()['sqlfilters'] ?? '', "t.ref:like:'%CAMRY%'"));
    }

    public function test_single_vehicle_manual_fields_are_also_filterable_and_returned_without_costs(): void
    {
        $this->fakeCatalog();

        $this->getJson('/api/products?car_make=TOYOTA&car_model=YARIS&car_year=2024')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.car_year', '2024')
            ->assertJsonPath('data.0.car_make', 'Toyota')->assertJsonMissingPath('data.0.cost_price')->assertJsonMissingPath('data.0.array_options');
    }

    public function test_hidden_products_do_not_add_vehicle_options(): void
    {
        $this->fakeCatalog();
        ProductOverride::factory()->create(['erp_product_id' => 14, 'is_hidden' => true]);

        $this->getJson('/api/vehicle-filters?car_make=TOYOTA')->assertOk()->assertJsonPath('models', ['CAMRY', 'COROLLA']);
    }

    public function test_year_only_restrictions_limit_open_ended_applications(): void
    {
        $this->fakeCatalog();

        $this->getJson('/api/vehicle-filters?car_make=FORD&car_model=FIESTA')->assertOk()->assertJsonPath('years', [2013, 2012, 2011]);
    }

    public function test_a_year_without_a_make_is_rejected_before_contacting_the_erp(): void
    {
        Http::fake(['erp.test/api/index.php/products*' => Http::response([])]);

        $this->getJson('/api/products?car_year=2024')->assertUnprocessable()->assertJsonValidationErrors('car_make');
        Http::assertNothingSent();
    }

    public function test_a_non_numeric_year_is_rejected(): void
    {
        Http::fake(['erp.test/api/index.php/products*' => Http::response([])]);

        $this->getJson('/api/products?car_make=TOYOTA&car_year=2020-2024')->assertUnprocessable()->assertJsonValidationErrors('car_year');
        Http::assertNothingSent();
    }

    public function test_unknown_or_sql_like_make_names_cannot_change_the_erp_query(): void
    {
        $this->fakeCatalog();

        $this->getJson('/api/products?car_make='.urlencode("TOYOTA') or (t.rowid:>:0"))
            ->assertOk()->assertJsonCount(0, 'data');
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->data()['sqlfilters'] ?? '', "TOYOTA'"));
    }

    public function test_common_catalog_make_aliases_share_one_selector_option(): void
    {
        Http::fake(['erp.test/api/index.php/products*' => Http::response([
            ['id' => 91, 'array_options' => ['options_car_brand' => 'VW', 'options_car_applications' => 'VW GOLF | 2010-2012']],
            ['id' => 92, 'array_options' => ['options_car_brand' => 'VOLKSWAGEN', 'options_car_applications' => 'VOLKSWAGEN JETTA | 2015-2018']],
        ])]);

        $this->getJson('/api/vehicle-filters?car_make=VOLKSWAGEN')->assertOk()
            ->assertJsonPath('makes', ['VOLKSWAGEN'])->assertJsonPath('models', ['GOLF', 'JETTA']);
    }

    public function test_model_numbers_in_application_notes_are_not_treated_as_years(): void
    {
        Http::fake(['erp.test/api/index.php/products*' => Http::response([
            ['id' => 93, 'array_options' => ['options_car_brand' => 'PEUGEOT', 'options_car_applications' => 'PEUGEOT 2008 | Published application: PEUGEOT 2008 1.4HDI']],
        ])]);

        $this->getJson('/api/vehicle-filters?car_make=PEUGEOT&car_model=2008')->assertOk()
            ->assertJsonPath('models', ['2008'])->assertJsonPath('years', []);
    }
}
