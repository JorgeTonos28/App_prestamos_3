# Fase 1 · Aislamiento de carteras

La [auditoría correctiva de seguridad e integridad](caona-phase-1-security-audit.md) documenta las decisiones y la validación vigentes del PR #51.

## Alcance y estado

La rama `codex/presto-multitenant-phase-1` prepara Presto para varias carteras en desarrollo. El PR #50 conserva la especificación documental y permanece sin fusionar. Esta fase no modifica Core, Vamo, producción, DNS, hosting ni Stripe. No contiene SSO de Core, cobros, suspensión comercial automática ni un panel global de facturación. Esas funciones pertenecen a fases posteriores.

## Línea base

La prueba de visibilidad archivada fijaba un préstamo en 2026-03-01 y consultaba la fecha real. En diciembre de 2026, ArrearsCalculator detectaba mora legítima en el préstamo visible. ClientController ya excluía los préstamos archivados antes de calcular las estadísticas. Se fijó el reloj de ambas pruebas en 2026-03-11 y se restauró al terminar. La línea base de 86 pruebas pasó con 517 aserciones. La comparación de sumas en esa prueba admite la representación DECIMAL de MariaDB y el valor numérico de SQLite. No se cambiaron las reglas de mora.

## Diseño implementado

- `tenants` conserva un identificador público ULID generado al crear la cartera. El modelo impide modificarlo. Los identificadores internos de usuarios y registros históricos se conservan.
- `tenant_memberships` relaciona usuarios locales y carteras. Una persona puede tener roles distintos en varias carteras. Los roles son propietario, administrador, operador y lector. Solo el propietario administra membresías. No se permite revocar o degradar al último propietario activo.
- La selección se valida contra una membresía activa y una cartera activa. El contexto se establece en servidor antes de resolver modelos de ruta y se restaura al salir. Sin contexto, las consultas de modelos de cartera no devuelven filas y las escrituras fallan.
- Los modelos de clientes, préstamos, pagos, ledger, refinanciaciones, ajustes, notificaciones SMS y configuración quedan acotados por cartera. La autorización de recursos se aplica en servidor. Las capacidades se verifican por operación. Abrir el detalle de un préstamo no dispara transiciones legales para ningún rol.
- Los códigos de préstamo y cliente, el documento de cliente y las claves de configuración son únicos dentro de cada cartera. Se conservan las reglas de cálculo y los servicios financieros existentes.
- Los indicadores, la configuración y las claves de caché se separan por cartera. Los archivos nuevos de marca se almacenan en el disco privado y se sirven tras validar cartera y referencia de configuración.
- Los comandos programados pasan por una lista permitida y se ejecutan en cada contexto. Los comandos financieros directos exigen contexto. El callback de LabsMobile valida el token y resuelve una notificación inequívoca antes de actualizarla en su cartera. Un identificador ambiguo se rechaza.
- Las notificaciones y sus costos estimados pertenecen a la cartera. El saldo de la cuenta compartida del proveedor se mantiene fuera de las vistas y rutas de cartera. La decisión sobre una cuenta de mensajería por cartera queda pendiente antes de habilitar envíos comerciales.

## Migraciones y ensayo

Las migraciones normales crean las tablas de cartera y añaden `tenant_id` inicialmente nullable. Se incorporan índices únicos por cartera y claves compuestas para impedir relaciones entre carteras y combinaciones financieras inválidas. Las filas sin cartera quedan invisibles para los usuarios. Las migraciones históricas que utilizaban modelos ahora evitan sus ámbitos y eventos nuevos al ejecutarse sobre un esquema anterior a la tenencia.

En una base local desechable se puede ejecutar el esquema normal con `php artisan migrate`. La migración optativa de `database/tenancy-migrations` exige que no existan filas sin asignar y después aplica NOT NULL. En MariaDB 11.4.13 se verificaron ambos pasos, el rechazo previo al backfill y la aplicación posterior sobre una cartera sintética.

Para ensayar una cartera histórica única se debe identificar primero el tenant verificado mediante un procedimiento administrativo autorizado. El comando de simulación siguiente recibe su identificador público.

```text
php artisan tenants:backfill-legacy --tenant=PUBLIC_ID_VERIFICADO
```

El modo predeterminado no escribe. Revisa filas sin asignar, huérfanos, pagos y refinanciaciones incompatibles, referencias de ledger y SMS, y ciclos de consolidación. Rechaza asignaciones previas a otra cartera. La aplicación explícita se ejecuta en una transacción, conserva IDs y fechas, y asigna primero los préstamos referenciados.

```text
php artisan tenants:backfill-legacy --tenant=PUBLIC_ID_VERIFICADO --apply
```

La reejecución no modifica filas ya asignadas. Este comando está diseñado para una cartera histórica única verificada. No es un mecanismo de clasificación automática de varias carteras. Antes de exigir NOT NULL se deben conciliar conteos, referencias, sumas decimales por préstamo y tipo de movimiento, y saldos derivados del ledger.

Para copiar a almacenamiento privado las imágenes de marca históricas reconocidas existe una simulación y una aplicación explícita.

```text
php artisan tenants:stage-assets --tenant=PUBLIC_ID_VERIFICADO
php artisan tenants:stage-assets --tenant=PUBLIC_ID_VERIFICADO --apply
php artisan migrate --path=database/tenancy-migrations
```

El comando verifica hashes y actualiza referencias de configuración. Conserva los originales públicos. Antes de una publicación real se deberá impedir que el servidor web sirva esas rutas antiguas y revisar cualquier archivo fuera de las claves de marca reconocidas. No borrar originales automáticamente.

Estos comandos se validaron únicamente con datos sintéticos. Su uso sobre datos reales requiere autorización específica, copia recuperable, reconciliación y ventana de corte con una sola fuente escritora. La migración optativa no se ejecuta automáticamente con las migraciones normales.

## Evidencia de la entrega de referencia

La ejecución final con PHP 8.4.7 y PHPUnit 11.5.46 completó 102 pruebas y 603 aserciones tanto en SQLite en memoria como en MariaDB 11.4.13 aislada. Son 86 pruebas originales y 16 nuevas. Ambas ejecuciones terminaron sin fallos. PHPUnit informó siete deprecaciones preexistentes por metadatos en comentarios de LoanLogicTest. La compilación de Vite terminó correctamente.


- La prueba temporal original y la comparación de DECIMAL se verificaron en SQLite y MariaDB.
- Las pruebas nuevas cubren acceso directo y descarga cruzados, selección de cartera, roles múltiples, último propietario, recursos relacionados, configuración y caché, saldo financiero, eliminación y reaplicación de pagos, tareas repetidas, callbacks y archivos.
- La prueba de devengo ejecuta primero una sola cartera y después ambas dos veces. Verifica que la segunda cartera no cambie antes de su turno y que no se dupliquen movimientos.
- El backfill se prueba en simulación, reejecución y rechazo de relaciones financieras inválidas.
- La suite original se ejecuta con el modo de compatibilidad exclusivo de pruebas. Las pruebas nuevas activan el aislamiento de forma explícita. La aplicación normal siempre exige tenencia.

## Riesgos y límites

La identidad local aún permite el flujo de acceso existente. En Fase 2 se deberá vincular expresamente a la identidad de Core, evitar eludir el SSO y completar invitaciones y revocación federada. La creación local de carteras y la asignación por ID de usuario están desactivadas por defecto y solo se pueden habilitar en local o testing. El alta de producción requiere el flujo comercial y de identidad de Core.

Los estados activos locales no representan cobertura comercial. La suspensión, el bloqueo de escrituras y tareas por impago, la regularización de devengos y el flujo de Checkout se implementarán en fases posteriores. El detalle de préstamo es de solo lectura. La futura política comercial deberá cubrir las operaciones explícitas y los procesos automáticos.

El proveedor SMS usa credenciales de plataforma configuradas en el entorno. No se han enviado mensajes reales. Antes del corte deben aprobarse la titularidad, el costo y la política de uso del proveedor, además del filtrado de tokens de callback en registros del servidor.

La base productiva de Carolina no se inspeccionó ni modificó en esta fase. Su identidad, cobertura externa con vencimiento y fecha del primer cobro se resolverán en las fases correspondientes. La plataforma actual deberá seguir operativa hasta la aceptación del nuevo entorno.

## Próximo punto de control

Revisar el PR funcional con dos carteras sintéticas y la migración escalonada. Si se acepta esta fase, la siguiente entrega debe diseñar el vínculo explícito con Caona Identity y los contratos de membresías sin introducir acceso implícito a información financiera. Cualquier ensayo con datos reales, despliegue o cambio de tráfico requiere autorización independiente.