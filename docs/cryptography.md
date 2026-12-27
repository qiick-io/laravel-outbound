# Cryptography inventory

| Use | Algorithm and persisted representation | Key management |
| --- | --- | --- |
| Standard Webhooks signing and verification | `v1` HMAC-SHA256. Signing keys are 24–64 bytes, 32 bytes by default. Each endpoint secret records its scheme, and each delivery attempt records the schemes and secret public ids. Verification compares signatures in constant time. | The endpoint secret is encrypted at rest. Rotation issues a new primary and temporarily includes the retiring key in the signing set. Standard Webhooks v1 sends no key identifier. |
| Encryption at rest | Laravel `Encrypter` using `app.cipher`. AES-256-CBC with HMAC-SHA256 is the Laravel default. The package also accepts supported AES-GCM and AES-128 configurations. Secrets, static headers and payloads carry `v2:<cipher>:<key id>:<Laravel payload>`. The encryption key is derived with HKDF-SHA256 from the application key, with the cipher, table, column, the row's `public_id` and, for secrets and payloads, its `endpoint_id` as context, so a value decrypts only where it was written. | `APP_KEY` writes current values. `APP_PREVIOUS_KEYS` and `OUTBOUND_PREVIOUS_KEYS` keep older values readable during rotation. `outbound:reencrypt` migrates them to the current envelope. The formats without row context are refused unless `OUTBOUND_ACCEPT_LEGACY_ENCRYPTION` is on for an upgrade, and always once the database records its conversion as complete. |
| Encryption key id | First 64 bits of HMAC-SHA256 under the encryption key over a fixed domain label. Stored as hex in the envelope. | Changes with the encryption key. The identifier selects a configured key. |
| Delivery body digest | SHA-256 stored as `sha256:<hex>` in `webhook_deliveries.payload_hash`. | Unkeyed. A body is sent or exported only when it matches. Readers support the historical bare SHA-256 form and reject unknown tags. |
| Replay claim key | SHA-256 over the scope, a NUL delimiter and the webhook id. The cache key uses the versioned `outbound:whid:v1:` namespace. The claim owner is 128 random bits. | A claim lasts for the verification tolerance window. Release compares the owner token before deleting the claim. |
| Receiver TLS | cURL's TLS backend negotiates the TLS version, cipher and key exchange. The Laravel binding uses a private HTTP factory and verifies HTTPS certificates and receiver hostnames. | Trust roots are supplied by the deployment. Egress proxy credentials, when configured, come from `OUTBOUND_EGRESS_PROXY`. |
| Public identifiers | UUID v7 for persisted rows. | These are record identifiers. |

## Post-quantum readiness

Application-layer signing and encryption currently use symmetric primitives.
The deployment can choose AES-256 for at-rest encryption. The package delegates
TLS negotiation to cURL, so hybrid key exchange depends on the deployed TLS
backend and receiver. OpenSSL 3.5 supports hybrid TLS key exchange groups.
[OpenSSL 3.5 announcement](https://openssl-library.org/post/2025-04-08-openssl-35-final-release/)

The schema has room for longer scheme names, tagged digests, public keys and
external key references. The `public_key` and `key_ref` fields are reserved.
A future signing scheme will also need compatible receiver support and enough
HTTP header capacity for every signature sent during rotation.
