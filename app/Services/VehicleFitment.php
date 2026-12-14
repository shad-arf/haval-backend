<?php

namespace App\Services;

use App\Models\ProductOverride;
use Illuminate\Support\Facades\Cache;

class VehicleFitment
{
    public function __construct(private readonly DolibarrClient $dolibarr) {}

    /** @return array<int, array{id: int, applications: array<int, array<string, mixed>>}> */
    private function index(int $brandId = 0): array
    {
        return Cache::remember('catalog.vehicle-index.v3.'.$brandId, now()->addMinute(), function () use ($brandId): array {
            $hidden = ProductOverride::where('is_hidden', true)->pluck('erp_product_id')->all();
            $entries = [];
            $page = 0;

            do {
                $products = $this->dolibarr->vehicleProducts($page++, $brandId);
                foreach ($products as $product) {
                    $id = (int) ($product['id'] ?? 0);
                    if ($id > 0 && ! in_array($id, $hidden)) {
                        $applications = $this->applications($product);
                        if ($applications !== []) {
                            $entries[] = ['id' => $id, 'applications' => $applications];
                        }
                    }
                }
            } while (count($products) === 250);

            return $entries;
        });
    }

    /** @return array{makes: array<int, string>, models: array<int, string>, years: array<int, int>} */
    public function options(string $make = '', string $model = '', int $brandId = 0): array
    {
        $make = $this->makeName($make);
        $makes = [];
        $models = [];
        $years = [];
        foreach ($this->index($brandId) as $entry) {
            foreach ($entry['applications'] as $application) {
                $makes[$application['make']] = true;
                if ($make === '' || strcasecmp($make, $application['make']) !== 0) {
                    continue;
                }
                $models[$application['model']] = true;
                if ($model !== '' && strcasecmp($model, $application['model']) !== 0) {
                    continue;
                }
                if ($application['from'] !== null) {
                    for ($year = $application['from']; $year <= $application['to']; $year++) {
                        $years[$year] = true;
                    }
                }
            }
        }
        $makes = array_keys($makes);
        $models = array_map('strval', array_keys($models));
        natcasesort($makes);
        natcasesort($models);
        $years = array_keys($years);
        rsort($years, SORT_NUMERIC);

        return ['makes' => array_values($makes), 'models' => array_values($models), 'years' => $years];
    }

    /** @return array<int, int> */
    public function matchingIds(string $make, string $model = '', ?int $year = null): array
    {
        $make = $this->makeName($make);
        $ids = [];
        foreach ($this->index() as $entry) {
            foreach ($entry['applications'] as $application) {
                if (strcasecmp($make, $application['make']) !== 0 || ($model !== '' && strcasecmp($model, $application['model']) !== 0)) {
                    continue;
                }
                if ($year !== null && ($application['from'] === null || $year < $application['from'] || $year > $application['to'])) {
                    continue;
                }
                $ids[] = $entry['id'];
                break;
            }
        }

        return $ids;
    }

    /** @param array<string, mixed> $product
     * @return array<int, array{make: string, model: string, dates: string, from: ?int, to: ?int}>
     */
    public function applications(array $product): array
    {
        $fields = (array) ($product['array_options'] ?? []);
        $makes = array_values(array_filter(array_map('trim', explode(';', mb_strtoupper((string) ($fields['options_car_brand'] ?? ''))))));
        usort($makes, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        $applications = [];
        $raw = trim(strip_tags((string) ($fields['options_car_applications'] ?? '')));
        if ($raw !== '') {
            foreach (preg_split('/\R/u', $raw) as $line) {
                $parts = array_map('trim', explode('|', $line));
                foreach ($makes as $make) {
                    if (str_starts_with(mb_strtoupper($parts[0]), mb_strtoupper($make).' ')) {
                        $model = $this->modelName(mb_substr($parts[0], mb_strlen($make)));
                        if ($model !== '') {
                            $dates = $parts[1] ?? '';
                            if (str_starts_with($dates, 'Published application:') || str_starts_with($dates, 'Engine/body-specific')) {
                                $dates = '';
                            }
                            $applications[] = ['make' => $this->makeName($make), 'model' => $model, 'dates' => $dates] + $this->yearRange($dates);
                        }
                        break;
                    }
                }
            }
        } elseif (count($makes) === 1) {
            $models = array_values(array_filter(array_map('trim', explode(';', (string) ($fields['options_car_model'] ?? '')))));
            if (count($models) === 1) {
                $dates = (string) ($fields['options_car_year'] ?? '');
                $applications[] = ['make' => $this->makeName($makes[0]), 'model' => $this->modelName($models[0]), 'dates' => $dates] + $this->yearRange($dates);
            }
        }

        return $applications;
    }

    private function makeName(string $make): string
    {
        $make = mb_strtoupper(trim($make));

        return match ($make) {
            'VW', 'VW (SVW)' => 'VOLKSWAGEN',
            'ŠKODA', 'SKODA (SVW)' => 'SKODA',
            'CITROËN' => 'CITROEN',
            'MERCEDES' => 'MERCEDES-BENZ',
            default => $make,
        };
    }

    private function modelName(string $model): string
    {
        return mb_strtoupper(trim(preg_replace('/\s*\([^)]*\)/u', '', $model)));
    }

    /** @return array{from: ?int, to: ?int} */
    private function yearRange(string $dates): array
    {
        if (preg_match('/Year Only:\s*([\d\s-]+)/i', $dates, $only)) {
            $dates = trim($only[1]);
        } else {
            $dates = explode('&', $dates)[0];
        }
        preg_match_all('/\b(?:19|20)\d{2}\b/', $dates, $matches);
        $years = array_map('intval', $matches[0]);
        if ($years === []) {
            return ['from' => null, 'to' => null];
        }
        $from = $years[0];
        $to = $years[1] ?? (preg_match('/(?:onward|present|>|[-–—]\s*$)/i', $dates) ? (int) now()->year + 1 : $from);
        if ($from > $to || $from < 1900 || $to > 2100) {
            return ['from' => null, 'to' => null];
        }

        return ['from' => $from, 'to' => min($to, (int) now()->year + 1)];
    }
}
