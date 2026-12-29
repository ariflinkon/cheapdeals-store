<?php

namespace Tests\Feature;

use App\Mail\MarketingEmail;
use App\Marketing\AutomationRunner;
use App\Models\AbandonedCart;
use App\Models\Automation;
use App\Models\MarketingMessage;
use App\Models\MessageTemplate;
use App\Models\Order;
use App\Models\Product;
use App\Support\Settings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class CartReminderTest extends TestCase
{
    protected Product $product;

    protected Automation $reminder;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->product = Product::create(['name' => ['bn' => 'এক্সেল শপ'], 'status' => 'published', 'regular_price' => 190]);
        $template = MessageTemplate::create(['name' => 'Day 1', 'channel' => 'email', 'subject' => ['bn' => 'অসম্পূর্ণ'], 'body' => ['bn' => "{product}\n\n{cart_url}"]]);
        $this->reminder = Automation::create(['name' => 'Day 1', 'trigger' => 'cart_abandoned', 'delay_minutes' => 1440, 'channel' => 'email',
            'template_id' => $template->id, 'require_consent' => false, 'is_active' => true]);
    }

    protected function cart(string $email): AbandonedCart
    {
        return AbandonedCart::create(['token' => fake()->unique()->lexify(str_repeat('?', 40)), 'email' => $email, 'lines' => [['product_id' => $this->product->id, 'quantity' => 1]], 'value' => 190, 'locale' => 'bn']);
    }

    protected function queued(): int
    {
        return app(AutomationRunner::class)->run()[$this->reminder->id];
    }

    public function test_the_order_form_of_a_product_page_saves_that_product_and_leaves_the_cart_alone(): void
    {
        $this->postJson(route('checkout.capture'), ['email' => 'rahim@example.com', 'product' => $this->product->id])->assertNoContent();

        $this->assertSame([['product_id' => $this->product->id, 'quantity' => 1]], AbandonedCart::sole()->lines);
        $this->get(route('cart'))->assertOk()->assertDontSee('এক্সেল শপ</a>', false);
    }

    public function test_a_buyer_who_left_the_payment_page_gets_one_reminder(): void
    {
        foreach (['a', 'b'] as $try) {
            $this->post(route('checkout.express', $this->product->id), ['name' => 'Rahim', 'email' => 'rahim@example.com', 'phone' => '01712345678', 'checkout_token' => str_repeat($try, 40)]);
        }
        $this->assertSame(2, Order::count());

        $this->travel(25)->hours();
        $this->assertSame(1, $this->queued());
        $this->assertSame(0, $this->queued());
        Mail::assertSent(MarketingEmail::class, fn (MarketingEmail $mail) => $mail->hasTo('rahim@example.com') && str_contains($mail->bodyHtml, 'এক্সেল শপ'));
    }

    public function test_nobody_is_reminded_after_paying(): void
    {
        $this->cart('rahim@example.com');
        Order::create(['status' => 'completed', 'total' => 190, 'customer_email' => 'rahim@example.com', 'paid_at' => now()->addMinute()]);

        $this->travel(25)->hours();
        $this->assertSame(0, $this->queued());
    }

    public function test_unsubscribing_stops_reminders_even_without_an_account(): void
    {
        $this->cart('guest@example.com');
        $this->travel(25)->hours();
        $this->assertSame(1, $this->queued());
        $link = null;
        Mail::assertSent(MarketingEmail::class, function (MarketingEmail $mail) use (&$link) {
            $link = $mail->unsubscribeUrl;

            return true;
        });
        $this->post($link)->assertOk();

        $this->cart('guest@example.com');
        $this->travel(25)->hours();
        $this->assertSame(0, $this->queued());
        $this->assertSame(1, MarketingMessage::count());
    }

    public function test_reminders_wait_when_the_daily_limit_is_needed_for_orders(): void
    {
        Http::fake(['api.brevo.com/v3/account' => Http::sequence()->push(['plan' => [['creditsType' => 'sendLimit', 'credits' => 300]]])->push(['plan' => [['creditsType' => 'sendLimit', 'credits' => 69]]])]);
        app(Settings::class)->setGroup('mail', ['driver' => 'providers', 'brevo_key' => 'xkeysib-test', 'providers' => ['brevo' => ['enabled' => true, 'daily_limit' => 300, 'contact_limit' => 0]]]);
        $this->cart('one@example.com');
        $this->cart('two@example.com');
        $this->travel(25)->hours();
        DB::table('email_provider_usage')->insert(['provider' => 'brevo', 'date' => now()->toDateString(), 'sent' => 180, 'failed' => 0]);
        $this->assertSame(0, $this->queued());

        DB::table('email_provider_usage')->update(['sent' => 179]);
        $this->assertSame(1, $this->queued());

        DB::table('email_provider_usage')->update(['sent' => 0]);
        Cache::forget('mail-brevo-credits'); // Brevo itself says only 69 are left
        $this->assertSame(0, $this->queued());
    }
}
