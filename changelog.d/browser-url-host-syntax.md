### Changed

- **Browser URL check.** `RemoteUrlGuard::assertBrowserUrlIsSafe()` now refuses a host that is not a host name or an IP literal, as `authorize()` already did: for example a host with a backslash or a space, which PHP and a browser read as two different hosts. The host allowlist and the port policy of `UrlGuardOptions` still apply to `authorize()` only.
