---
title: Installation
---

# Installation

[← Back to overview](./)

---

## 1. Install the plugin

Upload the release zip via **Plugins → Add New → Upload Plugin**, or copy the plugin folder into place:

```bash
git clone https://github.com/ibuilder/social-post-scheduler-for-linkedin.git
cp -r social-post-scheduler-for-linkedin/social-post-scheduler-for-linkedin \
      /path/to/wp-content/plugins/
```

Only the inner `social-post-scheduler-for-linkedin/` directory is the plugin. Everything else in the repository is development tooling and does not belong on a production site.

Activate it. Activation creates the log table, seeds default options with autoloading disabled, and schedules the daily log-pruning job.

---

## 2. Check your permalinks

Go to **Settings → Permalinks**. If it is set to **Plain**, change it to anything else.

The OAuth callback is a REST route. Under Plain permalinks `rest_url()` produces `?rest_route=/wpls/v1/callback`, and LinkedIn strips the query string from redirect URLs registered in the developer portal — so the callback could never be matched and connecting would always fail. The settings screen detects this and shows a blocking error, but it is easier to fix first.

---

## 3. Create the LinkedIn app

This is the part that takes the longest, and none of it is under the plugin's control.

1. Go to the [LinkedIn Developer Portal](https://www.linkedin.com/developers/apps) and create an app.
2. Associate it with the LinkedIn **Page** you intend to publish to. You must be an administrator of that Page.
3. On the **Products** tab, request the **Community Management API**.
4. Wait for LinkedIn's review. Until it is approved, the `w_organization_social` scope is not available to your app and every publish attempt will fail with a `403`.
5. On the **Auth** tab, note the **Client ID** and **Client Secret**.

> Requesting a scope your app has not been approved for makes the entire authorization fail, not just that one permission. If you are unsure what you have, leave the plugin's scope setting at its default.

---

## 4. Register the redirect URL

Open **LinkedIn → Settings** in WordPress. Near the top you will see the exact callback URL, something like:

```
https://example.com/wp-json/wpls/v1/callback
```

Copy it **verbatim** into **Auth → Authorized redirect URLs** in the LinkedIn Developer Portal. It must match character for character.

The screen always shows the URL the plugin will actually send, so copying what you see is always correct.

---

## 5. Enter credentials and connect

Back on **LinkedIn → Settings**:

1. Paste the **Client ID** and **Client Secret**, then save.
2. Click **Connect to LinkedIn** and approve the consent screen.

You will be returned to the settings screen with a "Connected" badge.

### Keeping credentials out of the database

On production, prefer defining them in `wp-config.php`. The plugin reads constants in preference to stored options, and the fields become read-only:

```php
define( 'WPLS_CLIENT_ID',     'your-client-id' );
define( 'WPLS_CLIENT_SECRET', 'your-client-secret' );
```

You can also pin the encryption key, which decouples secret storage from WordPress salt rotation:

```php
define( 'WPLS_ENCRYPTION_KEY', 'a-long-random-string-unique-to-this-site' );
```

See [Security model](security) for what this changes.

---

## 6. Set the organization

Enter the **Organization URN** of the Page you publish to:

```
urn:li:organization:1234567
```

A bare numeric page ID also works — the plugin expands it. You can find the ID in your Page's admin URL.

---

## 7. Verify

Two buttons on the settings screen, in this order:

**Test connection** — makes a lightweight authenticated call. Any response other than a transport failure or a `401` proves the token is valid. A `403` specifically means *"the token works, but this app cannot enumerate Pages"*, which is normal for apps without an organization admin scope, and is reported as connected.

**Send test post** — creates a real post with `feedDistribution: NONE`, so it will not appear in followers' feeds. It confirms the whole path end to end: credentials, scope, organization URN, payload shape, and API version.

From the command line:

```bash
wp wpls status
wp wpls test-connection
```

---

## 8. Turn on publishing

Under **Publishing** on the settings screen:

- **Post types** — which types are eligible. Defaults to Posts.
- **Enable by default** — whether new posts opt in automatically. Leave this off if you want authors to make a deliberate choice.

Authors then see a **LinkedIn** box in the editor sidebar with a per-post toggle, a commentary override, an excerpt preference, and hashtags.

---

## Multisite

Each site in the network keeps its own connection, settings, and logs.

Network activation provisions existing sites (up to 200 in one pass; larger networks provision lazily on each site's first admin request). New sites are provisioned automatically when created.

---

## Next

- [Configuration](configuration) — every setting explained
- [Troubleshooting](troubleshooting) — when nothing publishes
