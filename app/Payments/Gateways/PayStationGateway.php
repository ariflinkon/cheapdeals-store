<?php

namespace App\Payments\Gateways;

use App\Models\Order;
use App\Models\Payment;
use App\Payments\InitiationResult;
use App\Payments\PaymentException;
use App\Payments\PaymentGateway;
use App\Payments\VerificationResult;
use App\Support\Phone;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * PayStation (paystation.com.bd): bKash, Nagad, Rocket, Upay and cards.
 *
 * Flow: initiate-payment (returns payment_url) → customer pays on PayStation → PayStation sends the customer back
 * to our callback URL → we always confirm with transaction-status before marking anything paid. PayStation can also
 * post a notification (IPN) after a successful payment; it is unsigned, so it only triggers the same check.
 *
 * Built from https://paystation.com.bd/documentation. The invoice number we send is the payment's
 * merchant_transaction_id: PayStation refuses to use an invoice number twice, and every attempt has its own.
 * Credentials live in Admin → Settings → Payments (password encrypted).
 */
class PayStationGateway implements PaymentGateway
{
    public const HOSTS = [
        'sandbox' => 'https://sandbox.paystation.com.bd',
        'live' => 'https://api.paystation.com.bd',
    ];

    public function name(): string
    {
        return 'paystation';
    }

    public function title(): string
    {
        return t(setting('payments.paystation_title')) ?: 'PayStation';
    }

    public function mode(): string
    {
        return setting('payments.paystation_mode') === 'live' ? 'live' : 'sandbox';
    }

    public function isAvailable(): bool
    {
        return (bool) setting('payments.paystation_enabled')
            && filled(setting('payments.paystation_merchant_id'))
            && filled(setting('payments.paystation_password'));
    }

    public function initiate(Payment $payment, Order $order, array $urls): InitiationResult
    {
        $phone = $this->customerPhone($order);
        if ($phone === '') {
            return new InitiationResult(null, error: 'PayStation needs a mobile number: ask for it at checkout or set the store phone in General settings.');
        }

        return $this->createLink([
            'invoice_number' => $payment->merchant_transaction_id,
            'payment_amount' => $this->wholeTaka((float) $payment->amount),
            'reference' => $order->number,
            'cust_name' => Str::limit($order->customer_name ?: 'Customer', 100, ''),
            'cust_phone' => $phone,
            'cust_email' => $order->customer_email,
            'cust_address' => $order->billing['district'] ?? 'Bangladesh',
            // One URL for every outcome. Our id is in the path, so whatever PayStation appends cannot break it.
            'callback_url' => route('payment.callback', [$this->name(), $payment->merchant_transaction_id]),
            'checkout_items' => Str::limit($order->items->pluck('name')->join(', ') ?: 'Digital product', 250, ''),
        ]);
    }

    public function verify(Payment $payment): VerificationResult
    {
        try {
            $response = $this->client()->retry(2, 500, throw: false)
                ->withHeaders(['merchantId' => (string) setting('payments.paystation_merchant_id')])
                ->post('/transaction-status', ['invoice_number' => $payment->merchant_transaction_id]);
            $body = (array) $response->json();
        } catch (Throwable $e) {
            return new VerificationResult(VerificationResult::PENDING, error: $e->getMessage());
        }

        $data = (array) ($body['data'] ?? []);
        if ((string) ($body['status_code'] ?? '') !== '200' || (string) ($data['invoice_number'] ?? '') !== $payment->merchant_transaction_id) {
            return new VerificationResult(VerificationResult::PENDING, error: $this->message($body, $response->status()), raw: $body);
        }

        $status = match (strtolower(trim((string) ($data['trx_status'] ?? '')))) {
            'success', 'successful' => VerificationResult::SUCCESS,
            'failed', 'refund', 'refunded' => VerificationResult::FAILED,
            'cancelled', 'canceled' => VerificationResult::CANCELLED,
            default => VerificationResult::PENDING,
        };
        $amount = is_numeric($data['payment_amount'] ?? null) ? (float) $data['payment_amount'] : null;

        // Never call a payment complete without knowing how much was paid.
        if ($status === VerificationResult::SUCCESS && $amount === null) {
            return new VerificationResult(VerificationResult::PENDING, error: 'PayStation did not report the paid amount.', raw: $body);
        }

        return new VerificationResult(
            $status,
            $amount,
            filled($data['payment_method'] ?? null) ? (string) $data['payment_method'] : null,
            filled($data['trx_id'] ?? null) ? (string) $data['trx_id'] : null,
            $status === VerificationResult::FAILED ? 'PayStation: '.$data['trx_status'] : null,
            $body,
        );
    }

    /**
     * Admin "Test connection" button: creates a ৳1 payment link that nobody opens (nothing is charged). It is the
     * only PayStation call that checks both the merchant ID and the password. Throws on failure.
     */
    public function testConnection(): void
    {
        $result = $this->createLink([
            'invoice_number' => 'TEST'.now()->format('ymdHis').random_int(1000, 9999),
            'payment_amount' => 1,
            'reference' => 'connection-test',
            'cust_name' => 'Connection test',
            'cust_phone' => '01700000000',
            'cust_email' => setting('general.support_email') ?: 'test@example.com',
            'callback_url' => route('home'),
        ]);

        if (! $result->ok()) {
            throw new PaymentException((string) $result->error);
        }
    }

    /** Not retried: a repeated request would be refused as a duplicate invoice number. */
    protected function createLink(array $fields): InitiationResult
    {
        $body = [
            'merchantId' => (string) setting('payments.paystation_merchant_id'),
            'password' => (string) setting('payments.paystation_password'),
            'currency' => 'BDT',
            'pay_with_charge' => setting('payments.paystation_customer_pays_charge') ? 1 : 0,
        ] + $fields;
        $logged = Arr::except($body, ['password', 'cust_phone', 'cust_email', 'cust_address']);

        try {
            $response = $this->client()->post('/initiate-payment', $body);
            $data = (array) $response->json();
        } catch (Throwable $e) {
            return new InitiationResult(null, error: $e->getMessage(), raw: ['request' => $logged]);
        }

        $url = $data['payment_url'] ?? null;
        $ok = (string) ($data['status_code'] ?? '') === '200' && is_string($url) && str_starts_with($url, 'https://');

        return new InitiationResult(
            $ok ? $url : null,
            error: $ok ? null : $this->message($data, $response->status()),
            raw: ['request' => $logged, 'response' => $data, 'http' => $response->status()],
        );
    }

    protected function client(): PendingRequest
    {
        return Http::baseUrl(self::HOSTS[$this->mode()])->acceptJson()->asForm()->timeout(30);
    }

    protected function message(array $body, int $httpStatus): string
    {
        $message = is_string($body['message'] ?? null) ? $body['message'] : 'HTTP '.$httpStatus;

        return 'PayStation: '.$message.(isset($body['status_code']) ? " ({$body['status_code']})" : '');
    }

    /** PayStation takes whole taka only. Rounding stays inside the 0.50 the amount check allows. */
    protected function wholeTaka(float $amount): int
    {
        return max(1, (int) round($amount));
    }

    /** PayStation requires a number; when the customer gave none, the store's own is sent. */
    protected function customerPhone(Order $order): string
    {
        $phone = Phone::normalize($order->customer_phone) ?: Phone::normalize(setting('general.support_phone') ?: setting('general.whatsapp'));

        return $phone && str_starts_with($phone, '+880') ? '0'.substr($phone, 4) : (string) $phone;
    }
}
