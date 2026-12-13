---
name: laravel-code-review
description: Use when reviewing Laravel code (controllers, FormRequests, policies, jobs, models) for security, correctness and maintainability problems before merge.
---

# Laravel Code Review

Review the provided diff or files as a senior Laravel engineer. Be concrete: every finding needs file, line, problem and a fix.

## Checklist

1. **Validation and input**
   - Input is validated in a `FormRequest`, not inline in the controller.
   - Controllers use `$request->validated()`, never `$request->all()`.
   - No mass assignment holes: check `$fillable` / `$guarded` on models.
2. **Authorization**
   - Every state-changing route is protected by a Policy, Gate or middleware.
   - Route model binding is scoped to the owner where needed (`scopeBindings`, or a `where` on the user's relation).
3. **Database**
   - Multi-step writes are wrapped in `DB::transaction()`.
   - No queries inside loops (see the `laravel-n-plus-one-audit` skill).
   - Raw queries use bindings, never string interpolation.
4. **Architecture**
   - Controllers are thin; business logic lives in Actions or Services.
   - No `env()` calls outside config files.
   - Heavy work (mail, HTTP calls, PDF) goes to queued jobs.
5. **Jobs and events**
   - Jobs are idempotent and define `$tries`, `$backoff` and `failed()`.
   - Jobs dispatched inside transactions use `afterCommit`.
6. **API responses**
   - Return API Resources, not raw models (avoids leaking hidden fields).
   - Correct HTTP status codes (201 on create, 204 on delete, 422 on validation).

## Output format

Group findings by severity:

- **Blocker**: security, data loss, broken behavior
- **Should fix**: performance, maintainability
- **Nit**: style

For each: `path:line, problem, suggested fix (code snippet)`. End with a one-line verdict: approve / approve with changes / request changes.
