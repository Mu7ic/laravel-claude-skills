---
name: laravel-n-plus-one-audit
description: Use when auditing Laravel Eloquent code for N+1 queries, missing eager loading, slow relation access in loops, Blade views or API Resources.
---

# Laravel N+1 Audit

Find places where relations are lazily loaded inside loops, Blade templates or API Resources, and fix them.

## Where to look

- `foreach` / `map` / `each` over a collection that accesses `$item->relation`.
- Blade: `@foreach ($posts as $post) {{ $post->author->name }}`.
- API Resources calling `$this->relation` without `whenLoaded()`.
- Accessors that run a query (`getXAttribute` using `$this->relation`).
- `->count()`, `->exists()` on a relation inside a loop (use `withCount` / `withExists`).

## Fix patterns

| Problem | Fix |
|---|---|
| Relation read in loop | `Model::with('relation')->get()` |
| Nested relation | `with('comments.author')` |
| Count in loop | `withCount('comments')` |
| Conditional aggregate | `withSum`, `withAvg`, `withExists` |
| Already-loaded collection | `$models->load('relation')` |
| Resource hits the DB | `$this->whenLoaded('relation')` |

## Prevention

Recommend enabling in `AppServiceProvider::boot()`:

```php
Model::preventLazyLoading(! app()->isProduction());
```

## Output format

A table: `file | line | problem | fix`, then a short summary with the estimated query reduction (for example "1 + N queries becomes 2").
