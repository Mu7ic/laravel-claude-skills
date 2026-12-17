# Laravel Queue Safety: reference

Details for the `laravel-queue-safety` skill. Read the section you need.

## 1. Timeouts: which number wins

| Setting | Where | Meaning |
|---|---|---|
| `$timeout` | job class | Max seconds one attempt may run. Overrides the worker's `--timeout`. |
| `--timeout` | `queue:work` (default 60) | Fallback for jobs without `$timeout`. |
| `timeout` | Horizon supervisor in `config/horizon.php` | Same as `--timeout` for Horizon workers. |
| `retry_after` | connection in `config/queue.php` (default 90) | Seconds after which a reserved job that has not finished is **released to another worker**. |
| `Http::timeout()` | inside `handle()` | Max seconds for one HTTP call. |

Rules:

- `retry_after` > the largest `$timeout` / worker timeout on that connection, by a margin (for example timeout 120, retry_after 150). If not, a slow job runs twice in parallel.
- Jobs that need a much longer timeout go to a separate connection with its own `retry_after`.
- Amazon SQS ignores `retry_after` and uses the queue's visibility timeout: set it the same way.
- Timeouts need the `pcntl` PHP extension. Without it a stuck job blocks the worker.
- `Http::timeout()` plus retries inside the job must fit inside `$timeout`.

## 2. Retries

| Need | Use |
|---|---|
| Retry a few times with pauses | `$tries` + `$backoff = [10, 60, 300]` |
| Keep retrying for a period (rate limits, releases) | `retryUntil(): DateTime` + `$maxExceptions` |
| Fail on the first real error but allow releases | `$maxExceptions = 1` with `retryUntil()` |
| Do not retry after a timeout | `$failOnTimeout = true` |
| Give up on a permanent error (4xx, invalid data) | `$this->fail($e)` instead of throwing |

`release()` and middleware such as `WithoutOverlapping` and `RateLimited` count as attempts. With `$tries = 3` a job released three times fails without ever running its logic.

## 3. Duplicates and overlap

| Tool | Stops | Notes |
|---|---|---|
| `ShouldBeUnique` | a second copy from being queued while the first is queued or running | `uniqueId()` defines "same job"; `$uniqueFor` is the lock TTL |
| `ShouldBeUniqueUntilProcessing` | duplicates only until the job starts | a new copy can be queued while the first runs |
| `WithoutOverlapping($key)` middleware | two copies from running at the same time | others are released; use `->releaseAfter()`, `->expireAfter()`, or `->dontRelease()` |
| DB unique constraint / `upsert()` | duplicate rows, whatever the queue does | the last line of defence; always worth having |
| Idempotency key on external API | duplicate charges, emails, documents | key must be stable across retries |

All lock-based tools need a shared cache with atomic locks (redis, database, memcached, dynamodb).

## 4. Transactions

A job dispatched inside `DB::transaction()` is pushed to the queue immediately. A worker can pick it up before the commit:

- the row does not exist yet: `ModelNotFoundException`, or the job silently does nothing;
- the transaction rolls back: the job acts on data that never existed.

Fixes, from narrow to broad:

```php
SendInvoice::dispatch($invoice)->afterCommit();        // one dispatch

class SendInvoice implements ShouldQueue
{
    public $afterCommit = true;                         // every dispatch of this job
}

// config/queue.php, per connection
'redis' => [
    'driver' => 'redis',
    'after_commit' => true,                             // every job on the connection
],
```

Queued listeners: `implements ShouldQueueAfterCommit`. Events: `implements ShouldDispatchAfterCommit`. Mail and notifications queued inside a transaction have the same problem: use `->afterCommit()` there too.

## 5. Payload

- With `SerializesModels` (included in Laravel 11+ `Queueable`), a model is stored as class + ID and **re-fetched when the job runs**. Loaded relations are re-fetched too.
- Use `$model->withoutRelations()` or put `#[WithoutRelations]` on the constructor property to skip relations.
- Values that must reflect dispatch time (price, status, user's locale) are passed as plain scalars.
- Large data (CSV rows, API responses, file contents) goes to storage or a table; pass the path or ID.
- If the model can be deleted before the job runs: `public $deleteWhenMissingModels = true;` only when skipping is truly fine.

## 6. Common production failures

| Symptom | Usual cause |
|---|---|
| Customer charged or emailed twice | no idempotency guard + retry or `retry_after` < runtime |
| "No query results for model" in failed jobs | dispatch inside a transaction, or model deleted |
| Job fails after `MaxAttemptsExceededException` without errors in logs | releases (`WithoutOverlapping`, `RateLimited`) used up `$tries`, or the job timed out |
| Workers pile up and the downstream API returns 429 | `$tries` without `$backoff` |
| Job "never finishes", worker restarts | no `$timeout`, HTTP call without `Http::timeout()`, missing `pcntl` |
| Queue memory grows, Redis is huge | big payloads, serialized relations |
