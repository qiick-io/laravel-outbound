# Public API

The deprecation policy below governs the public API. Everything else in `src/` is marked `@internal` and may change in any release. `tests/Arch/PublicApiTest.php` verifies the class and configuration inventories, the delivery status cases and the signatures other packages call.

## Frozen contracts other packages build on

`qiick/laravel-oidc` and `qiick/laravel-mcp-oauth` build on these contracts.
They freeze at `1.0.0-rc.1` and change incompatibly only in a major release.

- **URL guard:** `RemoteUrlGuard::authorize()`, `tryAuthorize()` (`['ok' => true, 'destination' => AuthorizedDestination]` or `['ok' => false, 'reason' => string]`) and `assertBrowserUrlIsSafe()`, with `UrlGuardOptions`, `PortPolicyContract`, `UnsafeUrlException` and the `HostResolverContract` / `MetadataPolicyContract` seams. What it refuses is the contract (README, "Threat model", and `docs/security-checklist.md`); the order of its checks and the wording of a `reason` are not. A policy can only add blocked hosts.
  `AuthorizedDestination::normalizedUrl` uses a lowercased scheme and canonical host, elides the default port, and percent-encodes path, query and fragment bytes as needed. The pinned client sends that URL, with any first-hop query parameters supplied by the caller.
  The 2,048-byte limit applies to the input URL after trimming spaces. Percent-encoding can make `normalizedUrl` longer. Pass the original URL when authorising again.
- **Claim store:** `SeenWebhookIdStoreContract::claim(WebhookIdClaim $claim, int $ttlSeconds): bool` atomically reserves the scope and webhook id. `release(WebhookIdClaim $claim): void` atomically deletes only the record owned by the claim's token. Make a new claim with `WebhookIdClaim::generate($scope, $webhookId)`. On a failed store operation the package throws `WebhookIdStoreFailedException`.
- **Dedupe scope:** `StandardWebhookVerifier::verify(..., string $dedupeScope)` is mandatory. The caller owns its isolation: two tenants that pass the same scope share one webhook-id namespace, so a product passes a value unique per tenant and sender (for example the endpoint's public id).
- **Delivery status:** `WebhookDeliveryStatusEnum::Pending = 'pending'`, `Delivered = 'delivered'`, `Failed = 'failed'`, `Refused = 'refused'`, `Exhausted = 'exhausted'`, `Cancelled = 'cancelled'`; the backing values are stored in `webhook_deliveries.status`.
- **Subject reference:** `WebhookDeliveryCoordinator::dispatch(WebhookMessage $message, ?string $scope = null, ?string $subjectPublicId = null, ?string $organisationId = null)`; `subjectPublicId` is stored lower-case in `webhook_deliveries.subject_public_id` and is what `OutboundEraser` matches. `organisationId` (a UUID) reaches only that organisation's endpoints, null only instance-level ones; each delivery keeps the endpoint's organisation as a snapshot in `webhook_deliveries.organisation_id`.
- **Personal-data export:** `Qiick\Outbound\Export\OutboundExporter::export(string $userId, string $userPublicId, array $publicIds = [], ?string $organisationId = null): array`. It mirrors the eraser's stores and selection (narrowed, with an organisation, to that organisation's endpoints, the deliveries whose organisation snapshot is it, and their attempts), is read-only (no writes, events, cache reads or cleanup) and returns JSON-encodable data keyed by store: `{basis: 'observed', rows: list<array<string, scalar|null>>}`. Every store uses the conservative `observed` basis; a mixed store adds a scalar row-level `basis` (`provided` or `observed`) that overrides it. `webhook_endpoints` is mixed: the endpoint reference is `observed`, while the person-configured headers and webhook secret are `provided` presence rows with `value: null` and `secret: true`. A row about the person as subject holds the full permitted record; a record the person only created or acted on for somebody else holds `type`, `public_id`, `action` and `at` only. Internal signing material (`public_key`, `key_ref`) and receiver response headers are omitted entirely; no secret value is exported. `OutboundExporter::stream()` takes the same arguments and returns the same stores with `rows` as a one-pass `Generator`, for exports too large for memory.

Resolve `PinnedHttpClient`, `RemoteUrlGuard`, `StandardWebhookSigner`,
`StandardWebhookVerifier`, `SecretRotator`, `RetryPolicy` and
`WebhookDeliveryCoordinator` from the Laravel container. Their constructors
are `@internal`. The verifier requires a `SeenWebhookIdStoreContract` and returns
the winning `WebhookIdClaim` after successful verification.

## Isolated stacks and test fixtures

Use `OutboundHttpStackData::make()` for a caller-owned URL policy. It returns
an immutable pair of `guard` and `client` sharing that policy and the supplied
transport limits. Use `guard` alone when the integration only needs destination
authorization. The factory defaults refuse private hosts and require HTTPS.
Pass the integration's `allowPrivateHosts` setting and use `httpsOnly: false`
when preserving a policy that permits plain HTTP.

The optional `metadataPolicy` argument accepts a `MetadataPolicyContract`.
The guard adds its hosts and addresses to the built-in refusals for that stack,
even with private hosts allowed. Resolve and pass the policy explicitly to
reuse a container-bound implementation.

The isolated client sends directly and uses package request defaults with the
supplied `OutboundHttpLimits`. Resolve the container client when requests
need the configured egress proxy, `OutboundRequestBlockedEvent` dispatch,
or `outbound.http.*` default timeouts, deadline and byte limits.

In tests that resolve the client from Laravel, bind a stack backed by a fake
resolver and HTTP factory before resolving dependent services.

```php
use Illuminate\Http\Client\Factory as HttpFactory;
use Qiick\Outbound\Http\OutboundHttpStackData;
use Qiick\Outbound\Http\PinnedHttpClient;
use Qiick\Outbound\Testing\FakeHostResolver;
use Qiick\Outbound\Testing\FakeOutboundHttpFactory;

$http = FakeOutboundHttpFactory::fake([
    'https://receiver.example.test/hook' => HttpFactory::response('', 204),
])->preventStrayRequests();
$stack = OutboundHttpStackData::make(
    new FakeHostResolver(['receiver.example.test' => ['93.184.216.34']]),
    httpFactory: $http,
);
app()->instance(PinnedHttpClient::class, $stack->client);
```

The replacement uses the isolated settings described above. Pass
`limits: app(OutboundHttpLimits::class)` to retain the configured ceilings.
If a singleton already holds the previous client, forget that instance before
resolving it again.

For webhook fixtures, resolve `StandardWebhookSigner` from the Laravel
container. Bind a `SeenWebhookIdStoreContract` fixture before first resolving
`StandardWebhookVerifier` to use a test replay store.

## Classes, interfaces and enums

The public API covers class names, public members without an `@internal`
annotation and enum case names and backing values. The Eloquent models
expose their tables, columns, casts, relations and scopes.

### `Qiick\Outbound\Contracts`

- `HostResolverContract` (interface)
- `JitterSourceContract` (interface)
- `MetadataPolicyContract` (interface)
- `PortPolicyContract` (interface)
- `SeenWebhookIdStoreContract` (interface)
- `UserPublicIdResolverContract` (interface)
- `WebhookEndpointDisableSettingsContract` (interface)
- `WebhookEndpointNoticeRecipientsContract` (interface)
- `WebhookSecretResolverContract` (interface)

Every contract can be implemented by the product. The package provides defaults
for host resolution, jitter, id claims, user public id resolution, auto-disable,
owner notices and database-backed webhook signing secrets. A product
supplies a metadata or port policy when it needs additional restrictions.

For auto-disable, the package defaults to enabled with 5 days without success
and 10 consecutive failures. A product can bind
`WebhookEndpointDisableSettingsContract` to resolve defaults from the
endpoint's authorised product settings. It supplies
`WebhookEndpointDisableSettingsData` for each recorded receiver failure.
Both thresholds must be at least one. Return null to use the package defaults when
settings are unavailable. The worker reports exceptions raised while resolving
settings and uses those same defaults. An explicit `webhook_endpoints.auto_disable`
value overrides `isEnabled`. When enabled, HTTP 410 disables immediately.
The same threshold values guard the atomic update against concurrent success.

Automatic disable notices target the endpoint creator by default, when
notifiable. A product binds `WebhookEndpointNoticeRecipientsContract` to
choose recipients for the endpoint's scope. An empty iterable sends no email.
`WebhookEndpointDisabledEvent` still fires for both automatic and manual disables.

### `Qiick\Outbound\Delivery`

- `DuplicateWebhookDeliveryException` (class)
- `WebhookDeliveryConcurrencyException` (class)
- `WebhookDeliveryCoordinator` (class)
- `WebhookDeliveryStorageException` (class)
- `WebhookEndpointDisableSettingsData` (class)

### `Qiick\Outbound\Enums`

- `OutboundTransportErrorKindEnum` (enum)
- `WebhookAttemptStatusEnum` (enum)
- `WebhookAttemptTriggerEnum` (enum)
- `WebhookDeliveryStatusEnum` (enum)
- `WebhookDeliveryTriggerEnum` (enum)
- `WebhookEndpointDisabledReasonEnum` (enum)
- `WebhookExhaustedReasonEnum` (enum)
- `WebhookRetryPresetEnum` (enum)
- `WebhookSignatureSchemeEnum` (enum)

### `Qiick\Outbound\Erasure`

- `ErasureReport` (class)
- `OutboundEraser` (class)

### `Qiick\Outbound\Events`

- `OutboundRequestBlockedEvent` (class)
- `SubjectErasedEvent` (class)
- `WebhookDeliveredEvent` (class)
- `WebhookDeliveryFailedEvent` (class)
- `WebhookEndpointDisabledEvent` (class)
- `WebhookRedeliveryRequestedEvent` (class)
- `WebhookSignedEvent` (class)

### `Qiick\Outbound\Export`

- `OutboundExporter` (class)

### `Qiick\Outbound\Http`

- `EgressProxy` (class)
- `HttpRequestOptions` (class)
- `OutboundHttpException` (class)
- `OutboundHttpLimits` (class)
- `OutboundHttpStackData` (class)
- `OutboundRequest` (class)
- `PinnedHttpClient` (class)

### `Qiick\Outbound\Laravel`

- `OutboundServiceProvider` (class)

### `Qiick\Outbound\Models`

- `WebhookDelivery` (class)
- `WebhookDeliveryAttempt` (class)
- `WebhookEndpoint` (class)
- `WebhookEndpointSecret` (class)
- `WebhookSubscription` (class)

### `Qiick\Outbound\Notifications`

- `WebhookEndpointDisabledNotification` (class)

### `Qiick\Outbound\Retry`

- `RetryAfter` (class)
- `RetryDecision` (class)
- `RetryPolicy` (class)
- `RetrySchedule` (class)
- `SystemRandomizer` (class)

### `Qiick\Outbound\Ssrf`

- `AuthorizedDestination` (class)
- `DnsHostResolver` (class)
- `RemoteUrlGuard` (class)
- `UnsafeUrlException` (class)
- `UrlGuardOptions` (class)

### `Qiick\Outbound\Testing`

- `FakeHostResolver` (class)
- `FakeOutboundHttpFactory` (class)
- `FakeSeenWebhookIdStore` (class)

### `Qiick\Outbound\Webhooks`

- `CacheSeenWebhookIdStore` (class)
- `DatabaseWebhookSecretResolver` (class)
- `DuplicateWebhookIdException` (class)
- `InvalidWebhookSignatureException` (class)
- `SecretRotator` (class)
- `SignedWebhook` (class)
- `StandardWebhookSigner` (class)
- `StandardWebhookVerifier` (class)
- `UnsupportedWebhookIdCacheStoreException` (class)
- `WebhookException` (class)
- `WebhookIdClaim` (class)
- `WebhookIdStoreFailedException` (class)
- `WebhookMessage` (class)
- `WebhookSecret` (class)
- `WebhookSigningSet` (class)

## Config keys and environment variables

Every key of `config/outbound.php` (types and defaults in the README, "Configuration"). A value of the wrong type stops the boot, naming the key; a key missing from an older published copy takes the shipped default.

### Environment standard and deployment exceptions

The host owns network trust and supplies the same values to web and worker
processes before building the configuration cache. Product permissions
govern changes to individual endpoints and the settings read by the webhook
contracts. Leave both trust exceptions at their shipped defaults unless
the deployment requires a broader network policy.

| Deployment exception | Default | When the host supplies it |
| --- | --- | --- |
| `OUTBOUND_ALLOW_PRIVATE_HOSTS` | `false` | A deployment intentionally routes Outbound to internal peers. This sets the package-wide ceiling. A webhook endpoint also needs explicit product-side opt-in. Non-webhook callers inherit the ceiling and can narrow it per call. The guard still blocks cloud metadata and prohibited address types. `outbound:check` warns when this exception is active. |
| `OUTBOUND_HTTPS_ONLY` | `true` | A deployment with a legacy peer that can only speak HTTP may set `false`. This relaxes the package-wide scheme requirement. Callers and endpoints can still require HTTPS. `outbound:check` warns when this exception is active. |
| `OUTBOUND_WEBHOOK_TOLERANCE_SECONDS` | `300` | Override only for a deployment with a different acceptable clock skew. The tolerance applies to past and future timestamps. Boot accepts integers from 1 to 3600 seconds. A wider window accepts older signed messages and retains id claims longer. |
| `OUTBOUND_EGRESS_PROXY` | unset | Use a deployment-managed filtering forward proxy when outbound traffic must pass through it. The guard still authorises and pins each destination. |
| `OUTBOUND_PREVIOUS_KEYS` | unset | Provide old keys during an encryption key-size change when they cannot go in Laravel's `APP_PREVIOUS_KEYS`. Keep them available until `outbound:reencrypt` succeeds and retained backups have a recovery path. |
| `OUTBOUND_ACCEPT_LEGACY_ENCRYPTION` | `false` | Set `true` only during the upgrade from `1.0.0-rc.5` or earlier, until `outbound:reencrypt` has rewritten the encrypted columns ([steps](../UPGRADING.md#encrypted-columns)). `outbound:check` warns while legacy rows are left and fails once none are, until you remove it. It has no effect once the conversion is recorded in `webhook_encryption_conversions`. |
| `OUTBOUND_WEBHOOK_AUTO_DISABLE_ENDPOINT_URL` | unset | A host with an endpoint management page can provide its URL template for email links. With no template, the notification has no link. |

Other environment-backed entries below control deployment wiring, resource
limits, retention, or key rotation. Retry presets, jitter, timeout and default
concurrency are PHP defaults. Products can persist per-endpoint preset, timeout
and concurrency through authorised writes. The delivery coordinator always
honours `Retry-After` on 429, 502, 503 and 504 within its retry budget.

### Supported keys

| Key | Environment variable |
| --- | --- |
| `outbound.migrations.load` | `OUTBOUND_MIGRATIONS_LOAD` |
| `outbound.encryption.previous_keys` | `OUTBOUND_PREVIOUS_KEYS` |
| `outbound.encryption.should_accept_legacy` | `OUTBOUND_ACCEPT_LEGACY_ENCRYPTION` |
| `outbound.ssrf.allow_private_hosts` | `OUTBOUND_ALLOW_PRIVATE_HOSTS` |
| `outbound.ssrf.https_only` | `OUTBOUND_HTTPS_ONLY` |
| `outbound.http.timeout_seconds` | `OUTBOUND_TIMEOUT_SECONDS` |
| `outbound.http.connect_timeout_seconds` | `OUTBOUND_CONNECT_TIMEOUT_SECONDS` |
| `outbound.http.max_timeout_seconds` | `OUTBOUND_MAX_TIMEOUT_SECONDS` |
| `outbound.http.max_connect_timeout_seconds` | `OUTBOUND_MAX_CONNECT_TIMEOUT_SECONDS` |
| `outbound.http.total_deadline_seconds` | `OUTBOUND_TOTAL_DEADLINE_SECONDS` |
| `outbound.http.max_response_bytes` | `OUTBOUND_MAX_RESPONSE_BYTES` |
| `outbound.http.egress_proxy` | `OUTBOUND_EGRESS_PROXY` |
| `outbound.webhooks.replay_tolerance_seconds` | `OUTBOUND_WEBHOOK_TOLERANCE_SECONDS` |
| `outbound.webhooks.max_payload_bytes` | `OUTBOUND_WEBHOOK_MAX_PAYLOAD_BYTES` |
| `outbound.webhooks.max_signatures` | `OUTBOUND_WEBHOOK_MAX_SIGNATURES` |
| `outbound.webhooks.max_secrets` | `OUTBOUND_WEBHOOK_MAX_SECRETS` |
| `outbound.webhooks.secret_rotation_grace_seconds` | `OUTBOUND_WEBHOOK_SECRET_ROTATION_GRACE_SECONDS` |
| `outbound.webhooks.retry_preset` | — |
| `outbound.webhooks.retry_jitter_seconds` | — |
| `outbound.webhooks.timeout_seconds` | — |
| `outbound.webhooks.retry_after_cap_seconds` | `OUTBOUND_WEBHOOK_RETRY_AFTER_CAP_SECONDS` |
| `outbound.webhooks.default_max_concurrency` | — |
| `outbound.webhooks.max_attempts` | `OUTBOUND_WEBHOOK_MAX_ATTEMPTS` |
| `outbound.webhooks.max_concurrency` | `OUTBOUND_WEBHOOK_MAX_CONCURRENCY` |
| `outbound.webhooks.payload_retention_days` | `OUTBOUND_WEBHOOK_PAYLOAD_RETENTION_DAYS` |
| `outbound.webhooks.delivery_retention_days` | `OUTBOUND_WEBHOOK_DELIVERY_RETENTION_DAYS` |
| `outbound.webhooks.schedule` | `OUTBOUND_WEBHOOK_SCHEDULE` |
| `outbound.webhooks.auto_disable.endpoint_url` | `OUTBOUND_WEBHOOK_AUTO_DISABLE_ENDPOINT_URL` |
| `outbound.webhooks.scope_column` | `OUTBOUND_WEBHOOK_SCOPE_COLUMN` |
| `outbound.webhooks.users_table` | `OUTBOUND_WEBHOOK_USERS_TABLE` |

## Commands

- `outbound:work-deliveries {--limit=50} {--max-seconds=} {--skip-slow}`: sends the due attempts; `--skip-slow` (`WebhookDeliveryCoordinator::work(int $limit, ?int $maxSeconds = null, bool $shouldSkipSlow = false)`) leaves out endpoints in the slow lane.
- `outbound:prune-deliveries {--dry-run}`: clears expired bodies and deletes settled rows past their retention; scheduled by the package daily on one server unless `outbound.webhooks.schedule` is off.
- `outbound:reencrypt {--dry-run}`: rewrites encrypted secrets, headers and bodies that are not under the current envelope, `APP_KEY` and `app.cipher`; exit `1` when a row cannot be decrypted, is in a refused legacy format, holds a body that does not match its digest or a legacy value that is no valid secret or header map (README, "Encryption at rest and key rotation"). The first complete run records the legacy conversion, together with the rewritten rows and only when `outbound:check` passes; until then a failed run changes nothing, and after that a legacy row is always refused. Exit `1` when the migrations have not run.
- `outbound:check` exits `1` on deploy problems, including old command names still scheduled, encrypted columns in a refused legacy format, and the legacy encryption switch left on after the upgrade. It reports active private-network and plain-HTTP exceptions as warnings, and a users table without the `public_id` the default `UserPublicIdResolverContract` reads. It also names the replacements for `outbound:webhooks:work` and `outbound:webhooks:prune`.

## Events

All in `Qiick\Outbound\Events`, dispatched synchronously (listeners must not throw; README, "Webhook delivery"). Their public properties are the payload:

| Event | Public payload |
| --- | --- |
| `OutboundRequestBlockedEvent` | `host`, `reason` |
| `SubjectErasedEvent` | `report` (`ErasureReport`) |
| `WebhookDeliveredEvent` | `deliveryPublicId`, `eventId`, `endpointPublicId`, `attempt`, `deliveredAt` (after commit) |
| `WebhookDeliveryFailedEvent` | `deliveryPublicId`, `endpointPublicId`, `eventType`, `reason` (`WebhookExhaustedReasonEnum`), `attempts`, `failedAt` |
| `WebhookEndpointDisabledEvent` | `endpointPublicId`, `reason` (`WebhookEndpointDisabledReasonEnum`), `disabledAt` |
| `WebhookRedeliveryRequestedEvent` | `endpointPublicId`, `deliveryCount`, `trigger` (`WebhookAttemptTriggerEnum`), `triggeredBy`, `deliveryPublicId`, `from`, `until`, `statuses` (`list<WebhookDeliveryStatusEnum>`) |
| `WebhookSignedEvent` | `webhookId`, `webhookTimestamp`, `signatureCount`, `payloadBytes` |

They carry public ids, never a secret, body or internal user id. `WebhookRedeliveryRequestedEvent::$triggeredBy` is `?string`: the asking user's public id, or null when the product has no public id for them. The coordinator asks `UserPublicIdResolverContract` and accepts only a UUID; the `redeliver()` argument remains the internal user id, which stays in the delivery and attempt columns.

## Tables

`webhook_endpoints`, `webhook_endpoint_secrets`, `webhook_subscriptions`, `webhook_deliveries`, `webhook_delivery_attempts`, `webhook_encryption_conversions`, `webhook_worker_time`, with the columns of their `create_` migrations in `database/migrations/` and of the later additive ones (`webhook_endpoints.slow_strikes` and `paused_until`, worker state that products only read).

| Field | Contract |
| --- | --- |
| `webhook_delivery_attempts.receiver_request_id` | `string(128)`, the receiver's `X-Request-Id`, sanitised to the token alphabet (`A-Z a-z 0-9 . _ : -`), then stored whole or null and never silently truncated. The old `request_id` name is gone. |
| `webhook_endpoints.payload_version`, `webhook_deliveries.payload_version`, `webhook_endpoint_secrets.scheme` | The version fields. There is no generic `schema_version` column: no consumer reads a generic row-format value. |
| `webhook_endpoint_secrets.scheme` | `VARCHAR(64)`, with `v1` for HMAC-SHA256 and `v2a` reserved. |
| `webhook_endpoint_secrets.public_key`, `key_ref` | Nullable `TEXT`, reserved for public keys and external key-version references. |
| `webhook_delivery_attempts.signature_schemes` | `TEXT` containing the comma-separated schemes recorded for an attempt. |
| `webhook_deliveries.payload_hash` | Nullable `VARCHAR(160)` with a tagged digest such as `sha256:<hex>`. |
| `webhook_endpoints.verified_at`, `webhook_delivery_attempts.pinned_address` | Reserved for endpoint verification and transport diagnostics, respectively. |
| `webhook_subscriptions.filter` | Reserved for payload filters. `dispatch()` does not read it: a subscription with a filter still receives every event of its type. |
| `webhook_encryption_conversions` | Internal: one row per `format` (`v2`) whose conversion is complete, with `completed_at`. Do not write to it. |
| `webhook_worker_time` | Internal: the delivery worker's decaying time account per unit, keyed by a SHA-256 hash of the organisation, scope value or endpoint. Do not write to it. |
| Every date column | `dateTime`, including `created_at`, `updated_at`, `deleted_at` and `attempted_at` (millisecond precision); PHP writes UTC. `created_at` and `updated_at` are explicit non-null columns with no database default; `deleted_at` stays nullable for soft deletes. |

`created_by`, `triggered_by`, `next_attempt_triggered_by` and `claimed_triggered_by` are nullable unsigned bigint columns. A configured `outbound.webhooks.users_table` adds foreign keys to that table's bigint `id`. A product with non-bigint user ids sets the key to null or empty and leaves these columns null. `redeliver()` accepts an integer initiator and `UserPublicIdResolverContract::publicId()` accepts an integer user id, so the package cannot record a non-bigint initiator. The publish tags `outbound-config` and `outbound-migrations` are public too.

The package reserves `WebhookDeliveryStatusEnum::Failed` and `::Refused`,
`WebhookDeliveryTriggerEnum::Manual`, `::Bulk` and `::Test`, and
`WebhookAttemptTriggerEnum::Test`. Workers record individual failures on the
attempt; the delivery moves from pending to delivered, exhausted or cancelled.

Product policies must authorize actions against the endpoint's current
`organisation_id` before using a route-bound model for redelivery, disablement
or secret rotation. An endpoint can move between organisations. Each delivery
retains its dispatch-time organisation, and the package refuses to send or
redeliver it while the endpoint's organisation differs from that snapshot.

The 1.0 schema has one create migration per table. It includes the delivery
subject reference, nullable payload hash and active-claim initiator in the
delivery table's create migration. The measured claim plan used the existing
indexes, so it requires no additional index.
[#50 query plan](https://github.com/qiick-io/laravel-outbound/issues/50#issuecomment-7217419740)

## Cache keys

Webhook-id dedupe claims use the prefix `outbound:whid:v1:`; each key is scoped by the claim's `(scope, webhook-id)` pair. The prefix was `outbound:whid:` before `1.0.0-rc.1`. A product that reads or clears these keys directly must use the versioned prefix.

## Routes and error codes

None: the package registers no route and answers no HTTP request, so it has no `error` codes of the fleet registry. Its exceptions are public classes above; their messages are not a contract.

## Deprecation policy

This package follows [Semantic Versioning](https://semver.org/spec/v2.0.0.html):

- **Deprecation in minor releases:** a deprecated public API (class, method, interface, config key, environment variable, command, event) is marked `@deprecated`, listed in `CHANGELOG.md` under `Deprecated` and in `UPGRADING.md` with its replacement, and keeps working for at least one minor release.
- **Removal in major releases only:** nothing public is removed or changed incompatibly within a major version; removals wait for the next major.
- **Contracts:** adding a method to an app-implemented Contract is a breaking change that requires a major release, because product classes must implement it. New capabilities within a major go in a separate optional interface. All Contracts listed above are app-implemented; none is consumed-only.
- **Release candidate:** beta upgrades can break and are documented in
  `UPGRADING.md`. The public API freezes at `1.0.0-rc.1`, and later schema
  changes use new migrations with a tested upgrade path.
