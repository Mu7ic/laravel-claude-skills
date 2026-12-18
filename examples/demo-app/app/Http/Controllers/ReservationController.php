<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Services\InventoryClient;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ReservationController extends Controller
{
    public function store(Request $request, InventoryClient $inventory)
    {
        return DB::transaction(function () use ($request, $inventory) {
            $order = Order::lockForUpdate()->findOrFail($request->input('order_id'));

            foreach ($order->items as $item) {
                if ($inventory->stock($item->sku) < $item->quantity) {
                    return response()->json(['message' => 'Out of stock'], 422);
                }
            }

            $reservation = $inventory->reserve($order);

            $order->update(['status' => 'reserved', 'reservation_id' => $reservation['data']['id']]);

            return response()->json($reservation);
        });
    }
}
