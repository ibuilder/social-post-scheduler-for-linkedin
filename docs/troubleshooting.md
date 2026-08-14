---
title: Troubleshooting
---

# Troubleshooting

[← Back to overview](./)

**Start at LinkedIn → Logs.** Every attempt is recorded there with the HTTP status code, the error LinkedIn returned, and the retry count. Failures that never reached the API — no organization configured, not connected, unencodable payload — are recorded too.

If the Logs screen is empty, the post was never queued. Jump to [Nothing is queued](#nothing-is-queued).

---

## Nothing is queued

The post published in WordPress but no log row appeared.

**Is the post type eligible?** **LinkedIn → Settings → Post types**. Only listed types are considered.

**Did the post opt in?** The LinkedIn box in the editor. With no stored preference, the site default applies — and it is **off** unless you turned it on.

**Was it already sent?** A post with a stored URN is not queued again. Check `_wpls_linkedin_urn`, or use **Post to LinkedIn again** on the editor screen.

**Is it password protected?** Those are skipped deliberately — LinkedIn would only see a login wall.

**Did it transition from `publish` to `publish`?** Editing an already-published post does not re-queue it. Only the first transition into `publish` counts.

**Is a filter vetoing it?** Anything hooked to `wpls_should_queue_post` can return `false`.

---

## Queued but never sent

The log shows "Queued for publishing to LinkedIn" and then nothing.

This is almost always cron. Check:

```bash
wp wpls status
```

If `wp_cron_spawning` reports `DISABLED`, your site defines `DISABLE_WP_CRON` and WordPress will not run scheduled jobs on its own. Something outside WordPress must call `wp-cron.php` on a schedule — this applies to Action Scheduler too, since it is driven by the same spawn.

Confirm the rest of the pipeline works by running the job by hand:

```bash
wp wpls publish <post_id>
```

If that succeeds, the plugin is fine and the problem is entirely your cron setup.

You can also inspect the scheduled event directly:

```bash
wp cron event list | grep wpls
```

---

## Errors by HTTP status

### 401 — token rejected

The stored access token is invalid, expired, or revoked. Reconnect from **LinkedIn → Settings**.

LinkedIn access tokens last **60 days**. Programmatic refresh tokens are only issued to approved Marketing Developer Platform partners; if your app receives one the plugin refreshes automatically, and if not it warns you in the admin from seven days before expiry.

Note that changing the requested scopes invalidates existing tokens — LinkedIn issues fresh ones only after re-consent.

### 403 — insufficient permission

Three distinct causes, in order of likelihood:

1. Your LinkedIn app has not been approved for the **Community Management API**, so `w_organization_social` was never granted.
2. The authenticated member is not an administrator of the target Page.
3. The organization URN points at a Page your app is not associated with.

A `403` from **Test connection** specifically is *not* a problem — it means the token is valid but the app cannot enumerate Pages, which is normal without an organization admin scope. The plugin reports that as connected.

### 400 / 422 — payload rejected

The request was well formed but LinkedIn refused the content. Read the log message; LinkedIn names the field.

| LinkedIn code | Cause |
|---|---|
| `INVALID_URN_TYPE` / `INVALID_URN_ID` | The organization URN is wrong |
| `MISSING_FIELD` | A filter removed a required field from the payload |
| `FIELD_LENGTH_TOO_LONG` | Commentary too long — usually a filter appending after truncation |
| `INVALID_VALUE_FOR_FIELD` | A filter set an invalid enum value |

**These are never retried on a timer.** Retrying an invalid payload just fails again. Fix the cause, then use **Resend** on the Logs screen.

### 429 — rate limited

Retried automatically with backoff. If LinkedIn sends a `Retry-After` longer than the default schedule, the plugin honours it. Persistent 429s mean you are publishing faster than your app's quota allows.

### 500 / 503 — LinkedIn is having a bad day

Retried automatically. Nothing to do.

### Status 0 — the request never left

A transport failure: DNS, TLS, firewall, or timeout. Treated as retryable. If it is persistent, check whether outbound HTTPS to `api.linkedin.com` is allowed from your host.

---

## Connecting fails

**"This site uses plain permalinks…"** — change **Settings → Permalinks** to anything other than Plain. LinkedIn discards the query string from registered redirect URLs, so a `?rest_route=` callback can never match.

**"The authorisation response could not be verified."** — the `state` value did not match a pending request. It is single use, bound to the administrator who started the flow, and expires after 15 minutes. Start again from the same browser and the same logged-in account.

**`invalid_redirect_uri` from LinkedIn** — the URL registered in the developer portal does not match exactly. Copy the value shown on the settings screen character for character. Trailing slashes matter.

**"Invalid scope"** — you asked for a scope your app has not been approved for. This fails the whole authorization, not just that permission. Reset the scope setting to its default.

---

## "A client secret is stored" but publishing fails

The stored secret can no longer be decrypted. This happens when the authentication salts in `wp-config.php` change, or when a database is copied to a host with different salts — the ciphertext survives but the derived key no longer authenticates it.

The settings screen detects this and says so explicitly. Re-enter the client secret and reconnect.

To decouple secret storage from salt rotation, pin the key:

```php
define( 'WPLS_ENCRYPTION_KEY', 'a-long-random-string-unique-to-this-site' );
```

Back that value up. Losing it has the same effect as rotating salts.

---

## Duplicate posts on LinkedIn

Rare, and worth reporting if you see it. Three guards exist: a content hash, a per-post lock, and the stored URN checked immediately before every send.

The lock is atomic only when a **persistent object cache** (Redis or Memcached) is present. Without one it is read-then-write and best effort, leaving a narrow race if two workers start within milliseconds of each other. The stored URN is the backstop.

If you run without a persistent object cache and see duplicates, install Action Scheduler — its job claiming is atomic.

---

## Turning up the detail

Set **Logging level** to **Verbose** on the settings screen. At that level routine skips are recorded too, so you can see the queue deciding *not* to send something and why.

Remember to set it back — verbose logging on a busy site produces a lot of rows. Retention still applies.

---

## Useful commands

```bash
wp wpls status                          # connection, queue backend, cron health, failure count
wp wpls test-connection                 # verify stored credentials
wp wpls publish <post_id> --force       # send immediately, ignoring the stored URN
wp wpls resend-failures --dry-run       # list what would be re-queued
wp wpls prune-logs --days=7             # trim the log table
wp cron event list | grep wpls          # inspect scheduled jobs
```

---

## Reporting a bug

Open an issue at [github.com/ibuilder/social-post-scheduler-for-linkedin/issues](https://github.com/ibuilder/social-post-scheduler-for-linkedin/issues) with the output of `wp wpls status`, the relevant log rows, and your WordPress and PHP versions.

**Redact tokens and your client secret before posting anything.**
