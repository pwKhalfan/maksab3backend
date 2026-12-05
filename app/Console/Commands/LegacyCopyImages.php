<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Http\Client\Pool;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/**
 * Copies the old Maksab images into this install's `s3` disk (Bunny), under the folders the models
 * read from, keeping each file's name: legacy:import writes those same names into the tables.
 *
 *   php artisan legacy:copy-images --dry-run   # count only
 *   php artisan legacy:copy-images             # copy; files already in the bucket are skipped
 *
 * Re-runnable: run it once early, then again at cutover to pick up images added since.
 */
class LegacyCopyImages extends Command
{
    protected $signature = 'legacy:copy-images
        {--dry-run : Only count what would be copied}
        {--concurrency=16 : Parallel downloads}';

    protected $description = 'Copy legacy Maksab images from the old CDN into the s3 (Bunny) disk';

    private Connection $legacy;

    public function handle(): int
    {
        $this->legacy = DB::connection('legacy');
        $wanted = $this->wantedFiles();
        $disk = Storage::disk('s3');

        $existing = [];
        foreach (array_unique(array_column($wanted, 'dir')) as $dir) {
            foreach ($disk->files($dir) as $path) {
                $existing[$path] = true;
            }
        }
        $todo = array_values(array_filter($wanted, fn ($f) => ! isset($existing[$f['path']])));

        $this->info(sprintf('%d images referenced, %d already in the bucket, %d to copy.', count($wanted), count($wanted) - count($todo), count($todo)));
        if ($this->option('dry-run') || ! $todo) {
            return self::SUCCESS;
        }

        $failed = [];
        $copied = 0;
        $bar = $this->output->createProgressBar(count($todo));

        foreach (array_chunk($todo, max(1, (int) $this->option('concurrency'))) as $batch) {
            $responses = Http::pool(fn (Pool $pool) => array_map(
                fn ($f) => $pool->as($f['path'])->timeout(60)->retry(2, 500, throw: false)->get($f['url']),
                $batch
            ));

            foreach ($batch as $f) {
                $response = $responses[$f['path']];
                if ($response instanceof \Throwable || ! $response->successful() || $response->body() === '') {
                    $failed[] = ['url' => $f['url'], 'status' => $response instanceof \Throwable ? $response->getMessage() : $response->status()];
                } else {
                    $disk->put($f['path'], $response->body(), ['ContentType' => $response->header('Content-Type') ?: 'application/octet-stream']);
                    $copied++;
                }
                $bar->advance();
            }
        }
        $bar->finish();
        $this->newLine(2);

        $report = storage_path('app/legacy-import/images-failed-'.now()->format('Ymd-His').'.json');
        @mkdir(dirname($report), 0775, true);
        file_put_contents($report, json_encode($failed, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        $this->info("Copied {$copied}, failed ".count($failed).". Failures: {$report}");

        return self::SUCCESS;
    }

    /** @return array<int, array{url: string, dir: string, path: string}> one entry per target file */
    private function wantedFiles(): array
    {
        $sources = [];
        $add = function (string $dir, iterable $urls) use (&$sources) {
            foreach ($urls as $url) {
                if (! $url || str_contains($url, 'googleusercontent.com')) {
                    continue;
                }
                // A few rows hold a path relative to the old CDN.
                if (! str_starts_with($url, 'http')) {
                    $url = 'https://maksab-staging-pull-zone.b-cdn.net/'.ltrim($url, '/');
                }
                // Some rows glued the old host onto a full CDN URL ("https://uatapi…/storagehttps://…"); the inner one is real.
                $url = substr($url, strrpos($url, 'http'));
                // Others lost the slash ("…/storageproducts/<file>"); the file, when it survives, is on the CDN.
                $url = preg_replace('#^https://uatapi\.maksab\.om/storage(products)/#', 'https://maksab-staging-pull-zone.b-cdn.net/$1/', $url);
                $name = basename(parse_url($url, PHP_URL_PATH) ?: '');
                if (str_contains($name, '.')) {
                    $sources["{$dir}/{$name}"] = ['url' => $url, 'dir' => $dir, 'path' => "{$dir}/{$name}"];
                }
            }
        };

        $shops = $this->legacy->table('shops')->whereNull('deleted_at');
        $add('store', (clone $shops)->pluck('logo_img'));
        $add('store/cover', (clone $shops)->pluck('background_img'));

        // Deleted products too: their images still show in the order history they were sold in.
        $add('product', $this->legacy->table('products')->pluck('img'));
        $add('product', $this->legacy->table('galleries')->where('loadable_type', 'App\Models\Product')->pluck('path'));
        $add('category', $this->legacy->table('categories')->whereNull('deleted_at')->whereIn('type', [1, 9])->pluck('img'));

        $owners = $this->legacy->table('shops')->whereNull('deleted_at')->select('user_id');
        $driverRole = $this->legacy->table('roles')->where('name', 'deliveryman')->value('id');
        $drivers = $this->legacy->table('model_has_roles')->where('role_id', $driverRole)->select('model_id');
        $add('vendor', $this->legacy->table('users')->whereIn('id', $owners)->pluck('img'));
        $add('delivery-man', $this->legacy->table('users')->whereIn('id', $drivers)->pluck('img'));
        $add('profile', $this->legacy->table('users')->where('app_type', 'customer')->pluck('img'));

        return array_values($sources);
    }
}
