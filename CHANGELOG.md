# Changelog

## 3.0.1

Same code as 3.0.0. A bad tag made Packagist's 3.0.0 point at the old 2.4.0 code, and Packagist versions cannot be changed. Install 3.0.1 instead of 3.0.0.

## 3.0.0

### Breaking changes
- Removed `rotateEndpointSecret()`. Use `createEndpointSigningKey()`.
- Renamed `RotateSecretResponse` to `CreateSigningKeyResponse` (returned by `createEndpointSigningKey()` and `createInboundSigningKey()`).

### Added
- `hmacSignatureScheme` on inbound and pull endpoints (create parameters, update attributes as `hmac_signature_scheme`, and responses). Values are `body` (default, HMAC of the raw request body) and `stripe` (Stripe webhook verification, which needs the `whsec_...` signing secret as `hmacSecret`).
- `health()` for `GET /health`. It needs no authentication and sends no `Authorization` header. Returns a `HealthResponse`.
