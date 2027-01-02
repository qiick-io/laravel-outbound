### Fixed

- **Collection reads.** Dispatch and personal-data export now walk matching endpoints, deliveries, attempts and secrets in bounded keyset pages. Erasure locks each matching id set once, counts from that list, then pages the writes over it, so a caller transaction whose snapshot is older than the last row still erases every current match.
