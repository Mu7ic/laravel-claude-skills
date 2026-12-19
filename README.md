# laravel-claude-skills

Production-minded **Agent Skills for Laravel and PostgreSQL**. Drop them into Claude Code (or any agent that supports `SKILL.md`) and get senior-level code review, N+1 audits, Pest tests, safe migrations and API scaffolding.

![validate](https://github.com/Mu7ic/laravel-claude-skills/actions/workflows/validate.yml/badge.svg)
![license](https://img.shields.io/badge/license-MIT-blue)

![laravel-n-plus-one-audit finds and fixes N+1 queries in a Laravel app](docs/demo.gif)

*Condensed replay of a real `claude` run on a demo app: the `laravel-n-plus-one-audit` skill triggers on its own, finds 7 issues and fixes them.*

> Built by a backend developer with 10+ years of Laravel / PostgreSQL / microservices experience.

## Skills

| Skill | What it does |
|---|---|
| [`laravel-code-review`](skills/laravel-code-review/SKILL.md) | Security, validation, authorization, transactions and architecture review |
| [`laravel-n-plus-one-audit`](skills/laravel-n-plus-one-audit/SKILL.md) | Finds and fixes N+1 queries in loops, Blade and API Resources |
| [`pest-test-generator`](skills/pest-test-generator/SKILL.md) | Pest feature tests with datasets, auth cases and fakes |
| [`postgres-migration-safety`](skills/postgres-migration-safety/SKILL.md) | Lock-safe migrations: concurrent indexes, `NOT VALID` constraints, backfills |
| [`laravel-api-resource-scaffold`](skills/laravel-api-resource-scaffold/SKILL.md) | Full CRUD API (migration to tests) from a short model description |
| [`laravel-queue-safety`](skills/laravel-queue-safety/SKILL.md) | Idempotent jobs, `afterCommit`, retries with backoff, `timeout` vs `retry_after`, safe payloads |
| [`laravel-http-client-resilience`](skills/laravel-http-client-resilience/SKILL.md) | Calls to other services: timeouts, safe retries, idempotency keys, correlation IDs, no secrets in logs, `Http::fake` tests |
| [`laravel-race-conditions`](skills/laravel-race-conditions/SKILL.md) | Overselling, double submits, duplicates: conditional updates, `lockForUpdate`, unique indexes, `Cache::lock`, and a test that really catches the race |

## Install

As a Claude Code plugin (recommended, Claude Code 2.1.275+):

```
/plugin install laravel-skills --marketplace Mu7ic/laravel-claude-skills
```

On older versions, add the marketplace first:

```
/plugin marketplace add Mu7ic/laravel-claude-skills
/plugin install laravel-skills@laravel-claude-skills
```

Update later with `/plugin update laravel-skills`. All eight skills together add about 450 tokens to each session; the full text of a skill is loaded only when it triggers.

Manual install, personal (all projects):

```bash
git clone https://github.com/Mu7ic/laravel-claude-skills.git
mkdir -p ~/.claude/skills
cp -r laravel-claude-skills/skills/* ~/.claude/skills/
```

Manual install, single project:

```bash
mkdir -p .claude/skills
cp -r laravel-claude-skills/skills/* .claude/skills/
```

Restart Claude Code. Skills trigger automatically from their descriptions.

## Try it

[`examples/demo-app`](examples/demo-app) is a small Laravel skeleton with N+1 queries, an unsafe payment job, a fragile HTTP client and race conditions planted on purpose. [`examples/README.md`](examples/README.md) lists the prompts to run and every issue the skills should find.

## Usage examples

- "Review this PR for Laravel best practices" -> `laravel-code-review`
- "Why is this page slow? Check for N+1" -> `laravel-n-plus-one-audit`
- "Write Pest tests for `POST /api/orders`" -> `pest-test-generator`
- "Is this migration safe on a 50M-row table?" -> `postgres-migration-safety`
- "Scaffold an API for an `Invoice` model with amount, status, due_date" -> `laravel-api-resource-scaffold`
- "Can this job charge a customer twice?" -> `laravel-queue-safety`
- "Review our client for the inventory service" -> `laravel-http-client-resilience`
- "We sold more tickets than we had, why?" -> `laravel-race-conditions`

## Validate

```bash
php tools/validate-skills.php
```

CI runs the same check on every PR.

## Contributing

PRs welcome. A new skill is one folder `skills/<kebab-name>/SKILL.md` with `name` (matching the folder) and `description` in the frontmatter. Keep the description specific: it decides when the skill is triggered. Run the validator before opening a PR.

Ideas wanted: Livewire, Filament, Octane, multi-tenancy, Laravel upgrade guides.

## License

MIT
