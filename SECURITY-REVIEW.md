# Security Review Summary

- **Review date:** 2026-12-05
- **Project branch:** `project-brave-merge`
- **Review type:** Read-only code and configuration review; no exploit payloads or intrusive tests were run.

## Findings

| # | Severity | File | Lines | Vulnerability | Confidence |
|---|----------|------|-------|---------------|------------|
| 1 | 🟡 MEDIUM | [package.json](package.json), local `.env` (ignored), [config/app.php](config/app.php) | `package.json:8`; `.env` debug setting; `config/app.php:42` | The `dev:full` command binds Laravel's development server to all network interfaces. The local environment has debug mode enabled, so reachable devices on a shared or untrusted network may access the development app and detailed error traces while it is running. This is a conditional development-only exposure; production use of this command was not established. | 8/10 |

**Recommended mitigation:** Bind the development server to `127.0.0.1` by default and make LAN access an explicit opt-in for trusted networks. Keep `APP_DEBUG=false` on any shared or deployed instance, and do not use Laravel's development server in production.

## Positive controls observed

- Sticker PDF routes require authentication and asset-sticker permissions.
- Public QR routes use Laravel's signed middleware.
- The public asset card returns a limited set of identification fields and excludes financial details.
- Image responses allow only supported image MIME types and set `X-Content-Type-Options: nosniff`.
- Asset photo uploads have image-type and size validation.
- The React asset card renders asset fields as text rather than injecting HTML.

## Residual design note

QR links are non-expiring. Anyone who can scan or copy a sticker can access its public asset photo and the identification fields shown on the card. This is consistent with the sticker design, but the signature is not a revocation mechanism.

## Scope and limitations

This review did not verify production environment variables, TLS, firewall rules, network exposure, or reverse-proxy settings. It is not a penetration test and does not establish that production is exposed or that the project is free of vulnerabilities outside the inspected scope.
