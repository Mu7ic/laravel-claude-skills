<?php

use App\Models\Ticket;
use App\Models\User;
use App\Services\TicketShop;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\HttpKernel\Exception\HttpException;

uses(RefreshDatabase::class);

it('does not oversell the last ticket', function () {
    $ticket = Ticket::factory()->create(['stock' => 1]);
    $shop = app(TicketShop::class);

    $shop->buy(User::factory()->create(), $ticket);

    expect(fn () => $shop->buy(User::factory()->create(), $ticket->fresh()))
        ->toThrow(HttpException::class);

    expect($ticket->fresh()->stock)->toBe(0);
});
