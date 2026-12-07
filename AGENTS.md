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
- **PHP**: Compatible with Cacti 1.3.x (develop) supported versions
- **Platform**: Cacti Plugin Architecture ("Data Streams" - MQTT/HTTPS JSON telemetry ingestion, e.g. via Telegraf)
- **Database**: MySQL/MariaDB
- **Dependency Management**: Uses **Composer** (`composer.json`/`composer.lock`/`vendor/`) — unlike most Cacti plugins, which have no local vendor tree

### Key Dependencies
- Cacti core framework (`api_plugin_*`, `db_*`, Cacti's Graph/Data Template engines)
- `service/` process-management assets for stream receivers
- `examples/` sample stream payloads/configs

## Project Structure

```
stream/                                        # Repository root (install to plugins/stream/ in Cacti)
├── examples/                                  # Sample stream provider payloads/configs
├── service/                                   # Receiver service/process management assets
├── templates/                                 # Graph/data template XML
├── tests/                                     # Test suite
├── vendor/                                    # Composer-managed dependencies
├── composer.json / composer.lock              # Dependency manifest
├── functions.php                              # Core hook callbacks and shared logic
├── global.php                                 # Shared bootstrap/constants
├── poller_stream.php                          # Background poller entry point (CLI)
├── stream.php                                 # Main dashboard/entry page
├── stream_devices.php                         # Device automation/administration
├── stream_metrics.php                         # Metric administration
├── stream_providers.php                       # Stream provider administration
├── stream_receiver.php / stream_receivers.php # Receiver runtime + administration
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
- **Untrusted data:** Insert untrusted or user-supplied values with `.text()` (or `.val()` / `.attr()` for form values and attributes). Use `.html()` only with markup that was already escaped server-side by Cacti's helpers (for example `html_escape()`). `$(el).html(userData)` is the same XSS sink as `innerHTML`.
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

api_plugin_register_realm('stream', 'stream_providers.php,stream_receivers.php,stream_devices.php,stream_metrics.php,stream_templates.php', __('Data Stream Administration', 'stream'), 1);
```

### Auto-Discovery
Stream data can automatically create Cacti Devices/Graphs; keep this behavior gated behind the `stream_host_automation`/tag-mapping settings (`stream_tag_mapping_enabled`, `stream_tag_site`, `stream_tag_location`, `stream_tag_external_id`) rather than unconditionally auto-creating objects.

### Composer Dependencies
Unlike most Cacti plugins, this one manages its own PHP dependencies via Composer. Keep `vendor/` out of manual edits — update `composer.json` and run `composer install`/`composer update` instead.

## Best Practices

1. Do not backport 1.3-only APIs into contexts expecting 1.2.x compatibility — this plugin is explicitly 1.3+ only.
2. Validate all ingested stream payload fields before using them to create Cacti objects.
3. Manage dependencies through Composer, not manual `vendor/` edits.
4. Wrap all user-facing strings with `__('text', 'stream')`.

## Common Pitfalls to Avoid

```php
// WRONG - trusting ingested stream JSON directly as SQL/host data
db_execute("INSERT INTO host (description) VALUES ('" . $payload['name'] . "')");

// CORRECT
db_execute_prepared('INSERT INTO host (description) VALUES (?)', array($payload['name']));
```

## Version Control

Document all changes in `CHANGELOG.md`; use descriptive commit messages referencing issue/PR numbers when applicable.

## CI & Dependency Baselines

- This plugin is an explicit exception to the fleet-wide "no plugin-local composer.json" convention — see the Composer Dependencies note above; keep managing dependencies via this plugin's own `composer.json`/`composer.lock`/`vendor/`, not Cacti's.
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
