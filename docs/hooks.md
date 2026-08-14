---
title: Hooks reference
---

# Hooks reference

[← Back to overview](./)

Ten filters and two actions. All examples belong in a small custom plugin or your theme's `functions.php`.

---

## Filters

### `wpls_should_queue_post`

Decides whether a post becomes a background job. Runs after the built-in eligibility checks.

```php
apply_filters( 'wpls_should_queue_post', bool $should_queue, WP_Post $post, string $new_status, string $old_status )
```

Skip posts in a category:

```php
add_filter( 'wpls_should_queue_post', function ( $should, $post ) {
    return has_category( 'internal', $post ) ? false : $should;
}, 10, 2 );
```

Include posts the built-in rules reject — here, password-protected ones:

```php
add_filter( 'wpls_should_queue_post', function ( $should, $post, $new, $old ) {
    if ( 'publish' === $new && 'publish' !== $old && has_tag( 'always-share', $post ) ) {
        return true;
    }
    return $should;
}, 10, 4 );
```

---

### `wpls_post_text`

The final commentary, after template rendering, hashtags, and truncation. Anything you return is truncated again to 3,000 characters.

```php
apply_filters( 'wpls_post_text', string $text, WP_Post $post )
```

```php
add_filter( 'wpls_post_text', function ( $text, $post ) {
    return $text . "\n\nWritten by " . get_the_author_meta( 'display_name', $post->post_author );
}, 10, 2 );
```

---

### `wpls_template_tokens`

The replacement map used when rendering the template. Add your own `{{tokens}}`.

```php
apply_filters( 'wpls_template_tokens', array $tokens, WP_Post $post )
```

```php
add_filter( 'wpls_template_tokens', function ( $tokens, $post ) {
    $tokens['reading_time'] = ceil( str_word_count( wp_strip_all_tags( $post->post_content ) ) / 200 ) . ' min read';
    return $tokens;
}, 10, 2 );
```

Then use `{{reading_time}}` in the commentary template.

---

### `wpls_share_url`

The URL shared with LinkedIn, before escaping. The natural place for UTM parameters.

```php
apply_filters( 'wpls_share_url', string $permalink, WP_Post $post )
```

```php
add_filter( 'wpls_share_url', function ( $url, $post ) {
    return add_query_arg( array(
        'utm_source'   => 'linkedin',
        'utm_medium'   => 'social',
        'utm_campaign' => $post->post_type,
    ), $url );
}, 10, 2 );
```

---

### `wpls_linkedin_author`

The author URN to publish as. **The result is re-validated** — return a malformed URN and the plugin treats it as unconfigured rather than sending it.

```php
apply_filters( 'wpls_linkedin_author', string $urn, ?WP_Post $post )
```

```php
add_filter( 'wpls_linkedin_author', function ( $urn, $post ) {
    if ( $post && has_category( 'engineering', $post ) ) {
        return 'urn:li:organization:111111';
    }
    return $urn;
}, 10, 2 );
```

`$post` is `null` when the URN is requested outside a publish, such as on the settings screen.

---

### `wpls_linkedin_payload`

The complete request body, immediately before encoding. The most powerful hook here — and the easiest to break things with.

```php
apply_filters( 'wpls_linkedin_payload', array $payload, WP_Post $post, string $author_urn )
```

Disable resharing:

```php
add_filter( 'wpls_linkedin_payload', function ( $payload ) {
    $payload['isReshareDisabledByAuthor'] = true;
    return $payload;
} );
```

Target a follower segment:

```php
add_filter( 'wpls_linkedin_payload', function ( $payload ) {
    $payload['distribution']['targetEntities'] = array(
        array( 'geoLocations' => array( 'urn:li:geo:103644278' ) ),
    );
    return $payload;
} );
```

> Anything you add must be JSON-encodable. If it is not, the request is rejected before it is sent and the failure is logged — the plugin will not post an empty body.

---

### `wpls_retry_delay`

Seconds to wait before the next attempt. The floor is 30 seconds regardless of what you return.

```php
apply_filters( 'wpls_retry_delay', int $delay, int $attempt, int $post_id, PublishResult $result )
```

```php
add_filter( 'wpls_retry_delay', function ( $delay, $attempt ) {
    return min( $delay, 15 * MINUTE_IN_SECONDS ); // cap the backoff
}, 10, 2 );
```

---

### `wpls_max_attempts`

How many attempts before a job is abandoned, including the first. Default 5.

```php
apply_filters( 'wpls_max_attempts', int $attempts )
```

```php
add_filter( 'wpls_max_attempts', fn() => 8 );
```

---

### `wpls_redirect_uri`

The OAuth callback URL. Must match what is registered in the LinkedIn app exactly.

```php
apply_filters( 'wpls_redirect_uri', string $uri )
```

Useful behind a reverse proxy where `rest_url()` produces an internal hostname.

---

### `wpls_http_request_args`

Arguments passed to `wp_remote_request()` for LinkedIn calls.

```php
apply_filters( 'wpls_http_request_args', array $request, string $url )
```

```php
add_filter( 'wpls_http_request_args', function ( $args ) {
    $args['timeout'] = 30;
    return $args;
} );
```

There are also `wpls_api_base` and `wpls_oauth_base` filters, intended for pointing integration tests at a stub server.

---

## Actions

### `wpls_publish_result`

Fires after every publish attempt, whatever the outcome.

```php
do_action( 'wpls_publish_result', PublishResult $result, int $post_id )
```

```php
add_action( 'wpls_publish_result', function ( $result, $post_id ) {
    if ( ! $result->is_success() && ! $result->is_skipped() ) {
        wp_mail(
            get_option( 'admin_email' ),
            'LinkedIn publish failed',
            sprintf( 'Post %d: %s (HTTP %d)', $post_id, $result->message(), $result->http_code() )
        );
    }
}, 10, 2 );
```

`PublishResult` exposes `is_success()`, `is_skipped()`, `is_retryable()`, `status()`, `message()`, `urn()`, `http_code()`, and `response()`.

---

### `wpls_log`

Fires just before a log row is written. Useful for shipping events to an external system.

```php
do_action( 'wpls_log', string $level, string $message, array $data )
```

```php
add_action( 'wpls_log', function ( $level, $message, $data ) {
    if ( 'error' === $level ) {
        my_observability_client()->error( $message, $data );
    }
}, 10, 3 );
```

---

## Post meta

Readable directly if you need to build reporting on top.

| Key | Meaning |
|---|---|
| `_wpls_enabled` | Per-post opt in |
| `_wpls_custom_caption` | Commentary override |
| `_wpls_use_excerpt` | Prefer the manual excerpt |
| `_wpls_hashtags` | Hashtag list |
| `_wpls_last_status` | `queued`, `retrying`, `success`, `failed`, `skipped` |
| `_wpls_last_error` | Most recent failure summary |
| `_wpls_linkedin_urn` | Created post URN |
| `_wpls_retry_count` | Attempts made |
| `_wpls_dedupe` | Hash of the queued revision |
| `_wpls_queued_at` | When the job entered the queue |
| `_wpls_next_retry_at` | When the next attempt runs |
| `_wpls_last_attempt_at` | When the last attempt ran |

All are registered with sanitisation and authorisation callbacks, so they are validated whichever code path writes them.
