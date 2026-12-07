<img src="https://execkernel.org/favicon.svg" alt="Logo de ExecKernel" width="64" height="64">

# ExecKernel API

**Un servicio HTTP para el motor de ejecución de flujos basado en grafos [ExecKernel](https://github.com/exec-kernel/execkernel).**

[Web](https://execkernel.org/es/) · [Documentación](https://docs.execkernel.org/es/) · [Showcase interactivo](https://showcase.execkernel.org/?lang=es) · [English](README.md)

Ejecuta ExecKernel como un servicio independiente cuando tu aplicación no esté escrita en PHP o cuando varias aplicaciones compartan las mismas definiciones de grafos y reglas de ejecución.

La API carga tus grafos, evalúa las transiciones y conserva las sesiones en SQLite. Tu aplicación proporciona contexto y solicita una transición; el servicio devuelve el estado resultante y el contenido del paso actual.

```mermaid
flowchart LR
    Client["Tu backend"] -->|HTTP + token Bearer| Web["Nginx"]
    Web --> API["PHP-FPM / ExecKernel"]
    Graphs["Catálogo de grafos"] --> API
    API --> DB[("Sesiones SQLite")]
```

## Inicio rápido con Docker

Requisitos: Docker con Compose, una terminal, curl y OpenSSL. No necesitas PHP, Composer, clonar repositorios ni compilar imágenes.

Crea un directorio para el proyecto y descarga el archivo Compose de consumo y el grafo de ejemplo desde la documentación:

```bash
mkdir execkernel-tutorial
cd execkernel-tutorial
mkdir graphs
chmod 755 graphs
curl -fsSLo compose.yaml https://docs.execkernel.org/examples/getting-started/compose.yaml
curl -fsSLo graphs/delivery-options.json https://docs.execkernel.org/examples/getting-started/delivery-options.json
chmod 644 graphs/delivery-options.json

mkdir -p .secrets
chmod 700 .secrets
(umask 077; test -e .secrets/api-token || openssl rand -hex 32 > .secrets/api-token)
chmod 444 .secrets/api-token
```

El archivo Compose selecciona las imágenes versionadas de [API](https://hub.docker.com/r/execkernel/api) y [web](https://hub.docker.com/r/execkernel/web), monta el catálogo en modo de solo lectura y guarda las sesiones en un volumen con nombre. El usuario sin privilegios del contenedor debe poder leer el token; el directorio privado del host restringe el acceso. Mantenlo fuera de Git y del código del navegador.

Arranca el servicio y comprueba que está preparado:

```bash
docker compose pull
docker compose up -d --no-build --wait

export EXECKERNEL_BASE_URL=http://127.0.0.1:4320
export EXECKERNEL_API_TOKEN="$(cat .secrets/api-token)"
curl -fsS "$EXECKERNEL_BASE_URL/healthz"
```

La respuesta de salud contiene `"status":"ok"`. Solo el contenedor web publica un puerto, ligado a loopback de forma predeterminada. Cambia `EXECKERNEL_PORT` y la URL base conjuntamente si el puerto 4320 está ocupado.

## Controla una sesión

El grafo de ejemplo describe la recogida y la entrega a domicilio. Inicia una ejecución con la entrega no disponible:

```bash
curl -fsS "$EXECKERNEL_BASE_URL/execkernel/session/start" \
  -H "Authorization: Bearer $EXECKERNEL_API_TOKEN" \
  -H "Content-Type: application/json" \
  -d '{"flow":"delivery-options","lang":"en","context":{"delivery_available":false}}'
```

La respuesta contiene el identificador `session_id`, el estado de ejecución y un payload con el título y las opciones actuales. La recogida (arista 10) está disponible; la entrega a domicilio (arista 20) está bloqueada. El grafo de este tutorial contiene textos en inglés.

Copia el identificador de sesión devuelto y selecciona la recogida:

```bash
SESSION_ID=paste-the-session-id-here
curl -fsS "$EXECKERNEL_BASE_URL/execkernel/session/next" \
  -H "Authorization: Bearer $EXECKERNEL_API_TOKEN" \
  -H "Content-Type: application/json" \
  -d "{\"session_id\":\"$SESSION_ID\",\"edge_id\":10}"
```

La sesión alcanza el nodo terminal 2 y el payload contiene el mensaje de recogida. El motor rechaza la arista 20 desde el paso inicial con HTTP 403 y código `EK-SEC-NAV-002` mientras la entrega no esté disponible.

Recupera la sesión más tarde (su tiempo de vida predeterminado es de 24 horas):

```bash
curl -fsS "$EXECKERNEL_BASE_URL/execkernel/session/resume" \
  -H "Authorization: Bearer $EXECKERNEL_API_TOKEN" \
  -H "Content-Type: application/json" \
  -d "{\"session_id\":\"$SESSION_ID\"}"
```

Para detener el servicio, ejecuta `docker compose down`. El volumen SQLite se conserva; `down -v` lo elimina.

Consulta el [inicio rápido completo de la API HTTP](https://docs.execkernel.org/es/getting-started/http-api-quickstart/) para conocer el grafo, los detalles de las respuestas y la resolución de problemas.

## Integra el servicio con tu aplicación

| Quiero... | Empieza aquí |
| --- | --- |
| Acceder al servicio desde PHP | [Inicio rápido de PHP remoto](https://docs.execkernel.org/es/getting-started/remote-php-quickstart/) |
| Acceder desde JavaScript o TypeScript | [Inicio rápido de JavaScript y TypeScript](https://docs.execkernel.org/es/getting-started/javascript-typescript-quickstart/) |
| Utilizar HTTP directamente | [Referencia de endpoints](https://docs.execkernel.org/es/reference/http-api-endpoints/) |
| Ejecutar un despliegue en producción | [Despliegue de la API](https://docs.execkernel.org/es/production/deploying-the-api/) |
| Conservar datos y configurar el acceso | [Copias y salud](https://docs.execkernel.org/es/production/backups-and-health/) · [Seguridad](https://docs.execkernel.org/es/production/security/) |

El cliente PHP está incluido en [execkernel/execkernel](https://packagist.org/packages/execkernel/execkernel). El cliente JavaScript y TypeScript está disponible como [@execkernel/sdk](https://www.npmjs.com/package/@execkernel/sdk).

La API HTTP permite inspeccionar grafos, crear sesiones, realizar transiciones, consultar el estado, reanudar y eliminar sesiones. El contexto HTTP es un objeto plano con claves de texto y valores escalares (cadenas, booleanos y números finitos).

## Límites del despliegue

- El despliegue incluido utiliza una única instancia de API con sesiones persistidas en SQLite, entrada Nginx y PHP-FPM.
- El token del despliegue autentica tu backend, no a tus usuarios. Tu aplicación debe controlar la autorización de usuarios, proporcionar contexto fiable y realizar las operaciones de negocio.
- Mantén el token en el servidor. Para acceso remoto, utiliza una red privada de confianza o una entrada TLS.
- La demo web está desactivada por defecto. Establece `EXECKERNEL_DEMO_UI=1` solo si quieres exponer su interfaz estática y has montado los grafos de demo adecuados. Utiliza el runtime protegido y persistente. Consulta la [guía de despliegue](https://docs.execkernel.org/es/production/deploying-the-api/).

## Compilar desde fuentes (opcional)

Este camino sirve para desarrollar o personalizar la API, no para ejecutar las imágenes publicadas.

Con Git, Docker/Compose, Bash, Python 3 y OpenSSL, coloca copias compatibles de la API y del [Core](https://github.com/exec-kernel/execkernel) en directorios hermanos. Desde el checkout de la API:

```bash
export EXECKERNEL_API_IMAGE=execkernel-api:local
export EXECKERNEL_WEB_IMAGE=execkernel-web:local
export EXECKERNEL_PORT=14320

mkdir -p .secrets
chmod 700 .secrets
(umask 077; test -e .secrets/api-token || openssl rand -hex 32 > .secrets/api-token)
chmod 444 .secrets/api-token
# Archivo vacío para la configuración Compose de este build local.
(umask 077; test -e .secrets/composer-auth.json || printf '{}\n' > .secrets/composer-auth.json)

bash deploy/build-local.sh ../execkernel
docker compose -p execkernel-source-example up -d --no-build --wait
python3 examples/http-quickstart.py
# Terminal node: 2
docker compose -p execkernel-source-example down
```

El script de compilación necesita el commit exacto del Core fijado en el lock de Composer de la API. El [ejemplo HTTP incluido](examples/http-quickstart.py) utiliza el [grafo demo](resources/graphs/demo.json) del despliegue del repositorio, no el grafo de entrega anterior. La demo independiente en memoria de `public/index.php` requiere `EXECKERNEL_DEMO_BOOTSTRAP=1` y no es el runtime Docker.

## Estado y licencia

Versión: v0.2.0. ExecKernel está en desarrollo público (0.x); las versiones minor pueden introducir cambios incompatibles deliberados. Las comprobaciones de PHP 8.2/8.3, integración HTTP y despliegue aislado se ejecutan en CI.

[Historial de cambios](CHANGELOG.md) · [Licencia MIT](LICENSE) · [Avisos de terceros](THIRD_PARTY_NOTICES.md) · [Issues](https://github.com/exec-kernel/execkernel-api/issues)
