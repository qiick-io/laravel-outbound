# 0005 organisation_id on endpoints and deliveries

## Status

Accepted

## Date

2026-12-01

## Context

Products need organisation-scoped dispatch, export and erasure without teaching the package a different tenancy column name per app.

## Decision

`webhook_endpoints.organisation_id` is a nullable indexed UUID (null means instance-level). `webhook_deliveries.organisation_id` snapshots the endpoint's organisation at dispatch time. Dispatch with an organisation reaches only that organisation's endpoints; dispatch without one reaches only instance-level endpoints. Optional `scope_column` remains for a finer product scope inside an organisation.

## Alternatives considered

- Product-only scope column with no standard organisation field: rejected; erasure and export could not share one query shape.
- Foreign key to a package organisations table: rejected; organisations stay product-owned.

## Consequences

Fresh installs get the columns in create migrations. Erasers and exporters honour organisation scope. Forgetting the organisation on dispatch fails closed instead of fan-out across tenants.

## Links

- Fleet: [Fleet core schema](https://github.com/qiick-io/app-ui/blob/develop/docs/adr/0005-fleet-core-schema.md)
