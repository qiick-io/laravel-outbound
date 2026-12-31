### Fixed

- **Webhook delivery.** A run counts as shared once it has seen two fairness units, also when they arrive in different batches. Each send after that gets the shared per-send share. The candidate batch again keeps at most `--limit` further endpoints in memory.
