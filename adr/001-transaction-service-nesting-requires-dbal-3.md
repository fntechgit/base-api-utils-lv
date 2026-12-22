# ADR-001: Transaction Service Nesting — Keep the DBAL Nesting Counter, Require doctrine/dbal 3

- **Status:** Accepted
- **Date:** 2026-12-21
- **Component:** `src/Doctrine/DoctrineTransactionService.php`, `composer.json`, `.github/workflows/tests.yml`
- **ClickUp:** [Move the transaction service to base-api-utils-lv and use it in openstackid and summit-api](https://app.clickup.com/t/1k5eh57f812)
- **Supersedes for this library:** summit-api [ADR-003](https://github.com/OpenStackweb/summit-api/blob/main/adr/003-nested-transaction-rollback-safety.md), which still describes the history of the design

## Context

`DoctrineTransactionService` moves from summit-api and openstackid into this library, so both
services share one implementation. The two copies handle a `transaction()` call made inside
another one (a nested call) in three different ways:

- **summit-api main**, from [summit-api #533](https://github.com/OpenStackweb/summit-api/pull/533)
  (merged 2026-08-31, in production, documented in its ADR-003). The nested call opens a DBAL
  nesting level with `beginTransaction()` and closes it with `commit()`, or `rollBack()` on
  failure. Savepoints are never enabled.
- **openstackid main.** There is no nested path. On a failure, the service closes the connection
  and the entity manager and runs the inner closure again on a new connection, so the inner part
  can commit on its own while the outer transaction rolls back.
- **openstackid [#217](https://github.com/OpenStackweb/openstackid/pull/217)** (open, not
  approved). The nested call joins the open transaction without asking DBAL for a nesting level,
  and on failure it calls `Connection::setRollbackOnly()` itself.

The library needs one of the two nested designs. They behave the same on doctrine/dbal 3 and
differently on doctrine/dbal 4.

### What doctrine/dbal does with a nested rollback

- **doctrine/dbal 3** nests without savepoints by default. A nested `rollBack()` sends no SQL: it
  marks the connection rollback-only and decrements the nesting level. `commit()` at any level
  checks that flag first and throws `ConnectionException::commitFailedRollbackOnly()`. A nested
  failure that a caller catches can therefore never end in a commit.
- **doctrine/dbal 4** always nests with savepoints: `setNestTransactionsWithSavepoints(false)` throws.
  A nested `rollBack()` sends
  `ROLLBACK TO SAVEPOINT` and does **not** mark the connection rollback-only, so the outermost
  `commit()` succeeds and stores the rest of the unit of work. Doctrine's UnitOfWork is not
  savepoint-aware, so it can still hold entities whose rows the savepoint rollback discarded (the
  desync summit-api ADR-003 describes). `setRollbackOnly()` throws when no transaction is active.

### Evidence

`tests/Transactions/DoctrineTransactionServiceDatabaseTest.php` has 18 cases against a real
database, 4 of them MySQL only (row locks, lock wait timeouts, isolation level, visibility to
other clients). Results on MySQL 8.4:

| Nested design | doctrine/dbal 3.9.4, orm 3.3.3 | doctrine/dbal 4.6, orm 3.8 |
|---|---|---|
| summit-api #533 (nesting counter) | 18/18 | 17/18: `testNestedFailureSwallowedByTheCallerDoesNotCommitPartOfTheUnitOfWork` fails, the outermost commit stores `outer` and `outer after`, the rows written outside the failed nested call |
| join + `setRollbackOnly()`, the design of openstackid #217, in this library's service | 18/18 | 18/18 |

summit-api and openstackid run doctrine/dbal 3 (3.9.4 and 3.10.6), so on what runs today the two
designs give the same result: no partial commit.

## Decision

1. The library keeps the summit-api #533 nested path unchanged: `beginTransaction()`, `flush()`,
   `commit()`, and `rollBack()` on failure. Savepoints stay disabled. The 28 unit tests of
   summit-api are ported as they are.
2. `composer.json` requires `doctrine/dbal: ^3.0`, so the library cannot be installed with
   doctrine/dbal 4, where this nested path can commit part of a unit of work.
3. The tests workflow runs on doctrine/dbal 3 only: PHPUnit on Laravel 12 and 13, and the
   transaction tests on MySQL 8.4.
4. The class docblock and the README state that the guarantee relies on doctrine/dbal 3.

## Alternatives considered

- **Join the open transaction and call `setRollbackOnly()` on failure (openstackid #217).** It
  behaves the same on doctrine/dbal 3 and 4, and passes the 18 database cases on both. It was not
  chosen now because it is not approved and has never run in production, while the #533 path has
  run in summit-api since 2026-08-31. It also detects a caught failure later. With #533, the next
  nested `transaction()` call fails at its `commit()`, even when it has nothing to flush. With the
  join, the failure surfaces at the next flush that has changes, or at the outermost commit. Until
  then, code after the caught failure keeps running, side effects included. It remains the
  reference design for the doctrine/dbal 4 migration.
- **Enable savepoints for nested calls.** Rejected in summit-api ADR-003: a savepoint rollback
  desynchronizes the UnitOfWork from the database.
- **Keep the #533 path and allow doctrine/dbal 4.** Rejected: on doctrine/dbal 4 a nested failure
  that a caller catches commits the rest of the unit of work (the failing case above).

## Consequences

- **Positive:** summit-api keeps the exact nested behaviour it has in production. openstackid
  loses the retry of the inner closure on a new connection, its source of partial commits.
- **Positive:** a caught nested failure is detected at the next nested commit, close to where it
  happened.
- **Negative / accepted:** the library and both services stay on doctrine/dbal 3. Composer makes
  the limit explicit: installing doctrine/dbal 4 next to this library fails to resolve instead of
  allowing a partial commit in production.
- **Negative / accepted:** packages whose new majors require doctrine/dbal 4 stay on their
  current major. `carbonphp/carbon-doctrine-types` 3.x is one: both services run 2.1.1.

## Revisiting: migrating to doctrine/dbal 4

The migration has to change the nested path before it lifts the constraint:

- A nested failure must mark the transaction rollback-only on doctrine/dbal 4 too, without
  savepoints. The join + `setRollbackOnly()` design above does that and already passes the
  database cases on doctrine/dbal 4.6.
- `testNestedFailureSwallowedByTheCallerDoesNotCommitPartOfTheUnitOfWork` on MySQL is the gate.
  It fails on doctrine/dbal 4 with the current path and must pass before the constraint becomes
  `^3.0 || ^4.0`. Restore the doctrine/dbal 4 jobs in the tests workflow in the same change.
- In both services, `composer why-not doctrine/dbal 4.0.0 --locked` (main, 2026-12-21) lists two
  blockers: `carbonphp/carbon-doctrine-types` 2.1.1, which 3.x replaces, and
  `laravel-doctrine/migrations` 3.4.0, which 3.4.4 replaces. `laravel-doctrine/orm` 3.1.1 already
  accepts doctrine/dbal 4.
