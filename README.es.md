# ExecKernel API

[English](README.md)

**Un servicio HTTP opcional para [ExecKernel](https://github.com/exec-kernel/execkernel).**

Expone el motor de ejecución basado en grafos a clientes remotos de PHP y JavaScript. El servicio utiliza Slim, PHP y sesiones persistidas en SQLite.

Permite inspeccionar grafos, crear sesiones, realizar transiciones controladas, consultar el estado, reanudar y eliminar sesiones. La configuración Docker incluida utiliza Nginx y PHP-FPM, con un token de acceso al despliegue y escucha en loopback por defecto.

## Inicio rápido

Requisitos: Git, Docker con Compose, Bash y Python 3. Para construir el servicio desde el código fuente, coloca copias de `execkernel` y `execkernel-api` en directorios hermanos.

Desde la raíz del repositorio de la API, con el puerto 14320 disponible:

```bash
export EXECKERNEL_API_IMAGE=execkernel-api:quickstart
export EXECKERNEL_WEB_IMAGE=execkernel-web:quickstart
export EXECKERNEL_PORT=14320

mkdir -m 700 .secrets
python3 -c 'import secrets; print(secrets.token_hex(32))' > .secrets/api-token
chmod 444 .secrets/api-token
printf '{}\n' > .secrets/composer-auth.json

bash deploy/build-local.sh ../execkernel
docker compose -p execkernel-quickstart up -d --no-build --wait
python3 examples/http-quickstart.py
# Terminal node: 2
```

La construcción utiliza el commit exacto del motor fijado en el lock de Composer. Ese commit debe existir en el historial Git de la copia de `execkernel` situada en el directorio hermano. El [ejemplo HTTP](examples/http-quickstart.py) inicia el [grafo incluido](resources/graphs/demo.json), elige una transición, reanuda la sesión terminal y la elimina.

El token se genera localmente y se monta como secreto; nunca lo incluyas en Git. Detén esta demo con:

```bash
docker compose -p execkernel-quickstart down
```

El volumen SQLite se conserva. Añade `-v` solo si quieres eliminar los datos de esta demo.

## Demos opcionales

La demo web de Docker está desactivada por defecto. Para habilitarla, configura `EXECKERNEL_DEMO_UI=1` en el servicio web. La interfaz en `/` utiliza la misma API protegida por token y con persistencia SQLite; no cambia el runtime. Vuelve a establecer `0` y recrea el contenedor web para desactivarla.

El archivo `public/index.php` del checkout es un ejemplo independiente en memoria, solo para uso local. Requiere `EXECKERNEL_DEMO_BOOTSTRAP=1` y no es el runtime de Docker. No lo expongas como servicio de producción.

## Documentación

Sigue el [inicio rápido de la API HTTP](docs/es/getting-started/http-api-quickstart.md) para tu primera integración. Consulta [Despliegue con Docker](docs/es/production/docker-deployment.md) para configurar el servicio y la [referencia de endpoints HTTP](docs/es/reference/http-api-endpoints.md) para conocer los contratos de petición y respuesta.

## Integración y estado

El contexto de sesión HTTP es un objeto plano con claves de texto y valores escalares (cadenas, booleanos y números finitos). Se rechazan objetos anidados, listas y valores nulos.

Utiliza el SDK de PHP o JavaScript del [repositorio ExecKernel](https://github.com/exec-kernel/execkernel). La API es un despliegue de instancia única, no un servicio de autorización multi-tenant. Para acceso remoto, utiliza una red privada de confianza o una entrada TLS adecuadamente configurada.

Versión: v0.2.0. Las comprobaciones de PHP 8.2/8.3, integración HTTP y despliegue aislado se ejecutan en CI.

[Licencia MIT](LICENSE) · [Avisos de terceros](THIRD_PARTY_NOTICES.md)
