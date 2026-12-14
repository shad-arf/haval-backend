<?php

namespace App\Console\Commands;

use App\Services\CatalogImageSearch;
use App\Services\DolibarrClient;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use RuntimeException;

class IndexCatalogImages extends Command
{
    protected $signature = 'catalog:index-images {--limit=0 : Maximum number of new or changed photos to embed}';

    protected $description = 'Index Dolibarr catalog photos for visual search';

    public function handle(DolibarrClient $erp, CatalogImageSearch $search): int
    {
        $limit = max(0, (int) $this->option('limit'));
        $indexed = 0;
        $batchSize = 100;

        try {
            for ($page = 0; ; $page++) {
                $products = $erp->products($batchSize, $page, properties: 'id,ref');
                $photos = $erp->productsWithPhotos(array_column($products, 'ref'));
                foreach (array_chunk($products, 8) as $batch) {
                    $images = [];
                    foreach ($batch as $product) {
                        $ref = (string) $product['ref'];
                        if (! ($photos[$ref] ?? false)) {
                            continue;
                        }

                        $path = $erp->productImagePath($ref);
                        $file = $path === null ? null : $erp->downloadDocument('product', $path);
                        if ($file === null) {
                            $original = $erp->productImagePath($ref, false);
                            $file = $original === null ? null : $erp->downloadDocument('product', $original);
                        }
                        $jpeg = $file === null ? null : $search->thumbnail($file['content']);
                        if ($jpeg !== null) {
                            $images[] = ['id' => (int) $product['id'], 'ref' => $ref, 'jpeg' => $jpeg];
                        }
                    }
                    $indexed += $search->indexBatch($images, $limit > 0 ? $limit - $indexed : 0);

                    if ($limit > 0 && $indexed >= $limit) {
                        break 2;
                    }
                }

                $this->line('Catalog page '.($page + 1).' processed. '.$indexed.' photos indexed this run.');

                if (count($products) < $batchSize) {
                    break;
                }
            }
        } catch (RuntimeException|ConnectionException $exception) {
            $this->error('Indexing stopped after '.$indexed.' updates: '.$exception->getMessage());

            return self::FAILURE;
        }

        $this->info('Indexed '.$indexed.' new or changed catalog photos.');

        return self::SUCCESS;
    }
}
