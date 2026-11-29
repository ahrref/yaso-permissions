# Contributing to Yaso permissions

Thank you for helping improve Yaso permissions. This guide explains how to propose changes.

## Ground rules

- **Security first.** This plugin decides who can see personal data. Every change must keep the plugin fail-closed: when in doubt, refuse. Report vulnerabilities privately (see [SECURITY.md](SECURITY.md)).
- **Deny wins.** Do not introduce behaviour where an allowance can override a denial.
- **No outbound connections** except the optional, opt-in update client.
- **Original code only.** Do not copy code from Gravity Forms, its add-ons or other commercial plugins. Gravity Forms itself must never be committed.

## Workflow

1. Open an issue describing the problem or the feature before starting larger work.
2. Fork the repository and create a branch from `main` (`fix/…`, `feat/…`).
3. Make focused commits with clear messages.
4. Run the checks below and make sure they pass.
5. Open a pull request against `main`, describing what changed, why, and how you tested it.

## Required checks

```bash
composer install
vendor/bin/phpcs
vendor/bin/phpstan analyse
YASO_WP_SOURCE=/path/to/wordpress YASO_GF_SOURCE=/path/to/gravityforms bash tests/local/setup.sh
vendor/bin/phpunit
python3 tests/e2e/run.py
```

## Coding standards

- WordPress Coding Standards (enforced by PHPCS) and PHP 8.1 compatibility.
- PHPStan level 6 with no new errors.
- Every new enforcement point needs a test proving that the forbidden case is refused **and** the legitimate case still works.
- Escape all output, check a capability and a nonce on every action, and use `$wpdb->prepare()` for every query.
- User-facing strings use the `yaso-permissions` text domain. Run `python3 tools/make_pot.py` and add Arabic translations to `tools/ar.py` (CI fails if a translation is missing).
- Prefix globals with `yaso` and keep classes under the `Yaso\Permissions` namespace.

## Adding an integration

Create a class under `includes/integrations/` with static `available(): bool` and `init(): void`, register it in `Plugin::integrations()` (or through the `yaso_permissions_integrations` filter from another plugin), and add tests.

## License

By contributing, you agree that your contributions are licensed under the GPL-2.0-or-later license of this project.
