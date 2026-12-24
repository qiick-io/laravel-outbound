### Changed

- **Deploy check.** `outbound:check` warns when the configured users table has no `public_id` column and the product binds no `UserPublicIdResolverContract`. Redelivery events then carry a null `triggeredBy`. The command still exits `0`.
- **Install docs.** The install steps in the README now include `php artisan migrate`.
