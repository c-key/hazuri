# Changelog

## Unreleased — V1

- Bearer-authenticated API for collecting URIs. New submissions are queued on disk before SQLite import; exact duplicates are rejected without querying SQLite.
- CLI import for cron with an exclusive lock, retries, quarantine for invalid files and rotation across collections.
- Per-collection SQLite storage, transactional schema initialization and migration of recognized legacy schemas.
- Read-only collection page with literal search, pagination and plain-text URI display. Accepts `mailto:`, `tel:` and `urn:` in addition to supported URLs.
- Versioned Composer dependencies and automated Classic, London-style and integration tests. A GitHub Actions workflow runs the HTTP smoke test and Chromium acceptance on desktop and mobile widths.
- [Shared-hosting guide](docs/hosting.md) for installation, cron, backup and restore.

This entry remains unreleased until the [V1 release checks](docs/v1.md#freigabekriterien) are met.
