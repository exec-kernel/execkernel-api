---
title: "API HTTP independiente"
description: "Consulta las seis operaciones de sesión y grafo de la API independiente, sus campos JSON, envoltorios de respuesta, errores, autenticación y exposición efectiva de métricas y salud."
---

El servicio Slim independiente expone seis operaciones de sesión y grafo. Este es el contrato para las aplicaciones que utilizan el despliegue de API suministrado. Para los adaptadores embebidos de Core, consulta [Middleware HTTP embebido](https://docs.execkernel.org/es/reference/core-http-replay-middleware/).

## ¿Qué interfaz HTTP?

| Capacidad | API HTTP independiente | Middleware HTTP embebido |
|---|---|---|
| Host | Servicio Slim independiente | Adaptador PHP de Core montado por tu aplicación |
| Almacén de sesiones | Instantánea y almacén de la API | SessionState y almacén de Core |
| Identidad e instante de inicio | ID de sesión e instante generados por el servidor | `session_id` y `timestamp` opcionales proporcionados por el cliente |
| Idioma en next | Idioma de inicio almacenado por la API | Idioma predeterminado del grafo o primer idioma permitido |
| Inspección de grafos y estado de sesión | Disponible | No disponible |
| Control de acceso | Token Bearer en el despliegue suministrado | El host debe configurar el acceso |
| Errores | `error.code`, `message`, `details` | `error.ek_code`, severidad, contexto y metadatos HTTP |

## Índice de rutas

Las seis rutas que utilizan el motor devuelven HTTP 200 cuando la operación tiene éxito.

| Método y ruta | Entrada utilizada | Cuerpo de éxito antes de añadir la traza |
| --- | --- | --- |
| `POST /execkernel/session/start` | JSON `flow`; `lang` y `context` opcionales. | `{session_id, state, payload}` |
| `POST /execkernel/session/next` | JSON `session_id`, `edge_id`; `context` opcional. | `{session_id, state, payload}` |
| `POST /execkernel/session/resume` | JSON `session_id`; `lang` opcional. | `{session_id, state, payload}` |
| `DELETE /execkernel/session/{session_id}` | ID de sesión en la ruta. | `{deleted, session_id}` |
| `POST /execkernel/graph/inspect` | JSON `flow`. | `{nodes, edges, labels}` |
| `GET /execkernel/sessions/{session_id}/status` | ID de sesión en la ruta. | `{session_id, current_node, node_status?}` |

`GET /internal/metrics` requiere activación explícita; el despliegue suministrado añade `GET /healthz` y bloquea el acceso a métricas.

No hay rutas de subida de grafos, replay ni `session/navigate` en esta aplicación. El campo del cuerpo es `flow`, no `flow_id` ni `graph_code`. Estos controladores ignoran los campos desconocidos del cuerpo; su presencia no habilita otra operación.

## Acceso, cabeceras y límites de JSON

| Cabecera | Contrato |
| --- | --- |
| `Authorization: Bearer <token>` | Obligatoria en el despliegue suministrado para las operaciones de API. Se acepta exactamente un valor Authorization y se compara con su token configurado. |
| `Content-Type: application/json` | Envía cuerpos JSON a las cuatro operaciones POST. Los controladores decodifican el cuerpo sin procesar como JSON. |
| `X-Trace-Id` | Se reutiliza un único valor válido; en otro caso, la aplicación genera uno. Los valores válidos contienen entre 1 y 128 caracteres de letras, dígitos, guion bajo, punto, dos puntos y guion. |
| `X-Session-Id` | No sustituye al ID de sesión obligatorio en JSON o en la ruta. |
| `X-Correlation-Id` | Esta aplicación no lo traduce a `X-Trace-Id`. |
| `If-Match` | Aquí no hay ningún contrato de precondición HTTP que la utilice. |

`createApp()` registra rutas y middleware, pero no añade autenticación Bearer. `deploy/runtime.php` añade `DeploymentAccessMiddleware`; tu propio host debe proporcionar su política de acceso necesaria al montar la aplicación de otro modo. El token del despliegue autoriza el acceso al servicio; la relación de pertenencia entre usuario y sesión sigue siendo responsabilidad de tu aplicación.

Cada cuerpo POST debe contener un objeto JSON; un cuerpo de petición vacío no es válido. Se rechazan entradas vacías, JSON mal formado, raíces escalares/de lista, claves de objeto duplicadas y rangos numéricos no admitidos con HTTP 400 / `EK-INPUT-400`. Esta comprobación ocurre antes de que PHP pueda descartar campos duplicados silenciosamente o aproximar un entero fuera de rango.

### Contexto admitido por start y next

El campo `context` es opcional. Cuando se proporciona, debe ser un objeto JSON con valores escalares: cadenas, booleanos, enteros o floats finitos. Las claves deben seguir siendo cadenas después de la decodificación PHP y se rechazan los nombres formados solo por dígitos; por ejemplo, tanto `"123"` como `"0123"` son inválidos. Un `{}` vacío es válido. Se rechazan `null` y `[]` en la raíz, los objetos anidados, las listas y los valores null.

Los builders del SDK y sus tipos JSON declarados pueden representar más valores de los que acepta esta API. No amplían el contrato del endpoint. Sigue aplicándose la validación adicional de Core, como claves de contexto prohibidas o límites de tamaño; consulta [Configuración, valores predeterminados y límites](https://docs.execkernel.org/es/reference/configuration-defaults-limits/).

## Respuesta de sesión

Start, next y resume devuelven estos campos exteriores:

| Campo | Tipo y finalidad |
| --- | --- |
| `session_id` | Cadena que identifica la sesión. |
| `state` | Representación de estado de Core: identidad de grafo, posición actual, contexto, historial e instantes. |
| `payload` | Datos de presentación de nodo o terminal; el discriminador es `payload.type`. |
| `trace_id` | Identificador devuelto también en la cabecera de respuesta `X-Trace-Id`. |

## Iniciar una sesión

| Campo | Tipo y valor predeterminado | Comportamiento |
| --- | --- | --- |
| `flow` | Cadena no vacía o entero JSON positivo obligatorio. | Selecciona un código de grafo o ID numérico. Se eliminan los espacios en los extremos de las cadenas. |
| `lang` | Cadena no vacía opcional; sin espacios en los extremos. | Utiliza el idioma predeterminado del grafo si se omite. Un null explícito no es válido. |
| `context` | Objeto opcional con valores escalares. | Proporciona el contexto inicial; omitirlo significa contexto vacío. |

El servidor genera un ID de sesión hexadecimal de 32 caracteres. No acepta mediante esta petición un ID de sesión, estado, instante ni revisión esperada elegidos por el cliente. El grafo permanece en el catálogo configurado del servidor; start no lo sube.

Los ejemplos utilizan el [catálogo learning-path](https://docs.execkernel.org/examples/production/http-learning-path.json) de [Métricas y analítica](https://docs.execkernel.org/es/production/metrics-and-analytics/): código `learning-path`, ID numérico 7006, raíz 10, arista de guía 101 → terminal 20, arista de práctica 102 → terminal 30 (requiere `practiceEnabled: true`).

```json
{
  "flow": "learning-path",
  "lang": "en",
  "context": {"practiceEnabled": true}
}
```

Resultado: nodo 10, ambas elecciones. `{"flow":7006}` selecciona el mismo grafo.

## Seleccionar la siguiente arista

| Campo | Tipo | Comportamiento |
| --- | --- | --- |
| `session_id` | Cadena no vacía obligatoria; sin espacios en los extremos. | Carga la sesión almacenada del servidor. |
| `edge_id` | Entero JSON obligatorio. | Selecciona una arista saliente; una cadena o un valor de coma flotante no son válidos. |
| `context` | Objeto opcional con valores escalares. | Actualiza el contexto de ejecución almacenado para la evaluación. |

Cuerpo de next (sustituye el ID de sesión de ejemplo por el ID devuelto):

```json
{
  "session_id": "596045e185e00524a6579e139d1e2ae6",
  "edge_id": 101
}
```

Resultado: terminal 20. La API valida frente al estado almacenado, confirma la escritura y después publica los eventos de éxito.

Este endpoint no utiliza `lang`. Next utiliza el idioma almacenado al iniciar la sesión. Del mismo modo, enviar `timestamp`, `state` o `expected_revision` no sustituye los datos del servidor ni establece una precondición.

### Ejemplo de respuesta de next

Extracto de respuesta para la selección de la guía (no el esquema completo del formato transmitido):

```json
{
  "session_id": "596045e185e00524a6579e139d1e2ae6",
  "trace_id": "82e31525d77550732d7588a463f79ea5",
  "state": {
    "current_node": 20,
    "context": {
      "practiceEnabled": true
    }
  },
  "payload": {
    "type": "terminal",
    "node_id": 20,
    "title": "Guide selected"
  }
}
```

`state.current_node` y `payload.node_id` identifican la misma posición; la información terminal está en el payload, no en un campo exterior `is_terminal` añadido. Un contexto PHP vacío puede aparecer como `[]` en una respuesta aunque el contexto entrante deba ser un objeto JSON. La respuesta no tiene indicador `persisted`. Su estado está documentado en [Estado y serialización de sesiones](https://docs.execkernel.org/es/reference/session-state-serialization/) y sus campos de presentación en [Payloads de nodo y terminal](https://docs.execkernel.org/es/reference/node-terminal-payloads/).

Los intercambios completos de petición/respuesta de las seis operaciones y el error de sesión ausente están disponibles en [inglés](https://docs.execkernel.org/examples/reference/http-api-exchanges-en.json) y [español](https://docs.execkernel.org/examples/reference/http-api-exchanges-es.json).

## Recuperar una sesión

`POST /execkernel/session/resume` admite `session_id: string` obligatorio y `lang: string` opcional. Se eliminan los espacios en los extremos de ambos y no deben estar vacíos cuando se proporcionan; el idioma null no es válido.

```json
{"session_id":"596045e185e00524a6579e139d1e2ae6"}
```

Resume carga la instantánea del servidor y regenera el payload en su posición actual. Devuelve el envoltorio compartido de sesión sin añadir una transición ni guardar un estado de sustitución. Si se omite el idioma, utiliza el idioma de la instantánea y recurre al predeterminado del grafo si ese idioma almacenado está vacío.

Un idioma explícito de resume solo afecta a la respuesta; next posterior utiliza el idioma de inicio. Resume ignora el estado subido y las actualizaciones de contexto. Sesión ausente: HTTP 404 / `EK-SESSION-001`. Caducidad explícita del motor: 410 / `EK-TIME-002`.

## Eliminar y consultar el estado

`DELETE /execkernel/session/{session_id}` utiliza el ID de la ruta y no necesita cuerpo. Una respuesta correcta es:

```json
{
  "deleted": true,
  "session_id": "596045e185e00524a6579e139d1e2ae6",
  "trace_id": "28b4bd3864608bd4258d26fcc696f311"
}
```

La eliminación es idempotente: una sesión ausente también puede devolver `deleted: true`. Esa respuesta no demuestra que la sesión existiera antes de eliminarla. Una consulta posterior resume/status debe gestionar el error de sesión ausente.

`GET /execkernel/sessions/{session_id}/status` también utiliza el ID de la ruta y no necesita cuerpo:

```json
{
  "session_id": "596045e185e00524a6579e139d1e2ae6",
  "current_node": 20,
  "node_status": "terminal",
  "trace_id": "3e18477b1a626c67ceaeab2669a0919d"
}
```

El servicio resuelve el grafo de la sesión e incluye `node_status` como `active` o `terminal` cuando encuentra el nodo. No incluye contexto, historial, payload de presentación ni últimas entradas de registro. Utiliza resume cuando tu aplicación necesite la pantalla actual.

## Inspeccionar un grafo

`POST /execkernel/graph/inspect` solo utiliza `flow`, con las mismas reglas de cadena/entero positivo que start:

```json
{"flow":"learning-path"}
```

La inspección devuelve una proyección estructural sin crear una sesión:

| Campo de respuesta | Estructura de registro |
| --- | --- |
| `nodes` | `{id: integer, isTerminal: boolean}` |
| `edges` | `{id: integer, fromNode: integer, toNode: integer}` |
| `labels` | `{edgeId: integer, lang: string, text: string, description: string\|null, extras: object\|array\|null}` |
| `trace_id` | Cadena de traza de respuesta. |

La proyección de ejemplo contiene nodos 10/20/30, aristas 101 y 102 y etiquetas bilingües. Inspect no evalúa condiciones ni devuelve metadatos de nodo, condiciones o salidas.

## Persistencia y concurrencia

El servicio utiliza la instantánea cargada del servidor como estado esperado para una transición. Una implementación de `ConditionalSessionStoreInterface` realiza creación si está ausente o guardado si no ha cambiado y devuelve una nueva generación interna de escritura. Un conflicto es HTTP 409 / `EK-STATE-007`.

No existe entrada ETag/If-Match ni de revisión esperada. Los almacenes de terceros no condicionales reciben comprobaciones mediante lectura posterior, no CAS atómico. Para almacenes personalizados, consulta [Implementar un almacén de la API independiente](https://docs.execkernel.org/es/reference/session-state-serialization/#instantánea-y-registro-sql-de-la-api-independiente).

`createApp()` toma `NullSessionStore` como valor predeterminado cuando no se proporciona un almacén. En ese modo explícitamente sin estado, start puede devolver un resultado calculado, pero resume/next posteriores no pueden recuperarlo. El despliegue suministrado utiliza su almacén persistente configurado. Una respuesta 200 de start por sí sola no identifica qué almacén ha montado el host.

## Envoltorio de error y estados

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

La cabecera contiene el mismo ID de traza. El ID de traza de error está anidado en `error.details`, no en el envoltorio de éxito. El mapper omite contexto de dominio arbitrario, severidad y sugerencia. Los detalles de límite de frecuencia de Nginx solo contienen `http` y `trace_id`.

| Condición | HTTP | Código de API |
| --- | --- | --- |
| JSON o campos de petición no válidos | 400 | `EK-INPUT-400`; `EK-API-001` para petición mal formada del dominio |
| Clave de contexto no válida, límite de contexto o idioma desconocido | 400 | `EK-SEC-CTX-001`, `EK-PERF-003`, `EK-META-003` |
| Ruta desconocida | 404 | `EK-HTTP-404` |
| Grafo desconocido o nodo de destino ausente | 404 | `EK-API-004`, `EK-SELECT-002` |
| Sesión ausente (incluidas las entradas caducadas que el almacén ya no devuelve) | 404 | `EK-SESSION-001` |
| Caducidad explícita de sesión del motor | 410 | `EK-TIME-002` |
| Arista o selección no válida | 400 | `EK-SEC-NAV-001`, `EK-SELECT-001` |
| Arista bloqueada, rechazo de regla o política de seguridad | 403 | `EK-SEC-NAV-002`, `EK-RULE-003`, `EK-SEC-CON-001`, `EK-SEC-POL-001/002/004` |
| Arista reutilizada o ciclo | 409 | `EK-SEC-CYC-001`, `EK-CYCLE-001/002/003` |
| Transición terminal, conflicto de persistencia o concurrencia, integridad o límite de historial | 409 | `EK-STATE-004/007`, `EK-RACE-001`, `EK-LOCK-001`, `EK-SEC-SES-001`, `EK-PERF-004` |
| Límite de transiciones del motor | 429 | `EK-SEC-POL-003` |
| Rechazo Bearer del despliegue | 401 | `EK-API-003` |
| Límite de frecuencia de peticiones | 429 | `EK-RATE-429` |
| Método no permitido | 405 | `EK-HTTP-405` |
| Fallo no gestionado del motor/adaptador | 500 | `EK-ENGINE-500` |

El punto de entrada Nginx suministrado añade sus propios errores JSON: cuerpo demasiado grande 413 / `EK-INPUT-400`, límite de frecuencia 429 / `EK-RATE-429` y backend no disponible 503 / `EK-ENGINE-500`. Un fallo de inicialización del despliegue también devuelve 503. Estas respuestas pueden ocurrir antes de que se ejecute un controlador. Consulta [Configuración de API, acceso y límites de frecuencia](https://docs.execkernel.org/es/production/deploying-the-api/) para conocer los límites configurados y [Códigos de error y excepciones](https://docs.execkernel.org/es/reference/error-codes-exceptions/) para la interpretación del SDK.

## Métricas internas y salud del despliegue

| Superficie | Contrato efectivo |
| --- | --- |
| `createApp()` / registro de rutas | Deshabilitado por defecto (sin ruta ni recopilación). La inyección explícita del registro registra `GET /internal/metrics`, con nombre `execkernel.internal.metrics`; el host debe protegerlo. |
| Middleware de acceso del despliegue | Rechaza `/internal/*` con HTTP 404 de aplicación antes de evaluar Bearer. |
| Configuración Nginx suministrada | No reenvía `/internal/metrics` a PHP; termina en el 404 propio de Nginx, fuera del envoltorio JSON de aplicación. |
| `deploy/runtime.php` | Añade `GET /healthz`, exento de autenticación Bearer. |

Metrics devuelve `counts`, `latency_totals`, `latency_counts` y `error_counts`, además de la traza habitual. Los tres primeros mapas utilizan claves como `POST /execkernel/session/next 200`; los recuentos de error utilizan método y endpoint sin estado. Los recuentos son enteros y los totales de latencia son segundos. Los mapas PHP vacíos pueden serializarse como `[]`. La respuesta refleja las mediciones registradas antes de que termine su propio handler.

La respuesta de métricas incluye `Cache-Control: no-store`. El registro reside en su objeto PHP. Limitar peticiones HTTP es responsabilidad del punto de entrada o de la aplicación que integra. Las métricas de una aplicación FPM de vida corta no constituyen un colector entre peticiones. El entorno de ejecución suministrado no inyecta ningún registro y el acceso del despliegue bloquea la ruta interna de forma independiente. Consulta el [ejemplo de activación explícita protegida](https://docs.execkernel.org/es/production/deploying-the-api/).

Salud: `{"status":"ok","trace_id":"…"}` cuando está preparado, 503/`status: "unavailable"` ante un fallo de validación del catálogo, o envoltorio 503 de servicio no disponible ante un fallo de inicialización. No establece que una sesión específica pueda recuperarse. Consulta [Copias de seguridad y comprobaciones de salud](https://docs.execkernel.org/es/production/backups-and-health/).
