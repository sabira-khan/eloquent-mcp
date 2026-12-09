# Changelog

## 0.5.0 - 2026-12-09

- Models can allow soft-deleted rows with `'trashed' => true`. `query-model` and `aggregate-model` then take `trashed: "with"` or `"only"`, and `describe-model` says so. Deleted rows stay hidden by default and on other models.
- Smaller tool schemas: `scopes`, `has`, `with_count`, `with` and `trashed` are only listed when an exposed model can use them, and filters nested inside `has` and `with_count` no longer repeat their descriptions. The schemas are sent with every model request, so this cuts tokens on each call.

## 0.4.0 - 2026-12-09

- The four tools can be used in Laravel AI SDK agents. `EloquentTools::for($models, $settings)->tools()` returns `Laravel\Ai\Contracts\Tool` instances with their own models and settings, separate from the config file. `->mcpTools()` returns the `laravel/mcp` tools bound the same way. Requires `laravel/ai` 1.6 or later, which is optional.
- Models take a `tenant` option with the tenant column. Queries on them only read that tenant's rows, and return an error without reading anything when no tenant is set. Set the tenant with `forTenant()` in agents, or `ELOQUENT_MCP_TENANT` for the MCP server.
- The `ToolCalled` event includes the tenant.
- The README no longer says global scopes are a safe way to scope tenants. Over stdio there is no logged-in user.

## 0.3.0 - 2026-12-02

- `query-model` and `aggregate-model` take a `has` argument to keep rows by their related rows, like `whereHas`, with optional filters, scopes and a count, so the agent can answer "customers with an order over 100" or "customers with no orders". `query-model` also takes `with_count` to add a `<relation>_count` to each row, which `order_by` can sort by.
- Morph-to relations are refused, and the install command no longer adds them. Their rows were read with the parent model's column list instead of their own.
- `aggregate-model` takes a `period` (`day`, `week`, `month` or `year`) to group a date column by calendar period, so the agent can answer "revenue by month". The most recent periods come back oldest first, and weeks are labelled with their Monday. Works on SQLite, MySQL, MariaDB and PostgreSQL.
- Number arguments sent as numeric strings, such as `"limit": "10"`, are accepted instead of rejected. Models sometimes send them that way.

## 0.2.0 - 2026-12-02

- `php artisan eloquent-mcp:install` finds your models and writes `config/eloquent-mcp.php` with their safe columns, relations and scopes, leaving out hidden, encrypted and sensitive-looking columns.
- Models can expose their local query scopes with a `scopes` option. `query-model` and `aggregate-model` accept a `scopes` argument, and `describe-model` lists each scope with its arguments. Both `scopeName()` methods and the `#[Scope]` attribute are supported.
- Queries are now built inside the read-only transaction, so anything a scope runs while building is covered too.

## 0.1.0 - 2026-11-30

First release.

- Four read-only tools: `list-models`, `describe-model`, `query-model` and `aggregate-model`.
- Only listed models are exposed, and columns are denied until listed (`columns_default`).
- `$hidden` attributes and encrypted casts are never returned.
- Reads run in a read-only transaction that is always rolled back, with an optional per-query time limit (`max_execution_ms`).
- Relations must read from the configured connection.
- Arguments are validated against each tool's schema.
- Decimal aggregates are returned as strings at the column's precision.
- A `ToolCalled` event after every call, with optional logging (`log_channel`).
- Tested on PHP 8.2 to 8.4 and Laravel 12 and 13, plus MySQL 8.4 and PostgreSQL 17.
