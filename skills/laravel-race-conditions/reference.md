# Laravel Race Conditions: reference

Details for the `laravel-race-conditions` skill. Read the section you need.

## 1. Unique index and "create once"

```php
// migration
$table->unique(['user_id', 'coupon_id']);
```

`firstOrCreate()` in current Laravel versions handles a lost race itself: it catches the unique violation and returns the existing row. This works **only** when the index exists. Use `$model->wasRecentlyCreated` to tell "created" from "already there".

To treat a duplicate as an error instead:

```php
try {
    Redemption::create(['user_id' => $user->id, 'coupon_id' => $coupon->id]);
} catch (UniqueConstraintViolationException) {
    abort(409, 'Coupon already used');
}
```

PostgreSQL: after a failed statement the whole transaction is aborted (`25P02 current transaction is aborted`). To catch the violation and go on in the same transaction, wrap the insert in a nested `DB::transaction()`, which creates a savepoint:

```php
DB::transaction(function () use ($data) {
    try {
        DB::transaction(fn () => Redemption::create($data));
    } catch (UniqueConstraintViolationException) {
        // the outer transaction is still usable
    }
});
```

Columns that can be `NULL` do not conflict with each other in a unique index by default. Make them `NOT NULL`, or use `NULLS NOT DISTINCT` on PostgreSQL 15+.

## 2. Conditional updates

```php
// balance
$ok = Wallet::whereKey($id)->where('balance', '>=', $amount)->decrement('balance', $amount);

// status: only one request wins
$won = Order::whereKey($id)->where('status', 'pending')->update(['status' => 'paid', 'paid_at' => now()]);

if ($won === 0) {
    return; // another request already did it
}
```

- `update()` and `decrement()` on the query builder return the number of affected rows. On a model instance (`$order->update()`) they do not check the old value.
- Query builder updates fire no model events (`updated`, observers). If the project relies on them, use `lockForUpdate()` and save the model.
- A model loaded before the update is stale afterwards: `refresh()` it.

## 3. Row locks

```php
DB::transaction(function () use ($from, $to, $amount) {
    $wallets = Wallet::whereKey([$from, $to])
        ->orderBy('id')          // same order everywhere: no deadlock between A->B and B->A
        ->lockForUpdate()
        ->get()
        ->keyBy('id');

    if ($wallets[$from]->balance < $amount) {
        throw new InsufficientFunds();
    }

    $wallets[$from]->decrement('balance', $amount);
    $wallets[$to]->increment('balance', $amount);
}, attempts: 3);
```

| Case | Result |
|---|---|
| `lockForUpdate()` outside a transaction | lock is released when the query ends, protects nothing |
| Plain `SELECT` while the row is locked | not blocked, reads the old committed value |
| `lockForUpdate()->count()` on PostgreSQL | error `0A000`: `FOR UPDATE is not allowed with aggregate functions` |
| SQLite | `lockForUpdate()` adds nothing to the SQL, so tests on SQLite prove nothing about locks |

Limit on a set of rows: lock the parent.

```php
DB::transaction(function () use ($eventId, $user) {
    $event = Event::lockForUpdate()->findOrFail($eventId);

    abort_if($event->bookings()->count() >= $event->capacity, 409, 'Full');

    $event->bookings()->create(['user_id' => $user->id]);
});
```

This works only if every place that creates a booking locks the event first.

Workers picking rows from a table: `->lock('for update skip locked')` lets each worker take different rows (PostgreSQL, MySQL 8+).

## 4. Cache locks

```php
try {
    Cache::lock("report:{$user->id}", 120)->block(5, function () use ($user) {
        DB::transaction(fn () => $this->build($user)); // commits before the lock is released
    });
} catch (LockTimeoutException) {
    abort(409, 'Already in progress');
}
```

- The first number is the TTL. If the work takes longer, the lock expires and a second process starts while the first still runs.
- `release()` by an old owner does not remove the new owner's lock. Avoid `forceRelease()`: it does.
- Prefer a database mechanism when the protected data is in the database: it cannot expire or be evicted.

## 5. Repeated submits

```php
// the form or client sends one key per attempt to pay
$table->unique(['user_id', 'idempotency_key']);
```

```php
$payment = Payment::firstOrCreate(
    ['user_id' => $user->id, 'idempotency_key' => $request->header('Idempotency-Key')],
    ['amount' => $amount, 'status' => 'pending'],
);

if (! $payment->wasRecentlyCreated) {
    return new PaymentResource($payment); // same answer, no second charge
}
```

Require the key in validation. A missing key must be a `422`, not `NULL`.

## 6. Optimistic check for long edits

```php
$saved = Article::whereKey($id)
    ->where('version', $request->integer('version'))
    ->update([...$data, 'version' => DB::raw('version + 1')]);

abort_if($saved === 0, 409, 'Someone else changed this article');
```

## 7. A test that catches the race

Calling the action twice in a row proves nothing: the second call already sees the first result. The second buyer must act **between** the read and the write. A second database connection does that without sleeps or threads.

Requirements: the same database as production (not SQLite) and `DatabaseTruncation` instead of `RefreshDatabase`, because the second connection cannot see rows from an uncommitted test transaction.

**Never leave out the lock timeout on the rival connection.** Both connections live in one PHP process, so without it the rival waits for a lock that the same process holds, and the test hangs forever as soon as the code is fixed.

```php
uses(DatabaseTruncation::class);

it('sells the last item once', function () {
    $product = Product::factory()->create(['stock' => 1]);

    config(['database.connections.rival' => config('database.connections.'.config('database.default'))]);
    $rival = DB::connection('rival');
    $rival->statement("SET lock_timeout = '300ms'"); // PostgreSQL; MySQL: SET innodb_lock_wait_timeout = 1

    $rivalSold = null;

    DB::listen(function (QueryExecuted $query) use ($rival, $product, &$rivalSold) {
        if ($rivalSold !== null || $query->connectionName === 'rival' || ! str_contains($query->sql, 'products')) {
            return;
        }

        $rivalSold = 0; // set first: the rival query triggers this listener too

        try {
            $rivalSold = $rival->table('products')
                ->where('id', $product->id)->where('stock', '>=', 1)->decrement('stock');
        } catch (QueryException) {
            // blocked by our row lock: the rival has to wait, which is correct
        }
    });

    $weSold = (int) app(BuyProduct::class)->handle($product->id);

    expect($weSold + $rivalSold)->toBe(1)
        ->and($product->fresh()->stock)->toBe(0);
});
```

This recipe needs a `SELECT` inside the action. If the action decides on a model that was **loaded before the call** (route model binding), its first query is already the write and the rival comes too late: the test passes on broken code. In that case the race is simpler to reproduce. Load the model, let the rival sell the item, then call the action with the stale model:

```php
$stale = Product::findOrFail($product->id);                  // stock = 1
$rival->table('products')->where('id', $product->id)->decrement('stock');

expect(fn () => app(Shop::class)->buy($user, $stale))->toThrow(HttpException::class)
    ->and($product->fresh()->stock)->toBe(0);
```

In the first recipe `handle()` returns whether the item was sold. Run the test against the old code first: it must fail there. A race test that has never failed is not evidence.

## 8. Symptoms

| Symptom | Usual cause |
|---|---|
| Negative stock or balance | check in PHP, then `decrement()` |
| Two identical rows created within milliseconds | `firstOrCreate()` without a unique index, or a double click |
| Counter lower than the real number | `$m->count = $m->count + 1; $m->save()` instead of `increment()` |
| More bookings than capacity | count without locking the parent row |
| `Deadlock detected` / error `1213` | rows locked in different order |
| Duplicates although `Cache::lock()` is used | lock released before the commit, TTL too short, or a cache store that is not shared |
