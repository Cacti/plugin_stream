# AI Coding Agent Instructions

## Priority Guidelines

When generating code for this repository:

1. **Version Compatibility**: This is a Cacti plugin (`stream`, version 1.0) targeting Cacti `>=1.3` (develop branch only — this plugin does **not** target the 1.2.x stable line)
2. **Context Files**: Prioritize patterns and standards defined in this file (`AGENTS.md`)
3. **Codebase Patterns**: When context files don't provide specific guidance, scan the codebase for established patterns
4. **Architectural Consistency**: Maintain plugin-based architecture extending Cacti core
5. **Code Quality**: Prioritize security, maintainability, and compatibility in all generated code

## Technology Stack

### Core Technologies
- **PHP**: Compatible with the PHP versions of Cacti 1.2.32 and later, including develop
- **Platform**: Cacti Plugin Architecture ("Data Streams" - Telegraf, collectd, StatsD, IoT and Cisco telemetry over HTTPS, MQTT, AMQP and UDP)
- **Database**: MySQL/MariaDB
- **Dependency Management**: No plugin-local Composer. The MQTT client comes from Cacti's own Composer dependencies (`include/vendor`); the optional php-amqplib is installed into Cacti, as the README describes

### Key Dependencies
- Cacti core framework (`api_plugin_*`, `db_*`, Cacti's Graph/Data Template engines)
- `service/` process-management assets for stream receivers
- `examples/` sample stream payloads/configs

## Project Structure

```
stream/                                        # Repository root (install to plugins/stream/ in Cacti)
├── catalogue/                                 # Data source catalogue per provider (JSON)
├── contrib/                                   # Catalogue and template builders, research notes
├── docs/                                      # User documentation linked from README.md; screenshots in docs/images/
├── examples/                                  # Sample stream provider payloads/configs
├── gnmi/                                      # gNMI Gateway: Go service, Dockerfile, docker-compose.yml,
│                                              # .env.example and README.md; deployed on edge networks, it
│                                              # registers with stream.php (?gnmi=<op>) or the Cacti database
├── includes/                                  # Parsers, Boost, rules, status, collectors, attach, data queries,
│                                              # graphs (data-driven creation), cache (shared), sql (chunked writes),
│                                              # dashboard (cards), dashboard_data (cached data, poller snapshot)
│                                              # and intropage (the cards as Intropage panels)
├── js/                                        # Dashboard adapter for Cacti's Card API controller (CactiCards)
├── locales/                                   # POT, .po and .mo files
├── resource/stream_queries/                   # Draft Stream Data Query XML (moves to Cacti's resource/)
├── service/                                   # Receiver service/process management assets
├── templates/                                 # One Device Template XML per file
├── tests/                                     # Pest test suite, fixtures and CI helpers
├── global.php                                 # Shared bootstrap/constants
├── poller_stream.php                          # Per-cycle Stream poller (CLI)
├── stream.php                                 # HTTPS receiver endpoint
├── stream_dashboard.php                       # Dashboard: Card API cards and their ajax endpoints
├── stream_data_sources.php                    # Stream data source status (silence)
├── stream_devices.php                         # Senders, collector state, attach/link
├── stream_gnmi_gateways.php                   # gNMI Gateways and the devices of each (includes/gnmi.php)
├── stream_gnmi_devices.php                    # gNMI devices of every gateway: filters, edit, Remove
├── stream_import_templates.php                # Imports templates/ in the background after install (CLI)
├── stream_metrics.php                         # Device Metrics: each sender's latest metric values
├── stream_metrics_inbound.php                 # All Metrics: each metric once, with Ignore / Stop Ignoring
├── stream_providers.php                       # Stream provider administration
├── stream_receiver.php / stream_receivers.php # Receiver daemon + administration
├── stream_rules.php                           # Stream Device Rules
├── stream_templates.php                       # Template administration
├── INFO                                       # Plugin metadata (name, version, compat)
├── README.md
└── setup.php                                  # Plugin install/uninstall/upgrade hooks
```

## Naming Conventions

### Function Names
- **Plugin lifecycle/hook-registration functions** MUST be prefixed `plugin_stream_`: `plugin_stream_install()`, `plugin_stream_check_upgrade()`, `plugin_stream_version()`.
- **All other functions** MUST be prefixed `stream_`: `stream_config_arrays()`, `stream_setup_table()`, `stream_substitute_query_data()`.
- Match the existing prefix used by the function you are editing; do not introduce a third naming scheme.

## Code Style

### Indentation and Formatting
- **Tabs**: Use tabs (not spaces) for indentation throughout all PHP files.
- **Braces**: Opening brace on the same line for functions and control structures.
- **Spacing**: Space after control structure keywords (`if`, `foreach`, `while`).

### File Headers
ALL PHP files MUST include the standard GPL v2 license header used throughout this repository (see `setup.php`), crediting "The Cacti Group".

### JavaScript

- **Scope:** These rules apply to new JavaScript and to the code you are editing. Existing Cacti JavaScript, such as core's shared card library and the plugin dashboard scripts, still uses native DOM APIs heavily. Do not rewrite existing code only to comply. Vendored and third-party libraries are exempt and must not be modified. This includes the libraries bundled with Cacti core (jQuery, jQuery UI, and the other third-party files under `include/js/`).
- In new or edited code, use jQuery for DOM selection and manipulation, and always reference it through the `$` alias, for example `$('#id')`, `$('.class').addClass('active')`, and `$(document).on('click', '.selector', handler)`.
- In new or edited code, do not use native DOM APIs to select or manipulate elements (`document.getElementById()`, `document.querySelector()`/`querySelectorAll()`, `getElementsByClassName()`, `innerHTML`, `classList`, `element.style`, `addEventListener()`, and similar), and do not write the long-form `jQuery(...)` in place of `$`.
- **Untrusted data:** Insert untrusted or user-supplied plain text with `.text()`, and set form control values with `.val()`. Pass untrusted values to `.attr()` only for fixed, inert attributes such as `title`, `alt`, or `aria-label`, with one exception: an untrusted URL may be assigned to `href` on an `<a>` element or `src` on an `<img>` element, but only after it is validated against an allowed scheme (for example `https:` or `http:`, never `javascript:` or `data:`) and, where appropriate, an allowed origin. Never put untrusted values in event-handler attributes (`onclick`, `onerror`, and the other `on*` attributes), `style`, or `srcdoc`, because the browser interprets those values as code. Keep the URLs of scripts, stylesheets, iframes, objects, and form `action` targets under application control. Never build them from untrusted input, because an allowed `https:` scheme does not make the fetched content safe. Use `.html()` only with markup that was already escaped server-side by Cacti's helpers (for example `html_escape()`). `$(el).html(userData)` is the same XSS sink as `innerHTML`.
- **jQuery version:** Use the jQuery bundled with Cacti core. Do not add, vendor, or load from a CDN another copy of jQuery or jQuery UI. Cacti `develop` ships jQuery 4.x and Cacti 1.2.x ships jQuery 3.x, so write code that runs on both. Avoid the APIs removed in jQuery 4, such as `$.trim()`, `$.isArray()`, `$.isFunction()`, `$.isNumeric()`, `$.type()`, `$.parseJSON()`, and `$.now()`. Use native equivalents instead, such as `String.prototype.trim()`, `Array.isArray()`, `typeof`, `JSON.parse()`, and `Date.now()`.

## Security Standards

### SQL Query Security
**ALWAYS use prepared statements** for database operations:

```php
// CORRECT
db_fetch_cell_prepared('SELECT version FROM plugin_config WHERE directory = ?', array('stream'));
db_execute_prepared('UPDATE plugin_config SET version = ?, name = ?, author = ?, webpage = ? WHERE directory = ?',
	array($info['version'], $info['longname'], $info['author'], $info['homepage'], $info['name']));

// WRONG - never do this
db_fetch_cell("SELECT version FROM plugin_config WHERE directory = '$directory'");
```

### Input Validation
Use `get_filter_request_var()` / `get_nfilter_request_var()` for request input; never read `$_GET`/`$_POST` directly. Ingested stream payloads (MQTT/HTTP JSON) must be validated/type-checked before being used to auto-create devices or graphs.

`get_filter_request_var()` (and its `gfrv()` shorthand, where available) called with only the
`$name` argument (no regex/filter as the 2nd/3rd argument) already validates the value as numeric
and returns it as a **string** -- it does not return an int, and it halts execution if the request
value is not numeric. Because of this, do NOT cast its output to `(int)` when the result is only
used for string output (e.g. `print`/`echo`, string concatenation, embedding in HTML/JS); the cast
is redundant. Only cast when the value is genuinely used in an integer/numeric context (e.g.
arithmetic, strict `===` comparisons).

## Database Operations

### Upgrade Handling
Version-gate schema changes in `plugin_stream_check_upgrade()` (`setup.php`) against the stored `plugin_config` row, using prepared statements throughout.

## Internationalization

ALL user-facing strings MUST use `__()` with the `'stream'` text domain.

## Plugin Architecture

### Plugin Hooks
Register all plugin hooks in `plugin_stream_install()` (`setup.php`):

```php
api_plugin_register_hook('stream', 'config_arrays',         'stream_config_arrays',        'setup.php');
api_plugin_register_hook('stream', 'draw_navigation_text',  'stream_draw_navigation_text', 'setup.php');
api_plugin_register_hook('stream', 'config_settings',       'stream_config_settings',      'setup.php');
api_plugin_register_hook('stream', 'poller_bottom',         'stream_poller_bottom',        'setup.php');

api_plugin_register_realm('stream', 'stream_dashboard.php,stream_providers.php,stream_receivers.php,stream_devices.php,stream_data_sources.php,stream_rules.php,stream_metrics.php,stream_metrics_inbound.php,stream_templates.php,stream_api_keys.php', __('Data Stream Administration', 'stream'), 1);
```

### Auto-Discovery
Stream data can automatically create Cacti Devices; keep this gated behind `stream_host_automation` and the Stream Device Rules (`includes/rules.php`) rather than unconditionally auto-creating objects. Attaching senders to existing polled Devices (`includes/attach.php`) is gated by `stream_attach`; never change the availability method, status or Data Collector of a polled Device.

### Graph Creation
Graphs follow the data, not the Device Template (`includes/graphs.php`). Never call Cacti's `api_device_update_host_template()` or `automation_execute_graph_template()` for Stream Devices: they create every Graph Template's graph whether or not its data arrives. Create Stream Devices through `api_device_save()` with template 0 and `stream_device_template_pending()`, change their template with `stream_device_set_template()`, and add a template's queries and Graph Templates with `stream_associate_template()`. `poller_stream.php` creates graphs on the main server for Devices whose `stream_metrics_last.graphed = 0`; readiness reuses Boost's `stream_build_data_source_map()`, so a graph is only made where values will be stored. A graph recorded in `stream_graphs` is never created again. Only Graph Templates associated with the provider in `stream_template_associations` (Data Streams > Templates) are created; shipped ones are associated on import by the hashes in `templates/*.xml`, and an existing association row, including a disassociation, is never overwritten automatically. Every metric a Device pass looks at gets a `template_state`, which Data Streams > All Metrics and Device Metrics show; `stream_metrics_ignored` (provider, class, field) marks metrics an administrator ignored, shown as Ignored Data Source unless an associated template graphs them. Anything that changes associations or templates must reset `graphed` so Devices are looked at again. Anything that changes the Device of stored metrics must reset `graphed` (assign it before `host_id` in `ON DUPLICATE KEY UPDATE`, as MySQL assigns left to right).

### Hot Paths and Scaling
The receive path runs for every batch: `stream.php` once per HTTPS POST in a web worker, `stream_receiver.php` per MQTT/AMQP/UDP message. Keep it free of per-metric queries and of anything that belongs in `poller_stream.php` (graph creation, re-indexing, statistics, purging).

- **Cache** per-sender and per-Device lookups with `stream_cache_get()` / `stream_cache_once()` (`includes/cache.php`), never with a bare `static`: a web request starts with empty PHP memory, and only APCu shares answers between workers. Give every entry a TTL, and call `stream_cache_delete()` (for senders, `stream_attach_forget()`) where the plugin itself changes what an entry answers. CLI processes have their own APCu memory, so web workers only see a CLI change when the entry expires; document the delay instead of assuming instant effect.
- **Chunk** multi-row writes with `stream_execute_rows()` (`includes/sql.php`). MySQL refuses statements with more than 65,535 bound values; 1,000 rows per statement keeps the widest write (12 columns) far below it. Sort rows by primary key first so concurrent receivers lock in the same order.
- **Index** what the poller reads: `stream_metrics_last` is read by `graphed, host_id`, `host_id` and `last_observed`, never by full scans each cycle. Bound growth with the purge (`stream_metrics_last_purge()`, chunked `DELETE ... LIMIT`) and keep whole-table work hourly or daily.
- **Know who sees a change.** A web request can clear APCu entries for web workers; a CLI process and a long running receiver read their own memory first, so their changes, and changes they must see, wait for the TTL. Keep TTLs short where a stale answer drops data.
- **Bound per-cycle work**: graph creation looks at no more than `STREAM_GRAPH_HOSTS_PER_RUN` Devices per cycle.
- **Dashboard reads are cached**: a Data Streams > Dashboard card never scans `stream_metrics_last` or the data sources itself. Whole-table aggregates go in `stream_dashboard_snapshot_build()` (`includes/dashboard_data.php`), which the main server's Stream poller rebuilds every `STREAM_DASHBOARD_SNAPSHOT_INTERVAL` into `stream_dashboard_cache`; trends read `stream_statistics_history` / `stream_poller_history` by time; and every data set a card reads goes through `stream_cache_get()` with `STREAM_DASHBOARD_TTL`. Charts use Cacti's `card_*()` helpers, which Cacti 1.2.32 and develop ship, rather than plugin copies.
- **Serialize Device creation** per sender with `stream_lock()` (`includes/task_lock.php`), and look the sender up again inside the lock.
- **Locks go through `stream_lock()` / `stream_unlock()`**, never a raw `GET_LOCK()`. On a host-aware Cacti they are tasks in the process registry, which hold across a Galera cluster; elsewhere they fall back to a named lock.
- Boost stores every sample; a 10 second sender into a 1 minute data source is six Boost rows per minute. Mention it wherever sender intervals are documented.

### Dependencies
The plugin ships no `composer.json` or `vendor/`. It uses only the libraries Cacti's autoloader provides; a second copy inside the plugin would conflict with the one Cacti loads.

### gNMI Gateways
`gnmi/` is a separate Go module, the gNMI Gateway, built into a container image and never loaded by Cacti. Its protocol with the plugin is `stream.php?gnmi=register|config|status|metrics` (`includes/gnmi.php`) and, for gateways given database credentials, the columns of `stream_gnmi_gateways`, `stream_gnmi_targets` and `stream_gnmi_target_classes`; keep `gnmi/internal/control/database.go` in step with `stream_gnmi_register()`, `stream_gnmi_gateway_config()` and `stream_gnmi_gateway_status()` when either changes. Device passwords are only ever stored sealed to the gateway's public key. Run `go vet ./...` and `go test ./...` in `gnmi/`; `.github/workflows/gnmi-gateway.yml` runs them, the MariaDB tests and the image build in CI.

## Best Practices

1. The plugin supports Cacti 1.2.32 and develop: do not use develop-only APIs without a 1.2.x fallback.
2. Validate all ingested stream payload fields before using them to create Cacti objects.
3. Do not add plugin-local dependencies; use Cacti's.
4. Wrap all user-facing strings with `__('text', 'stream')`.

## Common Pitfalls to Avoid

- A `static` cache in receive-path code is empty on every HTTPS request; use `includes/cache.php`.
- One multi-row `INSERT` for a whole batch fails outright past 65,535 bound values; use `stream_execute_rows()`.
- Telegraf `win_perf_counters` tags single-instance objects (Memory, System) with `instance="------"`; that is no index.
- End-to-end checks must let `poller_stream.php` create the graphs and Boost create the RRD files; creating either by hand hides template and mapping bugs.

```php
// WRONG - trusting ingested stream JSON directly as SQL/host data
db_execute("INSERT INTO host (description) VALUES ('" . $payload['name'] . "')");

// CORRECT
db_execute_prepared('INSERT INTO host (description) VALUES (?)', array($payload['name']));
```

## Version Control

Document all changes in `CHANGELOG.md`; use descriptive commit messages referencing issue/PR numbers when applicable.

## CI & Dependency Baselines

- Follow the fleet-wide "no plugin-local composer.json" convention; dependencies come from Cacti's own Composer tree.
- Do not add a plugin-local `.phpstan.neon`/`phpstan.neon` or `.php-cs-fixer.php`/`.php-cs-fixer.dist.php` — lint/static-analysis steps run against Cacti's own config from the Cacti core checkout, targeting this plugin's directory. Use the Cacti version, not a plugin-local config.
- Prefer Cacti's `cacti_count()`/`cacti_sizeof()` wrappers over the raw `count()`/`sizeof()` builtins in new or edited code.

## Internationalization (i18n)

- Translatable strings are managed with GNU gettext via `locales/build_gettext.sh`. `locales/po/cacti.pot` is the source template; Weblate owns syncing the per-language `.po`/`.mo` files from it.
- **Never commit the per-language `.po` or compiled `.mo` files** (`locales/po/*.po`, `locales/LC_MESSAGES/*.mo`) in a plugin PR. Weblate is the sole owner of those catalogs, and regenerating them here produces spurious diffs and merge conflicts. `locales/po/cacti.pot` is the ONLY translation artifact a PR may add or modify.
- When a pull request adds or changes a string wrapped in `__()`/`__n()`/`__esc()`/`__x()`/`__xn()`/`__gettext()`, run `locales/build_gettext.sh` before pushing and stage `locales/po/cacti.pot` only. `build_gettext.sh` also rewrites the `.po`/`.mo` files as a side effect; revert those before committing (`git checkout -- locales/po/*.po locales/LC_MESSAGES`), or run only the `xgettext` step that targets `cacti.pot`.

## References

- [Cacti main repo](https://github.com/Cacti/cacti) (develop branch)
- [Cacti Documentation](https://www.github.com/Cacti/documentation)
- `README.md` for feature descriptions
- `CHANGELOG.md` for version history

## Security & Quality Conventions

These conventions apply across the Cacti plugin fleet and should be followed whenever touching
existing code or adding new code, not just in dedicated cleanup passes:

- **No hardcoded third-party hosts.** Never hardcode a third-party IP address, hostname, or URL
  in plugin code (even for tooling/download helpers). Expose it as a plugin setting instead, with
  secure-by-default values (e.g. an SSL-verification setting that defaults to verify-on).
- **Prepared statements over `db_qstr()`.** Build dynamic `WHERE` clauses using the
  `$sql_where`/`$sql_params` prepared-statement pattern, not string concatenation via `db_qstr()`.
- **Use `html_escape_request_var()`.** Prefer it over the `html_escape(get_request_var(...))` call
  chain.
- **Harden `unserialize()`.** Always pass `['allow_classes' => false]` as the second argument.
- **i18n text domain.** Every `__()`/`__esc()` call must include this plugin's text domain as the
  final argument, except when deliberately comparing against a literal, untranslated Cacti-core
  label.
- **Plugin table-creation API.** Use `api_plugin_db_table_create()`/`api_plugin_db_add_column()`
  (from Cacti core's `lib/plugins.php`) instead of raw `CREATE TABLE`/`ALTER TABLE ... ADD COLUMN`.
  Both are idempotent (safe no-ops when already applied), so the same call can run unconditionally
  from both the install AND upgrade paths.
- **PHPDoc shape.** Every function gets a PHPDoc block: a one-line description, a blank comment
  line, `@param` lines, a blank comment line, then `@return`. Infer parameter/return types from
  actual usage; don't change the function's real type-hints in the same pass (let static analysis
  flag mismatches separately). Skip vendored third-party library files.

## File manifest & upgrade pruning

The plugin ships a root `manifest.json` with three arrays: `tombstones` (files/directories older versions shipped that have since moved or been removed), `expected` (the top-level files and directories that ship today, directories written with a trailing `/`), and `whitelist` (paths holding user data that must never be touched). Keep `expected` current: CI runs `tests/bin/validate-manifest.php`, which fails on any drift between `expected` and the real top-level tree (it ignores `tests/`, `phpunit.xml`, `.git*`, `.md*`, and whitelisted paths). Custom customer CSS/theme files belong in `expected`, and stylesheets live in `css/` (not `themes/`). On upgrade, `stream_prune_files()` deletes the tombstoned paths, the dev-only `tests/` tree, and the `phpunit.xml` test config, leaves `whitelist`, `.git*`, and `.md*` alone, and logs (without removing) any top-level entry the manifest does not account for. As a safety measure it refuses any tombstone that resolves outside the plugin directory (a tampered manifest.json) and logs a warning for any file or directory it cannot remove. When you move or delete a shipped file, add its old path to `tombstones` and update `expected` in the same change.
