# 2026-12-01: the standard `organisation_id` on endpoints and deliveries

Approved by the maintainer on 2026-12-01 (pre-RC schema headroom). It
supersedes review decision R2, under which the package had no tenancy column
and a product scoped endpoints only through its own column named in
`outbound.webhooks.scope_column`.

## Decision

- `webhook_endpoints.organisation_id`: a nullable, indexed UUID, stored
  lowercase, with no foreign key, the same type and meaning as in the other
  qiick packages. Null is an instance-level endpoint. It is never
  mass-assignable.
- `webhook_deliveries.organisation_id`: the endpoint's organisation copied
  when the delivery is created, indexed with `subject_public_id`. It is a
  snapshot, so a delivery stays in its organisation when the endpoint moves
  to another organisation or is deleted.
- `WebhookDeliveryCoordinator::dispatch()` takes an optional
  `organisationId`. It reaches only that organisation's endpoints, and a
  dispatch without one reaches only instance-level endpoints.
- `OutboundEraser` and `OutboundExporter` honour an organisation. They touch
  or export only that organisation's endpoints, the deliveries whose snapshot
  is it, and those deliveries' attempts. `OrganisationScopeUnsupportedException`
  is removed.
- `outbound.webhooks.scope_column` stays for a product's own scope inside an
  organisation (externa's projects).

## Why

Product databases should differ only in their product scope, and the
organisation should be the same column everywhere. That makes erasure and
export by organisation work the same in every product. It also means the
fleet's organisation checks never have to learn a product's column name.

Dispatch filtering by organisation fails closed: no product can fan an event
out across tenants by forgetting a scope. A product that uses no
organisations keeps every endpoint at null and sees no change.

The delivery snapshot keeps the delivery log, with its payloads, attributable
to the organisation it was sent for. Without it, a later endpoint change would
move that log.

## Consequences

Fresh installs get the columns in the `create_` migrations. The upgrade from
`0.2.0-beta.5` adds the columns with null values and preserves any existing
values. A product that already scoped by organisation through `scope_column`
backfills endpoint organisation from its own mapping and keeps `scope_column`
for a finer scope. It backfills old delivery snapshots only where it knows the
organisation at dispatch time. See [UPGRADING.md](../../UPGRADING.md).
