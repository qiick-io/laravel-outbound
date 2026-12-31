> **Managed file.** Generated from qiick-io/app-ui standards. Do not edit in product repos; change `standards/` in app-ui and run the sync from your pinned app-ui ref.

# Dependency register

## Packages

Every Composer package (`package: true` in `qiick-standards.json`) keeps `docs/dependencies.md` up to date. List every runtime entry in the root `composer.json` `require` object, including platform requirements such as `php` and `ext-*`; do not list `require-dev`.

For each dependency, document its version constraint, why that minimum is needed, what the package uses, what it replaces or extends (classes, actions, or config) and why, who maintains it (company, community, or an individual maintainer), its license, known risks, and a one-line exit plan for replacing it inside the package without changing products.

Update the register in every PR that changes `composer.json` `require`, and review it at every release. When the points replaced or extended outnumber the points used, evaluate an in-package implementation.

The package drift check fails when `docs/dependencies.md` is missing or a `require` name is absent from the table's `Dependency` column. It checks coverage by exact dependency name; reviewers remain responsible for the accuracy of the rationale and risk assessment.

## Products (fleet baseline)

Laravel products share one application profile in
[`standards/dependency-baseline.json`](../dependency-baseline.json): the same
manifest ranges and first lock targets for the core stack, plus capability rows
for optional packages (Horizon, Passport, Lighthouse, …). The human-readable
inventory of which product is on which constraint, which divergences are
reviewed keeps, and which alignments are still open lives in
[`docs/fleet-dependencies.md`](../../docs/fleet-dependencies.md).

The pinned standards check reports drift from that baseline in **REPORT**
(warn-only) mode; it does not fail the gate. Record a keep with `reason`,
`decision` and `review_by` in the baseline `exceptions` or in the product's
`qiick-standards.json` `dependencyBaseline.divergences`. Align undocumented
drift in the product repo, not by lowering the fleet range.
