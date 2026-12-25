### Added

- **Deploy check.** `outbound:check` fails when the configured webhook scope column is missing, and says when the column is numeric, so that `dispatch()` takes an integer scope.

### Security

- **Webhook scope.** `dispatch()` refuses a scope that is not an integer when the configured scope column is numeric. MySQL and MariaDB compared only the leading digits, so an event dispatched with a UUID scope, as the README showed, could be delivered to the endpoints of another project. Applications without a scope column are not affected (GHSA-r3pv-xv7j-p946).
- **Oversized error responses.** A 4xx or 5xx response over `max_response_bytes`, or one that breaks off, now throws `OutboundHttpException` like any other response. It used to surface as Laravel's `RequestException`, which carried the response and put the start of its body, line breaks included, into the application log. Such a webhook attempt now counts towards disabling the endpoint (GHSA-47xv-f877-7fwf).

### Upgrade notes

- If `outbound.webhooks.scope_column` names an integer column, pass that integer as the dispatch scope. If you passed a UUID, delete the deliveries stored for the wrong project before you restart the workers, and dispatch the missed events again. No schema migration is required. See [UPGRADING](UPGRADING.md#to-100-rc5).
