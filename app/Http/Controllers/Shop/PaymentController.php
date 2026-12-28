<?php

namespace App\Http\Controllers\Shop;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Models\PaymentEvent;
use App\Payments\Gateways\TestGateway;
use App\Payments\PaymentManager;
use App\Services\Checkout\PaymentService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;

/**
 * Where gateways send customers (and, if configured, server notifications) back.
 * Nothing here trusts the request: each hit only triggers a server-side verification.
 */
class PaymentController extends Controller
{
    /** Names our transaction id arrives under: ours (?ref=), EPS's and PayStation's (invoice_number). */
    protected const REFERENCE_KEYS = ['ref', 'merchantTransactionId', 'MerchantTransactionId', 'merchant_transaction_id', 'invoice_number'];

    /**
     * One return URL for every outcome (PayStation), with our transaction id in the path. The outcome the gateway
     * reports only picks the message; it never decides whether the order is paid.
     */
    public function callback(Request $request, PaymentService $payments, string $gateway, string $ref): RedirectResponse
    {
        $request->merge(['ref' => (string) (int) $ref]);
        $status = $request->input('status', $request->input('trx_status'));
        $status = strtolower(is_string($status) ? $status : $ref);

        return $this->return($request, $payments, $gateway, match (true) {
            str_contains($status, 'cancel') => 'cancel',
            str_contains($status, 'fail') => 'fail',
            default => 'success',
        });
    }

    public function return(Request $request, PaymentService $payments, string $gateway, string $outcome): RedirectResponse
    {
        $payment = $this->findPayment($request, $gateway);
        if (! $payment) {
            $this->logUnknown($request, $gateway, 'callback');
            abort(404);
        }
        PaymentEvent::create([
            'payment_id' => $payment->id,
            'gateway' => $gateway,
            'type' => 'callback',
            'payload' => ['outcome' => $outcome, 'query' => $request->query(), 'body' => $request->except(['_token'])],
            'ip_address' => $request->ip(),
        ]);

        $payment = $payments->confirm($payment, 'return_'.$outcome);
        $order = $payment->order;

        $redirect = redirect()->to(CheckoutController::receivedUrl($order));

        return match (true) {
            $order->isPaid() => $redirect,
            $outcome === 'cancel' => $redirect->withErrors(['payment' => __('checkout.payment_cancelled')]),
            $payment->status === 'failed' || $outcome === 'fail' => $redirect->withErrors(['payment' => __('checkout.payment_failed')]),
            default => $redirect,
        };
    }

    /** Server-to-server notification (if the gateway sends one): verify and answer 200. */
    public function ipn(Request $request, PaymentService $payments, string $gateway): Response
    {
        $payment = $this->findPayment($request, $gateway);
        if (! $payment) {
            $this->logUnknown($request, $gateway, 'ipn');

            return response('OK');
        }
        PaymentEvent::create([
            'payment_id' => $payment->id,
            'gateway' => $gateway,
            'type' => 'ipn',
            'payload' => $request->all(),
            'ip_address' => $request->ip(),
        ]);
        $payments->confirm($payment, 'ipn');

        return response('OK');
    }

    /** Local fake payment page (development only). */
    public function test(PaymentManager $gateways, string $transaction): View
    {
        abort_unless($gateways->gateway('test')->isAvailable(), 404);

        return view('shop.test-gateway', ['payment' => Payment::where('merchant_transaction_id', $transaction)->where('gateway', 'test')->firstOrFail()]);
    }

    public function testSettle(Request $request, PaymentManager $gateways, string $transaction): RedirectResponse
    {
        $gateway = $gateways->gateway('test');
        abort_unless($gateway instanceof TestGateway && $gateway->isAvailable(), 404);

        $payment = Payment::where('merchant_transaction_id', $transaction)->where('gateway', 'test')->firstOrFail();
        $status = $request->validate(['status' => ['required', 'in:success,failed,cancelled']])['status'];
        $urls = $gateway->settle($payment, $status);

        return redirect()->to($urls[match ($status) {
            'success' => 'success', 'failed' => 'fail', default => 'cancel'
        }] ?? '/');
    }

    /** Our transaction id is in the return URL (?ref=); gateways may also echo it under their own names. */
    /**
     * Hits that match no payment are anyone's guesses (the URLs are public): they go to the application log, short,
     * instead of the payment_events table, so nobody can fill the database with them.
     */
    protected function logUnknown(Request $request, string $gateway, string $type): void
    {
        Log::info("Payment {$type} for an unknown payment", [
            'gateway' => mb_substr($gateway, 0, 30),
            'ip' => $request->ip(),
            'ref' => mb_substr((string) collect(self::REFERENCE_KEYS)
                ->map(fn ($key) => $request->input($key))->first(fn ($value) => is_string($value) && $value !== ''), 0, 40),
        ]);
    }

    protected function findPayment(Request $request, string $gateway): ?Payment
    {
        foreach (self::REFERENCE_KEYS as $key) {
            $value = $request->input($key);
            if (is_string($value) && $value !== '') {
                return Payment::query()->where('gateway', $gateway)->where('merchant_transaction_id', $value)->first();
            }
        }

        return null;
    }
}
