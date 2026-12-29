<?php

namespace Tests\Feature;

use App\Mail\MarketingEmail;
use App\Models\Automation;
use App\Models\GiftCard;
use App\Models\MessageTemplate;
use App\Models\Order;
use App\Models\PaymentEvent;
use App\Models\Product;
use App\Models\User;
use App\Notifications\OrderDelivery;
use App\Payments\PaymentException;
use App\Services\Auth\OrderCredentials;
use App\Services\Checkout\PaymentService;
use App\Services\Checkout\SaleCounters;
use App\Services\GiftCards\GiftCardService;
use App\Services\Mail\MailSetup;
use App\Services\Media\MediaLibrary;
use App\Support\CheckoutLayout;
use App\Support\Settings;
use App\Support\TextSearch;
use Illuminate\Http\UploadedFile;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/** Storefront update + bug audit (Dec 2026): image ratio, sales count, default passwords, checkout designs, fixes. */
class StoreUpdateTest extends TestCase
{
    protected Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        app(Settings::class)->setGroup('payments', ['test_gateway' => true]);
        $this->product = Product::create([
            'name' => ['bn' => 'অটোক্যাড গাইড', 'en' => 'AutoCAD Guide'],
            'status' => 'published',
            'regular_price' => 500,
        ]);
    }

    protected function guestCheckout(string $email = 'karim@example.com'): Order
    {
        Notification::fake();
        $this->post(route('cart.add', $this->product->id));
        $this->post(route('checkout.store'), [
            'name' => 'Karim Ahmed', 'email' => $email, 'phone' => '01712345678', 'checkout_token' => str_repeat('b', 40),
        ])->assertRedirect();

        return Order::query()->latest('id')->firstOrFail();
    }

    // Part 1.1 + 2.1: product image shape

    public function test_products_default_to_10_7_and_can_use_4_3(): void
    {
        $this->assertSame('10:7', $this->product->fresh()->imageRatio());
        $this->assertSame('ratio-10-7', $this->product->ratioClass());
        $this->assertSame([1000, 700], $this->product->imageSize(1000));

        $square = Product::create(['name' => ['en' => 'Old shape'], 'status' => 'published', 'regular_price' => 100, 'image_ratio' => '4:3']);
        $this->assertSame('ratio-4-3', $square->ratioClass());
        $this->assertSame([800, 600], $square->imageSize(800));

        $square->forceFill(['image_ratio' => '9:9'])->save(); // unknown values fall back to the default
        $this->assertSame('10:7', $square->fresh()->imageRatio());

        $this->get(route('shop'))->assertOk()->assertSee('ratio-10-7', false);
    }

    // Part 1.2: sales count toggle

    public function test_sales_count_follows_the_global_switch_unless_the_product_overrides_it(): void
    {
        $this->assertTrue($this->product->shouldShowSalesCount());
        app(Settings::class)->set('store.show_sales_count', false);
        $this->assertFalse($this->product->fresh()->shouldShowSalesCount());

        $this->product->update(['show_sales_count' => true]);
        $this->assertTrue($this->product->fresh()->shouldShowSalesCount());
        app(Settings::class)->set('store.show_sales_count', true);
        $this->product->update(['show_sales_count' => false]);
        $this->assertFalse($this->product->fresh()->shouldShowSalesCount());
    }

    // Part 1.3 + 2.3: default password for guest checkout accounts

    public function test_guest_checkout_account_gets_a_default_password_shown_on_the_thank_you_page_and_in_the_email(): void
    {
        $order = $this->guestCheckout();
        $user = $order->user;
        $password = app(OrderCredentials::class)->defaultPassword($order);

        $this->assertTrue($user->must_set_password);
        $this->assertNotNull($password);
        $this->assertTrue(Hash::check($password, $user->password));
        $this->assertStringNotContainsString($password, json_encode($order->meta)); // stored encrypted only

        app(PaymentService::class)->markPaid($order->fresh(), 'test', 'Test');
        $order->refresh();

        $page = $this->get(route('order.received', ['order' => $order->number, 'key' => $order->order_key]))->assertOk()
            ->assertSee($password)->assertSee('karim@example.com')->assertSee('/set-password', false);
        $this->assertStringNotContainsString(route('password.request'), $page->getContent());

        Notification::assertSentOnDemand(OrderDelivery::class, function (OrderDelivery $n, array $channels, AnonymousNotifiable $to) use ($password) {
            $html = (string) $n->toMail($to)->render();

            return str_contains($html, $password) && str_contains($html, 'karim@example.com') && str_contains($html, 'set-password');
        });

        // The customer can sign in with the default password straight away.
        $this->post(route('login'), ['email' => 'karim@example.com', 'password' => $password])->assertRedirect();
        $this->assertAuthenticatedAs($user, 'web');
    }

    public function test_signed_set_password_link_saves_the_password_and_opens_the_downloads(): void
    {
        $order = $this->guestCheckout();
        app(PaymentService::class)->markPaid($order->fresh(), 'test', 'Test');
        $url = app(OrderCredentials::class)->setPasswordUrl($order->fresh());

        $this->get(route('order.set-password', $order->number))->assertForbidden(); // unsigned
        $this->get($url)->assertOk()->assertSee('karim@example.com');

        $this->post($url, ['password' => 'short', 'password_confirmation' => 'short'])->assertSessionHasErrors('password');
        $this->post($url, ['password' => 'NewPass2026', 'password_confirmation' => 'NewPass2026'])->assertRedirect(route('account.downloads'));

        $user = $order->user->fresh();
        $this->assertFalse($user->must_set_password);
        $this->assertTrue(Hash::check('NewPass2026', $user->password));
        $this->assertAuthenticatedAs($user, 'web');
        $this->assertNull(app(OrderCredentials::class)->defaultPassword($order->fresh())); // forgotten once changed

        // The link cannot be used again to take the account over.
        auth('web')->logout();
        $this->get($url)->assertRedirect(route('login'));
    }

    public function test_changing_the_password_elsewhere_clears_the_flag(): void
    {
        $user = $this->makeUser(attributes: ['must_set_password' => true]);
        $user->update(['password' => Hash::make('Another2026')]);
        $this->assertFalse($user->fresh()->must_set_password);
    }

    // Part 1.4: e-mail sending

    public function test_marketing_same_as_order_email_uses_the_admin_driver(): void
    {
        app(Settings::class)->setGroup('mail', ['driver' => 'smtp', 'marketing_driver' => 'same', 'smtp_host' => 'mail.example.com']);
        MailSetup::refresh();
        $this->assertSame('smtp', MailSetup::marketingMailer());

        app(Settings::class)->setGroup('mail', ['driver' => 'php', 'marketing_driver' => 'same']);
        MailSetup::refresh();
        $this->assertSame('phpmail', MailSetup::marketingMailer());
    }

    public function test_instant_order_paid_automation_sends_right_after_payment(): void
    {
        Mail::fake();
        $template = MessageTemplate::create(['name' => 'Thanks', 'channel' => 'email',
            'subject' => ['bn' => 'ধন্যবাদ', 'en' => 'Thanks'], 'body' => ['bn' => 'লগইন {login_email} পাসওয়ার্ড {default_password}', 'en' => 'Login {login_email} password {default_password}']]);
        $automation = Automation::create(['name' => 'Thanks', 'trigger' => 'order_paid', 'channel' => 'email', 'delay_minutes' => 0,
            'template_id' => $template->id, 'is_active' => true, 'require_consent' => false]);
        $order = $this->guestCheckout();
        $password = app(OrderCredentials::class)->defaultPassword($order);
        app(PaymentService::class)->markPaid($order->fresh(), 'test', 'Test');

        // Sent at once, without waiting for the scheduler.
        $this->assertSame('sent', $automation->messages()->sole()->status);
        Mail::assertSent(MarketingEmail::class, fn (MarketingEmail $mail) => $mail->hasTo('karim@example.com')
            && str_contains($mail->render(), 'karim@example.com') && str_contains($mail->render(), $password));
    }

    // Part 1.5: case-insensitive search

    public function test_search_ignores_letter_case(): void
    {
        $this->get(route('search', ['q' => 'autocad']))->assertOk()->assertSee('অটোক্যাড গাইড');
        $this->get(route('search', ['q' => 'AUTOCAD GUIDE']))->assertOk()->assertSee('অটোক্যাড গাইড');
        $this->assertSame(1, Product::query()->where(fn ($q) => TextSearch::orWhereContains($q, 'name', 'AUTOcad'))->count());
    }

    // Part 1.9 + 2.7: checkout designs and payment banner

    public function test_every_checkout_design_renders_with_the_payment_banner_text(): void
    {
        $this->post(route('cart.add', $this->product->id));
        foreach (CheckoutLayout::TEMPLATES as $template) {
            app(Settings::class)->set('checkout.template', $template);
            $this->get(route('checkout'))->assertOk()->assertSee('tpl-'.str_replace('_', '-', $template), false);
        }

        $this->assertSame(__('checkout.payment_banner_default'), CheckoutLayout::paymentBanner()['text']);
        app(Settings::class)->set('checkout.payment_banner_text', ['bn' => 'বিকাশ দিয়ে দিন', 'en' => 'Pay by bKash']);
        $this->assertSame('বিকাশ দিয়ে দিন', CheckoutLayout::paymentBanner('bn')['text']);
        app(Settings::class)->set('checkout.show_payment_banner_text', false);
        $this->assertNull(CheckoutLayout::paymentBanner()['text']);
        $this->assertSame('/store/img/pay/checkout-pay-with-methods.webp', CheckoutLayout::paymentBanner()['image']);
        app(Settings::class)->set('checkout.template', 'nope');
        $this->assertSame('modern_split', CheckoutLayout::template());
    }

    // Part 3: audit fixes

    public function test_retrying_a_failed_order_takes_the_gift_card_amount_again(): void
    {
        $card = GiftCard::create(['code' => 'GIFT-0001-TEST', 'initial_value' => 300, 'balance' => 300]);
        $order = Order::create(['status' => 'pending', 'subtotal' => 500, 'total' => 200, 'gift_card_total' => 300, 'customer_name' => 'A', 'customer_email' => 'a@example.com']);
        app(GiftCardService::class)->charge($card, $order, 300);
        $order->update(['status' => 'failed']); // the failure gives the 300 back
        $this->assertEquals(300, $card->fresh()->balance);

        app(PaymentService::class)->start($order->fresh(), 'test');
        $this->assertSame('pending', $order->fresh()->status);
        $this->assertEquals(0, $card->fresh()->balance);

        // Card spent elsewhere in between: the retry is refused instead of paying a smaller total.
        $order->fresh()->update(['status' => 'failed']);
        $this->assertEquals(300, $card->fresh()->balance);
        $card->fresh()->update(['balance' => 0]);
        $this->expectException(PaymentException::class);
        app(PaymentService::class)->start($order->fresh(), 'test');
    }

    public function test_media_upload_without_an_extension_is_refused(): void
    {
        Storage::fake('uploads');
        try {
            $path = tempnam(sys_get_temp_dir(), 'up');
            file_put_contents($path, '<!DOCTYPE html><html><body><script>alert(1)</script></body></html>');
            app(MediaLibrary::class)->store(new UploadedFile($path, 'payload', null, null, true));
            $this->fail('Upload without extension was accepted.');
        } catch (HttpException $e) {
            $this->assertSame(422, $e->getStatusCode());
        }
        $this->assertSame([], Storage::disk('uploads')->allFiles());
    }

    public function test_single_opt_in_does_not_mark_the_email_verified(): void
    {
        app(Settings::class)->set('marketing.double_opt_in', false);
        $this->post(route('newsletter.subscribe'), ['email' => 'someone@example.com'])->assertSessionHas('status');
        $user = User::where('email', 'someone@example.com')->sole();
        $this->assertTrue($user->email_marketing_consent);
        $this->assertNull($user->email_verified_at);
    }

    public function test_sales_count_adds_quantities_and_orders_paid_any_way_count_once(): void
    {
        $order = Order::create(['status' => 'pending', 'total' => 1500, 'customer_name' => 'A', 'customer_email' => 'a@example.com']);
        $order->items()->create(['product_id' => $this->product->id, 'name' => 'x', 'quantity' => 3, 'unit_price' => 500, 'total' => 1500]);
        Notification::fake();

        $order->update(['status' => 'completed']); // marked paid by staff / API, not through a gateway
        SaleCounters::record($order->fresh());
        app(PaymentService::class)->markPaid($order->fresh(), 'test', 'Test');

        $this->assertSame(3, (int) $this->product->fresh()->sales_count);
    }

    public function test_the_same_checkout_token_never_makes_two_orders(): void
    {
        $this->guestCheckout();
        $this->post(route('cart.add', $this->product->id));
        $this->post(route('checkout.store'), [
            'name' => 'Karim Ahmed', 'email' => 'karim@example.com', 'phone' => '01712345678', 'checkout_token' => str_repeat('b', 40),
        ]);
        $this->assertSame(1, Order::count());
    }

    public function test_callbacks_for_unknown_payments_are_not_stored(): void
    {
        $this->get(route('payment.return', ['test', 'success', 'ref' => 'nope']))->assertNotFound();
        $this->post(route('payment.ipn', 'test'), ['ref' => 'nope']);
        $this->assertSame(0, PaymentEvent::count());
    }

    public function test_negative_max_price_is_ignored(): void
    {
        $this->get(route('shop', ['max' => -5]))->assertOk()->assertSee('অটোক্যাড গাইড');
    }

    public function test_set_password_link_is_refused_for_another_email(): void
    {
        $order = $this->guestCheckout();
        $order->update(['customer_email' => 'someone-else@example.com']);
        $url = URL::temporarySignedRoute('order.set-password', now()->addDay(), ['order' => $order->number]);
        $this->get($url)->assertRedirect(route('login'));
    }
}
