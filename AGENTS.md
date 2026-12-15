# packages/wp-mu-plugin: agent guide

Theme-independent must-use plugin with the same capture and delivery as `packages/wp-module`, plus restricted admin access and on-request self-update from GitHub releases. Guide: [docs/packages/wp-mu-plugin.md](../../docs/packages/wp-mu-plugin.md).

## Stack

PHP 8.2 – 8.5, WordPress 6.3+, no `netivo/wp-core` dependency, Composer (development only), PHPUnit with Brain Monkey, PHPStan, PHP_CodeSniffer (WordPress VIP standards, PHPCompatibility).

## Rules

- Same PHP rules as `packages/wp-module`: PHP 8.5 style that still runs on 8.2 (`composer compatibility`), PHPDoc on every class and method, a unit test per listener, redaction before sending, never break the site.
- Pure WordPress: no Composer autoloader at runtime and no dependency on a theme. The plugin loads through `netivo-action-logger-mu-loader.php` placed directly in `wp-content/mu-plugins/`.
- Every new file in `src/` needs a `require_once` in `netivo-action-logger-mu.php`, after the classes it depends on. The tests use Composer's autoloader, so only `tests/BootstrapTest.php` catches a missing entry.
- Configuration is read-only: `NETIVO_ACTION_LOGGER_MU_*` constants and the `netivo_action_logger_mu_config` filter. Hooks and options use the `netivo_action_logger_mu_` prefix and the queue table is `{prefix}nt_mu_action_log_queue`, so both packages can coexist.
- The admin UI (status page, entry in the must-use list) is limited to users on allowed email domains (`src/Access/`, filter `netivo_action_logger_mu_allowed_domains`).
- Self-update (`src/Update/`): checks the latest release when an allowed user visits Plugins or the status page and installs only on an explicit wp-admin click or a superadmin-triggered dashboard remote update (`RemoteUpdater` pull-verified flow, gated by `NETIVO_ACTION_LOGGER_MU_REMOTE_UPDATE` and `wp_is_file_mod_allowed`), never unprompted from cron. Verify the checksum, and the Ed25519 signature when a signing key is configured. Every update attempt is logged as an audit event.
- The release zip is assembled file by file in `split-wp-mu-plugin.yml` (loader, plugin file, `README.md`, `src/`, `views/`, `assets/`). A new runtime directory must be added there too.
- Port fixes shared with `packages/wp-module` to both packages.
- New constants, filters or behaviours go into `README.md`.

## Layout

- `netivo-action-logger-mu.php`: plugin file. `netivo-action-logger-mu-loader.php`: loader copied to `mu-plugins/`.
- `src/Plugin.php`, `src/Config.php`: bootstrap and configuration.
- `src/Listeners/`, `src/Payload/`, `src/Transport/`, `src/ErrorLog/`, `src/Vitals/`: as in `wp-module`.
- `src/Access/`, `src/Admin/`, `src/Update/`, `src/Cli/`, `views/`: access control, status page, self-update, WP-CLI, templates.

## Commands

```bash
cd packages/wp-mu-plugin
composer install
composer test           # PHPUnit + Brain Monkey
composer phpstan        # PHPStan
composer lint           # WordPress VIP coding standards
composer compatibility  # PHPCompatibility 8.2 – 8.5
```
