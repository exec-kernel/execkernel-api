# Third-party notices

ExecKernel own code and documentation are licensed under the [MIT License](LICENSE). Third-party components remain under their respective licenses; this notice does not replace their original license texts or copyright notices.

Dependencies are installed using the package managers, not vendored into this source repository. The lockfiles are the authoritative version and dependency inventories. Keep the original notices when redistributing installed dependencies.

## PHP runtime dependencies

| Package | Version | Declared license |
| --- | --- | --- |
| dragonmantank/cron-expression | v3.6.1 | MIT |
| fig/http-message-util | 1.1.5 | MIT |
| execkernel/execkernel | Locked engine revision | MIT |
| guzzlehttp/guzzle | 7.17.0 | MIT |
| guzzlehttp/promises | 2.6.2 | MIT |
| guzzlehttp/psr7 | 2.13.6 | MIT |
| nikic/fast-route | v1.3.0 | BSD-3-Clause |
| open-telemetry/api | 1.12.0 | Apache-2.0 |
| open-telemetry/context | 1.6.0 | Apache-2.0 |
| promphp/prometheus_client_php | v2.15.1 | Apache-2.0 |
| psr/container | 2.0.2 | MIT |
| psr/http-client | 1.0.3 | MIT |
| psr/http-factory | 1.1.0 | MIT |
| psr/http-message | 2.0 | MIT |
| psr/http-server-handler | 1.0.2 | MIT |
| psr/http-server-middleware | 1.0.2 | MIT |
| psr/log | 3.0.2 | MIT |
| ralouphie/getallheaders | 3.0.3 | MIT |
| slim/psr7 | 1.8.1 | MIT |
| slim/slim | 4.15.3 | MIT |
| symfony/deprecation-contracts | v3.8.1 | MIT |
| symfony/polyfill-ctype | v1.37.0 | MIT |
| symfony/polyfill-php80 | v1.43.0 | MIT |
| symfony/yaml | v7.4.24 | MIT |

## OpenTelemetry PHP

The OpenTelemetry API and Context packages are subtree-split distributions of [OpenTelemetry PHP](https://github.com/open-telemetry/opentelemetry-php), licensed under Apache-2.0. Their locked Composer distributions do not contain the top-level license file from the monorepo. A copy of the upstream license is included in [licenses/OpenTelemetry-PHP-LICENSE.txt](licenses/OpenTelemetry-PHP-LICENSE.txt). The upstream project and package authors retain their rights.

## Development dependencies

The Composer development dependencies are not installed by the production API build. They declare the following licenses: BSD-3-Clause (25), MIT (1). See `composer.lock` for the individual packages.

## Container images

The API image installs production Composer dependencies and retains their supplied notices, the ExecKernel license, this file and the supplemental OpenTelemetry license. The web image retains the project license alongside the bundled demo. PHP, Nginx and their underlying system packages remain subject to their upstream licenses and notices. Review the full base-image and system-package obligations before redistributing images.
