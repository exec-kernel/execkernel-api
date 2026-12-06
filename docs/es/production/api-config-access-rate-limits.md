---
title: "Configuración, acceso y límites de peticiones de la API"
description: "Configura el token y el catálogo de la API desplegada, distingue los límites de ingreso de la memoria de la aplicación e identifica la capa que rechaza una petición."
---

Los controles de la API actúan en distintos puntos de una petición. Nginx decide si el tráfico llega a PHP. El runtime del despliegue lee su token, la ubicación de la base de datos, el catálogo y la duración de las sesiones. Después, la aplicación valida el JSON y realiza una operación de sesión. Saber qué componente ha tomado una decisión permite identificar qué ajuste cambiar y qué puede hacer tu aplicación con la respuesta.

Esta guía trata el despliegue Nginx y PHP-FPM suministrado y, a continuación, el alcance distinto del middleware reutilizable de la aplicación. Retoma el servicio aislado de [Despliegue con Docker](https://docs.execkernel.org/es/production/docker-deployment/): un punto de entrada HTTP en loopback, un token privado y un volumen SQLite. Los ejemplos siguientes inspeccionan su entrada de catálogo `demo-flow` sin crear una sesión. Un servicio existente con otro catálogo puede utilizar uno de sus propios códigos de grafo.

## Coloca cada ajuste en el componente que lo lee

[`RuntimeConfig::fromEnvironment()`](https://github.com/exec-kernel/execkernel-api/blob/8dda949b3cb0cc5c3df2756d55fe3f3d7d343b4c/src/Infrastructure/Deployment/RuntimeConfig.php) lee cuatro valores dentro del contenedor de la API. Compose proporciona las rutas fijas de base de datos y catálogo y traslada sus ajustes del host a ese entorno:

| Ajuste | Dónde se aplica | Consecuencia operativa |
| --- | --- | --- |
| `EXECKERNEL_SQLITE_PATH` | Runtime PHP; `/var/lib/execkernel/sessions.sqlite` en el Compose suministrado. | Mantén su directorio padre en almacenamiento persistente y escribible. |
| `EXECKERNEL_GRAPH_DIR` | Runtime PHP; `/app/resources/graphs` en el Compose suministrado. | Este directorio es el catálogo de confianza disponible para las peticiones. |
| `EXECKERNEL_SESSION_TTL_SECONDS` | Almacén de sesiones PHP; entero positivo, `86400` por defecto. | Una ejecución puede caducar según las marcas de actividad guardadas. |
| `EXECKERNEL_CUSTOM_RULE_MAX_MS`, `EXECKERNEL_RULE_MAX_MS`, `EXECKERNEL_NAVIGATION_MAX_MS`, `EXECKERNEL_OPERATION_MAX_MS` | Milisegundos positivos y finitos opcionales; sin valor o vacío desactiva ese umbral. | Se aplican al presupuesto del motor al arrancar; son umbrales de aceptación, no timeouts del sandbox o HTTP. |
| `EXECKERNEL_API_TOKEN_FILE` | PHP lee `/run/secrets/api_token`; el ajuste de Compose selecciona el archivo del host que se monta ahí. | El usuario del runtime debe poder leer un token válido. |
| `EXECKERNEL_BIND`, `EXECKERNEL_PORT` | Publicación del puerto del host en Compose. | Cambian la exposición del acceso HTTP, no una ruta PHP. |
| `EXECKERNEL_API_IMAGE`, `EXECKERNEL_WEB_IMAGE` | Selección de imágenes de Compose. | Fija los artefactos que se van a ejecutar. |

Las dos primeras rutas están fijadas explícitamente en el Compose suministrado. Exportar una variable del mismo nombre en el host no las sustituye: utiliza un archivo adicional de Compose revisado si necesitas otras rutas. La duración de las sesiones y la ruta del archivo de token del host se interpolan desde el archivo de entorno de Compose.

El token del despliegue debe contener entre 32 y 256 caracteres de `A–Z`, `a–z`, `0–9`, `_` o `-`, tras eliminar el espacio en blanco de sus extremos. La guía de despliegue genera 32 bytes aleatorios codificados como 64 caracteres hexadecimales. Hay una credencial de servicio; no asigna roles de usuario, tenants ni permisos de negocio. Tu backend debe decidir qué persona puede acceder a cada sesión antes de reenviar la operación.

Mantén el token fuera del código del navegador, de las URL de las peticiones y de los registros. Un identificador de sesión selecciona una ejecución y no sustituye la credencial Bearer. Al rotar el token, prepara un nuevo archivo privado en el host, actualiza `EXECKERNEL_API_TOKEN_FILE` en el archivo de entorno del despliegue y recrea los servicios para montar el nuevo secreto y ejecutar la validación del arranque:

```bash
ekcompose up -d --no-build --pull never --force-recreate --wait
```

Aquí `ekcompose` es el comando de Compose específico del proyecto definido en [Despliegue con Docker](https://docs.execkernel.org/es/production/docker-deployment/). Actualiza la credencial del backend y el archivo privado de cabecera de curl del ensayo como parte de la misma rotación. El despliegue acepta un único token configurado, por lo que debes coordinar el cambio teniendo en cuenta ese alcance.

## Controla qué grafos pueden solicitarse

El [catálogo](https://github.com/exec-kernel/execkernel-api/blob/8dda949b3cb0cc5c3df2756d55fe3f3d7d343b4c/src/Infrastructure/Graph/GraphCatalogLoader.php) es un directorio de definiciones JSON de grafos proporcionadas por quien opera el servicio. Carga los archivos `*.json` situados directamente en el directorio configurado. Una petición envía un código de grafo o un identificador numérico; no puede seleccionar una ruta del sistema de archivos ni subir un grafo sustituto. Cada entrada necesita un `graph_code` único y un `graph_id` entero positivo y único. Deben ser archivos JSON regulares; el cargador rechaza enlaces simbólicos, identidades duplicadas, definiciones inválidas y un catálogo vacío.

Para utilizar un directorio de catálogo revisado con el ensayo existente, añade el archivo de montaje de sólo lectura del repositorio. Sustituye la ruta siguiente por el directorio real que contiene tus archivos JSON:

```bash
export EXECKERNEL_GRAPH_HOST_DIR=/absolute/path/to/trusted-graphs

docker compose --env-file "$OPS_DIR/deployment.env" \
  -p execkernel-production-check \
  -f compose.yaml -f deploy/compose.graphs.yaml \
  up -d --no-build --pull never --wait
```

Mantén los mismos dos archivos de Compose en las operaciones posteriores sobre ese despliegue. El usuario del runtime necesita permiso de lectura en el directorio y sus archivos. Valida un catálogo cambiado en una instancia separada antes de sustituirlo: una entrada incorrecta puede hacer fallar el arranque o `/healthz`, aunque la petición fuese a seleccionar otro grafo.

Las sesiones guardadas siguen necesitando definiciones compatibles. Se retoma aquí la distinción de [Identidad y versionado de grafos](https://docs.execkernel.org/es/state/graph-identity-versioning/): una identidad de grafo relaciona la ejecución guardada con una definición, y cambiar su significado puede dejar inutilizable la posición guardada. Conserva las definiciones utilizadas por sesiones activas o realiza una migración explícita y verificada.

## Distingue las operaciones públicas de los recursos internos

En el despliegue suministrado, `GET /healthz` es accesible sin el token del servicio. Las operaciones de la API bajo `/execkernel/` requieren exactamente una cabecera `Authorization: Bearer …` con el token configurado. Si falta, tiene un formato incorrecto o no coincide, la respuesta es HTTP `401`, código `EK-API-003` y cabecera `WWW-Authenticate: Bearer realm="ExecKernel"`.

`/internal/metrics` no está disponible a través de este despliegue. Nginx no reenvía `/internal/` y [`DeploymentAccessMiddleware`](https://github.com/exec-kernel/execkernel-api/blob/8dda949b3cb0cc5c3df2756d55fe3f3d7d343b4c/src/Http/Middleware/DeploymentAccessMiddleware.php) también devuelve `404` para ese prefijo, incluso con un token válido. Enviar el token del despliegue no habilita un endpoint de métricas internas.

El bootstrap reutilizable `createApp()` establece otro límite de integración. Las métricas HTTP están desactivadas por defecto: si omites `metricsRegistry` o pasas `null`, la aplicación no instala el middleware de métricas ni registra `GET /internal/metrics`. Para habilitar ambos explícitamente, inyecta una instancia de `EndpointMetricsRegistry`. El bootstrap mediante array de dependencias `src/Http/app.php` admite la entrada equivalente `metrics_registry`.

La activación registra una ruta llamada `execkernel.internal.metrics`, pero no instala la autenticación del despliegue ni una comprobación de credencial de métricas. Restringe su acceso de red y protege la ruta antes de atender peticiones fuera de un entorno local de confianza. Las métricas revelan volúmenes de peticiones, errores y patrones de latencia, aunque sus etiquetas no contienen identificadores de sesión originales. Utiliza tu capa de acceso existente o una credencial independiente del recolector mediante TLS o una red privada de confianza.

Como ejemplo concreto de protección de ruta, descarga [protected-internal-metrics.php](https://docs.execkernel.org/examples/production/protected-internal-metrics.php). Devuelve una factoría que habilita las métricas e instala una comprobación Bearer en la propia ruta identificada por su nombre. Proporciona un secreto aleatorio independiente desde tu configuración o gestor de secretos, no un valor fijo en el código. Después de cargar el autoloader de Composer y el bootstrap de la API, utiliza tu motor, cargador y almacén existentes:

```php
$makeApp = require 'protected-internal-metrics.php';
$app = $makeApp($engine, $loader, $sessionStore, $metricsToken);
// Install your application's normal access controls before serving requests.
```

Este ejemplo protege solo la ruta de métricas: no autentica el resto de la API ni introduce un ajuste de la API o un sistema de autorización. El despliegue Docker suministrado deja las métricas desactivadas y bloquea esa ruta incluso si se proporciona el token del servicio. [Métricas y monitorización operativa](https://docs.execkernel.org/es/production/metrics-monitoring/) explica la duración del registro y por qué no es un recolector compartido entre peticiones FPM.

## Elige el límite de peticiones según cómo se aloja la API

![En el despliegue suministrado, Nginx limita por la IP que se conecta antes de que PHP valide el token del servicio. Una aplicación propia puede conservar un objeto limitador por sesión, cuyos contadores desaparecen al sustituir ese objeto. Son alcances separados.](../../assets/production/cards-08/api-boundaries-es.svg)

El runtime suministrado desactiva expresamente el limitador de sesiones de la aplicación. Su control operativo de ingreso es la [configuración de Nginx](https://github.com/exec-kernel/execkernel-api/blob/8dda949b3cb0cc5c3df2756d55fe3f3d7d343b4c/deploy/nginx/nginx.conf):

```nginx
limit_req_zone $binary_remote_addr zone=execkernel_ip:10m rate=10r/s;

location ^~ /execkernel/ {
    limit_req zone=execkernel_ip burst=40 nodelay;
    limit_req_status 429;
    # The complete repository configuration forwards this location to PHP-FPM.
}
```

La zona se comparte dentro de esa instancia de Nginx y utiliza la dirección IP que se conecta. `10r/s` establece el ritmo sostenido de admisión; `burst=40 nodelay` permite una ráfaga excedente acotada sin retrasar esas peticiones admitidas. No es una cuota fija de diez peticiones por cada segundo del reloj. Todas las operaciones bajo `/execkernel/` comparten el contador de esa IP, incluidas inspecciones, inicios, elecciones y peticiones cuya autenticación fallaría después.

Detrás de otro proxy inverso, la IP que se conecta puede ser la dirección del propio proxy. Configura en el ingreso el tratamiento de direcciones de cliente de confianza si necesitas otra clave; el archivo suministrado no utiliza cabeceras reenviadas arbitrarias como identidad del cliente. Varias instancias independientes de Nginx no comparten esta zona.

| Control | Clave y cobertura | Dónde se conservan sus contadores |
| --- | --- | --- |
| Ingreso Nginx suministrado | IP que se conecta; todas las peticiones bajo `/execkernel/`. | Zona compartida de esa instancia de Nginx. |
| `ExecKernelRateLimitMiddleware` | `session_id` sin espacios en los extremos; `next` y `resume` por defecto. | Memoria PHP de un objeto de middleware que se conserva entre llamadas. |
| Autorización de negocio de la aplicación | Usuario y ejecución identificados por tu aplicación. | Tu aplicación; el token del servicio no la implementa. |

Para un alojamiento propio que conserva los objetos de la aplicación entre llamadas, `createApp()` acepta `rateLimitRequests` y `rateLimitWindowSeconds`; los valores por defecto son 30 peticiones en una ventana de 60 segundos. `rateLimitTargetEndpoints` o `shouldApplyRateLimit` permiten seleccionar otra cobertura. El middleware necesita un objeto JSON válido con un `session_id` de tipo string no vacío para seleccionar un contador. Las peticiones sin una identidad de sesión utilizable siguen la validación normal.

Estos parámetros no convierten la memoria PHP en un contador de todo el despliegue. La atención habitual de peticiones mediante FPM construye una aplicación nueva en cada petición; reutilizar un proceso worker no conserva los contadores de ese objeto. Reiniciar o sustituir un objeto conservado entre llamadas también los reinicia. Por eso `deploy/runtime.php` pasa un callback que desactiva este middleware y utiliza Nginx para limitar el ingreso.

El [ejemplo de alcance del middleware](https://docs.execkernel.org/examples/production/api-middleware-scope.php) aísla esa diferencia. Establece un límite de una petición, envía dos veces la misma identidad sintética de sesión a través de un objeto y después una vez a través de un objeto nuevo. Su manejador posterior sólo devuelve `200`; no ejecuta un grafo ni comprueba un token. El resultado es:

```json
{"same_object":[200,429],"new_object":200}
```

La segunda llamada al primer objeto recibe `429`; el objeto sustituto comienza sin llamadas registradas. Para ejecutar el ejemplo completo con las dependencias Composer del proyecto de la API disponibles, guárdalo en la raíz del proyecto y ejecuta `php api-middleware-scope.php`. Demuestra la duración del objeto, no un limitador distribuido.

## Reconoce las peticiones admitidas, denegadas y limitadas

El ensayo de despliegue conserva `OPS_DIR`, `EXECKERNEL_BASE_URL` y un archivo privado `auth.header`. Con esos valores, inspecciona la entrada conocida del catálogo:

```bash
curl --include --silent --show-error \
  "$EXECKERNEL_BASE_URL/execkernel/graph/inspect" \
  --header "@$OPS_DIR/auth.header" \
  --header 'Content-Type: application/json' \
  --data '{"flow":"demo-flow"}'
```

HTTP `200` y una descripción del grafo con los nodos `1` y `2` y la arista `10` indican que el ingreso admitió la petición, el token fue aceptado y la API cargó el grafo solicitado. Éste es un extracto:

```json
{
  "nodes": [{"id":1,"isTerminal":false},{"id":2,"isTerminal":true}],
  "edges": [{"id":10,"fromNode":1,"toNode":2}]
}
```

Repite la misma petición sin la cabecera de autorización:

```bash
curl --include --silent --show-error \
  "$EXECKERNEL_BASE_URL/execkernel/graph/inspect" \
  --header 'Content-Type: application/json' \
  --data '{"flow":"demo-flow"}'
```

El middleware de acceso del despliegue devuelve HTTP `401`. Su cuerpo JSON tiene esta forma; se muestra el mensaje de diagnóstico tal como lo devuelve el servicio:

```json
{
  "error": {
    "code": "EK-API-003",
    "message": "Unauthorized.",
    "details": {"http":401,"trace_id":"<request-trace>"}
  }
}
```

Para observar la limitación de ingreso, ejecuta la [prueba de peticiones acotada](https://docs.execkernel.org/examples/production/api-rate-probe.py) **sólo contra el ensayo separado**. Acepta una dirección de loopback literal, envía 80 inspecciones de grafo con un máximo de 16 workers concurrentes y no crea sesiones:

```bash
curl --fail --location --silent --show-error \
  https://docs.execkernel.org/examples/production/api-rate-probe.py \
  --output "$OPS_DIR/api-rate-probe.py"

python3 "$OPS_DIR/api-rate-probe.py" \
  --base-url "$EXECKERNEL_BASE_URL" \
  --token-file "$OPS_DIR/api-token"
```

El programa muestra los recuentos de HTTP `200` y `429` y una respuesta limitada. Los recuentos dependen del tiempo de ejecución; la comprobación consiste en observar tanto admisión como limitación. La respuesta de Nginx es:

```json
{
  "error": {
    "code": "EK-RATE-429",
    "message": "Ingress rate limit exceeded.",
    "details": {"http":429,"trace_id":"<request-trace>"}
  }
}
```

Ese rechazo se produce antes de PHP. En cambio, el middleware reutilizable de sesiones utiliza el mismo código de error con `"Rate limit exceeded for session."` y añade `session_id`, `window_seconds` y `max_requests` a `details`. Utiliza conjuntamente la estructura del despliegue y los detalles de la respuesta para identificar la capa responsable; el código de error por sí solo no las distingue.

Las respuestas correctas de la API y estas respuestas de error incluyen `X-Trace-Id`; consérvalo al comunicar el fallo de una petición concreta. Las cabeceras de seguridad suministradas por Nginx incluyen además `Cache-Control: no-store` y `X-Content-Type-Options: nosniff`. Estos controles de respuesta no sustituyen la comprobación del token.

Ninguna de las dos implementaciones proporciona una cabecera `Retry-After`. Tu aplicación debe reducir el ritmo tras un `429`, tratar por separado los fallos de credencial y evitar repetir automáticamente peticiones que cambian estado cuando su resultado sea desconocido. La [guía de errores del cliente](https://docs.execkernel.org/es/integration/client-errors-transport-diagnostics/) explica esa decisión de recuperación: utiliza el identificador de sesión conservado para leer el estado confirmado antes de elegir otra escritura.

## Separa el tamaño y la validación JSON del control de frecuencia

`client_max_body_size 128k` de Nginx rechaza cuerpos demasiado grandes con HTTP `413` y `EK-INPUT-400`. El límite se aplica antes de que el controlador PHP analice el JSON. La imagen PHP también establece `post_max_size=128K`; ninguno de los dos ajustes es una opción de entorno de `RuntimeConfig`.

Cuando una petición llega a la API, `JsonRequest` exige un objeto JSON y rechaza campos de objeto duplicados, valores numéricos fuera del rango admitido y JSON mal formado. El contexto de sesión es un objeto plano con claves de texto y valores escalares, como se desarrolla en [Integración mediante la API HTTP](https://docs.execkernel.org/es/integration/http-api/): envía los hechos que necesita el grafo en lugar de registros anidados de la aplicación. Los fallos de validación de entrada reciben HTTP `400`.

Cambiar un límite de tamaño requiere revisar la configuración de Nginx/PHP; cambiar la forma del JSON o del contexto no es un ajuste del despliegue. Mantén estas decisiones separadas de la frecuencia de peticiones para que aumentar el tráfico permitido no oculte una entrada inválida.
