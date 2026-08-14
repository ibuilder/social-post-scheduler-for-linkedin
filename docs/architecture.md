---
title: Architecture
---

# Architecture

[← Back to overview](./)

---

## Layers

```
Admin/       WordPress-facing UI. Knows about screens, nonces, capabilities.
Scheduler/   Decides when work happens. Knows about hooks and cron.
LinkedIn/    Speaks HTTP to LinkedIn. Knows nothing about WordPress hooks.
Storage/     Options, post meta, custom table.
Support/     Crypto, logging, sanitisation.
CLI/         WP-CLI surface.
```

The important boundary is between `Scheduler/` and `LinkedIn/`. Payload construction has no hook logic in it, which is why it can be unit tested directly and reused later for media posts or reshares.

Classes are namespaced under `WPLS\` and loaded by a hand-rolled PSR-4 autoloader, so the plugin ships without a `vendor/` directory and stays reviewable as plain source. The autoloader rejects any class name that is not a plain sequence of PHP identifiers, so a crafted name can never traverse outside `src/`.

---

## The publish path

```
transition_post_status
        │
        ▼
Hooks::on_transition_post_status
        │  new = publish, old ≠ publish
        │  not an autosave or revision
        │  post type eligible
        │  not password protected
        │  per-post opt in (or site default)
        │  no stored URN
        │  wpls_should_queue_post filter
        ▼
RetryQueue::enqueue          ← schedule FIRST
        │
        ├─ failed  → log error, leave post re-queueable, stop
        │
        ▼ scheduled
write dedupe hash + queue state
        │
        ▼  (editor's request ends here)
        ⋮
WP-Cron or Action Scheduler fires
        │
        ▼
Publisher::publish
        │  post exists and is published
        │  no stored URN, unless forced
        │  author URN configured
        │  token usable (refreshing if needed and possible)
        │  acquire per-post lock
        ▼
PostBuilder::build_link_payload
        │
        ▼
Client::create_post  →  POST /rest/posts
        │
        ├─ 2xx → store URN from x-restli-id, log success
        └─ error → classify, log, hand to RetryQueue::maybe_retry
```

### Why scheduling happens before the dedupe write

The dedupe hash marks a revision as handled. Writing it before the job is confirmed scheduled meant a failed schedule left the post permanently un-queueable, with nothing to show for it — one plugin short-circuiting `pre_schedule_event` was enough. Order matters, and the failure is now logged.

---

## Error classification

`Client::classify()` maps HTTP status onto a small set of kinds, so calling code never needs to know LinkedIn's status table:

| Status | Kind | Retried? |
|---|---|---|
| 401, 403 | `auth` | No — needs an administrator |
| 404 | `not_found` | No |
| 400, 422, other 4xx | `validation` | No — retrying an invalid payload just fails again |
| 429 | `rate_limit` | Yes |
| 409, 5xx | `server` | Yes — LinkedIn documents 409 as safe to retry |
| transport failure | `network` | Yes |

Backoff is 5 minutes → 30 minutes → 2 hours → 12 hours, five attempts including the first. A `Retry-After` header wins when it asks for longer. Both the schedule and the ceiling are filterable.

---

## Idempotency

Three independent guards, because none is sufficient alone:

**1. Dedupe hash** — `sha256(post ID | permalink | modified time)`, stored in post meta. Stops a repeated status transition from queueing the same revision twice.

**2. Per-post lock** — held for the duration of an attempt. With a persistent object cache this uses `wp_cache_add()`, whose ADD is atomic on Redis and Memcached, so two workers cannot both win. Without one it degrades to a transient, which is read-then-write and therefore best effort.

**3. Stored URN** — checked immediately before every send and written immediately after success. This is the real backstop when the lock is best effort.

Action Scheduler, when present, adds a fourth layer: its job claiming is atomic.

---

## The log table

`{prefix}wpls_logs`, created with `dbDelta` and versioned independently of the plugin version so migrations re-run on update.

```sql
id bigint unsigned PK
post_id bigint unsigned        KEY
action varchar(50)
status varchar(20)             KEY
level varchar(10)
http_code smallint unsigned
message text                   truncated to 1000 chars
context longtext               JSON, truncated to 60000 chars
linkedin_urn varchar(255)
retry_count int
scheduled_at / queued_at / requested_at datetime
duration_ms int unsigned
created_at datetime            KEY
                               KEY (post_id, status)
```

A custom table rather than options or post meta: logging volume on a busy editorial site would bloat the autoloaded option cache. Every access goes through `$wpdb->prepare()`; the only interpolated fragments are the table name (from `$wpdb->prefix`) and column names validated against allow-lists.

There is no object-cache layer on these queries. The table is written from both web requests and cron workers, and a cache would not stay coherent between them.

---

## Token lifecycle

```
Connect  →  authorization code  →  access token (+ refresh token, if the app has one)
                                        │
                    ┌───────────────────┴───────────────────┐
                    ▼                                       ▼
        refresh token available                 no refresh token
                    │                                       │
        auto-refresh within 3 days              warn admin from 7 days out
        of expiry, guarded by a lock            reconnect manually
```

Lifetimes are read from LinkedIn's response, never assumed — LinkedIn has changed them before, and only tells approved partners about programmatic refresh at all. A response that omits `refresh_token` does **not** clear a stored one, so a partial response cannot silently downgrade the site to manual reconnects. A refresh token that LinkedIn rejects *is* cleared, so the UI stops promising a refresh that cannot happen.

---

## Secrets at rest

AES-256-GCM via OpenSSL. The key is derived with HKDF-SHA256 from `WPLS_ENCRYPTION_KEY` when defined, otherwise from the concatenated WordPress auth salts.

Ciphertext is versioned and self-describing: `wpls1:` + base64(IV ‖ tag ‖ ciphertext). Values without that prefix are returned unchanged, so upgrading from a plaintext install works. A tag that fails to verify returns an empty string rather than garbage.

If the platform cannot provide authenticated encryption, the class reports that and stores values verbatim — so the admin UI can warn rather than pretend secrets are protected.

Salt rotation is detected: a stored value that is present but no longer decryptable is reported as such, instead of the UI claiming a secret is stored while every publish fails.

---

## Why not `the_content`

Excerpt generation renders blocks with `do_blocks()` and strips shortcodes, rather than applying the `the_content` filter.

That filter belongs to the theme and other plugins. Running it outside the loop, for a post that is not being displayed, invites injected adverts, related-post markup, lazy-load rewriting, and in the worst case recursion back into this builder. The output is going to be flattened to plain text anyway.

---

## Testing strategy

The suite runs against a **real WordPress install**, not mocks. LinkedIn is stubbed at the `pre_http_request` layer, which is the same seam WordPress itself uses — so the whole stack below it, including `wp_remote_request` argument handling, is genuinely exercised.

84 tests across six files:

| File | Covers |
|---|---|
| `SanitizationTest` | Every settings callback, URN and version validation, secret encryption |
| `QueueTest` | Which transitions queue and which do not, dedupe, filters |
| `PayloadTest` | Template rendering, markup flattening, hashtags, API schema |
| `RetryTest` | Status→kind mapping, backoff growth, `Retry-After`, attempt ceiling |
| `PublishingTest` | End-to-end publish, idempotency, locks, OAuth state, token storage |
| `DiagnosticsTest` | Failures that previously left no trace |

`DiagnosticsTest` exists because four defects passed every linter and only surfaced under direct probing. Regression coverage for silent failures is worth more than coverage of the happy path.
