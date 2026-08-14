---
title: Security model
---

# Security model

[← Back to overview](./)

---

## Credentials at rest

The client secret, access token, and refresh token are encrypted with **AES-256-GCM** before they reach the database.

The key is derived with **HKDF-SHA256** from:

1. `WPLS_ENCRYPTION_KEY` if defined in `wp-config.php`, otherwise
2. the concatenated WordPress authentication salts (`LOGGED_IN_KEY`, `AUTH_KEY`, `SECURE_AUTH_KEY`, `NONCE_SALT`).

A fresh `wp-config.php` still carries the "put your unique phrase here" placeholders. Those are public knowledge, so the plugin refuses to derive a key from them and reports that encryption is unavailable rather than pretending secrets are protected.

Ciphertext is versioned and self-describing:

```
wpls1:base64( IV ‖ GCM tag ‖ ciphertext )
```

GCM is authenticated encryption, so tampering is detected: a tag that fails to verify returns an empty string, never partially decrypted garbage.

**Storage properties**

- Secret options are written with `autoload = no`, so they never enter the autoloaded option cache.
- Secrets are never rendered into HTML. The client secret field is always empty on load; submitting it blank keeps the stored value.
- Nothing is written to PHP's error log. On shared hosting that file is often world-readable, and API responses can echo back parts of a request.

**Keeping secrets out of the database entirely**

```php
define( 'WPLS_CLIENT_ID',     'your-client-id' );
define( 'WPLS_CLIENT_SECRET', 'your-client-secret' );
```

The plugin reads constants in preference to options, and the fields become read-only.

---

## What encryption here does and does not buy you

It is worth being precise, because "encrypted at rest" is often oversold.

**It protects against:** a leaked database dump, a SQL injection in an unrelated plugin that can read `wp_options`, and a backup that ends up somewhere it should not.

**It does not protect against:** an attacker with filesystem read access. `wp-config.php` holds the salts, so anyone who can read it can derive the key. Nor does it protect against code execution on the site — at that point the attacker can call the plugin's own decryption.

Encryption at rest raises the cost of a database-only compromise. It is not a substitute for keeping `wp-config.php` unreadable.

---

## Salt rotation

Rotating your WordPress salts invalidates the derived key, and stored secrets become undecryptable. The plugin **detects** this rather than failing silently: the settings screen reports that a stored secret can no longer be decrypted and asks you to re-enter it.

To decouple secret storage from salt rotation, pin the key:

```php
define( 'WPLS_ENCRYPTION_KEY', 'a-long-random-string-unique-to-this-site' );
```

Back that value up. Losing it has the same effect as rotating salts.

---

## OAuth hardening

**The `state` parameter** is 32 random characters from `wp_generate_password()`, stored server-side in a transient keyed by that value. It is:

- **bound to a user** — the callback rejects a state issued to a different account
- **single use** — consumed on first use whether or not the rest of the flow succeeds
- **time limited** — 15 minutes

A callback whose state does not match a pending request is rejected and logged.

**The callback route** requires `manage_options`. It is reached by the administrator's own browser immediately after consenting on LinkedIn, so their session cookie is present.

**The authorization redirect** is the one place `wp_redirect()` is used instead of `wp_safe_redirect()`, because the destination is deliberately off-site. The URL is built from a filtered constant and never from request input.

**Authorization codes** have a 30-minute lifespan at LinkedIn and are exchanged immediately. The code and the client secret travel only in a server-to-server POST body, never in a URL.

---

## Access control

| Surface | Requirement |
|---|---|
| Settings screen | `manage_options` |
| Logs screen | `manage_options` |
| Connect / disconnect | `manage_options` + nonce |
| Test connection / test post | `manage_options` + nonce |
| Resend / clear logs | `manage_options` + nonce |
| Meta box display and save | `edit_post` for that post + nonce |
| "Post now to LinkedIn" | `publish_post` for that post + nonce |
| OAuth callback | `manage_options` + single-use state |

Every state-changing action verifies both a capability and a nonce. Nonce verification is inline in each handler rather than hidden behind a helper, so it is visible at the point it protects.

---

## Input and output

**Input.** Every option is registered through the Settings API with its own sanitisation callback. Post meta is registered with both a sanitisation and an authorisation callback, so values are validated whichever code path writes them — including the REST API and importers.

Validation is allow-list based where the value has a known shape: organization URNs must match `urn:li:(organization|organizationBrand|person):[A-Za-z0-9_-]+`, API versions must be `YYYYMM`, sort columns and order directions are checked against fixed lists.

Filter output is re-validated. `wpls_linkedin_author` runs its result back through URN validation — a filter returning a malformed URN causes the publish to be reported as unconfigured rather than sending it.

**Output.** All admin output is escaped at the point of output. The manual-publish result is passed through a per-user transient rather than the URL, so a crafted link cannot show an administrator an arbitrary message.

**Database.** The plugin owns one custom table. Every query goes through `$wpdb->prepare()`. The only interpolated fragments are the table name, built from `$wpdb->prefix`, and column names validated against allow-lists.

---

## Outbound requests

All HTTP goes through the WordPress HTTP API — no cURL, no `file_get_contents` on remote URLs. Requests carry a 15-second timeout and `redirection => 0`, so a compromised or misconfigured endpoint cannot bounce the request somewhere else.

The plugin contacts exactly two hosts:

- `https://www.linkedin.com` — OAuth authorization and token exchange
- `https://api.linkedin.com` — the REST API

Both are filterable (`wpls_oauth_base`, `wpls_api_base`) for pointing tests at a stub server.

Response bodies are truncated to 1,000 characters before being logged, and error context is reduced to a handful of named fields, so a large or hostile response cannot fill the log table.

---

## Uninstall

Deleting the plugin removes everything: all options, the log table, every `_wpls_*` post meta key, all plugin transients, and all scheduled jobs. Verified to leave zero rows behind, on single sites and across a network.

Deactivation deliberately removes **only** scheduled work. Destroying history on deactivation would make a routine plugin update look like data loss.

---

## Verification

| Check | Result |
|---|---|
| Plugin Check — all categories, experimental, runtime | zero findings |
| PHPCS — WordPress + Docs + Extra | zero errors, zero warnings |
| PHPCompatibilityWP — PHP 7.4 to 8.4 | clean |
| PHPUnit integration suite | 84 tests, 285 assertions |

---

## Reporting a vulnerability

Please do **not** open a public issue for a security problem. See [SECURITY.md](https://github.com/ibuilder/social-post-scheduler-for-linkedin/blob/main/SECURITY.md) for private reporting.

---

## Known limitations

Stated plainly rather than buried:

- **The per-post lock is atomic only with a persistent object cache.** Without Redis or Memcached it degrades to a read-then-write transient, leaving a narrow race between two workers starting within milliseconds. The stored post URN is the backstop. Action Scheduler's atomic job claiming closes it properly.
- **Encryption cannot defend against filesystem read access**, as described above.
- **The live LinkedIn API has never been exercised.** All tests stub HTTP. The payload shape, headers, and error mapping follow the current Posts API documentation, but first contact with the real service needs an approved LinkedIn app.
