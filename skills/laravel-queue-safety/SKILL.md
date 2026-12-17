---
name: laravel-queue-safety
description: Use when writing, reviewing or debugging Laravel queued jobs, queued listeners, Horizon or queue config, especially for duplicate runs, retries, timeouts, jobs dispatched inside transactions, or jobs that call external APIs.
---

# Laravel Queue Safety

Queues deliver jobs **at least once**. A job can run twice, run after the data it needs is gone, or be killed halfway. Review every job, queued listener and queue config against the rules below. Bugs here rarely show up locally; they show up in production under load.

For timeout math, uniqueness options and payload details, read [reference.md](reference.md) when the case is not obvious.

## Checklist

1. **Idempotency**: running `handle()` twice must not double-charge, double-send or double-insert.
   - Guard with state checks (`if ($order->invoice_sent_at) return;`), unique DB constraints, `upsert()` or `firstOrCreate()`.
   - External calls that create something send an idempotency key derived from the job's data (for example `"invoice-{$invoice->id}"`), not a random one.
   - Order side effects so a crash between them is safe to retry: record intent, call out, mark done.
2. **Dispatch after commit**: a job dispatched inside `DB::transaction()` can start before the commit and not find its rows, or run for a rolled-back write.
   - Use `->afterCommit()`, `public $afterCommit = true;`, or `'after_commit' => true` on the connection.
   - Queued listeners: implement `ShouldQueueAfterCommit`. Events dispatched in transactions: `ShouldDispatchAfterCommit`.
3. **Retries**: `$tries` alone retries immediately and hammers a failing dependency.
   - Always pair `$tries` with `$backoff` (an array for exponential: `[10, 60, 300]`).
   - Jobs that `release()` (rate limits, `WithoutOverlapping`) burn attempts: use `retryUntil()` plus `$maxExceptions` instead of a small `$tries`.
   - Implement `failed(Throwable $e)` to alert or compensate. Never swallow exceptions in `handle()` just to "make it green".
4. **Timeouts**: every job that does I/O sets `$timeout`, and **the connection's `retry_after` must be larger than the longest job timeout** (and Horizon's supervisor `timeout`). Otherwise the job is handed to a second worker while the first is still running.
   - Set `$failOnTimeout = true` for jobs that must not be retried after a timeout.
   - HTTP calls inside jobs have their own `Http::timeout()` shorter than the job `$timeout`.
5. **Concurrency and duplicates**:
   - `ShouldBeUnique` (with `uniqueId()` and `$uniqueFor`) stops duplicates from being queued.
   - `WithoutOverlapping($key)` middleware stops two copies from running at once.
   - Both need a cache driver with atomic locks (redis, database, memcached), not `array` or `file` across servers.
6. **Payload**:
   - Pass models (with `SerializesModels`) or IDs, never big arrays, collections, files or API responses. SQS caps a message at 256 KB.
   - Loaded relations are re-queried when the job runs: use `$model->withoutRelations()` or the `#[WithoutRelations]` attribute.
   - The model may be deleted before the job runs: decide between `$deleteWhenMissingModels = true` and failing loudly.
   - The job sees the model **as it is at run time**, not at dispatch. Pass the values you need if dispatch-time state matters (for example the price at checkout).
7. **Long work**: split jobs that loop over thousands of rows into a `Bus::batch()` of smaller jobs or chunked jobs; check `$this->batch()?->cancelled()` in batch jobs.

## Output format

Group findings by severity:

- **Blocker**: double side effects, lost jobs, `retry_after` <= timeout, dispatch inside a transaction
- **Should fix**: missing backoff or timeout, heavy payload, no `failed()`
- **Nit**: naming, queue names, tags

For each: `path:line, problem, what happens in production, fix (code snippet)`. Then show the corrected job class in full.

## Example

Before:

```php
class SendInvoice implements ShouldQueue
{
    use Queueable;

    public $tries = 5;

    public function __construct(public Invoice $invoice) {}

    public function handle(): void
    {
        Http::post('https://accounting.example/api/invoices', $this->invoice->toArray());
        $this->invoice->update(['sent_at' => now()]);
    }
}

// in a controller
DB::transaction(function () use ($data) {
    $invoice = Invoice::create($data);
    SendInvoice::dispatch($invoice);
});
```

After:

```php
class SendInvoice implements ShouldQueue
{
    use Queueable;

    public $tries = 5;
    public $backoff = [10, 60, 300, 900];
    public $timeout = 30;

    public function __construct(public Invoice $invoice) {}

    public function handle(): void
    {
        if ($this->invoice->sent_at) {
            return; // already done by a previous attempt
        }

        Http::timeout(10)
            ->withHeaders(['Idempotency-Key' => "invoice-{$this->invoice->id}"])
            ->post('https://accounting.example/api/invoices', [
                'number' => $this->invoice->number,
                'amount' => $this->invoice->amount,
            ])
            ->throw();

        $this->invoice->update(['sent_at' => now()]);
    }

    public function failed(Throwable $e): void
    {
        report($e);
    }
}

// in a controller
DB::transaction(function () use ($data) {
    $invoice = Invoice::create($data);
    SendInvoice::dispatch($invoice)->afterCommit();
});
```

Also confirm `retry_after` for this connection is above 30 seconds (the default 90 is fine here).
