---
title: "Endpoints y payloads de la API HTTP"
description: "Consulta las seis operaciones de sesión y grafo de la API independiente, campos JSON, respuestas, errores, autenticación y exposición real de métricas y salud."
---

La API HTTP independiente de ExecKernel carga grafos mediante su cargador configurado y gestiona sesiones mediante su almacén de API. Tu aplicación envía JSON, conserva el ID de sesión recibido y lee el estado y el payload de presentación de cada respuesta. Esta referencia describe la aplicación Slim y el comportamiento adicional de su despliegue suministrado.

El paquete core también incluye middleware HTTP y de replay con contratos distintos. Se documentan en [Contratos del middleware HTTP y de replay del core](https://docs.execkernel.org/es/reference/core-http-replay-middleware/). Sus rutas no se registran en esta API.

## Índice de rutas

Las seis rutas del motor devuelven HTTP **200** cuando la operación tiene éxito, incluidas creación y eliminación.

| Método y ruta | Entrada consumida | Cuerpo correcto antes de añadir la traza |
| --- | --- | --- |
| `POST /execkernel/session/start` | JSON `flow`; `lang` y `context` opcionales. | `{session_id, state, payload}` |
| `POST /execkernel/session/next` | JSON `session_id`, `edge_id`; `context` opcional. | `{session_id, state, payload}` |
| `POST /execkernel/session/resume` | JSON `session_id`; `lang` opcional. | `{session_id, state, payload}` |
| `DELETE /execkernel/session/{session_id}` | ID de sesión en la ruta. | `{deleted, session_id}` |
| `POST /execkernel/graph/inspect` | JSON `flow`. | `{nodes, edges, labels}` |
| `GET /execkernel/sessions/{session_id}/status` | ID de sesión en la ruta. | `{session_id, current_node, node_status?}` |

El registro de rutas solo añade `GET /internal/metrics` si se proporciona explícitamente un registro de métricas HTTP. El despliegue suministrado añade `GET /healthz` y bloquea el acceso externo a métricas. Su disponibilidad concreta se describe más abajo.

Esta aplicación no tiene rutas de carga de grafos, replay ni `session/navigate`. El campo del cuerpo es `flow`, no `flow_id` ni `graph_code`. Los controladores ignoran campos desconocidos; incluirlos no activa otra operación.

## Acceso, cabeceras y validación JSON

| Cabecera | Contrato |
| --- | --- |
| `Authorization: Bearer <token>` | El despliegue suministrado la requiere para operaciones de API. Admite exactamente un valor Authorization y lo compara con el token configurado. |
| `Content-Type: application/json` | Envía cuerpos JSON a las cuatro operaciones POST. Los controladores decodifican el cuerpo original como JSON. |
| `X-Trace-Id` | Reutiliza un único valor válido; en otro caso genera uno. Admite 1–128 caracteres entre letras, dígitos, guion bajo, punto, dos puntos y guion. |
| `X-Session-Id` | No sustituye el ID obligatorio del JSON o de la ruta. |
| `X-Correlation-Id` | Esta aplicación no la convierte en `X-Trace-Id`. |
| `If-Match` | Ningún contrato de precondición HTTP la consume aquí. |

`createApp()` registra rutas y middleware, pero no añade autenticación bearer. `deploy/runtime.php` añade `DeploymentAccessMiddleware`; si montas la aplicación de otra forma, tu host debe proporcionar su política de acceso. El token del despliegue autoriza acceso al servicio; tu aplicación se encarga de relacionar usuarios y sesiones autorizadas.

Cada cuerpo POST debe contener un objeto JSON; un cuerpo de petición vacío es inválido. Entrada vacía, JSON mal formado, raíz escalar/lista, claves duplicadas y rangos numéricos no admitidos producen HTTP 400 / `EK-INPUT-400`. La comprobación ocurre antes de que PHP pueda descartar campos duplicados o aproximar un entero fuera de rango.

### Contexto admitido por start y next

`context` es opcional. Si se proporciona, debe ser un objeto JSON con valores escalares: strings, booleanos, enteros o floats finitos. Las claves deben seguir siendo strings tras la decodificación de PHP y no pueden estar formadas solo por dígitos; por ejemplo, `"123"` y `"0123"` no son válidas. `{}` vacío es válido. Se rechazan `null` en la raíz, `[]`, objetos anidados, listas y valores null.

Los builders de los SDK y sus tipos JSON pueden representar más valores que esta API. No amplían el contrato del endpoint. También se aplica la validación del core, como claves prohibidas o límites de tamaño; consulta [Configuración, valores por defecto y límites](https://docs.execkernel.org/es/reference/configuration-defaults-limits/).

## Iniciar una sesión

| Campo | Tipo y valor por defecto | Comportamiento |
| --- | --- | --- |
| `flow` | String no vacío o entero JSON positivo, obligatorio. | Selecciona código de grafo o ID numérico. Recorta espacios de strings. |
| `lang` | String opcional no vacío; recorta espacios. | Si falta, utiliza el idioma por defecto del grafo. Null explícito es inválido. |
| `context` | Objeto opcional con valores escalares. | Proporciona el contexto inicial; omitirlo implica contexto vacío. |

El servidor genera un ID de sesión hexadecimal de 32 caracteres. La petición no permite elegir el ID, el estado, el timestamp ni una revisión esperada. El grafo permanece en el catálogo configurado del servidor; start no lo carga desde la petición.

Los ejemplos retoman la entrada de catálogo **learning-path** de [Integración con la API HTTP](https://docs.execkernel.org/es/integration/http-api/). Su código es `learning-path` y su ID numérico, `7006`. El nodo `10` ofrece una guía mediante la arista `101` hacia el terminal `20` y práctica mediante `102` hacia el terminal `30`; la práctica requiere `practiceEnabled: true`. La [definición del catálogo](https://docs.execkernel.org/examples/integration/http-learning-path.json) proporciona esos IDs y etiquetas.

```json
{
  "flow": "learning-path",
  "lang": "en",
  "context": {"practiceEnabled": true}
}
```

Envía este cuerpo a `POST /execkernel/session/start`. La respuesta sitúa la sesión en el nodo `10` y proporciona un payload de nodo con ambas opciones. `{"flow":7006}` selecciona el mismo grafo del catálogo.

## Elegir la siguiente arista

| Campo | Tipo | Comportamiento |
| --- | --- | --- |
| `session_id` | String obligatorio no vacío; recorta espacios. | Carga la sesión guardada en el servidor. |
| `edge_id` | Entero JSON obligatorio. | Selecciona una arista saliente; un string o un valor de coma flotante es inválido. |
| `context` | Objeto opcional con valores escalares. | Actualiza el contexto de ejecución guardado para la evaluación. |

Para la sesión devuelta por start:

```json
{
  "session_id": "596045e185e00524a6579e139d1e2ae6",
  "edge_id": 101
}
```

Envía el cuerpo a `POST /execkernel/session/next`, sustituyendo el ID del ejemplo por el recibido por tu aplicación. Al elegir esa arista, la sesión avanza al nodo `20` con la guía seleccionada. La API valida la transición contra su sesión guardada, confirma el estado resultante y después publica los eventos diferidos de éxito.

Este endpoint no consume `lang`. Next utiliza el idioma guardado al iniciar la sesión. Enviar `timestamp`, `state` o `expected_revision` tampoco sustituye datos del servidor ni establece una precondición.

### Respuesta compartida de sesión

Start, next y resume devuelven estos campos exteriores:

| Campo | Tipo y función |
| --- | --- |
| `session_id` | String que identifica la sesión. |
| `state` | Representación del estado del core: identidad del grafo, posición actual, contexto, historial y timestamps. |
| `payload` | Datos de presentación de nodo o terminal; el discriminador es `payload.type`. |
| `trace_id` | Identificador que también se devuelve en la cabecera `X-Trace-Id`. |

Esta respuesta completa de next corresponde a la selección de la guía anterior. Los IDs y timestamps son valores de ejemplo, no valores que debas esperar en cada llamada:

```json
{
  "session_id": "596045e185e00524a6579e139d1e2ae6",
  "state": {
    "graph_code": "learning-path",
    "flow_id": 7006,
    "current_node": 20,
    "context": {"practiceEnabled": true},
    "history": {
      "edges": [101],
      "nodes": [10, 20],
      "overflow_policy": "preserve"
    },
    "created_at": 1796410364,
    "updated_at": 1796410364,
    "last_transition_at": 1796410364,
    "graph_version": null,
    "dsl_version": null
  },
  "payload": {
    "type": "terminal",
    "node_id": 20,
    "title": "Guide selected",
    "subtitle": null,
    "description": null,
    "extras": {"mode": "guide"},
    "outputs": [
      {
        "type": "content",
        "url": null,
        "label": null,
        "open_behavior": null,
        "lang": "en",
        "content": "Read the guide at your own pace."
      },
      {
        "type": "url",
        "url": "https://example.org/learning/guide",
        "label": "Open the guide",
        "open_behavior": null,
        "lang": "en",
        "content": null
      }
    ]
  },
  "trace_id": "82e31525d77550732d7588a463f79ea5"
}
```

`state.current_node` y `payload.node_id` identifican la misma posición; la información terminal está en el payload, sin añadir un campo exterior `is_terminal`. Un contexto PHP vacío puede aparecer como `[]` en la respuesta aunque el contexto de entrada deba ser un objeto JSON. La respuesta no tiene indicador `persisted`. [Estado de sesión y contratos de serialización](https://docs.execkernel.org/es/reference/session-state-serialization/) documenta el estado; [Payloads de nodo y terminal](https://docs.execkernel.org/es/reference/node-terminal-payloads/), la presentación.

Los intercambios completos de las seis operaciones y del error de sesión ausente están disponibles en [inglés](https://docs.execkernel.org/examples/reference/http-api-exchanges-en.json) y [español](https://docs.execkernel.org/examples/reference/http-api-exchanges-es.json).

## Recuperar una sesión

`POST /execkernel/session/resume` acepta `session_id: string` obligatorio y `lang: string` opcional. Recorta espacios y exige que ambos sean no vacíos cuando se proporcionan; un idioma null es inválido.

```json
{"session_id":"596045e185e00524a6579e139d1e2ae6"}
```

Resume carga el snapshot del servidor y regenera el payload en su posición actual. Devuelve el envelope compartido sin añadir una transición ni guardar otro estado. Si omites el idioma, utiliza el del snapshot y recurre al idioma por defecto del grafo cuando el guardado está vacío.

Un idioma explícito cambia únicamente esa respuesta. Recuperar en español puede devolver presentación en español mientras un next posterior sigue utilizando el idioma de inicio. Resume no consume actualizaciones de contexto ni un snapshot subido. Una sesión ausente o caducada produce HTTP 404 / `EK-SESSION-001` con mensaje `Session not found.`

## Borrar y consultar el estado

`DELETE /execkernel/session/{session_id}` utiliza el ID de la ruta y no necesita cuerpo. Una respuesta correcta es:

```json
{
  "deleted": true,
  "session_id": "596045e185e00524a6579e139d1e2ae6",
  "trace_id": "28b4bd3864608bd4258d26fcc696f311"
}
```

El borrado es idempotente: una sesión ausente también puede devolver `deleted: true`. La respuesta no prueba que existiera antes del borrado. Una consulta posterior de resume/status debe contemplar el error de sesión ausente.

`GET /execkernel/sessions/{session_id}/status` también utiliza el ID de la ruta y no necesita cuerpo:

```json
{
  "session_id": "596045e185e00524a6579e139d1e2ae6",
  "current_node": 20,
  "node_status": "terminal",
  "trace_id": "3e18477b1a626c67ceaeab2669a0919d"
}
```

El servicio resuelve el grafo de la sesión e incluye `node_status` como `active` o `terminal` cuando encuentra el nodo. No incluye contexto, historial, payload de presentación ni cola de logs. Utiliza resume cuando tu aplicación necesite la pantalla actual.

## Inspeccionar un grafo

`POST /execkernel/graph/inspect` consume sólo `flow`, con las mismas reglas de string/entero positivo que start:

```json
{"flow":"learning-path"}
```

Devuelve una proyección estructural sin crear sesión:

| Campo de respuesta | Forma de cada registro |
| --- | --- |
| `nodes` | `{id: integer, isTerminal: boolean}` |
| `edges` | `{id: integer, fromNode: integer, toNode: integer}` |
| `labels` | `{edgeId: integer, lang: string, text: string, description: string\|null, extras: object\|array\|null}` |
| `trace_id` | String de traza de respuesta. |

En el ejemplo, los nodos son `10`, `20` y `30`; `101` conecta `10 → 20` y `102` conecta `10 → 30`. Las etiquetas incluyen ambos idiomas del grafo. Inspect no evalúa opciones para un contexto concreto ni devuelve metadatos de nodo, condiciones u outputs terminales. Los intercambios descargables contienen la proyección completa.

## Persistencia y concurrencia

El servicio utiliza el snapshot cargado del servidor como estado esperado para la transición. Un almacén `ConditionalSessionStoreInterface` realiza creación si no existe o guardado si no ha cambiado y devuelve una generación interna nueva de escritura. Un conflicto produce HTTP 409 / `EK-STATE-007`.

Esa generación no es un campo HTTP. Estas rutas no tienen entrada ETag/If-Match ni de revisión esperada. Un almacén externo antiguo recibe comprobaciones de lectura anteriores y posteriores, que confirman contenido observable sin proporcionar una comparación y escritura atómicas.

`createApp()` utiliza `NullSessionStore` si no recibe almacén. En ese modo expresamente sin persistencia, start puede devolver un resultado calculado, pero resume/next posteriores no pueden recuperarlo. El despliegue suministrado utiliza su almacén persistente configurado. Un 200 de start no identifica por sí solo el almacén que ha montado el host.

## Envelope de error y estados

Los errores de aplicación utilizan:

```json
{
  "error": {
    "code": "EK-SESSION-001",
    "message": "Session not found.",
    "details": {
      "http": 404,
      "trace_id": "reference-error"
    }
  }
}
```

La cabecera de respuesta contiene el mismo ID de traza. Los errores lo sitúan en `error.details`, sin añadir el `trace_id` exterior del cuerpo correcto. Las excepciones ordinarias mapeadas por `ExceptionMiddleware` no exponen el contexto completo, la severidad ni el hint de la excepción del dominio. El limitador de aplicación puede añadir `session_id`, `window_seconds` y `max_requests` a `error.details`; el envelope del límite de Nginx sólo contiene `http` y `trace_id` en ese objeto.

| Condición | HTTP | Código de API |
| --- | --- | --- |
| JSON o campos de petición inválidos | 400 | `EK-INPUT-400`; `EK-API-001` para petición mal formada del dominio |
| Clave de contexto inválida, límite de contexto o idioma desconocido | 400 | `EK-SEC-CTX-001`, `EK-PERF-003`, `EK-META-003` |
| Ruta desconocida | 404 | `EK-HTTP-404` |
| Grafo desconocido o nodo destino ausente | 404 | `EK-API-004`, `EK-SELECT-002` |
| Sesión ausente (incluidas las caducadas que el almacén ya no devuelve) | 404 | `EK-SESSION-001` |
| Caducidad de sesión detectada por el motor | 410 | `EK-TIME-002` |
| Arista o selección inválida | 400 | `EK-SEC-NAV-001`, `EK-SELECT-001` |
| Arista bloqueada, rechazo de regla o política de seguridad | 403 | `EK-SEC-NAV-002`, `EK-RULE-003`, `EK-SEC-CON-001`, `EK-SEC-POL-001/002/004` |
| Arista reutilizada o ciclo | 409 | `EK-SEC-CYC-001`, `EK-CYCLE-001/002/003` |
| Transición terminal, conflicto de persistencia o concurrencia, integridad o límite de historial | 409 | `EK-STATE-004/007`, `EK-RACE-001`, `EK-LOCK-001`, `EK-SEC-SES-001`, `EK-PERF-004` |
| Límite de transiciones del motor | 429 | `EK-SEC-POL-003` |
| Rechazo de bearer del despliegue | 401 | `EK-API-003` |
| Límite de peticiones | 429 | `EK-RATE-429` |
| Método no permitido | 405 | `EK-HTTP-405` |
| Fallo interno del motor/adaptador | 500 | `EK-ENGINE-500` |

El Nginx suministrado añade sus errores JSON: cuerpo excesivo 413 / `EK-INPUT-400`, límite de ingreso 429 / `EK-RATE-429` y backend no disponible 503 / `EK-ENGINE-500`. El fallo de arranque del despliegue también devuelve 503. Estas respuestas pueden producirse antes de ejecutar un controlador. [Configuración, acceso y límites de la API](https://docs.execkernel.org/es/production/api-config-access-rate-limits/) detalla los límites; [Códigos de error y excepciones](https://docs.execkernel.org/es/reference/error-codes-exceptions/), la interpretación de los SDK.

## Métricas internas y salud del despliegue

| Superficie | Contrato efectivo |
| --- | --- |
| `createApp()` / registro de rutas | Desactivado por defecto (sin ruta ni recogida). Inyectar un registro explícitamente añade `GET /internal/metrics`, llamada `execkernel.internal.metrics`; el integrador debe protegerla. |
| Middleware de acceso del despliegue | Rechaza `/internal/*` con HTTP 404 de aplicación antes de evaluar bearer. |
| Configuración Nginx suministrada | No reenvía `/internal/metrics` a PHP; devuelve el 404 propio de Nginx, fuera del envelope JSON de la aplicación. |
| `deploy/runtime.php` | Añade `GET /healthz`, exento de autenticación bearer. |

Métricas devuelve `counts`, `latency_totals`, `latency_counts` y `error_counts`, además de la traza normal. Los tres primeros mapas utilizan claves como `POST /execkernel/session/next 200`; los errores utilizan método y endpoint sin estado. Los contadores son enteros y los totales de latencia se expresan en segundos. Los mapas PHP vacíos pueden serializarse como `[]`. La respuesta refleja medidas registradas antes de que termine su propio handler.

La respuesta de métricas incluye `Cache-Control: no-store`. El registro y el limitador de aplicación viven en sus objetos PHP. El limitador por defecto se aplica a next/resume con 30 peticiones por 60 segundos y sesión; el despliegue FPM suministrado lo desactiva y limita en el ingreso. Las métricas de una aplicación FPM de vida corta no forman un colector entre peticiones. El runtime suministrado no inyecta un registro y el acceso del despliegue bloquea independientemente la ruta interna. Consulta el [ejemplo de activación protegida](https://docs.execkernel.org/es/production/api-config-access-rate-limits/).

Salud devuelve `{"status":"ok","trace_id":"…"}` cuando pasan sus comprobaciones. Un fallo de validación del catálogo devuelve 503 con `status: "unavailable"`; un fallo de arranque devuelve el envelope de servicio no disponible. Salud describe la disponibilidad del servicio, no si una sesión guardada concreta puede recuperarse. [Backup, recuperación y salud de SQLite](https://docs.execkernel.org/es/production/sqlite-backup-recovery-health/) explica esa diferencia operativa.
