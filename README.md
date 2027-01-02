# base-api-utils-lv

Shared API utilities for the FN Laravel + Doctrine services (summit-api, openstackid). It is the PHP
counterpart of `base-api-utils`: the query-string filters, ordering, pagination, model serializers,
transaction service, base Doctrine repository and small helpers that each service used to carry as its
own copy.

## Requirements

- PHP ^8.3
- Laravel 12 or 13 (`illuminate/support`, `illuminate/http`, `illuminate/validation`)
- `doctrine/orm` ^3.3
- `ezyang/htmlpurifier` ^4.17

## Installation

```bash
composer require fntechgit/base-api-utils-lv
```

While only pre-releases exist, ask for one explicitly: `composer require fntechgit/base-api-utils-lv:^1.0@beta`.

## Namespaces

Classes keep the namespace they had inside the services (`utils\`, `libs\utils\`, `services\utils\`,
`models\exceptions\`, `models\utils\`, `Libs\ModelSerializers\`, `Libs\Utils\Doctrine\`), so existing
`use` statements keep working. `libs\oauth2\IBaseResourceServerContext` is new (see Serializers).
The classes that lived under the application namespace `App\` moved to `utils\`, `SerializerUtils` to
`Libs\ModelSerializers\` and `DoctrineRepository` to `Libs\Utils\Doctrine\`:

| Before | Now |
|---|---|
| `App\Http\Utils\Filters\FiltersParams` | `utils\FiltersParams` |
| `App\Http\Utils\Filters\IQueryApplyable` | `utils\IQueryApplyable` |
| `App\libs\Utils\PunnyCodeHelper` | `utils\PunnyCodeHelper` |
| `App\Http\Utils\Filters\DoctrineInFilterMapping` | `utils\DoctrineInFilterMapping` |
| `App\Http\Utils\Filters\DoctrineNotInFilterMapping` | `utils\DoctrineNotInFilterMapping` |
| `App\Http\Utils\Filters\SQL\SQLInFilterMapping` | `utils\SQLInFilterMapping` |
| `App\Http\Utils\Filters\SQL\SQLInstanceOfFilterMapping` | `utils\SQLInstanceOfFilterMapping` |
| `App\Http\Utils\Filters\SQL\SQLNotInFilterMapping` | `utils\SQLNotInFilterMapping` |
| `App\Http\Utils\PagingConstants` | `utils\PagingConstants` |
| `App\ModelSerializers\SerializerUtils` | `Libs\ModelSerializers\SerializerUtils` |
| `App\Repositories\DoctrineRepository` | `Libs\Utils\Doctrine\DoctrineRepository` |

openstackid kept its own copies of some classes under other namespaces. They use the summit-api
namespace now:

| openstackid | Now |
|---|---|
| `App\libs\Utils\TextUtils` | `libs\utils\TextUtils` |
| `Utils\JsonUtils` | `libs\utils\JsonUtils` |
| `App\Http\Utils\HTMLCleaner` | `libs\utils\HTMLCleaner` |
| `App\libs\Utils\Doctrine\EscapingQuoteStrategy` | `Libs\Utils\Doctrine\EscapingQuoteStrategy` |
| `Utils\Db\ITransactionService` | `libs\utils\ITransactionService` |
| `App\Services\Utils\DoctrineTransactionService` | `services\utils\DoctrineTransactionService` |

## Filters

`utils\FilterParser` turns the `filter` query parameter into a `utils\Filter`, which is applied to a
Doctrine `QueryBuilder` (`apply2Query`) or rendered as raw SQL (`toRawSQL`).

```php
$filter = FilterParser::parse(FiltersParams::getFilterParam(), [
    'email'   => ['==', '=@'],
    'created' => ['>=', '<=', '[]'],
]);

$filter->apply2Query($query, [
    'email'   => Filter::buildEmailField('e.email'),
    'created' => Filter::buildDateTimeEpochField('e.created'),
]);
```

- Parse and validation errors are `models\exceptions\ValidationException`
  (`utils\FilterParserException` extends it).
- A field without a mapping does not restrict the result. Comma-separated conditions form an OR
  group (`first_name==John,last_name==Roe`); if any field of the group has no mapping, the whole
  group is skipped rather than narrowed to the fields that have one. This holds for `apply2Query`
  and `toRawSQL`.
- Filter values are decoded with `rawurldecode`, so a literal `+` is kept (`john+doe@x.com`).
- A filter or a decoded value that is not valid UTF-8 is rejected with `utils\FilterParserException`
  before any query runs, and so is a value with characters outside the BMP (emoji). The second
  rule is there because the consuming applications filter on `utf8mb3` and `latin1` columns; it
  can go once those columns are `utf8mb4`.
- A filter element is joined to the others with AND. Wrapping it in `and(...)` or `or(...)` sets
  that operator (`or(first_name==John)`). The wrapper has to span the whole element: with anything
  before or after it, a space included, the element is read as a plain condition, so `or(a==1) `
  fails as a filter by the field `or(a`.
- `to_boolean()` is defined only when the application has not defined it.

## Filter mappings

Mapping classes for the fields that need more than a column name:

| Class | Use |
|---|---|
| `DoctrineFilterMapping` | custom DQL condition with `:operator` / `:value` |
| `DoctrineJoinFilterMapping`, `DoctrineLeftJoinFilterMapping` | condition on a joined association |
| `DoctrineCollectionFieldsFilterMapping` | conditions on the fields of a joined collection |
| `DoctrineSwitchFilterMapping` + `DoctrineCaseFilterMapping` | a fixed condition per filter value |
| `DoctrineInFilterMapping`, `DoctrineNotInFilterMapping` | `IN` / `NOT IN` |
| `DoctrineHavingFilterMapping` | `GROUP BY` + `HAVING` |
| `DoctrineInstanceOfFilterMapping` | `INSTANCE OF` |
| `SQLInFilterMapping`, `SQLNotInFilterMapping`, `SQLInstanceOfFilterMapping` | raw SQL variants |
| `SQLRawFilterMapping` | raw SQL condition with `:operator` / `:value` (required), the value bound as a parameter |
| `SQLSwitchFilterMapping` | raw SQL, a fixed condition per filter value (`SQLSwitchFilterMapping::NoRestriction` for none) |

## Ordering

```php
$order = OrderParser::parse('+last_name,-id', ['last_name', 'id']);
$order->apply2Query($query, ['last_name' => 'e.last_name', 'id' => 'e.id']);
```

- A field that is not allowed raises `utils\OrderParserException` (a `ValidationException`).
- Mappings with `CASE WHEN`, `COALESCE` or `COUNT(` are ordered through a hidden select.

## Pagination

`utils\PagingInfo` (page, page size, offset), `utils\PagingResponse` (a page of results),
`libs\utils\PaginationValidationRules` and `utils\PagingConstants`.

`PagingResponse::toArray()` serializes the items that implement
`Libs\ModelSerializers\IModelSerializable` through the serializer registry of the application.
The application provides both pieces:

```php
// the entity interface of the application extends the marker
interface IEntity extends \Libs\ModelSerializers\IModelSerializable { /* ... */ }

// its registry implements ISerializerRegistry and is bound in a service provider
$this->app->singleton(ISerializerRegistry::class, fn() => SerializerRegistry::getInstance());
```

## Transactions

`services\utils\DoctrineTransactionService` implements `libs\utils\ITransactionService`: it runs a
closure in a Doctrine transaction and returns what the closure returns. The application binds it with
its Doctrine registry (laravel-doctrine registers it as `ManagerRegistry::class`) and the name of its
entity manager:

```php
$this->app->singleton(ITransactionService::class, fn($app) => new DoctrineTransactionService(
    $app->make(\Doctrine\Persistence\ManagerRegistry::class),
    'model' // the entity manager name of the application
));
```

- The outermost call begins the transaction (`READ_COMMITTED` unless another
  `TransactionIsolationLevel` is passed), flushes and commits. A call made inside it opens a doctrine/dbal
  nesting level, flushes and commits that level, which issues no SQL: only the outermost call commits or
  rolls back the whole unit of work.
- A failure inside a nested call rolls back its level, which marks the connection rollback-only, and is
  rethrown. A caller that catches it cannot commit the rest: the next call that ends, nested or outermost,
  fails before it flushes and nothing is stored.
- That guarantee relies on doctrine/dbal 3, which nests without savepoints by default, so the library
  requires doctrine/dbal 3. Savepoints are never enabled, and the application must not enable them on the
  connection (`setNestTransactionsWithSavepoints(true)`): with savepoints a nested rollback does not mark
  the connection rollback-only. doctrine/dbal 4 always nests with savepoints, so there a caller that
  catches the failure could commit the rest.
- A connection error (`RetryableException`, a lost connection, MySQL 2006 or 2002) before the COMMIT
  rolls back, reconnects and runs the closure again, up to `DoctrineTransactionService::MaxRetries`
  times. A COMMIT that fails after it was sent is not retried: it raises
  `services\utils\AmbiguousCommitException`, with the driver exception as the previous one, because the
  transaction may be durable.
- So the closure can run more than once, and each retry runs it on a new entity manager. Load the
  entities it changes inside the closure (by id). An entity loaded outside it, and captured with `use`,
  belongs to the entity manager the retry discarded: the second run changes an object the new one does
  not know, the flush writes nothing and the call returns with no error. Effects that cannot run twice
  (a mail, a queued job, a call to another service) go in `afterCommit()`.
- The same happens when the closure catches the lost connection and goes on. doctrine/dbal closes a lost
  connection and resets its nesting level, so the connection reports no transaction in the middle of one.
  The service does not flush then (the ORM would commit the pending changes alone, on the new
  connection): it runs the closure again as a whole, and a `transaction()` call made in that state is
  refused. Once the retries are used up it raises `services\utils\TransactionLostException`. Any other
  exception the closure throws after catching the lost connection is not retried: it reaches the caller
  and nothing is stored. A closure whose own `flush()` is what fails on the lost connection, and that
  catches it, is retried as a whole too. A closure that writes straight on the connection
  after catching the failure is not covered: those writes are stored at once, outside the transaction,
  and the retry runs them again. A `flush()` it calls after catching the failure stores nothing: it is
  stopped and the unit of work is retried.
- An `onFlush` listener that catches a lost connection and goes on (one that queries and catches every
  exception) does not break the unit of work: the service registers a listener of its own after it
  (after those registered before the call; one registered inside the closure is not covered), which
  stops the flush, and the whole unit of work is retried. Not covered: a listener that runs later in the
  flush (`postPersist`, `preUpdate`) and catches the lost connection. The ORM goes on writing on the new
  connection, with no transaction: what it writes after the loss is stored alone, and the caller gets a
  `Doctrine\ORM\OptimisticLockException` ("Commit failed"), which is not retried. A
  listener that queries must let a connection failure propagate. A `postFlush` listener that catches the
  lost connection makes the call fail with `Doctrine\DBAL\ConnectionException`; nothing is stored and it
  is not retried.
- A deadlock that the closure catches is retried as a whole too, on PDO MySQL. MySQL rolls back the whole
  transaction on a deadlock (error 1213) while doctrine/dbal still counts it as open, so a flush would
  store its rows at once, outside any transaction. Right before each flush the service sends `DO 0` and
  asks PDO whether the transaction is still there (PDO learns it from the answer to a statement). When it
  is gone the call does not flush: a nested call raises `TransactionLostException`, and the outermost call
  runs the closure again as a whole. When the caller of a nested call is the one that caught the deadlock,
  the connection is rollback-only: nothing is flushed, and the failure reaches the caller without a retry.
  The listener of the service asks again inside every flush, after the `onFlush` listeners registered
  before the call. So one of them that catches a deadlock is retried as a whole too, and a `flush()` the
  closure calls after catching the deadlock stores nothing.
  The check costs two `DO 0` round trips per `transaction()` call, nested calls included (one before its
  flush, one inside it), and one for each `flush()` the closure calls. Other drivers are not asked.
- Two cases stay open. A statement the closure sends straight on the connection after catching the
  deadlock is stored at once and the retry runs it again, as after a lost connection. And a lock wait
  timeout (error 1205) that the closure catches is not detected: MySQL rolls back that statement alone
  and keeps the transaction open, so the rest of the unit of work is flushed and committed, with no
  error.
- Do not run a statement that MySQL commits implicitly inside the closure (a DDL statement, or `TRUNCATE`
  even on a temporary table; `CREATE TEMPORARY TABLE` does not commit). The service cannot tell it from a
  deadlock rollback: it runs the closure again, up to `MaxRetries` times, and stores what was written
  before that statement once per attempt. Use `DELETE FROM` to empty a temporary table.
- After a failure the entity manager is cleared, and it is replaced in the registry when it was closed
  or its connection broke.
- `afterCommit($closure)` runs the closure once the outermost transaction committed (at once when there
  is no transaction). A rollback, or a retry, drops it, also when a listener registered it while the
  outermost call was flushing. A closure that throws is logged and does not fail the
  transaction, which is already committed.
- The service tracks only the transactions it runs. A transaction opened directly on the connection is
  not tracked: `afterCommit()` closures registered inside one are not tied to its commit or rollback.

## Repositories

`Libs\Utils\Doctrine\DoctrineRepository` is the base class of the Doctrine repositories. It implements
`models\utils\IBaseRepository`, which the repository interfaces of the application extend. A
repository names its entity manager and gives the entity, the mappings and the joins of its paginated
queries:

```php
class DoctrineMemberRepository extends DoctrineRepository implements IMemberRepository
{
    protected $manager_name = 'model'; // the entity manager name of the application

    protected function getBaseEntity() { return Member::class; }

    protected function getFilterMappings() { return ['email' => 'e.email', 'company' => 'c.name']; }

    protected function getOrderMappings() { return ['id' => 'e.id']; }

    protected function applyExtraFilters(QueryBuilder $query) { return $query; }

    protected function applyExtraJoins(QueryBuilder $query, ?Filter $filter = null, ?Order $order = null)
    {
        return $query->leftJoin('e.company', 'c');
    }
}
```

- Every method reads the entity manager from the Doctrine registry when it is called (laravel-doctrine
  binds the registry as `Doctrine\Persistence\ManagerRegistry`), never the one the repository was
  built with. The repositories are container singletons, and the registry replaces an entity manager
  that is closed or broken (a failed flush, a transaction the transaction service retries, a queue worker
  that reopens a closed manager): a repository built before keeps working on the new one.
  `Doctrine\ORM\EntityRepository` keeps the manager it was built with, so the class overrides each of its
  methods that reads it (`find`, `findBy`, `findOneBy`, `count`, `matching`, `createQueryBuilder`,
  `createResultSetMappingBuilder`). `findAll()` and the magic finders (`findByEmail()`) go through them.
- `getAllByPage()` and the other paginated queries (`getParametrizedAllByPage()`, `getAllIdsByPage()`,
  `getParametrizedAllIdsByPage()`) apply the extra joins, the extra selects, the filter, the extra
  filters and the order, in that order. `getAllByPage()` and `getParametrizedAllByPage()` page root
  entities through Doctrine's `Paginator` (`$fetchJoinCollection` is true), so an entity that a joined
  collection matches twice is counted and listed once. `getAllIdsByPage()` selects `DISTINCT e.id` for
  the same reason, and orders by `e.id` when no order is given, so the pages of a filtered list are
  stable. `getParametrizedAllIdsByPage()` runs the query of the caller as it is: that query must select
  distinct ids. `getFastCount()` counts `DISTINCT e.id` without loading the entities.
  `getAllAbstractByPage()` pages a query of the caller with only the mappings it is given.
- On a server whose SQL mode includes `ONLY_FULL_GROUP_BY` (the MySQL 8 default), `getAllIdsByPage()`
  fails with error 3065 when it is ordered by a field other than `e.id`: MySQL rejects an `ORDER BY` on a
  column that a `SELECT DISTINCT` does not select. There, order the ids by `e.id`. The FN databases run
  without that mode.
- `applyExtraJoins()` receives the filter and the order, so a repository can join only what they need.
  openstackid's copy received only the query builder: its implementations take the two arguments now.
- `getByIdRefreshed()` reloads an entity that was already managed. `getByIdExclusiveLock()` reads it with
  `SELECT ... FOR UPDATE`, and must run inside a transaction. The locked read reloads an entity that was
  already managed, so the method takes only the id: summit-api's copy had a `$refresh` argument that
  changed nothing, and its callers drop it. The `SELECT` also locks the rows Doctrine joins to load the
  entity (an eager association, the inverse side of a one-to-one), and an entity that was already managed
  is returned even when its row is gone: a repository that needs only its own row locked, or null for a
  missing row, overrides the method with a query.
- `clear()` detaches every entity of the entity manager, not only those of the repository: doctrine/orm 3
  removed the clear of a single entity class.
- The entity interface of the application (`models\utils\IEntity`) stays in the application; the
  library only mentions it in comments.

## Utils

- `libs\utils\TextUtils::trim()` also removes the Unicode separators and control characters (no-break
  space, zero-width space) at both ends of a valid UTF-8 string, which PHP's `trim()` keeps.
  `isUnicode()` tells whether a string is valid UTF-8 with a non-ASCII character.
- `libs\utils\JsonUtils` converts values for JSON responses (`toJsonInt`, `toJsonFloat`, `toJsonMoney`,
  `toObfuscatedEmail`, ...). `encodeUrl()` percent-encodes only what cannot appear in a URL (spaces,
  non-ASCII, quotes, a `%` that does not start an escape) and keeps existing `%XX` escapes, the query
  string and the fragment, so `mi foto.jpg` becomes `mi%20foto.jpg` and an encoded URL is unchanged.
- `libs\utils\HTMLCleaner::cleanData($data, $fields)` runs HTML Purifier on the listed fields: scripts
  and event handlers are removed, `text-align` is the only CSS property kept, and links get
  `target="_blank" rel="noreferrer noopener"`.
- `Libs\Utils\Doctrine\EscapingQuoteStrategy` is a Doctrine quote strategy that quotes the table,
  column, join column and join table names that are reserved keywords of the database platform
  (`'quote_strategy' => EscapingQuoteStrategy::class` in `config/doctrine.php`).

## Serializers

`Libs\ModelSerializers\AbstractSerializer` turns an entity into an array from static mappings
`'Getter' => 'field:type'`. A serializer also gets the mappings, allowed fields, allowed relations
and expand mappings of its parent serializers.

```php
class SpeakerSerializer extends AbstractSerializer
{
    protected static $array_mappings = [
        'Id'        => 'id:json_int',
        'FirstName' => 'first_name:json_string',
        'CompanyId' => 'company_id:json_int',
    ];

    protected static $expand_mappings = [
        'company' => [
            'type'               => One2ManyExpandSerializer::class,
            'original_attribute' => 'company_id',
            'getter'             => 'getCompany',
            'has'                => 'hasCompany',
        ],
    ];
}
```

- Each attribute is read with `get<Attribute>()`, `is<Attribute>()` or a getter served by `__call`.
  A getter that throws, or an attribute with no getter, logs a warning and hands `null` to the
  attribute's type, which decides the empty value (`json_boolean` gives `false`, `json_float` and
  `json_money` give `0.0`, `json_color` the default color, `json_null_email` `blank@blank.com`).
- The types go through `libs\utils\JsonUtils`: `json_int`, `json_float`, `json_money[:precision]`,
  `json_boolean`, `json_string`, `json_string_array`, `json_url`, `json_color`,
  `json_obfuscated_email`, `json_null_email` and `datetime_epoch`.
- `fields` keeps only the listed first-level fields. `expand` runs the expand mappings:
  `One2ManyExpandSerializer` for one related entity, `Many2OneExpandSerializer` for a collection (an
  array, a Doctrine or Laravel collection, or any `Traversable`). The nested `expand`, `fields` and
  `relations` reach the related serializer without their prefix (`company.name` becomes `name`).
- `Libs\ModelSerializers\SerializerUtils` reads the `expand`, `fields` and `relations` query
  parameters of the current request.

The application provides two pieces:

- Its serializer registry, bound to `ISerializerRegistry` (see Pagination). The expand serializers
  resolve it from the container.
- Its resource server context. Serializers receive it in the constructor, typed as
  `libs\oauth2\IBaseResourceServerContext`, which the context interface of the application extends:

```php
interface IResourceServerContext extends \libs\oauth2\IBaseResourceServerContext { /* ... */ }
```

## Tests

```bash
composer install
vendor/bin/phpunit
```

The suite needs the `pdo_sqlite` extension: it runs the generated DQL against an in-memory SQLite
database, and the transaction service and the repositories against a SQLite file. The Tests workflow runs it on every push to
a branch and on every pull request, against Laravel 12 and Laravel 13.

The transaction service tests also run on MySQL, which adds the cases that only exist there (row locks,
lock wait timeouts, deadlocks, isolation levels, what other clients see). The deadlock tests start a
second PHP process, the other client of the deadlock. The repository tests run there too, for the SQL
of their paginated queries. Point them at an empty database, as the workflow does:

```bash
TX_TEST_MYSQL_HOST=127.0.0.1 TX_TEST_MYSQL_PORT=3306 TX_TEST_MYSQL_USER=root \
TX_TEST_MYSQL_PASSWORD=... TX_TEST_MYSQL_DATABASE=tx_service_test \
vendor/bin/phpunit tests/Transactions tests/Repositories
```

## Releases

Push a tag `vX.Y.Z` (or a pre-release such as `vX.Y.Z-beta.N`) that points to a commit on `main`.
The Release workflow runs the tests and publishes the GitHub release with the patch record of
`.github/RELEASE_NOTES_TEMPLATE.md` followed by the generated notes; a tag with a suffix is
published as a pre-release. Fill in the patch record by editing the release.
