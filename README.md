# Netivo Action Logger (MU)

Standalone must-use WordPress plugin that streams admin user actions to the
Netivo Action Logger central API. Unlike `packages/wp-module`, this package
has no dependency on `netivo/wp-core` or a Netivo theme, so it works under
any theme, and it is installed as a **must-use plugin**: it cannot be
deactivated from wp-admin like a regular plugin.

## Features
- **Theme-independent**: pure WordPress, no Netivo theme or `netivo/wp-core` required.
- **Cannot be turned off from wp-admin**: ships as a must-use plugin.
- **Zero UI disruption**: events are buffered during the request and sent once on `shutdown`, after the response has been delivered (PHP-FPM/LiteSpeed). Failed deliveries fall back to a local queue (`{prefix}nt_mu_action_log_queue`) drained by WP-Cron.
- **Granular coverage**: auth events, user management, plugin/theme/core changes, critical settings, posts/pages/media/terms, and WooCommerce orders, products, coupons and settings (when WooCommerce is active).
- **Privacy by default**: passwords, tokens, cookies and card numbers are redacted before anything leaves the site; post content and customer details are never sent.
- **Read-only configuration**: controlled only via `wp-config.php` constants (or a filter for defaults); there is no settings form.
- **Coexistence with `wp-module`**: uses its own `netivo_action_logger_mu_collect_errors` error-collection cron hook and signals `Plugin::is_active_runtime()` / `NETIVO_ACTION_LOGGER_MU_ACTIVE` so `packages/wp-module` automatically defers capture when both are installed.
- **Restricted admin UI**: the status page under Settings, and the plugin's entry in the "Must Use" plugins list, are only visible to users whose email is on an allowed domain (`netivo.pl` and `fehu-web.dev` by default) — a client site's own administrators keep full control over every other plugin, but this internal diagnostics screen stays out of their way.
- **Self-update from GitHub, only on request**: checks the update repository's latest release automatically (cached) when an allowed user visits Plugins or the status page, but only downloads and installs it when that user explicitly clicks "Update now" — never from a cron job. Every update attempt, success or failure, is itself logged as an audit event.

## Requirements
- PHP 8.2 – 8.5
- WordPress 6.3+
- Any theme (no `netivo/wp-core` dependency)

## Installation

`wp-content/mu-plugins/` only auto-loads `.php` files directly inside it, not
subdirectories, so the package ships two parts that are copied to different
places:

1. Copy this whole package directory to `wp-content/mu-plugins/netivo-action-logger-mu/`
   (so `src/`, `views/` and `netivo-action-logger-mu.php` end up inside it).
2. Copy `netivo-action-logger-mu-loader.php` to `wp-content/mu-plugins/` directly
   (as a sibling of the directory above, not inside it).

Resulting layout:

```
wp-content/mu-plugins/
├── netivo-action-logger-mu-loader.php      ← the one file WordPress auto-loads
└── netivo-action-logger-mu/
    ├── netivo-action-logger-mu.php         ← real bootstrap, required by the loader
    ├── src/...
    └── views/...
```

No Composer install is required on the host site: every class is loaded with
an explicit `require_once` in `netivo-action-logger-mu.php`, so this works on
plain, non-Composer-managed WordPress installs too. `src/`, `tests/` and the
dev tooling config files in this repository are only needed to develop this
package itself.

The plugin resolves its configuration on `plugins_loaded`. When it is
disabled or misconfigured it captures nothing, and the status page (for
allowed users) explains why.

## Configuration
Use the values from the dashboard's **Add site** dialog (also in **Site settings → Setup**, with the key as a placeholder; both offer the latest release zip for download), in `wp-config.php`:

```php
define( 'NETIVO_ACTION_LOGGER_MU_API_URL', 'https://logger.netivo.pl' );
define( 'NETIVO_ACTION_LOGGER_MU_API_KEY', 'nt_live_xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx' );
```

| Setting | Constant | Default | |
|---|---|---|---|
| `api_url` | `NETIVO_ACTION_LOGGER_MU_API_URL` | — | API origin; `/api/v1` is appended when missing |
| `api_key` | `NETIVO_ACTION_LOGGER_MU_API_KEY` | — | Site token (`nt_live_` + 32 hex characters) |
| `enabled` | `NETIVO_ACTION_LOGGER_MU_ENABLED` | `true` | Kill switch |
| `delivery` | `NETIVO_ACTION_LOGGER_MU_DELIVERY` | `shutdown` | `shutdown` or `queue` (see below) |
| `timeout` | `NETIVO_ACTION_LOGGER_MU_TIMEOUT` | `3` | HTTP timeout in seconds (1–10) |
| `trusted_proxies` | `NETIVO_ACTION_LOGGER_MU_TRUSTED_PROXIES` | `[]` | Proxy IPs whose `X-Forwarded-For` is trusted for the client IP |
| `update_url` | `NETIVO_ACTION_LOGGER_MU_UPDATE_URL` | `https://updates.netivo.dev` | Cloudflare update repository base URL |
| `update_slug` | `NETIVO_ACTION_LOGGER_MU_UPDATE_SLUG` | `netivo-action-logger-mu` | Plugin repository identifier slug |
| `update_repo` | `NETIVO_ACTION_LOGGER_MU_UPDATE_REPO` | `netivo/wp-action-logger-plugin` (not used unless changed) | Opt-in fallback `owner/repo` for direct GitHub release checks; the default value is ignored |
| `update_token` | `NETIVO_ACTION_LOGGER_MU_UPDATE_TOKEN` | — | Legacy optional GitHub token |
| `remote_update` | `NETIVO_ACTION_LOGGER_MU_REMOTE_UPDATE` | `true` | Allow updates triggered from the Action Logger dashboard (`wp-config.php` constant only, not filterable) |
| `remote_commands` | `NETIVO_ACTION_LOGGER_MU_REMOTE_COMMANDS` | `true` | Allow remote maintenance commands (cache flush, transients purge, cron kick, integrity re-baseline, plugin updates) from the dashboard (`wp-config.php` constant only, not filterable) |
| `vitals_enabled` | `NETIVO_ACTION_LOGGER_MU_VITALS_ENABLED` | `true` | Load the Web Vitals collector on front-end pages |
| `vitals_sample_rate` | `NETIVO_ACTION_LOGGER_MU_VITALS_SAMPLE_RATE` | — | 0–1; overrides the dashboard sample rate (default 100 %) |
| `vitals_exclude_capability` | `NETIVO_ACTION_LOGGER_MU_VITALS_EXCLUDE_CAPABILITY` | `manage_options` | Logged-in users with this capability are not measured (customers are); `none` measures everyone |
| `file_integrity_enabled` | `NETIVO_ACTION_LOGGER_MU_FILE_INTEGRITY_ENABLED` | `true` | Daily WP-Cron SHA-256 baseline monitor for critical files (set `false` to disable) |
| `mail_tracking` | `NETIVO_ACTION_LOGGER_MU_MAIL_TRACKING` | `true` | Log `wp_mail_failed` errors (domains + redacted error metadata only) |
| `http_failures_enabled` | `NETIVO_ACTION_LOGGER_MU_HTTP_FAILURES_ENABLED` | `true` | Logger for external HTTP API 5xx / 429 / transport failures (set `false` to disable) |
| `slow_request_ms` | `NETIVO_ACTION_LOGGER_MU_SLOW_REQUEST_MS` | `1500` | Threshold (ms) for `Performance\SlowRequestMonitor` (enabled by default; `0` or `false` disables) |
| `slow_query_explain` | `NETIVO_ACTION_LOGGER_MU_SLOW_QUERY_EXPLAIN` | `false` | Opt-in read-only `EXPLAIN` plans on slow `SELECT` queries via `Performance\SqlExplainRunner` (requires `SAVEQUERIES` already active) |
| `slow_request_sample_rate` | `NETIVO_ACTION_LOGGER_MU_SLOW_REQUEST_SAMPLE_RATE` | `1.0` | Fraction (`0`–`1`) of slow requests sampled when `slow_request_ms > 0` |
| `emergency_fatal_cooldown` | `NETIVO_ACTION_LOGGER_MU_EMERGENCY_FATAL_COOLDOWN` | `60` | Minimum seconds between direct emergency HTTP fatal reports (`0` disables; `10`–`3600`) |
| `capture_runtime_errors` | `NETIVO_ACTION_LOGGER_MU_CAPTURE_RUNTIME_ERRORS` | `true` | Capture warnings, notices, deprecations and recoverable errors via `set_error_handler()` even when `error_reporting(0)` / `WP_DEBUG = false` |
| `capture_db_errors` | `NETIVO_ACTION_LOGGER_MU_CAPTURE_DB_ERRORS` | `true` | Capture `$wpdb->last_error` and `$GLOBALS['EZSQL_ERROR']` database failures on `shutdown` |
| `capture_endpoint_errors` | `NETIVO_ACTION_LOGGER_MU_CAPTURE_ENDPOINT_ERRORS` | `true` | Capture WordPress REST API (`>= 500`, `401`, `403`, `429`; `404` excluded by default) and `admin-ajax.php` failures |
| `memory_warn_percent` | `NETIVO_ACTION_LOGGER_MU_MEMORY_WARN_PERCENT` | `80` | Peak memory warning threshold in % (`0` disables, `50`–`99`; `>= 95%` sets `metadata.pressure_severity = 'critical'`) |
| `memory_profiler_mode` | `NETIVO_ACTION_LOGGER_MU_MEMORY_PROFILER_MODE` | *(remote)* | Override remote memory profiler mode (`off`, `on_pressure`, `debug_window`) |
| `memory_profiler_threshold_percent` | `NETIVO_ACTION_LOGGER_MU_MEMORY_PROFILER_THRESHOLD_PERCENT` | *(remote)* | Override `on_pressure` memory profiler threshold (`40`–`99`, default `70`) |
| `wc_stock_changes` | `NETIVO_ACTION_LOGGER_MU_WC_STOCK_CHANGES` | *(remote)* | Override WooCommerce product stock change tracking (`all`, `manual_only`, `off`) |
| `wc_order_status_changes` | `NETIVO_ACTION_LOGGER_MU_WC_ORDER_STATUS_CHANGES` | *(remote)* | Override WooCommerce order status transition tracking (`all`, `manual_only`, `off`) |
| `excluded_roles` | `NETIVO_ACTION_LOGGER_MU_EXCLUDED_ROLES` | *(remote)* | Comma-separated role slugs or array excluded from routine auth/user logging (`none` clears remote rules) |
| `excluded_contexts` | `NETIVO_ACTION_LOGGER_MU_EXCLUDED_CONTEXTS` | *(remote)* | Comma-separated contexts (`front,cron,rest,cli,ajax`) or array to ignore (`none` clears remote rules) |
| `disabled_categories` | `NETIVO_ACTION_LOGGER_MU_DISABLED_CATEGORIES` | *(remote)* | Comma-separated categories or array to mute (`none` clears remote rules) |
| `disabled_actions` | `NETIVO_ACTION_LOGGER_MU_DISABLED_ACTIONS` | *(remote)* | Comma-separated action slugs or array to mute (`none` clears remote rules) |

Priority, highest first: constants, then the `netivo_action_logger_mu_config`
filter (lowest priority; useful for setting defaults from another mu-plugin).
There is no theme-config or `theme_options` source, since this package does
not assume a Netivo theme.

### Delivery modes
- **`shutdown`** (default): events are sent at the end of the request with a blocking request whose result is checked; failures are queued and retried by WP-Cron every 5 minutes. Under PHP-FPM or LiteSpeed the response is finished first, so visitors never wait.
- **`queue`**: every event is queued and only WP-Cron sends. Use this on hosts without PHP-FPM (e.g. Apache mod_php), where an unreachable API could otherwise add up to `timeout` seconds to the end of a request.
- **Emergency fatal delivery**: as soon as the MU plugin loads (from `wp-config.php` constants), `ErrorLog\EmergencyFatalReporter` registers an early `register_shutdown_function()` and `wp_should_handle_php_error` hook. If a permanent fatal or parse error crashes WordPress before `plugins_loaded` or calls `wp_die()` (including when `wp-cron.php` is broken), it sends the fatal directly over HTTP at most once per `emergency_fatal_cooldown` seconds (60 s by default, enforced via an atomic file lock with transient fallback). Fatal and uncaught-exception payloads also include in-memory diagnostic metadata from `ErrorLog\FatalContextCollector` (elapsed time vs `max_execution_time`, `memory_limit_mb`, active WordPress hooks, safe AJAX/admin/REST/cron target, `$wpdb` query count and parameterized `last_query`, optional `SAVEQUERIES` top slow queries, and outbound HTTP call summary/in-flight request).
- **Runtime error capture (`capture_runtime_errors`)**: `set_error_handler()` captures `E_WARNING`, `E_USER_WARNING`, `E_RECOVERABLE_ERROR`, `E_NOTICE`, `E_USER_NOTICE`, `E_DEPRECATED` and `E_USER_DEPRECATED` (pre-boot and after boot) even when `error_reporting(0)`, `log_errors = Off` or `WP_DEBUG = false` is set, skipping PHP 8 `@`-silenced calls, deduplicating repeats per request (max 50 unique entries), and attaching argument-free backtraces and request metadata.
- **Additional diagnostics & security**: `ErrorLog\DatabaseErrorMonitor` (`wpdb_error`), `ErrorLog\EndpointFailureMonitor` (`rest_api_error`, `ajax_error`), `Performance\ResourcePressureMonitor` (`resource_pressure`), `Health\CronMonitor` Object Cache health check (`object_cache` + snapshot telemetry), extended `AuthListener` (`rest_auth_failed`, `xmlrpc_called`), `SystemListener` (`db_upgraded`), `WooCommerceListener` (`wc_db_upgraded`, `webhook_delivery_failed`, `webhook_disabled`, `payment_gateway_option_changed_oob`; variation removals cascaded from a deleted parent product are suppressed and standalone variation removals are capped at 10 per request), and uploads PHP scanner (`suspicious_upload_file`) in `Security\FileIntegrityMonitor`.

WP-Cron runs on page visits; on low-traffic sites consider triggering `wp-cron.php` from a system cron.

## Web Vitals
Every public front-end page loads `assets/js/netivo-vitals.min.js` (handle `netivo-vitals`, deferred, ~7.0 KB gzip, built from `packages/vitals-collector` with Google's `web-vitals` 6.2.3). It reports LCP, INP, CLS, FCP and TTFB—and browser JS errors when `capture_js_errors` is enabled (enabled by default in the dashboard)—straight from the visitor's browser to the API with a public, write-only key, so measuring adds no PHP work beyond one script tag.

- No extra configuration: a twice-daily WP-Cron job fetches the public key and sample rate from the API with the site token (`wp action-logger vitals-config --refresh` does it immediately). Until then the script is not printed.
- Logged-in administrators (`manage_options`) are excluded from Core Web Vitals metrics and Live Mode pings (`measureVitals: false`); WooCommerce customers and other visitors are measured. When **Capture browser JS errors** (`capture_js_errors`, enabled by default in the dashboard) is active, the script also loads in errors-only mode for `wp-admin` screens and logged-in admins (capturing runtime exceptions, unhandled promise rejections, failed `<script>`/`<link>`/same-origin `<img>` assets, and same-origin `fetch()` 5xx/network failures).
- Exclude the `netivo-vitals` handle from JS "combine/delay" optimizations, and purge the page cache after rotating the key in the dashboard.
- Return `false` from `netivo_action_logger_mu_vitals_should_load` to skip front-end loading (e.g. until cookie consent), or `netivo_action_logger_mu_admin_js_errors_should_load` to skip `wp-admin` error capture on specific admin screens.

See `docs/architecture/web-vitals.md` in the monorepo for the full design.

## Admin visibility

The status page (Settings → Action Logger (MU)) and the plugin's row in the
Plugins → "Must Use" list are only shown to users signed in with an email on
an allowed domain. The default allowlist is `netivo.pl` and `fehu-web.dev`;
override it from another mu-plugin or theme if needed:

```php
add_filter(
    'netivo_action_logger_mu_allowed_domains',
    static function ( array $domains ): array {
        $domains[] = 'example-agency.com';

        return $domains;
    }
);
```

This only affects visibility of this module's own admin UI. It does not
touch capabilities for any other plugin, page or user — a site's own
administrators keep `manage_options` and full control over everything else.

## Self-update

The plugin can update itself from [netivo/wp-action-logger-plugin](https://github.com/netivo/wp-action-logger-plugin)
(a mirror of this package, kept in sync by `.github/workflows/split-wp-mu-plugin.yml`),
whose releases each carry a zip asset laid out to match `wp-content/mu-plugins/`
exactly (loader file + plugin directory).

- **Checking** is automatic but cheap and read-only: when an allowed user (see
  above) visits Plugins or the status page, the latest release is looked up
  and the result cached for 12 hours. A banner on both screens shows when a
  newer version exists.
- **Applying** an update is never automatic. Either an explicit "Update now"
  click (status page, `manage_options` + allowed-domain gated, with a
  confirmation prompt) or an explicit superadmin trigger from the central Action
  Logger dashboard (Site settings → WordPress plugin → Update plugin) downloads
  the release zip, extracts it, and swaps it in for the files currently running —
  backing up the previous version first and rolling back if anything fails.
- **Dashboard remote updates (pull-verified)**: the plugin advertises support
  via `X-Netivo-Remote-Update: 1` (unless `NETIVO_ACTION_LOGGER_MU_REMOTE_UPDATE`
  is `false` or `DISALLOW_FILE_MODS` blocks updates). When a superadmin queues an
  update from the panel, the plugin learns about it from the `X-Netivo-Update-Requested: 1`
  response header, a 5-minute WP-Cron check, or an HMAC-signed wake nudge to
  `/wp-json/netivo-action-logger-mu/v1/remote-update/wake` (with durable,
  cache-independent replay protection via `Update\NonceStore` using atomic
  `INSERT IGNORE` claims in `wp_options` after HMAC verification), pulls the command
  from `GET /api/v1/ingest/plugin-update`, runs `Updater::apply_remote()`, and
  posts the outcome to `POST /api/v1/ingest/plugin-update/report`.
- **Every update attempt is logged**: whether it succeeds or fails, an audit
  event (`system` / `mu_plugin_updated` or `mu_plugin_update_failed`) is sent
  immediately, the same way the "Send test ping" button does, so the
  triggering admin sees right away whether it reached the API, and the event
  shows up in the dashboard like any other action.
- A "Check for updates" button on the status page forces a fresh check,
  bypassing the 12-hour cache.

### Update security

- **Who can apply**: the "Update now" action requires `update_plugins`, file
  modifications to be allowed (`wp_is_file_mod_allowed()`, so `DISALLOW_FILE_MODS`
  blocks it), and, on multisite, a super admin. The button is disabled otherwise.
  Optionally define `NETIVO_ACTION_LOGGER_MU_ALLOWED_USERS` (comma-separated user
  IDs or logins, e.g. `'1,deploy-bot'`) to restrict it further; when defined, only
  those users may apply an update.
- **`Access\Guard` is UI-only**: it hides the screen from users whose email domain
  is not allow-listed, but trusts an unverified email address. It is not an
  authorization boundary; the capability checks and the nonce are.
- **Fail closed**: a release is refused unless it publishes a SHA-256 (or a
  checksum URL), and the zip, checksum and signature URLs must be `https` on
  `github.com`, `objects.githubusercontent.com`, `release-assets.githubusercontent.com`
  or the host of `update_url`. A release requiring a newer PHP or WordPress than
  the site runs is refused.
- **GitHub fallback is opt-in**: it is used only when `update_repo` is set to a
  repository other than the built-in default. Private repositories are not
  supported: the token only authenticates the release metadata call, and assets
  are downloaded anonymously.
- **Ed25519 signatures**: the SHA-256 comes from the same origin as the zip, so
  it only proves integrity. To authenticate releases, sign the zip in CI and ship
  the public key:

  ```php
  // One-time: generate a key pair. Keep the secret key in a CI secret.
  $pair   = sodium_crypto_sign_keypair();
  $public = base64_encode( sodium_crypto_sign_publickey( $pair ) ); // -> Updater::SIGNING_PUBLIC_KEY
  $secret = base64_encode( sodium_crypto_sign_secretkey( $pair ) ); // -> CI secret

  // In CI, after building the zip: sign the raw zip bytes.
  $zip       = file_get_contents( 'netivo-action-logger-mu-vX.Y.Z.zip' );
  $signature = base64_encode( sodium_crypto_sign_detached( $zip, base64_decode( $secret ) ) );
  ```

  Publish the signature either as a `signature` field next to the checksum in the
  manifest's version entry, or as a `<zip-filename>.sig` release asset (base64
  body; also `signature_url` in the manifest). Set the public key in
  `Updater::SIGNING_PUBLIC_KEY` or the `NETIVO_ACTION_LOGGER_MU_SIGNING_KEY`
  constant. While no key is configured (the shipped default) signatures are not
  checked; once a key is configured, every update must carry a valid signature.
## Hooks
| Filter | Purpose |
|---|---|
| `netivo_action_logger_mu_config` | Lowest-priority configuration values |
| `netivo_action_logger_mu_should_log_event` | `(bool $should_log, EventPayload $event, string $context)` — return `false` to skip non-protected events |
| `netivo_action_logger_mu_tracked_post_types` | Post types the content listener logs (default: types with an admin UI or a public front end) |
| `netivo_action_logger_mu_ignored_post_types` | Post types the content listener skips, even when tracked |
| `netivo_action_logger_mu_tracked_options` | Options (name => severity) the settings listener logs |
| `netivo_action_logger_mu_allowed_domains` | Email domains allowed to see this module's admin UI |
| `netivo_action_logger_mu_vitals_should_load` | Return `false` to skip the Web Vitals collector on a front-end request |
| `netivo_action_logger_mu_skip_vitals_for_bot` | `(bool $skip, ?string $bot_slug)` — return `false` to measure Web Vitals for an identified bot |
| `netivo_action_logger_mu_bot_signatures` | Extend or adjust the UA fragment => bot slug map used by `Vitals\BotClassifier` |
| `netivo_action_logger_mu_skip_slow_request_for_bot` | `(bool $skip, ?string $bot_slug)` — return `false` to log non-5xx front-end slow requests for bots |
| `netivo_action_logger_mu_error_log_paths` | `array<string, string>` (`path => source`) — add custom server log files or exclude detected paths in `ErrorLog\FileScanner` |
| `netivo_action_logger_mu_admin_js_errors_should_load` | Return `false` to skip browser JS error capture on a `wp-admin` screen |
| `netivo_action_logger_mu_file_integrity_paths` | Customize file paths hashed by `Security\FileIntegrityMonitor` |
| `netivo_action_logger_mu_allowed_upload_php_paths` | Relative upload paths exempt from suspicious PHP upload detection |
| `netivo_action_logger_mu_allowed_theme_php_paths` | Relative active-theme PHP paths exempt from webshell heuristic alerts (`suspicious_theme_file`) |
| `netivo_action_logger_mu_mail_failed_severity` | Customize severity assigned to `mail_send_failed` events |
| `netivo_action_logger_mu_ignored_http_hosts` | Hostnames excluded from `HttpFailureListener` logging |
| `netivo_action_logger_mu_tracked_rest_4xx_statuses` | REST 4xx status codes logged as warnings (default `[401, 403, 429]`; `404` excluded) |
| `netivo_action_logger_mu_ignored_rest_routes` | REST API route prefixes excluded from `EndpointFailureMonitor` |

## Development
```bash
composer install
composer test           # PHPUnit + Brain Monkey
composer phpstan        # PHPStan level 7
composer lint           # WordPress VIP coding standards
composer compatibility  # PHPCompatibility 8.2 – 8.5
```

`Plugin::VERSION` (in `src/Plugin.php`, mirrored in both files' plugin
headers) must be bumped to match the tag on every release that touches this
package — the self-updater compares it against the update repository's
latest release tag to decide whether an update is available.
