# Governance

`qiick/laravel-outbound` is part of the qiick fleet of Laravel packages. This document describes how the package is maintained (fleet convention F43).

## Roles

- **Maintainer:** owns the roadmap, reviews and merges pull requests, cuts and signs releases, and handles security reports. The maintainer is listed in the repository's `CODEOWNERS` or, without one, is the repository owner.
- **Contributors:** anyone who opens an issue or a pull request. Contributions follow [CONTRIBUTING.md](CONTRIBUTING.md) and the [Code of Conduct](CODE_OF_CONDUCT.md).

## Decisions

- Day-to-day changes are decided in their pull request: the maintainer approves and merges.
- A decision that changes a public contract (an API, a configuration key, a published migration or a fleet standard) starts with a `needs-decision` issue. The implementing pull request links a dated record under [docs/decisions/](docs/decisions/). The [public API policy](docs/public-api.md) and the [migration freeze policy](docs/agents/code.md#contracts-never-break-them) define the compatibility commitments.
- Fleet-wide rules come from the qiick standards in `qiick-io/app-ui`; a difference in this repository is a documented divergence, never a silent one.

## Becoming a maintainer

A contributor with a record of reviewed contributions can be invited by the maintainer. A new maintainer gets write access, is added to `CODEOWNERS` and is named in this file.

## Continuity

If the maintainer is unavailable for more than 30 days, the qiick-io organisation owners may appoint an interim maintainer to handle security reports and releases. Release signing keys are never shared; an interim maintainer signs with their own key registered on GitHub.

## Regulatory role

### Current classification

Under the 2026-12-10 decision (F57), the publisher of qiick releases is a natural person. Nothing is monetized in the European Union under the current distribution model. This repository therefore distributes **non-commercial free and open-source software outside the CRA product-on-the-market scope** (Regulation (EU) 2024/2847 Art. 2(1), Art. 3(23) and recital 18). An open-source steward under Art. 24 must be a legal person (Art. 3(14)); that regime does not apply while the publisher remains a natural person.

### Reporting owner

The repository maintainer coordinates any required reporting. There is no deputy yet. [SECURITY.md](SECURITY.md) describes private vulnerability reporting and how security updates reach users (F19, F38 and F41).

If the manufacturer regime applies, send the early warning and notification to the coordinating CSIRT and ENISA through the Single Reporting Platform without undue delay and no later than 24 and 72 hours after awareness, respectively. The final vulnerability report is due within 14 days after a corrective or mitigating measure is available. The final incident report is due within one month after the 72-hour notification.

From 2027-12-11, if a legal person qualifies as an open-source steward, Art. 24(3) applies Art. 14(1) to the extent the steward participates in product development. Art. 14(3) and (8) apply to severe incidents affecting systems the steward provides for that development, including the duty to notify affected users where applicable.

### Revisit triggers

Revisit this classification when anything becomes monetized in the EU, when paid EU distribution starts, or when a legal entity is created for the publisher.

## Releases

Release preparation is squash-merged into `develop`. The maintainer cuts releases from `develop` to `main` with a merge commit and signs the RC and stable tags on their release commits. Each release's upgrade path is in [UPGRADING.md](UPGRADING.md).

## OpenSSF Best Practices

The README shows the repository's OpenSSF Scorecard results. The maintainer registers the repository at [OpenSSF Best Practices](https://www.bestpractices.dev), completes the passing assessment and adds the badge to the README once the project passes.

## Fleet exceptions at the first RC

- **F15 repository controls.** Both protected branches require
  `standards / standards` and up-to-date checks. Only `develop` requires
  the `Real transport Guzzle 7.19.1` and `Real transport Guzzle 8.8.1`
  checks. Legacy admin enforcement is off on both branches. The F15
  rulesets allow a repository-role pull-request bypass. GitHub reports
  `sha_pinning_required=true` for the repository. Every current workflow
  reference passes the conventions SHA check. The maintainer owns the
  settings changes.

## Changes to this document

Changes go through a pull request approved by the maintainer.
