<?php

namespace Tests\Feature;

use App\Models\AbandonedCart;
use App\Models\DownloadLog;
use App\Models\Entitlement;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Support\Settings;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class WooMoveTest extends TestCase
{
    protected string $site;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Notification::fake();
        $this->site = sys_get_temp_dir().'/woo-'.uniqid();
        File::ensureDirectoryExists($this->site.'/wp-content/uploads/woocommerce_uploads');
        File::put($this->site.'/wp-content/uploads/woocommerce_uploads/guide.pdf', '%PDF-1.4 guide');
        config(['database.connections.woo' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => 'wp_']]);
        DB::purge('woo');
        $this->oldShop();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->site);
        parent::tearDown();
    }

    protected function oldShop(): void
    {
        $tables = [
            'posts' => ['ID', 'post_type', 'post_status', 'post_title', 'post_name', 'post_excerpt', 'post_content', 'post_date_gmt'],
            'postmeta' => ['post_id', 'meta_key', 'meta_value'],
            'wc_customer_lookup' => ['customer_id', 'email', 'first_name', 'last_name', 'billing_phone', 'date_registered', 'date_last_active'],
            'wc_orders' => ['id', 'type', 'status', 'currency', 'tax_amount', 'total_amount', 'billing_email', 'date_created_gmt', 'date_updated_gmt', 'payment_method', 'payment_method_title', 'transaction_id', 'ip_address', 'user_agent', 'customer_note'],
            'wc_orders_meta' => ['order_id', 'meta_key', 'meta_value'],
            'wc_order_operational_data' => ['order_id', 'order_key', 'date_paid_gmt', 'date_completed_gmt', 'discount_total_amount'],
            'wc_order_addresses' => ['order_id', 'address_type', 'first_name', 'last_name', 'phone', 'city', 'country'],
            'woocommerce_order_items' => ['order_item_id', 'order_id', 'order_item_type', 'order_item_name'],
            'woocommerce_order_itemmeta' => ['order_item_id', 'meta_key', 'meta_value'],
            'comments' => ['comment_ID', 'comment_post_ID', 'comment_type', 'comment_author', 'comment_author_email', 'comment_content', 'comment_date_gmt', 'comment_approved'],
            'commentmeta' => ['comment_id', 'meta_key', 'meta_value'],
            'woocommerce_downloadable_product_permissions' => ['permission_id', 'download_id', 'product_id', 'order_id', 'download_count'],
            'wc_download_log' => ['download_log_id', 'timestamp', 'permission_id', 'user_ip_address'],
            'cartflows_ca_cart_abandonment' => ['id', 'email', 'cart_contents', 'cart_total', 'session_id', 'other_fields', 'order_status', 'time', 'order_id'],
            'cartflows_visits' => ['id', 'step_id', 'date_visited'],
        ];
        foreach ($tables as $table => $columns) {
            Schema::connection('woo')->create($table, function (Blueprint $blueprint) use ($columns) {
                foreach ($columns as $column) {
                    $blueprint->text($column)->nullable();
                }
            });
        }

        $this->old('posts', ['ID' => 44, 'post_type' => 'product', 'post_status' => 'publish', 'post_title' => 'Excel Shop', 'post_name' => 'excel-shop-pro', 'post_date_gmt' => '2026-10-19 10:00:00']);
        $this->old('postmeta', ['post_id' => 44, 'meta_key' => '_regular_price', 'meta_value' => '190']);
        $this->old('postmeta', ['post_id' => 44, 'meta_key' => '_downloadable_files', 'meta_value' => serialize(['file-1' => ['name' => 'Guide', 'file' => 'https://cheapdeals.live/wp-content/uploads/woocommerce_uploads/guide.pdf']])]);
        $this->old('wc_customer_lookup', ['customer_id' => 1, 'email' => 'Rahim@Example.com', 'first_name' => 'Rahim', 'last_name' => 'Uddin', 'billing_phone' => '01712345678', 'date_last_active' => '2026-10-20 00:00:00']);
        $this->oldOrder(501, 'wc-completed', '2026-12-01 10:00:00', paid: true);
        $this->oldOrder(502, 'wc-pending', now('UTC')->subMinutes(5)->toDateTimeString());
        $this->oldOrder(503, 'trash', '2026-11-20 10:00:00');
        $this->old('wc_orders_meta', ['order_id' => 503, 'meta_key' => '_wp_trash_meta_status', 'meta_value' => 'wc-cancelled']);
        $this->old('comments', ['comment_ID' => 1, 'comment_post_ID' => 501, 'comment_type' => 'order_note', 'comment_author' => 'WooCommerce', 'comment_content' => 'Payment completed via PayStation.', 'comment_date_gmt' => '2026-12-01 10:01:00']);
        $this->old('woocommerce_downloadable_product_permissions', ['permission_id' => 7, 'download_id' => 'file-1', 'product_id' => 44, 'order_id' => 501, 'download_count' => 3]);
        $this->old('wc_download_log', ['download_log_id' => 1, 'timestamp' => '2026-12-01 10:05:00', 'permission_id' => 7, 'user_ip_address' => '1.2.3.4']);
        $this->old('cartflows_ca_cart_abandonment', ['id' => 1, 'email' => 'karim@example.com', 'cart_contents' => serialize([['product_id' => 44, 'quantity' => 1]]), 'cart_total' => 190, 'session_id' => 'abc',
            'other_fields' => serialize(['wcf_first_name' => 'Karim', 'wcf_phone_number' => '01812345678']), 'order_status' => 'abandoned', 'time' => '2026-12-02 15:00:00']);
        $this->old('cartflows_visits', ['id' => 1, 'step_id' => 25, 'date_visited' => '2026-12-01 09:00:00']);
        $this->old('wc_orders_meta', ['order_id' => 501, 'meta_key' => '_wcf_checkout_id', 'meta_value' => 25]);
    }

    protected function old(string $table, array $row): void
    {
        DB::connection('woo')->table($table)->insert($row);
    }

    protected function oldOrder(int $id, string $status, string $at, bool $paid = false): void
    {
        $this->old('wc_orders', ['id' => $id, 'type' => 'shop_order', 'status' => $status, 'currency' => 'BDT', 'tax_amount' => 0, 'total_amount' => 190, 'billing_email' => 'rahim@example.com',
            'date_created_gmt' => $at, 'date_updated_gmt' => $at, 'payment_method' => 'paystation_payment_gateway', 'transaction_id' => $paid ? 'TRX1' : null]);
        $this->old('wc_order_operational_data', ['order_id' => $id, 'order_key' => 'wc_order_key'.$id, 'date_paid_gmt' => $paid ? $at : null, 'discount_total_amount' => 0]);
        $this->old('wc_order_addresses', ['order_id' => $id, 'address_type' => 'billing', 'first_name' => 'Rahim', 'last_name' => 'Uddin', 'phone' => '01712345678', 'country' => 'BD']);
        $this->old('woocommerce_order_items', ['order_item_id' => $id, 'order_id' => $id, 'order_item_type' => 'line_item', 'order_item_name' => 'Excel Shop']);
        foreach (['_product_id' => 44, '_qty' => 1, '_line_total' => 190] as $key => $value) {
            $this->old('woocommerce_order_itemmeta', ['order_item_id' => $id, 'meta_key' => $key, 'meta_value' => $value]);
        }
    }

    protected function move(): void
    {
        $this->artisan('cheapdeals:import-woo', ['path' => $this->site])->assertSuccessful();
    }

    public function test_everything_in_the_old_shop_arrives_and_nobody_is_mailed(): void
    {
        $this->move();

        $order = Order::query()->where('number', '501')->firstOrFail();
        $this->assertSame('completed', $order->status);
        $this->assertEquals(190, $order->total);
        $this->assertSame('TRX1', $order->transaction_id);
        $this->assertSame('2026-12-01 16:00:00', $order->paid_at->toDateTimeString());
        $this->assertSame('Payment completed via PayStation.', $order->notes()->sole()->note);
        $this->assertSame('44', $order->items()->sole()->product->sku);

        $customer = User::query()->where('email', 'rahim@example.com')->sole();
        $this->assertSame('+8801712345678', $customer->phone);
        $this->assertTrue($order->user->is($customer));
        $this->assertSame('cancelled', Order::onlyTrashed()->where('number', '503')->sole()->status);

        $cart = AbandonedCart::query()->sole();
        $this->assertSame(['karim@example.com', '+8801812345678', 'Karim'], [$cart->email, $cart->phone, $cart->name]);
        $this->assertSame('2026-12-02 15:00:00', $cart->updated_at->toDateTimeString());

        $this->assertSame(3, Entitlement::query()->sole()->downloads_used);
        $this->assertSame('1.2.3.4', DownloadLog::query()->sole()->ip_address);
        Storage::disk('local')->assertExists($order->items()->sole()->product->files()->sole()->path);
        $this->assertDatabaseHas('product_daily_stats', ['views' => 1]);
        Notification::assertNothingSent();
    }

    public function test_a_second_run_brings_only_what_changed_since(): void
    {
        $this->move();
        Order::query()->where('number', '501')->firstOrFail()->addNote('Written in the new admin');
        DB::connection('woo')->table('wc_orders')->where('id', 502)->update(['status' => 'wc-cancelled', 'date_updated_gmt' => '2026-12-28 12:00:00']);
        $this->oldOrder(504, 'wc-failed', '2026-12-28 13:00:00');

        $this->move();

        $this->assertSame(2, Order::query()->where('number', '501')->firstOrFail()->notes()->count());
        $this->assertSame('cancelled', Order::query()->where('number', '502')->firstOrFail()->status);
        $this->assertSame('failed', Order::query()->where('number', '504')->firstOrFail()->status);
        $this->assertSame([4, 1, 1], [Order::withTrashed()->count(), AbandonedCart::count(), DownloadLog::count()]);
        Notification::assertNothingSent();
    }

    public function test_links_from_old_e_mails_still_reach_the_download(): void
    {
        $this->move();

        $page = $this->get('/?download_file=44&order=wc_order_key501&email=x&key=file-1')->assertRedirect()->headers->get('Location');
        $this->get($page)->assertOk()->assertSee('Guide');
        $this->get('/thank-you/?wcf-key=wc_order_key501&wcf-order=501')->assertRedirect(route('order.received', ['order' => '501', 'key' => 'wc_order_key501']));
        $this->get('/product/excel-shop-pro/')->assertRedirect(Product::query()->sole()->url());
        $this->get('/?download_file=44&order=wc_order_guess')->assertOk();
    }

    public function test_an_order_being_paid_during_the_switch_is_completed_only_when_paystation_confirms(): void
    {
        $this->move();
        app(Settings::class)->setGroup('payments', ['paystation_enabled' => true, 'paystation_mode' => 'live', 'paystation_merchant_id' => 'm', 'paystation_password' => 'p']);
        $invoice = 'WP20261229053000-502';
        $reply = fn (string $status) => Http::response(['status_code' => '200', 'data' => ['invoice_number' => $invoice, 'trx_status' => $status, 'payment_amount' => 190, 'trx_id' => 'T9']]);
        Http::fake(['*/transaction-status' => Http::sequence([$reply('processing'), $reply('successful')])]);
        $link = '/?wc-api=wc_gateway_paystation&status=Successful&invoice_number='.$invoice;

        $this->assertStringNotContainsString('wc_order_key', $this->get($link)->headers->get('Location'));
        $this->assertSame('pending', Order::query()->where('number', '502')->firstOrFail()->status);

        $this->get($link)->assertRedirect(route('order.received', ['order' => '502', 'key' => 'wc_order_key502']));
        $this->assertTrue(Order::query()->where('number', '502')->firstOrFail()->isPaid());
    }

    public function test_the_payment_return_address_never_reveals_an_older_order(): void
    {
        $this->move();

        $this->get('/?wc-api=wc_gateway_paystation&status=Successful&invoice_number=WP20261201100000-501')->assertRedirect(route('home'));
    }
}
