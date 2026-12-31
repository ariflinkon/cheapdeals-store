<?php

namespace App\Console\Commands;

use App\Models\Order;
use App\Services\Checkout\PaymentService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Cancels orders left unpaid longer than Settings → Features allows (default 60 minutes; can be switched off).
 * The gateway is asked one last time first, so an order whose customer did pay is completed instead. Every 5 minutes.
 */
class ExpirePendingOrdersCommand extends Command
{
    protected $signature = 'orders:expire-pending {--limit=60}';

    protected $description = 'Cancel orders that stayed unpaid too long';

    public function handle(PaymentService $payments): int
    {
        if (! setting('checkout.auto_cancel_pending', true)) {
            $this->info('Automatic cancelling is switched off.');

            return self::SUCCESS;
        }

        $minutes = max(15, (int) setting('checkout.pending_expiry_minutes', 60));
        $count = 0;

        $orders = Order::query()
            ->where('status', 'pending')
            ->where('created_via', '!=', 'import')
            ->where('created_at', '<', now()->subMinutes($minutes))
            ->whereDoesntHave('payments', fn ($q) => $q->where('status', 'success'))
            // A customer who has just started paying again gets the same time (two hours at most).
            ->whereDoesntHave('payments', fn ($q) => $q->whereIn('status', ['initiated', 'pending'])->where('created_at', '>', now()->subMinutes(min($minutes, 120))))
            ->oldest('id')->limit((int) $this->option('limit'))->get();

        foreach ($orders as $order) {
            if ($this->gatewayAnswered($order, $payments) && $this->cancel($order)) {
                $count++;
            }
        }

        $this->info("Cancelled {$count} unpaid orders.");

        return self::SUCCESS;
    }

    /** False while the gateway cannot be reached: the order waits for the next run, for a day at most. */
    protected function gatewayAnswered(Order $order, PaymentService $payments): bool
    {
        foreach ($order->payments()->whereIn('status', ['initiated', 'pending'])->whereNotNull('redirect_url')->get() as $payment) {
            try {
                $payments->confirm($payment, 'expire');
            } catch (Throwable $e) {
                report($e);

                if ($order->created_at->gt(now()->subDay())) {
                    return false;
                }
            }
        }

        return true;
    }

    protected function cancel(Order $order): bool
    {
        return DB::transaction(function () use ($order) {
            $order = Order::query()->whereKey($order->getKey())->lockForUpdate()->first();
            if ($order?->status !== 'pending') {
                return false; // paid, failed or changed by staff meanwhile
            }

            $order->forceFill(['status' => 'cancelled', 'cancelled_at' => now()])->save();
            $order->addNote(__('checkout.note_expired'), system: true);

            return true;
        });
    }
}
