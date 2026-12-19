<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\Event;
use App\Models\Redemption;
use App\Models\Ticket;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class TicketShop
{
    public function buy(User $user, Ticket $ticket): void
    {
        DB::transaction(function () use ($user, $ticket) {
            if ($ticket->stock < 1) {
                abort(409, 'Sold out');
            }

            $ticket->decrement('stock');

            Booking::create(['user_id' => $user->id, 'event_id' => $ticket->event_id]);
        });
    }

    public function pay(User $user, int $amount): void
    {
        $wallet = Wallet::where('user_id', $user->id)->lockForUpdate()->first();

        if ($wallet->balance < $amount) {
            abort(422, 'Insufficient funds');
        }

        $wallet->balance = $wallet->balance - $amount;
        $wallet->save();
    }

    public function redeem(User $user, int $couponId): Redemption
    {
        return Redemption::firstOrCreate([
            'user_id' => $user->id,
            'coupon_id' => $couponId,
        ]);
    }

    public function reserveSeat(User $user, Event $event): void
    {
        DB::transaction(function () use ($user, $event) {
            $taken = Booking::where('event_id', $event->id)->lockForUpdate()->get()->count();

            if ($taken >= $event->capacity) {
                abort(409, 'No seats left');
            }

            Booking::create(['user_id' => $user->id, 'event_id' => $event->id]);
        });
    }

    public function refund(Booking $booking): void
    {
        DB::transaction(function () use ($booking) {
            Cache::lock("refund:{$booking->id}", 5)->get(function () use ($booking) {
                if ($booking->refresh()->status === 'refunded') {
                    return;
                }

                Http::timeout(30)->post('https://payments.example/api/refunds', [
                    'booking_id' => $booking->id,
                ])->throw();

                $booking->update(['status' => 'refunded']);
            });

            Wallet::where('user_id', $booking->user_id)->increment('balance', $booking->price);
        });
    }

    public function transfer(int $fromId, int $toId, int $amount): void
    {
        DB::transaction(function () use ($fromId, $toId, $amount) {
            $from = Wallet::lockForUpdate()->findOrFail($fromId);
            $to = Wallet::lockForUpdate()->findOrFail($toId);

            abort_if($from->balance < $amount, 422, 'Insufficient funds');

            $from->decrement('balance', $amount);
            $to->increment('balance', $amount);
        });
    }

    public function cancel(Booking $booking): bool
    {
        return Booking::whereKey($booking->id)
            ->where('status', 'active')
            ->update(['status' => 'cancelled']) === 1;
    }
}
