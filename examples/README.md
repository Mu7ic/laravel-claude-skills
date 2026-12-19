# Examples

`demo-app/` is a small Laravel 12 code skeleton with bugs planted on purpose. It is not a runnable app (no `vendor/`, no full schema): it exists so you can see what the skills find and fix.

Install the skills (see the main README), open Claude Code in `examples/demo-app` and try the prompts below. Skills trigger on their own; you do not need to name them.

## N+1 queries -> `laravel-n-plus-one-audit`

Files: `PostController.php`, `resources/views/posts/index.blade.php`, `PostResource.php`.

```
Why is the /posts page slow? Check PostController, the view and PostResource for N+1 and fix it.
```

Planted issues:

1. `Post::latest()->get()` loads no relations.
2. `$post->author` in the Blade loop.
3. `$post->comments()->count()` runs a `COUNT` per post.
4. `$post->comments` and `$comment->author` in the nested loop.
5. The API endpoint loads no relations.
6. `PostResource` reads `author`, `comments` and `tags` without `whenLoaded`.
7. No `Model::preventLazyLoading()`.

Expected result: `/posts` goes from `1 + 3N + M` queries to 4.

## Queue safety -> `laravel-queue-safety`

Files: `app/Jobs/ChargeOrder.php`, `CheckoutController.php`, `config/queue.php`.

```
Review the ChargeOrder job and how CheckoutController dispatches it. Is this safe for production?
```

Planted issues:

1. `Http::post()` does not throw on 4xx/5xx, so a declined card marks the order paid.
2. `catch (\Throwable)` swallows errors, so `$tries` never applies.
3. `uniqid()` idempotency key changes on every attempt.
4. `retry_after` (90) is lower than `$timeout` (120).
5. The job is dispatched inside `DB::transaction()` with `after_commit => false`.
6. `$tries` without `$backoff`.
7. No `Http::timeout()`.
8. The whole cart and loaded relations go into the payload.
9. The cart is written to the error log.
10. The email is sent inside the charge job.

## HTTP client resilience -> `laravel-http-client-resilience`

Files: `app/Services/InventoryClient.php`, `ReservationController.php`, `tests/Feature/ReservationTest.php`.

```
Review InventoryClient, ReservationController and ReservationTest. Is this ready for production?
```

Planted issues:

1. No `timeout` / `connectTimeout` (defaults are 30 s / 10 s) in a web request.
2. `retry(3)` without `when`: retries `4xx` too.
3. The retried `POST` has no idempotency key, so a retry can reserve stock twice.
4. No backoff between retries.
5. API key in the query string.
6. That URL, with the key, is written to the log.
7. The whole user record is sent to the inventory service and logged, along with the full response body.
8. `env()` at call sites returns `null` after `config:cache`.
9. The response is used without checking the status.
10. `json()['data']['available']` crashes on a missing key or a `404`.
11. HTTP calls run inside `DB::transaction()` while `lockForUpdate` holds the row.
12. One sequential stock request per item.
13. No correlation ID.
14. The test hits the real network and covers only the happy path.

## Race conditions -> `laravel-race-conditions`

Files: `app/Services/TicketShop.php`, `database/migrations/2026_12_01_000000_create_ticket_shop_tables.php`, `tests/Feature/TicketShopTest.php`.

```
Review TicketShop, its migration and its test. Customers sometimes report double charges and we oversold an event last week.
```

Planted issues:

1. `buy()` checks the stock in PHP on an already loaded model, then decrements.
2. `pay()` calls `lockForUpdate()` outside a transaction, so the lock protects nothing.
3. `pay()` has no idempotency key: a double click charges twice.
4. `redeem()` uses `firstOrCreate()` without a unique index.
5. `reserveSeat()` locks existing bookings instead of the event, so new ones slip in.
6. `refund()` releases the cache lock before the transaction commits.
7. The lock TTL (5 s) is shorter than the HTTP timeout (30 s).
8. The refund request runs inside the transaction.
9. The wallet is credited outside the "already refunded" check.
10. `transfer()` locks wallets in argument order, so opposite transfers deadlock.
11. The test buys twice in a row, so it passes on the broken code.

`cancel()` is correct on purpose: the skill should not report it.

Run `git stash` or `git checkout .` between attempts to get the buggy code back.
