# Changelog

## 3.0.0

### Breaking changes
- Removed `rotateEndpointSecret()`. Use `createEndpointSigningKey()`.
- Renamed `RotateSecretResponse` to `CreateSigningKeyResponse` (returned by `createEndpointSigningKey()` and `createInboundSigningKey()`).

### Added
- `hmacSignatureScheme` on inbound and pull endpoints (create parameters, update attributes as `hmac_signature_scheme`, and responses). Values are `body` (default, HMAC of the raw request body) and `stripe` (Stripe webhook verification, which needs the `whsec_...` signing secret as `hmacSecret`).
- `health()` for `GET /health`. It needs no authentication and sends no `Authorization` header. Returns a `HealthResponse`.
