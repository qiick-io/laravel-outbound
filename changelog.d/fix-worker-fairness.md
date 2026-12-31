### Changed

- **Webhook delivery.** The delivery worker now carries each organisation's worker time from one run to the next, gives endpoints without an organisation their own share (by scope value, else by endpoint), lets a single send in a shared run use at most a sixth of `--max-seconds`, and starts no send it cannot give that share. See [UPGRADING.md](UPGRADING.md).

### Upgrade notes

- Run `php artisan migrate`: a new migration creates the `webhook_worker_time` table.
