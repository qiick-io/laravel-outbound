### Added

- **Deploy check.** `outbound:check` fails when `proc_open` is disabled and the default host resolver is in use. Webhook sends resolve host names in a child PHP process, so without it every send to a host name was recorded as `refused` until the delivery was exhausted. A product with its own `HostResolverContract` is not checked.
