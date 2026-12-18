# Laravel HTTP Client Resilience: reference

Details for the `laravel-http-client-resilience` skill. Read the section you need.

## 1. Timeouts

| Setting | Default | Meaning |
|---|---|---|
| `connectTimeout($s)` | 10 s | Max wait to open the TCP/TLS connection. Usually 1–3 s inside one network. |
| `timeout($s)` | 30 s | Max wait for the whole response. Set per endpoint from its real p99 plus a margin. |

Budget rule: `attempts × timeout + sum(sleeps)` must be below the caller's own limit:

| Caller | Limit to stay under |
|---|---|
| Web request | PHP-FPM `request_terminate_timeout`, nginx `fastcgi_read_timeout`, load balancer timeout, and the user's patience (~2–5 s) |
| Queued job | the job's `$timeout` (which must itself be below `retry_after`) |
| Artisan command / scheduler | the schedule interval, or use `withoutOverlapping()` |

Example: `timeout(5)` with `retry([200, 500])` is up to 3 attempts: `3 × 5 + 0.7 ≈ 15.7 s`. Fine for a job with `$timeout = 30`, too slow for a page load.

## 2. Retries

`retry()` signature: `retry(int|array $times, int|Closure $sleepMilliseconds = 0, ?callable $when = null, bool $throw = true)`.

- An array as the first argument sets the sleeps between attempts: `retry([200, 500, 1000])` makes up to 4 attempts.
- Without `$when`, **every** failure is retried, including `400`, `401`, `404`, `422`.
- With `$throw = true` (default) a `RequestException` is thrown when attempts run out or `$when` returns `false`.

Status codes:

| Status | Retry? | Why |
|---|---|---|
| connection error / timeout | yes, if the request is idempotent | transient; for writes the first attempt may have succeeded |
| `408`, `429`, `502`, `503`, `504` | yes, with backoff; respect `Retry-After` | transient by definition |
| `500` | usually yes, a limited number of times | often transient, sometimes a bug on their side |
| `400`, `401`, `403`, `404`, `409`, `422` | no | the same request fails the same way |

Reusable `$when`:

```php
fn (Throwable $e) => $e instanceof ConnectionException
    || ($e instanceof RequestException && in_array($e->response->status(), [408, 429, 500, 502, 503, 504], true));
```

Idempotency for writes:

- A timeout on `POST /payments` does not tell you whether the payment happened. Retrying without an idempotency key may create a second one.
- Send a stable key derived from your data (`"order-{$id}"`), not `Str::uuid()` per attempt.
- If the API has no idempotency support, do not retry the write automatically: check the state (`GET`) first or hand off to a human.

## 3. Error handling

| Method | Use |
|---|---|
| `->throw()` | throw `RequestException` on `4xx`/`5xx` |
| `->throwIf($cond)` / `->throwUnlessStatus(200)` | conditional |
| `$response->successful()` / `failed()` | `2xx` / `>= 400` |
| `clientError()` / `serverError()` | `4xx` / `5xx` |
| `$response->json('a.b', $default)` | read nested keys safely |

Treat an expected status as a result, not an error:

```php
$response = $this->http()
    ->retry([200, 500], when: $retryable, throw: false) // do not throw when retries stop
    ->get("/stock/{$sku}");

if ($response->notFound()) {
    return 0; // unknown SKU: nothing available
}

$response->throw(); // any other 4xx/5xx is still an error
```

Without `throw: false`, `retry()` throws `RequestException` on the `404` before your status check runs.

Translate exceptions at the client boundary into your own exceptions (`InventoryUnavailable`, `ReservationRejected`) so controllers and jobs do not depend on HTTP details.

Simple circuit breaker when a dependency is down for minutes: count failures in the cache, and while the counter is above a threshold skip the call and return the fallback until the key expires. This avoids tying up every worker on a dead service.

## 4. Correlation IDs

Laravel 11+:

```php
// middleware for incoming requests
Context::add('request_id', $request->header('X-Request-Id') ?? (string) Str::uuid());

// AppServiceProvider::boot(): every outgoing request carries it
Http::globalRequestMiddleware(fn ($request) => $request->withHeader(
    'X-Request-Id', Context::get('request_id', (string) Str::uuid())
));
```

`Context` values are added to log entries and passed to queued jobs dispatched during the request, so the same ID shows up in the web log, the job log and the downstream service.

## 5. Logging and secrets

| Do | Do not |
|---|---|
| Log method, path, status, duration, correlation ID, your own entity IDs | Log `Authorization`, cookies, tokens, full bodies, card or passport data |
| Send keys as headers (`withToken`, `withHeaders`) | Put keys in the query string: they leak into exception messages, proxies, access logs and Sentry |
| Log a truncated or whitelisted part of an error body | Log the whole response of a third-party API |

`RequestException` includes the start of the response body in its message (120 characters by default). Adjust with `RequestException::truncateAt()` or `dontTruncate()` only if your error tracker is safe for that data.

## 6. Testing

```php
// tests/TestCase.php
protected function setUp(): void
{
    parent::setUp();
    Http::preventStrayRequests();
}
```

```php
it('reserves stock', function () {
    Http::fake(['inventory.test/*' => Http::response(['data' => ['id' => 'r-1']], 201)]);

    expect(app(InventoryClient::class)->reserve($order))->toBe('r-1');

    Http::assertSent(fn (Request $r) =>
        $r->hasHeader('Idempotency-Key', "reserve-order-{$order->id}")
        && $r->hasHeader('X-Request-Id'));
});

it('retries on 503 then succeeds', function () {
    Http::fake(['inventory.test/*' => Http::sequence()
        ->pushStatus(503)
        ->push(['data' => ['id' => 'r-1']], 201)]);

    expect(app(InventoryClient::class)->reserve($order))->toBe('r-1');
    Http::assertSentCount(2);
});

it('does not retry 422', function () {
    Http::fake(['inventory.test/*' => Http::response(['message' => 'Out of stock'], 422)]);

    expect(fn () => app(InventoryClient::class)->reserve($order))->toThrow(RequestException::class);
    Http::assertSentCount(1);
});

it('handles a timeout', function () {
    Http::fake(fn () => throw new ConnectionException('timed out'));

    expect(fn () => app(InventoryClient::class)->reserve($order))->toThrow(ConnectionException::class);
});
```

Cover at least: success, one `4xx`, one `5xx` that recovers, a timeout, and a body without the expected keys.
