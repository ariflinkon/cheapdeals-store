<?php

namespace App\Http\Middleware;

use App\Models\Order;
use App\Models\Product;
use App\Payments\Gateways\PayStationGateway;
use App\Services\Checkout\PaymentService;
use App\Services\Delivery\DeliveryService;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Links the old WooCommerce shop gave out keep working: download links in order e-mails, thank-you pages, product and
 * account addresses, and the PayStation return address of orders that were being paid while the site was switched over.
 * The old WordPress login opens the admin panel, and a form address opened as a page (a phone restoring a tab) goes to
 * the page the form is on, instead of a 404.
 */
class OldStoreLinks
{
    public function handle(Request $request, Closure $next): Response
    {
        return ($request->isMethod('GET') ? $this->target($request) : null) ?? $next($request);
    }

    protected function target(Request $request): ?RedirectResponse
    {
        $text = fn (string $key): string => is_string($request->query($key)) ? $request->query($key) : '';
        $path = trim($request->path(), '/');

        return match (true) {
            $text('wc-api') === 'wc_gateway_paystation' => $this->paymentReturn($text('invoice_number')),
            $text('download_file') !== '' && $text('order') !== '' => $this->orderPage($text('order'), downloads: true),
            $text('wcf-key') !== '' => $this->orderPage($text('wcf-key')),
            str_starts_with($path, 'checkout/order-received/') => $this->orderPage($text('key')),
            (bool) preg_match('#^product/([^/]+)$#', $path, $m) => $this->product(rawurldecode($m[1])),
            $path === 'my-account' || str_starts_with($path, 'my-account/') => redirect()->route('account.dashboard'),
            $path === 'wp-login.php' || $path === 'wp-admin' || str_starts_with($path, 'wp-admin/') => redirect()->to(admin_url()),
            (bool) preg_match('#^cart/\d+$#', $path) => redirect()->route('cart'),
            (bool) preg_match('#^checkout/express/(\d+)$#', $path, $m) => redirect()->to(Product::query()->live()->find($m[1])?->url() ?? route('shop')),
            $path === 'subscribe' => redirect()->route('home'),
            default => null,
        };
    }

    /** The key in the link is the secret, as it was in the old shop. */
    protected function orderPage(string $key, bool $downloads = false): ?RedirectResponse
    {
        $order = str_starts_with($key, 'wc_order_') ? Order::query()->where('order_key', $key)->first() : null;

        return match (true) {
            $order === null => null,
            $downloads && $order->isPaid() => redirect()->to(app(DeliveryService::class)->downloadsUrl($order)),
            default => redirect()->route('order.received', ['order' => $order->number, 'key' => $order->order_key]),
        };
    }

    /**
     * The old shop's invoice number ends in the order id. Nothing in the link is trusted: PayStation is asked, as always,
     * and the order is only shown when it confirms a payment under this invoice number. Only orders of the last day.
     */
    protected function paymentReturn(string $invoice): RedirectResponse
    {
        $order = preg_match('/^WP\d{14}-(\d+)$/', $invoice, $m)
            ? Order::query()->with('items.product')->where('legacy_id', $m[1])->where('created_at', '>=', now()->subDay())->first()
            : null;
        if (! $order) {
            return redirect()->route('home');
        }

        $gateway = app(PayStationGateway::class);
        $payment = $order->payments()->firstOrCreate(['merchant_transaction_id' => $invoice], [
            'gateway' => $gateway->name(), 'mode' => $gateway->mode(), 'amount' => $order->total, 'currency' => 'BDT', 'status' => 'pending',
        ]);
        $payment = app(PaymentService::class)->confirm($payment, 'old_store_return');
        if ($payment->status === 'success') {
            return redirect()->route('order.received', ['order' => $order->number, 'key' => $order->order_key]);
        }

        return redirect()->to($order->items->first()?->product?->url() ?? route('shop'))->withErrors(['payment' => __('checkout.payment_failed')]);
    }

    protected function product(string $slug): ?RedirectResponse
    {
        $product = Product::query()->live()->where('meta->legacy_slug', $slug)->first();

        return $product ? redirect()->to($product->url(), 301) : null;
    }
}
