### Changed

- **Docs.** The README requirements now name `proc_open` and the PHP CLI, which webhook sends need to resolve host names within their deadline. The README also says that the default disable notice does not check the creator's current access and that `SecretRotator::rotate()` does not cap the grace period. `docs/public-api.md` lists `webhook_subscriptions.filter` as reserved: `dispatch()` does not read it.
