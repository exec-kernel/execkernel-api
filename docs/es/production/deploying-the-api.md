---
title: "Desplegar la API HTTP"
description: "Ejecuta la API con Docker Compose, configura el acceso y entiende qué rechaza cada capa."
---

El [inicio rápido con la API HTTP](https://docs.execkernel.org/es/getting-started/http-api-quickstart/) arranca un servicio a partir de las imágenes publicadas. Aquí reutilizamos ese despliegue para configurar el acceso, conservar los datos y entender qué capa gestiona una petición.

## Qué se despliega

| Componente | Función | Qué debe conservarse al actualizar |
| --- | --- | --- |
| `web` (Nginx) | Recibe HTTP y aplica límites de frecuencia y tamaño | Su configuración |
| `api` (PHP-FPM) | Ejecuta el motor | Su imagen |
| Volumen `sessions` | Base de datos SQLite | **Sí, y realiza copias de seguridad** |
| Catálogo de grafos | Grafos JSON que la API puede servir | Los grafos utilizados por sesiones activas |
| Archivo del token | La única credencial | Conservado en tu gestor de secretos |

Solo Nginx publica un puerto, en `127.0.0.1:4320` por defecto. Utiliza HTTP sin cifrar: para el acceso remoto, sitúalo detrás de tu proxy TLS o de una red privada.

## Preparar el despliegue

Utiliza el [archivo Compose de consumo](https://docs.execkernel.org/examples/getting-started/compose.yaml) y la configuración del token del inicio rápido. Docker y Docker Compose son suficientes para ejecutar el servicio; no es necesario construir las imágenes ni instalar PHP en el host.

Mantén juntas las dos imágenes publicadas:

- `execkernel/api:{{API_VERSION}}`
- `execkernel/web:{{API_VERSION}}`

Una vez preparados el directorio de grafos y el archivo del token, ejecuta:

```bash
docker compose pull
docker compose up -d --no-build --wait
curl --fail http://127.0.0.1:4320/healthz
```

El archivo del token debe ser legible por el usuario sin privilegios de root del contenedor, con acceso restringido a su directorio en el host. Al arrancar, la API comprueba el token, el catálogo y la base de datos, y aplica las migraciones. Si no arranca, consulta `docker compose logs --tail 50 api web`.

## Comprobar que una sesión sobrevive a un reinicio

Una comprobación de salud correcta no demuestra que tus datos persistan. Inicia una sesión con un grafo del catálogo, realiza una elección, anota el `session_id` y después:

```sh
docker compose down
docker compose up -d --no-build --wait
```

Llama a `/execkernel/session/resume` con ese identificador: deberías obtener el mismo nodo en el que estabas.

## Configuración

| Parámetro | Valor predeterminado | Notas |
| --- | --- | --- |
| `EXECKERNEL_API_TOKEN_FILE` | `./.secrets/api-token` | De 32 a 256 caracteres: letras, dígitos, `_`, `-` |
| `EXECKERNEL_SESSION_TTL_SECONDS` | `86400` | Entero positivo |
| `EXECKERNEL_BIND`, `EXECKERNEL_PORT` | `127.0.0.1`, `4320` | Extremo del puerto en el host |
| `EXECKERNEL_API_IMAGE`, `EXECKERNEL_WEB_IMAGE` | Etiquetas de API y web indicadas arriba | Selecciona la pareja de imágenes publicadas compatibles |
| `EXECKERNEL_DEMO_UI` | `0` | Establece `1` solo si quieres exponer la interfaz de demostración |

Dentro del contenedor, la base de datos es `/var/lib/execkernel/sessions.sqlite` y los grafos se leen de `/app/resources/graphs`. Compose fija ambas rutas, así que exportar las variables en el host no las cambia.

El Compose de consumo monta tu directorio de confianza `./graphs/` en modo de solo lectura. Añade o sustituye archivos allí solo después de revisar sus definiciones. El directorio del host debe existir y su contenido debe poder ser leído por el usuario de la API.

Se carga cada archivo `*.json` del directorio y necesita un `graph_code` y un `graph_id` únicos. Un archivo inválido puede impedir que arranque la API, así que prueba primero los cambios en una instancia independiente. El catálogo expone una definición activa por código; no coloques dos revisiones con el mismo código en este directorio. Conserva las definiciones de las que dependen las sesiones activas; consulta [versionar grafos](https://docs.execkernel.org/es/guides/versioning/).

El entorno de ejecución también acepta los parámetros opcionales `EXECKERNEL_CUSTOM_RULE_MAX_MS`, `EXECKERNEL_RULE_MAX_MS`, `EXECKERNEL_NAVIGATION_MAX_MS` y `EXECKERNEL_OPERATION_MAX_MS`. Los valores vacíos dejan deshabilitado el límite correspondiente. Consulta [Límites y circuit breakers](https://docs.execkernel.org/es/guides/limits/) para saber qué mide cada límite.

## Acceso

`/healthz` es público. Todo lo que está bajo `/execkernel/` requiere `Authorization: Bearer <token>`; en caso contrario, la respuesta es `401` con `EK-API-003`. La demostración web incluida está deshabilitada por defecto; habilitarla solo expone sus rutas de interfaz estática. No cambia la API protegida, no rellena el catálogo montado ni elimina la persistencia. Utiliza las definiciones de demostración correspondientes si quieres probarla.

Ese token identifica **tu backend**, no a un usuario. Un identificador de sesión tampoco es una credencial. Tu backend debe decidir quién puede utilizar cada sesión antes de llamar a la API, y el token nunca debe llegar a un navegador. Solo hay un token a la vez; para rotarlo, actualiza el archivo y tu cliente, y vuelve a crear los contenedores:

```sh
docker compose up -d --no-build --force-recreate --wait
```

## Límites

| Quién rechaza | Respuesta | Regla |
| --- | --- | --- |
| Nginx | `429 EK-RATE-429`, `Ingress rate limit exceeded.` | 10 peticiones por segundo por IP de conexión, ráfagas de 40 |
| Nginx | `413 EK-INPUT-400` | Cuerpo mayor de 128 KiB |
| API | `401 EK-API-003` | Token |
| API | `400` | JSON inválido, claves duplicadas, contexto que no es un objeto plano de valores escalares |

Detrás de otro proxy, todos los usuarios pueden compartir la IP del proxy y, por tanto, un único límite. Las respuestas no incluyen `Retry-After`. Después de un `429`, reduce la frecuencia y, si no sabes si se ha realizado una escritura, utiliza `resume` antes de intentarlo de nuevo.

El límite de frecuencia HTTP pertenece a Nginx (o a tu propio punto de entrada), no a la aplicación Slim embebida. Es independiente de la política de transiciones de sesión del motor. El despliegue Docker suministrado no expone `/internal/metrics`. En un host personalizado, el registro de métricas es opcional y requiere su propia política de acceso; consulta [Métricas y analítica](https://docs.execkernel.org/es/production/metrics-and-analytics/).

## Construir desde el código fuente (opcional)

Si estás desarrollando la API o personalizando las imágenes, utiliza el [repositorio de código fuente de la API](https://github.com/exec-kernel/execkernel-api) y el checkout de Core compatible identificado por su dependencia exacta de Composer. Su script `deploy/build-local.sh` construye las dos imágenes a partir de ese código. Es un flujo de trabajo independiente, no un requisito para utilizar las imágenes publicadas.

Para probar localmente desde el checkout de la API, con PHP y las dependencias instalados, `deploy/preflight.php` prepara la base de datos y comprueba la configuración; `deploy/runtime.php` es el punto de entrada protegido. El servidor de desarrollo de PHP no sustituye a Nginx en producción. La inicialización independiente de la demostración es opcional.

## Actualizar

Haz primero una copia de seguridad ([copias de seguridad y comprobaciones de salud](backups-and-health.md)), selecciona las nuevas etiquetas de imágenes compatibles y pruébalas sobre una copia restaurada y aislada antes de cambiar el proyecto en servicio. Actualiza juntas las dos imágenes y vuelve a crear los contenedores. Conserva las referencias de las imágenes anteriores y el catálogo de grafos correspondiente junto a la copia. El arranque puede migrar la base de datos, por lo que volver solo a la imagen anterior no es una reversión segura.

`docker compose down` conserva el volumen de sesiones. `docker compose down -v` **lo elimina**.
