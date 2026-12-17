<?php

namespace App\Http\Controllers;

use App\Jobs\ChargeOrder;
use App\Models\Order;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CheckoutController extends Controller
{
    public function store(Request $request)
    {
        $cart = $request->session()->get('cart'); // full cart: products, images, descriptions

        $order = DB::transaction(function () use ($request, $cart) {
            $order = Order::create([
                'user_id' => $request->user()->id,
                'total' => collect($cart)->sum('price'),
                'status' => 'pending',
            ]);

            $order->items()->createMany($cart);

            ChargeOrder::dispatch($order->load('items', 'user'), $cart);

            return $order;
        });

        return redirect()->route('orders.show', $order);
    }
}
