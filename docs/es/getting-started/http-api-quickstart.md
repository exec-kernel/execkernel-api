---
title: "Inicio rápido con la API HTTP"
description: "Ejecuta la API con Docker y controla una sesión con curl."
---

La API HTTP ejecuta el motor como un servicio independiente. Es la opción adecuada si tu aplicación no está escrita en PHP o si varias aplicaciones comparten los mismos procesos. El servicio carga los grafos y almacena las sesiones; tu aplicación solo envía las elecciones.

Para ejecutar la API necesitas Docker y Docker Compose. No es necesario instalar PHP localmente ni clonar los repositorios.

Este inicio rápido utiliza `openssl` para generar un token de la API y `curl` para enviar peticiones HTTP.

## Preparar el servicio

Crea un directorio para el proyecto:

```bash
mkdir execkernel-tutorial
cd execkernel-tutorial
mkdir graphs
chmod 755 graphs
```

Guarda estos dos archivos:

- [compose.yaml](https://docs.execkernel.org/examples/getting-started/compose.yaml) en el directorio del proyecto.
- [delivery-options.json](https://docs.execkernel.org/examples/getting-started/delivery-options.json) en `graphs/`. Es la definición de [Tu primer grafo](https://docs.execkernel.org/es/getting-started/first-graph/).

El archivo Compose utiliza las imágenes versionadas `execkernel/api:{{API_VERSION}}` y `execkernel/web:{{API_VERSION}}`, una red privada para el backend y un volumen con nombre para SQLite. De forma predeterminada, el punto de entrada HTTP solo escucha en la interfaz de loopback. Mantén las versiones de las imágenes alineadas con la versión de la API que quieras ejecutar.

Crea un token para el servicio y comprueba que los archivos del grafo y del token se puedan leer desde los contenedores que se ejecutan sin privilegios de root:

```bash
chmod 644 graphs/delivery-options.json
mkdir -p .secrets
chmod 700 .secrets
(umask 077; test -e .secrets/api-token || openssl rand -hex 32 > .secrets/api-token)
chmod 444 .secrets/api-token
```

El contenedor puede leer el archivo del token; su directorio en el host restringe el acceso. Mantén el token fuera de Git y del código que se ejecuta en el navegador.

## Arrancar el servicio

```bash
docker compose pull
docker compose up -d --no-build --wait

export EXECKERNEL_BASE_URL=http://127.0.0.1:4320
export EXECKERNEL_API_TOKEN="$(cat .secrets/api-token)"
curl --fail --silent --show-error "$EXECKERNEL_BASE_URL/healthz"
```

Una respuesta que contenga `"status":"ok"` indica que el servicio está preparado. Las peticiones a la API necesitan el token Bearer; la comprobación de salud del servicio no lo necesita.

## Iniciar una sesión

Empezamos con la entrega a domicilio no disponible para ver cómo se representa una opción bloqueada:

```bash
curl --silent --show-error "$EXECKERNEL_BASE_URL/execkernel/session/start" \
  -H "Authorization: Bearer $EXECKERNEL_API_TOKEN" \
  -H "Content-Type: application/json" \
  -d '{"flow":"delivery-options","lang":"en","context":{"delivery_available":false}}'
```

La respuesta contiene un `session_id` que debes conservar, el estado de la ejecución (`state`) y un `payload` con el título y las opciones que debes mostrar. La arista `20` aparece con `"availability":"blocked"`. Guarda el identificador para las siguientes llamadas:

```bash
SESSION_ID=paste-the-session-id-here
```

## Elegir una opción

Envía el identificador de sesión y la arista que ha elegido el cliente, en este caso la recogida:

```bash
curl --silent --show-error "$EXECKERNEL_BASE_URL/execkernel/session/next" \
  -H "Authorization: Bearer $EXECKERNEL_API_TOKEN" \
  -H "Content-Type: application/json" \
  -d "{\"session_id\":\"$SESSION_ID\",\"edge_id\":10}"
```

El estado pasa al nodo `2` y el payload pasa a ser `terminal`, con el mensaje que debes mostrar. Si hubieras solicitado la arista `20` desde el nodo `1` con la entrega no disponible, la API habría rechazado la elección con HTTP 403 (respuesta abreviada):

```json
{"error":{"code":"EK-SEC-NAV-002","message":"Edge blocked by security conditions."}}
```

Utiliza `error.code` para identificar un rechazo en lugar de comparar su texto de diagnóstico. La respuesta también incluye un identificador de traza.

## Volver más tarde

Una petición posterior puede recuperar la sesión utilizando solo su identificador, siempre que no haya caducado (24 horas de forma predeterminada):

```bash
curl --silent --show-error "$EXECKERNEL_BASE_URL/execkernel/session/resume" \
  -H "Authorization: Bearer $EXECKERNEL_API_TOKEN" \
  -H "Content-Type: application/json" \
  -d "{\"session_id\":\"$SESSION_ID\"}"
```

## Si algo falla

| Síntoma | Qué comprobar |
| --- | --- |
| El contenedor no arranca | `docker compose logs api web`; comprueba que el token y el archivo del grafo se puedan leer |
| `401` | El token coincide con `.secrets/api-token` |
| `EK-API-004` | El archivo está en el directorio montado y `flow` coincide con `graph_code` |
| Puerto en uso | Establece `EXECKERNEL_PORT` y actualiza la URL base |

Para detener el servicio, ejecuta `docker compose down`. El volumen de sesiones se conserva; no utilices `down -v` si quieres mantenerlo. Con el servicio en ejecución, prueba el cliente [PHP](https://docs.execkernel.org/es/getting-started/remote-php-quickstart/) o [JavaScript](https://docs.execkernel.org/es/getting-started/javascript-typescript-quickstart/).
