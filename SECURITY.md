# Security

## Reporting

Please report vulnerabilities privately through GitHub's **Report a vulnerability** button on the repository's **Security** tab (private vulnerability reporting), or contact the maintainer, mero Tec, via https://mero.pw/. Do not open a public issue for security problems.

Include the affected version, steps to reproduce and the impact. You will receive an acknowledgement, and a fix will be released as soon as it is verified.

## Supported versions

Security fixes are provided for the latest release.

## Design

- **Fail closed.** A form-level permission requested without a form on a Gravity Forms background request is refused for restricted users (strict mode, on by default). An entry that does not belong to the form named by the request is refused. Malformed stored rules grant nothing; malformed entry rules hide entries.
- **Deny wins.** When several rules apply to a user, any denial beats any allowance.
- **No lock-out.** Holders of `yaso_manage_permissions` (administrators on activation) and network super admins are never restricted. Administrators are exempt unless "apply rules to administrators" is switched on.
- **Every request entry point is checked:** capability checks (`user_has_cap`), admin screens before Gravity Forms processes them, background requests, print, export, REST API v2 (before permission callbacks, plus a filter on collections), Gravity Forms abilities, GravityView and GravityEdit.
- **Admin forms:** capability check and nonce on every action; rules arrive as one JSON field validated against a strict schema (registered roles, existing users, known permissions, the form's own fields, size limits). Invalid input changes nothing.
- **Output:** escaped on output; the rules editor builds the interface with DOM methods only (no HTML from data). CSV export neutralizes spreadsheet formulas.
- **User search** for the editor: managers only, nonce, 60 requests per minute, never returns e-mail addresses.
- **Data:** the audit log stores who changed which rules and when; no IP addresses, e-mail addresses or secrets. Uninstall removes tables, options, the capability (from roles and individual users) and schedules.
- **No outside connection** unless licensed updates are switched on (ahm.mero.pw; signed licence tokens, SHA-256-checked packages).

## Known limits

- REST requests for entries of several forms at once leave out forms limited by entry rules; ask for one form at a time.
- Gravity Forms abilities that search or count many entries are refused for users limited by entry rules on those forms; reading single entries works.
- GravityView and GravityEdit integration follows their public filters; verify on a staging copy after updating those plugins.
