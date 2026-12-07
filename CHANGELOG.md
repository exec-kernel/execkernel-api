# Changelog

## 0.3.0

- Configurable execution budgets and consistent functional HTTP error codes.
- English runtime diagnostics and bilingual demo graphs.
- Browser demo and internal metrics are opt-in.
- Request rate limiting handled by the Nginx ingress rather than in-memory middleware.
- Rewritten bilingual API documentation, deployment examples and package metadata.

## 0.2.0

Initial public release of the ExecKernel HTTP API and its deployment resources.

- Optional Slim HTTP service for ExecKernel, with exact engine dependency and PHP/JavaScript SDK integration.
- Graph inspection, session creation, navigation, status, resume and deletion.
- SQLite session persistence, conditional writes, migrations and operational checks.
- Nginx/PHP-FPM deployment example and authenticated HTTP integration.
- MIT license and bilingual project introduction.

The service remains a single-instance deployment, not a distributed authorization platform.
