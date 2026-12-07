# Changelog

## 0.3.0

- Use the matching ExecKernel Core release and expose configurable execution thresholds in deployment settings.
- Preserve functional engine error codes in HTTP responses and align exception mapping with the PHP SDK. Review client-side error handling when upgrading.
- Return English HTTP diagnostics and provide bilingual demo graphs and UI text.
- Require explicit activation of the browser demo with `EXECKERNEL_DEMO_UI=1`; it is disabled by default.
- Register internal HTTP metrics only when an endpoint metrics registry is supplied. The standard deployment does not expose the internal metrics endpoint.
- Remove the in-memory HTTP rate-limiting middleware. The supplied Nginx ingress continues to enforce request limits; custom deployments should configure their own ingress rate limiting.
- Rework bilingual HTTP API guides, endpoint reference, error examples and production documentation, including a consumer Compose example that uses published images.
- Improve package descriptions, keywords and links.

The service remains a single-instance deployment with SQLite-backed sessions. Review the matching Core changelog and deployment settings before updating.

## 0.2.0

Initial public release of the ExecKernel HTTP API and its deployment resources.

- Optional Slim HTTP service for ExecKernel, with exact engine dependency and PHP/JavaScript SDK integration.
- Graph inspection, session creation, navigation, status, resume and deletion.
- SQLite session persistence, conditional writes, migrations and operational checks.
- Nginx/PHP-FPM deployment example and authenticated HTTP integration.
- MIT license and bilingual project introduction.

The service remains a single-instance deployment, not a distributed authorization platform.
