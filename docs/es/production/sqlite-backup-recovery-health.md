---
title: "SQLite: copias de seguridad, recuperación y comprobaciones de estado"
description: "Crea una copia SQLite consistente, restáurala en un despliegue separado de la API y comprueba la integridad, el estado del servicio y una sesión conocida."
---

Una copia de seguridad útil debe permitir que tu aplicación recupere una ejecución guardada. Para la API con almacenamiento SQLite, eso exige conservar una base de datos consistente y el catálogo de grafos y la versión del servicio compatibles que permiten interpretarla. Copiar un archivo es sólo el principio de esa comprobación: el servicio restaurado debe abrir la base de datos y devolver el estado esperado de una sesión conocida.

Este procedimiento utiliza el servicio Nginx y PHP-FPM separado de [Despliegue con Docker](https://docs.execkernel.org/es/production/docker-deployment/), con un volumen `sessions` y una ejecución conocida de `demo-flow` guardada en el nodo `2`. Esa guía define `OPS_DIR`, `ekcompose` y el archivo privado de cabecera de curl. Para otra instalación, sustituye el proyecto, la configuración y la sesión conocida por los suyos, manteniendo la copia y los datos restaurados separados de la base de datos activa.

La función del almacenamiento es la introducida en [Almacenes de sesiones](https://docs.execkernel.org/es/state/session-stores/): después de una operación aceptada, el almacén conserva el estado de la ejecución para que una petición posterior pueda recuperarlo. Aquí, [`PdoSessionStore` de la API](https://github.com/exec-kernel/execkernel-api/blob/8dda949b3cb0cc5c3df2756d55fe3f3d7d343b4c/src/Infrastructure/Session/PdoSessionStore.php) escribe ese estado y su idioma en SQLite.

## Conserva la base de datos y lo necesario para interpretarla

| Elemento | Qué conserva | Cómo lo trata este procedimiento |
| --- | --- | --- |
| `sessions.sqlite` | Sesiones, contexto e historial serializados, marcas temporales, versiones de escritura, firmas opcionales y registros de migraciones. | Copia consistente de SQLite a un archivo nuevo. |
| `sessions.sqlite-wal`, `sessions.sqlite-shm` durante la ejecución | Archivos de trabajo del modo WAL de SQLite. | Deja que SQLite los lea mediante su API de copia; no los copies de forma independiente. |
| Catálogo de grafos configurado | Definiciones e identidades necesarias para cargar las ejecuciones guardadas. | Archiva el catálogo correspondiente mientras se pausan los despliegues y los cambios de catálogo. |
| Versiones de API/motor, identificadores de imágenes y configuración | Código, sumas de verificación de migraciones, rutas y política de duración utilizados con esa base de datos. | Conserva los identificadores de imagen, la revisión de la API, el lock de Composer y el archivo de entorno del despliegue junto a la copia. |
| Credencial del servicio | Acceso a la API restaurada. | Recupérala mediante tu gestión de secretos o configura una credencial nueva. |

Un snapshot de sesión no es la definición del grafo. La API vuelve a cargar esa definición al recuperar una ejecución. Conserva estables las identidades del catálogo y no des por hecho que cualquier imagen o revisión de grafo posterior puede interpretar una base de datos anterior.

El despliegue activa el registro anticipado de escritura de SQLite, **write-ahead logging** o WAL. Puede haber cambios confirmados todavía en `sessions.sqlite-wal`, en lugar de en el archivo principal. Por tanto, copiar sólo un `sessions.sqlite` activo mediante una copia de archivos puede omitir estado confirmado. Copiar el archivo principal y el WAL en momentos distintos tampoco produce una copia consistente. Utiliza la operación de copia de SQLite, que lee la base de datos confirmada a través del propio SQLite. La [documentación de WAL de SQLite](https://sqlite.org/wal.html) explica por qué el archivo principal no basta durante la ejecución.

![El servicio activo escribe una base de datos y su WAL. La operación de copia de SQLite produce un snapshot consistente separado. Otra instancia de la API abre los datos restaurados y comprueba la integridad de la base de datos, el estado del servicio y la sesión guardada.](../../assets/production/cards-08/sqlite-recovery-es.svg)

Mantén privadas las copias: la base de datos contiene contexto de la aplicación e historial de ejecución. La copia local del ensayo que crean los siguientes comandos debe trasladarse además al almacenamiento duradero y a la política de retención que elijas para el servicio. Una copia en el mismo host no protege contra la pérdida de ese host.

## Crea una copia consistente con el soporte SQLite de PHP

La imagen de la API incluye la extensión `SQLite3` de PHP. El [ejemplo completo de copia](https://docs.execkernel.org/examples/production/sqlite-backup.php) utiliza su método [`SQLite3::backup()`](https://www.php.net/manual/en/sqlite3.backup.php); es un script para quien opera el servicio, no un comando CLI de ExecKernel.

La operación central abre el origen activo en modo de sólo lectura y un destino nuevo y separado:

```php
$source = new SQLite3($sourcePath, SQLITE3_OPEN_READONLY);
$snapshot = new SQLite3($snapshotPath, SQLITE3_OPEN_READWRITE | SQLITE3_OPEN_CREATE);
if (!$source->backup($snapshot)) {
    throw new RuntimeException('SQLite backup did not complete.');
}
```

El método de copia lee la base de datos de origen de forma consistente, incluidas las páginas confirmadas a las que se accede mediante WAL. No combina tres archivos copiados de manera independiente. El script completo rechaza un destino existente, aplica un tiempo de espera ante bloqueos, comprueba el resultado de la copia y valida el snapshot con `PRAGMA integrity_check`. Después cambia el destino a modo de journal `DELETE` y cierra ambas conexiones antes de calcular el hash del archivo que se va a exportar. Así produce un snapshot terminado sin un WAL de destino pendiente.

Descarga el script en el directorio privado de operaciones y ejecútalo como el usuario habitual del contenedor de la API. El destino temporal está en el volumen escribible de sesiones; la base de datos en ejecución sigue siendo el origen:

```bash
set -euo pipefail
curl --fail --location --silent --show-error \
  https://docs.execkernel.org/examples/production/sqlite-backup.php \
  --output "$OPS_DIR/sqlite-backup.php"

BACKUP_LABEL="$(date -u +%Y%m%dT%H%M%SZ)"
export BACKUP_DIR="$OPS_DIR/backups/$BACKUP_LABEL"
SNAPSHOT_IN_CONTAINER="/var/lib/execkernel/backup-$BACKUP_LABEL.sqlite"
mkdir -p "$BACKUP_DIR"
chmod 700 "$BACKUP_DIR"

ekcompose exec -T api php /dev/stdin \
  /var/lib/execkernel/sessions.sqlite "$SNAPSHOT_IN_CONTAINER" \
  < "$OPS_DIR/sqlite-backup.php" > "$BACKUP_DIR/report.json"

ekcompose cp "api:$SNAPSHOT_IN_CONTAINER" "$BACKUP_DIR/sessions.sqlite"
chmod 600 "$BACKUP_DIR/sessions.sqlite"
```

El informe contiene `integrity_check: "ok"`, los recuentos de sesiones y migraciones y el SHA-256 del snapshot. Un fallo termina con un código distinto de cero; no exportes un archivo parcial como si la copia hubiera sido correcta. Si la operación falla por contención o problemas de almacenamiento, diagnostica la causa y repite con un nombre de destino nuevo después de resolverla.

Comprueba los bytes exportados frente al hash calculado después de que SQLite cerrase el snapshot:

```bash
python3 - <<'PY'
import hashlib, json, os
from pathlib import Path
backup = Path(os.environ["BACKUP_DIR"])
report = json.loads((backup / "report.json").read_text())
actual = hashlib.sha256((backup / "sessions.sqlite").read_bytes()).hexdigest()
if actual != report["sha256"]:
    raise SystemExit("Exported snapshot hash does not match")
print("Snapshot integrity and exported hash verified")
PY
```

Pausa los despliegues de catálogo y configuración mientras recoges los archivos correspondientes. Los siguientes comandos utilizan el catálogo por defecto del checkout del código de la imagen. Si tu servicio monta otro catálogo, asigna a `GRAPH_SOURCE` ese directorio real:

```bash
GRAPH_SOURCE="$PWD/resources/graphs"
tar -C "$GRAPH_SOURCE" -czf "$BACKUP_DIR/graphs.tar.gz" .
git rev-parse HEAD > "$BACKUP_DIR/api-revision.txt"
cp composer.lock "$BACKUP_DIR/api-composer.lock"
cp "$OPS_DIR/deployment.env" "$BACKUP_DIR/deployment.env"
chmod 600 "$BACKUP_DIR/"*

ekcompose exec -T api rm "$SNAPSHOT_IN_CONTAINER"
```

El archivo de entorno registra los identificadores de imagen y la ruta del archivo del token, no su contenido. Mantén disponibles las imágenes necesarias con independencia de sus etiquetas locales. Conserva también los archivos adicionales de Compose que utilice tu instalación. La copia de SQLite es consistente para la base de datos; no incluye las ediciones concurrentes de grafos o configuración en la misma transacción.

## Restaura en otros datos antes de arrancar PHP

Utiliza un nombre de proyecto y un puerto libres. El ensayo siguiente restaura en el proyecto `execkernel-restore-check`, en `127.0.0.1:4322`, con otro volumen de sesiones. Mantén las mismas imágenes compatibles registradas con la copia y recupera el catálogo archivado en un directorio nuevo:

```bash
export RESTORE_DIR="$OPS_DIR/restore-$BACKUP_LABEL"
mkdir -p "$RESTORE_DIR/graphs"
chmod 700 "$RESTORE_DIR"
tar -xzf "$BACKUP_DIR/graphs.tar.gz" -C "$RESTORE_DIR/graphs"
chmod 755 "$RESTORE_DIR/graphs"
chmod 644 "$RESTORE_DIR/graphs/"*.json

python3 - <<'PY'
import os
from pathlib import Path
source = Path(os.environ["BACKUP_DIR"]) / "deployment.env"
settings = dict(line.split("=", 1) for line in source.read_text().splitlines())
settings["EXECKERNEL_BIND"] = "127.0.0.1"
settings["EXECKERNEL_PORT"] = "4322"
target = Path(os.environ["RESTORE_DIR"]) / "restore.env"
target.write_text("".join(f"{key}={value}\n" for key, value in settings.items()))
target.chmod(0o600)
PY

export EXECKERNEL_GRAPH_HOST_DIR="$RESTORE_DIR/graphs"
restorecompose() {
  docker compose --env-file "$RESTORE_DIR/restore.env" \
    -p execkernel-restore-check \
    -f compose.yaml -f deploy/compose.graphs.yaml "$@"
}
```

El archivo de token al que apunta `restore.env` debe seguir disponible y ser legible. Este ensayo local puede reutilizar el archivo privado existente. En una recuperación ante un desastre, recupéralo mediante tu gestión de secretos o configura un token nuevo y actualiza la aplicación que llama al servicio. El token del servicio es una credencial de acceso, no una clave de cifrado de SQLite.

Introduce la copia en el volumen nuevo antes de ejecutar el punto de entrada normal. Este comando utiliza el usuario habitual de la imagen, rechaza un directorio de destino que no esté vacío y omite el arranque sólo para realizar la copia:

```bash
restorecompose run --rm --no-deps --entrypoint sh api -eu -c '
  entries="$(ls -A /var/lib/execkernel)"
  test -z "$entries"
  umask 077
  cat > /var/lib/execkernel/sessions.sqlite
' < "$BACKUP_DIR/sessions.sqlite"

restorecompose up -d --no-build --pull never --wait
```

No ejecutes este paso sobre el volumen de un servicio existente. La comprobación de directorio vacío también impide mezclar un archivo principal restaurado con archivos WAL antiguos. En el arranque normal, la comprobación previa valida el catálogo, abre la base de datos restaurada, comprueba las migraciones y vuelve a activar WAL para el funcionamiento del servicio.

## Comprueba la base de datos, el servicio y la ejecución

Realiza tres comprobaciones distintas; cada una responde a una pregunta de recuperación diferente.

**1. ¿Puede SQLite leer la base de datos restaurada y coincide su esquema con esta API?** Ejecuta una comprobación de base de datos dentro del contenedor restaurado de la API:

```bash
restorecompose exec -T api php -r '
  require "/app/vendor/autoload.php";
  $pdo = ExecKernelApi\Infrastructure\Deployment\SqliteDatabase::connect(
      "/var/lib/execkernel/sessions.sqlite"
  );
  ExecKernelApi\Infrastructure\Deployment\SqliteDatabase::assertReady(
      $pdo, "/app/database/migrations"
  );
  echo json_encode([
      "schema_ready" => true,
      "integrity_check" => $pdo->query("PRAGMA integrity_check")->fetchAll(PDO::FETCH_COLUMN)
  ], JSON_THROW_ON_ERROR), PHP_EOL;
'
```

El resultado esperado es `{"schema_ready":true,"integrity_check":["ok"]}`. [`assertReady()`](https://github.com/exec-kernel/execkernel-api/blob/8dda949b3cb0cc5c3df2756d55fe3f3d7d343b4c/src/Infrastructure/Deployment/SqliteDatabase.php) comprueba las columnas de sesión requeridas y el registro de migraciones frente a los archivos SQL de la imagen, incluidas sus sumas de verificación. Un resultado de integridad por sí solo no demuestra que la base de datos corresponda a la versión esperada de la API.

**2. ¿Puede el servicio HTTP desplegado inicializar sus dependencias?**

```bash
curl --fail --silent --show-error http://127.0.0.1:4322/healthz
```

Espera HTTP `200` y `"status":"ok"`. La petición pasa por Nginx y PHP, con las comprobaciones de base de datos y esquema del runtime y la validación del catálogo. No ejecuta `PRAGMA integrity_check`, no comprueba todas las sesiones guardadas ni demuestra que vaya a poder escribirse una nueva sesión.

**3. ¿Puede tu aplicación recuperar la ejecución conocida?** La guía de despliegue guardó `confirmed.json` después de elegir la arista `10` de `demo-flow`. Recupera ese identificador desde la instancia restaurada:

```bash
SESSION_ID="$(python3 -c \
  'import json,sys; print(json.load(open(sys.argv[1]))["session_id"])' \
  "$OPS_DIR/confirmed.json")"

curl --fail-with-body --silent --show-error \
  http://127.0.0.1:4322/execkernel/session/resume \
  --header "@$OPS_DIR/auth.header" \
  --header 'Content-Type: application/json' \
  --data "{\"session_id\":\"$SESSION_ID\"}" \
  --output "$RESTORE_DIR/recovered.json"

python3 -m json.tool "$RESTORE_DIR/recovered.json"
```

La respuesta debe contener el mismo identificador de sesión, `state.current_node: 2` y `payload.type: "terminal"`. La comprobación correcta conecta el almacenamiento con el comportamiento de la aplicación: el servicio restaurado puede devolver la pantalla correspondiente a la elección confirmada sin ejecutarla de nuevo.

La sesión utilizada para esta comprobación debe haberse guardado antes de iniciar la copia y seguir dentro de su duración configurada. Conserva su posición esperada con el registro de recuperación. Los datos escritos después del snapshot quedan fuera de esa copia; compara la antigüedad del punto recuperado y el tiempo que requiere este ejercicio con los requisitos de tu servicio.

## Interpreta una recuperación que no funciona

| Observación | Qué comprobar a continuación |
| --- | --- |
| El contenedor de la API no arranca o `/healthz` devuelve `503`. | Lectura del token, permisos del directorio de base de datos, registro de migraciones y validación del catálogo; consulta `restorecompose logs --tail 50 api web`. |
| La comprobación de integridad informa de un error. | Conserva el snapshot fallido para diagnosticarlo y prueba otra copia validada. Un puerto disponible no repara una base de datos corrupta. |
| `/healthz` responde `200`, pero la sesión conocida devuelve `404 / EK-SESSION-001` con `Session not found.` | Confirma el identificador y la fecha de la copia; después comprueba si la sesión se eliminó o caducó. |
| Una ejecución guardada no puede cargar su grafo. | Comprueba que el catálogo restaurado contenga la identidad y la definición de grafo compatibles utilizadas por esa ejecución. |
| La posición restaurada es anterior a la esperada. | Compara la confirmación de la operación esperada con el momento de captura del snapshot; las escrituras posteriores no están incluidas. |

La restauración conserva las marcas temporales de la sesión. La duración configurada en el almacén utiliza la más reciente entre `updated_at` y `last_transition_at`; restaurar una copia no reinicia ese reloj. Cargar un registro caducado puede eliminarlo y devolver que no se ha encontrado. Es el comportamiento de caducidad del almacén, no una tarea de limpieza programada, y eliminar sesiones caducadas no sustituye las copias de seguridad.

Después de registrar los identificadores de imagen del ensayo, el hash de la copia, el resultado de estado y el resultado de la sesión conocida, detén sus servicios separados:

```bash
restorecompose down
```

El volumen restaurado se conserva hasta que lo elimines expresamente según tu política de retención de ensayos. El despliegue de origen sigue utilizando su volumen original. Mantén esa separación al probar otros snapshots o una versión candidata de la API; recuperar una copia correctamente no demuestra compatibilidad con todas las versiones futuras.
