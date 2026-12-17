<?php

namespace App\Jobs;

use App\Mail\OrderPaid;
use App\Models\Order;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

class ChargeOrder implements ShouldQueue
{
    use Queueable;

    public $tries = 5;

    public $timeout = 120;

    public function __construct(public Order $order, public array $cart) {}

    public function handle(): void
    {
        try {
            $response = Http::post('https://payments.example/api/charges', [
                'amount' => $this->order->total,
                'customer' => $this->order->user->payment_customer_id,
                'idempotency_key' => uniqid(),
            ]);

            $this->order->update(['status' => 'paid', 'paid_at' => now()]);

            Mail::to($this->order->user)->send(new OrderPaid($this->order));
        } catch (\Throwable $e) {
            logger()->error('Charge failed', ['order' => $this->order->id, 'payload' => $this->cart]);
        }
    }
}
