---
title: Configuration
---

# Configuration

[← Back to overview](./)

---

## LinkedIn app

| Setting | Option | Notes |
|---|---|---|
| Client ID | `wpls_client_id` | Overridden by the `WPLS_CLIENT_ID` constant |
| Client secret | `wpls_client_secret` | Encrypted at rest. Overridden by `WPLS_CLIENT_SECRET`. Leave the field blank when saving to keep the stored value |
| Organization URN | `wpls_author_urn` | `urn:li:organization:1234567`, or a bare page ID |
| OAuth scopes | `wpls_oauth_scopes` | Default `w_organization_social r_organization_social` |
| API version | `wpls_linkedin_version` | `YYYYMM`, default `202607` |

### About the API version

LinkedIn sunsets versioned APIs on a rolling schedule. The version is a **setting, not a constant**, so you can move it forward when LinkedIn deprecates one without waiting for a plugin release. It is sent as the `LinkedIn-Version` header on every request.

If you start seeing failures mentioning a sunset version, raise this value to the current one and retry.

### About scopes

Requesting a scope your LinkedIn app has not been approved for makes the **entire** authorization fail. The default is the minimum needed to publish as an organization. Widen it only after LinkedIn grants the corresponding product.

Changing scopes requires reconnecting — LinkedIn invalidates previously issued tokens when the requested scope set changes.

---

## Publishing

| Setting | Option | Default | Notes |
|---|---|---|---|
| Post types | `wpls_post_types` | `['post']` | Only public, registered types |
| Enable by default | `wpls_auto_post_default` | off | Applies to posts with no stored preference |
| Allow manual publishing | `wpls_allow_manual_publish` | on | Shows "Post now to LinkedIn" on published posts |
| Commentary template | `wpls_default_template` | see below | Tokens listed below |
| Hashtag limit | `wpls_hashtag_limit` | 3 | 0 disables hashtags entirely |

### The commentary template

Default:

```
{{title}}

{{excerpt}}

Read more: {{url}}
```

Available tokens:

| Token | Value |
|---|---|
| `{{title}}` | Post title, markup stripped and entities decoded |
| `{{excerpt}}` | Manual excerpt if set and preferred, otherwise a generated summary |
| `{{url}}` | Canonical permalink, after the `wpls_share_url` filter |
| `{{site_name}}` | Site title |
| `{{author}}` | Author display name |
| `{{date}}` | Post date in the site's format |
| `{{categories}}` | Comma-separated category names |
| `{{tags}}` | Comma-separated tag names |

Add your own with the [`wpls_template_tokens`](hooks#wpls_template_tokens) filter.

Commentary is capped at **3,000 characters**, LinkedIn's documented limit, truncated on a word boundary where that does not lose too much text.

### How excerpts are generated

If the post has a manual excerpt **and** "Prefer the post excerpt" is ticked, that is used. Otherwise the plugin renders blocks with `do_blocks()`, strips shortcodes and markup, and trims to 55 words.

It deliberately does **not** apply the `the_content` filter. That filter belongs to your theme and other plugins; running it outside the loop for a post that is not being displayed invites injected adverts, related-post markup, and in the worst case recursion back into the builder.

---

## Per-post controls

The **LinkedIn** box in the editor sidebar:

| Control | Meta key | Effect |
|---|---|---|
| Post to LinkedIn when published | `_wpls_enabled` | Absent falls back to the site default |
| Override commentary | `_wpls_custom_caption` | Replaces the template entirely |
| Prefer the post excerpt | `_wpls_use_excerpt` | Uses the manual excerpt over a generated summary |
| Hashtags | `_wpls_hashtags` | Comma or space separated, with or without `#` |

Read-only state on the same box: last result, LinkedIn post URN, last error.

Hashtags are de-duplicated case-insensitively (first-typed casing wins), capped at the configured limit, and skipped if the commentary already mentions them.

---

## Diagnostics

| Setting | Option | Default | Notes |
|---|---|---|---|
| Logging level | `wpls_logging_level` | `info` | `error`, `warning`, `info`, `debug` |
| Log retention | `wpls_log_retention_days` | 30 | Days. 0 keeps everything |

Levels are cumulative: `info` records normal activity, warnings, and errors, but hides routine skips. Set `debug` when investigating why a specific post was not sent — skips such as "already published to LinkedIn" only appear at that level.

Nothing is ever written to PHP's error log. On shared hosting that file is often world-readable, and API responses can echo back parts of a request.

Log rows older than the retention window are deleted by a daily job. Prune on demand with `wp wpls prune-logs`.

---

## wp-config.php constants

| Constant | Effect |
|---|---|
| `WPLS_CLIENT_ID` | Supplies the client ID, hides the field |
| `WPLS_CLIENT_SECRET` | Supplies the client secret, hides the field |
| `WPLS_ENCRYPTION_KEY` | Derives the encryption key from this instead of WordPress salts |

Defining `WPLS_ENCRYPTION_KEY` means rotating your WordPress salts no longer invalidates stored tokens. It also means this value must be backed up — lose it and stored secrets become unrecoverable (the plugin will detect that and ask you to re-enter them).

---

## Background processing

The plugin uses **Action Scheduler** automatically if another plugin provides it, otherwise **WP-Cron**. The settings screen tells you which is active.

If your site defines `DISABLE_WP_CRON`, something outside WordPress must call `wp-cron.php` on a schedule — this affects Action Scheduler too. The settings screen warns when it detects this, and `wp wpls status` reports it as `wp_cron_spawning`. Without a working cron, posts are queued but never sent.

---

## Complete option reference

Every option is registered through the Settings API with its own sanitisation callback. Secrets are stored with `autoload = no`.

```
wpls_client_id                  wpls_auto_post_default
wpls_client_secret              wpls_allow_manual_publish
wpls_access_token               wpls_post_types
wpls_refresh_token              wpls_hashtag_limit
wpls_token_expires_at           wpls_default_template
wpls_refresh_token_expires_at   wpls_logging_level
wpls_token_scope                wpls_log_retention_days
wpls_member_id                  wpls_linkedin_version
wpls_connected_at               wpls_oauth_scopes
wpls_author_urn                 wpls_db_version
```
