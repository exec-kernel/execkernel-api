---
title: "Integración con la API HTTP"
description: "Gestiona una sesión persistida de ExecKernel mediante HTTP, identifica el grafo en el catálogo del servidor y convierte cada respuesta en comportamiento de tu aplicación."
---

La API HTTP permite que tu aplicación ejecute un grafo de ExecKernel sin utilizar un SDK. Tu aplicación envía peticiones JSON y conserva un identificador de sesión; la API carga el grafo, comprueba las elecciones y guarda la ejecución. La respuesta describe tanto la posición actual como los datos que tu aplicación puede presentar en ese punto.

Esta guía recorre una interacción completa y explica cómo recuperarla en otra petición. Parte de un servicio accesible con persistencia de sesiones. Para preparar el servicio inicialmente, utiliza el [inicio rápido de la API HTTP](https://docs.execkernel.org/es/getting-started/http-api-quickstart/).

## Acordar el destino y el grafo

Utiliza la raíz del servicio como `EXECKERNEL_BASE_URL` y el token del despliegue como `EXECKERNEL_API_TOKEN`. Las peticiones de abajo envían `Authorization: Bearer …` y `Content-Type: application/json`. Conserva el token en el entorno del backend de tu aplicación. El token de la API concede acceso al despliegue; tu aplicación también debe comprobar qué usuario puede actuar sobre cada sesión.

El **catálogo de grafos** configurado en la API contiene las definiciones que puede cargar. Tu aplicación recibe del responsable del servicio un código de grafo o un identificador numérico y selecciona esa entrada mediante el campo `flow`. El archivo JSON permanece en el servidor.

Retomamos el grafo **learning-path** de [Anatomía de un grafo](https://docs.execkernel.org/es/graphs/anatomy/) para mostrar cómo estas peticiones se convierten en comportamiento de la aplicación. Una pregunta en el nodo `10` ofrece una guía mediante la arista `101` y un ejercicio en el navegador mediante la arista `102`. La guía termina en el nodo `20`; el ejercicio termina en el nodo `30` y sólo está disponible cuando el contexto contiene `practiceEnabled: true`.

La [definición preparada para el catálogo](https://docs.execkernel.org/examples/integration/http-learning-path.json) añade `graph_id: 7006` al grafo de ese capítulo. Es el único cambio: el catálogo de la API independiente requiere un ID numérico positivo además del código del grafo. El responsable del servicio debe incorporar ese archivo al catálogo configurado mediante el procedimiento habitual del despliegue.

| Identificador de este ejemplo | Qué identifica |
| --- | --- |
| `graph_code: "learning-path"` | La identidad con nombre del grafo; utiliza `"flow":"learning-path"` en la petición. |
| `graph_id: 7006` | Su identidad numérica en el catálogo; `"flow":7006` selecciona el mismo grafo. El estado de la sesión la expone como `flow_id`. |
| `session_id` | Una ejecución, generada por `start` y devuelta a tu aplicación. |
| `edge_id: 101` | Una transición elegida dentro del grafo, no un nodo de destino. |

El catálogo configurado requiere códigos e ID numéricos únicos. Mantén estables las definiciones del catálogo mientras haya sesiones activas que las utilicen; reutilizar una identidad para otro grafo puede hacer que las ejecuciones guardadas dejen de ser utilizables. [Identidad y versiones de grafos](https://docs.execkernel.org/es/state/graph-identity-versioning/) desarrolla esa distinción. Esta API HTTP no dispone de una operación para subir grafos ni de otra para listar el catálogo.

## Inspeccionar un grafo conocido

La inspección devuelve la estructura de un grafo identificado sin crear una sesión:

```bash
curl --fail-with-body --silent --show-error \
  "$EXECKERNEL_BASE_URL/execkernel/graph/inspect" \
  --header "Authorization: Bearer $EXECKERNEL_API_TOKEN" \
  --header "Content-Type: application/json" \
  --data '{"flow":"learning-path"}' \
  --output inspect.json
```

El resultado contiene `nodes`, `edges` y `labels`. Este extracto muestra cómo se conecta la pregunta con sus dos finales:

```json
{
  "nodes": [
    {"id": 10, "isTerminal": false},
    {"id": 20, "isTerminal": true},
    {"id": 30, "isTerminal": true}
  ],
  "edges": [
    {"id": 101, "fromNode": 10, "toNode": 20},
    {"id": 102, "fromNode": 10, "toNode": 30}
  ]
}
```

Utiliza la inspección para confirmar la estructura del grafo o preparar una vista de esa estructura. No tiene contexto de sesión, por lo que no indica a tu aplicación qué opciones están disponibles en ese momento. Esa información procede del payload de una sesión.

## Iniciar la sesión con los datos que necesita el grafo

`POST /execkernel/session/start` crea una nueva ejecución. Envía la identidad del grafo, el idioma deseado y los datos de tu aplicación que utilizan sus condiciones:

```bash
curl --fail-with-body --silent --show-error \
  "$EXECKERNEL_BASE_URL/execkernel/session/start" \
  --header "Authorization: Bearer $EXECKERNEL_API_TOKEN" \
  --header "Content-Type: application/json" \
  --data '{"flow":"learning-path","lang":"es","context":{"practiceEnabled":true}}' \
  --output session.json

SESSION_ID="$(python3 -c 'import json; print(json.load(open("session.json"))["session_id"])')"
```

Aquí, tu aplicación ha establecido que la práctica está habilitada. ExecKernel evalúa el dato recibido; no averigua en otro sistema de la aplicación si la persona cumple los requisitos para practicar.

El formato del contexto está delimitado: `context` es un objeto JSON con claves de texto y valores escalares —cadenas, números finitos o booleanos—. Puedes omitirlo o enviar `{}` cuando no hagan falta datos. Las listas, los objetos anidados, los valores null y las claves numéricas se rechazan. Por ejemplo, envía `{"practiceEnabled":true}` en lugar de un registro anidado del alumno. La misma restricción se aplica al contexto enviado con una elección.

La respuesta tiene esta estructura. El extracto omite las marcas de tiempo, otros campos de presentación y la traza de la petición, y utiliza un marcador en lugar del identificador de sesión generado:

```json
{
  "session_id": "<session-id>",
  "state": {
    "graph_code": "learning-path",
    "flow_id": 7006,
    "current_node": 10,
    "context": {"practiceEnabled": true},
    "history": {"edges": [], "nodes": [10], "overflow_policy": "preserve"}
  },
  "payload": {
    "type": "node",
    "node_id": 10,
    "title": "¿Cómo quieres aprender?",
    "edges": [
      {
        "id": 101,
        "labels": [{"text": "Leer la guía"}],
        "enabled": true,
        "availability": "available"
      },
      {
        "id": 102,
        "labels": [{"text": "Practicar en el navegador"}],
        "enabled": true,
        "availability": "available"
      }
    ]
  }
}
```

Cada parte tiene una utilidad distinta:

| Campo de la respuesta | Qué hace tu aplicación con él |
| --- | --- |
| `session_id` | Asocia la ejecución a su propio registro y envía el identificador en las peticiones posteriores. |
| `state` | Consulta la posición confirmada, el contexto y el recorrido registrado cuando su lógica los necesita. |
| `payload` | Prepara la pantalla actual: aquí, un encabezado y unas opciones con sus textos. |
| `trace_id` | Conserva un identificador de petición para diagnosticar una llamada concreta. No identifica la sesión. |

El control de cada opción debe conservar el `id` entero de su arista y reflejar su valor `enabled` o `availability`. Si la sesión empezara con `practiceEnabled: false`, recibiría la misma pregunta con el ejercicio bloqueado. La API vuelve a comprobar la disponibilidad cuando llega una elección.

## Enviar una elección y utilizar el resultado

Cuando la persona que utiliza tu aplicación selecciona la guía, envía la arista `101` junto al identificador de sesión conservado:

```bash
curl --fail-with-body --silent --show-error \
  "$EXECKERNEL_BASE_URL/execkernel/session/next" \
  --header "Authorization: Bearer $EXECKERNEL_API_TOKEN" \
  --header "Content-Type: application/json" \
  --data "{\"session_id\":\"$SESSION_ID\",\"edge_id\":101}" \
  --output next.json
```

La API carga la ejecución guardada, comprueba la arista desde su nodo actual y almacena el resultado aceptado. Envía el identificador de arista como entero JSON. No se envía un objeto `state` de sustitución ni se elige directamente un nodo de destino.

La respuesta mantiene el mismo `session_id` y ahora contiene `state.current_node: 20`. Su payload es terminal:

```json
{
  "type": "terminal",
  "node_id": 20,
  "title": "Guía seleccionada",
  "outputs": [
    {"type": "content", "lang": "es", "content": "Lee la guía a tu ritmo."},
    {
      "type": "url",
      "lang": "es",
      "url": "https://example.org/learning/guide",
      "label": "Abrir la guía"
    }
  ]
}
```

Este es un extracto de `payload`. Tu aplicación puede mostrar el contenido como texto y la URL como enlace. La rama del ejercicio devuelve, en cambio, un output `redirect`. Es un dato sobre el que debe actuar tu aplicación; la API no envía una redirección HTTP ni abre una página en nombre de la persona. Sustituye las URL ilustrativas de `example.org` por las ubicaciones de tus propios recursos.

Una elección puede incluir una actualización parcial de `context` si tu backend ha establecido nuevos datos. Retoma los valores candidatos presentados en [Actualizaciones de contexto y valores candidatos](https://docs.execkernel.org/es/execution/context-updates/): se proponen para esta elección y sólo se confirman si se acepta. Para una sesión que sigue en el nodo `10`, este cuerpo propone habilitar la práctica y seleccionarla:

```json
{
  "session_id": "<session-id>",
  "edge_id": 102,
  "context": {"practiceEnabled": true}
}
```

La API evalúa los valores propuestos junto al contexto guardado. Una transición aceptada guarda el resultado; una elección rechazada no confirma la actualización propuesta.

## Recuperar la pantalla o consultar la posición

![La petición next guarda el resultado aceptado en el nodo 20; resume recupera el nodo 20 y reconstruye su payload sin otra transición.](../../assets/integration/cards-07/http-session-operations-es.svg)

Una petición posterior necesita el identificador de sesión conservado, no la respuesta anterior:

```bash
curl --fail-with-body --silent --show-error \
  "$EXECKERNEL_BASE_URL/execkernel/session/resume" \
  --header "Authorization: Bearer $EXECKERNEL_API_TOKEN" \
  --header "Content-Type: application/json" \
  --data "{\"session_id\":\"$SESSION_ID\"}" \
  --output resumed.json
```

`resume` devuelve la posición guardada y reconstruye su payload de presentación. Después de elegir la guía, la posición sigue siendo el nodo `20` y se devuelve de nuevo su contenido. No recorre otra arista. El campo opcional `lang` selecciona el idioma de esa respuesta; si se omite, se utiliza el idioma guardado en la sesión.

Para obtener una respuesta más pequeña con la posición de la sesión, llama a la ruta de estado. Observa que esta ruta utiliza `sessions` en plural:

```bash
curl --fail-with-body --silent --show-error \
  "$EXECKERNEL_BASE_URL/execkernel/sessions/$SESSION_ID/status" \
  --header "Authorization: Bearer $EXECKERNEL_API_TOKEN"
```

Salvo la traza de la petición, la respuesta es:

```json
{
  "session_id": "<session-id>",
  "current_node": 20,
  "node_status": "terminal"
}
```

`node_status` es `active` en un nodo ordinario y `terminal` en un nodo terminal. Utiliza `status` cuando tu aplicación sólo necesite esa comprobación; utiliza `resume` para reconstruir la pantalla.

## Eliminar una ejecución guardada

Cuando la política de retención de tu aplicación requiera eliminar la sesión, envía una petición DELETE:

```bash
curl --fail-with-body --silent --show-error \
  --request DELETE \
  "$EXECKERNEL_BASE_URL/execkernel/session/$SESSION_ID" \
  --header "Authorization: Bearer $EXECKERNEL_API_TOKEN"
```

Una respuesta correcta contiene `deleted: true` y el identificador de sesión, además de la traza de la petición. Una vez eliminada, la sesión no se puede recuperar. En esta API, intentar recuperar una sesión inexistente o caducada devuelve HTTP `404` con `EK-SESSION-001` y el mensaje `Session not found.`

Las rutas del ciclo de sesión tienen estas funciones:

| Operación | Método y ruta | Resultado para tu aplicación |
| --- | --- | --- |
| Iniciar | `POST /execkernel/session/start` | Identificador nuevo, estado inicial guardado y payload. |
| Elegir | `POST /execkernel/session/next` | Resultado de una transición aceptada. |
| Recuperar | `POST /execkernel/session/resume` | Estado actual y payload de presentación. |
| Consultar estado | `GET /execkernel/sessions/{session_id}/status` | Nodo actual y estado activo o terminal. |
| Eliminar | `DELETE /execkernel/session/{session_id}` | Confirmación de eliminación. |

## Distinguir un rechazo de un resultado desconocido

Lee conjuntamente el estado HTTP y el cuerpo JSON. Las operaciones correctas de arriba devuelven HTTP `200`. Una petición rechazada utiliza un objeto `error`. Por ejemplo, elegir la arista `102` mientras `practiceEnabled` es false devuelve HTTP `403` con esta estructura:

```json
{
  "error": {
    "code": "EK-SEC-NAV-002",
    "message": "Edge blocked by security conditions.",
    "details": {
      "http": 403,
      "trace_id": "<request-trace>"
    }
  }
}
```

El mensaje de diagnóstico de la API se muestra tal como se recibe; `lang` selecciona los textos de presentación del grafo, no un mensaje de error traducido para tu aplicación. Tu aplicación puede utilizar el código para mostrar su propia explicación y recuperar la sesión para presentar las opciones disponibles. La transición rechazada deja este ejemplo en el nodo `10`.

| Respuesta | Comprobación o acción |
| --- | --- |
| `401 / EK-API-003` | Comprueba la credencial del despliegue. |
| `400 / EK-INPUT-400` | Comprueba los campos de petición. |
| `404 / EK-SESSION-001` | Comprueba el identificador de sesión o la caducidad en el almacén. |
| `403 / EK-SEC-NAV-002` | Explica el rechazo de la elección y recupera las opciones disponibles. |
| `404 / EK-API-004` | Comprueba la identidad del grafo. |
| `404 / EK-HTTP-404` | Comprueba la ruta HTTP. |
| `409 / EK-STATE-007` | Recupera la sesión antes de resolver un conflicto de guardado. |

Los ejemplos de curl utilizan `--fail-with-body` para que un error HTTP produzca un código de salida de fallo conservando el cuerpo de la respuesta. Un fallo de conexión es distinto: si se pierde la respuesta de una elección, la API puede haberla guardado ya. Utiliza el identificador de sesión conocido para recuperar el estado actual antes de decidir qué enviar después.

`start` genera un identificador nuevo en el servidor y no admite una identidad proporcionada por el cliente ni una clave de idempotencia. Si se pierde su respuesta, no dispones de un identificador devuelto para recuperar esa ejecución. No trates toda llamada fallida como permiso para repetirla. Consulta [Errores del cliente, transporte y diagnóstico](https://docs.execkernel.org/es/integration/client-errors-transport-diagnostics/) para conocer las decisiones de recuperación y la información diagnóstica.

## Interacción HTTP completa

El [programa Bash completo](https://docs.execkernel.org/examples/integration/http-learning-session.sh) utiliza curl para las peticiones y Python 3 para codificar las entradas y preparar los datos de la vista. Inspecciona el grafo, inicia una sesión, selecciona la guía, la recupera, consulta su estado y elimina la sesión de demostración cuando la interacción ha terminado correctamente:

```bash
EXECKERNEL_LANG=es bash http-learning-session.sh
bash http-learning-session.sh
```

Con las variables de conexión ya configuradas, la salida contiene las opciones de la pregunta, el texto y enlace de la guía, la misma vista recuperada, un estado terminal en el nodo `20` y `deleted: true`. El programa escribe el identificador de sesión en la salida de errores para que puedas identificar la ejecución si falla una petición posterior. Un error detiene la secuencia; el programa no repite automáticamente una escritura.

El adaptador de vistas de la parte final muestra dónde se convierten los datos HTTP en datos de la aplicación: las aristas de un nodo pasan a ser opciones y los outputs terminales pasan a ser mensajes, enlaces o una posible redirección. Prepara esos valores sin abrir las URL del ejemplo.

<details>
<summary>Programa Bash completo</summary>

```bash
#!/usr/bin/env bash
set -euo pipefail

: "${EXECKERNEL_BASE_URL:?Set EXECKERNEL_BASE_URL}"
: "${EXECKERNEL_API_TOKEN:?Set EXECKERNEL_API_TOKEN}"
LANG_CODE="${EXECKERNEL_LANG:-en}"
BASE_URL="${EXECKERNEL_BASE_URL%/}"

WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT

request() {
    local method="$1" path="$2" output="$3" body="$4"
    local args=(
        --fail-with-body --silent --show-error
        --request "$method" "$BASE_URL$path"
        --header "Authorization: Bearer $EXECKERNEL_API_TOKEN"
        --header "Content-Type: application/json"
        --output "$output"
    )
    if [[ -n "$body" ]]; then
        args+=(--data "$body")
    fi
    if ! curl "${args[@]}"; then
        cat "$output" >&2
        return 1
    fi
}

request POST /execkernel/graph/inspect "$WORK/inspect.json" \
    '{"flow":"learning-path"}'

START_BODY="$(python3 - "$LANG_CODE" <<'PY'
import json, sys
print(json.dumps({
    "flow": "learning-path",
    "lang": sys.argv[1],
    "context": {"practiceEnabled": True},
}))
PY
)"
request POST /execkernel/session/start "$WORK/start.json" "$START_BODY"

SESSION_ID="$(python3 - "$WORK/start.json" <<'PY'
import json, sys
with open(sys.argv[1]) as source:
    print(json.load(source)["session_id"])
PY
)"
printf 'Session: %s\n' "$SESSION_ID" >&2

CHOICE_BODY="$(python3 - "$SESSION_ID" <<'PY'
import json, sys
print(json.dumps({"session_id": sys.argv[1], "edge_id": 101}))
PY
)"
request POST /execkernel/session/next "$WORK/next.json" "$CHOICE_BODY"

RESUME_BODY="$(python3 - "$SESSION_ID" <<'PY'
import json, sys
print(json.dumps({"session_id": sys.argv[1]}))
PY
)"
request POST /execkernel/session/resume "$WORK/resume.json" "$RESUME_BODY"
request GET "/execkernel/sessions/$SESSION_ID/status" "$WORK/status.json" ""

# Delete only after the interaction is complete.
request DELETE "/execkernel/session/$SESSION_ID" "$WORK/delete.json" ""

python3 - "$WORK" <<'PY'
import json, sys
from pathlib import Path

directory = Path(sys.argv[1])

def read(name):
    return json.loads((directory / (name + ".json")).read_text())

def view(response):
    payload = response["payload"]
    result = {
        "sessionId": response["session_id"],
        "nodeId": response["state"]["current_node"],
        "title": payload["title"],
    }
    if payload["type"] == "node":
        return result | {
            "kind": "choices",
            "choices": [{
                "edgeId": edge["id"],
                "label": edge["labels"][0]["text"],
                "enabled": edge["enabled"],
            } for edge in payload["edges"]],
        }

    outputs = payload["outputs"]
    return result | {
        "kind": "result",
        "messages": [
            item["content"] for item in outputs if item["type"] == "content"
        ],
        "links": [{
            "url": item["url"],
            "label": item["label"] or item["url"],
        } for item in outputs if item["type"] == "url"],
        "redirect": next((
            item["url"] for item in outputs if item["type"] == "redirect"
        ), None),
    }

status = read("status")
print(json.dumps({
    "choices": view(read("start")),
    "result": view(read("next")),
    "resumedView": view(read("resume")),
    "status": {
        "currentNode": status["current_node"],
        "nodeStatus": status["node_status"],
    },
    "deleted": read("delete")["deleted"],
}, ensure_ascii=False, indent=2))
PY
```

</details>
