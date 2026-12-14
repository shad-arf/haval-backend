<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\DolibarrRequestException;
use App\Http\Controllers\Controller;
use App\Models\ProductOverride;
use App\Services\CatalogImageSearch;
use App\Services\DolibarrClient;
use App\Services\OpenRouterCatalogSearch;
use App\Services\PricingEngine;
use App\Services\VehicleFitment;
use Collator;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use RuntimeException;

class ErpProductController extends Controller
{
    private const LOCALES = ['en' => 'en_US', 'ar' => 'ar_IQ', 'ku' => 'ku_IQ'];

    public function __construct(
        private readonly DolibarrClient $dolibarr,
        private readonly PricingEngine $pricing,
        private readonly VehicleFitment $fitment,
        private readonly OpenRouterCatalogSearch $aiSearch,
    ) {}

    public function health(): JsonResponse
    {
        return $this->respond(function (): array {
            $this->dolibarr->products(1, 0, requireCost: false, requireStock: false);

            return ['connected' => true, 'service' => 'dolibarr'];
        });
    }

    public function index(Request $request): JsonResponse
    {
        $input = $request->validate([
            'limit' => ['sometimes', 'integer', 'min:1', 'max:50'],
            'page' => ['sometimes', 'integer', 'min:0'],
            'brand' => ['sometimes', 'integer', 'min:1'],
            'car_make' => ['required_with:car_model,car_year', 'nullable', 'string', 'max:100'],
            'car_model' => ['sometimes', 'required', 'string', 'max:800'],
            'car_year' => ['sometimes', 'integer', 'min:1900', 'max:2100'],
            'q' => $request->has('sort')
                ? ['sometimes', 'string', 'max:80']
                : ['sometimes', 'string', 'max:80', 'regex:/^[\p{L}\p{N} _.\-]+$/u'],
            'sort' => ['sometimes', 'in:featured,name,price-asc,price-desc'],
            'ai' => ['sometimes', 'boolean'],
        ]);

        $limit = (int) ($input['limit'] ?? 24);
        $page = (int) ($input['page'] ?? 0);
        $brandId = (int) ($input['brand'] ?? 0);
        $search = trim((string) ($input['q'] ?? ''));
        $make = trim((string) ($input['car_make'] ?? ''));
        $model = trim((string) ($input['car_model'] ?? ''));
        $year = isset($input['car_year']) ? (int) $input['car_year'] : null;

        $sort = $input['sort'] ?? 'featured';
        $useAi = $search !== '' && $request->boolean('ai');

        return $this->respond(function () use ($request, $limit, $page, $brandId, $search, $make, $model, $year, $sort, $input, $useAi): array {
            $alternatives = $useAi ? $this->aiSearch->terms($search, $request->ip() ?? 'unknown') : [];
            if ($useAi || $sort !== 'featured' || ($search !== '' && isset($input['sort']))) {
                [$catalog, $hasMore] = $this->rankedPage($limit, $page, $brandId, $search, $sort, $make, $model, $year, $alternatives);
            } else {
                // Dolibarr loads every product and its warehouse stock one by one,
                // so a page costs it the better part of a second. Every visitor
                // asks for the same first pages; a minute of staleness is fine for
                // browsing because checkout re-reads the product from the ERP.
                $products = Cache::remember(
                    sprintf('catalog.erp-page.%d.%d.%d.%s', $limit, $page, $brandId, md5(json_encode([$search, $make, $model, $year]))),
                    now()->addMinute(),
                    fn (): array => $this->dolibarr->products($limit, $page, $brandId, $search, productIds: $make === '' ? null : $this->fitment->matchingIds($make, $model, $year)),
                );

                $overrides = ProductOverride::whereIn('erp_product_id', array_map(static fn (array $product): int => (int) ($product['id'] ?? 0), $products))
                    ->get()
                    ->keyBy('erp_product_id');
                $withPhotos = $this->dolibarr->productsWithPhotos(array_map(static fn (array $product): string => (string) ($product['ref'] ?? ''), $products));

                // The ERP query already excludes unpriceable and out-of-stock parts,
                // but a product can still fail the rules locally when the ERP
                // reports per-warehouse stock that disagrees with its cached total.
                $catalog = [];

                foreach ($products as $product) {
                    $entry = $this->catalogProduct($product, $overrides->get((int) ($product['id'] ?? 0)), $withPhotos[(string) ($product['ref'] ?? '')] ?? true);

                    if ($entry !== null) {
                        $catalog[] = $entry;
                    }
                }

                // Parts with a photo lead the page; the sort is stable, so the
                // ERP's newest-first order holds within each group.
                usort($catalog, static fn (array $a, array $b): int => ($b['image_url'] !== null) <=> ($a['image_url'] !== null));

                $hasMore = count($products) === $limit;
            }

            if ($search !== '' && $page === 0) {
                DB::table('search_logs')->insert([
                    'user_id' => AccountController::user($request)?->id,
                    'query' => $search,
                    'brand_id' => $brandId ?: null,
                    'result_count' => count($catalog),
                    'has_more' => $hasMore,
                    'results' => json_encode(array_map(static fn (array $item): array => array_intersect_key($item, array_flip(['id', 'ref', 'name'])), $catalog)),
                    'created_at' => now(),
                ]);
            }

            return [
                'data' => $catalog,
                'page' => $page,
                'limit' => $limit,
                'has_more' => $hasMore,
                'currency' => 'IQD',
                ...($useAi ? ['ai_expanded' => $alternatives !== []] : []),
            ];
        });
    }

    /** @return array{0: list<array<string, mixed>>, 1: bool} */
    private function rankedPage(int $limit, int $page, int $brandId, string $search, string $sort, string $make, string $model, ?int $year, array $alternatives): array
    {
        $products = $this->rankableProducts($brandId);

        if ($make !== '') {
            $products = array_intersect_key($products, array_fill_keys($this->fitment->matchingIds($make, $model, $year), true));
        }

        $overrides = ProductOverride::whereIn('erp_product_id', array_keys($products))->get()->keyBy('erp_product_id');
        $term = self::searchText($search);
        $partNumber = self::partNumber($term);
        $alternatives = array_values(array_filter(array_unique(array_map(self::searchText(...), $alternatives)),
            static fn (string $alternative): bool => $alternative !== '' && $alternative !== $term));
        $ranked = [];

        foreach ($products as $id => $product) {
            $entry = $this->catalogProduct($product, $overrides->get($id));
            if ($entry === null) {
                continue;
            }

            $exact = $partNumber !== '' && $partNumber === self::partNumber($entry['ref']);
            $rank = $exact ? 0 : 1;
            if ($search !== '' && ! $exact) {
                $names = [$entry['name'], $entry['label'], $entry['ref'], $product['note_public'] ?? ''];
                foreach (self::LOCALES as $locale) {
                    $names[] = $product['multilangs'][$locale]['label'] ?? '';
                }
                $names = array_map(self::searchText(...), $names);
                $matches = static fn (string $phrase): bool => $phrase !== '' && array_any(
                    $names,
                    static fn (string $name): bool => str_contains($name, $phrase),
                );
                if (! $matches($term)) {
                    if (! array_any($alternatives, $matches)) {
                        continue;
                    }
                    $rank = 2;
                }
            }

            $ranked[] = ['entry' => $entry, 'rank' => $rank];
        }

        $locale = $this->catalogLocale() ?? 'en_US';
        $collator = $sort === 'name' && class_exists(Collator::class) ? new Collator($locale) : null;
        $price = static fn (array $entry): float => $entry['dealer_price'] ?? $entry['sale_price'] ?? $entry['price'];
        usort($ranked, static function (array $a, array $b) use ($sort, $collator, $price): int {
            $left = $a['entry'];
            $right = $b['entry'];

            return match ($sort) {
                'name' => ($collator?->compare($left['name'], $right['name']) ?: strnatcasecmp($left['name'], $right['name'])),
                'price-asc' => $price($left) <=> $price($right),
                'price-desc' => $price($right) <=> $price($left),
                default => $a['rank'] <=> $b['rank'],
            } ?: ($right['id'] <=> $left['id']);
        });

        $total = count($ranked);
        if ($page > intdiv($total, $limit)) {
            return [[], false];
        }

        $catalog = array_column(array_slice($ranked, $page * $limit, $limit), 'entry');
        $photos = $this->dolibarr->productsWithPhotos(array_column($catalog, 'ref'));
        foreach ($catalog as &$entry) {
            if (! ($photos[$entry['ref']] ?? true)) {
                $entry['image_url'] = $entry['image_full_url'] = null;
            }
        }
        unset($entry);

        return [$catalog, ($page + 1) * $limit < $total];
    }

    private function rankableProducts(int $brandId): array
    {
        return Cache::remember('catalog.ranked-products.v1.'.$brandId, now()->addMinute(), function () use ($brandId): array {
            $products = [];
            $batchSize = 200;
            for ($page = 0; ; $page++) {
                $batch = $this->dolibarr->products(
                    $batchSize, $page, $brandId,
                    properties: 'id,ref,label,description,note_public,cost_price,cost,pmp,stock,stock_reel,stock_physique,stock_warehouse,status,array_options,multilangs',
                );
                foreach ($batch as $product) {
                    $id = (int) $product['id'];
                    if (isset($products[$id])) {
                        throw new DolibarrRequestException(502, 'Catalog changed during pagination.');
                    }
                    $products[$id] = $product;
                }
                if (count($batch) < $batchSize) {
                    return $products;
                }
            }
        });
    }

    public function searchByImage(Request $request, CatalogImageSearch $images): JsonResponse
    {
        $input = $request->validate([
            'image' => ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'max:8192', 'dimensions:max_width=5000,max_height=5000'],
            'brand' => ['sometimes', 'integer', 'min:1'],
            'car_make' => ['required_with:car_model,car_year', 'nullable', 'string', 'max:100'],
            'car_model' => ['sometimes', 'required', 'string', 'max:800'],
            'car_year' => ['sometimes', 'integer', 'min:1900', 'max:2100'],
        ]);

        if (! glob($images->directory().'/*.json')) {
            return response()->json(['code' => 'image_index_unavailable'], 503);
        }

        $jpeg = $images->thumbnail($input['image']->get());
        if ($jpeg === null) {
            return response()->json(['code' => 'invalid_image'], 422);
        }

        if (! RateLimiter::attempt('catalog.image.global', 30, static fn () => true)) {
            return response()->json(['code' => 'image_search_busy'], 429);
        }

        return $this->respond(function () use ($images, $input, $jpeg): array|JsonResponse {
            try {
                $embedding = $images->embed($jpeg);
            } catch (RuntimeException|ConnectionException) {
                return response()->json(['code' => 'image_search_unavailable'], 503);
            }

            $products = $this->rankableProducts((int) ($input['brand'] ?? 0));
            $make = trim($input['car_make'] ?? '');
            if ($make !== '') {
                $ids = $this->fitment->matchingIds($make, trim($input['car_model'] ?? ''), isset($input['car_year']) ? (int) $input['car_year'] : null);
                $products = array_intersect_key($products, array_fill_keys($ids, true));
            }
            $matches = $images->nearest($embedding, array_column($products, 'ref', 'id'));
            $overrides = ProductOverride::whereIntegerInRaw('erp_product_id', array_keys($matches))->get()->keyBy('erp_product_id');
            $results = [];
            foreach (array_keys($matches) as $id) {
                $entry = $this->catalogProduct($products[$id], $overrides->get($id));
                if ($entry !== null && $entry['is_sellable']) {
                    $results[] = $entry;
                }
                if (count($results) === 24) {
                    break;
                }
            }

            return ['data' => $results];
        });
    }

    private static function searchText(string $value): string
    {
        $value = preg_replace('/[\x{0640}\x{064B}-\x{065F}\x{0670}]/u', '', $value) ?? $value;

        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $value) ?? $value));
    }

    private static function partNumber(string $value): string
    {
        if (! preg_match('~^[a-z0-9 ./_-]+$~iD', $value)) {
            return '';
        }

        return preg_replace('/[^a-z0-9]/', '', strtolower($value)) ?? '';
    }

    private function catalogLocale(): ?string
    {
        $language = request()->query('locale');

        return is_string($language) ? (self::LOCALES[$language] ?? null) : null;
    }

    public function vehicleFilters(Request $request): JsonResponse
    {
        $input = $request->validate([
            'brand' => ['sometimes', 'integer', 'min:1'],
            'car_make' => ['required_with:car_model', 'nullable', 'string', 'max:100'],
            'car_model' => ['sometimes', 'required', 'string', 'max:800'],
        ]);

        return $this->respond(fn (): array => $this->fitment->options(
            trim((string) ($input['car_make'] ?? '')),
            trim((string) ($input['car_model'] ?? '')),
            (int) ($input['brand'] ?? 0),
        ));
    }

    public function brands(Request $request): JsonResponse
    {
        $input = $request->validate([
            'car_make' => ['sometimes', 'required', 'string', 'max:100'],
        ]);
        $make = mb_strtoupper(trim((string) ($input['car_make'] ?? '')));

        return $this->respond(function () use ($make): array {
            $brands = $this->dolibarr->brands();

            if ($make !== '') {
                $brands = Cache::remember('catalog.make-brands.v1.'.md5($make), now()->addMinute(), function () use ($brands, $make): array {
                    $ids = $this->fitment->matchingIds($make);
                    if ($ids === []) {
                        return [];
                    }

                    return array_values(array_filter($brands, fn (array $brand): bool => $this->dolibarr->products(
                        limit: 1,
                        brandId: (int) $brand['id'],
                        productIds: $ids,
                    ) !== []));
                });
            }

            return [
                'data' => array_map(static fn (array $brand): array => [
                    'id' => (int) $brand['id'],
                    'name' => (string) $brand['label'],
                    'image_url' => route('brands.image', ['id' => (int) $brand['id']], false),
                ], $brands),
            ];
        });
    }

    public function show(int $id): JsonResponse
    {
        // Carts look parts up one by one, and several open tabs can ask for
        // the same ones at once; 30 seconds keeps that off the ERP. Checkout
        // re-reads every line itself, so a stale price or stock never sells.
        return $this->respondProduct(fn (): array => Cache::remember(
            'catalog.erp-product.'.$id,
            now()->addSeconds(30),
            fn (): array => $this->dolibarr->product($id),
        ));
    }

    public function byRef(string $ref): JsonResponse
    {
        return $this->respondProduct(fn (): array => $this->dolibarr->productByRef($ref));
    }

    /**
     * Shape one ERP product for the storefront, or null when it may not be sold.
     *
     * @param  array<string, mixed>  $product
     * @return array<string, mixed>|null
     */
    /**
     * The signed-in dealer account, looked up once per request. Kept on the
     * request rather than the controller, which Laravel reuses across requests.
     */
    private function dealerProfit(?float $productDealerProfit = null): ?float
    {
        $request = request();

        if (! $request->attributes->has('dealer_account')) {
            $request->attributes->set('dealer_account', AccountController::user($request));
        }

        return $request->attributes->get('dealer_account')?->dealerProfit($this->pricing, $productDealerProfit);
    }

    private function catalogProduct(array $product, ?ProductOverride $override, bool $hasPhoto = true): ?array
    {
        $sourceCost = $this->pricing->sourceCost($product);
        $quantity = $this->pricing->stockQuantity($product);

        if (! $this->pricing->isPublishable($sourceCost, $quantity)) {
            return null;
        }

        if ($override?->is_hidden) {
            return null;
        }

        $costUsd = $this->pricing->costInUsd($sourceCost);
        $price = $this->pricing->sellingPrice($costUsd, $override?->profit_percentage);
        // Only a signed-in dealer is told their price; the response is
        // private (no shared cache), so it never reaches anyone else.
        $dealerProfit = $this->dealerProfit($override?->dealer_profit_percentage);
        $ref = (string) ($product['ref'] ?? '');
        $description = trim(strip_tags((string) ($product['description'] ?? '')));
        $shortDescription = trim(strip_tags((string) ($product['note_public'] ?? '')));
        $translation = $product['multilangs'][$this->catalogLocale() ?? ''] ?? [];
        $label = trim(strip_tags((string) ($translation['label'] ?? ''))) ?: (string) ($product['label'] ?? '');
        $localizedDescription = trim(strip_tags((string) ($translation['description'] ?? ''))) ?: $description;

        return [
            'id' => (int) ($product['id'] ?? 0),
            'ref' => $ref,
            'label' => trim((string) ($product['label'] ?? '')) ?: $ref,
            'name' => $override?->display_name ?: self::displayName($ref, $label, $shortDescription, $localizedDescription),
            'description' => $override?->description ?? $localizedDescription,
            'short_description' => $shortDescription,
            'car_make' => (string) ($product['array_options']['options_car_brand'] ?? ''),
            'car_model' => (string) ($product['array_options']['options_car_model'] ?? ''),
            'car_year' => (string) ($product['array_options']['options_car_year'] ?? ''),
            'car_applications' => (string) ($product['array_options']['options_car_applications'] ?? ''),
            // The regular price, struck through whenever a sale or dealer price is lower.
            'price' => $price,
            'sale_price' => $this->pricing->activeSalePrice($override?->sale_price, $price),
            'dealer_price' => $dealerProfit === null ? null : $this->pricing->payablePrice($costUsd, $override?->profit_percentage, $override?->sale_price, $dealerProfit),
            'currency' => 'IQD',
            'stock_quantity' => $quantity,
            'stock_status' => $this->pricing->stockStatus($quantity),
            'is_sellable' => (int) ($product['status'] ?? 0) === 1 && ($quantity === null || $quantity > 0),

            /**
             * Null when the listing already knows the part has no photo, so
             * the storefront shows its placeholder without a request that
             * can only 404. A single product is not checked; the storefront
             * falls back on its own if this 404s.
             */
            'image_url' => $ref === '' || ! $hasPhoto ? null : route('products.image', ['ref' => $ref]),
            'image_full_url' => $ref === '' || ! $hasPhoto ? null : route('products.image', ['ref' => $ref, 'size' => 'full']),
        ];
    }

    /**
     * Pick the best title for a part.
     *
     * Dolibarr's `label` is usually a duplicate of the part reference rather
     * than a real name, so fall back to the English name in `note_public` and
     * then the description before showing a bare code.
     */
    private static function displayName(string $ref, string $label, string $shortDescription, string $description): string
    {
        $label = trim($label);

        if ($label !== '' && $label !== $ref) {
            return $label;
        }

        foreach ([$shortDescription, $description, $ref, $label] as $candidate) {
            if (trim($candidate) !== '') {
                return trim($candidate);
            }
        }

        return $ref;
    }

    /**
     * Respond with a single product, treating a hidden product as not found.
     *
     * @param  callable(): array<string, mixed>  $fetch
     */
    private function respondProduct(callable $fetch): JsonResponse
    {
        return $this->respond(function () use ($fetch): array|JsonResponse {
            $erpProduct = $fetch();
            $product = $this->catalogProduct($erpProduct, ProductOverride::where('erp_product_id', (int) ($erpProduct['id'] ?? 0))->first());

            if ($product === null) {
                return response()->json(['message' => 'Product not found.'], 404);
            }

            $product['parts_brands'] = [];
            try {
                foreach ($this->dolibarr->productBrands($product['id']) as $brand) {
                    if (! is_array($brand) || (int) ($brand['id'] ?? 0) <= 0 || trim((string) ($brand['label'] ?? '')) === '') {
                        continue;
                    }
                    $product['parts_brands'][] = [
                        'id' => (int) $brand['id'],
                        'name' => (string) $brand['label'],
                        'image_url' => route('brands.image', ['id' => (int) $brand['id']], false),
                    ];
                }
            } catch (DolibarrRequestException|ConnectionException $exception) {
                report($exception);
            }

            return $product;
        });
    }

    /**
     * @param  callable(): (array<mixed>|JsonResponse)  $callback
     */
    private function respond(callable $callback): JsonResponse
    {
        try {
            $result = $callback();

            return $result instanceof JsonResponse ? $result : response()->json($result);
        } catch (DolibarrRequestException $exception) {
            $status = $exception->upstreamStatus === 404 ? 404 : 502;

            return response()->json([
                'message' => $status === 404 ? 'Product not found.' : 'The catalog request failed.',
            ], $status);
        } catch (ConnectionException $exception) {
            report($exception);

            return response()->json(['message' => 'The catalog is unavailable.'], 503);
        } catch (RuntimeException $exception) {
            report($exception);

            return response()->json(['message' => 'The catalog is unavailable.'], 503);
        }
    }
}
