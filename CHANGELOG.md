# Release Notes

## [Unreleased](https://github.com/medyat/laraql/commits/production/compare/0.6.2...HEAD)

## [0.6.2](https://github.com/medyat/laraql/commits/production/compare/0.6.1...0.6.2) - 2026-12-22

- Fixed: `is_empty` and `is_not_empty` on an `id` column check only `NULL`. They also compared the column with an empty text, which PostgreSQL rejects for a `uuid` column, so the whole request failed.

## [0.6.1](https://github.com/medyat/laraql/commits/production/compare/0.6.0...0.6.1) - 2026-12-01

- Added: `kind: aggregate` answers totals instead of rows: `sum` adds up columns a source marks `->summable()`, `group` keys them by columns marked `->groupable()`, with dates and datetimes bucketed by `day` or `month` in the request timezone. Filters, search, options, params and the source scope apply as in a rows query. A money column whose currency sits in another column is grouped by that currency, never added across currencies. New limit: `limits.groups` (500); more groups is a 422, never a cut list.

## [0.6.0](https://github.com/medyat/laraql/commits/production/compare/0.5.0...0.6.0) - 2026-11-30

- Added: `match` resolves a list of texts to rows through the columns a source declares in `matchColumns()`, in priority order, each with an optional normalizer. One query compares every text with every column; the result's `matches` gives each text the keys of the first column that matched it (more than one: ambiguous, none: `[]`). For import files that name a record by its id, code or name.

## [0.5.0](https://github.com/medyat/laraql/commits/production/compare/0.4.1...0.5.0) - 2026-11-24

Breaking: decimal values change type on the wire; clients must be updated with the server.

- Breaking: `Column::float` and the `float` type are renamed to `Column::decimal` and `decimal`.
- Breaking: `decimal` and `percentage` are answered as decimal strings like money, never as JSON numbers. Without a scale the database's own digits stay.
- Added: `->scale(n)` on `decimal` and `percentage` columns; filters on them take decimal strings too.

## [0.4.1](https://github.com/medyat/laraql/commits/production/compare/0.4.0...0.4.1) - 2026-11-23

- Added: `Source::prepare()` runs once per page with the page's models, before the decorators, so relations they read load in bulk instead of per row.

## [0.4.0](https://github.com/medyat/laraql/commits/production/compare/0.3.2...0.4.0) - 2026-11-16

Breaking: the page answer's key changes; clients must be updated with the server.

- Breaking: the page answers `page.has_more` instead of `page.hasMore`; every key the protocol defines is snake_case.
- Added: `Column::guard('price', fn (Context $c) => …)` names a visibility rule once, `->guardedBy('price')` applies it to a column. With `visibleWhen()` both must hold. An undefined name throws when the column is checked, so a typo fails in tests instead of leaking or hiding the column.

## [0.3.2](https://github.com/medyat/laraql/commits/production/compare/0.3.1...0.3.2) - 2026-11-05

- Fixed: a `search` over a source with a searchable expression column found nothing (SQLite) or answered a database error (PostgreSQL, MySQL) when a searchable column was not in `fields`, and so did `kind: count` with a search. The search runs on the outer query then, so the sub-query now selects every searchable column.
- Fixed: `contains`, `not_contains`, `starts_with`, `ends_with` and `search` lowercase the value in the database, like the column. PHP lowercased it before, and letters it lowercases differently never matched: `İSTANBUL` did not find `İSTANBUL`.
- Fixed: on numeric columns `eq` and `neq` take a number, and on `int` every comparison (`eq`, `neq`, `gt`, `gte`, `lt`, `lte`, `between`) takes an integer. `between [33.2, null]` on an int column or `eq "abc"` on money is a `422 invalid_query`; PostgreSQL answered it with a database error.

## [0.3.1](https://github.com/medyat/laraql/commits/production/compare/0.3.0...0.3.1) - 2026-11-05

Two fixes; the wire format does not change.

- Fixed: `contains`, `not_contains`, `starts_with`, `ends_with` and `search` lowercase the value in the database, like the column. PHP lowercased it before, and letters it lowercases differently never matched: `İSTANBUL` did not find `İSTANBUL`.
- Fixed: on numeric columns `eq` and `neq` take a number, and on `int` every comparison (`eq`, `neq`, `gt`, `gte`, `lt`, `lte`, `between`) takes an integer. `between [33.2, null]` on an int column or `eq "abc"` on money is a `422 invalid_query`; PostgreSQL answered it with a database error.

## [0.3.0](https://github.com/medyat/laraql/commits/production/compare/0.2.0...0.3.0) - 2026-11-04

`in` / `not_in` are allowed on `string`, `email`, `url`, `phone` and `int` columns. On `int` the values must be integers; a string is a `422 invalid_query` instead of a database error.

## [0.2.0](https://github.com/medyat/laraql/commits/production/compare/0.1.0...0.2.0) - 2026-11-02

Breaking: both changes alter the wire format; clients must be updated with the server.

- Money is answered as a decimal string with exactly the column's scale (`"300.50"`), the same on every database; exact database decimals are rounded half up as text, never through a float. `Column::money(…)->scale(n)` sets the scale (default 2). Money filter values (`gt`, `gte`, `lt`, `lte`, `between`) also accept decimal strings.
- Errors are RFC 9457 problem objects `{ type, title, status, detail, errors? }`. Per-query errors stay under `error` with HTTP 200; an unusable envelope answers the problem object itself as `application/problem+json`. `type` links to the error's heading in `docs/protocol.md`; `errors` replaces `details`, and `code` and `message` are gone. Titles are translatable under `laraql::messages.titles`.
- The schema no longer lists `401`: authentication answers come from the application.
- Repository renamed to `medyat/laraql`.

## [0.1.0](https://github.com/medyat/laraql/commits/production/compare/production...0.1.0) - 2026-11-02

Everything below ships as the first pre-release, `v0.1.0`.

### Protocol v1

- One JSON query language for lists: `source`, `fields`, `filters` (18 typed operators), `sort`, `page`, `search`, `kind: count`, plus the laraql extensions `include`, `options` and `params` (named, typed inputs that shape a join or a column, such as a balance date).
- Batch envelope `{ queries }` → `{ results }`; a failing query answers an `error` under its own key and never fails its siblings.
- `docs/protocol.md` is the contract, `schema/laraql-v1.schema.json` validates it, `fixtures/v1` holds 77 request/response pairs computed against a canonical dataset.
- Date presets and day ranges resolve in the request timezone (`X-Timezone` header); `"@me"` on user columns resolves to the authenticated user.

### Package

- Typed sources: `Column::{int,float,money,…,date,datetime,json}` with per-type operators, `searchable()`, `expression()`, `from()` through declared `joins()`, `describe()`.
- `Source` with relations (`include`), options (`Option::scope|load|decorate`), params (`params()`), scope and decorator hooks, policy-based authorization; integer and string/UUID keys. Hooks receive an `Input` (user, params, requested field ids).
- `Column::always()`: selected on every rows query (not returned unless requested) so decorators can read it whatever `fields` says.
- `Column::visibleWhen()`: per-user visibility evaluated per request; a hidden column is unknown to that user, absent from omitted `fields` and skipped by search. Unknown columns in `fields` and `sort` are skipped and listed in `ignored`; in `filters` they are 422. `Source::authorize()` takes the `Context`.
- `Source::defaultSort()`: the order used when a query (or an include) sends no `sort`; the key remains the tie-breaker.
- `Option::load()` takes the `with()` array form for constrained eager loads; the outer query ignores the model's own `$with`, so eager loads come only from load options.
- `Source::alwaysJoin()`: joins applied to every query (for conditions in `scope()`), never duplicated when a column uses the same key.
- Validator reporting every problem under its path (`filters.2.op`), with configurable limits (page size, filters, sort keys, `in` values, search tokens, include limit/depth, queries per request).
- Two-layer compiler: real columns are filtered and searched inside the sub-query, expression columns on the outer query; deterministic ordering with the primary key as tie-breaker; `hasMore` without a count query.
- Runs on SQLite, MySQL and PostgreSQL (CI replays every fixture on all three). Requires PHP 8.4 and Laravel 13.
