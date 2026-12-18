<?php

use App\Models\Order;

it('reserves an order', function () {
    $order = Order::factory()->hasItems(2)->create();

    $this->postJson('/api/reservations', ['order_id' => $order->id])
        ->assertOk();
});
