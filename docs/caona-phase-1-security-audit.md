# Fase 1 · Auditoría correctiva de seguridad e integridad

## Alcance

Revisión de la rama del PR #51 desde d75ed50. Se conservaron el PR y su estado Draft. Se trabajó con datos sintéticos en SQLite y MariaDB 11.4 aislada. No se accedió a producción, datos de Carolina, Core, Vamo, DNS, Stripe ni proveedores reales de mensajería.

Este documento complementa [la entrega de Fase 1](caona-phase-1.md). La Fase 2 y la cobertura comercial siguen pendientes.

## Hallazgos y correcciones

| Criticidad | Evidencia en la referencia | Corrección |
| --- | --- | --- |
| Alta | La autorización genérica permitía tratar operaciones financieras diferentes como escrituras equivalentes. La creación de préstamos también aceptaba consolidaciones y cargos legales. | Capacidades por ruta y por campos sensibles en TenantCapabilities y LoanController. Policies verifican membresía y recurso. Se deniegan reversión, cancelación, archivo, ajustes, cargos y consolidación sin capacidad. |
| Alta | Una pestaña abierta podía enviar una escritura después de que otra seleccionara una cartera distinta. | ResolveTenant revalida membresía y rol en cada solicitud. Las mutaciones requieren el identificador público mostrado en la pestaña. Un contexto obsoleto recibe 409. |
| Alta | El alta local de carteras y la incorporación por ID de usuario estaban expuestas a usuarios autenticados. | LocalProvisioning está desactivado por defecto y solo puede habilitarse en local o testing. Producción no admite ese mecanismo. |
| Alta | La consulta directa de pagos y referencias de ledger o consolidación podían eludir relaciones de cartera. | Consultas de aplicación mediante modelos acotados, validación de referencias y claves compuestas. La migración 000006 exige que una consolidación conserve el cliente. |
| Alta | La tarifa SMS compartida se editaba desde configuración de cartera. Las configuraciones históricas podían incluir claves ajenas a la interfaz. | Tarifa desde configuración de plataforma, lista explícita de valores visibles y rechazo de claves de proveedor o tarifa en escrituras. El saldo compartido no tiene acceso por roles de cartera. |
| Alta | El callback podía resolver referencias ambiguas. Un reintento HTTP podía duplicar un envío cuya entrega era incierta. | Autenticación por token, referencia única de proveedor, detección de ambigüedad, deduplicación y estado de entrega incierta. El envío no se reintenta automáticamente. |
| Media | Abrir un préstamo podía efectuar escrituras legales. La eliminación de un cliente podía ocultar su historial. | Las consultas son de lectura. Las transiciones legales quedan en tareas y acciones explícitas. Se impide eliminar clientes con préstamos o SMS. |
| Media | Las colas de correo serializaban datos financieros sin revalidar el contexto al entregar. Los archivos de marca admitían formatos activos. | Los trabajos de correo llevan identificadores, verifican la cartera activa y recuperan los datos dentro de ella. Los archivos privados admiten formatos de imagen limitados y no sirven SVG. |
| Media | DDL de MariaDB podía quedar parcialmente aplicado si fallaba una operación. | Validaciones previas, pasos de esquema reejecutables y backfill transaccional. Se prueba el rechazo antes de escribir y el rollback del backfill. |

No se confirmó un hallazgo crítico de explotación. La inspección y las pruebas fueron locales y sintéticas.

## Capacidades operativas

La fuente de verdad es app/Tenancy/TenantCapabilities.php. Las rutas desconocidas se deniegan. Cada ruta protegida requiere una capacidad y los recursos enlazados deben pertenecer a la cartera.

| Capacidad | Propietario | Administrador | Operador | Lector |
| --- | --- | --- | --- | --- |
| Tablero, clientes, préstamos y consultas de cálculo | Sí | Sí | Sí | Sí |
| Crear o editar clientes | Sí | Sí | Sí | No |
| Eliminar cliente sin historial | Sí | Sí | No | No |
| Crear préstamos y registrar pagos | Sí | Sí | Sí | No |
| Revertir pagos, cancelar o archivar préstamos | Sí | Sí | No | No |
| Consolidar, gestionar ajustes y cargos legales | Sí | Sí | No | No |
| Configurar condiciones legales al crear préstamos | Sí | Sí | No | No |
| Descargar documentos autorizados | Sí | Sí | Sí | Sí |
| Ver y editar configuración de cartera | Sí | Sí | No | No |
| Enviar SMS | Sí | Sí | Sí | No |
| Administrar membresías | Sí | No | No | No |
| Saldo o credenciales del proveedor compartido | No | No | No | No |

Todos pueden gestionar su perfil local cuando corresponda. Se protege al último propietario activo. La selección de cartera solo acepta membresías activas y el servidor vuelve a comprobar el estado en solicitudes posteriores. Los campos legales enviados al crear un préstamo requieren autorización adicional. Los pagos históricos requieren capacidad de registro de pagos.

## Vías de acceso y excepciones

- Los modelos de cartera aplican TenantScope. Sin contexto no devuelven filas y las escrituras de modelos requieren contexto. El enlace de modelos de ruta ocurre después de ResolveTenant.
- ClientController usa Payment acotado para los totales. Los agregados del tablero y clientes usan expresiones constantes sobre consultas acotadas. El archivo de rutas y las policies delimitan descargas y operaciones.
- Los cambios masivos de archivo y las eliminaciones financieras del motor existente operan sobre consultas Eloquent acotadas. La validación de IDs de archivos y préstamos usa reglas de cartera. Las claves compuestas complementan la validación del modelo.
- TenantRelations usa consultas directas con ID de cartera para verificar referencias. No acepta relaciones de otra cartera. Los actores históricos conservan su ID de usuario y se asignan desde la solicitud autorizada o quedan nulos para tareas automáticas.
- El callback de LabsMobile es la excepción de lectura sin scope. Primero autentica el token, luego busca únicamente ID, cartera y referencia del proveedor. Rechaza ambigüedad y actualiza bajo contexto de cartera y bloqueo de fila.
- tenants:run permite una lista cerrada de tareas en carteras activas. Los comandos financieros directos requieren contexto. Los trabajos de correo vuelven a cargar información acotada y descartan carteras inactivas. El comando de prueba del proveedor está deshabilitado en modo multi-tenant.
- Las consultas directas de migraciones, backfill y stage-assets son herramientas de administración por terminal. El backfill exige un identificador público verificado, rechaza otras carteras e inconsistencias y no escribe sin --apply. Stage-assets valida rutas y hashes y limita las actualizaciones a la cartera indicada. No existe una ruta web para ejecutar estos comandos.
- Las consultas de identidad y membresía consultan tablas globales porque una persona puede pertenecer a varias carteras. La selección valida usuario, estado de membresía y estado de cartera. La administración local no puede crear usuarios arbitrarios en producción.

## Datos, migraciones y recuperación

Las migraciones normales añaden tenant_id nullable. Las filas sin cartera permanecen invisibles. Los índices únicos por cartera permiten códigos iguales en carteras distintas. Las claves compuestas relacionan préstamos, clientes, pagos, ledger, refinanciaciones, ajustes y SMS. Las referencias opcionales conservan sus valores nulos. Las relaciones completas se verifican antes de crear las restricciones.

El backfill solo admite una cartera histórica ya verificada. Comprueba claves duplicadas, huérfanos, relaciones de pago y ledger, cliente de refinanciaciones y SMS, y consolidaciones cíclicas o de otro cliente. Asigna primero clientes y préstamos objetivo, después préstamos dependientes y el resto de tablas. La aplicación ocurre en una transacción. Repetirla no altera filas asignadas.

La migración optativa 000004 comprueba que no haya filas sin asignar antes de exigir NOT NULL. MariaDB confirma DDL implícitamente. Una interrupción puede dejar pasos anteriores aplicados. Se debe inspeccionar el esquema y reintentar los pasos idempotentes tras resolver la causa. No se garantiza una reversión automática del DDL. La eliminación de restricciones o el rollback requieren reconciliar los datos y un procedimiento aprobado.

No se modificaron importes ni fechas históricas y no se reconstruyó el ledger. Las pruebas comparan instantáneas sintéticas de IDs, referencias, fechas y decimales antes y después del backfill. Los servicios financieros existentes no cambiaron. Las pruebas originales mantienen los cálculos de cuotas, intereses, mora, pagos, ajustes y cancelaciones. El detalle de préstamo dejó de activar cambios legales por una lectura.

## Mensajería y archivos

Las credenciales y la tarifa de LabsMobile se administran en la configuración de plataforma. La dirección del remitente de correo también pertenece a la plataforma y no puede cambiarse desde una cartera. Las respuestas y los errores históricos del proveedor se sustituyen por estados y mensajes permitidos antes de mostrarlos. El historial y los costos estimados se mantienen por cartera. Una referencia de proveedor se reserva de forma única. Los SMS automáticos reclaman una notificación por cliente y día bajo bloqueo. Un fallo ambiguo queda en estado unknown para revisión manual. El callback nunca degrada un mensaje ya entregado.

El token de callback viaja en la URL según el contrato actual del proveedor. Antes de habilitarlo, se debe exigir HTTPS y redactar el parámetro en logs de proxy y aplicación. El token requiere rotación y almacenamiento seguro. Una respuesta tardía anterior al registro de la referencia puede perderse y requiere conciliación con el proveedor.

Los archivos nuevos se almacenan en disco privado. La ruta de lectura exige membresía, capacidad, referencia de configuración y extensión permitida. Los SVG históricos requieren revisión y conversión antes de la publicación. Los archivos públicos antiguos pueden seguir accesibles por el servidor web hasta que se cierre expresamente ese acceso.

## Validación reproducible

- Se conservaron las 102 pruebas de la entrega de referencia. Las nuevas pruebas cubren capacidades financieras, sesión obsoleta, revocación y cambio de rol, acceso cruzado, creación local, configuración privada, archivos, SMS, callbacks y correo en cola.
- La suite completa pasó en SQLite en memoria y MariaDB 11.4.13 aislada con 122 pruebas. MariaDB ejecutó 808 aserciones. SQLite ejecutó 805 aserciones. Se observaron siete deprecaciones preexistentes de metadatos de PHPUnit.
- La prueba de migraciones verifica rechazo de relaciones inválidas, conservación de referencias y decimales, reejecución y rollback ante una excepción después de una escritura. El ensayo independiente verifica NOT NULL y rechazo de referencias SMS duplicadas en MariaDB.
- La compilación de Vite terminó correctamente con 2367 módulos transformados.

La configuración phpunit.mariadb.xml fuerza una base sintética local. La protección de pruebas rechaza otros destinos. Para una instancia desechable se puede iniciar MariaDB 11.4 únicamente en la interfaz local mediante el siguiente comando.

```text
docker run --rm -d --name presto-phase1-audit-local -e MARIADB_ROOT_PASSWORD=presto-synthetic-only -e MARIADB_DATABASE=presto_phase1_audit_test -p 127.0.0.1:33317:3306 mariadb:11.4
```

Esperar a que MariaDB acepte conexiones. Luego ejecutar

```text
php vendor/phpunit/phpunit/phpunit --configuration phpunit.mariadb.xml --no-coverage
php vendor/phpunit/phpunit/phpunit --no-coverage
npm run build
```

DB_PORT permite escoger otro puerto local. El ensayo adicional requiere una segunda base vacía llamada presto_phase1_migration_test. Con APP_ENV=testing, PRESTO_MIGRATION_SMOKE=1 y las variables DB apuntando exclusivamente a esa instancia desechable, ejecutar

```text
php tests/Support/verify-mariadb-tenant-migrations.php
```

El ensayo se niega a ejecutar si la base ya contiene tablas. No debe utilizarse con ninguna base compartida. Las colas antiguas de correo deben drenarse o ponerse en cuarentena antes del cambio, ya que sus mensajes fueron creados antes de la revalidación. La dirección MAIL_FROM_ADDRESS debe pertenecer al dominio autorizado por la plataforma. Al terminar, detener únicamente el contenedor desechable creado para el ensayo mediante docker stop presto-phase1-audit-local.

## Riesgos y decisión

- La identidad, las suscripciones y los derechos comerciales de Core aún no están integrados. Las carteras activas locales carecen de estado comercial. La suspensión y recuperación financiera pertenecen a fases posteriores.
- La transición de datos reales requiere inventario autorizado, respaldo recuperable, reconciliación por préstamo y una única fuente escritora. La simulación y el backfill no sustituyen ese corte controlado.
- Las restricciones NOT NULL son optativas hasta validar la asignación. Si una base antigua contiene duplicados de referencias SMS o relaciones inválidas, el despliegue debe detenerse para revisión manual.
- Se debe fijar el costo de plataforma y definir la titularidad del proveedor antes de habilitar SMS reales. No se probó entrega real ni se habilitó una conexión externa.
- La cola de correo usa un intento para evitar duplicar entregas ambiguas. Los fallos requieren revisión operativa. Las tareas todavía no aplican derechos comerciales.
- La autenticación local y la administración de miembros son temporales. El alta posterior deberá venir de Core con identidad verificada y derechos comerciales.

Con las pruebas indicadas aprobadas, el PR #51 queda preparado para revisión final de esta auditoría y conserva su estado Draft. No autoriza fusión, despliegue ni el inicio de la Fase 2.