# Yaso permissions

**Granular, per-form access control for Gravity Forms.**

Gravity Forms grants its capabilities site-wide: a user who can view entries can view the entries of *every* form. Yaso permissions adds a rules layer on top, so you decide — form by form — what each role or user may do with forms, entries, notes and add-on feeds, and exactly which entries they can reach.

[![CI](https://github.com/ahrref/yaso-permissions/actions/workflows/ci.yml/badge.svg)](https://github.com/ahrref/yaso-permissions/actions/workflows/ci.yml)
![PHP 8.1+](https://img.shields.io/badge/PHP-8.1%2B-777bb4)
![WordPress 6.6+](https://img.shields.io/badge/WordPress-6.6%2B-21759b)
![License: GPL-2.0-or-later](https://img.shields.io/badge/license-GPL--2.0--or--later-blue)

---

## Highlights

- **Form rules** — target roles or individual users (or everyone *except* them) and set each permission to **Deny**, **Inherit** or **Allow**.
- **Deny always wins** — when several rules apply, any denial beats any allowance, regardless of rule order. Predictable and safe by construction.
- **Entry rules** — let users see *all* entries, or only entries that match conditions on form fields or entry properties (`created_by`, status, payment status…). Use `{current_user}` for "entries I created".
- **Enforced everywhere entries are reachable** — admin screens, entry detail (by ID *and* by position), bulk actions (including background "select all"), print, export, the Gravity Forms REST API v2, Gravity Forms abilities (MCP tools), GravityView and GravityEdit.
- **Cross-form protection** — every entry ID named in a request is verified against the form on screen, closing access paths that Gravity Forms itself does not check (bulk actions, print, REST `include=` and similar).
- **Lock-out proof** — administrators are exempt by default, and holders of `yaso_manage_permissions` are always exempt.
- **Migration** — imports rules saved by *Advanced Permissions for Gravity Forms*, with a dry-run report of every behavioural change before anything is written. Source data is read-only.
- **Operations** — default rules for new forms, rules that follow duplicated forms, a "Check a user" screen, an audit log with CSV export, and "User role" as a Gravity Forms conditional-logic option.
- **Private by default** — no outbound connections, no telemetry. Optional licensed updates can be switched on explicitly.

## Requirements

| Component | Version |
|---|---|
| WordPress | 6.6 or later (tested up to 7.1.5) |
| PHP | 8.1 or later (tested on 8.1 and 8.3) |
| Gravity Forms | 2.9 or later (tested with 3.2.3.1) |

## How rules are evaluated

For a given user, form and permission, Yaso permissions considers every rule on that form that targets the user:

1. If **any** matching rule denies the permission → **denied**.
2. Otherwise, if any matching rule allows it → **allowed**.
3. Otherwise → **inherit**: the user's normal WordPress capability applies.

Entry rules work the same way: a user sees the entries selected by "can see" rules (every entry if there are none), minus anything selected by a "cannot see" rule.

When no single form is involved — menus and lists — a permission is granted if the user holds it on at least one form; lists are then filtered to the forms the user may access. Background requests that need a form but do not name one are refused for restricted users (strict mode, on by default).

## Permissions

| Group | Permissions |
|---|---|
| Form | Preview · Edit fields · Edit settings · Edit notifications · Edit confirmations · Delete · Duplicate |
| Entries | View · Edit · Delete · Export |
| Notes | View · Add and edit |
| Add-ons | Form-settings capabilities of every registered Gravity Forms add-on, discovered automatically |

## Installation

1. Download `yaso-permissions.zip` from the [latest release](https://github.com/ahrref/yaso-permissions/releases/latest).
2. In WordPress, go to **Plugins → Add New → Upload Plugin**, upload the zip and activate it. Gravity Forms must be active.
3. Open **Forms → Yaso permissions**.

### Migrating from Advanced Permissions for Gravity Forms

1. Install Yaso permissions and, under **Settings**, leave **Apply permission rules** off.
2. Open the **Import** tab and review the report: rules to be imported, rules skipped (for example, targets that no longer exist) and any behaviour that changes under deny-wins.
3. Import, then verify individual users on the **Check a user** tab.
4. Switch **Apply permission rules** on, test, and deactivate the old plugin.

## Configuration

| Setting | Default | Purpose |
|---|---|---|
| Apply permission rules | On | Master switch. Off makes Gravity Forms behave as if the plugin were not installed; rules are kept. |
| Apply rules to administrators | Off | Holders of `yaso_manage_permissions` remain exempt either way. |
| Refuse unclear background requests | On | Strict mode for Gravity Forms AJAX requests that do not name a form. |
| User role in conditional logic | On | Adds "User role" to Gravity Forms conditional logic (re-checked on the server). |
| Keep the log (days) | 180 | Audit-log retention. |
| Licensed updates | Off | Enables the optional update client. When off, the plugin makes no outbound connection. |

## Extending

Integrations are self-contained classes registered through a filter, so new ones never require changes to the core.

```php
add_filter( 'yaso_permissions_integrations', function ( array $classes ) {
	$classes[] = My_Integration::class; // Needs static available(): bool and init(): void.
	return $classes;
} );
```

| Filter | Purpose |
|---|---|
| `yaso_permissions_integrations` | Register integration classes. |
| `yaso_permissions_user_is_exempt` | Decide whether a user bypasses all rules. |
| `yaso_permissions_addon_capabilities` | Add or rename add-on capabilities rules can set. |
| `yaso_permissions_formless_ajax_actions` | Allow specific Gravity Forms AJAX actions that legitimately name no form. |

## Development

```bash
composer install
vendor/bin/phpcs                     # WordPress Coding Standards
vendor/bin/phpstan analyse           # static analysis (level 6)

# Disposable test site — never point this at a real site.
# Gravity Forms is commercial and not part of this repository: point YASO_GF_SOURCE at your own copy.
YASO_WP_SOURCE=/path/to/wordpress YASO_GF_SOURCE=/path/to/gravityforms bash tests/local/setup.sh
vendor/bin/phpunit                   # unit and integration tests
python3 tests/e2e/run.py             # HTTP security tests (pip install requests)
npm install --no-save jsdom@24 && node tests/js/editor.test.js

python3 tools/make_pot.py && python3 tools/build_l10n.py   # translations (pip install polib)
```

Continuous integration runs coding standards, static analysis, the test suites and a secret scan on every push. Tests that require Gravity Forms run in CI only when the `GF_ZIP_URL` repository secret provides a private download of it.

### Project layout

```
includes/
  rules/          storage, validation, permission catalog, form lifecycle
  engine/         resolver (deny-wins), entry scope, request context
  enforcement/    capability filter, admin and entry guards
  integrations/   REST API, Gravity Forms abilities, GravityView, GravityEdit, role logic
  admin/          settings screen, per-form Permissions tab, rules editor
  migration/      importer for Advanced Permissions for Gravity Forms
  audit/          audit log
assets/           admin script and styles (DOM-only rendering, RTL-aware)
languages/        POT and Arabic translation
tests/            PHPUnit, end-to-end HTTP tests, jsdom tests, test-site tooling
```

## Contributing

Contributions are welcome — see [CONTRIBUTING.md](CONTRIBUTING.md). Please report security issues privately as described in [SECURITY.md](SECURITY.md) rather than opening a public issue.

## License

Yaso permissions is free software, released under the [GNU General Public License v2.0 or later](LICENSE).
Copyright © mero Tec solution service company.

*Gravity Forms is a trademark of Rocketgenius, Inc. This project is independent and is not affiliated with or endorsed by Rocketgenius or by the authors of Advanced Permissions for Gravity Forms.*
