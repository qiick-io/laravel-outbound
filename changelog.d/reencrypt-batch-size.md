### Fixed

- **`outbound:reencrypt` memory.** The command read 1,000 rows at a time, bodies included, so 1,000 stored deliveries of 100 KB ended it at PHP's default 128 MB limit, also when no row needed a rewrite. It now reads 25 rows at a time.
