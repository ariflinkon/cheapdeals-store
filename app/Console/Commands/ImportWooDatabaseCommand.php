<?php

namespace App\Console\Commands;

use App\Models\AbandonedCart;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductFile;
use App\Models\Review;
use App\Models\User;
use App\Support\Phone;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Moves the running WooCommerce shop into this one straight from its database: products and their files, customers,
 * orders with exact lines, notes and order keys, download rights and history, abandoned carts, reviews and page views.
 *
 *   php artisan cheapdeals:import-woo /home/USER/domains/cheapdeals.live/public_html
 *
 * The old database is only read. Nobody is e-mailed. Run it again right after switching the site over: only orders
 * that are new or changed in the old shop since the last run are written, so work done here is not overwritten.
 */
class ImportWooDatabaseCommand extends Command
{
    protected $signature = 'cheapdeals:import-woo {path : Folder of the old WordPress site (holds wp-config.php)}';

    protected $description = 'Import everything from the old WooCommerce database (read-only for the old shop)';

    protected const STATUSES = ['pending' => 'pending', 'processing' => 'processing', 'completed' => 'completed', 'on-hold' => 'on_hold',
        'cancelled' => 'cancelled', 'refunded' => 'refunded', 'failed' => 'failed'];

    protected string $root;

    protected Connection $woo;

    /** @var array<int, int> WooCommerce product id => product id */
    protected array $products = [];

    /** @var array<string, int> e-mail => user id */
    protected array $users = [];

    protected array $report = [];

    public function handle(): int
    {
        $this->root = rtrim($this->argument('path'), '/');
        config(['mail.default' => 'array']);
        activity()->disableLogging();
        $this->woo = $this->connect();

        try {
            DB::transaction(function () {
                $this->importProducts();
                $this->importCustomers();
                $this->importOrders();
                $this->importCartflowsCarts();
                $this->importRecoveryCarts();
                $this->importReviews();
                $this->importPageViews();
                $this->refreshSalesCounts();
            });
            $this->call('shebafile:grant-access');
            DB::transaction(fn () => $this->importDownloads());
        } finally {
            activity()->enableLogging();
        }

        $this->table(['What', 'Count'], collect($this->report)->map(fn ($count, $what) => [str_replace('_', ' ', $what), $count])->values()->all());

        return self::SUCCESS;
    }

    /** The old site's own database settings, read from its wp-config.php (tests bring their own "woo" connection). */
    protected function connect(): Connection
    {
        if (! config('database.connections.woo')) {
            $config = File::get($this->root.'/wp-config.php');
            $value = function (string $name) use ($config): string {
                if (! preg_match("/define\(\s*['\"]{$name}['\"]\s*,\s*(['\"])(.*?)\\1\s*\)/", $config, $m)) {
                    throw new RuntimeException("{$name} was not found in wp-config.php");
                }

                return stripslashes($m[2]);
            };
            [$host, $port] = explode(':', $value('DB_HOST')) + [1 => '3306'];
            config(['database.connections.woo' => [
                ...config('database.connections.mysql'),
                'host' => $host, 'port' => $port, 'database' => $value('DB_NAME'), 'username' => $value('DB_USER'), 'password' => $value('DB_PASSWORD'),
                'prefix' => preg_match('/\$table_prefix\s*=\s*[\'"](\w+)[\'"]/', $config, $m) ? $m[1] : 'wp_',
            ]]);
        }

        return DB::connection('woo');
    }

    // ── Products ─────────────────────────────────────────────────────────────

    protected function importProducts(): void
    {
        $posts = $this->woo->table('posts')->where('post_type', 'product')->whereIn('post_status', ['publish', 'draft', 'private'])->orderBy('ID')->get();
        $meta = $this->meta('postmeta', 'post_id', $posts->pluck('ID'), ['_regular_price', '_sale_price', '_downloadable_files', '_wp_old_slug']);

        foreach ($posts as $post) {
            $product = Product::withTrashed()->where('legacy_id', $post->ID)->first();
            if (! $product) {
                $product = Product::create([
                    'legacy_id' => $post->ID, 'sku' => (string) $post->ID, // the id the Facebook pixel already knows this product by
                    'name' => $this->translatable($post->post_title), 'type' => 'download',
                    'status' => $post->post_status === 'publish' ? 'published' : 'draft', 'visibility' => 'hidden',
                    'short_description' => $this->translatable($post->post_excerpt), 'description' => $this->translatable($post->post_content),
                    'regular_price' => (float) ($meta[$post->ID]['_regular_price'] ?? 0),
                    'sale_price' => filled($meta[$post->ID]['_sale_price'] ?? null) ? (float) $meta[$post->ID]['_sale_price'] : null,
                    'published_at' => $post->post_status === 'publish' ? $this->utc($post->post_date_gmt) : null,
                    'source' => 'import', 'meta' => ['legacy_name' => $post->post_title, 'legacy_slug' => rawurldecode($post->post_name)],
                ]);
                $this->count('products');
            }
            $this->products[(int) $post->ID] = $product->id;
            $this->importFiles($product, $this->unserialize($meta[$post->ID]['_downloadable_files'] ?? ''));
        }
    }

    protected function importFiles(Product $product, array $files): void
    {
        $sort = 0;
        foreach ($files as $id => $file) {
            $url = (string) ($file['file'] ?? '');
            $stored = ProductFile::query()->firstOrNew(['product_id' => $product->id, 'legacy_id' => (string) $id]);
            if ($url === '' || $stored->exists) {
                continue;
            }
            $stored->fill(['name' => $file['name'] ?: 'Download', 'is_active' => true, 'sort' => $sort++]);

            if (str_contains($url, '/wp-content/uploads/')) {
                $relative = rawurldecode(Str::after((string) strtok($url, '?'), '/wp-content/uploads/'));
                $source = $this->root.'/wp-content/uploads/'.$relative;
                if (! is_file($source)) {
                    throw new RuntimeException("Download file of product {$product->legacy_id} is missing: {$relative}");
                }
                $path = 'products/'.$product->id.'/'.basename($relative);
                Storage::disk('local')->put($path, File::get($source));
                $stored->fill(['disk' => 'local', 'path' => $path, 'size' => filesize($source), 'mime' => File::mimeType($source) ?: null]);
            } else {
                $stored->external_url = $url;
            }
            $stored->save();
            $this->count('product_files');
        }
    }

    // ── Customers ────────────────────────────────────────────────────────────

    protected function importCustomers(): void
    {
        $this->users = User::withTrashed()->pluck('id', 'email')->all();
        $consents = $this->hasTable('sheba_consents')
            ? $this->woo->table('sheba_consents')->where('consent', 1)->get()->mapWithKeys(fn ($row) => [(string) Phone::normalize($row->phone) => $row->updated_at])
            : collect();

        $this->woo->table('wc_customer_lookup')->orderBy('customer_id')->get()->each(function ($row) use ($consents) {
            $phone = Phone::normalize($row->billing_phone ?? null);
            $this->customer($row->email, trim($row->first_name.' '.$row->last_name), $phone, $this->utc($row->date_registered ?? $row->date_last_active), $consents->get((string) $phone));
        });
        $this->woo->table('wc_orders as o')->leftJoin('wc_order_addresses as a', fn ($join) => $join->on('a.order_id', '=', 'o.id')->where('a.address_type', 'billing'))
            ->where('o.type', 'shop_order')->orderBy('o.id')->select('o.id', 'o.billing_email', 'o.date_created_gmt', 'a.first_name', 'a.last_name', 'a.phone')
            ->chunk(1000, function (Collection $rows) use ($consents) {
                foreach ($rows as $row) {
                    $phone = Phone::normalize($row->phone);
                    $this->customer($row->billing_email, trim($row->first_name.' '.$row->last_name), $phone, $this->utc($row->date_created_gmt), $consents->get((string) $phone));
                }
            });
    }

    protected function customer(?string $email, string $name, ?string $phone, ?CarbonImmutable $since, ?string $consentAt = null): void
    {
        $email = mb_strtolower(trim((string) $email));
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return;
        }
        if (isset($this->users[$email])) {
            $user = User::withTrashed()->where('id', $this->users[$email])->where('source', 'import')->whereNull('phone')->first();
            if ($phone && $user) {
                $user->forceFill(['phone' => $phone])->saveQuietly();
            }

            return;
        }
        $user = new User;
        $user->forceFill([
            'name' => $name ?: Str::before($email, '@'), 'email' => $email, 'phone' => $phone, 'status' => User::STATUS_ACTIVE, 'country' => 'BD', 'source' => 'import',
            'phone_marketing_consent' => $consentAt !== null, 'phone_marketing_consent_at' => $consentAt ? $this->utc($consentAt) : null,
            'created_at' => $since ?? now(), 'updated_at' => $since ?? now(),
        ]);
        $user->timestamps = false;
        $user->saveQuietly();
        $user->assignRole('customer');
        $this->users[$email] = $user->id;
        $this->count('customers');
    }

    // ── Orders ───────────────────────────────────────────────────────────────

    protected function importOrders(): void
    {
        $known = Order::withTrashed()->whereNotNull('legacy_id')->get(['legacy_id', 'meta'])
            ->mapWithKeys(fn (Order $order) => [$order->legacy_id => $order->meta['updated_at_gmt'] ?? null])->all();

        $this->woo->table('wc_orders')->where('type', 'shop_order')->orderBy('id')->chunk(250, function (Collection $chunk) use ($known) {
            $orders = $chunk->reject(fn ($o) => array_key_exists((string) $o->id, $known) && $known[(string) $o->id] === $o->date_updated_gmt);
            if ($orders->isEmpty()) {
                return;
            }
            $ids = $orders->pluck('id');
            $details = $this->woo->table('wc_order_operational_data')->whereIn('order_id', $ids)->get()->keyBy('order_id');
            $billing = $this->woo->table('wc_order_addresses')->whereIn('order_id', $ids)->where('address_type', 'billing')->get()->keyBy('order_id');
            $meta = $this->meta('wc_orders_meta', 'order_id', $ids);
            $items = $this->woo->table('woocommerce_order_items')->whereIn('order_id', $ids)->where('order_item_type', 'line_item')->orderBy('order_item_id')->get();
            $itemMeta = $this->meta('woocommerce_order_itemmeta', 'order_item_id', $items->pluck('order_item_id'), ['_product_id', '_qty', '_line_total', '_line_subtotal']);
            $notes = $this->woo->table('comments')->whereIn('comment_post_ID', $ids)->where('comment_type', 'order_note')->orderBy('comment_ID')->get();
            $noteMeta = $this->meta('commentmeta', 'comment_id', $notes->pluck('comment_ID'), ['is_customer_note']);

            foreach ($orders as $row) {
                $status = self::STATUSES[Str::after($row->status === 'trash' ? ($meta[$row->id]['_wp_trash_meta_status'] ?? '') : $row->status, 'wc-')] ?? null;
                if (! $status) {
                    $this->importDraft($row, $billing->get($row->id), $items->where('order_id', $row->id), $itemMeta);

                    continue;
                }
                $order = $this->importOrder($row, $status, $details->get($row->id), $billing->get($row->id), $meta[$row->id] ?? []);
                $this->importItems($order, $items->where('order_id', $row->id), $itemMeta);
                $this->importNotes($order, $notes->where('comment_post_ID', $row->id), $noteMeta);
                $this->count($row->status === 'trash' ? 'orders_in_trash' : 'orders_'.$status);
            }
        });
    }

    protected function importOrder(object $row, string $status, ?object $details, ?object $billing, array $meta): Order
    {
        $order = Order::withTrashed()->firstOrNew(['legacy_id' => (string) $row->id]);
        $email = mb_strtolower(trim((string) $row->billing_email)) ?: null;
        $discount = (float) ($details->discount_total_amount ?? 0);
        $paidAt = $this->utc($details->date_paid_gmt ?? null);
        $created = $this->utc($row->date_created_gmt) ?? now();
        $attribution = fn (string $key) => $meta['_wc_order_attribution_'.$key] ?? null;
        parse_str((string) parse_url((string) $attribution('session_entry'), PHP_URL_QUERY), $query);

        $order->forceFill([
            'number' => (string) $row->id,
            'order_key' => $details->order_key ?? null, // old e-mails and thank-you links carry this key
            'user_id' => $this->users[$email] ?? null,
            'status' => $status,
            'currency' => $row->currency ?: 'BDT',
            'subtotal' => (float) $row->total_amount + $discount - (float) $row->tax_amount,
            'discount_total' => $discount,
            'tax_total' => (float) $row->tax_amount,
            'total' => (float) $row->total_amount,
            'refunded_total' => $status === 'refunded' ? (float) $row->total_amount : 0,
            'customer_name' => trim(($billing->first_name ?? '').' '.($billing->last_name ?? '')) ?: null,
            'customer_email' => $email,
            'customer_phone' => Phone::normalize($billing->phone ?? null) ?? (($billing->phone ?? null) ?: null),
            'billing' => array_filter(collect((array) $billing)->only(['company', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country'])->all()) ?: null,
            'customer_note' => $row->customer_note ?: null,
            'payment_method' => $row->payment_method === 'paystation_payment_gateway' ? 'paystation' : ($row->payment_method ?: null),
            'payment_method_title' => $row->payment_method_title ?: null,
            'transaction_id' => $row->transaction_id ?: null,
            'paid_at' => $paidAt,
            'completed_at' => $this->utc($details->date_completed_gmt ?? null),
            'cancelled_at' => $status === 'cancelled' ? $this->utc($row->date_updated_gmt) : null,
            'attribution' => array_filter([
                'source_type' => $attribution('source_type'), 'utm_source' => $attribution('utm_source'), 'utm_medium' => $attribution('utm_medium'),
                'utm_campaign' => $attribution('utm_campaign'), 'utm_content' => $attribution('utm_content'), 'utm_term' => $attribution('utm_term'),
                'utm_id' => $attribution('utm_id'), 'fbclid' => $query['fbclid'] ?? null, 'referrer' => $attribution('referrer'),
                'landing_page' => $attribution('session_entry') ? Str::limit((string) strtok($attribution('session_entry'), '?'), 500, '') : null,
            ], filled(...)) ?: null,
            'ip_address' => $row->ip_address ?: null,
            'user_agent' => $row->user_agent ? Str::limit($row->user_agent, 509, '') : null,
            'device_type' => $attribution('device_type') ? mb_strtolower($attribution('device_type')) : null,
            'locale' => 'bn',
            // Somebody may be on the payment page right now: when that order is paid it must count and be delivered like any new one.
            'created_via' => $status === 'pending' ? 'checkout' : 'import',
            'meta' => array_filter([
                'updated_at_gmt' => $row->date_updated_gmt,
                'purchase_tracked_browser' => $status === 'pending' ? null : true, // the old site already reported this sale to the pixel
                'cart_session' => $meta['_cartflows_ca_session_id'] ?? null,
                'checkout_step' => isset($meta['_wcf_checkout_id']) ? (int) $meta['_wcf_checkout_id'] : null,
            ]),
            'created_at' => $created,
            'updated_at' => $this->utc($row->date_updated_gmt) ?? $created,
            'deleted_at' => $row->status === 'trash' ? CarbonImmutable::createFromTimestamp((int) ($meta['_wp_trash_meta_time'] ?? time()), config('app.timezone')) : null,
        ]);
        $this->saveAsIs($order);

        return $order;
    }

    protected function importItems(Order $order, Collection $items, array $meta): void
    {
        $order->items()->delete();
        foreach ($items as $row) {
            $quantity = max(1, (int) ($meta[$row->order_item_id]['_qty'] ?? 1));
            $total = (float) ($meta[$row->order_item_id]['_line_total'] ?? 0);
            $item = $order->items()->make([
                'product_id' => $this->products[(int) ($meta[$row->order_item_id]['_product_id'] ?? 0)] ?? null,
                'name' => $row->order_item_name, 'quantity' => $quantity, 'unit_price' => round($total / $quantity, 2), 'total' => $total, 'kind' => 'product',
            ]);
            $this->saveAsIs($item->forceFill(['created_at' => $order->created_at, 'updated_at' => $order->created_at]));
            $this->count('order_lines');
        }
    }

    protected function importNotes(Order $order, Collection $notes, array $meta): void
    {
        $order->notes()->delete();
        DB::table('order_notes')->insert($notes->map(fn ($note) => [
            'order_id' => $order->id,
            'note' => trim(strip_tags($note->comment_content)),
            'is_customer_visible' => (bool) ($meta[$note->comment_ID]['is_customer_note'] ?? false),
            'is_system' => $note->comment_author === 'WooCommerce',
            'created_at' => $at = $this->utc($note->comment_date_gmt) ?? $order->created_at,
            'updated_at' => $at,
        ])->values()->all());
        $this->count('order_notes', $notes->count());
    }

    /** A checkout the customer never submitted: WooCommerce hides these from the order list, here they are abandoned carts. */
    protected function importDraft(object $row, ?object $billing, Collection $items, array $meta): void
    {
        $lines = $items->map(fn ($item) => $this->cartLine((int) ($meta[$item->order_item_id]['_product_id'] ?? 0), (int) ($meta[$item->order_item_id]['_qty'] ?? 1)))->filter()->values()->all();
        $email = mb_strtolower(trim((string) $row->billing_email)) ?: null;
        $phone = Phone::normalize($billing->phone ?? null);
        if (! $lines && ! $email && ! $phone) {
            $this->count('empty_drafts_without_contact_or_product');

            return;
        }
        $this->cart('draft-'.$row->id, $email, $phone, trim(($billing->first_name ?? '').' '.($billing->last_name ?? '')), $lines, (float) $row->total_amount,
            $this->utc($row->date_created_gmt), $this->utc($row->date_updated_gmt));
        $this->count('unfinished_checkouts');
    }

    // ── Abandoned carts ──────────────────────────────────────────────────────

    protected function importCartflowsCarts(): void
    {
        if (! $this->hasTable('cartflows_ca_cart_abandonment')) {
            return;
        }
        $bySession = Order::query()->whereNotNull('legacy_id')->whereNotNull('meta')->get(['id', 'meta'])
            ->filter(fn (Order $order) => filled($order->meta['cart_session'] ?? null))->mapWithKeys(fn (Order $order) => [$order->meta['cart_session'] => $order->id]);
        $byLegacyId = Order::query()->whereNotNull('legacy_id')->pluck('id', 'legacy_id');

        $this->woo->table('cartflows_ca_cart_abandonment')->orderBy('id')->chunk(500, function (Collection $rows) use ($bySession, $byLegacyId) {
            foreach ($rows as $row) {
                $fields = $this->unserialize($row->other_fields);
                $lines = collect($this->unserialize($row->cart_contents))->map(fn ($line) => $this->cartLine((int) ($line['product_id'] ?? 0), (int) ($line['quantity'] ?? 1)))->filter()->values()->all();
                $at = CarbonImmutable::parse($row->time, 'Asia/Dhaka')->setTimezone(config('app.timezone')); // this plugin wrote local time
                $recovered = $row->order_status === 'completed';
                $this->cart('wcf-'.$row->session_id, $row->email, Phone::normalize($fields['wcf_phone_number'] ?? null), trim(($fields['wcf_first_name'] ?? '').' '.($fields['wcf_last_name'] ?? '')),
                    $lines, (float) $row->cart_total, $at, $at, $recovered ? $at : null, $recovered ? ($byLegacyId[(string) $row->order_id] ?? $bySession[$row->session_id] ?? null) : null);
                $this->count('carts_'.$row->order_status);
            }
        });
    }

    /** Carts of the second recovery plugin (Sheba Recovery, November). One the first plugin also caught only adds its phone number. */
    protected function importRecoveryCarts(): void
    {
        if (! $this->hasTable('sheba_carts')) {
            return;
        }
        $byLegacyId = Order::query()->whereNotNull('legacy_id')->pluck('id', 'legacy_id');
        $this->woo->table('sheba_carts')->where('is_abandoned', 1)->orderBy('id')->chunk(500, function (Collection $rows) use ($byLegacyId) {
            foreach ($rows as $row) {
                $at = $this->utc($row->created_at) ?? now();
                $phone = Phone::normalize($row->phone);
                $email = mb_strtolower(trim($row->email)) ?: null;
                $same = $email ? AbandonedCart::query()->where('email', $email)->where('token', 'like', 'wcf-%')->whereBetween('created_at', [$at->subHours(3), $at->addHours(3)])->first() : null;
                if ($same) {
                    $same->timestamps = false;
                    $same->forceFill(['phone' => $same->phone ?: $phone])->saveQuietly();
                    $this->count('recovery_carts_already_covered');

                    continue;
                }
                $lines = collect(json_decode((string) $row->items, true) ?: [])->map(fn ($line) => $this->cartLine((int) ($line['product_id'] ?? 0), (int) ($line['qty'] ?? 1)))->filter()->values()->all();
                $bought = $row->status === 'purchased';
                $this->cart('sheba-'.$row->id, $email, $phone, $row->customer_name, $lines, (float) $row->cart_total, $at, $this->utc($row->last_activity) ?? $at,
                    $bought ? $this->utc($row->updated_at) : null, $bought ? ($byLegacyId[(string) $row->order_id] ?? null) : null);
                $this->count('recovery_carts');
            }
        });
    }

    protected function cart(string $token, ?string $email, ?string $phone, ?string $name, array $lines, float $value, ?CarbonImmutable $createdAt,
        ?CarbonImmutable $updatedAt, ?CarbonImmutable $recoveredAt = null, ?int $orderId = null): void
    {
        $email = $email ? mb_strtolower(trim($email)) : null;
        $cart = AbandonedCart::query()->firstOrNew(['token' => Str::limit($token, 40, '')]);
        $this->saveAsIs($cart->forceFill([
            'user_id' => $this->users[$email] ?? null, 'email' => $email, 'phone' => $phone, 'name' => trim((string) $name) ?: null, 'lines' => $lines, 'value' => $value,
            'locale' => 'bn', 'marketing_consent' => false, 'recovered_at' => $recoveredAt, 'recovered_order_id' => $orderId,
            'created_at' => $createdAt ?? now(), 'updated_at' => $updatedAt ?? $createdAt ?? now(),
        ]));
    }

    /** @return array{product_id: int, quantity: int}|null */
    protected function cartLine(int $legacyProductId, int $quantity): ?array
    {
        $id = $this->products[$legacyProductId] ?? null;

        return $id ? ['product_id' => $id, 'quantity' => max(1, $quantity)] : null;
    }

    // ── Reviews, page views, downloads ───────────────────────────────────────

    protected function importReviews(): void
    {
        $rows = $this->woo->table('comments')->where('comment_type', 'review')->get();
        $meta = $this->meta('commentmeta', 'comment_id', $rows->pluck('comment_ID'), ['rating']);
        foreach ($rows as $row) {
            $productId = $this->products[(int) $row->comment_post_ID] ?? null;
            $userId = $this->users[mb_strtolower($row->comment_author_email)] ?? null;
            $at = $this->utc($row->comment_date_gmt) ?? now();
            if (! $productId || Review::query()->where(['product_id' => $productId, 'source' => 'import', 'author_name' => $row->comment_author, 'created_at' => $at])->exists()) {
                continue;
            }
            $this->saveAsIs((new Review)->forceFill([
                'product_id' => $productId, 'user_id' => $userId, 'author_name' => $row->comment_author, 'rating' => min(5, max(1, (int) ($meta[$row->comment_ID]['rating'] ?? 5))),
                'body' => $row->comment_content, 'status' => $row->comment_approved === '1' ? 'approved' : 'pending', 'source' => 'import', 'created_at' => $at, 'updated_at' => $at,
            ]));
            $this->count('reviews');
        }
    }

    /** Daily landing page visits (CartFlows) become product page views in the reports. */
    protected function importPageViews(): void
    {
        if (! $this->hasTable('cartflows_visits')) {
            return;
        }
        // A landing page belongs to the product most of its orders bought.
        $votes = [];
        Order::query()->whereNotNull('legacy_id')->whereNotNull('meta')->with('items:id,order_id,product_id')->get(['id', 'meta'])->each(function (Order $order) use (&$votes) {
            $step = $order->meta['checkout_step'] ?? null;
            $productId = $order->items->first()?->product_id;
            if ($step && $productId) {
                $votes[$step][$productId] = ($votes[$step][$productId] ?? 0) + 1;
            }
        });
        $views = [];
        foreach ($this->woo->table('cartflows_visits')->whereIn('step_id', array_keys($votes))->selectRaw('step_id, date(date_visited) as day, count(*) as total')->groupByRaw('step_id, date(date_visited)')->get() as $row) {
            arsort($votes[$row->step_id]);
            $key = array_key_first($votes[$row->step_id]).'|'.$row->day;
            $views[$key] = ($views[$key] ?? 0) + (int) $row->total;
        }
        foreach ($views as $key => $total) {
            [$productId, $day] = explode('|', $key);
            $stat = DB::table('product_daily_stats')->where('product_id', $productId)->where('date', $day);
            if (! $stat->exists()) {
                DB::table('product_daily_stats')->insert(['product_id' => $productId, 'date' => $day, 'views' => $total]);
            } elseif ($stat->value('views') < $total) {
                $stat->update(['views' => $total]);
            }
        }
        $this->count('page_views', array_sum($views));
    }

    protected function importDownloads(): void
    {
        $rights = DB::table('entitlements as e')->join('orders as o', 'o.id', '=', 'e.order_id')->whereNotNull('o.legacy_id')->select('e.id', 'e.product_id', 'e.user_id', 'o.legacy_id')->get()
            ->keyBy(fn ($row) => $row->legacy_id.'|'.$row->product_id);
        $files = ProductFile::query()->whereNotNull('legacy_id')->pluck('id', 'legacy_id');
        $permissions = $this->woo->table('woocommerce_downloadable_product_permissions')->get()->keyBy('permission_id');
        $rightOf = fn ($permission) => $rights->get($permission->order_id.'|'.($this->products[(int) $permission->product_id] ?? 0));

        foreach ($permissions->groupBy(fn ($permission) => $rightOf($permission)?->id ?? 0) as $id => $group) {
            if ($id) {
                DB::table('entitlements')->where('id', $id)->where('downloads_used', '<', $group->sum('download_count'))->update(['downloads_used' => $group->sum('download_count')]);
            }
        }

        // Log rows have no old id here: continue after the newest one brought over last time.
        $last = (int) DB::table('settings')->where('key', 'woo_import_log')->value('value');
        $this->woo->table('wc_download_log')->where('download_log_id', '>', $last)->orderBy('download_log_id')->chunk(1000, function (Collection $rows) use ($permissions, $rightOf, $files, &$last) {
            $insert = [];
            foreach ($rows as $row) {
                $last = (int) $row->download_log_id;
                $permission = $permissions->get($row->permission_id);
                $right = $permission ? $rightOf($permission) : null;
                if (! $right) {
                    $this->count('downloads_of_withdrawn_access');

                    continue;
                }
                $at = $this->utc($row->timestamp);
                $insert[] = ['entitlement_id' => $right->id, 'product_file_id' => $files[$permission->download_id] ?? null, 'user_id' => $right->user_id, 'ip_address' => $row->user_ip_address ?: null, 'created_at' => $at];
                DB::table('entitlements')->where('id', $right->id)->update(['last_downloaded_at' => $at]);
            }
            DB::table('download_logs')->insert($insert);
            $this->count('downloads', count($insert));
        });
        DB::table('settings')->updateOrInsert(['key' => 'woo_import_log'], ['value' => (string) $last]);
    }

    protected function refreshSalesCounts(): void
    {
        DB::table('products')->update(['sales_count' => DB::raw("(select coalesce(sum(oi.quantity), 0) from order_items oi join orders o on o.id = oi.order_id
            where oi.product_id = products.id and o.status in ('processing', 'completed') and o.deleted_at is null)")]);
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    /** Keeps the old dates, and fires no events: importing must not e-mail, track or deliver anything. */
    protected function saveAsIs(Model $model): void
    {
        $model->timestamps = false;
        $model->saveQuietly();
    }

    /** @return array<int|string, array<string, string>> id => [key => value] */
    protected function meta(string $table, string $idColumn, Collection $ids, ?array $keys = null): array
    {
        $out = [];
        foreach ($ids->chunk(1000) as $chunk) {
            foreach ($this->woo->table($table)->whereIn($idColumn, $chunk)->when($keys, fn ($query) => $query->whereIn('meta_key', $keys))->get([$idColumn, 'meta_key', 'meta_value']) as $row) {
                $out[$row->{$idColumn}][$row->meta_key] = $row->meta_value;
            }
        }

        return $out;
    }

    /** WordPress stores UTC; this shop stores its own time zone. */
    protected function utc(?string $value): ?CarbonImmutable
    {
        return blank($value) || str_starts_with($value, '0000') ? null : CarbonImmutable::parse($value, 'UTC')->setTimezone(config('app.timezone'));
    }

    protected function translatable(?string $text): ?array
    {
        $text = trim((string) $text);

        return $text === '' ? null : [preg_match('/\p{Bengali}/u', strip_tags($text)) ? 'bn' : 'en' => $text];
    }

    protected function unserialize(?string $value): array
    {
        $data = blank($value) ? [] : @unserialize($value, ['allowed_classes' => false]);

        return is_array($data) ? $data : [];
    }

    protected function hasTable(string $table): bool
    {
        return $this->woo->getSchemaBuilder()->hasTable($table);
    }

    protected function count(string $what, int $by = 1): void
    {
        $this->report[$what] = ($this->report[$what] ?? 0) + $by;
    }
}
