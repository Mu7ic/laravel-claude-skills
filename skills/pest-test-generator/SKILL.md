---
name: pest-test-generator
description: Use when the user asks to write Pest feature or unit tests for a Laravel route, controller, FormRequest, Action or service, including edge cases and authorization.
---

# Pest Test Generator

Generate Pest tests for Laravel code. Read the route, controller, FormRequest, Policy and model factory first.

## Process

1. Identify the route and HTTP method (`php artisan route:list --path=...` if available).
2. Read the FormRequest rules and the Policy.
3. Check that a factory exists for every model involved; create one if missing.
4. Write tests covering:
   - **Happy path**: correct status, JSON structure, database state.
   - **Validation**: one case per rule, using a dataset.
   - **Authorization**: guest gets 401, wrong user gets 403, owner succeeds.
   - **Edge cases**: empty values, max lengths, duplicates, not found (404).
   - **Side effects**: `Queue::fake()`, `Event::fake()`, `Mail::fake()` assertions.

## Conventions

- Use `uses(RefreshDatabase::class)` (or `LazilyRefreshDatabase`).
- Use `it('...')` with descriptive sentences.
- Use datasets for validation:

```php
it('rejects invalid payloads', function (array $payload, string $field) {
    actingAs(User::factory()->create())
        ->postJson('/api/posts', $payload)
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field);
})->with([
    'missing title' => [['body' => 'x'], 'title'],
    'title too long' => [['title' => str_repeat('a', 300)], 'title'],
]);
```

- Assert the database: `assertDatabaseHas`, `assertDatabaseMissing`, `assertDatabaseCount`.
- Never hit real external services; fake HTTP with `Http::fake()`.

## Output

One test file per class under test, placed in `tests/Feature` or `tests/Unit`, followed by the command to run it: `./vendor/bin/pest tests/Feature/XTest.php`.
