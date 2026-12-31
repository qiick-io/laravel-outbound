# Contributing to laravel-outbound

Thanks for helping. A few rules keep the codebase consistent:

1. Open or pick an issue first. One topic per pull request.
2. Branch from `develop` as `<type>/<issue>-<kebab-slug>` (types: feat, fix, refactor,
   chore, docs, test, perf, ci, build, security).
3. Use Conventional Commits; PR titles follow the same format. Body lines stay
   at or under 100 characters.
4. Open the PR against `develop`. PRs are squash-merged. Never push to
   `develop` or `main` directly; never tag or publish to Packagist from a PR.
5. Before pushing run `composer test` (Pest), `composer lint` (Pint) and
   `composer analyse` (PHPStan).
6. Code style: strict types, `final` by default, `@api` on SemVer surfaces,
   English docblocks that explain *why*, no abbreviations.
7. Security checks are never weakened. A change to the SSRF guard, DNS pin,
   redirect loop, webhook signer/verifier or secret parsing needs a test that
   proves a bad value is refused. Prefer red-first tests; run
   `vendor/bin/pest --mutate` on the mutation targets named in the design.
8. Tests stay deterministic: no live network. Inject `HostResolverContract`, HTTP
   transport, clock and randomizer fakes.
9. Add a [changelog fragment](changelog.d/README.md) for user-visible changes.
10. Use [Conventional Comments](https://conventionalcomments.org/) in reviews.

## Security issues

Report vulnerabilities privately through GitHub as described in [SECURITY.md](SECURITY.md).

## Conduct

Everyone taking part follows the [Code of Conduct](CODE_OF_CONDUCT.md).

## Licence

By contributing, you agree to license your contribution under the repository's [licence](LICENSE). File-specific licences are recorded in [REUSE.toml](REUSE.toml).
