### Changed

- **Webhook delivery.** The delivery worker now carries each organisation's worker time from one run to the next, gives endpoints without an organisation their own share (by scope value, else by creator, else by endpoint), lets a unit with a timed-out send wait for the next run, takes further batches of due deliveries within a run, lets a single send in a shared run use a sixth of `--max-seconds` (at least the connect timeout), and starts no send it cannot give that share. See [UPGRADING.md](UPGRADING.md).

- **Webhook delivery.** `outbound:prune-deliveries` deletes worker time accounts idle for ten half-lives.
- **Webhook delivery.** Endpoint headers can no longer set `Content-Length`, `Transfer-Encoding`, `Connection`, `Expect`, `TE`, `Upgrade` or `Proxy-Authorization`.
- **Verifier.** `StandardWebhookVerifier` and `StandardWebhookSigner` refuse a `webhook-id` over 191 bytes.
- **Export.** `OutboundExporter` no longer exports `receiver_request_id` and `pinned_address` of delivery attempts.
- **HTTP client.** `PinnedHttpClient` keeps only TCP tuning from the curl options of an injected HTTP factory; the client's redirect, protocol, pinning, timeout, proxy and TLS settings always win.
- **Docs.** The README says that with private hosts allowed, link-local addresses outside the metadata list are reachable.

### Upgrade notes

- Run `php artisan migrate`: a new migration creates the `webhook_worker_time` table.
- Export orchestrators and fixtures that expect `receiver_request_id` or `pinned_address` in attempt rows must drop them. Integrations that passed other curl options through an injected HTTP factory lose them; see [UPGRADING.md](UPGRADING.md).
