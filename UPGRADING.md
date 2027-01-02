# Upgrading

Start with the release's section of [CHANGELOG.md](CHANGELOG.md) and use a
tagged release. Starting with `1.0.0-rc.1`, the
[public API](docs/public-api.md) and published migrations are frozen.

## Upgrading from a beta

This procedure applies to `0.2.0-beta.2` through `0.2.0-beta.5` and earlier
beta builds. If your deployment identifies itself as `0.1.0-beta.2`, check
the package commit in its Composer lockfile. The published beta.2 tag is
`v0.2.0-beta.2`. Laravel records migration filenames, so
`php artisan migrate` only runs pending migrations.

1. Stop the delivery workers and confirm the application's effective database
   connection in the environment and cached configuration. A beta database
   is disposable only if **every** table on that connection can be dropped.
2. With the new package installed and any published create migrations
   refreshed, run `php artisan migrate:fresh --seed` on that disposable
   connection.
3. Run `php artisan outbound:check` before serving traffic. It compares the
   live package schema against the current migrations and names each mismatch.

For a database that contains data you need to keep, take a backup, prove you
can restore it, and rehearse a product-owned migration on the restored copy.
Preserve the application encryption keys and verify row counts and
decryption before and after the migration. Keep the delivery workers stopped
until the migrated schema passes `outbound:check`.

If the database already ran `2026_12_04_000001_upgrade_beta_webhook_schema`,
its entry in the `migrations` table is harmless for future upgrades. You can
remove that history entry after verifying the schema with `outbound:check`.

## After the RC

Keep published migration files unchanged. Put schema changes in new,
additive migrations that preserve existing rows and keep the previous
version usable during deployment. Test the upgrade from the previous
tagged schema with populated data and verify the data remains readable.
The disposable beta reset ends with the RC.

## To 1.0.0-rc.11

From `1.0.0-rc.10`, run `composer update qiick/laravel-outbound`. There is no
migration and no configuration change. Restart the queue and delivery workers
after the update. Before you deploy, search your application for the uses
below: PHP serialization that used to work now throws, and default JSON and
model arrays drop fields.

- **PHP serialization refused.** `serialize()` throws for:
  - `OutboundRequest` (its headers, query and body are held as
    `SensitiveParameterValue`, which PHP refuses to serialize);
  - `HttpRequestOptions`, `AuthorizedDestination`, `SignedWebhook` and
    `WebhookIdClaim` (`LogicException`);
  - `WebhookEndpoint`, `WebhookDelivery` and `WebhookEndpointSecret` when a
    sensitive attribute is loaded (`LogicException`: "A webhook model with
    sensitive attributes must be serialized by reference."). The sensitive
    attributes are `url` and `headers` on endpoints, `payload` and
    `payload_hash` on deliveries, and `secret` on secrets. A model without
    them loaded still serializes.

  `WebhookSecret` already refused serialization. This affects values you put
  in the cache or session, and queued jobs, notifications, events and
  listeners that hold these objects. Build request and signing objects where
  you use them. Cache model identifiers and reload the models. For Laravel
  jobs, use `SerializesModels` (it stores model identifiers) or pass
  identifiers.
- **JSON shapes.** These classes now implement `JsonSerializable`:
  - `HttpRequestOptions`: every option except `headers`;
  - `AuthorizedDestination`: `{host, port, pinnedAddress, curlConnectToEntry}`,
    without `normalizedUrl`;
  - `SignedWebhook`: an empty object `{}`, without `rawBody` and `headers`;
  - `WebhookIdClaim`: `{scope, webhookId}`, without `token`.

  `WebhookEndpoint` arrays and JSON (`toArray()`, `toJson()`, API resources
  that return the model) no longer include `url`; `headers` stays omitted.
  Read `$endpoint->url` explicitly where you need it, and use `displayHost()`
  for endpoint log context. Delivery and secret arrays keep omitting
  `payload`, `payload_hash` and `secret`.
- **Debug output.** Native `var_dump()` and `print_r()` show the same
  redacted fields as JSON. The Laravel service provider registers Symfony
  VarDumper casters for request options, authorised destinations, signed
  webhooks and ID claims, so `dump()` and `dd()` redact them too. Native and
  Symfony dumps of the three webhook models redact their sensitive
  attributes. Secret-bearing parameters are marked `#[\SensitiveParameter]`,
  so exception stack traces redact them.
- **Unchanged public API.** The public, readonly, promoted properties
  (`HttpRequestOptions::$headers`, `AuthorizedDestination::$normalizedUrl`,
  `SignedWebhook::$rawBody` and `$headers`, `WebhookIdClaim::$token`) and all
  constructor parameters keep their names and types. Explicit reads work as
  before.
- **Documented boundaries.** Redaction covers dumps, JSON, default model
  arrays and stack traces only. These still expose raw values:
  `var_export()`, array casts, `get_object_vars()` and reflection on the
  classes above; raw Eloquent introspection such as `var_export($model)`,
  `(array) $model` and `getAttributes()`; Laravel SQL query bindings; and
  HTTP transport events and middleware. Keep that data out of logs and
  error reports.

## To 1.0.0-rc.10

From `1.0.0-rc.9`, run `composer update qiick/laravel-outbound`, then
`php artisan migrate`. If you publish the package migrations
(`OUTBOUND_MIGRATIONS_LOAD=false`), copy
`2026_12_31_000002_add_slow_state_to_webhook_endpoints_table.php` from the
package first. Run `php artisan outbound:check` and restart the delivery
workers once it passes.

- **Migration:** `2026_12_31_000002_add_slow_state_to_webhook_endpoints_table`
  adds `webhook_endpoints.slow_strikes` (default 0) and
  `webhook_endpoints.paused_until` (nullable). It changes no existing column
  or row. Run `php artisan migrate`, then restart the delivery workers: the
  new worker reads both columns and sends nothing until they exist.
  `outbound:check` reports them when they are missing. The previous release
  ignores them, so old and new workers can run side by side during a deploy.
- **Worker time:** `webhook_worker_time` rows now hold one unit's time per
  ten-minute window, added up across workers. Rows of earlier versions are no
  longer read and `outbound:prune-deliveries` deletes them; every unit starts
  once from zero.
- **Endpoints without an owner:** endpoints with no `organisation_id`, scope
  value or `created_by` now share one fairness unit instead of one each.
- **Optional:** schedule a second worker with
  `outbound:work-deliveries --skip-slow` (see the README schedule).

## To 1.0.0-rc.9

From `1.0.0-rc.8`, run `composer update qiick/laravel-outbound`, then
`php artisan migrate`. The new migration only creates the
`webhook_worker_time` table; no existing table or row changes. If you publish the package migrations
(`OUTBOUND_MIGRATIONS_LOAD=false`), copy
`2026_12_31_000001_create_webhook_worker_time_table.php` from the package
first. Run `php artisan outbound:check` and restart the delivery workers once
it passes. Until the table exists, `outbound:work-deliveries` fails on every
run.

Webhook delivery ordering changes:

- The worker's time account now carries across runs, so an organisation whose
  sends were slow waits behind the others in later runs as well.
- Endpoints without an organisation no longer share one account: each scope
  value of `outbound.webhooks.scope_column` has its own, then each user in
  `created_by`, and an endpoint with none of them has its own. Set one of
  them on every endpoint.
- A run no longer ends after one batch of candidates: it takes the next batch
  until the budget, `--limit` or the due work runs out. A run without
  `--max-seconds` can therefore send up to `--limit` attempts to one endpoint.
- In a run bounded by `--max-seconds` that several units share, each send
  may use a sixth of the budget instead of half, capped by the webhook
  timeout and at least the connect timeout (within the budget), and no send
  starts with less than that left. A receiver that needs more than 10
  seconds under `--max-seconds=60` now times out in such runs; use
  `--max-seconds=90` or more to keep the 15-second timeout.
- `outbound:prune-deliveries` also deletes worker time accounts idle for
  100 minutes (ten half-lives).

Other changes:

- **Endpoint headers.** A delivery no longer sends an endpoint's own
  `Content-Length`, `Transfer-Encoding`, `Connection`, `Expect`, `TE`,
  `Upgrade` or `Proxy-Authorization` header, as it already ignored
  `webhook-*` and `Content-Type`. The stored headers stay as they are.
- **Webhook ids.** `StandardWebhookVerifier::verify()` and
  `StandardWebhookSigner::sign()` refuse a `webhook-id` over 191 bytes, the
  limit `WebhookMessage` already applied, with the same message.
- **Export.** `OutboundExporter` no longer exports `receiver_request_id` and
  `pinned_address` of delivery attempts: they are the receiver's and the
  transport's operational data, not the person's. The eraser still clears
  `receiver_request_id`. An export orchestrator or a fixture that expects
  these keys must drop them.
- **Injected HTTP factories.** `PinnedHttpClient` keeps only TCP tuning from
  the `curl` options of the HTTP factory it is given (`CURLOPT_TCP_NODELAY`,
  `CURLOPT_TCP_KEEPALIVE`, `CURLOPT_TCP_KEEPIDLE`, `CURLOPT_TCP_KEEPINTVL`).
  Any other curl option, such as `CURLOPT_RESOLVE`, `CURLOPT_FOLLOWLOCATION`,
  `CURLOPT_PROTOCOLS`, `CURLOPT_TIMEOUT_MS`, `CURLOPT_PROXY` or
  `CURLOPT_SSL_VERIFYPEER`, is dropped: redirects, protocols, pinning,
  timeouts, proxy and TLS verification are always the client's. Set limits
  through `outbound.http.*` and `HttpRequestOptions`, and the proxy through
  the egress proxy setting. If you relied on another curl option, tell us
  which one and why.

## To 1.0.0-rc.8

From `1.0.0-rc.7`, run `composer update qiick/laravel-outbound`. This
upgrade requires no schema migration, configuration publication or
re-encryption. Existing calls to `OutboundHttpStackData::make()` keep
their defaults.

For integrations that construct a separate outbound HTTP stack, call
`OutboundHttpStackData::make($hostResolver, metadataPolicy: $metadataPolicy)`
with your `MetadataPolicyContract` implementation. The returned guard and
client share the policy. Its restrictions are added to the package's built-in
metadata refusals for that stack. When moving off internal constructors,
carry over the integration's private-host and HTTPS settings and HTTP limits.
See [isolated stacks and test fixtures](docs/public-api.md#isolated-stacks-and-test-fixtures)
for the transport defaults and fixture setup.

## To 1.0.0-rc.3

From `1.0.0-rc.2`, run `composer update qiick/laravel-outbound`.
No database migration is required.

The package now refuses to boot if `outbound.webhooks.retry_jitter_seconds`
or `outbound.webhooks.retry_after_cap_seconds` is negative. Check
`OUTBOUND_WEBHOOK_RETRY_AFTER_CAP_SECONDS` as well if you set the cap through
the environment. Replace negative values with zero or a positive integer and
rebuild the configuration cache before restarting workers.

Let in-flight attempts finish and restart delivery workers together so every
worker uses the lease ownership check when saving results. The existing
`claimed_until` column serves as the lease version. If an endpoint is at
capacity, it leaves room in the batch for other endpoints.

Automatic `Retry-After` delays are limited by the lower of the configured
`outbound.webhooks.retry_after_cap_seconds` and 30 days. A receiver delay
above that limit exhausts delivery with `retry_after_exceeds_cap`.
The worker measures accepted delays from receipt of the response. The public
parser still caps its return value at 30 days.

## To 1.0.0-rc.4

From `1.0.0-rc.3`, run `composer update qiick/laravel-outbound`.
No database migration is required.

Let in-flight attempts finish and restart delivery workers together when
upgrading. The existing schema supports these changes.

- The package now refuses to boot when HTTP or webhook numeric limits are
  unusable. Use positive HTTP and webhook timeouts within the configured
  maximums. The timeout ceilings, total HTTP deadline, webhook payload byte
  limit and signature limit must be positive. Response bytes, default webhook
  concurrency, rotation grace, retry jitter and the Retry-After cap accept
  zero. Rebuild the configuration cache before restarting workers.
- Handle `WebhookException` from `dispatch()` if an event might exceed
  `outbound.webhooks.max_payload_bytes` after JSON encoding. The worker
  still applies the current limit to previously queued deliveries.
- DNS that outlasts an owned lease now consumes an attempt and backs off from
  the end of the lookup. Expect `refused` attempts with the `dns` code for
  these cases.
- Review destinations against the expanded address blocks. The guard always
  refuses additional cloud metadata addresses and names, including Oracle
  Cloud and Scaleway, AWS ECS and EKS, GCP IPv6 and the Azure wireserver,
  even when private hosts are allowed. When private hosts are disallowed it
  also refuses special-purpose networks such as the documentation ranges.
  Bind a custom metadata policy and host resolver before the application's
  first use of the guard or client.
- Claims, attempt recording and erasure lock the endpoint before deliveries,
  so endpoint concurrency and a single active primary during secret rotation
  hold under MySQL repeatable-read isolation.
- A single or bulk redelivery retries the scheduling transaction when a
  transient deadlock interrupts it.
- Erasure now clears metadata from deliveries about the person and from their
  attempts. Export still returns the complete document as an array, so it
  needs memory proportional to the exported content.

## To 1.0.0-rc.5

From `1.0.0-rc.4`, run `composer update qiick/laravel-outbound`.
No database migration is required.

**Webhook scope.** This applies only if `outbound.webhooks.scope_column` names
a numeric column, such as the `foreignId('project_id')` of the README.

- `dispatch()` now throws `InvalidArgumentException` for a scope that is not
  an integer. Pass the key the column stores,
  `scope: (string) $project->id`, not the project's public id.
- `outbound:check` now fails when the scope column is missing and says when it
  takes an integer.
- If you passed a UUID scope until now, repair the stored data:
  1. Stop the workers before you upgrade.
  2. On MySQL and MariaDB, find the deliveries stored for the wrong project.
     The package does not store the dispatched scope, so compare the
     `event_id` of the scoped endpoints' deliveries with your own event
     records. Look at every status: a delivery that was already sent went to
     the other project's receiver, so treat it as a disclosure. Note what you
     need from its attempts first.
  3. Delete those rows, pending and sent:
     `WebhookDelivery::query()->whereKey($misroutedIds)->delete()`. Their
     attempts go with them. Do not only cancel them: a cancelled delivery
     keeps the other project's event body until its retention ends, and shows
     it wherever you list the deliveries. To keep a sent row as evidence,
     clear its body instead: `->update(['payload' => null])`.
  4. The right endpoints got nothing. SQLite stored no delivery, PostgreSQL
     threw, and MySQL and MariaDB reached the right project only when the
     leading digits happened to match its key. Once the scope is correct,
     dispatch the events they still need again. The same message id works,
     because it is unique per endpoint.
  5. Start the workers.
- If your scope migration followed the README, its `cascadeOnDelete()` cannot
  delete a project whose endpoint has a secret or a delivery. Use
  `restrictOnDelete()` in new migrations.

**Endpoints.**

- Setting an endpoint's `timeout_seconds` below 1 now throws
  `InvalidArgumentException`. Validate the value in your endpoint form. An
  endpoint that already stores such a value now uses
  `outbound.webhooks.timeout_seconds`, so its deliveries start going out.
- The daily prune does not remove endpoints. One you soft-deleted long ago
  still has its URL, headers, signing secrets and subscriptions. To remove an
  endpoint for good, call `WebhookDeliveryCoordinator::purgeEndpoint()`. It
  also deletes the endpoint's deliveries and attempts and cannot be undone.
  Call it for every endpoint of a project or organisation, soft-deleted ones
  included, before you delete that project or organisation.

**Delivery worker.** Until after 1.0, run one delivery worker with a higher
`--limit` instead of several in parallel. Parallel workers stay safe, but they
compete for the same oldest deliveries. The README shows the
[schedule](README.md#webhook-delivery), with `withoutOverlapping()`.

**Deploy check.** `outbound:check` has two new warnings, which do not fail the
deploy: `outbound:work-deliveries` is not on the schedule, and the users table
has no `public_id` while the product binds no `UserPublicIdResolverContract`.

**Large exports.** `OutboundExporter::stream()` returns the rows as generators.
Use it instead of `export()` for a person with tens of thousands of deliveries.
If a generator throws, discard the partial file.

**HTTP client.** Code that caught `Illuminate\Http\Client\RequestException`
around `PinnedHttpClient::send()` can drop it: an error response over
`max_response_bytes`, or one that breaks off, now throws
`OutboundHttpException`. An endpoint that answers this way can now be disabled
automatically.

## To 1.0.0-rc.7

Pause the outbound delivery workers during the upgrade. Run
`composer update qiick/laravel-outbound`, then `php artisan migrate`. One
new table, `webhook_encryption_conversions`, records that the conversion of
the [encrypted columns](#encrypted-columns) is complete. If you publish the
package migrations (`OUTBOUND_MIGRATIONS_LOAD=false`), copy
`2026_12_26_000001_create_webhook_encryption_conversions_table.php` from the
package first. Until the table exists, `outbound:check` and
`outbound:reencrypt` fail and legacy values are refused.

A new installation, or one already converted on `1.0.0-rc.6`, needs no
additional re-encryption. The migration finds no legacy value and records
the conversion as complete.

Once the conversion is recorded, values in a legacy format are refused for
good. `OUTBOUND_ACCEPT_LEGACY_ENCRYPTION` and another `outbound:reencrypt` no
longer change that, and no option opens the conversion again. Key and cipher
rotation with `outbound:reencrypt` works as before. If you use the package on
several databases, each one has its own record.

A model or export that reads a legacy value looks up the committed record, also
inside a transaction that started before the conversion ended. Where the
database cannot show it, such as a PostgreSQL transaction above read committed,
the value is refused.

`outbound:reencrypt` now reads rows in batches of 25 to reduce peak memory
use. The conversion and its completion record still commit in one transaction.

### Webhook delivery and HTTP

Set `timeout_seconds` and `max_concurrency` explicitly in trusted application
code when an endpoint needs an override. The model's mass-assignment list
excludes both fields. The deployment's webhook timeout caps every endpoint's
timeout, including existing values. Webhook delivery ordering now accounts for
the worker time each organisation uses.

The default resolver uses a PHP CLI helper for webhook sends and for HTTP calls
that set `HttpRequestOptions::totalDeadlineSeconds`. Enable `proc_open` for
those processes. Calls with a per-call deadline from a web request also need
a supported PHP CLI on the web process's `PATH`. Custom implementations of
`HostResolverContract` keep their existing API and should enforce their own
lookup timeout.

Run `php artisan outbound:check` and restart the workers once the check passes.
If you are upgrading from rc.5 or earlier, complete the conversion below
before restarting.

### From 1.0.0-rc.5 or earlier

Follow the steps under [Encrypted columns](#encrypted-columns), with these
differences:

- In step 3, run `php artisan migrate` after the deploy.
- In step 4, `outbound:reencrypt` is all or nothing. It runs in one
  transaction, together with `outbound:check`. If a row cannot be converted or
  the check fails, it names the problem, rolls back every change and exits
  `1`: fix the problem and run it again. When it succeeds, the conversion is
  recorded.
- After that, restoring the backup from before the upgrade is the only way to
  convert old values again.

### Retire legacy values

If `outbound:check` reports legacy rows after the conversion was recorded, they
were stored later. Keep the row in `webhook_encryption_conversions`, and first
find out how the values got there. If they are your own data from before the
upgrade, restore the whole database from the backup taken before it and upgrade
again.

Otherwise replace the values and remove the old ones. The check fails until no
legacy value is stored, whether or not it is still in use. Back up the database
first. Each table has its own ids: never use the ids of one for another.

**Secrets.** Rotation only revokes the old row, so delete it afterwards. Then
give each new secret to its receiver.

```php
use Illuminate\Support\Facades\DB;
use Qiick\Outbound\Models\WebhookEndpointSecret;
use Qiick\Outbound\Webhooks\SecretRotator;

$legacySecretIds = DB::table('webhook_endpoint_secrets')
    ->whereNotNull('secret')->where('secret', 'not like', 'v2:%')->pluck('id');

$legacyPrimarySecrets = WebhookEndpointSecret::query()->with('endpoint')
    ->whereKey($legacySecretIds)->where('is_primary', true)->get();

foreach ($legacyPrimarySecrets as $secret) {
    // Null when the endpoint is soft-deleted: it needs no new secret.
    if ($secret->endpoint !== null) {
        app(SecretRotator::class)->rotate($secret->endpoint, 0);
    }
}

WebhookEndpointSecret::query()->whereKey($legacySecretIds)->delete();
```

**Headers.** Clear them, then enter the right ones again where the endpoint
needs them.

```php
use Illuminate\Support\Facades\DB;
use Qiick\Outbound\Models\WebhookEndpoint;

$legacyEndpointIds = DB::table('webhook_endpoints')
    ->whereNotNull('headers')->where('headers', 'not like', 'v2:%')->pluck('id');

WebhookEndpoint::withTrashed()->whereKey($legacyEndpointIds)->update(['headers' => null]);
```

**Deliveries.** Note what you need from their attempts first: the attempts are
deleted with them.

```php
use Illuminate\Support\Facades\DB;
use Qiick\Outbound\Models\WebhookDelivery;

$legacyDeliveryIds = DB::table('webhook_deliveries')
    ->whereNotNull('payload')->where('payload', 'not like', 'v2:%')->pluck('id');

WebhookDelivery::query()->whereKey($legacyDeliveryIds)->delete();
```

Then dispatch the events that are still needed. The same event id works only
after the old row is gone, because it is unique per endpoint. To keep a
delivery that is already settled, leave its id out and clear only its body with
`update(['payload' => null])`.

Run `php artisan outbound:check` again. The record protects against values
added to these columns, not against someone who can write to every table, so
limit who can write to the database.

### Product markers

If your product keeps its own marker for this conversion, it still works. It
can run `outbound:reencrypt` inside its own transaction, and a rollback there
also undoes the package's record. Make the marker or the command the first
query of that transaction: on MySQL, an earlier query fixes the snapshot that
your own later checks read. You can remove the marker after this upgrade.

## To 1.0.0-rc.6

**Every installation must stop its queue workers, deploy, run
`php artisan outbound:reencrypt`, then restart the workers.** Workers still on
`1.0.0-rc.5` cannot read the new rows. The command needs a temporary
environment variable: follow the steps below in order.

### Encrypted columns

No database migration is required, but the rows you already have must be
re-encrypted once.

If you install `1.0.0-rc.7` or later, read
[the differences](#from-100-rc5-or-earlier) first.

Endpoint secrets, endpoint headers and delivery bodies are now encrypted for
the row they are stored in. Values written by `1.0.0-rc.5` or earlier are
refused until `outbound:reencrypt` has rewritten them, in place.

1. Back up the database and keep `APP_KEY` with the backup. Earlier versions
   cannot read the new format, so a rollback after this point needs the backup.
2. Stop the queue workers and the delivery workers, and put the application in
   maintenance mode (`php artisan down` also stops the scheduled worker). Web
   and worker processes must not run different versions of the package.
3. Run `composer update qiick/laravel-outbound`, deploy, set
   `OUTBOUND_ACCEPT_LEGACY_ENCRYPTION=true` and rebuild the configuration
   cache.
4. Run `php artisan outbound:reencrypt --dry-run`, then
   `php artisan outbound:reencrypt`. It can be repeated, and it leaves a row
   it cannot process unchanged, names its table and column and exits `1`.
   A body that does not match its `payload_hash`, a secret without a valid
   `whsec_` value and headers that are not a map of strings are never rewritten
   or sent: find out how they got there, then replace or clear the value.
5. Remove the variable, rebuild the configuration cache and run
   `php artisan outbound:check`. It fails while a legacy row is left, and
   while the variable is still set after the last one is gone.
6. Restart the workers and leave maintenance mode.

Beyond these checks, the command cannot tell whether an old value belongs
to its row. If someone else may have written to the database, do not
re-encrypt: replace each secret with `SecretRotator::rotate()` and a grace
period of 0, enter the headers again and dispatch the pending events again.
The old values stay in the database: [retire them](#retire-legacy-values) too.

If you upgraded without these steps, no body is lost. Attempts are refused and
count towards the retry limit. Follow the steps from 2, then send exhausted
deliveries again with `redeliverRange()`, within the payload retention.

Restoring a backup from before the upgrade needs steps 2 to 6 again.

In your code:

- Select `public_id` with `headers`, and `public_id` and `endpoint_id` with
  `secret` or `payload`. Without them, reading the column throws
  `DecryptException`.
- Write these columns through the models. A ciphertext copied to another row
  with a raw query or a seeder does not decrypt there. `replicate()` works.
- A delivery is refused, and an export throws, when `payload_hash` does not
  match the body. `usePayload()` sets both.

### HTTP request options

- `timeoutSeconds`, `connectTimeoutSeconds` and `maxResponseBytes` of
  `HttpRequestOptions` now default to null, which means the client's
  configured value. A call that passed only other options, such as
  `new HttpRequestOptions(followRedirects: true, maxRedirects: 3)`, used 5 s,
  3 s and 1 MiB whatever `outbound.http` said. If you changed those settings,
  they now apply to these calls as well.
- `outbound.http.max_response_bytes` is the most a call can ask for. If a call
  needs a larger response, raise the setting and pass a lower
  `maxResponseBytes` in the other calls.
- `maxResponseBytes: null` used to remove the limit and now means the
  configured one.
- Code that reads these three properties must accept null.
- A client you build yourself has no size ceiling unless you pass
  `maxResponseBytes` to `OutboundHttpLimits`.

## Product adoption checks

- Update the tagged Outbound dependency and the product's Composer lockfile.
  A product that also installs OIDC must use an OIDC constraint that allows
  the chosen Outbound tag. OIDC on `develop` accepts `^0.2.0-beta.5 || ^1.0`.
  The OIDC release candidate requires stable Outbound `^1.0`.
- For a database already on `0.2.0-beta.5`, follow [Upgrading from a beta](#upgrading-from-a-beta).
  Verify the five package tables on a disposable copy before upgrading a
  database that the product needs to preserve.
- Schedule `outbound:work-deliveries`. Keep the package's daily prune, or
  turn it off with `OUTBOUND_WEBHOOK_SCHEDULE=false` and schedule
  `outbound:prune-deliveries` yourself if the product needs its own timing
  or post-prune hook. Run `outbound:check` after migration and config caching.
- Pass the subject's public UUID as `subjectPublicId:` for each delivery
  about a person. Add `OutboundEraser` to the product's resumable erasure
  orchestrator before it deletes the user, and cover cancellation and body
  removal in the product's C17 test.
- An inbound consumer passes a stable non-empty tenant-and-sender scope to
  `StandardWebhookVerifier::verify()`. When using the claim store directly,
  keep the winning `WebhookIdClaim` for release if processing must be retried.

## To 0.2.0-beta.5

- This beta already ships the renames listed under "To 1.0.0-rc.1" below:
  apply that rename table (classes, the attempt column, the dedupe cache
  prefix, the removed command and enum aliases) now, recreate the database,
  and run `outbound:check`. The versioned encryption and the
  `organisation_id` entries of that section come after this beta.

## To 1.0.0-rc.2

From `1.0.0-rc.1`:

- **Guzzle.** The package now requires `guzzlehttp/guzzle:^7.19.1 || ^8.8.1`
  (PKSA-m2sm-vwsc-j9wy). Run
  `composer update qiick/laravel-outbound guzzlehttp/guzzle --with-dependencies`,
  and raise any root constraint that pins Guzzle below 7.19.1 on the 7.x line
  or 8.8.1 on the 8.x line.
- There are no config, schema or public API changes.

## To 1.0.0-rc.1

- **PHP.** Update the web, CLI and queue worker runtimes to PHP 8.4 or later
  before installing this release.
- **Guzzle.** Run `composer update guzzlehttp/guzzle` if the app still locks a
  release below 7.17.4 on the 7.x line or 8.6.4 on the 8.x line.
- **Reset disposable beta tables.** The five create migrations define the RC
  schema. The signing scheme grows to `VARCHAR(64)`, and the key reference
  and scheme list use `TEXT`. Refresh the published create migrations if you
  own a copy. Follow [Upgrading from a beta](#upgrading-from-a-beta) to reset
  a disposable database and run `php artisan outbound:check` before resuming
  dispatch or delivery. The package ships only the five create migrations.
  To retain a beta database, back it up and compare its schema with the
  create migrations. Run product-owned migrations to resolve every drift
  before resuming delivery. Rehearse on a copy and run `outbound:check`.
- **Migrate webhook settings before upgrading.** Record any custom values
  and apply the product settings or bindings below before resuming workers.
  Delete the listed variables from `.env` and the process environment.
  Remove the retired PHP keys from `config/outbound.php` even if they had
  their former defaults. Boot refuses retired variables and keys by name.
  Discard the old configuration cache during deployment before invoking
  Artisan, using the configured cache path
  (`bootstrap/cache/config.php` by default). Rebuild it with the updated
  configuration and run `outbound:check`.

  | Remove from the environment | Replacement |
  | --- | --- |
  | `OUTBOUND_WEBHOOK_AUTO_DISABLE`, `OUTBOUND_WEBHOOK_AUTO_DISABLE_NO_SUCCESS_DAYS`, `OUTBOUND_WEBHOOK_AUTO_DISABLE_MIN_CONSECUTIVE_FAILURES` | Bind `WebhookEndpointDisableSettingsContract` to read product defaults. Defaults remain enabled, 5 days and 10 failures. Explicit endpoint settings still take precedence. Remove `outbound.webhooks.auto_disable.enabled`, `no_success_days` and `min_consecutive_failures` from that config group. |
  | `OUTBOUND_WEBHOOK_AUTO_DISABLE_NOTIFY_OWNER` | Bind `WebhookEndpointNoticeRecipientsContract` and return an empty iterable where owner notices were off. With no binding, the package emails the notifiable creator for automatic disables. Remove `outbound.webhooks.auto_disable.notify_owner`. |
  | `OUTBOUND_WEBHOOK_RESPECT_RETRY_AFTER` | The delivery coordinator honours the receiver delay within the configured retry limits. Remove `outbound.webhooks.respect_retry_after`. |
  | `OUTBOUND_WEBHOOK_RETRY_PRESET`, `OUTBOUND_WEBHOOK_TIMEOUT_SECONDS`, `OUTBOUND_WEBHOOK_DEFAULT_MAX_CONCURRENCY` | Use authorised endpoint settings (`retry_preset`, `timeout_seconds`, `max_concurrency`) or preserve intentional application defaults as literal PHP values under `outbound.webhooks` in the published config. |
  | `OUTBOUND_WEBHOOK_RETRY_JITTER` | Use the default 30 seconds or preserve the application's PHP value at `outbound.webhooks.retry_jitter_seconds`. |

- **Transport defaults.** HTTPS is required unless the deployment explicitly
  allows HTTP. Public destinations are the default. Review
  [the deployment exceptions](docs/public-api.md#environment-standard-and-deployment-exceptions)
  and refresh older published configuration. Private webhook targets
  still require a product-authorised opt-in on each endpoint.
  `OUTBOUND_TIMEOUT_SECONDS` applies when the container client sends without
  explicit request options. Remove `OUTBOUND_MAX_REDIRECTS` and
  `outbound.http.max_redirects`. For calls that need redirects, set
  `followRedirects` and a positive `maxRedirects` in the request options.
  `outbound:check` warns when either transport exception is active.
- **Inbound timestamp tolerance.** Set `OUTBOUND_WEBHOOK_TOLERANCE_SECONDS`
  or `outbound.webhooks.replay_tolerance_seconds` to an integer from 1 to 3600
  seconds. Boot refuses values outside that range. The default is 300 seconds.
- **Delivery limits.** The endpoint's overrides are bounded by
  `outbound.webhooks.max_attempts` and `outbound.webhooks.max_concurrency`,
  both defaulting to 10. A concurrency of zero pauses new sends for that
  endpoint while other endpoints remain eligible. Encrypted bodies for named
  subjects expire within 30 days, even if a retry plan is longer. Use visible
  ASCII webhook ids without spaces or dots.
- **Contract imports.** Import `JitterSourceContract`, `PortPolicyContract`,
  `SeenWebhookIdStoreContract` and `WebhookSecretResolverContract` from
  `Qiick\Outbound\Contracts`. Use the package delivery and attempt models
  for persisted records. The old `DeliveryAttempt` value object is internal.

- **Removed the legacy webhook bridge.** Remove `outbound.webhooks.allow_raw_legacy_secret`,
  `outbound.webhooks.legacy_profiles`, and `OUTBOUND_WEBHOOK_ALLOW_RAW_LEGACY_SECRET`.
  Boot errors name any old setting with a value other than its disabled default.
  `LegacyWebhookProfileContract` and `WebhookSecret::parseAllowingLegacyRaw()`
  are gone. Use `WebhookSecret::parse()` with `whsec_` keys. Before upgrading,
  move receivers to Standard Webhooks, drain pending deliveries that used legacy
  bodies, and rotate or convert raw signing keys. To keep the same key bytes,
  prepend `whsec_` to the stored base64 and validate it with `WebhookSecret::parse()`.
  Fresh installs omit `webhook_endpoints.legacy_profile` and
  `webhook_endpoint_secrets.is_legacy_raw`. An endpoint with a non-null
  `legacy_profile` is refused at send time. For a database carried forward
  from beta, remove both columns through a product migration after migrating
  the receiver and converting or rotating the signing keys.

- **Standard `organisation_id`.** `webhook_endpoints.organisation_id` and the
  delivery snapshot `webhook_deliveries.organisation_id` are nullable and indexed.
  When upgrading a populated database, preserve any existing organisation values
  and add missing columns as nullable with their indexes. Null means
  instance-level. If the product used its own column for
  organisation scope, backfill the endpoint from that authoritative mapping.
  Backfill historical deliveries only where the product knows the organisation
  at dispatch time. Copying an endpoint's current organisation may misattribute
  an older delivery after a move. Drain pending deliveries or backfill their
  snapshots before moving an endpoint out of instance scope, since workers
  require the delivery and endpoint organisations to match. For future dispatch,
  set the endpoint's organisation in product code and pass `organisationId:`.
  Keep `outbound.webhooks.scope_column` for a finer product scope.
  `OutboundEraser` and `OutboundExporter` now narrow to an organisation, and
  `OrganisationScopeUnsupportedException` is removed.
  Decision: `docs/decisions/2026-12-01-organisation-id.md`.

- **Versioned encryption at rest.** `secret`, `headers` and `payload` are now
  written as `v1:<cipher>:<key id>:<Laravel payload>`, and `payload_hash` as
  `sha256:<hex>`. If retaining beta rows, widen the old `CHAR(64)`
  `payload_hash` to nullable `VARCHAR(160)` in a product migration on MySQL,
  MariaDB or PostgreSQL. SQLite already stores it as unbounded `varchar`.
  Existing bare hex digests and Laravel ciphertext remain
  readable. Run `php artisan outbound:reencrypt` (`--dry-run` first) to bring
  existing ciphertext into the new envelope. See README, "Encryption at rest
  and key rotation".
- **Renamed public classes.** Import the new names; nothing else changed:
  `Qiick\Outbound\Contracts\HostResolver` → `HostResolverContract`,
  `Qiick\Outbound\Retry\Randomizer` → `JitterSourceContract`,
  `Qiick\Outbound\Ssrf\PortPolicy` → `PortPolicyContract`,
  `Qiick\Outbound\Webhooks\SeenWebhookIdStore` → `SeenWebhookIdStoreContract`,
  `Qiick\Outbound\Webhooks\WebhookSecretResolver` → `WebhookSecretResolverContract`,
  `Qiick\Outbound\Ssrf\UnsafeUrl` → `UnsafeUrlException`,
  `Qiick\Outbound\Delivery\DeliveryStatus` →
  `Qiick\Outbound\Enums\WebhookDeliveryStatusEnum`, and
  `Qiick\Outbound\Console\Commands\PruneWebhookPayloadsCommand` →
  `PruneWebhookDeliveriesCommand`. `DeliveryAttempt::sanitiseErrorMessage()`
  is now `sanitizeErrorMessage()`. The enum's backing values, exception
  reasons, bindings, wire format and the `outbound:prune-deliveries` command
  name stay the same. Containers resolving the old interface names must be
  updated when the package is upgraded. The deprecated
  `Qiick\Outbound\Delivery\DeliveryStatus` alias is removed before RC: queued
  payloads serialized under the old class name must drain before the upgrade,
  and 1.0 ships no compatibility alias.
- **Renamed attempt column.** `webhook_delivery_attempts.request_id` is now
  `receiver_request_id` (`string(128)`). It holds the receiver's `X-Request-Id`,
  sanitised to the token alphabet, then stored whole or null, never silently
  truncated; the old name is gone.
  `0.2.0-beta.5` already includes this rename.
- **No generic `schema_version` column.** `webhook_endpoints.payload_version`,
  `webhook_deliveries.payload_version` and `webhook_endpoint_secrets.scheme`
  are the version fields. No consumer reads a generic row-format column, so
  none is added.
- **Every date column is `dateTime`**, including `created_at`, `updated_at`,
  `deleted_at` and `attempted_at` (milliseconds). PHP writes UTC. `created_at`
  and `updated_at` are explicit non-null columns with no database default;
  `deleted_at` stays nullable for soft deletes. `0.2.0-beta.5` already includes
  these date columns.
- **Versioned dedupe cache prefix.** `outbound:whid:` is now
  `outbound:whid:v1:`. Products that inspect or clear webhook-id claim keys
  directly must use the new prefix; old beta records are outside it.
- `WebhookRedeliveryRequestedEvent::$triggeredBy` is `?string`, the asking
  user's public id or null, never the internal bigint. Listeners that logged
  the integer must read the public id. The `redeliver()` and `redeliverRange()`
  arguments stay internal user ids for the delivery and attempt columns.
- **`OutboundExporter` is public.** Add it to the product's export orchestrator
  next to `OutboundEraser`: it is read-only, mirrors the eraser's stores and
  selection and returns a JSON-encodable array keyed by store with the
  conservative `observed` basis and `rows`. A mixed store adds a scalar
  row-level `basis` (`provided` or `observed`) that overrides it: endpoint
  references are `observed`, person-configured headers and webhook secrets are
  `provided`. Rows about the person as subject are full; records they only
  created or acted on for somebody else carry `type`, `public_id`, `action` and
  `at`. Person-configured secrets carry `value: null` and `secret: true`, never
  values; internal signing material and receiver response headers are absent.
  The export reads no cache and has no cleanup side effects. See
  `docs/public-api.md`.
- **Contract method sets are frozen at RC.** Every Contract in
  `docs/public-api.md` is app-implemented; adding a method requires a major
  release. Within 1.x, add a separate optional interface instead. Products
  implementing `HostResolverContract`, `MetadataPolicyContract`,
  `PortPolicyContract`, `JitterSourceContract`,
  `WebhookEndpointNoticeRecipientsContract`, `WebhookSecretResolverContract` or
  `SeenWebhookIdStoreContract` must match the RC signatures.

- `outbound:check` now fails when a webhook table still has an older beta's
  columns. Run it after migrating: it names each column to add, relax or drop.
- **Laravel at least 12.71.0 or 13.40.0.** Older framework releases, and
  older releases of some framework dependencies (Symfony HTTP, mailer and
  mime components, `league/commonmark`), have published advisories and no
  longer install alongside the package. Run
  `composer update laravel/framework --with-all-dependencies`.
- **New column `webhook_delivery_attempts.trace_id`** (`char(32)`, nullable,
  indexed) in the `create_` migration. Recreate the database; the package
  leaves it null for now.
- **The beta command names are gone.** `outbound:webhooks:work` and
  `outbound:webhooks:prune` no longer exist: schedule
  `outbound:work-deliveries` and, only with `OUTBOUND_WEBHOOK_SCHEDULE=false`,
  `outbound:prune-deliveries`. Run `outbound:check` before the deploy: it
  names any schedule entry that still uses an old name, and the replacement.
  Keep any product-specific post-prune hook on the new command.

## From unreleased commits

- Prefer depending on a tagged release once one exists; do not pin `dev-develop`
  in production products.
- Config keys use the `outbound.*` / `OUTBOUND_*` names. Products that still
  expose legacy `WEBHOOKS_*` env vars should map them at the application layer;
  this package does not read `WEBHOOKS_*`.
- After `0.1.0`, `qiick/laravel-oidc` is expected to depend on this package and
  delete its local `RemoteUrlGuardService`. Until then, shared SSRF fixtures are
  copied so blocklists cannot drift silently.

## To 0.2.0-beta.4

- Resolve the signer, verifier, guard, pinned HTTP client, secret rotator
  and retry policy from the Laravel container. For an independent URL
  policy and HTTP limits, use `OutboundHttpStackData::make()`. Verification
  requires a dedupe store and returns a winning claim on success.
- The `webhook_delivery_attempts` create migration no longer declares
  `response_excerpt`. Recreate the beta schema, or remove the obsolete
  column when preserving existing deliveries. The package records only
  response diagnostics.
- Refresh a published `config/outbound.php` from the updated vendor template
  and reapply your overrides. Older copies cast environment values before
  the package can validate them. An explicit null or blank is invalid for
  boolean and integer settings. Use an unpadded integer such as `30` in
  place of `030`. Rebuild Laravel's config cache after the change.
- Guzzle must be at least 7.15.2 on the 7 line or 8.0.1 on the 8 line
  (`composer update guzzlehttp/guzzle`): the older releases have published
  advisories, one of them a host check bypass.
- `webhook_deliveries.subject_public_id` (uuid, nullable, indexed) and
  `claimed_triggered_by` (nullable, indexed, foreign key to the users table
  like `next_attempt_triggered_by`) are new in the `create_` migration, and
  `payload_hash` is nullable (pre-1.0): recreate the database, or add the
  columns and their indexes and alter `payload_hash`.
- `outbound.webhooks.payload_retention_days` above 30 now fails the boot.
  Deliveries dispatched without `subjectPublicId` keep their body for the
  retention only: a retry plan longer than that is cut short.
- Pass `subjectPublicId:` to `dispatch()` for every event about a person, and
  call `OutboundEraser` from the product's erasure orchestrator only (README,
  "Erasure"). A delivery queued without it keeps its encrypted payload until
  it expires.
- **Commands renamed** to the fleet form `outbound:<verb>-<object>` (F6):
  `outbound:webhooks:work` is `outbound:work-deliveries` and
  `outbound:webhooks:prune` is `outbound:prune-deliveries`. Update the
  product's schedule (`routes/console.php`) and any deploy script.
  Version `0.2.0-beta.4` is the last beta with these hidden aliases.
  They are removed in `1.0.0-rc.1`. The old worker command logs at most once
  an hour through the configured cache.
  `outbound:check` fails if a schedule still uses either old name.
- **The package schedules `outbound:prune-deliveries` itself** (daily,
  `onOneServer()`, `withoutOverlapping()`): remove the product's own
  `Schedule::command(...prune...)` line, or set `OUTBOUND_WEBHOOK_SCHEDULE=false`
  to keep it. A published config gets the new `outbound.webhooks.schedule`
  key from the package default.
- **The owner email listener and the package's default
  `WebhookEndpointNoticeRecipientsContract` binding are registered only
  while `outbound.webhooks.auto_disable.notify_owner` is on** at boot (F3).
  A product that resolves the contract independently must supply its own
  binding when the switch is off.
- Add `php artisan outbound:check` to the deploy (F2).

### Inbound claim stores

- Inbound dedupe uses Laravel locks on Redis or the database. Apply
  Laravel's cache and cache-lock migrations before deploying a database
  store. File, Memcached and DynamoDB lock release cannot atomically
  verify ownership, so move a verifier using them to a supported store.
  Excubia and Signaculum both default to the database store in their
  versioned config. Check the actual deploy setting before upgrading.
  Stop old verifier processes before starting the updated ones. Keep
  PHP and Redis host clocks synchronized. Old beta replay records stay
  active until expiry and cannot be released by the new lock API. A
  redelivery for one of those records is dropped until its original TTL
  expires. For Redis, the old records use the cache connection and the
  new locks use the configured lock connection. If changing the cache
  backend, connection or namespace, wait out the previous replay TTL
  before resuming verification. Also wait before rolling back to a beta
  that reads only the old cache records. Confirm with `outbound:check`.

## To 0.2.0-beta.3 (endpoint private hosts)

- `webhook_endpoints.allow_private_hosts` is `NOT NULL DEFAULT false` (the
  `create_` migration changed, pre-1.0): recreate the database, or set
  `allow_private_hosts = false` where it is null and alter the column. An
  endpoint left at null used to inherit the global setting; it now stays off
  private hosts until the product sets it to `true` (with `forceFill()`),
  which counts only while `ssrf.allow_private_hosts` allows them.

## To 0.2.0-beta.2 (adoption fixes)

Read the first item before upgrading: it changes which destinations can be
reached.

- **Private hosts: the global setting is now the ceiling.**
  `ssrf.allow_private_hosts` (`OUTBOUND_ALLOW_PRIVATE_HOSTS`) decides whether
  private, loopback and link-local addresses can be reached at all; a call or
  an endpoint can only narrow it.
  - `UrlGuardOptions(allowPrivateHosts: true)` no longer opens private hosts
    on a guard that refuses them. Pass `null` (the new default) to inherit
    the guard's setting, or `false` to refuse private hosts for one call.
  - `outbound.webhooks.allow_endpoint_private_hosts`
    (`OUTBOUND_WEBHOOK_ALLOW_ENDPOINT_PRIVATE_HOSTS`) is removed. An
    endpoint's `allow_private_hosts` now reads: null inherits the global
    setting, `false` refuses private hosts for that endpoint, `true` never
    allows what the global setting refuses.
  - A product that let a few endpoints reach internal hosts with the global
    setting off now turns `ssrf.allow_private_hosts` on and sets
    `allow_private_hosts = false` (with `forceFill()`) on every endpoint that
    must stay public; with the global setting on, an endpoint left at null
    reaches private hosts.
- The `create_` migrations index three foreign keys (pre-1.0, so they
  changed). A database migrated with `0.2.0-beta.1` runs `migrate:fresh`, or
  adds the indexes once (MySQL and MariaDB already have them from the
  foreign keys):
  `CREATE INDEX webhook_endpoints_created_by_index ON webhook_endpoints (created_by)`,
  `CREATE INDEX webhook_deliveries_next_attempt_triggered_by_index ON webhook_deliveries (next_attempt_triggered_by)`,
  `CREATE INDEX webhook_delivery_attempts_triggered_by_index ON webhook_delivery_attempts (triggered_by)`.

## To 0.2.0-beta.1 (webhook delivery)

- Run `php artisan migrate`: the package now loads the migrations of five
  tables (`webhook_endpoints`, `webhook_endpoint_secrets`,
  `webhook_subscriptions`, `webhook_deliveries`, `webhook_delivery_attempts`).
  Their names are fixed; an unreleased product with its own tables of the same
  names drops or renames them and recreates its schema on the package tables.
- Do not publish the migrations unless you also set
  `OUTBOUND_MIGRATIONS_LOAD=false` everywhere: with both, `migrate` fails on
  the second `create` of each table.
- Mass assignment takes an explicit allow-list per model. Set a secret with
  `WebhookEndpointSecret::useSecret()` and a body with
  `WebhookDelivery::usePayload()`; lifecycle and retry columns are written by
  the package. `Model::unguard()` / `Model::unguarded()` (common in seeders)
  turns the allow-lists off: seed secrets with `SecretRotator`, never with
  `create([... 'is_primary' => true])`, or the endpoint ends up with two
  primaries and stops signing. A secret cannot be `replicate()`d.
- `webhook_endpoints.headers` is now `text` under the `encrypted:array` cast,
  and hidden from arrays and JSON: recreate the database. Like `secret` and
  `payload`, it is unreadable after an `APP_KEY` rotation unless the old key
  is in `APP_PREVIOUS_KEYS`.
- Schedule `outbound:webhooks:work` (`outbound:work-deliveries` since the F6
  rename above, for example `everyFiveSeconds()`) and dispatch events with
  `WebhookDeliveryCoordinator::dispatch()` instead of a product job. Webhook
  POSTs now time out after 15 s
  (`OUTBOUND_WEBHOOK_TIMEOUT_SECONDS`): a scheduler or queue timeout around
  the command must be longer. `webhook_deliveries` gains `claimed_until` and
  `exhausted_reason`: recreate the database.
- Auto-disable is on by default (410 at once; otherwise 5 days without a
  success and at least 10 consecutive failures), and the endpoint's
  `created_by` user is emailed through the application's user model, which
  must use `Notifiable`. Set `OUTBOUND_WEBHOOK_AUTO_DISABLE=false` or
  `OUTBOUND_WEBHOOK_AUTO_DISABLE_NOTIFY_OWNER=false` to opt out, and offer
  users a way to re-enable an endpoint (`enableEndpoint()`, the only
  supported way). `created_by` and `auto_disable` are no longer
  mass-assignable: set them in your own code (`created_by` from
  `auth()->id()`), never from request input, since the disable email goes
  to `created_by`.
- `webhook_deliveries` gains `next_attempt_trigger` and
  `next_attempt_triggered_by` (redelivery): recreate the database. A
  redelivery keeps its `webhook-id`, so a consumer that claimed the id and
  then failed drops it as a duplicate until the claim expires.
- Schedule `outbound:webhooks:prune` (`outbound:prune-deliveries` since the
  F6 rename above, for example `daily()`). Bodies are kept 30 days after
  dispatch (`OUTBOUND_WEBHOOK_PAYLOAD_RETENTION_DAYS`), or until their retry
  plan ends if later, then cleared. Settled delivery rows are deleted after
  90 days (`OUTBOUND_WEBHOOK_DELIVERY_RETENTION_DAYS`).
  `WebhookExhaustedReasonEnum` gains `PayloadExpired`: add it to any
  exhaustive `match`.
- `SeenWebhookIdStore` gains `release()`: a custom implementation must add
  it. Webhook ids with a `.` and event types outside dot-separated
  `[A-Za-z0-9_]` segments (for example `invoice-paid`) are now refused.
- `SeenWebhookIdStore::claim()` takes a `WebhookIdClaim` instead of the
  scope and id, and `release()` takes that claim: a custom store implements
  `claim(WebhookIdClaim $claim, int $ttlSeconds): bool`, stores
  `$claim->token`, and releases only while it still holds that token. A
  direct caller builds the claim with `WebhookIdClaim::generate($scope,
  $webhookId)`. `StandardWebhookVerifier::verify()` returns the claim it won
  (null without a store in that beta). Keep it to release the id when
  processing fails. The unreleased verifier always requires a store.
  Event types are at most 191 bytes, and webhook ids must be valid UTF-8.
- The minimum Guzzle on the 7 line is 7.12 (`^7.12 || ^8.0`): run
  `composer update guzzlehttp/guzzle` if the application pins an older 7.x.
- `webhook_deliveries.payload_expires_at` is required: a product that
  inserts delivery rows itself (seeders, imports) sets it, or the insert
  fails. Recreate the database.
- Replace `DeliveryAttempt::MAX_ERROR_MESSAGE_BYTES` with
  `DeliveryAttempt::maxErrorMessageBytes()`. Check a published
  `config/outbound.php`: a value of the wrong type (a quoted number, `'yes'`
  for a boolean) or an unknown `retry_preset` now stops the boot with the
  key's name. Pass `asMultipart()` a list of parts.
- Replace `RetrySchedule::MAX_DELAY_SECONDS` with
  `RetrySchedule::maxDelaySeconds()`; `MAX_JITTER_SECONDS` is gone (one hour,
  internal). `RemoteUrlGuard` now refuses host names with characters other
  than letters, digits, hyphens, underscores and dots.
- Pass `dedupeScope` to every `StandardWebhookVerifier::verify()` call (the
  secret's or endpoint's id); it no longer defaults to `'default'`. Set the
  scope column of a `WebhookEndpoint` with `forceFill()`: `fill()` and
  `create()` ignore it now.
- `webhook_endpoints` gains `rate_window_started_at`, `rate_window_attempts`
  and `throttled_at` (the throttle's state): recreate the database. An
  endpoint's `rate_limit_per_minute` now caps its attempts per minute (null
  or 0: no limit), and is no longer mass-assignable: set it with
  `forceFill()`.
- A product that scopes endpoints adds its scope foreign key to
  `webhook_endpoints` with its own migration and sets
  `OUTBOUND_WEBHOOK_SCOPE_COLUMN` (see the README, "Webhook tables").
- Add the new `DeliveryStatus` cases (`Pending`, `Exhausted`, `Cancelled`) to
  any exhaustive `match`.
- This beta changed the `create_` migrations. Follow the
  [beta upgrade procedure](#upgrading-from-a-beta) for the applicable
  disposable reset or product-owned migration.

## To 0.1.1 (webhook id stores)

- Catch the typed webhook exceptions (`DuplicateWebhookIdException`,
  `WebhookIdStoreFailedException`, `InvalidWebhookSignatureException`)
  instead of matching messages; the messages are unchanged.
- The webhook id cache must be database, redis, memcached, dynamodb or file
  (single host). `storage` and `failover` are refused and array is for tests
  only: resolving `StandardWebhookVerifier` with a refused store throws
  `UnsupportedWebhookIdCacheStoreException`.

## To 0.1.0 (first release)

- `composer require qiick/laravel-outbound`, publish `outbound-config` if the
  defaults need changing, and replace the product's own URL guard with
  `RemoteUrlGuard` (README, "SSRF").

## Deprecation windows (products)

- Externa legacy `X-Externa-*` webhook headers: dual-send with Standard Webhooks
  for **6 months or two minor releases, whichever is longer** (core-hardening
  decision, 2026-11-20).
