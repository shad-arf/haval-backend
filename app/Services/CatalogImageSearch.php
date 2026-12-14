<?php

namespace App\Services;

use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class CatalogImageSearch
{
    private const DIMENSIONS = 768;

    public function thumbnail(string $bytes): ?string
    {
        $size = @getimagesizefromstring($bytes);
        if (! $size || $size[0] * $size[1] > 25_000_000) {
            return null;
        }

        $image = @imagecreatefromstring($bytes);
        if (! $image) {
            return null;
        }

        $scale = min(1, 512 / max($size[0], $size[1]));
        $width = max(1, (int) round($size[0] * $scale));
        $height = max(1, (int) round($size[1] * $scale));
        $canvas = imagecreatetruecolor($width, $height);
        imagefill($canvas, 0, 0, imagecolorallocate($canvas, 255, 255, 255));
        imagecopyresampled($canvas, $image, 0, 0, 0, 0, $width, $height, $size[0], $size[1]);
        ob_start();
        imagejpeg($canvas, null, 86);

        return ob_get_clean() ?: null;
    }

    /** @return list<float> */
    public function embed(string $jpeg): array
    {
        $response = Http::withToken($this->apiKey())->acceptJson()->connectTimeout(3)->timeout(15)
            ->post('https://openrouter.ai/api/v1/embeddings', $this->payload($jpeg));

        return $this->vector($response);
    }

    private function apiKey(): string
    {
        $key = (string) config('services.openrouter.key');
        if ($key === '') {
            throw new RuntimeException('OpenRouter image search is not configured.');
        }

        return $key;
    }

    private function payload(string $jpeg): array
    {
        return [
            'model' => $this->model(),
            'dimensions' => self::DIMENSIONS,
            'input' => [['content' => [[
                'type' => 'image_url',
                'image_url' => ['url' => 'data:image/jpeg;base64,'.base64_encode($jpeg)],
            ]]]],
        ];
    }

    /** @return list<float> */
    private function vector(Response $response): array
    {
        $vector = $response->json('data.0.embedding');
        if (! $response->successful() || ! is_array($vector) || count($vector) !== self::DIMENSIONS) {
            throw new RuntimeException('Image embedding failed (HTTP '.$response->status().').');
        }

        $norm = sqrt(array_sum(array_map(static fn (float $value): float => $value * $value, $vector)));
        if ($norm <= 0 || ! is_finite($norm)) {
            throw new RuntimeException('The image embedding was invalid.');
        }

        return array_map(static fn (float $value): float => $value / $norm, $vector);
    }

    public function directory(): string
    {
        return storage_path('app/private/catalog-images/'.hash('sha256', $this->model().'|jpeg512-v1|'.self::DIMENSIONS));
    }

    /**
     * @param  list<array{id:int, ref:string, jpeg:string}>  $photos
     */
    public function indexBatch(array $photos, int $limit = 0): int
    {
        $directory = $this->directory();
        File::ensureDirectoryExists($directory);
        $pending = [];
        foreach ($photos as $photo) {
            $path = $directory.'/'.$photo['id'].'.json';
            $hash = hash('sha256', $photo['jpeg']);
            $record = is_file($path) ? json_decode(File::get($path), true) : null;
            if (($record['hash'] ?? null) !== $hash || ($record['ref'] ?? null) !== $photo['ref']) {
                $pending[$path] = $photo + ['hash' => $hash];
            }
            if ($limit > 0 && count($pending) === $limit) {
                break;
            }
        }

        if ($pending === []) {
            return 0;
        }

        $key = $this->apiKey();
        $responses = Http::pool(function (Pool $pool) use ($pending, $key): void {
            foreach ($pending as $path => $photo) {
                $pool->as($path)->withToken($key)->acceptJson()->connectTimeout(3)->timeout(15)
                    ->post('https://openrouter.ai/api/v1/embeddings', $this->payload($photo['jpeg']));
            }
        });

        $failure = null;
        $saved = 0;
        foreach ($pending as $path => $photo) {
            try {
                $response = $responses[$path] ?? null;
                if (! $response instanceof Response) {
                    throw new RuntimeException('OpenRouter could not be reached.');
                }

                $vector = $this->vector($response);
                File::replace($path, json_encode([
                    'id' => $photo['id'],
                    'ref' => $photo['ref'],
                    'hash' => $photo['hash'],
                    'vector' => base64_encode(pack('g*', ...$vector)),
                ], JSON_THROW_ON_ERROR));
                $saved++;
            } catch (RuntimeException $exception) {
                $failure ??= $exception;
            }
        }

        if ($failure !== null) {
            throw $failure;
        }

        return $saved;
    }

    /** @return array<int, array{ref:string, score:float}> */
    public function nearest(array $vector, array $catalog): array
    {
        $matches = [];
        $directory = $this->directory();
        foreach ($catalog as $id => $ref) {
            $path = $directory.'/'.$id.'.json';
            if (! is_file($path)) {
                continue;
            }
            $record = json_decode(File::get($path), true);
            if (($record['ref'] ?? null) !== $ref) {
                continue;
            }
            $bytes = base64_decode($record['vector'] ?? '', true);
            if ($bytes === false || strlen($bytes) !== self::DIMENSIONS * 4) {
                continue;
            }
            $indexed = unpack('g*', $bytes);
            $score = 0.0;
            foreach ($vector as $offset => $value) {
                $score += $value * $indexed[$offset + 1];
            }
            $matches[$id] = ['ref' => $ref, 'score' => $score];
        }

        uasort($matches, static fn (array $a, array $b): int => $b['score'] <=> $a['score']);

        return $matches;
    }

    private function model(): string
    {
        return (string) config('services.openrouter.image_model');
    }
}
