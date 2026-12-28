# base-api-utils-lv

Shared API utilities for the FN Laravel + Doctrine services (summit-api, openstackid). It is the PHP
counterpart of `base-api-utils`: the query-string filters, ordering, pagination, model serializers,
transaction service and small helpers that each service used to carry as its own copy.

## Requirements

- PHP ^8.3
- Laravel 12 or 13 (`illuminate/support`, `illuminate/http`, `illuminate/validation`)
- `doctrine/orm` ^3.3
- `ezyang/htmlpurifier` ^4.17
- `monolog/monolog` ^3.0 (the one Laravel already installs)

## Installation

```bash
composer require fntechgit/base-api-utils-lv
```

While only pre-releases exist, ask for one explicitly: `composer require fntechgit/base-api-utils-lv:^1.0@beta`.

## Namespaces

Classes keep the namespace they had inside the services (`utils\`, `libs\utils\`, `services\utils\`,
`models\exceptions\`, `Libs\ModelSerializers\`, `Libs\Utils\Doctrine\`), so existing `use`
statements keep working. `libs\oauth2\IBaseResourceServerContext` is new (see Serializers).
The classes that lived under the application namespace `App\` moved to `utils\`, and
`SerializerUtils` to `Libs\ModelSerializers\`:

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

## Log redaction

A log line may say which token a request carried, never the token itself. `libs\utils\LogRedaction` is
the PHP counterpart of `base_api_utils.log_redaction` (Python): same fingerprint, so one token can be
followed across the services, and every shape that module finds. It also finds what the PHP services
write and that module does not look for: the `Cookie` headers, PHP's `Php-Auth-Pw` header, and a
credential named in a sentence by a name other than `token`.

Put the tap on the log channel in `config/logging.php`. Every record of the channel is then redacted,
whoever wrote the line (the application, Laravel's exception handler, a library):

```php
'stack' => [
    'driver'   => 'stack',
    'channels' => ['daily', 'stderr'],
    'tap'      => [\libs\utils\RedactingLogTap::class],
],
```

```
before  GET /api/v1/summits/all?access_token=tok-FAKE-ZqXwVuTsRqPoNmLkJiHgYzWv&page=2 {"headers":{"Authorization":"Bearer tok-FAKE-ZqXwVuTsRqPoNmLkJiHgYzWv","Accept":"application/json"},"status":200}
after   GET /api/v1/summits/all?access_token=[REDACTED]&page=2 {"headers":{"Authorization":"[REDACTED]","Accept":"application/json"},"status":200}
```

Where the code knows the value, say what is useful instead of leaving it to the tap:

```php
use libs\utils\LogRedaction;

Log::debug(sprintf('AccessTokenService::get token %s', LogRedaction::tokenFingerprint($token)));
// AccessTokenService::get token sha256:2e6a931d428f

Log::debug('AccessTokenService::get ' . LogRedaction::describeTokenInfo($token_info));
// AccessTokenService::get client_id=client-abc, application_type=WEB_APPLICATION, user_id=42, expires_in=3600, token=sha256:2e6a931d428f

Log::warning(LogRedaction::redactSecrets($ex->getMessage()));
// Client error: `POST https://idp.example.com/oauth2/token/introspection?token=[REDACTED] resulted in ...
```

- `tokenFingerprint($token)` is `sha256:` plus the first 12 hex characters of the token's SHA-256, `none`
  for a missing token. It cannot be turned back into the token.
- `describeTokenInfo($token_info)` keeps an allow-list (`client_id`, `application_type`, `user_id`,
  `expires_in`, `error_code`), the OAuth2 `error` code and the token's fingerprint. The user's name and
  email, the scopes and the IDP's `error_description` (OpenStackID writes the refused token into it) are
  left out, and so is any field added later.
- `redactSecrets($text)` replaces the credentials it can recognise: `name=value`, `name: value` and
  `"name": "value"` where the name holds `token`, `secret`, `password`, `passwd`, `api_key`, `private_key` or `auth-pw`
  (`Php-Auth-Pw`); the same inside an encoded URL (`access_token%3D...`); the `Authorization` header
  (Bearer, Basic, Digest); the `Cookie` and `Set-Cookie` headers, to the end of the line;
  `Bearer <token>` on its own; a long value after such a name in a sentence
  (`Access token <token> is expired!`, `client secret <secret>`); the password of a connection URL. A
  fingerprint is kept when it is the whole value. Text with no credential is unchanged.
- `RedactingLogProcessor` (what the tap installs; a Monolog processor, usable without Laravel) redacts
  the message, the context and the extra. A number, a bool and null are kept; an array keeps its shape;
  a value under a credential's name (`access_token`, `Authorization`, `client_secret`, `Cookie`) is
  replaced whole; an exception is replaced by a stand-in of the same class with every message of its
  chain redacted and the call arguments left out of its trace, or, when one of the chain is
  `JsonSerializable`, by an array that describes the chain. A record is read up to 10000 values: a
  larger one is cut there and says so. A record that cannot be redacted is never written as it was:
  the channel gets `log record withheld: redaction failed (<class>)`.
- A tap on a `stack` covers every channel of the stack. A channel the code asks for by name
  (`Log::channel('daily')`) is another logger and needs the tap of its own.

Limits:

- It finds the shapes above and nothing else. A credential that stands alone, with no name or header
  before it, is not found: log its fingerprint.
- A value that begins with `=` or `:` (`password==x`, `password: :x`) is not found, and neither is PHP's
  array notation (`'password' => 'x'`, as `var_export()` and `print_r()` write it): log an array in the
  context, where its values are redacted by name.
- The names of an array's entries are written as they are: only its values are redacted.
- The tap puts the processor on the logger. A processor attached to one handler of the channel runs
  after it, so what that processor adds to a record is not redacted.
- A stack trace that is already text is not rebuilt. `Log::error($exception)` reaches Monolog as a text
  (Laravel casts the exception), and with `zend.exception_ignore_args=Off` PHP writes the start of each
  call argument into it (`AccessTokenService->get('eyJ0eXAi...')`): keep it `On` in production
  (`php.ini-production` sets it), or pass the exception in the context
  (`Log::error('...', ['exception' => $ex])`), where its trace is written without arguments.
- The patterns need PCRE's JIT (`pcre.jit=1`, the default) for a single value of several hundred
  thousand characters. Without it PCRE gives up on such a value and the whole text is replaced by
  `[REDACTED] (redaction failed: ...)`.
- `declare_url_credentials` of the Python library (credentials a service declares in a path or in a
  query parameter of its own) is not ported.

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
database, and the transaction service against a SQLite file. The Tests workflow runs it on every push to
a branch and on every pull request, against Laravel 12 and Laravel 13.

The transaction service tests also run on MySQL, which adds the cases that only exist there (row locks,
lock wait timeouts, deadlocks, isolation levels, what other clients see). The deadlock tests start a
second PHP process, the other client of the deadlock. Point them at an empty database, as the workflow
does:

```bash
TX_TEST_MYSQL_HOST=127.0.0.1 TX_TEST_MYSQL_PORT=3306 TX_TEST_MYSQL_USER=root \
TX_TEST_MYSQL_PASSWORD=... TX_TEST_MYSQL_DATABASE=tx_service_test vendor/bin/phpunit tests/Transactions
```

## Releases

Push a tag `vX.Y.Z` (or a pre-release such as `vX.Y.Z-beta.N`) that points to a commit on `main`.
The Release workflow runs the tests and publishes the GitHub release with the patch record of
`.github/RELEASE_NOTES_TEMPLATE.md` followed by the generated notes; a tag with a suffix is
published as a pre-release. Fill in the patch record by editing the release.
