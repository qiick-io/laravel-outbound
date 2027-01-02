### Fixed

- **Collection reads.** Dispatch, erasure and personal-data export now walk matching endpoints, deliveries, attempts and secrets in bounded keyset pages, so a large tenant no longer hydrates the whole set in one query.
