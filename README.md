# Yaso permissions

Per-form permissions for **Gravity Forms**. Decide, form by form, what each role or user may do with forms, entries, notes and add-on feeds — and which entries they can reach. **Deny always wins.**

[العربية](README.ar.md)

- WordPress 6.6+, PHP 8.1+, Gravity Forms 2.9+ (tested with WordPress 7.1.5, Gravity Forms 3.2.3.1, PHP 8.3)
- License: GPL-2.0-or-later · © mero Tec solution service company

## Features

| Area | What you get |
|---|---|
| Form rules | Target roles or users (or everyone except them). For each permission: **Deny / Inherit / Allow**. |
| Permissions | Preview, edit fields, edit settings, edit notifications, edit confirmations, delete, duplicate; view/edit/delete/export entries; view/edit notes; add-on feed and settings capabilities (found automatically). |
| Entry rules | Users **can** or **cannot** see all entries, or entries matching all/any conditions on form fields or entry details (`created_by`, status, payment status…). Use `{current_user}` for "entries I created". |
| Where it applies | Forms list, form switcher, admin bar, entries list, entry detail (by ID and by position), bulk actions (including background "select all"), print, export, REST API v2, Gravity Forms abilities (MCP tools), GravityView, GravityEdit. |
| Defaults | Default form rules copied to forms created in the form editor; rules follow duplicated forms and are deleted with deleted forms. |
| Conditional logic | "User role" as a conditional-logic option for fields, notifications and confirmations (re-checked on the server). |
| Import | Reads rules saved by *Advanced Permissions for Gravity Forms*, shows every change under "deny wins" before importing, never changes the old data. |
| Tools | "Check a user" screen, audit log with CSV export, Arabic translation, RTL-friendly screens. |
| Updates | Optional licensed updates through AHM (ahm.mero.pw). Off by default: no outside connection at all. |

## How rules combine

For a user, a form and a permission, every rule of the form that targets the user counts:
any **deny** → denied; else any **allow** → allowed; else **inherit** (the user's normal capability).
Entry rules: users see the entries selected by "can see" rules (all entries if there is none), minus anything selected by a "cannot see" rule.

Administrators are exempt unless *Apply rules to administrators* is on. Users with `yaso_manage_permissions` (given to administrators on activation) are always exempt.

## Install

1. Upload `yaso-permissions.zip` in **Plugins → Add New → Upload** and activate (Gravity Forms must be active).
2. Open **Forms → Yaso permissions**. To migrate, use the **Import** tab: read the report, then import.
3. Set rules per form in **Form settings → Permissions**, and check a user in **Check a user**.
4. When everything matches, deactivate the old permissions plugin.

## Development

```bash
composer install
vendor/bin/phpcs && vendor/bin/phpstan analyse
# Throw-away test site (never a real site). Gravity Forms is commercial: point YASO_GF_SOURCE at your copy.
YASO_WP_SOURCE=/path/to/wordpress YASO_GF_SOURCE=/path/to/gravityforms bash tests/local/setup.sh
vendor/bin/phpunit
python3 tests/e2e/run.py            # pip install requests
npm install --no-save jsdom@24 && node tests/js/editor.test.js
python3 tools/make_pot.py && python3 tools/build_l10n.py   # pip install polib
```

Extend: add an integration class with `available()` and `init()` and register it with the `yaso_permissions_integrations` filter. Other filters: `yaso_permissions_user_is_exempt`, `yaso_permissions_addon_capabilities`, `yaso_permissions_formless_ajax_actions`.

See [SECURITY.md](SECURITY.md) and [CHANGELOG.md](CHANGELOG.md).
