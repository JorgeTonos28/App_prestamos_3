# Fase 3 · Membresía comercial

La rama parte de la Fase 2 aprobada en `beb9ad4e0ca1cb0ef921c5ef8895127576f82cca`. Depende del PR #52 y, a través de él, de los PR #51 y #50. El contrato de Core se entrega en el [Draft PR #35](https://github.com/JorgeTonos28/caonalabs_web_portal/pull/35), basado en `76dcb32b76eb3159e46182e536a07a327b199fbf`. Ambas propuestas permanecen en borrador.

## Arquitectura

Cada cartera conserva su identificador público y sus datos financieros. Core crea una organización y una cuenta comercial independientes por cartera y ambiente. Una persona puede gestionar varias cuentas. La identidad individual no concede por sí sola derechos comerciales sobre las carteras.

Presto identifica a una persona propietaria comercial entre las membresías locales activas. La selección, transferencia o recuperación de esa propiedad requiere una membresía de propietario vigente. Una revisión creciente impide reutilizar vínculos anteriores. Core autentica al usuario mediante OAuth y verifica una prueba firmada por el servidor de Presto, limitada a la cartera, operación, oferta, clave de idempotencia, ambiente, revisión y vencimiento.

El acceso directo a la facturación genérica de una cuenta gestionada queda bloqueado en Core. Las operaciones comerciales pasan por el contrato de carteras. Core administra clientes Stripe, Checkout, Portal, webhooks, suscripciones y derechos. Presto conserva identificadores comerciales, estado mínimo, vigencia de verificación y auditoría. No almacena tarjetas, tokens de Stripe ni URLs de sesiones alojadas.

Vamo utiliza un contrato M2M específico para ligas, su propio estado de licencia y recuperación de Checkout. Presto no invoca esos endpoints ni modifica Vamo. Se reutilizan el motor genérico de facturación, el catálogo, la proyección de derechos y la reconciliación de webhooks de Core.

## Contratación

Los cuatro periodos tienen la misma funcionalidad. Los precios por periodo antes de impuestos son USD 39.00 mensual, USD 111.15 trimestral, USD 198.90 semestral y USD 374.40 anual. Los descuentos equivalentes son 0 %, 5 %, 15 % y 20 %. Core verifica la correspondencia entre las ofertas publicadas, las cantidades esperadas y los precios existentes en Stripe Test antes de crear Checkout.

El propietario confirma el vínculo desde Membresía. Core devuelve el catálogo y el estado comercial. Presto crea una clave de idempotencia local antes de solicitar Checkout. Una respuesta incierta conserva esa clave para recuperación. El retorno de Stripe consulta el estado de Core y nunca concede cobertura. Las URL alojadas deben usar HTTPS y el dominio exacto de Stripe. El portal se solicita desde Core con autorización de propietario.

La configuración fiscal de Sandbox puede ser `automatic` o `none`. Si permanece sin configurar, Core rechaza Checkout. En modo automático, Stripe solicita la dirección de facturación y calcula los impuestos aplicables. El tratamiento fiscal de Live requiere aprobación independiente.

## Estados y límites

Core distingue ausencia de suscripción, contratación pendiente, cobertura activa, cancelación al vencimiento, renovación pendiente, pago atrasado, cobertura vencida, bloqueo y cobertura manual temporal. La cobertura pagada exige una suscripción confirmada y el derecho correspondiente a esa misma suscripción. Los bloqueos prevalecen sobre la cobertura.

La proyección local caduca como máximo a los 30 segundos y nunca después del fin de cobertura. Una respuesta fallida invalida la proyección. La interfaz consulta Core para presentar el estado vigente. Esta fase todavía no aplica restricciones comerciales a las escrituras financieras existentes. La política de suspensión y devengos pertenece a la Fase 4.

El panel global muestra carteras, propietarios locales, vínculos, estado, vigencia e incidencias. Requiere una autorización local explícita de operador comercial. No concede membresías de cartera ni acceso a clientes, préstamos, pagos o ledger. El alta local de operadores está limitada a desarrollo mediante `platform:commercial-operator`, con referencia y aplicación explícita.

## Carolina

El procedimiento se simula con datos sintéticos. La futura aceptación requiere verificar la identidad histórica mediante el procedimiento de Fase 2, conservar la cartera existente y confirmar su vínculo comercial. Un operador autorizado deberá comprobar el periodo pagado fuera de Stripe y registrar en Core una cobertura con actor, evidencia, motivo y vencimiento. No se crea una transacción Stripe ficticia ni una licencia permanente.

Cuando exista cobertura manual válida, Core puede coordinar el primer cobro mediante el fin de prueba de Stripe en la fecha de vencimiento. Si quedan menos de 48 horas, se requiere esperar al vencimiento o resolver el caso operativo. Carolina elegirá el periodo e introducirá su método de pago personalmente en Stripe. La cobertura manual y la suscripción se verifican antes de declarar la transición completa.

## Seguridad y operación

Una transferencia conserva la cuenta Core y aumenta la revisión. Core rechaza revisiones anteriores y bloquea la transferencia mientras exista una operación alojada pendiente dentro de su vigencia local. Las sesiones de Stripe ya emitidas tienen su propia vigencia y no se revocan mediante el cierre de sesión de Presto. Un incidente de propiedad exige revisar las sesiones alojadas y la configuración del portal en Stripe.

El contrato nuevo admite únicamente Sandbox y está deshabilitado por defecto. Se necesitan un cliente OAuth confidencial dedicado con `read:me`, `billing:read`, `billing:write` y `billing:portal`, la clave compartida de pruebas, el catálogo Stripe Test verificado y la URL HTTPS de retorno configurada en Core. No se han creado cuentas, precios Stripe, coberturas o cobros reales.

## Validación de desarrollo

- Presto ejecutó la suite completa en SQLite con 187 pruebas, 1416 aserciones y cuatro pruebas de concurrencia omitidas por requerir MariaDB. En MariaDB 11.4 aislada pasaron las 187 pruebas y 1457 aserciones. PHPUnit informó siete deprecaciones en ambas ejecuciones.
- Las pruebas comerciales cubren carteras independientes, autorización por propietario, vínculo histórico sintético, transferencias, caducidad, respuestas inciertas, reintentos y ausencia de escrituras financieras. Los servicios remotos se sustituyeron por dobles de prueba.
- Core ejecutó siete pruebas nuevas del contrato en SQLite y MariaDB 11.4. También pasaron 134 pruebas pertinentes de facturación, Stripe, Vamo y derechos en SQLite. Se simularon eventos duplicados y fuera de orden, cancelación y fallos de pago.
- La compilación de Vue y Vite terminó correctamente con `npm run build`.
- No se dispuso de credenciales autorizadas para ejecutar una contratación real en Stripe Test. La aceptación de extremo a extremo con Core y Stripe Test sigue pendiente. No se usaron credenciales Live.

El contrato de Vamo se inspeccionó en `a4519e11d1816bf4acf6bc6c4786307b7c325b65`. Los cambios de Core y Presto se validaron con bases desechables. Para repetir las suites de Presto, usar `php artisan test` con SQLite y `phpunit.mariadb.xml` únicamente contra una instancia MariaDB aislada y desechable.

Antes de Live quedan pendientes la revisión fiscal y comercial, el aprovisionamiento seguro de credenciales, la validación real con Stripe Test, la configuración de webhooks y reconciliación, la revisión de permisos del portal y la aceptación del procedimiento de Carolina. El contrato Live y el corte productivo requieren una fase autorizada posterior.
