<?php

namespace Tests\Feature;

use App\Events\OrderPaid;
use App\Filament\Pages\Settings\PaymentSettings;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentEvent;
use App\Models\Product;
use App\Models\Setting;
use App\Payments\PaymentManager;
use App\Support\Settings;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PayStationTest extends TestCase
{
    protected const PAGE = 'https://sandbox.paystation.com.bd/checkout/abc';

    protected Product $product;

    /** What the fake transaction-status endpoint reports; tests change it between calls. */
    protected array $transaction = ['trx_status' => 'Success', 'payment_amount' => 500];

    protected function setUp(): void
    {
        parent::setUp();

        app(Settings::class)->setGroup('payments', [
            'paystation_enabled' => true,
            'paystation_mode' => 'sandbox',
            'paystation_merchant_id' => '104-1',
            'paystation_password' => 'ps-secret',
        ]);
        $this->product = Product::create(['name' => ['en' => 'AutoCAD course'], 'status' => 'published', 'regular_price' => 500]);
        Event::fake([OrderPaid::class]);

        Http::fake([
            'sandbox.paystation.com.bd/initiate-payment' => fn (HttpRequest $request) => Http::response([
                'status_code' => '200', 'status' => 'success', 'payment_url' => self::PAGE, 'invoice_number' => $request['invoice_number'],
            ]),
            'sandbox.paystation.com.bd/transaction-status' => fn (HttpRequest $request) => Http::response([
                'status_code' => '200', 'status' => 'success', 'message' => 'Transaction found',
                'data' => $this->transaction + ['invoice_number' => $request['invoice_number'], 'trx_id' => 'AFJ7IX', 'payment_method' => 'bKash'],
            ]),
        ]);
        Http::preventStrayRequests();
    }

    protected function checkout(): TestResponse
    {
        $this->post(route('cart.add', $this->product->id));

        return $this->post(route('checkout.store'), [
            'name' => 'Karim Ahmed', 'email' => 'karim@example.com', 'phone' => '01712345678', 'checkout_token' => str_repeat('a', 40),
        ]);
    }

    protected function payment(): Payment
    {
        $this->checkout()->assertRedirect(self::PAGE);

        return Payment::sole();
    }

    protected function ipn(Payment $payment): TestResponse
    {
        return $this->postJson(route('payment.ipn', 'paystation'), [
            'invoice_number' => $payment->merchant_transaction_id, 'trx_status' => 'Success', 'trx_id' => 'AFJ7IX', 'trx_amount' => 500,
        ]);
    }

    public function test_customer_pays_and_the_order_is_completed_once(): void
    {
        $payment = $this->payment();

        Http::assertSent(fn (HttpRequest $request) => str_ends_with($request->url(), '/initiate-payment')
            && $request->isForm()
            && $request['merchantId'] === '104-1'
            && $request['password'] === 'ps-secret'
            && $request['invoice_number'] === $payment->merchant_transaction_id
            && (string) $request['payment_amount'] === '500'
            && (string) $request['pay_with_charge'] === '0'
            && $request['cust_phone'] === '01712345678'
            && $request['callback_url'] === route('payment.callback', ['paystation', $payment->merchant_transaction_id]));

        $url = route('payment.callback', ['paystation', $payment->merchant_transaction_id]);
        $order = Order::sole();
        $this->get($url.'?status=Successful&invoice_number='.$payment->merchant_transaction_id.'&trx_id=AFJ7IX')
            ->assertRedirect(route('order.received', ['order' => $order->number, 'key' => $order->order_key]));
        $this->get($url);
        $this->ipn($payment)->assertOk();

        $order->refresh();
        $this->assertSame(['completed', 'paystation', 'AFJ7IX'], [$order->status, $order->payment_method, $order->transaction_id]);
        Http::assertSent(fn (HttpRequest $request) => str_ends_with($request->url(), '/transaction-status') && $request->hasHeader('merchantId', '104-1'));
        Event::assertDispatchedTimes(OrderPaid::class, 1);
        $this->assertStringNotContainsString('ps-secret', PaymentEvent::all()->toJson());
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function unpaidAnswers(): array
    {
        return [
            'still processing' => [['trx_status' => 'processing'], 'pending'],
            'failed' => [['trx_status' => 'Failed', 'payment_amount' => 500], 'failed'],
            'refunded' => [['trx_status' => 'refund', 'payment_amount' => 500], 'failed'],
            'too little paid' => [['trx_status' => 'Success', 'payment_amount' => 100], 'on_hold'],
            'no amount reported' => [['trx_status' => 'Success'], 'pending'],
            'another invoice' => [['trx_status' => 'Success', 'payment_amount' => 500, 'invoice_number' => '999'], 'pending'],
        ];
    }

    #[DataProvider('unpaidAnswers')]
    public function test_a_success_redirect_or_notification_never_pays_by_itself(array $transaction, string $orderStatus): void
    {
        $this->transaction = $transaction;
        $payment = $this->payment();

        $this->get(route('payment.callback', ['paystation', $payment->merchant_transaction_id, 'status' => 'Successful']));
        $this->ipn($payment)->assertOk();

        $this->assertSame($orderStatus, Order::sole()->status);
        Event::assertNotDispatched(OrderPaid::class);
    }

    public function test_cancelled_customers_are_told_and_can_pay_again_with_a_new_invoice_number(): void
    {
        $this->transaction = ['trx_status' => 'processing'];
        $payment = $this->payment();

        $this->get(route('payment.callback', ['paystation', $payment->merchant_transaction_id]).'&status=Canceled')
            ->assertSessionHasErrors(['payment' => __('checkout.payment_cancelled')]);

        $order = Order::sole();
        $this->post(route('order.pay', $order->number), ['key' => $order->order_key])->assertRedirect(self::PAGE);
        $this->assertSame(2, Payment::query()->distinct()->count('merchant_transaction_id'));
    }

    public function test_a_notification_after_a_failure_still_pays_the_order(): void
    {
        $this->transaction = ['trx_status' => 'Failed'];
        $payment = $this->payment();
        $this->get(route('payment.callback', ['paystation', $payment->merchant_transaction_id, 'status' => 'Failed']));
        $this->assertSame('failed', Order::sole()->status);

        $this->transaction = ['trx_status' => 'Success', 'payment_amount' => 500];
        $this->ipn($payment)->assertOk();

        $this->assertSame('completed', Order::sole()->status);
        Event::assertDispatchedTimes(OrderPaid::class, 1);
    }

    public function test_totals_with_paisa_are_sent_as_whole_taka_and_accepted(): void
    {
        $this->product->update(['regular_price' => 142.5]);
        $this->transaction = ['trx_status' => 'Success', 'payment_amount' => 143];
        $payment = $this->payment();

        $this->get(route('payment.callback', ['paystation', $payment->merchant_transaction_id]));

        Http::assertSent(fn (HttpRequest $request) => str_ends_with($request->url(), '/initiate-payment') && (string) $request['payment_amount'] === '143');
        $this->assertSame('completed', Order::sole()->status);
    }

    public function test_the_chosen_gateway_is_used_and_the_other_one_is_the_fallback(): void
    {
        $eps = ['eps_enabled' => true, 'eps_merchant_id' => 'm', 'eps_store_id' => 's', 'eps_username' => 'u', 'eps_password' => 'p', 'eps_hash_key' => 'k'];
        app(Settings::class)->setGroup('payments', $eps);
        $gateways = app(PaymentManager::class);
        $this->assertSame('paystation', $gateways->default()->name());

        app(Settings::class)->setGroup('payments', ['gateway' => 'eps']);
        $this->assertSame('eps', $gateways->default()->name());

        app(Settings::class)->setGroup('payments', ['gateway' => 'paystation', 'paystation_enabled' => false]);
        $this->assertSame('eps', $gateways->default()->name());
    }

    public function test_admin_saves_the_credentials_encrypted_and_tests_the_connection(): void
    {
        $admin = $this->makeUser('admin');
        $admin->toggleEmailAuthentication(true);
        $this->actingAs($admin, 'admin');
        Filament::setCurrentPanel('admin');

        Livewire::test(PaymentSettings::class)
            ->set('data.paystation_password', 'new-ps-password')
            ->call('save')->assertHasNoErrors()->assertSet('data.paystation_password', null)
            ->assertSee(route('payment.ipn', 'paystation'))
            ->callAction(TestAction::make('testPayStation')->schemaComponent('form-actions', schema: 'content'))->assertNotified(__('PayStation connection works.'));

        $this->assertStringNotContainsString('new-ps-password', Setting::where('key', 'payments')->value('value'));
        $this->assertSame('new-ps-password', setting('payments.paystation_password'));
        Http::assertSent(fn (HttpRequest $request) => $request['password'] === 'new-ps-password' && (string) $request['payment_amount'] === '1');
    }
}
