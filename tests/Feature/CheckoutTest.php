<?php

namespace Tests\Feature;

use App\Events\OrderPaid;
use App\Http\Middleware\CaptureAttribution;
use App\Models\Coupon;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\User;
use App\Payments\Gateways\EpsGateway;
use App\Payments\Gateways\TestGateway;
use App\Services\Auth\OrderCredentials;
use App\Support\RecentOrders;
use App\Support\Settings;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class CheckoutTest extends TestCase
{
    protected Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        app(Settings::class)->setGroup('payments', [
            'eps_enabled' => true,
            'eps_mode' => 'sandbox',
            'eps_merchant_id' => 'merchant-1',
            'eps_store_id' => 'store-1',
            'eps_username' => 'shop@example.com',
            'eps_password' => 'secret',
            'eps_hash_key' => 'HASHKEY123=',
        ]);

        $this->product = Product::create([
            'name' => ['bn' => 'অটোক্যাড কোর্স', 'en' => 'AutoCAD course'],
            'status' => 'published',
            'regular_price' => 1000,
            'sale_price' => 500,
        ]);
    }

    /** Fake EPS: token, initialize, and a verify answer. */
    protected function fakeEps(string $status = 'Success', ?string $amount = null): void
    {
        Http::fake([
            '*/v1/Auth/GetToken' => Http::response(['token' => 'jwt-token', 'expireDate' => now()->addHour()->toIso8601String()]),
            '*/v1/EPSEngine/InitializeEPS' => Http::response([
                'TransactionId' => 'eps-guid-1',
                'RedirectURL' => 'https://sandboxpg.eps.com.bd/PG?data=abc',
                'ErrorMessage' => '',
                'ErrorCode' => null,
            ]),
            '*/v1/EPSEngine/CheckMerchantTransactionStatus*' => fn (HttpRequest $request) => Http::response([
                'MerchantTransactionId' => $request['merchantTransactionId'],
                'EpsTransactionId' => 'C2549190401',
                'Status' => $status,
                'TotalAmount' => $amount ?? '500.00',
                'FinancialEntity' => 'bKash',
                'ErrorCode' => null,
                'ErrorMessage' => null,
            ]),
        ]);
    }

    protected function checkout(array $overrides = []): TestResponse
    {
        $this->post(route('cart.add', $this->product->id));

        return $this->post(route('checkout.store'), $overrides + [
            'name' => 'Karim Ahmed',
            'email' => 'Karim@Example.com',
            'phone' => '01712345678',
            'checkout_token' => str_repeat('a', 40),
        ]);
    }

    public function test_checkout_lists_recent_orders_with_phone_and_email_masked(): void
    {
        foreach (range(1, 7) as $i) {
            Order::create(['status' => $i === 7 ? 'failed' : ($i % 2 ? 'completed' : 'pending'), 'currency' => 'BDT', 'subtotal' => 500, 'total' => 500,
                'customer_name' => 'Rahim Uddin '.$i, 'customer_email' => 'rahim'.$i.'@gmail.com', 'customer_phone' => '0171234890'.$i]);
        }
        $this->post(route('cart.add', $this->product->id));

        $page = $this->get(route('checkout'))->assertOk()
            ->assertSee('Rahim Uddin 6')->assertSee('ra***@gmail.com')->assertSee(bn_digits('017****8906'))
            ->assertDontSee('rahim6@gmail.com')->assertDontSee(bn_digits('01712348906'))->assertDontSee('Rahim Uddin 7')
            ->assertSee('Rahim Uddin 2')->assertDontSee('Rahim Uddin 1');
        $this->assertSame(1, substr_count($page->getContent(), 'data-recent-more'));
        $this->assertSame(2, substr_count($page->getContent(), 'hidden data-more')); // three show, two wait behind the button
        $this->assertSame('017****8901', RecentOrders::maskPhone('+8801712348901'));

        // Only the newest order says when; the others and every product name are stand-in text.
        $this->assertSame(1, substr_count($page->getContent(), '<time class="rat"'));
        $this->assertSame(4, substr_count($page->getContent(), e(__('store.recent.hidden_time'))));
        $this->assertSame(5, substr_count($page->getContent(), e(__('store.recent.hidden_item'))));

        app(Settings::class)->set('checkout.recent_orders', false);
        $this->get(route('checkout'))->assertOk()->assertDontSee('data-recent', false);
    }

    public function test_x_hash_is_base64_hmac_sha512_of_the_value_with_the_raw_key(): void
    {
        $expected = base64_encode(hash_hmac('sha512', 'shop@example.com', 'HASHKEY123=', true));
        $this->assertSame($expected, app(EpsGateway::class)->hash('shop@example.com'));
    }

    public function test_guest_pays_with_eps_and_the_order_is_completed_once(): void
    {
        Event::fake([OrderPaid::class]);
        Notification::fake();
        Mail::fake();
        $this->fakeEps();

        $response = $this->checkout();
        $response->assertRedirect('https://sandboxpg.eps.com.bd/PG?data=abc');

        $order = Order::firstOrFail();
        $payment = Payment::firstOrFail();
        $this->assertSame('pending', $order->status);
        $this->assertSame('500.00', $order->total);
        $this->assertSame('karim@example.com', $order->customer_email);
        $this->assertSame('+8801712345678', $order->customer_phone);
        $this->assertSame('CD'.(100000 + $order->id), $order->number);
        $this->assertSame('pending', $payment->status);
        $this->assertGreaterThanOrEqual(10, strlen($payment->merchant_transaction_id));

        // Guest gets an account with a generated default password (e-mailed with the delivery later); nothing is e-mailed now.
        $user = User::where('email', 'karim@example.com')->firstOrFail();
        $this->assertNotNull($user->password);
        $this->assertTrue($user->must_set_password);
        $this->assertTrue(Hash::check(app(OrderCredentials::class)->defaultPassword($order), $user->password));
        $this->assertSame($user->id, $order->user_id);
        $this->assertFalse(auth('web')->check());
        Notification::assertNothingSent();

        Http::assertSent(function (HttpRequest $request) use ($payment) {
            if (! str_ends_with($request->url(), '/v1/EPSEngine/InitializeEPS')) {
                return false;
            }

            return $request->hasHeader('Authorization', 'Bearer jwt-token')
                && $request->header('x-hash')[0] === app(EpsGateway::class)->hash($payment->merchant_transaction_id)
                && $request['merchantTransactionId'] === $payment->merchant_transaction_id
                && $request['totalAmount'] == 500
                && $request['customerPhone'] === '01712345678'
                && str_contains($request['successUrl'], 'ref='.$payment->merchant_transaction_id);
        });
        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/v1/Auth/GetToken')
            && $r->header('x-hash')[0] === app(EpsGateway::class)->hash('shop@example.com'));

        // The customer comes back: only the server-side verification decides.
        $this->get(route('payment.return', ['eps', 'success', 'ref' => $payment->merchant_transaction_id]))
            ->assertRedirect(route('order.received', ['order' => $order->number, 'key' => $order->order_key]));

        $order->refresh();
        $this->assertSame('completed', $order->status);
        $this->assertNotNull($order->paid_at);
        $this->assertStringContainsString('bKash', $order->payment_method_title);
        $this->assertSame('success', $payment->fresh()->status);
        $this->assertSame(1, $this->product->fresh()->sales_count);

        // A second callback (refresh / double redirect) changes nothing.
        $this->get(route('payment.return', ['eps', 'success', 'ref' => $payment->merchant_transaction_id]));
        Event::assertDispatchedTimes(OrderPaid::class, 1);
        $this->assertSame(1, $this->product->fresh()->sales_count);

        $this->get(route('order.received', ['order' => $order->number, 'key' => $order->order_key]))
            ->assertOk()->assertSee(__('checkout.received.paid_title'));
        $this->get(route('order.received', ['order' => $order->number, 'key' => 'wrong']))->assertNotFound();
    }

    public function test_a_fake_success_redirect_without_gateway_confirmation_does_not_pay(): void
    {
        $this->fakeEps('Pending');
        $this->checkout();
        $payment = Payment::firstOrFail();

        $this->get(route('payment.return', ['eps', 'success', 'ref' => $payment->merchant_transaction_id, 'status' => 'success']));

        $this->assertSame('pending', Order::first()->status);
    }

    public function test_paid_amount_lower_than_the_total_puts_the_order_on_hold(): void
    {
        Event::fake([OrderPaid::class]);
        $this->fakeEps('Success', '100.00');
        $this->checkout();
        $payment = Payment::firstOrFail();

        $this->get(route('payment.return', ['eps', 'success', 'ref' => $payment->merchant_transaction_id]));

        $this->assertSame('on_hold', Order::first()->status);
        Event::assertNotDispatched(OrderPaid::class);
    }

    public function test_failed_payment_can_be_retried_with_a_new_attempt(): void
    {
        $this->fakeEps('Failed');
        $this->checkout();
        $order = Order::firstOrFail();
        $first = Payment::firstOrFail();

        $this->get(route('payment.return', ['eps', 'fail', 'ref' => $first->merchant_transaction_id]))
            ->assertSessionHasErrors('payment');
        $this->assertSame('failed', $order->fresh()->status);

        $this->post(route('order.pay', $order->number), ['key' => $order->order_key])
            ->assertRedirect('https://sandboxpg.eps.com.bd/PG?data=abc');
        $this->assertSame(2, $order->payments()->count());
    }

    public function test_the_same_checkout_form_never_creates_two_orders(): void
    {
        $this->fakeEps();
        $this->checkout();
        $this->checkout();

        $this->assertSame(1, Order::count());
    }

    public function test_coupon_and_order_bump(): void
    {
        Event::fake([OrderPaid::class]);
        $this->fakeEps('Success', '520.00');
        $bump = Product::create(['name' => ['en' => 'Template pack'], 'status' => 'published', 'regular_price' => 300]);
        $this->product->relatedProducts()->attach($bump->id, ['type' => 'order_bump', 'special_price' => 120]);
        $coupon = Coupon::create(['code' => 'MAX25', 'type' => 'percent', 'amount' => 25, 'max_discount' => 100]);

        $this->post(route('cart.add', $this->product->id));
        $this->post(route('cart.coupon'), ['coupon' => 'max25'])->assertSessionHasNoErrors();
        $this->get(route('checkout'))->assertOk()->assertSee('Template pack');

        $this->post(route('checkout.store'), [
            'name' => 'Karim', 'email' => 'karim@example.com', 'phone' => '01712345678',
            'bumps' => [$bump->id], 'checkout_token' => str_repeat('b', 40),
        ]);

        $order = Order::firstOrFail();
        $this->assertSame('620.00', $order->subtotal);       // 500 + 120 bump
        $this->assertSame('100.00', $order->discount_total);  // 25% capped at 100
        $this->assertSame('520.00', $order->total);
        $this->assertSame('order_bump', $order->items()->where('product_id', $bump->id)->value('kind'));

        $this->get(route('payment.return', ['eps', 'success', 'ref' => Payment::first()->merchant_transaction_id]));
        $this->assertSame(1, $coupon->fresh()->used_count);
    }

    public function test_bought_together_products_ticked_in_the_product_page_form_are_charged(): void
    {
        $this->fakeEps();
        $fbt = Product::create(['name' => ['en' => 'Template pack'], 'status' => 'published', 'regular_price' => 300]);
        $this->product->relatedProducts()->attach($fbt->id, ['type' => 'frequently_bought', 'special_price' => 250]);

        $this->post(route('checkout.express', $this->product->id), [
            'name' => 'Karim', 'email' => 'karim@example.com', 'phone' => '01712345678',
            'bumps' => [$fbt->id], 'checkout_token' => str_repeat('f', 40),
        ]);

        $order = Order::firstOrFail();
        $this->assertSame('750.00', $order->subtotal); // 500 + 250 together price
        $this->assertTrue($order->items()->where('product_id', $fbt->id)->exists());
    }

    public function test_expired_coupon_is_refused(): void
    {
        Coupon::create(['code' => 'old', 'type' => 'fixed', 'amount' => 50, 'ends_at' => now()->subDay()]);
        $this->post(route('cart.add', $this->product->id));

        $this->post(route('cart.coupon'), ['coupon' => 'OLD'])->assertSessionHasErrors('coupon');
    }

    public function test_coupon_typed_in_the_product_page_form_is_taken_off_the_order(): void
    {
        $this->fakeEps();
        Coupon::create(['code' => 'save10', 'type' => 'percent', 'amount' => 10]);

        $this->get($this->product->url())->assertOk()->assertSee('name="coupon"', false);
        $this->postJson(route('checkout.coupon', $this->product->id), ['coupon' => 'SAVE10'])->assertOk()->assertJson(['discount' => 50]);
        $this->postJson(route('checkout.coupon', $this->product->id), ['coupon' => 'NOPE'])->assertStatus(422)
            ->assertJson(['message' => __('checkout.coupon.invalid')]);

        $order = ['name' => 'Karim', 'email' => 'karim@example.com', 'phone' => '01712345678', 'checkout_token' => str_repeat('c', 40)];
        $this->post(route('checkout.express', $this->product->id), $order + ['coupon' => 'NOPE'])->assertSessionHasErrors('coupon');
        $this->assertSame(0, Order::count());

        // Trying codes never uses up the limit on placing orders.
        foreach (range(1, 12) as $try) {
            $this->postJson(route('checkout.coupon', $this->product->id), ['coupon' => 'NOPE'])->assertStatus(422);
        }
        $this->post(route('checkout.express', $this->product->id), $order + ['coupon' => 'SAVE10'])->assertSessionHasNoErrors();
        $this->assertSame('450.00', Order::firstOrFail()->total);
    }

    public function test_automatic_offer_shows_in_the_product_page_form_as_it_is_charged(): void
    {
        $this->fakeEps();
        $offer = Coupon::create(['code' => 'off70', 'type' => 'fixed', 'amount' => 70, 'auto_apply' => true]);
        Coupon::create(['code' => 'save10', 'type' => 'percent', 'amount' => 10]);
        app(Settings::class)->set('checkout.coupon_box', false); // automatic offers do not need the box

        $this->get($this->product->url())->assertOk()->assertSee('data-discount="70"', false)->assertSee(money(430));
        $this->postJson(route('checkout.coupon', $this->product->id))->assertOk()->assertJson(['discount' => 70]);

        $this->post(route('checkout.express', $this->product->id), ['name' => 'Karim', 'email' => 'karim@example.com',
            'phone' => '01712345678', 'checkout_token' => str_repeat('g', 40)])->assertSessionHasNoErrors();
        $this->assertSame('430.00', Order::firstOrFail()->total);

        app(Settings::class)->set('checkout.coupon_box', true);
        $this->postJson(route('checkout.coupon', $this->product->id), ['coupon' => 'SAVE10'])->assertOk()->assertJson(['discount' => 50]);

        $offer->update(['is_active' => false]);
        $this->get($this->product->url())->assertOk()->assertSee('data-discount="0"', false);
    }

    public function test_coupon_on_the_checkout_page_keeps_the_details_already_typed(): void
    {
        Coupon::create(['code' => 'save10', 'type' => 'percent', 'amount' => 10]);
        $this->post(route('cart.add', $this->product->id));

        $this->from(route('checkout'))->post(route('cart.coupon'), ['coupon' => 'SAVE10', 'name' => 'Karim Typed'])
            ->assertRedirect(route('checkout').'#coupon');
        $this->get(route('checkout'))->assertOk()->assertSee('SAVE10')->assertSee('Karim Typed');

        $this->from(route('checkout'))->delete(route('cart.coupon.remove'), ['name' => 'Karim Typed']);
        $this->get(route('checkout'))->assertOk()->assertDontSee('SAVE10')->assertSee('Karim Typed')->assertSee('id="coupon-code"', false);
    }

    public function test_switching_the_coupon_box_off_hides_it_and_refuses_codes(): void
    {
        $this->fakeEps();
        Coupon::create(['code' => 'save10', 'type' => 'percent', 'amount' => 10]);
        $this->post(route('cart.add', $this->product->id));
        $this->post(route('cart.coupon'), ['coupon' => 'SAVE10']); // applied before the switch
        app(Settings::class)->set('checkout.coupon_box', false);

        $this->get($this->product->url())->assertOk()->assertDontSee('name="coupon"', false);
        $this->get(route('cart'))->assertOk()->assertDontSee('name="coupon"', false);
        $this->get(route('checkout'))->assertOk()->assertDontSee('name="coupon"', false)->assertDontSee('SAVE10');
        $this->post(route('cart.coupon'), ['coupon' => 'SAVE10'])->assertNotFound();
        $this->postJson(route('checkout.coupon', $this->product->id), ['coupon' => 'SAVE10'])->assertNotFound();

        $this->checkout(['coupon' => 'SAVE10']);
        $this->assertSame('0.00', Order::firstOrFail()->discount_total);
    }

    public function test_free_products_complete_without_a_gateway(): void
    {
        Event::fake([OrderPaid::class]);
        Http::fake();
        $this->product->update(['regular_price' => 0, 'sale_price' => null]);

        $this->checkout()->assertRedirect();

        $this->assertSame('completed', Order::first()->status);
        Event::assertDispatchedTimes(OrderPaid::class, 1);
        Http::assertNothingSent();
    }

    public function test_reconcile_settles_payments_whose_customer_never_came_back(): void
    {
        $this->fakeEps();
        $this->checkout();
        Payment::query()->update(['created_at' => now()->subMinutes(10)]);

        $this->artisan('payments:reconcile')->assertSuccessful();

        $this->assertSame('completed', Order::first()->status);
    }

    public function test_stale_unpaid_orders_are_cancelled(): void
    {
        $this->fakeEps('Pending');
        $this->checkout();
        Order::query()->update(['created_at' => now()->subHours(30)]);
        Payment::query()->update(['created_at' => now()->subHours(30)]);

        $this->artisan('orders:expire-pending')->assertSuccessful();

        $this->assertSame('cancelled', Order::first()->status);
    }

    public function test_unpaid_orders_are_cancelled_after_the_minutes_set_and_only_when_switched_on(): void
    {
        $this->fakeEps('Pending');
        $this->checkout();
        $age = function (int $minutes): void {
            Order::query()->update(['created_at' => now()->subMinutes($minutes)]);
            Payment::query()->update(['created_at' => now()->subMinutes($minutes)]);
        };

        $age(50);
        $this->artisan('orders:expire-pending')->assertSuccessful();
        $this->assertSame('pending', Order::first()->status);

        $age(70);
        app(Settings::class)->set('checkout.auto_cancel_pending', false);
        $this->artisan('orders:expire-pending')->assertSuccessful();
        $this->assertSame('pending', Order::first()->status);

        app(Settings::class)->set('checkout.auto_cancel_pending', true);
        $this->artisan('orders:expire-pending')->assertSuccessful();
        $this->assertSame('cancelled', Order::first()->status);
    }

    public function test_an_old_order_the_gateway_reports_paid_is_completed_not_cancelled(): void
    {
        $this->fakeEps();
        $this->checkout();
        Order::query()->update(['created_at' => now()->subMinutes(70)]);
        Payment::query()->update(['created_at' => now()->subMinutes(70)]);

        $this->artisan('orders:expire-pending')->assertSuccessful();

        $this->assertSame('completed', Order::first()->status);
    }

    public function test_unpaid_orders_leave_the_recent_list_after_ten_minutes(): void
    {
        foreach (['Fresh' => ['pending', 5], 'Stale' => ['pending', 11], 'Paid' => ['completed', 600], 'Gone' => ['cancelled', 5]] as $name => [$status, $minutes]) {
            Order::create(['status' => $status, 'currency' => 'BDT', 'subtotal' => 500, 'total' => 500, 'customer_name' => $name])
                ->forceFill(['created_at' => now()->subMinutes($minutes)])->saveQuietly();
        }

        $this->assertEqualsCanonicalizing(['Fresh', 'Paid'], array_column(RecentOrders::latest(), 'name'));

        app(Settings::class)->set('checkout.recent_hide_unpaid', false);
        $this->assertEqualsCanonicalizing(['Fresh', 'Stale', 'Paid'], array_column(RecentOrders::latest(), 'name'));
    }

    public function test_order_records_the_campaign_the_customer_came_from(): void
    {
        $this->fakeEps();
        $cookie = $this->getCookie('/?utm_source=fb&utm_campaign=winter&fbclid=FB1');

        $this->withCookie(CaptureAttribution::COOKIE, $cookie)->checkout();

        $attribution = Order::first()->attribution;
        $this->assertSame('fb', $attribution['utm_source']);
        $this->assertSame('FB1', $attribution['fbclid']);
    }

    protected function getCookie(string $url): string
    {
        $response = $this->get($url);
        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->getName() === CaptureAttribution::COOKIE) {
                // Responses carry encrypted cookies; the test client encrypts what we send.
                return CookieValuePrefix::remove(app('encrypter')->decrypt($cookie->getValue(), false));
            }
        }

        return '';
    }

    public function test_without_a_configured_gateway_checkout_says_so(): void
    {
        app(Settings::class)->setGroup('payments', ['eps_enabled' => false]);
        $this->post(route('cart.add', $this->product->id));

        $this->get(route('checkout'))->assertOk()->assertSee(__('checkout.no_gateway'));
    }

    public function test_test_gateway_is_never_available_in_production(): void
    {
        app(Settings::class)->setGroup('payments', ['test_gateway' => true]);
        $this->assertTrue(app(TestGateway::class)->isAvailable());

        $this->app['env'] = 'production';
        $this->assertFalse(app(TestGateway::class)->isAvailable());
    }
}
