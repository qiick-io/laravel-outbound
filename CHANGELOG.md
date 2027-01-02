# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [1.0.0-rc.11] - 2027-01-02

### Security

- Redact outbound HTTP and webhook credentials, signing material and private request data in native dumps, Symfony VarDumper and JSON. Use model references for PHP serialization of secret-bearing webhook models. Raw inspection of public wire properties still exposes their values.

### Upgrade notes

- PHP serialization of request, signing and ID-claim objects, and of webhook models with sensitive attributes loaded, now throws. Default JSON and model arrays drop credential fields, including the endpoint `url`. See [UPGRADING.md](UPGRADING.md#to-100-rc11).

## [1.0.0-rc.10] - 2026-12-31

### Added

- **`outbound:work-deliveries --skip-slow`.** A worker that never sends to slow-lane endpoints, for a second schedule entry beside the main worker.

### Fixed

- **Webhook delivery fairness.** A timed-out endpoint is paused with backoff (30 s, doubling to 32 min) instead of being tried again every run. Endpoints with a recent slow attempt, or no success yet, go to a slow lane that is paced behind healthy work. Worker time accounts now add up across parallel workers instead of overwriting each other. Endpoints without an organisation, scope value or creator share one fairness unit. The worker reads the due deliveries of a unit's further endpoints in one query.

- **Webhook delivery.** A run counts as shared once it has seen two fairness units, also when they arrive in different batches. Each send after that gets the shared per-send share. The candidate batch again keeps at most `--limit` further endpoints in memory.

### Upgrade notes

- Run `php artisan migrate` before restarting the delivery workers: a new migration adds `webhook_endpoints.slow_strikes` and `webhook_endpoints.paused_until`. See [UPGRADING.md](UPGRADING.md#to-100-rc10).

## [1.0.0-rc.9] - 2026-12-31

### Changed

- **Project governance.** The governance and contribution guides document maintainer responsibilities and private reporting. The code of conduct includes the full Contributor Covenant 2.1. The governance file records the live F15 repository-control exceptions.

- **Agent standards sync.** Bumped the app-ui standards pin so managed agent files use visible block delimiters instead of HTML comments, matching qiick-io/externa-core#1161 and qiick-io/signaculum-core#578.

- **Docs.** The README requirements now name `proc_open` and the PHP CLI, which webhook sends need to resolve host names within their deadline. The README also says that the default disable notice does not check the creator's current access and that `SecretRotator::rotate()` does not cap the grace period. `docs/public-api.md` lists `webhook_subscriptions.filter` as reserved: `dispatch()` does not read it.

- **Webhook delivery.** The delivery worker now carries each organisation's worker time from one run to the next, gives endpoints without an organisation their own share (by scope value, else by creator, else by endpoint), takes further batches of due deliveries within a run, lets a single send in a shared run use a sixth of `--max-seconds` (at least the connect timeout), and starts no send it cannot give that share. See [UPGRADING.md](UPGRADING.md).

- **Webhook delivery.** `outbound:prune-deliveries` deletes worker time accounts idle for ten half-lives.
- **Webhook delivery.** Endpoint headers can no longer set `Content-Length`, `Transfer-Encoding`, `Connection`, `Expect`, `TE`, `Upgrade` or `Proxy-Authorization`.
- **Verifier.** `StandardWebhookVerifier` and `StandardWebhookSigner` refuse a `webhook-id` over 191 bytes.
- **Export.** `OutboundExporter` no longer exports `receiver_request_id` and `pinned_address` of delivery attempts.
- **HTTP client.** `PinnedHttpClient` keeps only TCP tuning from the curl options of an injected HTTP factory; the client's redirect, protocol, pinning, timeout, proxy and TLS settings always win.
- **Docs.** The README says that with private hosts allowed, link-local addresses outside the metadata list are reachable.

### Upgrade notes

- Run `php artisan migrate`: a new migration creates the `webhook_worker_time` table.
- Export orchestrators and fixtures that expect `receiver_request_id` or `pinned_address` in attempt rows must drop them. Integrations that passed other curl options through an injected HTTP factory lose them; see [UPGRADING.md](UPGRADING.md).

## [1.0.0-rc.8] - 2026-12-28

### Added

- `OutboundHttpStackData::make()` accepts an optional `metadataPolicy` argument to add destination refusals for a single integration.

### Upgrade notes

- Update the package as usual. Products with a separate metadata policy can pass it to the public factory. See [UPGRADING](UPGRADING.md#to-100-rc8).

## [1.0.0-rc.7] - 2026-12-27

### Changed

- Updated webhook delivery scheduling and outbound request timing.

### Fixed

- **`outbound:reencrypt` memory.** The command read 1,000 rows at a time, bodies included, so 1,000 stored deliveries of 100 KB ended it at PHP's default 128 MB limit, also when no row needed a rewrite. It now reads 25 rows at a time.

### Security

- **Encryption at rest.** `outbound:reencrypt` now records in the database that the conversion of legacy values is complete. After that they are refused for good, even with `OUTBOUND_ACCEPT_LEGACY_ENCRYPTION=true`. The converted rows and the record are committed together, only when every row is valid and `outbound:check` passes. If anything fails, nothing changes. A new installation starts with the conversion recorded.

### Upgrade notes

- Review endpoint overrides and enable `proc_open` for bounded DNS resolution before restarting the delivery workers. Follow [UPGRADING](UPGRADING.md#webhook-delivery-and-http).

- Run `php artisan migrate` to add `webhook_encryption_conversions`. If you publish the package migrations, copy the new file first. Installations already converted on `1.0.0-rc.6` need no further re-encryption. Follow [UPGRADING](UPGRADING.md#to-100-rc7).

## [1.0.0-rc.6] - 2026-12-26

### Changed

- **Browser URL check.** `RemoteUrlGuard::assertBrowserUrlIsSafe()` now refuses a host that is not a host name or an IP literal, as `authorize()` already did: for example a host with a backslash or a space, which PHP and a browser read as two different hosts. The host allowlist and the port policy of `UrlGuardOptions` still apply to `authorize()` only.

- **HTTP request options.** A timeout or response size that `HttpRequestOptions` does not name now uses the configured `outbound.http` value instead of a fixed 5 s, 3 s and 1 MiB. `outbound.http.max_response_bytes` is also a ceiling: a call that asks for more throws `InvalidArgumentException` before anything is sent.

- **Support policy.** `SECURITY.md` says how long a major version is supported. The current major version gets every fix. The previous one gets security fixes for 6 months after the next one ships, and never past the end of security support of the newest Laravel version it supports. New Laravel versions are added in minor releases.

### Security

- **Encryption at rest.** Endpoint secrets, endpoint headers and delivery bodies are now encrypted for the row, column and endpoint they belong to, and a body is sent or exported only when it matches the digest stored at dispatch. Values in the earlier formats are refused until they are re-encrypted. `outbound:check` fails while any are left.

### Upgrade notes

- **Every installation must do this.** Stop the queue workers, deploy, run `php artisan outbound:reencrypt` once with `OUTBOUND_ACCEPT_LEGACY_ENCRYPTION=true`, remove the variable and restart the workers. Workers still on `1.0.0-rc.5` cannot read the new rows, and without the command pending deliveries are refused. Follow [UPGRADING](UPGRADING.md#encrypted-columns).

- Raise `OUTBOUND_MAX_RESPONSE_BYTES` if one of your calls needs more than its value (1 MiB by default). `maxResponseBytes: null` no longer removes the limit. See [UPGRADING](UPGRADING.md#http-request-options).

## [1.0.0-rc.5] - 2026-12-25

### Added

- **Streaming export.** `OutboundExporter::stream()` returns the same stores as `export()` with the rows as generators, so a product can write an export of any size without holding it in memory. `export()` keeps its result and still needs memory for every row.

- **Delete an endpoint for good.** `WebhookDeliveryCoordinator::purgeEndpoint()` removes an endpoint with its deliveries, attempts, secrets and subscriptions. Until now a soft-deleted endpoint kept its URL, headers and secrets, and `forceDelete()` failed on their foreign keys. Call it before you delete a project or organisation that owns endpoints.

- **Deploy check.** `outbound:check` fails when the configured webhook scope column is missing, and says when the column is numeric, so that `dispatch()` takes an integer scope.

- **Deploy check.** `outbound:check` warns when `outbound:work-deliveries` is not on the schedule, because stored deliveries are then never sent. It stays a warning: a product may run the worker from a job of its own.

### Changed

- README and install docs no longer pin the current release candidate. Install with `qiick/laravel-outbound:^1.0@rc` until `1.0.0`. The Packagist badge includes prereleases.
- `conventions.adopted` drops F38 until `SECURITY.md` records the 2028-03-17 support date at the 1.0.0 tag. The F38 divergence stays for the historical 0.1.x line.

- **Contributing:** a pull request now records its changes in its own file in `changelog.d/` instead of `CHANGELOG.md`. The release pull request folds the files into the new version section. CI fails when a pull request adds lines under `[Unreleased]`.

- **Deploy check.** `outbound:check` warns when the configured users table has no `public_id` column and the product binds no `UserPublicIdResolverContract`. Redelivery events then carry a null `triggeredBy`. The command still exits `0`.
- **Install docs.** The install steps in the README now include `php artisan migrate`.

### Fixed

- **Redelivery under strict models.** `redeliver()` accepts a delivery taken from a listing when `Model::shouldBeStrict()` is on, instead of throwing `LazyLoadingViolationException`.

- **Webhook endpoint timeout.** `WebhookEndpoint` refuses a `timeout_seconds` below 1 with an `InvalidArgumentException`. Before, the value was stored and every send to the endpoint was refused. An endpoint that already stores such a value now uses `outbound.webhooks.timeout_seconds`.

### Security

- **Webhook scope.** `dispatch()` refuses a scope that is not an integer when the configured scope column is numeric. MySQL and MariaDB compared only the leading digits, so an event dispatched with a UUID scope, as the README showed, could be delivered to the endpoints of another project. Applications without a scope column are not affected (GHSA-r3pv-xv7j-p946).
- **Oversized error responses.** A 4xx or 5xx response over `max_response_bytes`, or one that breaks off, now throws `OutboundHttpException` like any other response. It used to surface as Laravel's `RequestException`, which carried the response and put the start of its body, line breaks included, into the application log. Such a webhook attempt now counts towards disabling the endpoint (GHSA-47xv-f877-7fwf).

### Upgrade notes

- If `outbound.webhooks.scope_column` names an integer column, pass that integer as the dispatch scope. If you passed a UUID, delete the deliveries stored for the wrong project before you restart the workers, and dispatch the missed events again. No schema migration is required. See [UPGRADING](UPGRADING.md#to-100-rc5).

- Run one delivery worker with a higher `--limit` instead of several in parallel until after 1.0.
- The daily prune does not remove soft-deleted endpoints. Call `purgeEndpoint()` to remove one for good.

## [1.0.0-rc.4] - 2026-12-22

### Upgrade notes

- Validate HTTP and webhook numeric limits at boot, drain in-flight attempts
  and restart the delivery workers together. Review destinations against the
  expanded cloud metadata and special-purpose blocks. No schema migration is
  required. See [UPGRADING](UPGRADING.md#to-100-rc4).

### Security

- Extend cloud metadata and special-purpose IP restrictions and redact
  outbound request data from exception stack arguments.
- Honor product resolver and metadata bindings installed during provider boot.

### Fixed

- Enforce endpoint concurrency and keep one active primary during webhook
  secret rotation under MySQL repeatable-read isolation.
- Process large erasure and export requests in batches and clear metadata on
  deliveries about the person and their attempts.
- Count a slow DNS lookup that outlasts an owned lease as a refused attempt
  and apply retry backoff from the end of the lookup.
- Reject invalid numeric configuration at boot and oversized webhook payloads
  before creating deliveries. See [Upgrading](UPGRADING.md#to-100-rc4).

## [1.0.0-rc.3] - 2026-12-21

### Upgrade notes

- Fix negative retry settings, drain in-flight attempts and restart the delivery workers together. No schema migration is required. See [UPGRADING](UPGRADING.md#to-100-rc3).

### Fixed

- Reject negative webhook retry jitter and Retry-After caps at boot. Both
  settings still accept zero.
- Ignore stale webhook attempt results after another worker takes over the
  lease, and check lease ownership again before starting transport.
- Use only free concurrency when selecting due deliveries so a saturated
  endpoint leaves batch capacity for other endpoints.
- Exhaust delivery when the receiver's `Retry-After` exceeds the effective
  cap, even when the configured cap is 30 days or more. Measure accepted
  delays from receipt of the response.

## [1.0.0-rc.2] - 2026-12-17

### Upgrade notes

- Requires `guzzlehttp/guzzle` `^7.19.1 || ^8.8.1` (PKSA-m2sm-vwsc-j9wy). Run
  `composer update guzzlehttp/guzzle` with the package. See
  [Upgrading](UPGRADING.md#to-100-rc2).

### Security

- Require Guzzle `^7.19.1 || ^8.8.1` to include the fix for
  [PKSA-m2sm-vwsc-j9wy](https://github.com/guzzle/guzzle/security/advisories/GHSA-jxpx-53gf-mvvw).

### Changed

- The security policy names `1.x` as the first supported line, with its end
  date set at the 1.0.0 release, and describes security releases, CVE IDs,
  release SBOMs, build provenance and signed tags.
- Pull request titles accept the `security` Conventional Commit type.
- Record that public value classes, package roles and boolean options keep
  their current names for 1.0, and an architecture test rejects new ones. See
  [ADR 0010](docs/adr/0010-public-names-keep-domain-terms-for-1-0.md).

## [1.0.0-rc.1] - 2026-12-13

### Upgrade notes

- Reset the five webhook tables on disposable beta databases to pick up the RC
  create migrations. Run `outbound:check` after the reset. See
  [Upgrading from a beta](UPGRADING.md#upgrading-from-a-beta) for the reset and
  options for product-managed databases.
- Migrate webhook defaults and owner notices to the product bindings or
  endpoint settings before resuming workers. Remove retired environment
  variables and published keys, and rebuild the config cache. See
  [Upgrading](UPGRADING.md#to-100-rc1).
- The RC freezes published migrations. Later upgrades use additive, lossless
  migrations with a tested path from the previous release.

### Changed

- Raise the minimum PHP version from 8.3 to 8.4.
- Require HTTPS by default and use the configured HTTP timeouts when the
  container client sends without explicit request options.
- Bound endpoint attempts and concurrency by deployment settings. Set payload
  expiry no later than 30 days after dispatch.
- Widen signing scheme names, recorded scheme lists and KMS references in the
  create migrations. Check the new column types in `outbound:check`.
- Move all interfaces into `Qiick\Outbound\Contracts` and mark the former
  `DeliveryAttempt` value object internal.
- Use the product's auto-disable settings and notice recipient contracts.
  The defaults disable on 410 or after five days without success and ten
  consecutive failures, and notify the endpoint's creator when available.
- Honour the receiver's `Retry-After` on overload responses within the
  retry limits. Retry preset, jitter, timeout and concurrency defaults are
  configured in PHP.

### Fixed

- Send the URL normalised by the guard, including lowercased scheme and host,
  omitted default ports and percent-encoded path and query text.
- Preserve UTF-8 bytes during URL parsing and use the canonical host when
  checking the origin of redirects.
- Skip paused webhook endpoints when selecting a batch so they leave room
  for other endpoints' deliveries.
- Report errors reading the product's auto-disable settings and apply the
  package defaults so an unavailable settings source cannot prevent a disable.
- Require portable visible ASCII webhook ids. Write erasure timestamps in UTC
  and honour explicitly named timezones when parsing a model date.
- Retry transient lease conflicts and continue the worker batch if a claim
  fails.

### Added

- Root `llms.txt` and a README "what / who / not for" section so agents, GitHub and Packagist share one description.
- `webhook_endpoints.organisation_id` (the fleet's standard tenant column) and
  its snapshot on `webhook_deliveries`; `dispatch(..., organisationId:)` reaches
  only that organisation's endpoints; erasure and export narrow to an
  organisation. Supersedes review decision R2. A delivery whose endpoint has
  since moved to another organisation is never claimed, sent or redelivered,
  and an export never lists the moved endpoint's new secret.
- `outbound:reencrypt {--dry-run}` rewrites rows still under an old key,
  cipher or the bare legacy format, and fails on any row it cannot decrypt.
- `outbound.encryption.previous_keys` (`OUTBOUND_PREVIOUS_KEYS`): old keys
  of another AES key size than the current cipher, which Laravel's
  `APP_PREVIOUS_KEYS` refuses.

### Removed

- The unused `outbound.http.max_redirects` key and `OUTBOUND_MAX_REDIRECTS`.
  Redirect following remains an explicit per-call choice.
- The legacy webhook bridge, including `LegacyWebhookProfileContract`,
  `WebhookSecret::parseAllowingLegacyRaw()`, and the `allow_raw_legacy_secret`
  and `legacy_profiles` configuration keys. Delivery uses Standard Webhooks and
  requires `whsec_` signing secrets. Fresh installs omit
  `webhook_endpoints.legacy_profile` and `webhook_endpoint_secrets.is_legacy_raw`.
  See `UPGRADING.md` for existing endpoints.
- `OrganisationScopeUnsupportedException`: erasure and export now honour an
  organisation.
- The package beta upgrade migration. The five create migrations define
  the RC schema and products that preserve beta data own that transition.
- The webhook auto-disable, owner-notice and `Retry-After` switches, and the
  webhook behaviour environment overrides listed in the upgrade guide.

### Security

- Refuse raw ASCII control characters in server and browser URLs, and block
  IPv4-translated IPv6 addresses for both literal hosts and DNS answers.
- Document private-network and plain-HTTP access as deployment trust
  exceptions with public-only, HTTPS defaults. `outbound:check` warns when
  either exception is active.
- Store each egress proxy's transport URL in an instance-local PHP
  `SensitiveParameterValue`. This replaces the process-wide weak map and
  keeps credentials redacted in diagnostic output.
- Refuse webhook timestamp tolerances outside 1–3600 seconds at boot. The
  default remains 300 seconds.
- Require Guzzle `^7.17.4 || ^8.6.4` to include the fix for
  [PKSA-3vmw-783p-b41f](https://github.com/guzzle/guzzle/security/advisories/GHSA-q8xj-qg45-4pvq).
- Encrypted columns (`secret`, `headers`, `payload`) name their envelope
  version, cipher and `APP_KEY` fingerprint, so an `APP_KEY` rotation or an
  `app.cipher` change keeps old rows readable without a table migration;
  bare Laravel ciphertext from earlier releases still reads, and an unknown
  version, cipher or key fails closed. `payload_hash` is stored as
  `sha256:<hex>` in a wider column, with `WebhookDelivery::payloadMatches()`
  reading both forms.

## [0.2.0-beta.5] - 2026-11-30

### Upgrade notes

- This beta carries the pre-RC freeze: public class renames, schema changes
  in the `create_` migrations and removed beta aliases. Follow the rename
  table in `UPGRADING.md` ("To 1.0.0-rc.1") and recreate the database
  (pre-1.0 policy). Queued payloads serialized under
  `Qiick\Outbound\Delivery\DeliveryStatus` must drain before upgrading.

### Changed

- **Public class names follow the qiick suffixes** before 1.0. Interfaces are
  now `HostResolverContract`, `JitterSourceContract`, `PortPolicyContract`,
  `SeenWebhookIdStoreContract` and `WebhookSecretResolverContract`; the enum is
  `Qiick\Outbound\Enums\WebhookDeliveryStatusEnum`; the exception is
  `UnsafeUrlException`; the prune command class is
  `PruneWebhookDeliveriesCommand`; and `DeliveryAttempt::sanitizeErrorMessage()`
  replaces the misspelled `sanitiseErrorMessage()`. Wire values, enum cases,
  the `outbound:prune-deliveries` command name and configuration keys are
  unchanged. The deprecated `Qiick\Outbound\Delivery\DeliveryStatus` alias is
  removed before 1.0: queued payloads serialized under the old name must drain
  first, and 1.0 ships no compatibility alias. See `UPGRADING.md`.
- The SSRF guard, pinned client, delivery coordinator and service provider are
  split into named private helpers. Refusals keep their order and their
  messages; delivery attempts are described by the readonly
  `Data\DeliveryOutcomeData` instead of a string-keyed array. No behaviour
  or storage format changes.
- `webhook_delivery_attempts.request_id` is now `receiver_request_id`
  (`string(128)`): it holds the receiver's `X-Request-Id`, sanitised to the
  token alphabet, then stored whole or null. The old name is gone, and beta
  databases must be recreated.
- Every date column is `dateTime`, including `created_at`, `updated_at`,
  `deleted_at` and `attempted_at` (milliseconds); PHP writes UTC. `created_at`
  and `updated_at` are explicit non-null columns with no database default;
  `deleted_at` stays nullable for soft deletes. Pre-1.0 migrations are edited
  in place, with no alter migrations.
- `WebhookRedeliveryRequestedEvent::$triggeredBy` is `?string`, the asking
  user's public id, never the internal bigint used by the delivery columns.
- Webhook-id dedupe cache keys use the versioned prefix `outbound:whid:v1:`
  instead of `outbound:whid:`.
- There is no generic `schema_version` column. `payload_version` on endpoints
  and deliveries, and `scheme` on secrets, remain the domain version fields;
  no consumer reads a generic row-format value.
- Every Contract is documented as app-implemented or consumed-only; in this
  package they are all app-implemented. Adding a method to one requires a
  major release, so new capabilities within a major go in a separate optional
  interface.

### Added

- `UserPublicIdResolverContract`: a product-supplied seam for the public id in
  `WebhookRedeliveryRequestedEvent::$triggeredBy`. The package's database
  default checks once per process whether the configured users table has a
  `public_id` column; a product with another user store binds its own resolver.
- `outbound:check` fails on a webhook schema kept from an older beta: a
  missing `subject_public_id`, `claimed_triggered_by` or `trace_id`, a
  non-null `payload_hash`, or a leftover `response_excerpt`, each with the
  reset or upgrade instruction.
- `webhook_delivery_attempts.trace_id` (`char(32)`, nullable, indexed) in the
  `create_` migration: the W3C Trace Context trace id, the same shape as
  http-basics `idempotency_records.trace_id`. Reserved before 1.0; the
  package does not fill it yet. Recreate the database (pre-1.0 policy).
- `Qiick\Outbound\Export\OutboundExporter`: a read-only public API mirroring
  the eraser's stores and selection for GDPR export. It returns JSON-encodable
  data keyed by store, with the conservative `observed` basis and `rows`. A
  mixed store adds a scalar row-level `basis` (`provided` or `observed`) that
  overrides it: endpoint rows are `observed`, person-configured headers and
  webhook secrets are `provided`. Rows about the person as subject are full;
  records they only created or acted on for somebody else are `type`,
  `public_id`, `action` and `at`. Person-configured secrets are presence rows
  with `value: null` and `secret: true`; internal signing material and receiver
  response headers are omitted. The export never reads or cleans the cache.

### Fixed

- A receiver's `X-Request-Id` that does not fit the 128-character token is
  stored as null instead of being silently cut, so an attempt cannot point at
  a different receiver request.

### Removed

- The hidden beta command aliases `outbound:webhooks:work` and
  `outbound:webhooks:prune` and their deprecation warnings. Use
  `outbound:work-deliveries` and `outbound:prune-deliveries`;
  `outbound:check` still names a schedule entry that uses an old name.
- The deprecated `Qiick\Outbound\Delivery\DeliveryStatus` alias. Queued
  payloads serialized under the old class name must drain before upgrading;
  1.0 ships no compatibility alias.

### Security

- **Framework floors raised to `^12.71.0 || ^13.40.0`** for every
  `illuminate/*` requirement: the older releases carry published advisories.
  The `conflict` section also excludes the vulnerable releases of the
  framework's own dependencies (`illuminate/mail`, `league/commonmark`,
  `paragonie/random_compat`, `symfony/http-foundation`, `symfony/http-kernel`,
  `symfony/mailer`, `symfony/mime`, `symfony/polyfill-intl-idn`).
  `composer update laravel/framework --with-all-dependencies`.

## [0.2.0-beta.4] - 2026-11-27

### Upgrade notes

- Resolve the Outbound transport and webhook services from Laravel's
  container. Verification always claims the webhook ID. The attempt schema
  drops the unused response excerpt column before 1.0.
- **Guzzle floor raised to `^7.15.2 || ^8.0.1`**: the older releases the
  package allowed carry published advisories, one of them a host
  canonicalisation bypass (CVE-2026-69246) and two on proxy handling.
  `composer update guzzlehttp/guzzle`.
- **Commands renamed** (fleet convention F6): `outbound:webhooks:work` is
  `outbound:work-deliveries`, `outbound:webhooks:prune` is
  `outbound:prune-deliveries`. Update the product's schedule. The old names
  remain available as hidden, logged aliases in this last beta.
- **New columns `webhook_deliveries.subject_public_id` and
  `claimed_triggered_by`**, and
  `payload_hash` is nullable, in the `create_` migration: recreate the
  database (pre-1.0 policy).
- **`outbound.webhooks.payload_retention_days` is at most 30**: the boot
  fails above. A delivery dispatched without `subjectPublicId` keeps its body
  for the retention only, even when its retry plan is longer.
- **Atomic webhook id claim release** uses Laravel database or Redis locks.
  Apply Laravel's cache-lock migration for the database driver. See
  `UPGRADING.md` for the cutover from a beta store.

### Added

- `OutboundHttpStackData::make()` creates the guard and pinned client for an
  integration's own destination policy and HTTP limits.
- `outbound:check` (fleet convention F2): fails, one line per problem, on a
  missing webhook or users table, a dedupe cache that is not shared between
  processes, or a schedule that uses one of the deprecated command names.
- `outbound:prune-deliveries --dry-run` (F6), and the package schedules the
  prune itself daily on one server behind `outbound.webhooks.schedule` (F9).
- `Qiick\Outbound\Erasure\OutboundEraser`, the fleet-standard eraser, with
  `ErasureReport`, `OrganisationScopeUnsupportedException` and
  `Events\SubjectErasedEvent`; the fleet erasure suite (E1–E14) runs in CI on
  SQLite, PostgreSQL, MySQL and MariaDB (#51).
- `WebhookDeliveryCoordinator::dispatch(subjectPublicId: …)` records the
  person an event is about, so the eraser can cancel their pending deliveries.
- `docs/public-api.md` with the frozen contracts (URL guard, claim store,
  dedupe scope, `DeliveryStatus`, subject reference), `tests/Arch/PublicApiTest.php`,
  and `docs/security-checklist.md` mapping O1–O23 and S1–S17 to tests (#48).

### Changed

- `EndpointDisablePolicy`, `NotifyWebhookEndpointOwnerListener` and the
  console command classes are `@internal` (decision D6); the command names
  stay public. `DnsHostResolver` is `@api`.
- A delivery cancelled while a worker was sending it stays cancelled: the
  attempt is not recorded. A worker reads the row again after DNS, right
  before the transport (`PinnedHttpClient::send(beforeTransport: …)`), so a
  delivery cancelled after its claim, or whose body expired, is never sent;
  an expired body is never claimed either.
- An attempt records the asker the claim stored in the new
  `webhook_deliveries.claimed_triggered_by`, which the eraser nulls, so an
  asker unlinked during the send is never written back.
- `subjectPublicId` is stored in lower case.
- The eraser clears `payload_hash` on deliveries about the person.
- CI uses the shared package matrix and checks mutation coverage for every
  PHP source file. Its server DB checks include PostgreSQL with Laravel 12
  and exercise owner-checked claim release on Redis separately.
- The owner email listener is not registered when
  `outbound.webhooks.auto_disable.notify_owner` is off (F3).
- **The boot checks every `outbound.*` value** against the type of its
  package default and the retry preset name, naming the key (fleet
  convention F1): a wrong value used to surface only when the verifier, retry
  policy or coordinator was first built (#49).
- **Boolean and integer variables are parsed strictly**: a malformed value
  (`OUTBOUND_ALLOW_PRIVATE_HOSTS=flase`) stops the boot instead of being cast
  to `true` or `0`.
- A host allowlist entry is normalised as the URL host is: `Bücher.example`
  matches `xn--bcher-kva.example`, `example.test.` matches `example.test`, and
  an IPv6 entry matches in any spelling (#49).

### Fixed

- A duplicate database-backed webhook claim rolls back its insert to a
  savepoint so the receiver's transaction can continue on PostgreSQL with
  Laravel 12.

## [0.2.0-beta.3] - 2026-11-26

Third pre-release: one security fix from the signaculum review. Public APIs
may still change in any 0.x minor; recreate the database after each pre-1.0
upgrade.

### Upgrade notes

- **`webhook_endpoints.allow_private_hosts` is `NOT NULL DEFAULT false`.**
  An endpoint left at null used to inherit the global setting when the
  webhook was sent; it now stays off private hosts until the product sets it
  to `true`. Recreate the database, or backfill nulls to `false` and alter
  the column (see `UPGRADING.md`).

### Security

- **An endpoint's `allow_private_hosts` is never null and defaults to
  `false`.** A null inherited the global ceiling as it was when the webhook
  was sent, so turning `ssrf.allow_private_hosts` on later opened private
  hosts for every endpoint left at null. An endpoint now reaches private
  hosts only when it is `true` and the global setting allows them; the
  coordinator also treats anything but `true` as `false`.

## [0.2.0-beta.2] - 2026-11-26

Second pre-release, from the signaculum and excubia adoptions. Public APIs
may still change in any 0.x minor; recreate the database after each pre-1.0
upgrade.

### Upgrade notes

- **Breaking, private hosts: `ssrf.allow_private_hosts` is now the ceiling.**
  A call's `UrlGuardOptions(allowPrivateHosts: true)` no longer opens
  private hosts on a guard that refuses them, and
  `outbound.webhooks.allow_endpoint_private_hosts` is removed: an endpoint's
  `allow_private_hosts` can only narrow the global setting (null inherits,
  `false` refuses, `true` never widens). A product that let some endpoints
  reach internal hosts with the global setting off turns it on and sets
  `allow_private_hosts = false` on every endpoint that must stay public.
  Details in `UPGRADING.md`.
- The `create_` migrations index three foreign keys: run `migrate:fresh`, or
  add the three indexes listed in `UPGRADING.md` to a beta.1 database.

### Added

- `WebhookDeliveredEvent`: fired once a 2xx attempt is stored, after the
  commit, with the delivery's and the endpoint's public ids, the webhook id
  and the attempt number; the counterpart of `WebhookDeliveryFailedEvent`.
- A time budget for a worker run: `WebhookDeliveryCoordinator::work($limit,
  $maxSeconds)` and `outbound:webhooks:work --max-seconds` start no attempt
  once the budget is spent, next to the count limit.
- `WebhookEndpoint::displayHost()`: the endpoint's host, or "an unknown host",
  for a product's own notices, as the disable email names it (it was private
  to the listener).
- `Contracts\WebhookEndpointNoticeRecipientsContract`: a product chooses who
  gets the endpoint-disabled email (users, a team, a routed address) instead
  of turning `notify_owner` off; the package binds the `created_by` user.

### Fixed

- `webhook_endpoints.created_by`, `webhook_deliveries.next_attempt_triggered_by`
  and `webhook_delivery_attempts.triggered_by` have an index: PostgreSQL and
  SQLite do not create one for a foreign key, so deleting a user scanned
  those tables. A test requires an index on every foreign key of the package
  tables, on all four engines.

### Security

- **`ssrf.allow_private_hosts` is a ceiling.** `RemoteUrlGuard` used to OR
  it with the per-call `UrlGuardOptions::$allowPrivateHosts`, and a webhook
  endpoint could reach private hosts with the global setting off through
  `outbound.webhooks.allow_endpoint_private_hosts`. A call or an endpoint now
  only narrows the global setting: `UrlGuardOptions::$allowPrivateHosts` is
  `?bool` (null inherits, false refuses, true never widens), and the
  `allow_endpoint_private_hosts` key is removed.

## [0.2.0-beta.1] - 2026-11-25

First pre-release with webhook delivery in the package (tables, coordinator,
retries, auto-disable, redelivery, body retention, egress proxy, throttle).
Public APIs may still change in any 0.x minor; recreate the database after
each pre-1.0 upgrade.

### Upgrade notes

- **New tables.** The provider loads five migrations (`webhook_endpoints`,
  `webhook_endpoint_secrets`, `webhook_subscriptions`, `webhook_deliveries`,
  `webhook_delivery_attempts`); run `php artisan migrate`. A product with
  tables of the same names renames its own. Before `1.0.0` these `create_`
  migrations may still change: recreate the database after an upgrade.
- **`DeliveryStatus` has three new cases** (`Pending`, `Exhausted`,
  `Cancelled`); an exhaustive `match` over it needs the new arms.
- **New dependencies:** `illuminate/database` and `illuminate/notifications`
  (already part of every Laravel app).
- **Auto-disable is on by default:** an endpoint that answers 410, or has no
  success for 5 days with at least 10 consecutive failures, stops receiving
  deliveries, and its creator is emailed. Re-enable it with
  `WebhookDeliveryCoordinator::enableEndpoint()`.
- **`webhook_deliveries.payload_expires_at` is required**: a product that
  inserts delivery rows itself sets it. A row without it was never deleted
  by the prune.
- **Guzzle 7.12 is the minimum on the 7 line** (`^7.12 || ^8.0`): older 7.x
  leave `CURLOPT_NOPROXY` unset, so `NO_PROXY` in the environment could send
  requests around the egress proxy.
- **`SeenWebhookIdStore::claim()` takes a `WebhookIdClaim`** instead of the
  scope and id (`WebhookIdClaim::generate($scope, $webhookId)`); a custom
  store implements the new signature and `release(WebhookIdClaim)`, freeing
  the id only for the claim's token. `StandardWebhookVerifier::verify()`
  returns the claim it won, or null without a store.
- **`RetrySchedule::MAX_DELAY_SECONDS` is now `RetrySchedule::maxDelaySeconds()`**,
  and `MAX_JITTER_SECONDS` is no longer public (both values are unchanged).
- **`DeliveryAttempt::MAX_ERROR_MESSAGE_BYTES` is now
  `DeliveryAttempt::maxErrorMessageBytes()`** (still 500).
- **A config value of the wrong type stops the boot**, naming the key (for
  example a string where `outbound.webhooks.payload_retention_days` takes an
  integer), and an unknown `outbound.webhooks.retry_preset` is refused;
  before, both silently fell back to the default. A key missing from a
  published config still takes the package default.
- **`OutboundRequest::asMultipart()` takes a list of parts**, as Guzzle's
  `multipart` option does; `fromSnapshot()` now restores a multipart body
  (it refused every one).
- **`RemoteUrlGuard` refuses a host name outside dot-separated letters,
  digits, hyphens and underscores** ("URL is invalid."); before, a name such
  as `exa!mple.com` reached the resolver.

- **`StandardWebhookVerifier::verify()` requires `dedupeScope`**: the shared
  `'default'` made two tenants block each other's identical `webhook-id`.
- **The product's scope column is no longer mass-assignable** on
  `WebhookEndpoint`: set it with `forceFill()` in the product's own code.

### Added

- Dependency register `docs/dependencies.md`: one row per runtime
  `composer.json` `require` entry with constraint rationale, usage,
  maintainer, license, known risk and an in-package exit plan.
- Per-endpoint throttle (standards review S7): `rate_limit_per_minute` caps
  the attempts started per minute, and a 429, 502, 503 or 504 halves the
  endpoint's concurrency until its next success. `webhook_endpoints` gains
  `rate_window_started_at`, `rate_window_attempts` and `throttled_at`.

- `Contracts\MetadataPolicyContract` (standards review S4): a product adds
  metadata hosts the guard always refuses; the union with the package's list
  can never unblock one.
- `WebhookDeliveryFailedEvent` (S5): fired when an attempt leaves a delivery
  exhausted, with public ids and the reason only.
- `Contracts\LegacyWebhookProfileContract` and
  `outbound.webhooks.legacy_profiles` (S8): a legacy format's superset body,
  stored and signed at dispatch, and its headers on each attempt, without a
  condition in the package.
- Standards review gaps: `SeenWebhookIdStore::release()` (M14), implemented by
  `CacheSeenWebhookIdStore` and `FakeSeenWebhookIdStore`, usable only with
  the `WebhookIdClaim` that `verify()` returned; the events
  `WebhookSignedEvent` and `OutboundRequestBlockedEvent` (M13), with no
  secrets or bodies.
- Egress proxy (standards review R3, S1): `outbound.http.egress_proxy` and
  `EgressProxy` route `PinnedHttpClient` through an http(s) forward proxy in
  forced tunnel mode, so the proxy only receives `CONNECT` to the address
  the guard approved; credentials never appear as text, in a dump or in an
  exception trace, and `NO_PROXY` cannot bypass it. A value other than an
  http(s) proxy URL, null or an empty string stops the boot. Real-transport
  tests run through a CONNECT proxy on Guzzle 7 and 8.
- Package migrations and Eloquent models for the five webhook delivery tables
  (standards review M1, M2, M15), loaded by the provider unless
  `outbound.migrations.load` is off, and publishable with
  `vendor:publish --tag=outbound-migrations`.
- `outbound.webhooks.scope_column` for a product's own scope column, and
  `outbound.webhooks.users_table` for the `created_by` / `triggered_by` keys.
- Enums `WebhookEndpointDisabledReasonEnum`, `WebhookDeliveryTriggerEnum`,
  `WebhookAttemptTriggerEnum`, `WebhookAttemptStatusEnum` (attempt rows:
  delivered, failed, refused) and `WebhookSignatureSchemeEnum`.
- Each model takes an explicit, minimal mass-assignment allow-list. Secret
  bytes are set only with `WebhookEndpointSecret::useSecret()`, and the body
  with its hash and length only with `WebhookDelivery::usePayload()`; both
  stay encrypted at rest and hidden from arrays and JSON, like `payload_hash`.
- CI runs the suite on PostgreSQL 17, MySQL 8.4 and MariaDB 10.11 as well as SQLite.
- Secret lifecycle (standards review M3): the `WebhookSecretResolver` contract
  with the default `DatabaseWebhookSecretResolver`, the `WebhookSigningSet`
  value object, `SecretRotator` (issue, rotate with a grace period, revoke; at
  most `max_secrets` signing secrets, one primary per endpoint), the
  `WebhookEndpointSecret::signingAt()` scope, and
  `outbound.webhooks.secret_rotation_grace_seconds` (24 h). `max_secrets`
  outside 1–4 is refused at boot.
- `OutboundHttpException::transportErrorKind()` and
  `OutboundTransportErrorKindEnum` (`timeout`, `tls`, `dns`, `connection`):
  `PinnedHttpClient` says which kind of transport error it hit, read from the
  curl errno on Guzzle 7 and 8, without the host or address in the message.

- Webhook delivery (standards review M5, M6, M9, R4, R9, S2):
  `WebhookDeliveryCoordinator` (`dispatch()`, `work()`) and the
  `outbound:webhooks:work` command, sending every attempt through
  `PinnedHttpClient` with a 15 s webhook timeout
  (`outbound.webhooks.timeout_seconds`); `RetryAfter::parse()` (delay-seconds
  and all three HTTP-date formats); `RetryPolicy` and `RetryDecision`
  (jitter first, never below a 429/502/503/504 `Retry-After`, a delay above
  `retry_after_cap_seconds` stops retries, 410 stops at once);
  `WebhookRetryPresetEnum`, `WebhookExhaustedReasonEnum`; per-endpoint
  concurrency (`default_max_concurrency`) through a per-delivery
  `claimed_until` lease taken just before each send, and fair selection
  across endpoints; `webhook_deliveries.claimed_until` and `exhausted_reason`;
  `outbound.webhooks.allow_endpoint_private_hosts` (off), without which an
  endpoint's `allow_private_hosts` is ignored.
- `DeliveryAttempt::sanitiseErrorMessage()` is public.
- Manual and bulk redelivery (standards review M11, R7, S5):
  `WebhookDeliveryCoordinator::redeliver()` and `redeliverRange()` (endpoint,
  time range, statuses) reuse the delivery's `webhook-id` with a fresh
  timestamp and signatures, record `trigger = manual|bulk` and `triggered_by`
  on the attempt, and fire `WebhookRedeliveryRequestedEvent`;
  `webhook_deliveries.next_attempt_trigger` and `next_attempt_triggered_by`.
- Body retention (standards review M12, R5): deliveries keep their encrypted
  body until `payload_expires_at`, `outbound.webhooks.payload_retention_days`
  (30, at least 1) after dispatch or the end of their longest retry plan if
  later, and `outbound:webhooks:prune` clears it in blocks, keeping
  `payload_hash` and `payload_bytes`, then deletes settled deliveries older
  than `outbound.webhooks.delivery_retention_days` (90) with their attempts;
  a pending delivery whose body expires is exhausted with the new reason
  `payload_expired`.
- A failed attempt's `error_code` names the transport error kind (`timeout`,
  `tls`, `dns`, `connection`); `transport` remains for a client refusal
  without one.
- Auto-disable (standards review M10, R8, S5): `EndpointDisablePolicy` (410
  Gone at once; otherwise 5 days without a success and at least 10
  consecutive failures, `outbound.webhooks.auto_disable.*`, overridden by an
  endpoint's `auto_disable`), `WebhookEndpointDisabledEvent`,
  `WebhookEndpointDisabledNotification` emailed to the endpoint's
  `created_by` by `NotifyWebhookEndpointOwnerListener` (automatic disables
  only, `notify_owner`; host, public id and a link to the product's
  `endpoint_url`, never tenant text), and `WebhookDeliveryCoordinator::disableEndpoint()` /
  `enableEndpoint()`.

### Changed

- `StandardWebhookSigner` refuses a `webhook-id` containing `.` (M4), and
  `WebhookMessage` validates its id (no `.`, no control characters, at most
  191 bytes) and its event type (dot-separated `[A-Za-z0-9_]` segments, S3).
- `webhook_endpoints.allow_private_hosts`, `auto_disable` and `created_by`
  are no longer mass-assignable.
- A transport timeout, TLS or DNS failure now reads `Outbound request failed:
  timeout.` / `TLS error.` / `DNS error.` instead of `connection error.`.
- The package models store and read every date as UTC, whatever
  `app.timezone` is, so grace periods and retries do not move at a
  daylight-saving change.
- `webhook_endpoints.headers` is encrypted at rest (`text`, `encrypted:array`)
  and hidden from arrays and JSON, because custom headers often carry a token.
- `WebhookEndpointSecret::replicate()` throws: a copy would be a second
  primary outside `SecretRotator`'s lock.
- `WebhookDelivery::save()` rethrows a failed write as
  `WebhookDeliveryStorageException` (`DuplicateWebhookDeliveryException` for a
  unique key) with only the SQLSTATE, and a deadlock or serialization failure
  as `WebhookDeliveryConcurrencyException` (a retryable `DeadlockException`),
  so `payload_hash` never reaches an exception message, a log or a stack-trace
  argument.
- `DeliveryStatus` gains `Pending`, `Exhausted` and `Cancelled` for delivery
  rows (standards review M7); attempts keep `Delivered`, `Failed`, `Refused`.

## [0.1.1] - 2026-11-22

### Upgrade notes

- **Catch typed webhook exceptions** instead of string-matching messages:
  `DuplicateWebhookIdException`, `WebhookIdStoreFailedException`,
  `InvalidWebhookSignatureException`. Messages are unchanged for BC.
- **Webhook id cache drivers:** use database, redis, memcached, dynamodb, or
  file (single-host only). `storage` and `failover` are refused; array is
  tests-only. Resolving `StandardWebhookVerifier` with a refused store throws
  `UnsupportedWebhookIdCacheStoreException` at resolve time.

### Fixed

- **`CacheSeenWebhookIdStore` allowlists atomic cache drivers** (database,
  redis, memcached, dynamodb, file for single-host) and refuses `storage` and
  `failover` even when they expose `add()`. Array remains tests-only.
  Resolving the verifier with a refused store throws
  `UnsupportedWebhookIdCacheStoreException` immediately.
- **Dedicated webhook exceptions** for consumers:
  `DuplicateWebhookIdException`, `WebhookIdStoreFailedException`, and
  `InvalidWebhookSignatureException` (messages unchanged for BC).

## [0.1.0] - 2026-11-21

First tagged release of `qiick/laravel-outbound`: SSRF-safe outbound HTTP and
Standard Webhooks `v1` signing/verification for Laravel 12 and 13 (PHP `^8.3`).

### Upgrade notes

- **Pre-1.0:** minor versions may break. Prefer a tagged `0.1.0` (or a later
  `0.x`) over `dev-develop` in products.
- **Install:** `composer require qiick/laravel-outbound:^0.1`, then
  `php artisan vendor:publish --tag=outbound-config`.
- **`PinnedHttpClient::send()`** configure callable receives `OutboundRequest`
  only (not Laravel `PendingRequest`). Timeout caps and the total deadline are
  config-owned via `OutboundHttpLimits` and cannot be raised per call.
- **Products** still own per-endpoint concurrency caps, circuit-break /
  auto-disable, and honouring `Retry-After` / 410 / 429. This package does not
  ship delivery tables or auto-disable.

### Changed

- `PinnedHttpClient` fails closed if `PendingRequest::$options` is missing
  (future Laravel rename), instead of silently skipping handler isolation.

- **PinnedHttpClient** strips a request-level `handler` inherited from factory
  globalOptions so a poisoned handler (Guzzle 7) cannot bypass CONNECT_TO;
  streaming size limits rely on the progress callback when Content-Length is
  absent. `OutboundRequest` also refuses `X-Host` / `X-Original-Host`. Testing
  helper: `FakeOutboundHttpFactory`.

- **PinnedHttpClient** uses a private `Http\Client\Factory` (not the shared
  Http facade factory) so `Http::globalOptions(['handler' => …])` cannot replace
  the enforcing curl wrap; any `handler` option is stripped. Caller `withQuery`
  applies to the first hop only. Opted-in cross-origin hops forward only
  Accept / Accept-Language / User-Agent / Content-Type (when a body is kept).
  `OutboundRequest` refuses Host and routing headers (`X-Forwarded-*`,
  `Forwarded`, `X-Original-URL`, `X-Rewrite-URL`). Mutation paths include
  `tests/Feature/RealTransport`.

- **Pre-1.0 API:** `PinnedHttpClient::send()` configure callable now receives
  `OutboundRequest` only (not Laravel `PendingRequest`). Transport enforcement
  wraps the curl handler; timeout caps / total deadline are config-owned via
  `OutboundHttpLimits` and cannot be raised per call. Cross-origin 307/308 are
  refused even when cross-origin redirects are opted in; bodies are dropped on
  GET/HEAD hops and on cross-origin hops.

- **`StandardWebhookVerifier::verify()` requires `dedupeScope`**: the shared
  `'default'` made two tenants block each other's identical `webhook-id`.
- **The product's scope column is no longer mass-assignable** on
  `WebhookEndpoint`: set it with `forceFill()` in the product's own code.

### Added

- Standard Webhooks `WebhookSecret`, `WebhookMessage`, `SignedWebhook`,
  `StandardWebhookSigner`, and `StandardWebhookVerifier`: exact raw-body `v1`
  HMAC over `id.timestamp.body`, `whsec_` secrets (24–64 bytes), multi-secret
  space-separated signatures, bidirectional timestamp tolerance, optional
  atomic scoped `SeenWebhookIdStore::claim()` (cache `add`, TTL through
  `timestamp + tolerance + 1`, fail closed on store errors; atomic `add`
  required), payload/signature caps, full-candidate `hash_equals` (no early
  return), legacy raw-secret parsing off by default, and
  `#[\SensitiveParameter]` + redaction. `WebhookSecret` refuses
  serialize/unserialize/var_export. Official vectors from standard-webhooks
  `@ 3d65b182`. Bound from config via the service provider.

- `RetrySchedule` + `Randomizer` / `SystemRandomizer`, plus `DeliveryStatus` and
  `DeliveryAttempt`: Standard Webhooks example delays (~75.6h end-to-end,
  each from the previous attempt), short migration delays, capped jitter
  (±floor(delay/2) and configured jitter cap), and an immutable delivery
  attempt record (HTTP 100–599, nextAttemptAt ≥ at, errorMessage sanitised).
  Products own concurrency caps and auto-disable.

- `PinnedHttpClient` + `HttpRequestOptions` + `OutboundRequest` +
  `OutboundHttpLimits`: Laravel HTTP with SSRF authorize, CURLOPT_CONNECT_TO
  pin, proxies disabled, redirects off by default, optional re-auth/re-pin
  redirect loop, timeouts, and max response bytes.
- `scripts/mutate-per-class.sh` — per-class pest mutate ≥95% (CI-enforced).
- SSRF `RemoteUrlGuard` with `HostResolver`, `UrlGuardOptions`, `PortPolicy`,
  `AuthorizedDestination` (CURLOPT_CONNECT_TO only), `UnsafeUrl`,
  `DnsHostResolver`, and `FakeHostResolver`. Covers curl-style IPv4, metadata
  (EC2/GCP/Alibaba/Oracle), NAT64/6to4/Teredo, IDN punycode, zone ids,
  resolve-all, allowlist and port policy hooks.
- Package skeleton: auto-discovered `OutboundServiceProvider`, publishable
  `config/outbound.php` (tag `outbound-config`) with the `OUTBOUND_*` env keys
  from the approved design, Pest + Testbench, Pint, PHPStan at level max,
  architecture tests, and CI (PHP 8.3/8.4/8.5 × Laravel 12/13 × lowest/stable,
  `composer validate --strict`, `composer audit`, standards drift against
  app-ui `v0.11.0`).

[Unreleased]: https://github.com/qiick-io/laravel-outbound/compare/v1.0.0-rc.11...develop
[1.0.0-rc.11]: https://github.com/qiick-io/laravel-outbound/compare/v1.0.0-rc.10...v1.0.0-rc.11
[1.0.0-rc.10]: https://github.com/qiick-io/laravel-outbound/compare/v1.0.0-rc.9...v1.0.0-rc.10
[1.0.0-rc.9]: https://github.com/qiick-io/laravel-outbound/compare/v1.0.0-rc.8...v1.0.0-rc.9
[1.0.0-rc.8]: https://github.com/qiick-io/laravel-outbound/compare/v1.0.0-rc.7...v1.0.0-rc.8
[1.0.0-rc.7]: https://github.com/qiick-io/laravel-outbound/compare/v1.0.0-rc.6...v1.0.0-rc.7
[1.0.0-rc.6]: https://github.com/qiick-io/laravel-outbound/compare/v1.0.0-rc.5...v1.0.0-rc.6
[1.0.0-rc.5]: https://github.com/qiick-io/laravel-outbound/compare/v1.0.0-rc.4...v1.0.0-rc.5
[1.0.0-rc.4]: https://github.com/qiick-io/laravel-outbound/compare/v1.0.0-rc.3...v1.0.0-rc.4
[1.0.0-rc.3]: https://github.com/qiick-io/laravel-outbound/compare/v1.0.0-rc.2...v1.0.0-rc.3
[1.0.0-rc.2]: https://github.com/qiick-io/laravel-outbound/compare/v1.0.0-rc.1...v1.0.0-rc.2
[1.0.0-rc.1]: https://github.com/qiick-io/laravel-outbound/compare/v0.2.0-beta.5...v1.0.0-rc.1
[0.2.0-beta.5]: https://github.com/qiick-io/laravel-outbound/compare/v0.2.0-beta.4...v0.2.0-beta.5
[0.2.0-beta.4]: https://github.com/qiick-io/laravel-outbound/compare/v0.2.0-beta.3...v0.2.0-beta.4
[0.2.0-beta.3]: https://github.com/qiick-io/laravel-outbound/compare/v0.2.0-beta.2...v0.2.0-beta.3
[0.2.0-beta.2]: https://github.com/qiick-io/laravel-outbound/compare/v0.2.0-beta.1...v0.2.0-beta.2
[0.2.0-beta.1]: https://github.com/qiick-io/laravel-outbound/compare/v0.1.1...v0.2.0-beta.1
[0.1.1]: https://github.com/qiick-io/laravel-outbound/compare/v0.1.0...v0.1.1
[0.1.0]: https://github.com/qiick-io/laravel-outbound/releases/tag/v0.1.0
