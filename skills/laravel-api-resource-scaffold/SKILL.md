---
name: laravel-api-resource-scaffold
description: Use when the user wants a complete Laravel REST API for a model (migration, model, FormRequests, Resource, Policy, Controller, routes and tests) from a short description.
---

# Laravel API Resource Scaffold

Given a model description (name and fields), generate a full, consistent CRUD API.

## Steps

1. Confirm the model name, fields with types, relations and ownership (who can access it). Ask only if something is ambiguous.
2. Generate, in this order:
   - Migration (typed columns, indexes, foreign keys with `constrained()`).
   - Model (`$fillable`, `casts()`, relations).
   - Factory.
   - `Store{Model}Request` and `Update{Model}Request` (rules, `authorize()` returning true when the Policy handles it).
   - `{Model}Resource` (use `whenLoaded()` for relations).
   - `{Model}Policy` (register it if auto-discovery is not used).
   - `{Model}Controller` using `apiResource` conventions, thin methods, `Gate::authorize()` (Laravel 11+ base `Controller` no longer includes `AuthorizesRequests`, so `$this->authorize()` fails unless you add the trait).
   - Routes: `Route::apiResource('models', ModelController::class)->middleware('auth:sanctum');`
   - Pest feature tests (see the `pest-test-generator` skill).
3. Pagination: `index` returns `Resource::collection($query->paginate())`.
4. Run `php artisan migrate` and the tests if the environment allows it.

## Rules

- Never return models directly; always Resources.
- Status codes: 201 on store, 204 on destroy, 200 otherwise.
- Use `$request->validated()` only.
- Scope queries to the authenticated user when the model is user-owned.
- Keep logic out of controllers; extract an Action class if a method exceeds about 15 lines.

## Output

List of created files with paths, then the commands needed to finish (`php artisan migrate`, `./vendor/bin/pest`).
