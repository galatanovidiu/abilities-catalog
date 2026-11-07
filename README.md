# Abilities Catalog

**Abilities Catalog gives WordPress agents two things that need each other at
scale: a large catalog of wp-admin abilities, and a search-based MCP server that
lets agents use that catalog without loading it all into context.**

The catalog registers 230+ WordPress core admin operations on the WordPress
Abilities API. Each ability has schemas, category metadata, server-side
capability checks, and risk annotations.

The search MCP server exposes those abilities to agents through one efficient
endpoint. An agent describes the task, gets a small ranked result set, reads the
exact schema for the selected ability, and executes it server-side. The agent
does not need to list hundreds or thousands of tools up front.

Those two parts are equally important in this plugin:

- The **catalog** defines what WordPress can do.
- The **search MCP server** makes that capability practical for agents when the
  catalog grows across core and plugins.

The MCP server is optional and off by default. The catalog still registers on
the Abilities API for any consumer that reads that API. For MCP clients,
however, the search server is the intended scalable surface.

## Quick start

Connect an MCP client to your site in four steps:

1. Install and activate Abilities Catalog.

   Use a release ZIP from the
   [Releases page](https://github.com/galatanovidiu/abilities-catalog/releases)
   and install it like any other WordPress plugin.

   If you are running from a git checkout, run `composer install` in the plugin
   directory first. Release ZIPs already include the required `vendor/` files.

   To use the optional MCP server, install and activate the
   [MCP Adapter](https://wordpress.org/plugins/mcp-adapter/) plugin, version
   0.7.0 or newer. It is a soft dependency: without it the catalog keeps
   working, and **Settings -> MCP Server** tells you to install it.

2. Enable the MCP server. Add this to `wp-config.php`:

   ```php
   define( 'ABILITIES_CATALOG_MCP_ENABLED', true );
   ```

   You can also use the toggle at **Settings -> MCP Server**.

3. Point your MCP client at:

   ```text
   https://your-site/wp-json/abilities-catalog/v1/mcp-search
   ```

   A client that supports OAuth opens the browser so you can log in and approve it (see [Connecting a client](#connecting-a-client)). Otherwise create an Application Password at **Users -> Profile -> Application Passwords** (WordPress requires HTTPS to create one) and authenticate with your WordPress username and that password.

Every ability starts disabled for MCP execution. Enable only the abilities an
agent needs at **Settings -> MCP Server**.

## Requirements

- WordPress 6.9 or later, with the Abilities API in core.
- PHP 7.4 or later.
- For the optional MCP server only: the
  [MCP Adapter](https://wordpress.org/plugins/mcp-adapter/) plugin, version
  0.7.0 or newer, installed and active.

## What the catalog registers

The core catalog includes 230+ abilities across 21 wp-admin areas:

`Comments`, `Connectors`, `Content`, `Cron`, `Dashboard`, `Fonts`, `Media`,
`Menus`, `Network`, `Plugins`, `Privacy`, `Search`, `Settings`, `SiteHealth`,
`Templates`, `Terms`, `Themes`, `Tools`, `Updates`, `Users`, `Widgets`.

Each ability is one PHP class under `includes/Abilities/Core/<Domain>/`.
`Registry` discovers those classes recursively and registers them with
`wp_register_ability()`.

Ability names use a `domain/verb-noun` shape, for example:

- `og-plugins/list-plugins`
- `og-comments/approve-comment`
- `og-content/create-post`

Each ability declares:

- an input schema and output schema;
- a category;
- a server-side `permission_callback`;
- risk annotations such as `readonly`, `destructive`, `idempotent`, and
  `dangerous`.

## Add-ons

Add-ons register their own abilities on the same Abilities API. When the search
MCP server is enabled, those abilities can appear through the same endpoint as
core abilities. The agent does not need a separate server per plugin.

Current add-ons:

- [abilities-catalog-woo](https://github.com/galatanovidiu/abilities-catalog-woo): WooCommerce store operations.
- [abilities-catalog-yoast-seo](https://github.com/galatanovidiu/abilities-catalog-yoast-seo): Yoast SEO.
- [abilities-catalog-cf7](https://github.com/galatanovidiu/abilities-catalog-cf7): Contact Form 7 forms.

These are separate plugins, not part of the core catalog.

See [Building an add-on](docs/building-add-ons.md) for the extension pattern.

## Why search-based MCP exists

The Abilities API gives WordPress a standard way to describe executable
capabilities. That creates a scale problem for MCP: a real site can have
hundreds of abilities from core, WooCommerce, SEO, forms, memberships, backups,
and custom business plugins.

Listing every ability as an MCP tool does not scale. It spends context before
the agent has done any work, and the cost grows with the total catalog size.

The search MCP server keeps the MCP surface small and fixed. Discovery becomes:

1. Get a compact overview of what the site can do.
2. Search for the task in plain words.
3. Describe one matching ability.
4. Execute that ability.

The result set is bounded. The catalog can grow without turning MCP discovery
into a tool dump.

## The search MCP server

The search server runs on the separately installed
[MCP Adapter](https://wordpress.org/plugins/mcp-adapter/) plugin (version 0.7.0
or newer) and registers this endpoint when enabled:

```text
/wp-json/abilities-catalog/v1/mcp-search
```

It exposes five tools:

- **`overview`** - returns a compact capability map: categories, labels,
  descriptions, ability counts, enabled counts, and a few examples per category.
- **`search-abilities`** - searches the live ability registry by plain-language
  task description. Results include ability name, label, description, category,
  compact input signature, safety annotations, and whether the ability is
  enabled for MCP execution.
- **`describe-ability`** - returns the full input/output schema and metadata for
  one exact ability name.
- **`execute-ability`** - runs one exact ability name with arguments under
  `input`. Any ability that is not annotated `readonly` needs the user's
  confirmation first; see [Per-call confirmation](#per-call-confirmation).
- **`knowledge`** - serves file-based OKF concept bundles: task recipes,
  authoring guidance, and live site facts for agents.

The search and curated servers also expose two native read-only resources and
one prompt under both supported exact MCP revisions:

- `abilities-catalog://capabilities` - the live bounded capability map;
- `abilities-catalog://knowledge` - live site facts plus the knowledge index;
- `find-wordpress-ability` - a discovery-first workflow for a supplied task.

The `knowledge` tool is experimental. It is this plugin's file-based bridge
until WordPress has an official `wp-knowledge` standard in core. It lets an
agent read task recipes and authoring guidance instead of guessing.

The usual agent loop is:

```text
overview -> search-abilities -> describe-ability -> execute-ability
```

Discovery shows disabled abilities so an agent can learn what exists. Execution
is refused until a site administrator enables the ability on **Settings -> MCP
Server**, and a write is refused again until the user confirms it.

## Other MCP surfaces

When the MCP server is enabled, this plugin has more than one MCP surface. They
serve different purposes.

### Search server

Endpoint:

```text
/wp-json/abilities-catalog/v1/mcp-search
```

This is the recommended server for agents. It is the scalable surface for large
catalogs and add-ons. It also exposes the shared capability/knowledge resources
and the `find-wordpress-ability` prompt.

### Curated domain server

Endpoint:

```text
/wp-json/abilities-catalog/v1/mcp
```

This older server exposes one tool per curated domain. Each domain tool supports
`list`, `describe`, and `execute`, alongside the same two shared resources and
workflow prompt.

It is useful and readable for the core catalog, but it depends on a maintained
domain taxonomy and becomes less attractive as arbitrary add-ons add hundreds or
thousands of abilities. Prefer the search server for new clients.

### Adapter default server

The MCP Adapter plugin also has its own default server. In this plugin, only
curated and owner-enabled abilities are marked public for that default surface.
That keeps the exposure gate intact, but it is still not the preferred large
catalog workflow.

Use the search server when an agent needs to work against the whole catalog
efficiently.

## Connecting a client

### OAuth

A client that supports OAuth for remote MCP servers, such as Claude, ChatGPT, Cursor or VS Code, needs only the endpoint URL. Add `https://your-site/wp-json/abilities-catalog/v1/mcp-search` with no credentials; the client opens the browser, you log in to WordPress, and you approve the app. The token acts as your WordPress user on the site's REST API, and you can revoke it from your profile.

OAuth turns on with the MCP server when the site uses HTTPS, permalinks are not Plain, and the site is at the root of its domain. See [docs/mcp-oauth.md](docs/mcp-oauth.md) for requirements, token lifetimes, endpoints and filters.

### Application Passwords

Most desktop MCP clients can connect through
[`@automattic/mcp-wordpress-remote`](https://www.npmjs.com/package/@automattic/mcp-wordpress-remote).

Example config:

```json
{
  "mcpServers": {
    "wordpress": {
      "command": "npx",
      "args": [ "-y", "@automattic/mcp-wordpress-remote@latest" ],
      "env": {
        "WP_API_URL": "https://your-site/wp-json/abilities-catalog/v1/mcp-search",
        "WP_API_USERNAME": "your-username",
        "WP_API_PASSWORD": "your application password"
      }
    }
  }
}
```

Clients that support remote MCP servers can call the endpoint directly using:

```text
Authorization: Basic <base64 of "username:application-password">
```

The endpoint runs as the authenticated WordPress user. WordPress capability
checks are therefore per-user, just like wp-admin.

## Safety

Safety has two layers:

- the ability's WordPress capability check;
- the MCP exposure gate.

### Capability checks

Capability is the hard guard. Every ability has a server-side
`permission_callback` that calls `current_user_can()`. This runs on every
execution, independent of any MCP client or UI.

### Risk annotations

Risk annotations classify abilities for consumers. They are metadata, not the
permission system.

- **Read**: no side effects. Declares `readonly: true`.
- **Write**: changes data without deleting it. Declares `readonly: false` and
  `destructive: false`.
- **Destructive**: deletes, trashes, or permanently removes data. Declares
  `destructive: true`.
- **Dangerous**: can install, update, or delete plugins and themes, run updates,
  write broad options, or trigger privacy exports. Declares `dangerous: true`
  and runs behind dedicated guards.

The Registry refuses ambiguous write abilities. A write ability must explicitly
set `annotations.destructive` to a boolean.

### MCP exposure gate

The MCP server is off by default. When it is enabled, every ability is still
disabled for MCP execution until an administrator enables it.

Discovery can show disabled abilities. Execution cannot run them.

Two checks run on every MCP execution:

1. The MCP exposure gate must allow that ability.
2. The authenticated WordPress user must pass the ability's capability check.

On the search server a third check follows them: see
[Per-call confirmation](#per-call-confirmation).

### Per-call confirmation

The exposure gate is the site owner's standing decision, and capability is the
hard guard. Neither says anything about the operation in front of you: an agent
holding an administrator's credentials can run every enabled write unobserved.

The search server's `execute-ability` therefore asks for consent per call. It
applies to any ability that is not annotated `readonly` — an ability carrying no
annotations at all is treated as a write. It never applies to reads. Consent is
checked last, so a call the exposure gate or the user's capabilities would have
refused never raises a question.

Which mechanism applies depends on what the client can do:

- **Form elicitation**, when the request is MCP `2026-07-28` and the client
  declared the `elicitation` capability. The first call returns an
  `input_required` result naming the ability, its risk flags, and its exact
  arguments. The client shows the form and retries the same call with the
  answer and the `requestState` it was given. The state is signed and bound to
  the acting user, the site, and a digest of those exact arguments, so a
  question rendered from one operation cannot be answered into another. It
  expires after ten minutes.
- **An asserted flag** for every other client, because MRTR does not exist
  before `2026-07-28`. The client re-sends the call with `user_confirmed: true`,
  the same contract the WordPress.com MCP surfaces use.

A client that can answer a form is always asked; the flag does not substitute
for the answer.

`describe-ability` reports `requires_confirmation`, so an agent can raise the
question with the user before its first attempt rather than after a refusal.

Neither mechanism proves that a human agreed: an `accept` answer is consent
*reported by the client*, and the flag is consent *asserted by the agent*. Every
satisfied gate fires an action naming which one it was, so a site can keep the
trail:

```php
add_action(
    'abilities_catalog_ability_confirmed',
    function ( $ability, $digest, $mechanism, $user_id ) {
        // $mechanism is 'elicitation' or 'asserted'.
    },
    10,
    4
);
```

The gate covers the search server only. The curated domain server and the
adapter's own default server execute the same abilities without it.

> [!WARNING]
> An MCP client acts as the authenticated WordPress user. If you enable write,
> destructive, or dangerous abilities, the client can make real changes. Back up
> the site before enabling high-risk abilities, and enable only what the agent
> needs. For example, enabling `og-plugins/install-plugin` lets an authenticated
> administrator install executable code through MCP.

## Dangerous ability guards

Dangerous abilities use additional support code under `includes/Support/`.
Examples include:

- filesystem checks;
- wp.org source validation for plugin and theme installs;
- option allow-lists;
- upgrader locks.

Core update execution and irreversible erase execution are deliberately
excluded.

## Where this is going

This plugin is a working bridge while WordPress core and plugins grow their own
official abilities.

As official abilities appear, duplicates in this catalog should be removed. The
catalog should make room for core and plugin-owned definitions instead of
competing with them.

The search server is also intended as a candidate for upstreaming into
`wordpress/mcp-adapter`, because bounded search is the practical discovery model
for large WordPress ability catalogs.

## Architecture

```text
abilities-catalog/
  abilities-catalog.php          # plugin header, PSR-4 autoloader, bootstrap
  includes/
    Registry.php                 # discovers, categorizes, and registers abilities
    Contracts/                   # ability and category-provider contracts
    Abilities/<Group>/<Domain>/  # one class per ability
    Support/                     # guards for dangerous abilities
    Mcp/                         # optional MCP servers and search index
      Admin/                     # settings page and exposure REST API
  assets/js/                     # no-build React settings app
  docs/                          # user-facing documentation
  tests/phpunit/                 # unit and integration tests
```

`GalatanOvidiu\AbilitiesCatalog\` maps to `includes/`.

## Development

Static checks run on the host. Fetch the pinned MCP Adapter plugin release once first: phpstan scans it for symbols, and the wp-env test environment mounts it.

```bash
npm run mcp-adapter:fetch
composer lint
composer phpstan
```

Tests run in Docker through `wp-env`:

```bash
npm run wp-env:test start
npm run test:php:setup
npm run test:php
```

The exact dual-revision Inspector and raw-wire suite is documented in
[`tests/e2e/README.md`](tests/e2e/README.md). It pins MCP Inspector 2.4.0 and
uses only read-only ability executions.

## Contributing

Abilities Catalog is an open source project. Bug reports, suggestions, and
questions are welcome on the
[GitHub issue tracker](https://github.com/galatanovidiu/abilities-catalog/issues).
Pull requests are welcome too.

## License

MIT. See [LICENSE](LICENSE).
