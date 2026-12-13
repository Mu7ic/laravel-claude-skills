---
name: postgres-migration-safety
description: Use when writing or reviewing Laravel migrations for PostgreSQL on large or live tables, to avoid long locks, downtime and unsafe rollbacks.
---

# PostgreSQL Migration Safety (Laravel)

Review each migration for operations that lock tables or rewrite data on a live database.

## Risky operations and safe alternatives

| Risky | Safer approach |
|---|---|
| `CREATE INDEX` on a big table | `CREATE INDEX CONCURRENTLY` (set `public $withinTransaction = false;`) |
| Add `NOT NULL` column with default (older PG) | Add nullable, backfill in batches, then set `NOT NULL` |
| `ALTER COLUMN TYPE` | New column, dual write, backfill, swap |
| Add foreign key | `ADD CONSTRAINT ... NOT VALID`, then `VALIDATE CONSTRAINT` |
| Add `CHECK` constraint | Same: `NOT VALID` then `VALIDATE` |
| Drop column used by running code | Deploy code that stops using it first, drop in a later release |
| Rename column or table | Expand and contract (add new, migrate, remove old) |
| Big `UPDATE` backfill | Chunk by id, `sleep` between chunks, run in a job |

## Concurrent index example

```php
return new class extends Migration {
    public $withinTransaction = false;

    public function up(): void
    {
        DB::statement('CREATE INDEX CONCURRENTLY IF NOT EXISTS orders_user_id_idx ON orders (user_id)');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX CONCURRENTLY IF EXISTS orders_user_id_idx');
    }
};
```

## Also check

- `down()` exists and truly reverses `up()`.
- A `lock_timeout` is set for DDL: `SET lock_timeout = '5s'`.
- Migration does not mix schema changes with large data changes.
- Index names are explicit and stable.

## Output format

For each migration: **risk level** (low / medium / high), the problematic statement, why it is risky, and a rewritten safe version.
