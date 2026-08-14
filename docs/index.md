---
title: Overview
---

# Social Post Scheduler for LinkedIn

Publishes your WordPress posts to a LinkedIn organization page when they go live — with a durable retry queue, encrypted credentials, and diagnostics you can actually debug from.

[View on GitHub](https://github.com/ibuilder/social-post-scheduler-for-linkedin){: .btn }

---

## Documentation

| Guide | What it covers |
|---|---|
| [Installation](installation) | Creating the LinkedIn app, connecting the site, first test post |
| [Configuration](configuration) | Every setting, `wp-config.php` constants, commentary templates |
| [Hooks reference](hooks) | All ten filters and two actions, with working examples |
| [WP-CLI](wp-cli) | Every command and flag |
| [Troubleshooting](troubleshooting) | Why nothing published, and how to find out |
| [Architecture](architecture) | How the queue, retry policy, and idempotency actually work |
| [Security model](security) | Credential storage, OAuth hardening, threat notes |

---

## The core idea

WordPress stays the scheduler of record. The plugin does **not** ask LinkedIn to hold a future publish time — it publishes at the moment your post goes live.

```
Post transitions to "publish"
        │
        ▼
  Eligibility checks ──► not eligible ──► stop
        │
        ▼
  Queue a background job          (editor's save request ends here)
        │
        ▼
  Worker: WP-Cron or Action Scheduler
        │
        ▼
  Preconditions ──► fail ──► logged, no retry if permanent
        │
        ▼
  POST /rest/posts ──► 2xx ──► store URN, done
        │
        └──► 429 / 5xx / network ──► backoff 5m → 30m → 2h → 12h
        └──► 400 / 401 / 403 / 422 ──► logged, needs an administrator
```

The API call never happens inline during the editor's save request. A slow or failing LinkedIn cannot block or delay publishing on your site.

---

## Requirements

| | |
|---|---|
| WordPress | 6.3 or newer |
| PHP | 7.4 – 8.4 |
| LinkedIn | An app with the **Community Management API** product approved for `w_organization_social` |
| Permalinks | Any setting other than **Plain** |

LinkedIn does not grant posting access by default. You must create an app, add the Community Management API product, and complete LinkedIn's review. See [Installation](installation).

---

## Current status

- Plugin Check: **zero findings** across all categories, including runtime checks
- PHPCS (WordPress + Docs + Extra + PHPCompatibilityWP 7.4–8.4): **zero errors, zero warnings**
- **84 integration tests**, 285 assertions, run against a real WordPress install

**One caveat worth stating plainly:** the live LinkedIn API has never been contacted. Every test stubs HTTP at the `pre_http_request` layer. The payload shape, headers, and error mapping follow the current Posts API documentation, but first contact with the real service requires an approved LinkedIn app.
