# Changelog

All notable changes to this project are documented here.

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

Nothing yet.

## [1.0.0] — 2026-08-14

Initial release.

### Added

- OAuth 2.0 authorization code flow against a LinkedIn organization page, with a single-use, user-bound, 15-minute `state` value.
- Automatic publishing when a scheduled post transitions to `publish`, via a background job rather than an inline API call.
- Background queue using Action Scheduler when available, falling back to WP-Cron.
- Exponential backoff on transient failures — 5 minutes, 30 minutes, 2 hours, 12 hours — honouring `Retry-After` when LinkedIn asks for longer.
- Typed error classification (`auth`, `validation`, `rate_limit`, `server`, `network`, `not_found`) so permanent failures are never retried on a timer.
- Per-post controls: opt in, commentary override, excerpt preference, hashtags, and a manual "Post now to LinkedIn" action.
- Commentary templates with eight tokens, and a `wpls_template_tokens` filter for adding more.
- Custom log table with filtering, search, pagination, bulk resend, and daily pruning.
- AES-256-GCM encryption at rest for the client secret, access token, and refresh token, keyed by HKDF from the site's salts or `WPLS_ENCRYPTION_KEY`.
- `WPLS_CLIENT_ID` and `WPLS_CLIENT_SECRET` constants for keeping credentials out of the database.
- Ten filters and two actions for extension.
- WP-CLI commands: `status`, `test-connection`, `publish`, `resend-failures`, `prune-logs`.
- Multisite support, including provisioning of newly created sites.
- Complete uninstall cleanup — options, transients, post meta, log table, and scheduled jobs.
- 84 integration tests running against a real WordPress install.

### Notes

- LinkedIn access tokens last 60 days. Programmatic refresh tokens are only issued to approved Marketing Developer Platform partners; when one is unavailable the plugin warns in the admin from seven days before expiry.
- Article posts are sent with an explicit title and description because the Posts API does not scrape the target URL. Featured image upload requires the Images API asset flow and is planned for a later release.
- The OAuth callback is a REST route, so sites using Plain permalinks must change that setting — LinkedIn discards the query string from registered redirect URLs. The settings screen detects and reports this.

### Development history

Four defects were found by direct probing after the plugin already passed Plugin Check and PHPCS cleanly. They are recorded here because each was a silent failure:

- Precondition failures — not connected, no organization URN, empty commentary — never reached the log table, leaving the Logs screen empty for the most common real-world problems.
- The dedupe hash was written before the job was confirmed scheduled, so a failed schedule left a post permanently un-queueable with nothing logged.
- `RetryQueue::enqueue()` marked posts as `queued` before scheduling succeeded, so a post whose job never scheduled read "Queued" indefinitely.
- A rotated `wp-config.php` salt left the settings screen reporting "A client secret is stored" while every publish failed, because the ciphertext was present but no longer decryptable.

[Unreleased]: https://github.com/ibuilder/social-post-scheduler-for-linkedin/compare/v1.0.0...HEAD
[1.0.0]: https://github.com/ibuilder/social-post-scheduler-for-linkedin/releases/tag/v1.0.0
