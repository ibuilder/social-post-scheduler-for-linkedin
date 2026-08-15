=== Social Post Scheduler for LinkedIn ===
Contributors: yourwporgusername
Tags: linkedin, social media, auto post, scheduling, cross-posting
Requires at least: 6.3
Tested up to: 7.0
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Automatically share scheduled WordPress posts to a LinkedIn organization page, with a retry queue, logging and diagnostics.

== Description ==

This plugin publishes your WordPress posts to a LinkedIn organization page when they go live. WordPress stays the scheduler of record: when a scheduled post transitions to published, the plugin queues a background job and calls the LinkedIn Posts API from that job, so a slow or failing LinkedIn never blocks or delays publishing on your site.

**How it works**

1. Connect your site to a LinkedIn app using OAuth 2.0.
2. Choose which post types are eligible, and whether sharing is on by default.
3. Authors tick a box (or leave the default) on the post editor screen.
4. When the post publishes, a background job sends it to LinkedIn.
5. Every attempt is logged with the HTTP status, response detail and retry count.

**Reliability**

* Transient failures (rate limits, LinkedIn outages, network errors) are retried with exponential backoff: 5 minutes, 30 minutes, 2 hours, then 12 hours.
* Permanent failures (bad credentials, rejected payloads) are never retried on a timer, because they need an administrator to change something first.
* A `Retry-After` header from LinkedIn is honoured when it asks for a longer wait than the default backoff.
* Duplicate publishing is guarded at three levels: a content hash stops a repeated status transition from queueing twice, a short-lived per-post lock stops two workers overlapping, and the stored LinkedIn post URN is checked immediately before every send. On sites with a persistent object cache the lock uses an atomic add; without one it is read-then-write and best effort, which is why the stored URN is the real backstop.
* Action Scheduler is used automatically when another plugin provides it; otherwise WP-Cron is used.

**Security**

* The client secret, access token and refresh token are encrypted at rest with AES-256-GCM, using a key derived from your site's authentication salts.
* Secrets are stored with autoloading disabled and are never rendered into HTML.
* Credentials can be pinned in `wp-config.php` with the `WPLS_CLIENT_ID` and `WPLS_CLIENT_SECRET` constants to keep them out of the database entirely.
* Every administrative action is protected by a capability check and a nonce.
* The OAuth `state` value is single use, bound to the administrator who started the flow, and expires after 15 minutes.

**LinkedIn access requirements**

LinkedIn does not grant posting access by default. You must create an app in the LinkedIn Developer Portal, add the Community Management API product, and complete LinkedIn's review before the `w_organization_social` scope becomes available to your app. This plugin cannot bypass that process.

== External services ==

This plugin connects to the LinkedIn API to publish posts to a LinkedIn organization page. That is the plugin's entire purpose, and it is the only external service contacted.

**When data is sent**

The plugin contacts LinkedIn only in response to a deliberate action:

1. When an administrator clicks **Connect to LinkedIn**, and again when LinkedIn redirects back to complete the connection.
2. When an administrator clicks **Test connection** or **Send test post**.
3. When a post that has been explicitly enabled for LinkedIn sharing is published, or when an administrator uses **Post now to LinkedIn** or **Resend**.
4. When the stored access token is close to expiring and the LinkedIn app supports programmatic refresh.

Nothing is sent on activation, on a page load, or on any schedule of the plugin's own choosing. If the site is never connected, the plugin never contacts LinkedIn at all.

**What is sent**

* During connection: your LinkedIn app's client ID and client secret, the authorisation code LinkedIn issued, and the redirect URL. These go to `www.linkedin.com`.
* When publishing: the post title, the post excerpt or a generated summary, the post permalink, any hashtags you entered, the organization URN you configured, and the access token. These go to `api.linkedin.com`.
* No visitor data, no site analytics, and no usage statistics are ever transmitted. The plugin sends nothing to the plugin author or to any third party other than LinkedIn.

**Service terms**

The service is provided by LinkedIn Corporation.

* Terms of use: https://www.linkedin.com/legal/l/api-terms-of-use
* Privacy policy: https://www.linkedin.com/legal/privacy-policy
* User agreement: https://www.linkedin.com/legal/user-agreement

By connecting the site you are agreeing to LinkedIn's terms on behalf of the LinkedIn account being connected.

**Data stored on your site**

Access tokens, the refresh token, and the client secret are encrypted at rest and stored in your own database. They are never displayed in the admin interface and never written to a log file. Publishing history is stored in a custom database table on your site and is removed completely when the plugin is deleted.

== Installation ==

1. Upload the plugin folder to `/wp-content/plugins/`, or install it through the Plugins screen.
2. Activate the plugin.
3. Go to **LinkedIn → Settings** and copy the redirect URL shown on that screen.
4. In the LinkedIn Developer Portal, add that URL as an authorised redirect URL for your app.
5. Enter your Client ID and Client Secret, save, then click **Connect to LinkedIn**.
6. Enter the organization URN of the page you want to publish to, and save.
7. Use **Test connection** and **Send test post** to confirm everything works.

To keep credentials out of the database, add the following to `wp-config.php` instead of entering them in the form:

`define( 'WPLS_CLIENT_ID', 'your-client-id' );`
`define( 'WPLS_CLIENT_SECRET', 'your-client-secret' );`

== Frequently Asked Questions ==

= Why is nothing being published? =

Check **LinkedIn → Logs**. Every attempt is recorded there with the HTTP status code and the error LinkedIn returned. The most common causes are an expired access token, a missing organization URN, and a LinkedIn app that has not been approved for the `w_organization_social` scope.

= Posts are queued but never sent. What now? =

Check whether your site defines `DISABLE_WP_CRON` in `wp-config.php`. If it does, WordPress will not run scheduled jobs on its own and something outside WordPress must call `wp-cron.php` on a schedule. The settings screen flags this, and `wp wpls status` reports it as `wp_cron_spawning`. Running `wp wpls publish <post_id>` sends a queued post immediately, which is a quick way to confirm the connection itself is fine.

= Does this schedule posts on LinkedIn? =

No. WordPress holds the schedule. The plugin publishes to LinkedIn at the moment your post goes live, rather than asking LinkedIn to hold a future publish time.

= Do I need to reconnect periodically? =

LinkedIn access tokens last 60 days. Programmatic refresh tokens are only issued to approved LinkedIn Marketing Developer Platform partners. If your app receives one, the plugin refreshes the token automatically. If not, the plugin warns you in the admin from seven days before expiry so you can reconnect.

= Can it post to a personal profile instead of a company page? =

The architecture supports it, but the shipped flow targets organization pages. Personal profile posting requires the `w_member_social` scope, which your LinkedIn app must be approved for separately. Use the `wpls_linkedin_author` filter to supply a person URN once you have that access.

= Can it post the featured image? =

Not in this version. LinkedIn requires images to be uploaded as separate assets before they can be referenced in a post, which is planned as a second phase. Posts are shared as link posts with a title and description.

= Does it work on multisite? =

Yes. Each site in the network has its own connection, settings and logs. Network activation provisions existing sites, and new sites are provisioned when they are created.

= Can I change what the post text says? =

Yes, in three ways: edit the template on the settings screen, override the commentary per post in the editor, or use the `wpls_post_text` filter for full programmatic control.

== Changelog ==

= 1.0.0 =
* Initial release.
* OAuth 2.0 connection to a LinkedIn organization page.
* Automatic publishing when a scheduled post goes live.
* Background queue with exponential backoff and permanent-failure detection.
* Per-post controls, commentary templates and hashtags.
* Log table with filtering, resend and pruning.
* WP-CLI commands and multisite support.

== Upgrade Notice ==

= 1.0.0 =
Initial release.

== Developer reference ==

Filters:

* `wpls_should_queue_post` — decide whether a post is queued.
* `wpls_post_text` — change the commentary text.
* `wpls_template_tokens` — add template placeholders.
* `wpls_share_url` — change the shared URL, for example to add UTM parameters.
* `wpls_linkedin_author` — change the author URN per post.
* `wpls_linkedin_payload` — change the full API payload.
* `wpls_retry_delay` — change the backoff schedule.
* `wpls_max_attempts` — change how many times a failure is retried.
* `wpls_redirect_uri` — change the OAuth redirect URL.
* `wpls_http_request_args` — change outgoing HTTP request arguments.

Actions:

* `wpls_publish_result` — fires after every publish attempt.
* `wpls_log` — fires before a log row is written.

WP-CLI:

* `wp wpls status`
* `wp wpls test-connection`
* `wp wpls publish <post_id> [--force]`
* `wp wpls resend-failures [--limit=<n>] [--dry-run]`
* `wp wpls prune-logs [--days=<n>]`
