# Fase 4 · Control comercial y recuperación

La base de Presto es `ebdab58f782f086654df4bad4105c475c3402589`. El contrato comercial sigue siendo responsabilidad de Core. Presto conserva sus motores financieros y las autorizaciones locales. La rama depende del PR #53 y del contrato mínimo de lectura de [Core #36](https://github.com/JorgeTonos28/caonalabs_web_portal/pull/36), basado en el PR #35.

## Política efectiva

| Estado verificado de cartera | Lectura y exportación | Escrituras y efectos externos |
| --- | --- | --- |
| `active`, `canceling`, `manual` | Según rol y membresía vigentes | Según rol, con cobertura futura confirmada |
| `none`, `expired`, `past_due` | Según rol y membresía vigentes | Denegados |
| `pending`, `checkout_uncertain`, `sync_pending`, `renewal_pending`, `core_unavailable`, sin verificación | Según rol y membresía vigentes | Denegados |
| `blocked` por seguridad | Denegadas | Denegados |

La identidad y la membresía se verifican por separado. Si la verificación de identidad también falla, las rutas protegidas conservan su política de denegación. Una caída del servicio comercial no se registra como impago confirmado.

La proyección queda limitada a 30 segundos desde su verificación y al vencimiento confirmado, el que ocurra primero. Una respuesta futura, caducada, de otra cartera, revisión, cuenta, organización o ambiente se rechaza. El retorno de Checkout no concede cobertura. Los botones de la interfaz son informativos y cada mutación vuelve a autorizarse en el servidor.

## Aplicación de los controles

| Superficie | Control |
| --- | --- |
| Rutas financieras y configuración | Clasificación explícita de rutas y transacción comercial exterior. Una ruta nueva sin clasificar se deniega. Se revisan de nuevo la membresía y la cobertura antes de confirmar. |
| Modelos financieros y configuración | Eventos de guardia exigen contexto, transacción comercial y coincidencia de cartera. Las escrituras por consulta masiva deben quedar dentro de los puntos de entrada inventariados. |
| Interés, mora, pagos, refinanciación y estado legal | Los servicios originales ejecutan sus escrituras bajo el control comercial y el bloqueo de préstamo. El cálculo de lectura sigue disponible. |
| Cron y comandos | `tenants:run` establece el contexto. Los comandos financieros y de mensajería verifican la cartera en ejecución. `commercial:resume-accruals` procesa únicamente carteras autorizadas. |
| SMS y correo | Se comprueba cobertura al ejecutar y antes del envío. Los mensajes pendientes no se reproducen al reactivar. El callback autenticado solo puede registrar el resultado de un envío previo. |
| Consultas y exportaciones | Conservan los controles de identidad, rol y cartera. Las vistas de cálculo se mantienen sin escrituras. |
| Migración, respaldo y recuperación técnica | Conservan sus contratos administrativos independientes. La política comercial no impide respaldos o restauraciones autorizadas. No se ejecutó ninguna migración productiva. |

El inventario previo de escritores está en [caona-phase-4-writers.md](caona-phase-4-writers.md). Las consultas directas y actualizaciones masivas no disparan eventos Eloquent, por lo que su revisión sigue siendo necesaria al añadir nuevos escritores.

## Suspensión y recuperación

1. Una pérdida de cobertura o de verificación impide nuevas escrituras. Se conservan los contratos, el ledger y el último corte de cada préstamo.
2. Core confirma una cobertura nueva para la misma cuenta, organización, cartera y revisión. Presto registra una solicitud durable de recuperación cuando corresponde.
3. `commercial:resume-accruals` recorre los préstamos activos no consolidados, igual que el proceso diario existente. Cada préstamo se bloquea y procesa dentro de una transacción. El cursor avanza en la misma transacción.
4. Se reutilizan los cortes y reglas de `PaymentService`, `InterestEngine`, `LateFeeService` y `LegalStatusService`. La reejecución parte de los cortes contabilizados y de los cargos legales existentes. Los trabajadores concurrentes serializan el cursor por cartera.
5. Tras finalizar el recorrido se registra el evento `accrual.resumed`. Una nueva pérdida de verificación detiene el recorrido. No se envían automáticamente correos ni SMS atrasados.

Los cargos de mora, las penalidades y la fecha de entrada legal siguen las reglas históricas de cada préstamo y de la configuración aplicable. El motor puede registrar una entrada legal en su fecha calculada. Antes de habilitar una regularización productiva se debe aceptar explícitamente ese comportamiento y revisar una muestra de conciliación. No se cambian tasas o acuerdos históricos. La política ante una interrupción de Core es conservadora y puede iniciar una revisión de devengos aunque posteriormente se confirme cobertura continua.

## Core y configuración

El servicio mínimo de Core está descrito en el PR #35 y en `docs/presto-workspace-status-service.md` de ese repositorio. Usa una prueba HMAC con alcance `workspaces:status:read`, una clave separada y un endpoint exclusivo de Sandbox. Permite a personal autorizado y procesos de fondo verificar el estado sin almacenar el token del propietario. No autoriza operaciones financieras ni comerciales de escritura.

En desarrollo se configuran `PRESTO_COMMERCIAL_ENABLED`, `PRESTO_WORKSPACE_STATUS_KEY` y la URL HTTPS de Core en Presto, con el mismo secreto de estado y la habilitación explícita correspondiente en Core. Se mantienen las claves distintas para las operaciones del propietario. La bandera de compatibilidad histórica solo funciona en entornos local y testing. No debe habilitarse para una aceptación multicartera.

La migración `2026_12_30_000001_add_commercial_accrual_recovery` añade marcas y un cursor. No transforma importes ni reconstruye el ledger. Las pruebas usan SQLite y MariaDB 11.4 aislada. La migración queda preparada para una futura ejecución autorizada.

## Validación y riesgos

- Suite completa de Presto en SQLite con 204 pruebas, 1.526 aserciones y 8 omitidas por requerir MariaDB.
- Suite completa en MariaDB 11.4 con 204 pruebas y 1.609 aserciones. Incluye concurrencia de devengos y pagos, aislamiento y vencimiento durante la transacción.
- Ambas ejecuciones informaron 7 avisos de obsolescencia de PHPUnit. Las suites terminaron con código cero.
- Core ejecutó 54 pruebas pertinentes y 423 aserciones en SQLite. La compilación de Vue finalizó correctamente.
- Las pruebas financieras comparan el motor con la línea base y revisan que la recuperación no duplique asientos. Los datos usados fueron sintéticos.

La autorización positiva puede mantenerse hasta 30 segundos después de un cambio comercial. Los efectos externos ya aceptados por el proveedor no son reversibles. Una entrega de resultado ambiguo requiere conciliación manual antes de reintentar. La seguridad de consultas SQL nuevas depende de mantener el inventario y las pruebas. La habilitación productiva, el plan fiscal, la regularización legal y el corte de Carolina permanecen pendientes.

Los resultados del entorno Stripe y el procedimiento de credenciales se documentan por separado en [caona-phase-4-sandbox.md](caona-phase-4-sandbox.md).
