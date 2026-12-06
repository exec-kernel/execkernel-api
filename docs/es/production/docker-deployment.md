---
title: "Despliegue con Docker"
description: "Ejecuta los servicios Nginx y PHP-FPM de la API, conserva sus datos SQLite y verifica una sesión guardada después de reiniciar el servicio."
---

Desplegar la API HTTP de ExecKernel consiste en ejecutar un punto de entrada HTTP y un servicio PHP alrededor de una base de datos persistente de sesiones. Tu aplicación llama al punto de entrada HTTP; el servicio PHP carga el grafo configurado, ejecuta la operación solicitada y guarda la sesión en SQLite. Al sustituir un contenedor deben conservarse la base de datos y las definiciones de grafos necesarias para recuperar esas ejecuciones.

Esta guía prepara un ensayo de despliegue separado, comprueba una sesión después de un reinicio y explica el procedimiento de actualización. Parte de un checkout del código de la API, otro del motor que contenga la revisión fijada por esa API, y Docker con Compose y Buildx, Bash, Python 3 y curl. Ejecuta los comandos desde la raíz del repositorio de la API. Para una primera explicación de las operaciones HTTP, consulta la [guía de inicio rápido de la API HTTP](https://docs.execkernel.org/es/getting-started/http-api-quickstart/): `start` crea una ejecución, `next` guarda una elección aceptada y `resume` recupera su posición guardada.

## Separa los servicios de sus datos

El [`compose.yaml` suministrado](https://github.com/exec-kernel/execkernel-api/blob/8dda949b3cb0cc5c3df2756d55fe3f3d7d343b4c/compose.yaml) define dos servicios:

| Componente | Responsabilidad | Qué debe conservarse al sustituirlo |
| --- | --- | --- |
| `web`: Nginx en el puerto `8080` del contenedor | Recibir HTTP, aplicar los límites de ingreso y reenviar las peticiones de la API mediante FastCGI. | Su configuración revisada y la imagen seleccionada. |
| `api`: PHP-FPM en el puerto `9000` del contenedor | Cargar la configuración, preparar SQLite, ejecutar el motor y atender las peticiones de sesión. | Su imagen, su configuración y el catálogo de grafos compatible. |
| Volumen `sessions` en `/var/lib/execkernel` | Guardar la base de datos SQLite de sesiones y sus archivos de trabajo. | El propio volumen y las copias guardadas de forma independiente. |
| Catálogo de grafos en `/app/resources/graphs` | Proporcionar las definiciones JSON seleccionadas por código o identificador numérico. | Las mismas definiciones e identidades que utilizan las sesiones guardadas. |
| Archivo de token en `/run/secrets/api_token` | Admitir a quienes llaman a este despliegue. | Una credencial gestionada de forma segura y legible por el proceso de ejecución. |

![La petición HTTP de la aplicación llega al puerto de loopback 4321 y al puerto 8080 de Nginx. Nginx la reenvía al puerto 9000 de PHP-FPM por la red privada de backend. PHP lee un token y un catálogo de grafos y escribe SQLite en el volumen persistente sessions.](../../assets/production/cards-08/deployment-stack-es.svg)

Sólo Nginx tiene un puerto publicado en el host. PHP-FPM es accesible mediante la red de backend de Compose, marcada como `internal`. Ambos contenedores se ejecutan con usuarios distintos de root y con el sistema de archivos raíz de sólo lectura; los archivos temporales utilizan `/tmp` y SQLite utiliza el volumen escribible. El catálogo incluido en la imagen puede sustituirse con el archivo adicional `deploy/compose.graphs.yaml` suministrado.

Estos fragmentos del Compose identifican el estado persistente y el acceso desde el host:

```yaml
services:
  api:
    environment:
      EXECKERNEL_SQLITE_PATH: /var/lib/execkernel/sessions.sqlite
      EXECKERNEL_GRAPH_DIR: /app/resources/graphs
      EXECKERNEL_API_TOKEN_FILE: /run/secrets/api_token
    volumes:
      - sessions:/var/lib/execkernel
    networks:
      - backend
  web:
    environment:
      EXECKERNEL_DEMO_UI: ${EXECKERNEL_DEMO_UI-0}
    ports:
      - "${EXECKERNEL_BIND:-127.0.0.1}:${EXECKERNEL_PORT:-4320}:8080"
networks:
  backend:
    internal: true
volumes:
  sessions:
```

Es un extracto explicativo; en los comandos siguientes utiliza el `compose.yaml` completo del repositorio. La API no expone un servicio de base de datos por TCP. SQLite es un almacenamiento en archivos que utiliza PHP dentro del contenedor de la API.

## Construye y registra las imágenes del despliegue

Selecciona la revisión de la API que vas a desplegar antes de construir las imágenes. El script de construcción local lee `composer.lock`, localiza ese commit exacto del motor en su checkout y empaqueta su árbol de Git. Los cambios del motor sin commit y la revisión actual de otra rama no forman parte de esa entrada.

```bash
set -euo pipefail
git rev-parse HEAD
EXECKERNEL_API_IMAGE=execkernel-api:production-check \
EXECKERNEL_WEB_IMAGE=execkernel-web:production-check \
  ./deploy/build-local.sh ../execkernel

docker image inspect execkernel-api:production-check --format '{{.Id}}'
docker image inspect execkernel-web:production-check --format '{{.Id}}'
```

El script construye los targets de API y web a partir del [Dockerfile del repositorio](https://github.com/exec-kernel/execkernel-api/blob/8dda949b3cb0cc5c3df2756d55fe3f3d7d343b4c/Dockerfile). Entrega a Composer el archivo del motor fijado sin necesitar una credencial de GitHub para ese archivo. La construcción sigue necesitando que estén disponibles las demás dependencias y las imágenes base fijadas. El siguiente paso registra los identificadores inmutables de las imágenes locales resultantes, de modo que cambiar una etiqueta más adelante no altere este ensayo sin advertirlo.

Este procedimiento construye imágenes locales desde el código fuente. Si eliges un artefacto de un registro, comprueba por separado su disponibilidad y procedencia y fija su digest. Una construcción local no demuestra que se haya publicado una etiqueta de imagen pública.

## Asigna al ensayo su propia credencial y configuración

Utiliza un puerto local libre y un nombre de proyecto de Compose distinto. Aquí el proyecto es `execkernel-production-check`, con HTTP en `127.0.0.1:4321`. Su volumen con nombre está separado de los de otros proyectos de Compose.

El token pertenece al servicio, no a una persona ni a una sesión. Los comandos siguientes crean un directorio privado en el host, generan el token y preparan un archivo de cabecera para curl sin mostrar la credencial. El archivo del token es legible dentro del contenedor sin root; su directorio padre lo protege en el host.

```bash
export OPS_DIR="$PWD/.secrets/production-check"
mkdir -p "$OPS_DIR"
chmod 700 "$OPS_DIR"

python3 - <<'PY'
import os, secrets, subprocess
from pathlib import Path

ops = Path(os.environ["OPS_DIR"])
token = secrets.token_hex(32)
with (ops / "api-token").open("x") as handle:
    handle.write(token + "\n")
(ops / "api-token").chmod(0o444)
(ops / "auth.header").write_text("Authorization: Bearer " + token + "\n")
(ops / "auth.header").chmod(0o600)

def image_id(tag):
    return subprocess.check_output(
        ["docker", "image", "inspect", tag, "--format", "{{.Id}}"], text=True
    ).strip()

settings = {
    "EXECKERNEL_BIND": "127.0.0.1",
    "EXECKERNEL_PORT": "4321",
    "EXECKERNEL_SESSION_TTL_SECONDS": "86400",
    "EXECKERNEL_DEMO_UI": "0",
    "EXECKERNEL_API_IMAGE": image_id("execkernel-api:production-check"),
    "EXECKERNEL_WEB_IMAGE": image_id("execkernel-web:production-check"),
    "EXECKERNEL_API_TOKEN_FILE": str(ops / "api-token"),
}
(ops / "deployment.env").write_text(
    "".join(f"{key}={value}\n" for key, value in settings.items())
)
(ops / "deployment.env").chmod(0o600)
PY
```

La apertura exclusiva `open("x")` impide sustituir un token que ya exista. Si repites la preparación inicial, utiliza un nuevo directorio de ensayo. El [ejemplo de entorno](https://docs.execkernel.org/examples/production/deployment-environment.env.example) muestra los mismos ajustes para quien gestione el archivo por otros medios.

Define un comando breve para este proyecto concreto. Primero elimina los valores exportados de estas claves, porque las variables de la shell tienen prioridad sobre un archivo de entorno de Compose:

```bash
unset EXECKERNEL_BIND EXECKERNEL_PORT EXECKERNEL_SESSION_TTL_SECONDS EXECKERNEL_DEMO_UI
unset EXECKERNEL_API_IMAGE EXECKERNEL_WEB_IMAGE EXECKERNEL_API_TOKEN_FILE

ekcompose() {
  docker compose --env-file "$OPS_DIR/deployment.env" \
    -p execkernel-production-check -f compose.yaml "$@"
}

ekcompose up -d --no-build --pull never --wait
export EXECKERNEL_BASE_URL=http://127.0.0.1:4321
curl --fail --silent --show-error "$EXECKERNEL_BASE_URL/healthz"
```

El arranque valida el token y todas las entradas del catálogo, aplica las migraciones ordenadas de la base de datos y comprueba sus sumas de verificación registradas. Una respuesta de estado correcta contiene `"status":"ok"` y una traza de la petición. El health check de Docker del contenedor de la API sólo comprueba el puerto de FPM; el de web solicita `/healthz` a través de Nginx y PHP, incluidas las comprobaciones de base de datos y catálogo del runtime.

Si falla el arranque, utiliza `ekcompose logs --tail 50 api web` y `ekcompose ps`. Comprueba que se pueda leer el token, que el catálogo sea válido, los permisos del volumen y que el puerto del host esté libre. El runtime no expone la configuración ni las trazas de pila en su error HTTP de arranque; el registro identifica la clase del fallo. [SQLite: copias de seguridad, recuperación y comprobaciones de estado](https://docs.execkernel.org/es/production/sqlite-backup-recovery-health/) explica el alcance de esas comprobaciones.

## Demo web opcional

Por defecto, el servicio web expone la API y el endpoint de salud, pero no la demo en el navegador. Las rutas `/`, `/demo.js` y `/demo.css` devuelven 404. Establece `EXECKERNEL_DEMO_UI=1` en el entorno de Compose para habilitarlas y recrea únicamente el servicio web:

```bash
EXECKERNEL_DEMO_UI=1 ekcompose up -d --no-deps --no-build --pull never --wait web
```

Abre la raíz del servicio en la red privada o la dirección de bucle local. Introduce el token de despliegue para inspeccionar un grafo o ejecutar una sesión. La interfaz utiliza la misma API protegida y el volumen SQLite; habilitarla nunca cambia al runtime en memoria. Solo se admiten `0` y `1`; un valor incorrecto impide el arranque de web.

Para volver a desactivar la interfaz:

```bash
EXECKERNEL_DEMO_UI=0 ekcompose up -d --no-deps --no-build --pull never --wait web
```

El punto de entrada de ejemplo `public/index.php` del checkout es independiente. Requiere `EXECKERNEL_DEMO_BOOTSTRAP=1`, utiliza un almacén en memoria sin la protección del token de despliegue y debe utilizarse únicamente en experimentos locales. Docker no lo sirve. Con el bootstrap PHP habitual por petición, las sesiones nuevas no sobreviven a peticiones posteriores.

## Guarda una sesión conocida antes del reinicio

Un ensayo operativo necesita una ejecución cuyo estado esperado conozcas. El catálogo suministrado con la API incluye `demo-flow`: el nodo `1` ofrece la arista `10`, que termina en el nodo `2`. Utilizamos ese grafo pequeño para comprobar la persistencia; el despliegue puede servir cualquier grafo compatible de su catálogo configurado.

Inicia la ejecución y conserva su respuesta en el directorio privado:

```bash
curl --fail-with-body --silent --show-error \
  "$EXECKERNEL_BASE_URL/execkernel/session/start" \
  --header "@$OPS_DIR/auth.header" \
  --header 'Content-Type: application/json' \
  --data '{"flow":"demo-flow","lang":"es"}' \
  --output "$OPS_DIR/session.json"

SESSION_ID="$(python3 -c \
  'import json,sys; print(json.load(open(sys.argv[1]))["session_id"])' \
  "$OPS_DIR/session.json")"
```

La respuesta contiene el `session_id` generado y `state.current_node: 1`. El ejemplo del catálogo es bilingüe, con inglés por defecto. Esta comprobación solicita español de forma explícita (`es`). Elige ahora su única arista:

```bash
curl --fail-with-body --silent --show-error \
  "$EXECKERNEL_BASE_URL/execkernel/session/next" \
  --header "@$OPS_DIR/auth.header" \
  --header 'Content-Type: application/json' \
  --data "{\"session_id\":\"$SESSION_ID\",\"edge_id\":10}" \
  --output "$OPS_DIR/confirmed.json"

python3 -m json.tool "$OPS_DIR/confirmed.json"
```

HTTP `200`, `state.current_node: 2` y `payload.type: "terminal"` confirman la elección aceptada. Ésa es la posición que tu aplicación debe recuperar después del ciclo de servicio.

## Reinicia y recupera la misma ejecución

Reinicia los dos servicios, espera a sus comprobaciones y solicita la sesión guardada:

```bash
ekcompose restart api web
ekcompose up -d --no-build --pull never --wait

curl --fail-with-body --silent --show-error \
  "$EXECKERNEL_BASE_URL/execkernel/session/resume" \
  --header "@$OPS_DIR/auth.header" \
  --header 'Content-Type: application/json' \
  --data "{\"session_id\":\"$SESSION_ID\"}" \
  --output "$OPS_DIR/recovered.json"

python3 -m json.tool "$OPS_DIR/recovered.json"
```

La respuesta recuperada tiene el mismo `session_id`, el nodo `2` y un payload terminal. `resume` lee la posición guardada y reconstruye su presentación; no vuelve a tomar la arista `10`. La base de datos se ha conservado porque está en el volumen. El token y el catálogo siguen correspondiéndose con la configuración del servicio en ejecución.

Una comprobación de estado correcta por sí sola no demuestra que esta ejecución concreta pueda recuperarse. Una sesión caducada o una identidad de grafo cambiada pueden impedir su recuperación aunque el servicio funcione. Conserva la comprobación de una sesión conocida junto a la del estado del despliegue en tu procedimiento de entrega.

## Actualiza el servicio y conserva una vía de recuperación

Antes de sustituir un despliegue de producción, obtén una copia consistente de la base de datos y restáurala en otra instancia mediante el [procedimiento de copia y recuperación](https://docs.execkernel.org/es/production/sqlite-backup-recovery-health/). Ese ejercicio comprueba conjuntamente la base de datos, el catálogo correspondiente y una sesión conocida. Conserva los identificadores de las imágenes actuales, el catálogo, la configuración y la copia como un mismo conjunto de recuperación.

Tras seleccionar la revisión candidata de la API, construye sus dos imágenes con etiquetas locales distintas:

```bash
EXECKERNEL_API_IMAGE=execkernel-api:candidate \
EXECKERNEL_WEB_IMAGE=execkernel-web:candidate \
  ./deploy/build-local.sh ../execkernel
```

Antes de sustituir el servicio activo, utiliza los identificadores de esas imágenes candidatas en un ensayo de restauración separado y comprueba su base de datos, estado y sesión conocida. Durante la prueba, cambia únicamente el archivo de entorno copiado para ese ensayo. Cuando la candidata pase las comprobaciones, conserva la configuración anterior y selecciona las nuevas imágenes para el despliegue:

```bash
cp "$OPS_DIR/deployment.env" "$OPS_DIR/deployment.previous.env"
python3 - <<'PY'
import os, subprocess
from pathlib import Path
p = Path(os.environ["OPS_DIR"]) / "deployment.env"
settings = dict(line.split("=", 1) for line in p.read_text().splitlines())
for key, tag in [("EXECKERNEL_API_IMAGE", "execkernel-api:candidate"),
                 ("EXECKERNEL_WEB_IMAGE", "execkernel-web:candidate")]:
    settings[key] = subprocess.check_output(
        ["docker", "image", "inspect", tag, "--format", "{{.Id}}"], text=True
    ).strip()
p.write_text("".join(f"{key}={value}\n" for key, value in settings.items()))
PY

ekcompose up -d --no-build --pull never --wait
```

Sustituir contenedores puede interrumpir peticiones. Coordina el cambio con tu aplicación y conserva los identificadores de las sesiones conocidas para que pueda resolver el resultado de una petición que haya quedado incierto.

El arranque puede aplicar migraciones de base de datos. Por tanto, restaurar sólo las imágenes anteriores no es un procedimiento general de rollback: la base de datos y el catálogo también deben ser compatibles. La [guía de migraciones y rollback](https://docs.execkernel.org/es/state/migrations-rollback/) desarrolla esta decisión: prepara y valida el estado guardado adecuado para la versión a la que vas a volver.

Para detener este proyecto conservando su volumen de sesiones:

```bash
ekcompose down
```

Utiliza el mismo nombre de proyecto y la misma configuración al volver a arrancarlo. Eliminar el volumen, incluido mediante `down -v`, elimina la base de datos guardada; cambiar el nombre del proyecto selecciona el volumen de otro proyecto.

Para que una aplicación acceda de forma remota, sitúa el punto de entrada HTTP detrás de tu proxy TLS o de una red privada cifrada. El servicio Nginx suministrado escucha HTTP y no termina TLS. Mantén FPM privado y aplica las decisiones de token, catálogo y límites de peticiones de [Configuración, acceso y límites de peticiones de la API](https://docs.execkernel.org/es/production/api-config-access-rate-limits/).
