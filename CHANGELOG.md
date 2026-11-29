# Changelog

## 1.0.0 — 2026-11-29

First release.

- Per-form permissions for Gravity Forms by role or user (is / everyone except), with three states per permission: deny, inherit, allow. **Deny always wins**, whatever the rule order.
- Permissions: preview, edit fields, edit settings, edit notifications, edit confirmations, delete, duplicate; view, edit, delete and export entries; view and edit notes; add-on feed/settings capabilities (discovered automatically).
- Entry rules: "can see" / "cannot see" all entries or entries matching all/any conditions (form fields or entry properties, `{current_user}` token).
- Enforced on: Gravity Forms screens (lists, entry detail by ID or position, bulk actions including background "select all", print, export, form list actions), REST API v2, Gravity Forms abilities (MCP tools), GravityView (Views and Edit Entry), GravityEdit.
- Entry IDs named by a request are checked against the form on screen (closes cross-form access through bulk actions, print, REST `include=` and similar).
- Default rules for new forms; rules follow duplicated forms and are removed with deleted forms.
- "User role" in Gravity Forms conditional logic (checked again on the server).
- Importer for rules saved by "Advanced Permissions for Gravity Forms" with a dry-run report of every behaviour change under deny-wins; old data is only read.
- "Check a user" screen, audit log with CSV export, Arabic translation, RTL-friendly admin.
- Optional licensed updates through AHM (off by default; no outside connection otherwise).
