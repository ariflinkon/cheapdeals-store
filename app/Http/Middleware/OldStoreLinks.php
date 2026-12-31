<?php

namespace App\Http\Middleware;

use App\Models\Order;
use App\Services\Delivery\DeliveryService;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Only for customers who bought in the old WooCommerce shop: the download and thank-you links in their order e-mails
 * keep working. Every other old address is a plain 404.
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
            $text('download_file') !== '' && $text('order') !== '' => $this->orderPage($text('order'), downloads: true),
            $text('wcf-key') !== '' => $this->orderPage($text('wcf-key')),
            str_starts_with($path, 'checkout/order-received/') => $this->orderPage($text('key')),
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
}
