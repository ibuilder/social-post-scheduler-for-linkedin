# Social Post Scheduler for LinkedIn

[![CI](https://github.com/ibuilder/social-post-scheduler-for-linkedin/actions/workflows/ci.yml/badge.svg)](https://github.com/ibuilder/social-post-scheduler-for-linkedin/actions/workflows/ci.yml)
[![License: GPL v2+](https://img.shields.io/badge/license-GPL--2.0--or--later-blue.svg)](LICENSE)
[![WordPress](https://img.shields.io/badge/WordPress-6.3%2B-21759b.svg)](https://wordpress.org/)
[![PHP](https://img.shields.io/badge/PHP-7.4%20–%208.4-777bb4.svg)](https://www.php.net/)

A WordPress plugin that publishes your posts to a LinkedIn organization page when they go live — with a durable retry queue, a real log table, and diagnostics you can actually debug from.

**Documentation:** <https://ibuilder.github.io/social-post-scheduler-for-linkedin/>

---

## What it does

WordPress stays the scheduler of record. When a scheduled post transitions to `publish`, the plugin queues a background job and calls the LinkedIn Posts API from that job — so a slow or failing LinkedIn never blocks or delays publishing on your site.

1. Connect the site to a LinkedIn app over OAuth 2.0.
2. Choose which post types are eligible and whether sharing is on by default.
3. Authors tick a box (or accept the default) in the editor sidebar.
4. The post publishes; a background job sends it to LinkedIn.
5. Every attempt is logged with HTTP status, response detail, and retry count.

## Requirements

| | |
|---|---|
| WordPress | 6.3 or newer |
| PHP | 7.4 – 8.4 |
| LinkedIn | An app with the **Community Management API** product approved for the `w_organization_social` scope |
| Permalinks | Any setting **other than Plain** — see [why](#permalinks) |

> **LinkedIn access is not open by default.** You must create an app in the LinkedIn Developer Portal, add the Community Management API product, and pass LinkedIn's review before the posting scope becomes available. This plugin cannot bypass that process.

## Install

Download the latest release zip and upload it via **Plugins → Add New → Upload Plugin**, or clone into your plugins directory:

```bash
git clone https://github.com/ibuilder/social-post-scheduler-for-linkedin.git
cp -r social-post-scheduler-for-linkedin/social-post-scheduler-for-linkedin /path/to/wp-content/plugins/
```

The plugin has **no runtime dependencies** — no Composer vendor directory ships with it.

## Quick start

1. Activate the plugin, then open **LinkedIn → Settings**.
2. Copy the redirect URL shown on that screen and register it verbatim in your LinkedIn app.
3. Enter the Client ID and Client Secret, save, then **Connect to LinkedIn**.
4. Enter the organization URN of the page you publish to (a bare page ID also works).
5. Confirm with **Test connection**, then **Send test post** — it posts with `feedDistribution: NONE`, so it will not reach followers' feeds.

To keep credentials out of the database entirely, define them in `wp-config.php` instead:

```php
define( 'WPLS_CLIENT_ID',     'your-client-id' );
define( 'WPLS_CLIENT_SECRET', 'your-client-secret' );
```

## Reliability

- **Exponential backoff** on transient failures: 5 minutes → 30 minutes → 2 hours → 12 hours.
- **No blind retries.** Rejected payloads and auth failures are never retried on a timer, because they need a human to change something first.
- **`Retry-After` is honoured** when LinkedIn asks for a longer wait than the default backoff.
- **Duplicate publishing is guarded at three levels** — a content hash stops a repeated status transition from queueing twice; a per-post lock stops two workers overlapping; the stored post URN is re-checked immediately before every send. With a persistent object cache the lock uses an atomic add. Without one it is read-then-write and best effort, which is why the stored URN is the real backstop.
- **Action Scheduler** is used automatically when another plugin provides it; otherwise WP-Cron.

## Security

- Client secret, access token, and refresh token are **encrypted at rest with AES-256-GCM**, keyed by HKDF from your site's authentication salts (or a `WPLS_ENCRYPTION_KEY` constant).
- Secrets are stored with **autoloading disabled** and are never rendered into HTML.
- Every admin action is behind a **capability check and a nonce**.
- The OAuth `state` value is **single use**, bound to the administrator who started the flow, and expires after 15 minutes.
- Rotated salts are **detected**, not ignored: the UI tells you a stored secret can no longer be decrypted rather than silently failing.

Full detail: [Security model](https://ibuilder.github.io/social-post-scheduler-for-linkedin/security).

## External services

This plugin connects to the **LinkedIn API**, provided by LinkedIn Corporation. That is its entire purpose, and it is the only external service contacted.

It contacts LinkedIn **only in response to a deliberate action** — connecting the account, testing the connection, publishing a post that was explicitly enabled for sharing, or refreshing a token that is about to expire. Nothing is sent on activation, on a page load, or on any schedule of the plugin's own choosing. If the site is never connected, the plugin never contacts LinkedIn at all.

**Sent during connection** (to `www.linkedin.com`): your app's client ID and secret, the authorisation code, and the redirect URL.
**Sent when publishing** (to `api.linkedin.com`): post title, excerpt or generated summary, permalink, hashtags, the organization URN, and the access token.

No visitor data, site analytics, or usage statistics are transmitted — to LinkedIn or to anyone else. Nothing is sent to the plugin author.

LinkedIn's [API terms of use](https://www.linkedin.com/legal/l/api-terms-of-use) · [privacy policy](https://www.linkedin.com/legal/privacy-policy) · [user agreement](https://www.linkedin.com/legal/user-agreement)

## Extending

Ten filters and two actions, documented in the [hooks reference](https://ibuilder.github.io/social-post-scheduler-for-linkedin/hooks):

```php
// Route different categories to different LinkedIn pages.
add_filter( 'wpls_linkedin_author', function ( $urn, $post ) {
    return has_category( 'engineering', $post ) ? 'urn:li:organization:111' : $urn;
}, 10, 2 );

// Add UTM parameters to the shared link.
add_filter( 'wpls_share_url', function ( $url ) {
    return add_query_arg( 'utm_source', 'linkedin', $url );
} );
```

## WP-CLI

```bash
wp wpls status                                    # connection, queue backend, cron health
wp wpls test-connection
wp wpls publish <post_id> [--force]
wp wpls resend-failures [--limit=<n>] [--dry-run]
wp wpls prune-logs [--days=<n>]
```

## Development

```bash
composer install          # PHPCS, WPCS, PHPCompatibility, PHPUnit
composer run lint         # PHPCS: WordPress + Docs + Extra + PHPCompatibilityWP
composer run lint:fix     # phpcbf
composer run test         # PHPUnit against a real WordPress install
```

The test suite runs against a real WordPress install rather than mocks, with LinkedIn stubbed at the `pre_http_request` layer. Point it anywhere:

```bash
WPLS_WP_ROOT=/path/to/wordpress vendor/bin/phpunit
```

Verified against **Plugin Check** across all categories including runtime checks:

```bash
wp plugin check social-post-scheduler-for-linkedin \
  --require=./wp-content/plugins/plugin-check/cli.php \
  --categories=general,plugin_repo,security,performance,accessibility \
  --include-experimental
```

See [Contributing](CONTRIBUTING.md) for the full local setup.

## Project layout

```
social-post-scheduler-for-linkedin/   the distributable plugin — no dev files inside
├── src/Admin/                        settings, meta box, logs, notices
├── src/Auth/                         OAuth controller, token store
├── src/LinkedIn/                     API client, payload builder, publisher
├── src/Scheduler/                    transition hooks, retry queue
├── src/Storage/                      options, post meta, schema, log repository
├── src/Support/                      crypto, logger, sanitizer
└── src/CLI/                          WP-CLI commands

docs/                                 GitHub Pages documentation
tests/                                PHPUnit integration suite
```

Dev tooling lives at the repository root so the plugin folder stays a clean distributable.

## Permalinks

The OAuth callback is a REST route. On sites using **Plain** permalinks, `rest_url()` falls back to `?rest_route=…`, and LinkedIn discards the query string from redirect URLs registered in the developer portal — so the handshake can never match. The settings screen detects this and tells you. Use any permalink setting other than Plain.

## Roadmap

- [ ] Featured image upload via the Images API (LinkedIn requires assets to be uploaded before they can be referenced)
- [ ] Per-category commentary templates
- [ ] Multiple LinkedIn organizations per site
- [ ] Rate-limit aware throttling
- [ ] Analytics pull-back for published posts

## Status

The plugin passes Plugin Check with zero findings, PHPCS with zero errors and warnings, and 84 integration tests. **The live LinkedIn API has not been exercised** — every test stubs HTTP. The payload shape, headers, and error mapping follow the current Posts API documentation, but first contact with the real service needs an approved LinkedIn app.

## License

[GPL-2.0-or-later](LICENSE).

This project is not affiliated with, endorsed by, or sponsored by LinkedIn Corporation. "LinkedIn" is a trademark of LinkedIn Corporation.
