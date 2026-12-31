<?php

namespace App\Support;

use App\Models\Order;
use Illuminate\Support\Facades\Cache;

/**
 * Social proof on the checkout and product pages (Settings → Checkout can hide it): the latest orders with the buyer's phone and e-mail masked.
 * What was ordered never reaches the page (it shows a blur), nor does the time of any order but the newest.
 * Unpaid orders leave the list after a few minutes (Settings → Features).
 * Cached as plain arrays for a minute (models must never go into the file cache).
 */
class RecentOrders
{
    /** Shown at first, and after "More" is pressed. */
    public const SHOWN = 3;

    public const LIMIT = 5;

    /** @return list<array{name: string, phone: ?string, email: ?string, status: string, at: string}> */
    public static function latest(): array
    {
        $unpaidMinutes = setting('checkout.recent_hide_unpaid', true) ? max(1, (int) setting('checkout.recent_unpaid_minutes', 10)) : null;

        return Cache::remember('storefront.recent_orders.v3.'.($unpaidMinutes ?? 'all'), 60, fn () => Order::query()
            ->where(fn ($query) => $query->where('status', 'completed')
                ->orWhere(fn ($query) => $query->where('status', 'pending')
                    ->when($unpaidMinutes, fn ($query, $minutes) => $query->where('created_at', '>', now()->subMinutes($minutes)))))
            ->latest('id')->limit(self::LIMIT)
            ->get(['id', 'status', 'customer_name', 'customer_email', 'customer_phone', 'created_at'])
            ->map(fn (Order $order) => [
                'name' => trim((string) $order->customer_name) ?: '—',
                'phone' => self::maskPhone($order->customer_phone),
                'email' => self::maskEmail($order->customer_email),
                'status' => $order->status,
                'at' => $order->created_at?->toIso8601String() ?? now()->toIso8601String(),
            ])->all());
    }

    /** 01712348901 → 017****8901 (first 3 and last 4 digits stay). */
    public static function maskPhone(?string $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone);
        if (str_starts_with($digits, '880') && strlen($digits) === 13) {
            $digits = substr($digits, 2);
        }
        if (strlen($digits) < 8) {
            return $digits === '' ? null : str_repeat('*', strlen($digits));
        }

        return substr($digits, 0, 3).str_repeat('*', strlen($digits) - 7).substr($digits, -4);
    }

    /** arif@gmail.com → ar***@gmail.com */
    public static function maskEmail(?string $email): ?string
    {
        if (! $email || ! str_contains($email, '@')) {
            return null;
        }
        [$user, $domain] = explode('@', strtolower($email), 2);

        return mb_substr($user, 0, min(2, max(1, mb_strlen($user) - 1))).'***@'.$domain;
    }
}
