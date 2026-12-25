### Changed

- **HTTP request options.** A timeout or response size that `HttpRequestOptions` does not name now uses the configured `outbound.http` value instead of a fixed 5 s, 3 s and 1 MiB. `outbound.http.max_response_bytes` is also a ceiling: a call that asks for more throws `InvalidArgumentException` before anything is sent.

### Upgrade notes

- Raise `OUTBOUND_MAX_RESPONSE_BYTES` if one of your calls needs more than its value (1 MiB by default). `maxResponseBytes: null` no longer removes the limit. See [UPGRADING](UPGRADING.md#http-request-options).
