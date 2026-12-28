# Staging aislado de Core y Presto

Este procedimiento prepara dos instancias sintéticas. No está autorizado aprovisionar el host, abrir puertos, cambiar DNS ni publicar imágenes sin la aprobación específica del responsable. No usar datos ni secretos de producción. Las direcciones propuestas son `core-staging.caonalabs.com` y `presto-staging.caonalabs.com`.

## Antes de instalar

1. Aprobar host, capacidad, costo, registros DNS, contacto ACME, puertos 80/443 y rangos de operadores y de salida del propio host. Confirmar que no comparten servicios, bases, almacenamiento, secretos ni redes de producción. Un cPanel compartido no acredita aislamiento para esta pila Docker.
2. Reservar un host Linux con Docker Engine y Compose v2, disco para dos MariaDB y copias cifradas, reloj sincronizado, salida HTTPS a Stripe y a los registros de imágenes y paquetes. Revisar el firewall. El acceso web normal queda limitado por IP. Solo el webhook Test queda público y exige firma.

Aplicar una política de salida en el host antes de habilitar servicios. Las redes de salida de Compose permiten tráfico externo por defecto. Limitarlo a Stripe Test, los orígenes propios de staging y ACME según el servicio. Bloquear proveedores de mensajería, metadatos de nube y servicios de producción. La descarga de paquetes e imágenes ocurre en la etapa de construcción aprobada.
3. El custodio crea un directorio privado, fuera de Git, con permisos `0700` y archivos `0600`. Copiar los tres ejemplos de `examples/` a `compose.env`, `core.env` y `presto.env`. Crear los cuatro archivos de contraseña de base con nombres `core-db-password`, `core-db-root`, `presto-db-password` y `presto-db-root`. Usar claves de aplicación distintas y secretos aleatorios exclusivos. Inyectar los secretos desde el gestor autorizado sin imprimirlos. Las contraseñas de aplicación deben coincidir con sus respectivos archivos.
4. Configurar la clave restringida `rk_test_` del Sandbox autorizado y las referencias del catálogo y portal de Presto. Verificar cuenta, modo y precios con la herramienta de solo lectura. La configuración fiscal `none` es provisional para Test. No colocar claves Live. Generar claves distintas de prueba para las dos integraciones de cartera. Mantener correo en Mailpit y SMS deshabilitado.

## Imágenes y preflight

En una terminal del host autorizado, usar los SHA completos aprobados de ambas ramas y repositorios limpios. Los comandos siguientes usan variables de ruta y SHA que se deben definir sin secretos.

```bash
python3 -B ops/staging/build-images.py \
  --core-repo "$CORE_REPO" --core-sha "$CORE_SHA" \
  --presto-repo "$PRESTO_REPO" --presto-sha "$PRESTO_SHA"
```

El constructor verifica el origen y usa `git archive` del commit exacto. Solo crea imágenes locales. Colocar en `compose.env` los identificadores `sha256:` impresos y los SHA de origen. También se admite una referencia de registro por digest previamente descargada y aprobada. La comprobación de etiquetas verifica aplicación y revisión.

Core se compila con `CAONA_SKIP_REMOTE_FONTS=true` para evitar depender de Bunny durante la construcción de staging. La interfaz utiliza las fuentes de reserva de CSS. El valor predeterminado de Core conserva las fuentes remotas.

La siguiente prueba opcional valida ambas imágenes en un Docker local desechable. Crea bases y servicios sintéticos en redes internas, sin publicar puertos ni iniciar el proxy público. Elimina únicamente el proyecto aleatorio creado por la prueba.

```bash
python3 -B ops/staging/smoke-local.py \
  --core-image "$CORE_IMAGE_ID" --core-sha "$CORE_SHA" \
  --presto-image "$PRESTO_IMAGE_ID" --presto-sha "$PRESTO_SHA"
```

```bash
python3 -B ops/staging/preflight.py --config-dir "$CFG" --bootstrap --verify-images
python3 -B ops/staging/verify-stripe.py --config-dir "$CFG" --execute-test-read
docker compose --env-file "$CFG/compose.env" -f ops/staging/compose.yml config --quiet
```

La clave Stripe necesita lectura de cuenta, productos, precios y configuración del portal. Si la clave restringida no permite leer la cuenta, detener la verificación y solicitar al custodio el permiso mínimo necesario. No imprimir `docker compose config` sin `--quiet` ni compartir `docker inspect` o archivos privados.

## Inicialización después de la autorización

Descargar las imágenes de terceros fijadas por digest en `compose.yml` conforme a la política del host. Iniciar únicamente las bases de este proyecto. Antes de migrar, comprobar nombres de proyecto, bases y volúmenes. Los comandos siguientes son exclusivos del staging vacío autorizado.

```bash
dc() { docker compose --env-file "$CFG/compose.env" -f ops/staging/compose.yml "$@"; }
dc up -d core-db presto-db
dc run --rm --no-deps --user www-data core-web php artisan migrate --force
dc run --rm --no-deps --user www-data presto-web php artisan migrate --force
dc run --rm --no-deps --user www-data core-web php artisan passport:keys
dc run --rm --no-deps --user www-data core-web php artisan presto:catalog-sync
dc run --rm --no-deps --user www-data core-web php artisan presto:catalog-sync --apply
dc run --rm --no-deps --user www-data core-web php artisan caona:oauth:provision presto \
  https://presto-staging.caonalabs.com/auth/caona/callback \
  --scope=read:me --scope=billing:read --scope=billing:write --scope=billing:portal
```

El último comando solicita el secreto enmascarado. El custodio lo genera y conserva en su gestor, lo introduce en el prompt y guarda el ID de cliente devuelto en la configuración privada de Presto. No reutilizar clientes de Vamo. Registrar en Stripe Test el endpoint HTTPS indicado a continuación y guardar su secreto de firma exclusivo en Core. Completar `PRESTO_CAONA_CLIENT_ID`, `PRESTO_CAONA_CLIENT_SECRET` y `STRIPE_SANDBOX_WEBHOOK_SECRET` antes de la verificación final.

```bash
python3 -B ops/staging/preflight.py --config-dir "$CFG" --verify-images
dc --profile runtime up -d
dc --profile runtime ps
```

El webhook es `https://core-staging.caonalabs.com/api/webhooks/stripe`. Suscribir los eventos de Checkout completado y pago asíncrono exitoso/fallido, suscripción creada/actualizada/eliminada, factura pagada/fallida, reembolso, disputa y alerta de fraude conforme al controlador de Core. Verificar firma inválida rechazada, entregas reales de Test, duplicados, orden inverso, reintentos después de interrupción y proyección a la cartera correcta. No registrar el cuerpo firmado ni secretos. La entrega desde Stripe requiere el endpoint público y no queda probada con Stripe CLI.

## Identidad y carteras sintéticas

1. En Presto Staging, iniciar el registro en Core con `presto.owner.staging@example.test`. Crear una contraseña propia en el navegador. Verificar el correo mediante Mailpit desde un túnel administrativo autorizado. Iniciar sesión en Presto y confirmar la creación explícita del usuario local federado.
2. El operador verifica que el usuario aparece vinculado por SSO y ejecuta primero el ensayo de solo lectura. El script montado se limita a la base `presto_staging` del host `presto-db`, al origen de staging y al usuario sintético ya federado. No vincula identidades por correo.

```bash
test "$(git -C "$PRESTO_REPO" rev-parse HEAD)" = "$PRESTO_SHA"
test -z "$(git -C "$PRESTO_REPO" status --porcelain)"
seed_mount="$PRESTO_REPO/ops/staging/seed-synthetic.php:/opt/caona/seed-synthetic.php:ro"
dc run --rm --no-deps --user www-data --volume "$seed_mount" presto-web \
  php /opt/caona/seed-synthetic.php
dc run --rm --no-deps --user www-data --volume "$seed_mount" presto-web \
  php /opt/caona/seed-synthetic.php --apply --confirm=PRESTO_STAGING_SYNTHETIC
```

El segundo comando crea `Presto Staging A` y `Presto Staging B` con el propietario existente y auditoría. Repetirlo debe informar `Created: 0`. Si hay nombres ambiguos o miembros distintos, el script rechaza la operación completa. No crea suscripciones ni datos financieros. El propietario selecciona cada cartera en `/carteras` y confirma su vinculación comercial en `/cartera/membresia` antes de contratar.

## Validación manual de Checkout

Desde un navegador autorizado por la lista de IP, abrir `https://presto-staging.caonalabs.com`. Usar `presto.owner.staging@example.test`, registrado y vinculado según el paso anterior. Seleccionar `Presto Staging A`, abrir su membresía, elegir el plan mensual de USD 39 y continuar a Stripe Checkout Test. Introducir allí los datos de tarjeta de prueba publicados por [Stripe](https://docs.stripe.com/testing). Si aparece un desafío, completarlo personalmente. No compartir contraseñas, tarjetas, cookies ni tokens.

Al regresar, confirmar que Core registró el evento firmado y que Presto obtuvo la cobertura efectiva. Abrir el portal de prueba, abandonar otro intento de Checkout y reintentar para comprobar que no se duplica la suscripción. Registrar solo identificadores de evento sanitizados y estados. El retorno del navegador no concede cobertura.

Usar Test Clocks cuando el flujo de Stripe lo admita para renovar y provocar impago. Si no admite un reloj en el Checkout utilizado, validar por separado la transición de Stripe Test y el reloj controlado de la aplicación. Registrar qué transición fue real y cuál simulada. Comprobar gracia de 72 horas, suspensión, archivo a 90 días y recuperación con datos sintéticos.

## Operación y recuperación

- Supervisar salud HTTPS, renovación de certificados, cola, scheduler y retraso de webhooks. Los contenedores reinician salvo parada explícita. Mantener acceso administrativo limitado. Mailpit solo se expone en loopback del host y se consulta mediante túnel autorizado.
- Ante una caída, preservar registros sanitizados, comprobar el estado de los contenedores y reintentar eventos desde Stripe Test después de recuperar el endpoint. No borrar volúmenes ni reenviar mensajes a destinatarios reales. Verificar idempotencia y cobertura efectiva antes de reabrir pruebas.
- Respaldar las dos bases y el almacenamiento privado en un destino cifrado y separado. Probar restauración en otro proyecto aislado, con nuevas claves y sin integraciones externas, y comparar conteos, referencias y hashes. Nunca ejecutar `down --volumes` sobre un entorno con evidencia o datos que deban conservarse.
- Para rotar un secreto, actualizarlo mediante el custodio, coordinar ambos extremos y verificar revocación del anterior. No copiar secretos a Git, tickets ni logs. Tras una prueba fallida, aislar el proyecto y restaurar a una instancia nueva antes de reintentar.
