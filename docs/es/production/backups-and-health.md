---
title: "Copias de seguridad y comprobaciones de salud"
description: "Realiza una copia coherente de SQLite y demuestra que puedes recuperar una sesión a partir de ella."
---

Una copia de seguridad solo es útil si puedes recuperar una sesión guardada a partir de ella. Reutiliza la configuración de Compose de consumo de [Desplegar la API HTTP](deploying-the-api.md), incluido un identificador de sesión conocido y su posición guardada. Restauraremos una copia en un proyecto Compose aislado.

## Qué conservar junto

- La instantánea de la **base de datos**.
- El **catálogo de grafos** que utilizan esas sesiones.
- Las referencias exactas de las imágenes de API y web (y sus digests si se han registrado), la configuración y las versiones de grafos. Si construyes desde el código fuente, conserva también el commit correspondiente y el archivo de bloqueo de dependencias.

El token puede recuperarse de tu gestor de secretos o sustituirse.

## Crear la instantánea

No copies `sessions.sqlite` mientras la API está en ejecución. SQLite funciona en modo WAL, por lo que las escrituras recientes pueden estar en un archivo `-wal` independiente y una copia normal podría omitirlas sin avisar. Utiliza la operación de copia de seguridad de SQLite. Descarga [sqlite-backup.php](https://docs.execkernel.org/examples/production/sqlite-backup.php) junto a tu archivo Compose. Recibe dos rutas absolutas y se niega a sobrescribir el destino. PHP y SQLite ya están disponibles dentro del contenedor de la API:

```sh
test ! -e snapshot.sqlite
umask 077
docker compose exec -T api php /dev/stdin \
  /var/lib/execkernel/sessions.sqlite /var/lib/execkernel/snapshot.sqlite \
  < sqlite-backup.php

docker compose cp api:/var/lib/execkernel/snapshot.sqlite ./snapshot.sqlite
chmod 600 snapshot.sqlite
docker compose exec -T api rm /var/lib/execkernel/snapshot.sqlite
```

Si tiene éxito, imprime `integrity_check`, el número de sesiones y migraciones, y un SHA-256. Después, traslada la copia fuera de esa máquina y mantenla en privado: contiene el contexto y el historial de tus usuarios.

Si utilizas un despliegue sin contenedores, puedes ejecutar el mismo script con PHP y la extensión SQLite3:

```sh
php sqlite-backup.php "$PWD/var/sessions.sqlite" "$PWD/var/snapshot.sqlite"
```

## Restaurar en otro lugar

Utiliza una copia aislada del directorio del proyecto con sus grafos correspondientes, la configuración del token, la pareja de imágenes y la instantánea, y un proyecto Compose y puerto distintos. El ejemplo utiliza un proyecto nuevo llamado `restore-check`. Elige un puerto libre y nunca ejecutes estos comandos contra tu proyecto en servicio. Copia la base de datos en el volumen vacío antes de que arranque la API:

```sh
EXECKERNEL_PORT=4322 docker compose -p restore-check run --rm --no-deps -T --entrypoint sh api -eu -c '
  test -z "$(ls -A /var/lib/execkernel)"
  umask 077
  cat > /var/lib/execkernel/sessions.sqlite
' < snapshot.sqlite

EXECKERNEL_PORT=4322 docker compose -p restore-check up -d --no-build --wait
```

La línea `test` impide mezclar una base de datos restaurada con archivos WAL antiguos. El Compose de consumo utiliza un volumen con nombre cuyo ámbito es el proyecto. Asegúrate de que tu despliegue no lo ha sustituido por un volumen externo compartido o por un montaje directo de la base de datos en servicio. El directorio de grafos debe ser la copia correspondiente, no un catálogo en servicio que vaya cambiando.

## Comprobar la restauración

1. `curl --fail http://127.0.0.1:4322/healthz` responde `"status":"ok"`.
2. Envía al puerto 4322 la petición de recuperación autenticada del [inicio rápido con la API HTTP](../getting-started/http-api-quickstart.md), con el identificador original de sesión y el token del servicio restaurado. Compara el nodo, el contexto y el historial con los datos que habías guardado.
3. Si algo parece incorrecto, ejecuta `PRAGMA integrity_check` sobre la base de datos.

Después, detén solo el proyecto restore-check con `docker compose -p restore-check down`. Si ya no necesitas su volumen de pruebas aislado, añade `-v` de forma deliberada. Nunca elimines el volumen en servicio.

## Qué indican las comprobaciones de salud

`/healthz` comprueba que la API puede abrir la base de datos, que su esquema coincide con las migraciones y que el catálogo de grafos puede validarse. **No** comprueba la integridad de los datos, que una sesión concreta exista ni que una nueva escritura vaya a tener éxito. La comprobación propia del contenedor `api` solo verifica que PHP-FPM está escuchando.

## Cuando falla la recuperación

| Observas | Comprueba |
| --- | --- |
| La API no arranca o `/healthz` devuelve `503` | Archivo del token, permisos, migraciones y archivos de grafos; lee los registros |
| `Session not found.` | El identificador, si existía al crear la instantánea y la caducidad |
| La sesión no puede cargar su grafo | El catálogo que has restaurado |
| Una posición más antigua de la esperada | Las escrituras posteriores a la instantánea no están incluidas |

Restaurar no reinicia los relojes de las sesiones: una sesión cuya antigüedad supera el TTL caduca aunque la copia de seguridad esté bien.
