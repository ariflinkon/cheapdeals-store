<?php

namespace App\Console\Commands;

use App\Models\Category;
use App\Models\Product;
use App\Support\Storefront;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

/**
 * Puts the Cheap Deals products (database/data/cheapdeals-catalog.php) in the shop at their old landing page addresses.
 *
 *   php artisan cheapdeals:products            add what is missing; products already set up are left alone
 *   php artisan cheapdeals:products --refresh  write the starting content and prices again (replaces admin edits)
 *
 * Run `shebafile:import-legacy` first when the old orders and files are moved: products are matched by their old id.
 */
class InstallCatalogCommand extends Command
{
    protected $signature = 'cheapdeals:products {--refresh : Replace the content of products that were already set up}';

    protected $description = 'Add the Cheap Deals products at their old addresses (running ad campaigns)';

    public function handle(): int
    {
        $catalog = require database_path('data/cheapdeals-catalog.php');
        $categories = collect($catalog['categories'])->map(fn (array $data, string $slug) => Category::query()->firstOrCreate(['slug' => $slug], $data)->id);
        $rows = [];

        foreach ($catalog['products'] as $item) {
            $taken = Product::withTrashed()->where('slug', $item['slug'])->first();
            $product = Product::withTrashed()->where('legacy_id', $item['legacy_id'])->first() ?? $taken ?? new Product;
            if ($taken && ! $taken->is($product)) {
                $this->error("/{$item['slug']} is used by another product (#{$taken->id}): free that address first.");

                return self::FAILURE;
            }

            $isReady = (bool) ($product->meta['catalog'] ?? false);
            if (! $isReady || $this->option('refresh')) {
                $this->write($product, $item);
                $product->categories()->sync(collect($item['categories'])->mapWithKeys(
                    fn (string $slug, int $i) => [$categories[$slug] => ['is_primary' => $i === 0]]
                )->all());
            }
            $rows[] = ['/'.$product->slug.'/', $product->price(), $product->activeFiles()->count() ?: 'NO FILE'];
        }

        foreach (Storefront::CACHE_KEYS as $key) {
            Cache::forget($key);
        }
        $this->table(['Address', 'Price', 'Files'], $rows);
        if (collect($rows)->contains(fn (array $row) => $row[2] === 'NO FILE')) {
            $this->warn('Products marked NO FILE deliver nothing yet: add their file or Google Drive link in the admin before opening the shop.');
        }

        return self::SUCCESS;
    }

    protected function write(Product $product, array $item): void
    {
        $product->fill([
            'type' => $item['type'], 'status' => 'published', 'visibility' => 'catalog_search', 'slug' => $item['slug'], 'legacy_id' => $item['legacy_id'],
            'name' => $item['name'], 'short_description' => $item['intro'], 'description' => null, 'blocks' => $this->withImages($item['blocks']),
            'regular_price' => $item['price'], 'sale_price' => $item['sale'] ?? null, 'sale_starts_at' => null, 'sale_ends_at' => $item['sale_ends'] ?? null,
            'thumbnail' => $this->image($item['image']), 'image_ratio' => '1:1', 'live_preview_url' => $item['preview'] ?? null,
            'is_featured' => $item['featured'] ?? false,
            'meta' => array_filter([...($product->meta ?? []), 'catalog' => true, 'hooks' => $item['hooks'] ?? null]),
        ]);
        $product->deleted_at = null;
        $product->save();
    }

    /** Image names of gallery blocks become files on the uploads disk. */
    protected function withImages(array $blocks): array
    {
        foreach ($blocks as &$block) {
            if ($block['type'] === 'gallery') {
                $block['data']['images'] = array_map($this->image(...), $block['data']['images']);
            }
        }

        return $blocks;
    }

    protected function image(string $name): string
    {
        $path = 'products/catalog/'.$name.'.webp';
        Storage::disk('uploads')->put($path, File::get(database_path('data/catalog/'.$name.'.webp')));

        return $path;
    }
}
