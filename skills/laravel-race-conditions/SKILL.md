---
name: laravel-race-conditions
description: Use when Laravel code reads a value and then writes based on it (balance, stock, coupons, bookings, limits, statuses), uses firstOrCreate, lockForUpdate or Cache::lock, or when users report duplicates, double submits, negative balances or overselling.
---

# Laravel Race Conditions

Two requests run the same code at the same time. Both read the old value, both pass the check, both write. It works locally and in tests, then fails under load or on a double click. For every write, ask: **what did this code read to decide, and can another request change it before the write commits?**

For lock details, retries and a test that really catches a race, read [reference.md](reference.md).

## Pick the mechanism

Use the first row that fits:

| Situation | Mechanism |
|---|---|
| Something must exist only once (one coupon per user, one payment per order) | **Unique index**, then handle the violation |
| A number changes and has a limit (stock, balance, seats counter) | **Conditional update**: `where('stock', '>=', $qty)->decrement(...)`, check affected rows |
| A status moves once (`pending` -> `paid`) | **Conditional update** on the old status, check affected rows |
| Several reads and writes depend on one row | `DB::transaction()` + `lockForUpdate()` **before** the deciding read |
| A limit on a set of rows (max N bookings per event) | Lock the **parent** row, then count |
| Work outside the database (API call, file, report) | `Cache::lock()` with a TTL, plus an idempotency key |
| A person edits a form for minutes | Optimistic check: a `version` column in the `WHERE` |

## Checklist

1. **A transaction alone does not stop a race.** Two transactions can both read `stock = 1`. Look for `if ($model->x ...)` followed by `save()`, `update()`, `decrement()` or `create()`.
2. **`lockForUpdate()` is used correctly**:
   - Inside `DB::transaction()`. Outside, the lock is released as soon as the `SELECT` ends.
   - On the read that makes the decision. A model loaded earlier (route model binding, constructor) is stale: query it again with the lock.
   - Every writer of that row takes the lock or uses a conditional update. A plain read is not blocked.
   - Not on an aggregate: `lockForUpdate()->count()` is an error on PostgreSQL.
   - Not on existing children to limit new ones: rows that do not exist yet cannot be locked. Lock the parent.
3. **`firstOrCreate()` / `updateOrCreate()` have a matching unique index** on exactly the search columns. Without it they create duplicates. The `unique` validation rule does not replace the index either.
4. **Affected rows are checked.** A conditional update that matched 0 rows means "someone was first": stop and report it, do not continue.
5. **`Cache::lock()` is used correctly**:
   - Taken outside the transaction and released after the commit. Released inside it, the next owner still reads old data.
   - Its TTL is longer than the slowest run. After it expires a second owner gets in, so back it with a database constraint when money or stock is involved.
   - The store is shared between servers (redis, database), not `file` or `array`.
   - `get()` returning `false` and `LockTimeoutException` from `block()` are both handled.
6. **No slow work while holding a row lock.** HTTP calls, mail and file work go before or after the transaction (see `laravel-http-client-resilience` and `laravel-queue-safety`).
7. **Deadlocks**: lock rows in a fixed order (sort by id) and pass attempts to `DB::transaction($callback, 3)`. The callback then may run more than once, so it contains no side effects outside the database.
8. **The browser is not a guard.** A disabled button does not stop a retry or a second tab. Repeated submits need a unique idempotency key on the server.

## Output format

Write each race as a short timeline, so the reader can see it is real:

```
A: reads stock = 1
B: reads stock = 1
A: stock = 0, order created
B: stock = -1, order created
```

Group findings by severity:

- **Blocker**: money, stock or limits can be broken, duplicates can be created, a lock that does not protect anything
- **Should fix**: slow work under a lock, missing deadlock retry, lock failure not handled
- **Nit**: a heavier mechanism than needed

For each: `path:line, timeline, fix (code snippet)`. Include the migration when the fix needs an index. Do not report a race when a constraint or a conditional update already prevents it.

## Example

Before:

```php
public function buy(Product $product, Request $request)
{
    if ($product->stock < 1) {
        abort(409, 'Sold out');
    }

    DB::transaction(function () use ($product, $request) {
        $product->decrement('stock');
        Order::create(['product_id' => $product->id, 'user_id' => $request->user()->id]);
    });
}
```

After:

```php
public function buy(Product $product, Request $request)
{
    DB::transaction(function () use ($product, $request) {
        $sold = Product::whereKey($product->id)
            ->where('stock', '>=', 1)
            ->decrement('stock');

        abort_if($sold === 0, 409, 'Sold out');

        Order::create(['product_id' => $product->id, 'user_id' => $request->user()->id]);
    });
}
```

The check and the write are now one SQL statement, so no request can get between them. As a last line of defence add `CHECK (stock >= 0)` in a migration.
