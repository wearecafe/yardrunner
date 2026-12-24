<?php

namespace App\Orders;

use App\Accounting\QuickBooks\QuickBooks;
use App\Enums\OrderStatus;
use App\Jobs\ReverseTax;
use App\Models\Order;

class CancelOrder
{
    public function handle(Order $order): Order
    {
        if (! $order->status->isOpen()) {
            OrderRules::fail('Only draft or confirmed orders can be cancelled.');
        }

        if ($order->hasShipped()) {
            OrderRules::fail('Some of this order has shipped. Cancel what’s left instead, so the shipped goods stay on the invoice.');
        }

        if ($order->amount_paid_cents > 0) {
            OrderRules::fail('This order has payments. Refund them first, or use Refund and cancel.');
        }

        self::dropPickLists($order);

        $order->status = OrderStatus::Cancelled;
        $order->cancelled_at = now();
        $order->save();

        $order->stops()->whereNotIn('status', ['done', 'cancelled'])->update(['status' => 'cancelled']);
        $order->invoice()->update(['status' => 'void']);
        QuickBooks::queue($order);

        // A sale already reported to Stripe Tax is taken back out of it.
        if ($order->tax_transaction_ref !== null) {
            ReverseTax::dispatch('order', $order->id)->afterCommit();
        }

        return $order;
    }

    /**
     * Pick lists that haven't left the yard go, so nobody loads a cancelled
     * order.
     */
    public static function dropPickLists(Order $order): void
    {
        $order->shipments()->inYard()->get()->each->delete();
    }
}
