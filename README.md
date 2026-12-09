# base-api-utils-lv

Shared API utilities for the FN Laravel + Doctrine services (summit-api, openstackid). It is the PHP
counterpart of `base-api-utils`: the query-string filters, ordering, pagination and small helpers
that each service used to carry as its own copy.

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

Classes keep the namespace they had inside the services (`utils\`, `libs\utils\`,
`models\exceptions\`, `Libs\ModelSerializers\`, `Libs\Utils\Doctrine\`), so existing `use`
statements keep working.
The classes that lived under the application namespace `App\` moved to `utils\`:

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

openstackid kept its own copies of some classes under other namespaces. They use the summit-api
namespace now:

| openstackid | Now |
|---|---|
| `App\libs\Utils\TextUtils` | `libs\utils\TextUtils` |
| `Utils\JsonUtils` | `libs\utils\JsonUtils` |
| `App\Http\Utils\HTMLCleaner` | `libs\utils\HTMLCleaner` |
| `App\libs\Utils\Doctrine\EscapingQuoteStrategy` | `Libs\Utils\Doctrine\EscapingQuoteStrategy` |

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
- Filter values are decoded with `rawurldecode`, so a literal `+` is kept (`john+doe@x.com`).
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

## Tests

```bash
composer install
vendor/bin/phpunit
```

The suite needs the `pdo_sqlite` extension: it runs the generated DQL against an in-memory SQLite
database. The Tests workflow runs it against Laravel 12 and 13 on every push to a branch and on
every pull request.

## Releases

Push a tag `vX.Y.Z` (or a pre-release such as `vX.Y.Z-beta.N`) that points to a commit on `main`.
The Release workflow runs the tests and publishes the GitHub release with the patch record of
`.github/RELEASE_NOTES_TEMPLATE.md` followed by the generated notes; a tag with a suffix is
published as a pre-release. Fill in the patch record by editing the release.
