### Added

- **Deploy check.** `outbound:check` warns when `outbound:work-deliveries` is not on the schedule, because stored deliveries are then never sent. It stays a warning: a product may run the worker from a job of its own.

### Fixed

- **Redelivery under strict models.** `redeliver()` accepts a delivery taken from a listing when `Model::shouldBeStrict()` is on, instead of throwing `LazyLoadingViolationException`.
