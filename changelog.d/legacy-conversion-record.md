### Security

- **Encryption at rest.** `outbound:reencrypt` now records in the database that the conversion of legacy values is complete. After that they are refused for good, even with `OUTBOUND_ACCEPT_LEGACY_ENCRYPTION=true`. The converted rows and the record are committed together, only when every row is valid and `outbound:check` passes. If anything fails, nothing changes. A new installation starts with the conversion recorded.

### Upgrade notes

- Run `php artisan migrate`: it adds the table `webhook_encryption_conversions`. If you publish the package migrations, copy the new file first. Installations already converted on `1.0.0-rc.6` have nothing else to do. Follow [UPGRADING](UPGRADING.md#to-100-rc7).
