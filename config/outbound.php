<?php

declare(strict_types=1);

/*
 * qiick/laravel-outbound configuration.
 *
 * Defaults match the approved design (2026-11-20). Legacy WEBHOOKS_* env names
 * can be mapped by the product when adopting; this package reads OUTBOUND_* only.
 *
 * Booleans and integers are parsed strictly: a malformed value
 * (OUTBOUND_ALLOW_PRIVATE_HOSTS=flase, a timeout of "ten") becomes null, and
 * the boot then stops naming the key, instead of a cast turning it into true
 * or 0.
 */
// Laravel casts reserved environment literals before returning them. Accept
// integer text and integers, and boolean text and booleans, respectively.
$integer = static fn (mixed $value): ?int => is_string($value) || is_int($value)
    ? filter_var($value, FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE)
    : null;
$boolean = static fn (mixed $value): ?bool => (is_string($value) && trim($value) !== '') || is_bool($value)
    ? filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE)
    : null;

return [

    'migrations' => [

        /*
         * Load the package's mandatory migrations (the five webhook tables).
         * Turn off only after publishing them with
         * `vendor:publish --tag=outbound-migrations`, so they still run.
         */
        'load' => $boolean(env('OUTBOUND_MIGRATIONS_LOAD', true)),

    ],

    'encryption' => [

        /*
         * Earlier APP_KEY values (comma-separated, `base64:` as in APP_KEY)
         * that still read encrypted outbound columns. Laravel refuses an
         * APP_PREVIOUS_KEYS entry whose length does not fit the new
         * `app.cipher` (AES-128 vs AES-256), so a key-size change keeps the
         * old key here until `outbound:reencrypt` has run.
         */
        'previous_keys' => env('OUTBOUND_PREVIOUS_KEYS'),

    ],

    'ssrf' => [

        /*
         * Allow private, ULA, link-local and CGNAT destinations. Metadata,
         * NAT64, 6to4 and Teredo stay blocked either way. The ceiling: a
         * call's UrlGuardOptions or an endpoint's `allow_private_hosts` can
         * only narrow it, never allow what this refuses.
         */
        'allow_private_hosts' => $boolean(env('OUTBOUND_ALLOW_PRIVATE_HOSTS', false)),

        /*
         * Restrict server-side fetches to https. Browser-target checks may use
         * a different UrlGuardOptions per call.
         */
        'https_only' => $boolean(env('OUTBOUND_HTTPS_ONLY', false)),

    ],

    'http' => [

        'timeout_seconds' => $integer(env('OUTBOUND_TIMEOUT_SECONDS', 5)),

        'connect_timeout_seconds' => $integer(env('OUTBOUND_CONNECT_TIMEOUT_SECONDS', 3)),

        /*
         * Caps for per-call HttpRequestOptions. Values below 1s or above these
         * caps are rejected before any request is sent.
         */
        'max_timeout_seconds' => $integer(env('OUTBOUND_MAX_TIMEOUT_SECONDS', 60)),

        'max_connect_timeout_seconds' => $integer(env('OUTBOUND_MAX_CONNECT_TIMEOUT_SECONDS', 30)),

        /*
         * Wall-clock budget for the whole redirect chain (all hops).
         */
        'total_deadline_seconds' => $integer(env('OUTBOUND_TOTAL_DEADLINE_SECONDS', 30)),

        'max_response_bytes' => $integer(env('OUTBOUND_MAX_RESPONSE_BYTES', 1_048_576)),

        /*
         * Transport never auto-follows. When > 0, PinnedHttpClient re-authorises
         * and re-pins each hop up to this cap.
         */
        'max_redirects' => $integer(env('OUTBOUND_MAX_REDIRECTS', 0)),

        /*
         * A filtering forward proxy every outbound request goes through
         * (http:// or https://, optionally with credentials), as Standard
         * Webhooks recommends against SSRF. Null sends directly. Ambient
         * HTTP(S)_PROXY variables are never read. The guard still authorises
         * and pins each destination: the proxy only receives CONNECT to that
         * address. It is deployment config, never set per endpoint or call.
         */
        'egress_proxy' => env('OUTBOUND_EGRESS_PROXY'),

    ],

    'webhooks' => [

        'replay_tolerance_seconds' => $integer(env('OUTBOUND_WEBHOOK_TOLERANCE_SECONDS', 300)),

        'max_payload_bytes' => $integer(env('OUTBOUND_WEBHOOK_MAX_PAYLOAD_BYTES', 1_048_576)),

        'max_signatures' => $integer(env('OUTBOUND_WEBHOOK_MAX_SIGNATURES', 8)),

        'max_secrets' => $integer(env('OUTBOUND_WEBHOOK_MAX_SECRETS', 4)),

        /*
         * How long SecretRotator keeps the old primary signing after a
         * rotation, so consumers can switch keys without dropping messages.
         * A rotation may pass its own period; zero revokes the old key at once.
         */
        'secret_rotation_grace_seconds' => $integer(env('OUTBOUND_WEBHOOK_SECRET_ROTATION_GRACE_SECONDS', 86_400)),

        /*
         * RetrySchedule preset: "standard" (Standard Webhooks example) or
         * "short" ([10, 30, 60], migration window only).
         */
        'retry_preset' => env('OUTBOUND_WEBHOOK_RETRY_PRESET', 'standard'),

        'retry_jitter_seconds' => $integer(env('OUTBOUND_WEBHOOK_RETRY_JITTER', 30)),

        /*
         * Timeout of one webhook POST. Standard Webhooks "Request timeouts"
         * suggests 15-30 s; other outbound calls keep `http.timeout_seconds`
         * (5 s). An endpoint may override it, never above
         * `http.max_timeout_seconds`, and the chain deadline still applies.
         * The product's scheduler or job timeout must be longer.
         */
        'timeout_seconds' => $integer(env('OUTBOUND_WEBHOOK_TIMEOUT_SECONDS', 15)),

        /*
         * Honour Retry-After on 429, 502, 503 and 504: the retry never comes
         * sooner. A Retry-After above the cap stops automatic retries
         * (`exhausted`, `retry_after_exceeds_cap`) instead of being shortened.
         */
        'respect_retry_after' => $boolean(env('OUTBOUND_WEBHOOK_RESPECT_RETRY_AFTER', true)),

        // Effective ceiling 30 days: longer Retry-After values are read as 30 days.
        'retry_after_cap_seconds' => $integer(env('OUTBOUND_WEBHOOK_RETRY_AFTER_CAP_SECONDS', 86_400)),

        /*
         * Attempts in flight at once per endpoint, unless the endpoint sets
         * `max_concurrency`.
         */
        'default_max_concurrency' => $integer(env('OUTBOUND_WEBHOOK_DEFAULT_MAX_CONCURRENCY', 2)),

        /*
         * Days the encrypted body of a delivery is kept after dispatch, for
         * retries and manual redelivery (the maintainer's decision Q3 of
         * 2026-11-22: 30). At most 30: the boot fails above (fleet erasure
         * decision). A delivery about a person the product named at dispatch
         * keeps it until its longest possible retry plan ends, if later; one
         * about nobody named never longer. `outbound:prune-deliveries` then
         * clears it and keeps its hash and length.
         */
        'payload_retention_days' => $integer(env('OUTBOUND_WEBHOOK_PAYLOAD_RETENTION_DAYS', 30)),

        /*
         * Days a settled delivery row and its attempts are kept before
         * `outbound:prune-deliveries` deletes them. At least the payload
         * retention. Pending deliveries, and rows whose body has not
         * expired yet, are never deleted.
         */
        'delivery_retention_days' => $integer(env('OUTBOUND_WEBHOOK_DELIVERY_RETENTION_DAYS', 90)),

        /*
         * Schedule `outbound:prune-deliveries` daily, on one server and
         * without overlapping (fleet convention F9). Turn it off to schedule
         * the command yourself.
         */
        'schedule' => $boolean(env('OUTBOUND_WEBHOOK_SCHEDULE', true)),

        /*
         * Disable an endpoint at once on 410 Gone, and after
         * `no_success_days` without a success with at least
         * `min_consecutive_failures` failed attempts in a row. On by default
         * (standards review R8); an endpoint's `auto_disable` overrides it.
         */
        'auto_disable' => [
            'enabled' => $boolean(env('OUTBOUND_WEBHOOK_AUTO_DISABLE', true)),
            'no_success_days' => $integer(env('OUTBOUND_WEBHOOK_AUTO_DISABLE_NO_SUCCESS_DAYS', 5)),
            'min_consecutive_failures' => $integer(env('OUTBOUND_WEBHOOK_AUTO_DISABLE_MIN_CONSECUTIVE_FAILURES', 10)),
            // Email the endpoint's `created_by` user when it is disabled automatically.
            'notify_owner' => $boolean(env('OUTBOUND_WEBHOOK_AUTO_DISABLE_NOTIFY_OWNER', true)),
            // The product's page for an endpoint, `{endpoint}` being its public
            // id: the email's only link. Null sends the email without a link.
            'endpoint_url' => env('OUTBOUND_WEBHOOK_AUTO_DISABLE_ENDPOINT_URL'),
        ],

        /*
         * Allow WebhookSecret::parseAllowingLegacyRaw to accept non-whsec_
         * secrets. Off by default; products turn it on only during migration.
         */
        'allow_raw_legacy_secret' => $boolean(env('OUTBOUND_WEBHOOK_ALLOW_RAW_LEGACY_SECRET', false)),

        /*
         * Legacy formats by the name an endpoint's `legacy_profile` holds:
         * each value is a container binding of a LegacyWebhookProfileContract, for
         * example `['externa-1' => ExternaWebhookProfile::class]`. An endpoint
         * naming a profile that is not here is refused at every attempt.
         */
        'legacy_profiles' => [],

        /*
         * The product's own scope column on `webhook_endpoints` (for example
         * `project_id`), added by the product's migration. Null means one
         * instance-wide scope. Table names are fixed by the package.
         */
        'scope_column' => env('OUTBOUND_WEBHOOK_SCOPE_COLUMN'),

        /*
         * Table that `created_by` and `triggered_by` reference, with
         * null-on-delete. Null or empty keeps the columns without a foreign key.
         */
        'users_table' => env('OUTBOUND_WEBHOOK_USERS_TABLE', 'users'),

    ],

];
