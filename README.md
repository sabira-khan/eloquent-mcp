# Eloquent MCP

[![Latest Version](https://img.shields.io/packagist/v/sabira-khan/eloquent-mcp.svg)](https://packagist.org/packages/sabira-khan/eloquent-mcp)
[![tests](https://github.com/sabira-khan/eloquent-mcp/actions/workflows/tests.yml/badge.svg)](https://github.com/sabira-khan/eloquent-mcp/actions/workflows/tests.yml)
[![Total Downloads](https://img.shields.io/packagist/dt/sabira-khan/eloquent-mcp.svg)](https://packagist.org/packages/sabira-khan/eloquent-mcp)
[![License](https://img.shields.io/packagist/l/sabira-khan/eloquent-mcp.svg)](LICENSE.md)

Let AI agents answer questions about your app's data through your own Eloquent models, scopes and casts. Read-only, deny by default, and safe enough to point at a read replica.

Eloquent MCP gives you four query tools you can use two ways: as tools in your own [Laravel AI SDK](https://laravel.com/docs/ai-sdk) agents, scoped to the current tenant, or as a [Model Context Protocol](https://modelcontextprotocol.io) server for Claude Code and other MCP clients, built on the official [`laravel/mcp`](https://github.com/laravel/mcp) package. Agents can then answer questions like "how many orders were refunded this week?" or "show me this customer's last five orders" against your real database, without raw SQL and without seeing data you have not exposed.

```bash
composer require sabira-khan/eloquent-mcp
php artisan eloquent-mcp:install
claude mcp add eloquent -- php artisan mcp:start eloquent
```

Or in a Laravel AI SDK agent:

```php
public function tools(): iterable
{
    return EloquentTools::for([
        Order::class => ['columns' => ['id', 'status', 'total', 'created_at'], 'tenant' => 'team_id', 'scopes' => ['paid']],
    ])->forTenant($this->user->current_team_id)->tools();
}
```

## How it compares

Laravel already has good MCP servers for coding agents. Eloquent MCP is for a different job: answering questions about your data with the same rules your app uses.

| | Eloquent MCP | [Laravel Boost](https://github.com/laravel/boost) | [laravel-agent-mcp](https://github.com/anilcancakir/laravel-agent-mcp) |
|---|---|---|---|
| Built for | Questions about your data ("revenue by status this month") | Coding agents writing code in your app | Coding agents reading schema, logs, queue, cache and routes |
| How data is read | Through the Eloquent models and columns you list | Read-only SQL on any table | SELECT-only SQL with redaction |
| `$hidden`, casts, soft deletes and global scopes | Applied on every read | Not applied (raw SQL) | Not applied (raw SQL) |
| Columns visible by default | Only the primary key | All | All, minus redacted ones |
| Writes stopped by | No write path, plus a read-only transaction | A read-only transaction | A read-only connection and a SELECT-only validator |

Use Boost or laravel-agent-mcp to help an agent write code. Use Eloquent MCP when the question is about your data.

## Why

Giving an agent database credentials means it can read every table and run any query. Eloquent MCP goes through your models instead:

| Safeguard | How it works |
|---|---|
| Opt in per model | Only models listed in the config are visible |
| Deny columns by default | A model without a `columns` list exposes only its primary key |
| Hidden stays hidden | `$hidden` attributes are never returned, filtered on or aggregated, even if you list them |
| Encrypted stays encrypted | Columns with an `encrypted` or `AsEncrypted*` cast are left out unless you list them |
| Scopes still apply | Queries start from `newQuery()`, so soft deletes and global scopes keep working. For tenancy use the [`tenant` option](#tenancy), which fails closed |
| Tenant scoped | A model with a `tenant` column only returns that tenant's rows, and returns an error instead of rows when no tenant is set |
| Your own definitions | Local scopes you list, such as `paid` or `active`, are available to the agent, so it uses your business rules instead of reinventing them |
| No raw SQL | Every query is built with the query builder, there is no write path, and all tools carry the MCP `readOnlyHint` |
| Database-enforced reads | Reads run in a transaction that is always rolled back, marked read-only on MySQL, MariaDB and PostgreSQL, with `query_only` on SQLite |
| Checked arguments | Arguments are validated against each tool's schema, and wrong types get a clear error |
| Bounded cost | Rows are capped, long strings are truncated, and `max_execution_ms` stops slow queries |
| One connection | Relations must read from the configured connection, so a replica or `SELECT`-only user cannot be bypassed |
| Exact decimals | Decimal aggregates come back as strings at the column's precision, never floats |
| Audit trail | Every call dispatches a `ToolCalled` event and can be logged to a channel |

## Installation

```bash
composer require sabira-khan/eloquent-mcp
php artisan eloquent-mcp:install
```

The install command finds the models in `app/Models` and writes `config/eloquent-mcp.php` with, for each model:

- its columns, leaving out `$hidden` attributes, encrypted casts, columns outside `$visible`, and names that look sensitive, such as `password`, `token`, `secret` or `api_key`;
- its relations to the other models it found;
- its local scopes.

It prints a table of what it exposed and what it left out. Review the file before you connect a client: it is a starting point, not a decision. Use `--path` and `--namespace` for models elsewhere, and `--force` to overwrite an existing config.

To write the config by hand instead, publish the empty one with `php artisan vendor:publish --tag=eloquent-mcp-config`.

Requires PHP 8.2+ and Laravel 12 or 13.

## Laravel AI SDK agents

Requires [`laravel/ai`](https://github.com/laravel/ai) 1.6 or later. `EloquentTools::for()` takes the same model options as the config file and returns tools that implement `Laravel\Ai\Contracts\Tool`, so you can return them from an agent's `tools()` method next to your own:

```php
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Ai\Promptable;
use SabiraKhan\EloquentMcp\EloquentTools;

class ShopAssistant implements Agent, HasTools
{
    use Promptable;

    public function __construct(private User $user) {}

    public function instructions(): string
    {
        return 'Answer questions about this team\'s orders and customers. Use the paid scope for revenue.';
    }

    public function tools(): iterable
    {
        return EloquentTools::for([
            Customer::class => ['columns' => ['id', 'name', 'created_at'], 'tenant' => 'team_id', 'relations' => ['orders']],
            Order::class => ['columns' => ['id', 'customer_id', 'status', 'total', 'created_at'], 'tenant' => 'team_id', 'scopes' => ['paid']],
        ], ['max_rows' => 25])->forTenant($this->user->current_team_id)->tools();
    }
}
```

```php
(new ShopAssistant($user))->prompt('Which customers spent the most this month?');
```

- The tools are named `list_models`, `describe_model`, `query_model` and `aggregate_model`.
- Each toolkit has its own models and settings (`max_rows`, `columns_default`, `max_execution_ms`, `connection`), so different agents can see different data. `EloquentTools::fromConfig()` uses the config file instead.
- The tenant comes from your code, never from the prompt, so the agent cannot ask for another tenant's rows.
- Results come back to the model as JSON, and errors as text starting with `Error:`, so the agent can correct its call.
- The `ToolCalled` audit event fires for these calls too, with the tenant.
- If you need the raw `laravel/mcp` tools, `->mcpTools()` returns them bound to the same models and tenant.

## Configuration

List the models to expose in `config/eloquent-mcp.php`:

```php
'models' => [
    App\Models\Customer::class => [
        'description' => 'People who have placed at least one order.',
        'columns' => ['id', 'name', 'country', 'created_at'],
        'relations' => ['orders'],
    ],
    App\Models\Order::class => [
        'description' => 'One row per checkout.',
        'columns' => ['id', 'customer_id', 'status', 'total', 'currency', 'created_at'],
        'relations' => ['customer', 'items'],
        'scopes' => [
            'paid' => 'Paid orders that were not refunded.',
            'placedBetween',
        ],
    ],
    App\Models\OrderItem::class => [
        'columns' => ['id', 'order_id', 'sku', 'quantity', 'price'],
    ],
],
```

| Option | Default | Purpose |
|---|---|---|
| `handle` | `eloquent` | Name used with `mcp:start` |
| `enabled` | `true` | Register the local server |
| `columns_default` | `deny` | `deny` exposes only the primary key of a model without a `columns` list. `allow` exposes every column that is not hidden or encrypted |
| `connection` | model default | Database connection to read from, e.g. a read replica. Relations must use the same connection |
| `max_rows` | `50` | Maximum rows or groups per request |
| `max_string_length` | `1000` | Longer strings are truncated |
| `max_execution_ms` | none | Time limit per query in milliseconds. MySQL uses `max_execution_time`, MariaDB `max_statement_time`, PostgreSQL `SET LOCAL statement_timeout`. SQLite has no limit |
| `log_channel` | none | Log channel that gets one line per tool call |

Per model, `columns` lists the readable columns, `relations` lists relations the agent may load, `scopes` lists query scopes the agent may use, `description` tells the agent what the model means, and `as` renames the model.

### Scopes

Your query scopes already say what "paid", "active" or "overdue" means in your app. List them and the agent uses your definition instead of guessing one with `where` filters:

```php
class Order extends Model
{
    public function scopePaid(Builder $query): void
    {
        $query->where('status', 'paid')->whereNull('refunded_at');
    }

    #[Scope]
    protected function placedBetween(Builder $query, string $from, string $to): void
    {
        $query->whereBetween('created_at', [$from, $to]);
    }
}
```

```json
{
  "model": "Order",
  "function": "sum",
  "column": "total",
  "scopes": [
    { "name": "paid" },
    { "name": "placedBetween", "arguments": ["2026-11-01", "2026-11-30"] }
  ]
}
```

Both `scopeName()` methods and the `#[Scope]` attribute work. Only the scopes you list are available, and `describe-model` shows each one with its arguments and your description. Arguments must be strings, numbers or booleans, and the agent gets a clear error when the count or type is wrong. Scopes run your code, so list only scopes that read.

Point `connection` at a database user that only has `SELECT` rights. See [Limits](#limits).

### Deleted rows

Soft-deleted rows are hidden, as they are in your app. To let the agent answer questions like "how many products were discontinued?", allow it per model:

```php
App\Models\Product::class => [
    'columns' => ['id', 'name', 'price', 'deleted_at'],
    'trashed' => true,
],
```

`query-model` and `aggregate-model` then accept `trashed: "with"` to include deleted rows or `trashed: "only"` to read only them. Without it, or on other models, deleted rows stay hidden. The model must use `SoftDeletes`.

### Tenancy

Add a `tenant` option with the tenant column to every model that belongs to a tenant:

```php
App\Models\Order::class => [
    'columns' => ['id', 'status', 'total'],
    'tenant' => 'team_id',
],
```

Every query on that model then gets `where team_id = <tenant>`. If no tenant is set, or it is an empty string, the tool returns an error and reads nothing. Models without a `tenant` option are not scoped, so leave out shared data the agent should not read.

In an agent, set the tenant with `EloquentTools::for(...)->forTenant($teamId)`. For the MCP server, set `ELOQUENT_MCP_TENANT` (or the `tenant` config key) to serve one tenant's data.

Do not rely on a global scope that reads the logged-in user for tenancy. Over stdio there is no logged-in user, and depending on how the scope is written it can read nothing or every tenant's rows. Relations loaded with `with` and filters with `has` follow foreign keys from the tenant's own rows, but they are not scoped by the `tenant` option themselves.

## Audit trail

Every tool call dispatches a `SabiraKhan\EloquentMcp\Events\ToolCalled` event with the tool name, model, arguments, number of rows or groups returned, duration in milliseconds, whether the call errored and the tenant. Row data is never included, but arguments can contain filter values such as an email address. Listen for the event to store calls wherever you keep audit records, or set `log_channel` to write one log line per call:

```php
'log_channel' => env('ELOQUENT_MCP_LOG_CHANNEL', 'daily'),
```

## Limits

Be clear about what this package does not do:

- **No policy checks.** Laravel policies and gates are not applied. In an agent, scope the tools with `forTenant()` and pass only the models that user may read. The MCP server runs over stdio, so it does not know which person is asking, and anyone who can start it can read everything you expose.
- **Read-only needs a `SELECT`-only database user.** The read-only transaction makes the database reject writes, but for a hard guarantee point `connection` at a database user that only has `SELECT` rights.
- **No row-level rules beyond scopes.** Global scopes apply, but there is no per-row authorization.
- **Arguments in the audit trail can contain personal data**, such as an email address used as a filter.
- **SQLite has no query time limit.**
- **Data is sent to the model provider.** Anything a tool returns goes to the AI client and its provider.

## Connecting a client

The server runs over stdio through Artisan:

```bash
php artisan mcp:start eloquent
```

Claude Code:

```bash
claude mcp add eloquent -- php artisan mcp:start eloquent
```

Any MCP client that supports stdio servers (Cursor, VS Code, Windsurf) can use the same command. To try it in the browser:

```bash
php artisan mcp:inspector eloquent
```

### Over HTTP, for n8n and other remote clients

Clients that cannot start a local process, such as [n8n](https://n8n.io), need the server on an HTTP route. The package does not add one for you, because a public route needs your own authentication. Register it in `routes/ai.php` behind a middleware, for example a bearer token:

```php
use App\Http\Middleware\EnsureMcpToken;
use Laravel\Mcp\Facades\Mcp;
use SabiraKhan\EloquentMcp\EloquentServer;

Mcp::web('/mcp/eloquent', EloquentServer::class)->middleware(EnsureMcpToken::class);
```

```php
class EnsureMcpToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = (string) config('services.eloquent_mcp.token');

        abort_if($token === '' || ! hash_equals($token, (string) $request->bearerToken()), 401);

        return $next($request);
    }
}
```

`examples/n8n/ask-the-shop.json` is an n8n workflow that uses it. An AI Agent node with Claude and the MCP Client Tool (HTTP Streamable, Bearer auth) answers questions posted to a webhook, and a second agent emails a summary of yesterday's orders every morning. Set `ELOQUENT_MCP_URL`, `SUMMARY_FROM_EMAIL` and `SUMMARY_TO_EMAIL` on the n8n instance, then add the Anthropic, bearer token, webhook header and SMTP credentials in n8n before you publish it.

Tested on n8n 3.5.6 against the [orm-mcp-bench](https://github.com/sabira-khan/orm-mcp-bench) sample shop: asked how many paid orders there were in November and their revenue, the agent used the `paid` scope and returned 192 orders and 38,671.237, the same as a direct SQL query.

## Tools

The tool schemas only include the arguments your models can use. `scopes` appears when a model lists scopes, `has`, `with_count` and `with` when a model lists relations, and `trashed` when a model allows deleted rows. Every call sends these schemas to the model, so a smaller config costs fewer tokens.

| Tool | What it does |
|---|---|
| `list-models` | Exposed models with their tables, readable columns and relations |
| `describe-model` | Column types, nullability, casts, relations and scopes of one model |
| `query-model` | Rows with `where` filters, scopes, filters on related rows, relation counts, sorting, a limit and optional relations |
| `aggregate-model` | `count`, `sum`, `avg`, `min` or `max` with filters, scopes and filters on related rows, optionally grouped by a column or by day, week, month or year |

Filters use `=`, `!=`, `>`, `>=`, `<`, `<=`, `like`, `in`, `not_in`, `is_null` and `not_null`:

```json
{
  "model": "Order",
  "where": [
    { "column": "status", "operator": "in", "values": ["paid", "shipped"] },
    { "column": "created_at", "operator": ">=", "value": "2026-11-01" }
  ],
  "order_by": "total",
  "direction": "desc",
  "limit": 10,
  "with": ["customer"]
}
```

### Filtering and counting by relation

`has` keeps rows by their related rows, like `whereHas`. "Customers with a paid order over 100":

```json
{
  "model": "Customer",
  "has": [
    {
      "relation": "orders",
      "where": [{ "column": "total", "operator": ">", "value": 100 }],
      "scopes": [{ "name": "paid" }]
    }
  ]
}
```

It means at least one by default. Set `operator` and `count` for other counts, such as `{ "relation": "orders", "operator": "<", "count": 1 }` for customers with no orders. `aggregate-model` takes the same `has`, so "how many customers have never ordered" is one call.

`with_count` adds a count of related rows to each row, like `withCount`, and you can sort by it. "Top 5 customers by paid orders":

```json
{
  "model": "Customer",
  "with_count": [{ "relation": "orders", "scopes": [{ "name": "paid" }] }],
  "order_by": "orders_count",
  "direction": "desc",
  "limit": 5
}
```

Only relations listed in the model's `relations` option, pointing at another exposed model, can be used. Filters and scopes inside them are checked against the related model's own readable columns and exposed scopes, and its global scopes such as soft deletes still apply.

### Grouping by period

To answer "revenue by month", group a date column by `day`, `week`, `month` or `year`:

```json
{
  "model": "Order",
  "function": "sum",
  "column": "total",
  "group_by": "created_at",
  "period": "month",
  "scopes": [{ "name": "paid" }]
}
```

```json
{ "groups": [{ "group": "2026-09", "value": "1250.500" }, { "group": "2026-10", "value": "1410.000" }] }
```

The most recent periods are returned, oldest first, up to `max_rows`, with `has_more` when there are older ones. Weeks are labelled with the Monday they start on. Periods are worked out in the database's time zone. This works on SQLite, MySQL, MariaDB and PostgreSQL.

## Testing

```bash
composer install
composer test
composer lint
```

## License

MIT
