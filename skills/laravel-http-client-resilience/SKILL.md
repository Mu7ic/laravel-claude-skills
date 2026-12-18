---
name: laravel-http-client-resilience
description: Use when writing, reviewing or testing Laravel code that calls external APIs or other microservices with the Http client (Guzzle), including timeouts, retries, error handling, correlation IDs, logging of requests and Http::fake in tests.
---

# Laravel HTTP Client Resilience

Every call to another service can be slow, fail, or succeed after you stopped waiting. Review each `Http::` call and each API client class against the rules below. The goal: a slow or broken dependency degrades one feature, not the whole app, and never causes double side effects.

For retry math, status code handling and test recipes, read [reference.md](reference.md) when the case is not obvious.

## Checklist

1. **One client per service**: base URL, auth, timeouts and headers live in one place (a client class or an `Http::macro`), not copied into every call. Config comes from `config/services.php`, never `env()` at call sites.
2. **Timeouts on every call**: the default `timeout` is 30 s and `connectTimeout` is 10 s, too long for most service-to-service calls.
   - Set both explicitly: `->connectTimeout(2)->timeout(5)` (tune per endpoint).
   - The worst case `(timeout × attempts) + sleeps` must fit inside the caller's budget: the web request (PHP-FPM / nginx timeout) or the job `$timeout`.
3. **Retries only where safe**:
   - Retry connection errors, `429`, and `5xx`. Never retry other `4xx` (`400`, `401`, `403`, `404`, `422`): they fail the same way every time.
   - `GET`, `PUT`, `DELETE` are idempotent and safe to retry. `POST` / `PATCH` that create or charge something are retried **only** with an idempotency key the other side honours.
   - Use backoff, not a fixed tight loop: `->retry([200, 500, 1000], when: ...)`.
   - Honour `Retry-After` on `429` / `503` when the API sends it.
4. **Handle failure explicitly**: `Http` does not throw on `4xx` / `5xx` by default.
   - Call `->throw()` (or check `$response->successful()`) before using the body.
   - Map errors to domain outcomes: `404` -> "not found", `422` -> validation error shown to the user, `5xx` / timeout -> "service unavailable" with a fallback or a queued retry.
   - `retry()` throws on the first non-retryable `4xx` by default. To treat a status such as `404` as a normal outcome, pass `throw: false` to `retry()`, check the status, then call `->throw()` yourself (see reference.md).
   - Validate the response shape (`$response->json('data.id')` may be `null`) instead of trusting it.
5. **Correlation ID**: pass the current request ID to downstream services (`X-Request-Id` or your agreed header) and include it in every log line, so one user action can be traced across services. In Laravel 11+ put it in `Context` once and it reaches logs and queued jobs automatically.
6. **No secrets in logs and errors**:
   - Never log `Authorization`, cookies, API keys, full request bodies with personal data, or full responses.
   - Keys in the query string end up in exception messages, access logs and Sentry: send them as headers.
   - `RequestException` messages include part of the response body: check what your error tracker stores.
7. **Keep slow calls out of critical paths**:
   - No HTTP calls inside `DB::transaction()`: they hold row locks for the whole network wait.
   - Slow or non-urgent calls (webhooks, syncs, notifications) go to a queued job (see the `laravel-queue-safety` skill).
   - Independent calls run in parallel with `Http::pool()`.
8. **Tests never touch the network**:
   - `Http::preventStrayRequests()` in the base `TestCase`.
   - `Http::fake()` covers success, `4xx`, `5xx`, timeouts and malformed bodies, not only the happy path.
   - `Http::assertSent()` checks headers (auth, correlation ID, idempotency key) and payload.

## Output format

Group findings by severity:

- **Blocker**: no timeout on a call in a web request, retrying non-idempotent writes, using the body without checking the status, secrets in logs or URLs, HTTP inside a transaction
- **Should fix**: retrying `4xx`, no backoff, missing correlation ID, client config duplicated across calls, tests without failure cases
- **Nit**: naming, header casing, macro vs class choice

For each: `path:line, problem, what happens in production, fix (code snippet)`. Then show the corrected client class in full.

## Example

Before:

```php
public function reserve(Order $order): array
{
    $response = Http::post(env('INVENTORY_URL').'/reservations?api_key='.env('INVENTORY_KEY'), [
        'order_id' => $order->id,
        'items' => $order->items->toArray(),
    ]);

    Log::info('Inventory response', ['request' => $order->items, 'response' => $response->body()]);

    return $response->json();
}
```

After:

```php
// config/services.php: 'inventory' => ['url' => env('INVENTORY_URL'), 'key' => env('INVENTORY_KEY')]

class InventoryClient
{
    private function http(): PendingRequest
    {
        return Http::baseUrl(config('services.inventory.url'))
            ->withToken(config('services.inventory.key'))
            ->withHeaders(['X-Request-Id' => Context::get('request_id')])
            ->acceptJson()
            ->connectTimeout(2)
            ->timeout(5);
    }

    public function reserve(Order $order): string
    {
        $response = $this->http()
            ->withHeaders(['Idempotency-Key' => "reserve-order-{$order->id}"])
            ->retry([200, 500, 1000], when: fn (Throwable $e) => $e instanceof ConnectionException
                || ($e instanceof RequestException && ($e->response->serverError() || $e->response->status() === 429)))
            ->post('/reservations', [
                'order_id' => $order->id,
                'items' => $order->items->map->only(['sku', 'quantity'])->values(),
            ])
            ->throw();

        $reservationId = $response->json('data.id')
            ?? throw new UnexpectedValueException('Inventory response has no data.id');

        Log::info('Inventory reserved', ['order_id' => $order->id, 'reservation_id' => $reservationId]);

        return $reservationId;
    }
}
```
