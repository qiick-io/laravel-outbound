# 0008 Standard personal-data eraser shape

## Status

Accepted

## Date

2026-11-24

## Context

Deliveries can carry payloads about a person. Pending deliveries must not go out after an erasure request, and actor columns can point at the person.

## Decision

`OutboundEraser` follows the fleet eraser shape. It cancels pending deliveries whose `subject_public_id` matches the subject, clears attributable personal fields, nulls actor columns that point at the person, and reports encrypted payloads that cannot be attributed under the documented retention limit. Organisation-scoped runs honour `organisation_id` on endpoints and delivery snapshots.

## Alternatives considered

- Delete endpoint configuration on user erasure: rejected; endpoints are organisation configuration, not personal data.
- Depend on database cascades alone: rejected; counts and resumable orchestration need explicit updates.

## Consequences

Products set `subject_public_id` when queueing person-related events. Deliveries without that reference cannot be targeted and stay under payload retention rules.

## Links

- Fleet: [Shared packages](https://github.com/qiick-io/app-ui/blob/develop/docs/adr/0007-shared-packages-cross-cutting.md)
