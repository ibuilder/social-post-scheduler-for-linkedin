---
title: WP-CLI
---

# WP-CLI reference

[← Back to overview](./)

All commands live under `wp wpls`. They are registered only when WP-CLI is running.

```bash
wp wpls status
wp wpls test-connection
wp wpls publish <post_id> [--force]
wp wpls resend-failures [--limit=<number>] [--dry-run]
wp wpls prune-logs [--days=<number>]
```

---

## `wp wpls status`

Prints the current connection and queue state. The first thing to run when something is wrong.

```bash
$ wp wpls status
key                 value
connected           yes
token_expires_in    58 days
can_refresh         no
scopes              w_organization_social r_organization_social
author_urn          urn:li:organization:1234567
api_version         202607
post_types          post
queue_backend       wp-cron
wp_cron_spawning    enabled
failed_posts        0
```

| Field | Meaning |
|---|---|
| `connected` | Whether a usable access token is stored |
| `token_expires_in` | Time remaining, or `unknown` if LinkedIn did not say |
| `can_refresh` | Whether a valid programmatic refresh token exists |
| `scopes` | What LinkedIn actually granted, not what was requested |
| `queue_backend` | `action-scheduler` or `wp-cron` |
| `wp_cron_spawning` | `DISABLED (needs a system cron)` when `DISABLE_WP_CRON` is set |
| `failed_posts` | Posts whose most recent attempt failed |

---

## `wp wpls test-connection`

Makes a lightweight authenticated call to verify stored credentials. Exits non-zero on failure, so it works in a health check.

```bash
wp wpls test-connection
```

A `403` is reported as **success**: it means the token is valid but the app cannot enumerate Pages, which is normal for apps without an organization admin scope.

---

## `wp wpls publish`

Publishes one post immediately, bypassing the queue. The fastest way to separate "the connection is broken" from "cron is broken".

```bash
wp wpls publish 42
wp wpls publish 42 --force
```

| Argument | Meaning |
|---|---|
| `<post_id>` | Required. The post to publish |
| `--force` | Publish again even when the post already has a LinkedIn URN |

Without `--force` a post that already has a stored URN is skipped and reported as a warning, not an error.

> `--force` creates a **second** LinkedIn post. It does not edit the first.

---

## `wp wpls resend-failures`

Re-queues every post whose most recent attempt failed. Posts that later succeeded are not touched.

```bash
wp wpls resend-failures
wp wpls resend-failures --limit=25
wp wpls resend-failures --dry-run
```

| Flag | Default | Meaning |
|---|---|---|
| `--limit=<number>` | 100 | Maximum posts to re-queue |
| `--dry-run` | off | List what would be re-queued, change nothing |

Re-queuing clears the stored URN and the previous error, and resets the attempt counter. Posts that are no longer published are skipped.

Always `--dry-run` first on a site with a large backlog.

---

## `wp wpls prune-logs`

Deletes log rows older than the retention window. A daily job does this automatically; this is for running it on demand or with a different window.

```bash
wp wpls prune-logs
wp wpls prune-logs --days=7
```

| Flag | Default | Meaning |
|---|---|---|
| `--days=<number>` | the configured retention | Rows older than this are deleted |

`--days=0` deletes nothing, matching the "keep everything" setting.

---

## Multisite

Commands operate on one site at a time. Target one with `--url`, or loop the network:

```bash
wp wpls status --url=https://example.com/site-two

for url in $(wp site list --field=url); do
  echo "== $url"
  wp wpls status --url="$url"
done
```

---

## Recipes

**Nagios/Icinga style health check**

```bash
wp wpls test-connection >/dev/null 2>&1 || echo "CRITICAL: LinkedIn connection down"
```

**Daily retry sweep from system cron**

```bash
0 6 * * * cd /var/www/site && wp wpls resend-failures --limit=50 >> /var/log/wpls.log 2>&1
```

**Alert when the token is close to expiring**

```bash
wp wpls status --format=json | grep -q '"token_expires_in":"[0-9] days"' \
  && mail -s "LinkedIn token expiring" ops@example.com
```

**Confirm the pipeline after a cron change**

```bash
wp wpls publish "$(wp post list --post_status=publish --posts_per_page=1 --field=ID)" --force
```

---

## Related

- [Troubleshooting](troubleshooting) — what the failures mean
- [Configuration](configuration) — the settings these commands read
