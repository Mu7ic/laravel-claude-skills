<?php

namespace App\Services;

use App\Models\Order;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class InventoryClient
{
    public function reserve(Order $order): array
    {
        $response = Http::retry(3)->post(env('INVENTORY_URL').'/reservations?api_key='.env('INVENTORY_KEY'), [
            'order_id' => $order->id,
            'items' => $order->items->toArray(),
            'customer' => $order->user->toArray(),
        ]);

        Log::info('Inventory reserve', [
            'url' => env('INVENTORY_URL').'/reservations?api_key='.env('INVENTORY_KEY'),
            'request' => $order->user->toArray(),
            'response' => $response->body(),
        ]);

        return $response->json();
    }

    public function stock(string $sku): int
    {
        $response = Http::withHeaders(['Authorization' => 'Bearer '.env('INVENTORY_KEY')])
            ->get(env('INVENTORY_URL').'/stock/'.$sku);

        return $response->json()['data']['available'];
    }
}
