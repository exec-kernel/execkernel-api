---
title: Inicio rápido con la API HTTP
description: Pon en marcha la API de ExecKernel, carga un grafo y recorre una sesión persistente mediante peticiones HTTP.
---

La API de ExecKernel ejecuta el motor en un servicio independiente. Tu aplicación envía el identificador de un grafo para iniciar una sesión y, después, el identificador de esa sesión junto con la arista elegida para avanzar. La API carga el grafo, comprueba la transición y guarda el estado resultante. Tu aplicación utiliza la respuesta para decidir qué mostrar o qué hacer a continuación.

En esta guía pondrás en marcha el servicio y aprenderás a iniciar una sesión, solicitar una transición y recuperar su estado mediante peticiones HTTP. Al terminar también podrás utilizar esa API desde el [SDK de PHP](https://docs.execkernel.org/es/getting-started/remote-php-quickstart/) o el [SDK de JavaScript y TypeScript](https://docs.execkernel.org/es/getting-started/javascript-typescript-quickstart/).

Para practicar estas operaciones, usaremos el mismo grafo de ejemplo que construimos en [Tu primer grafo](https://docs.execkernel.org/es/getting-started/first-graph/). Representa una elección entre recogida en tienda y entrega a domicilio; esta última solo estará disponible si hay cobertura para la dirección indicada. Aquí iniciaremos una sesión con cobertura disponible y recorreremos la opción de entrega para observar la respuesta de la API.

Necesitas Git, Bash, Python 3, curl y Docker con los plugins Compose y Buildx. Docker ejecuta PHP y las dependencias de la API, por lo que esta vía no requiere instalar PHP en tu equipo. Los comandos siguientes utilizan una consola Bash y el puerto local `4320`, que debe estar libre. Puedes utilizar el archivo JSON completo del ejemplo sin haber realizado el inicio rápido con PHP local.

## Prepara el servicio y su grafo

Clona los repositorios del motor y de la API dentro de un mismo directorio de trabajo:

```bash
git clone https://github.com/exec-kernel/execkernel.git
git clone https://github.com/exec-kernel/execkernel-api.git
cd execkernel-api
./deploy/build-local.sh ../execkernel
```

El repositorio de la API fija la revisión del motor que necesita. El script de construcción obtiene esa revisión del repositorio del motor y genera dos imágenes locales: la API en PHP y su punto de entrada HTTP con Nginx. Así se mantienen juntas las versiones de la API y del motor sin instalar Composer en tu equipo.

A continuación, crea un directorio para el grafo de esta guía y descarga el ejemplo completo:

```bash
mkdir -p tutorial-graphs
curl --fail --location --silent --show-error \
  https://docs.execkernel.org/examples/getting-started/delivery-options.json \
  --output tutorial-graphs/delivery-options.json
chmod 755 tutorial-graphs
chmod 644 tutorial-graphs/delivery-options.json
export EXECKERNEL_GRAPH_HOST_DIR="$PWD/tutorial-graphs"
```

El catálogo de grafos de la API es un directorio de archivos JSON montado dentro del contenedor. Los permisos anteriores permiten que el usuario de la API, que no es `root`, pueda leerlo. Una petición selecciona el grafo por su `graph_code`, en este caso `delivery-options`; no envía una ruta de archivo ni sube un grafo. El archivo también incluye un `graph_id` numérico, obligatorio para formar parte de este catálogo.

## Crea la credencial del servicio y arranca la API

El despliegue necesita un token Bearer. Genera uno en el directorio `.secrets` del repositorio, que está excluido de Git:

```bash
mkdir -p .secrets
chmod 700 .secrets
python3 - <<'PY'
from pathlib import Path
import secrets

token_file = Path(".secrets/api-token")
token_file.write_text(secrets.token_hex(32) + "\n")
token_file.chmod(0o444)
PY
```

El directorio privado restringe el acceso desde el equipo. Docker monta el archivo del token dentro del contenedor, donde el usuario que ejecuta la API necesita poder leerlo. Este token autoriza el acceso al servicio y es independiente de los identificadores de sesión que devolverá la API. Al integrar una aplicación, consérvalo en tu backend o en el entorno del servidor.

En la misma consola, arranca la configuración de Compose incluida en el repositorio junto con el archivo que añade el montaje del catálogo:

```bash
docker compose -p execkernel-tutorial \
  -f compose.yaml -f deploy/compose.graphs.yaml \
  up -d --no-build --wait

export EXECKERNEL_BASE_URL=http://127.0.0.1:4320
export EXECKERNEL_API_TOKEN="$(cat .secrets/api-token)"

curl --fail --silent --show-error "$EXECKERNEL_BASE_URL/healthz"
```

La respuesta de salud contiene `"status": "ok"` y un identificador de trazabilidad de la petición. Compose ha arrancado el punto de entrada HTTP, cargado el catálogo de grafos y preparado la base de datos SQLite que guarda las sesiones. La configuración predeterminada escucha en la dirección de bucle local de tu equipo, por lo que el servicio queda accesible localmente.

![La aplicación conserva el identificador de sesión y envía la arista elegida. La API mantiene el catálogo de grafos y la sesión guardada, comprueba la elección y devuelve el nuevo estado y su payload.](../../assets/getting-started/api-session-es.svg)

Si el servicio no arranca, consulta su registro con `docker compose -p execkernel-tutorial -f compose.yaml -f deploy/compose.graphs.yaml logs api`. Un token o un grafo que no se puedan leer impiden el arranque. Si el puerto `4320` ya está ocupado, exporta otro `EXECKERNEL_PORT` antes de arrancar Compose y utiliza ese puerto en `EXECKERNEL_BASE_URL`.

La interfaz web de demostración está desactivada por defecto; la API HTTP y el endpoint de salud no dependen de ella. Si quieres explorar el grafo en el navegador, consulta la [opción de demo web en Despliegue con Docker](https://docs.execkernel.org/es/production/docker-deployment/#demo-web-opcional). No utilices el ejemplo PHP en memoria del checkout como sustituto de este despliegue persistente.

## Inicia una sesión y consulta las opciones disponibles

Una sesión es una ejecución concreta de un grafo. Inicia una para `delivery-options`, solicitando los textos en español e indicando que hay cobertura para la entrega a domicilio:

```bash
curl --fail-with-body --silent --show-error \
  "$EXECKERNEL_BASE_URL/execkernel/session/start" \
  --header "Authorization: Bearer $EXECKERNEL_API_TOKEN" \
  --header "Content-Type: application/json" \
  --data '{"flow":"delivery-options","lang":"es","context":{"delivery_available":true}}' \
  --output session.json

python3 -m json.tool session.json
```

`flow` identifica el grafo en el catálogo del servidor. `lang` selecciona sus textos y `context` aporta los datos de la aplicación que utilizan sus condiciones. En un proceso de compra real, tu backend obtendría `delivery_available` de la comprobación de cobertura de reparto. ExecKernel evalúa la condición con ese valor; no consulta la dirección por su cuenta.

La respuesta tiene tres partes que utilizará tu aplicación:

| Campo | Qué aporta a tu aplicación |
| --- | --- |
| `session_id` | Un identificador que puedes asociar al pedido y enviar en las peticiones posteriores de esta ejecución. |
| `state` | El nodo actual, el contexto y el historial de ejecución. En este momento, `current_node` vale `1`. |
| `payload` | El contenido del paso actual: su título y las opciones de salida, incluida su disponibilidad. |

La respuesta también incluye un `trace_id` que permite investigar esa petición HTTP. No es el identificador de la sesión.

Este fragmento de `payload` conserva los campos necesarios para presentar las opciones:

```json
{
  "type": "node",
  "node_id": 1,
  "title": "¿Cómo quieres recibir tu pedido?",
  "edges": [
    {
      "id": 10,
      "labels": [{"text": "Recoger en tienda"}],
      "availability": "available"
    },
    {
      "id": 20,
      "labels": [{"text": "Entrega a domicilio"}],
      "availability": "available"
    }
  ]
}
```

Tu aplicación puede mostrar el título como encabezado y las etiquetas de las aristas como botones u opciones de un menú. Conserva el `id` de cada arista junto a su control: la siguiente petición utilizará ese identificador para expresar la elección del usuario. Aquí ambas opciones están disponibles. Si iniciaras otra sesión con `delivery_available: false`, la recogida seguiría disponible y la entrega a domicilio aparecería como `blocked`.

## Elige la entrega a domicilio

Extrae el identificador de la sesión que acabas de crear para utilizarlo en los comandos siguientes:

```bash
SESSION_ID="$(python3 -c 'import json; print(json.load(open("session.json"))["session_id"])')"
```

Ahora envía la arista `20`, que corresponde a la entrega a domicilio:

```bash
curl --fail-with-body --silent --show-error \
  "$EXECKERNEL_BASE_URL/execkernel/session/next" \
  --header "Authorization: Bearer $EXECKERNEL_API_TOKEN" \
  --header "Content-Type: application/json" \
  --data "{\"session_id\":\"$SESSION_ID\",\"edge_id\":20}" \
  --output next.json

python3 -m json.tool next.json
```

La API recupera la sesión guardada y comprueba que la arista `20` se puede recorrer desde su nodo actual con su contexto. Como la condición se cumple, guarda el nuevo estado en el nodo `3`. Tú envías la elección; no sustituyes el estado ni indicas directamente un nodo de destino.

El nuevo payload es terminal: este proceso de selección de entrega ha llegado a su fin. Su parte relevante es:

```json
{
  "type": "terminal",
  "node_id": 3,
  "title": "Entrega a domicilio seleccionada",
  "outputs": [
    {
      "type": "content",
      "lang": "es",
      "content": "Confirma la dirección de entrega de tu pedido."
    }
  ]
}
```

Tu aplicación puede mostrar ese mensaje y continuar con su propia confirmación de dirección. Llegar a este nodo terminal no crea un envío ni actualiza la base de datos de pedidos. Esas acciones corresponden a tu aplicación.

## Recupera la sesión más adelante

Otra petición HTTP puede recuperar la misma ejecución a partir de su identificador. No necesita volver a enviar el grafo ni la respuesta anterior:

```bash
curl --fail-with-body --silent --show-error \
  "$EXECKERNEL_BASE_URL/execkernel/session/resume" \
  --header "Authorization: Bearer $EXECKERNEL_API_TOKEN" \
  --header "Content-Type: application/json" \
  --data "{\"session_id\":\"$SESSION_ID\"}" \
  --output resumed.json

python3 -m json.tool resumed.json
```

El estado devuelto mantiene `current_node: 3` y el payload describe el resultado de haber elegido la entrega a domicilio. `resume` consulta la posición guardada; no recorre otra arista. El despliegue incluido conserva las sesiones en un volumen de Docker, con un tiempo de vida predeterminado de 24 horas. Una sesión caducada o eliminada ya no se puede recuperar.

El token Bearer y el identificador de sesión tienen funciones distintas: el token permite entrar en este despliegue, mientras que el identificador selecciona una ejecución. En tu backend, asocia esa ejecución al pedido o usuario correspondiente y comprueba quién puede utilizarla.

Si una petición devuelve `401`, comprueba que el token de tu consola coincide con el de `.secrets/api-token`. Si al iniciar la sesión no se encuentra `delivery-options`, revisa que su JSON esté en el catálogo montado y que la petición utilice su `graph_code`. Si eliges una arista bloqueada, la API rechaza la transición; la aplicación debe mantener el paso actual y permitir elegir una opción disponible.

## Continúa con un cliente

Deja el servicio en marcha para el [inicio rápido con PHP remoto](https://docs.execkernel.org/es/getting-started/remote-php-quickstart/) o el [inicio rápido con JavaScript y TypeScript](https://docs.execkernel.org/es/getting-started/javascript-typescript-quickstart/). Estos clientes se encargan del intercambio HTTP y ofrecen las mismas operaciones sobre la sesión.

Para ver una aplicación más completa, abre [Technical Support en el Showcase](https://showcase.execkernel.org/support/). Recorre una rama y abre el **Inspector técnico** para comparar el nodo actual y el historial de ejecución con la pantalla que muestra la aplicación. El Showcase utiliza su propio servicio de demostración; no se conecta a tu instancia local.

Cuando hayas terminado de utilizar el servicio local, detenlo desde el repositorio de la API. Si utilizas una consola nueva, vuelve a indicar la ruta del catálogo con `export EXECKERNEL_GRAPH_HOST_DIR="$PWD/tutorial-graphs"`:

```bash
docker compose -p execkernel-tutorial \
  -f compose.yaml -f deploy/compose.graphs.yaml down
```

Este comando elimina los contenedores y las redes de la guía, conservando el volumen de sesiones. Utiliza los mismos archivos de Compose y el mismo nombre de proyecto cuando vuelvas a arrancarlo.
