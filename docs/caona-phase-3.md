# Fase 3 · Consistencia comercial y recuperación

Presto depende de la Fase 2 del [PR #52](https://github.com/JorgeTonos28/App_prestamos_3/pull/52), que a su vez depende de las fases 1 y 0. El contrato complementario está en el [Draft PR #35 de Core](https://github.com/JorgeTonos28/caonalabs_web_portal/pull/35). Ambos PR permanecen sin fusionar. El contrato es exclusivo de Sandbox y está deshabilitado por defecto.

## Modelo y límites

Cada cartera tiene una organización y cuenta comercial independientes en Core. Una persona puede ser propietaria de varias cuentas. Core administra catálogo, Checkout, portal, suscripciones, webhooks y derechos. Presto mantiene el vínculo y una proyección mínima por cartera. La propiedad comercial exige una membresía local de propietario activa y una identidad federada verificada. El panel global requiere un operador autorizado explícitamente y no concede acceso financiero.

La suspensión financiera por impago queda para la Fase 4. Los estados de esta fase dejan intactos préstamos, pagos, devengos y ledger. No se almacenan tarjetas, pruebas firmadas ni enlaces alojados en Presto.

## Hallazgos y correcciones

| Criticidad | Evidencia | Corrección |
| --- | --- | --- |
| Alta | La revisión local podía adelantarse a Core y una respuesta perdida dejaba propietarios divergentes. | Transferencia persistente pendiente, confirmación explícita de Core e idempotencia por UUID. |
| Alta | Una sesión alojada podía seguir operativa después del vencimiento local. | Core consulta el estado del Checkout al transferir. Un portal emitido bloquea la transferencia hasta registrar una confirmación independiente de cierre del proveedor. |
| Alta | Las operaciones podían competir con la revocación de una membresía. | Presto serializa autorización, cambios de membresía y preparación bajo el bloqueo de cartera. Core bloquea cuenta y vínculo al reservar operaciones y al conciliar. |
| Alta | Un estado pagado o un derecho anterior podía confundirse con cobertura efectiva. | Presto invalida proyecciones ante errores y limita su vigencia. Core exige cobertura confirmada de la suscripción correspondiente, sin usar facturas de importe cero para extender la cobertura de Presto. |
| Media | Un portal con configuración amplia podía permitir cambios comerciales ajenos al contrato. | Core exige una configuración Stripe Test dedicada, sin página de acceso ni cambios de plan, con cancelación y actualización de método de pago autorizadas. |
| Media | La vigencia de una sesión de Checkout o una respuesta ambigua podía confundirse con cobertura manual o generar solapamientos. | Registro de cobertura independiente, vencimiento explícito, controles de solapamiento y rechazo de diferimiento con menos de 48 horas. |

## Transferencia y recuperación

1. Un propietario comercial activo solicita transferir a otro propietario activo y federado. Presto registra el UUID, origen, destino y revisión base. Mantiene el propietario y la revisión anteriores e invalida la proyección comercial.
2. Mientras exista una transferencia pendiente, Presto rechaza nuevas operaciones comerciales. La autorización financiera sigue dependiendo de las membresías operativas.
3. Core valida el principal OAuth, el alcance, la firma de Presto, la cartera, el ambiente y la revisión. Persiste la intención antes de consultar operaciones alojadas. Bloquea nuevas reservas comerciales mientras la intención esté pendiente.
4. Core verifica la propiedad y el estado de la cuenta y organización. Un Checkout abierto o incierto bloquea la transferencia. Un portal emitido también la bloquea hasta que un administrador autorizado registre evidencia independiente de su cierre en el proveedor. El tiempo local no demuestra el cierre.
5. Core cambia la propiedad de la organización y la revisión en una transacción, conservando la cuenta y la suscripción. Presto actualiza su propietario solo al recibir la confirmación exacta de cuenta, organización, cartera, propietario y revisión.
6. Ante caída, respuesta ambigua o reintento, se reutiliza el UUID. Un resultado confirmado se devuelve de nuevo. Si el destino perdió su membresía, el origen puede solicitar cancelación. Core conserva un resultado terminal y mantiene una transferencia ya confirmada. Si Core confirmó antes de la revocación local, Presto registra ese hecho y la membresía revocada sigue sin autorización.
7. Si ambos participantes perdieron su membresía, un operador de plataforma activo puede solicitar una cancelación administrativa con referencia auditada. Si quedó un propietario comercial sin membresía y no hay transferencia pendiente, el comando de desarrollo `platform:recover-commercial-owner` prepara una recuperación auditada. El propietario destino debe confirmarla desde su sesión. Los comandos requieren `--apply` para escribir y están limitados a desarrollo.

La confirmación de cierre del portal es una **atestación humana**. Se debe comprobar en el proveedor que la sesión ya no permite operar antes de ejecutar `workspace:confirm-portal-closure` en Core. No se supone que cerrar sesión en Presto revoque un enlace alojado. Sin evidencia suficiente se mantiene la transferencia bloqueada.

## Cobertura histórica y primer cobro

Carolina es una clienta ordinaria. Se conserva su usuario y cartera históricos mediante la vinculación de Fase 2. Un administrador autorizado de Core puede registrar en desarrollo una cobertura pagada externamente con actor, referencia, motivo y vencimiento. El vencimiento registrado determina el periodo ya pagado. No se crea una transacción Stripe ficticia ni una exención permanente.

| Escenario | Resultado esperado |
| --- | --- |
| Cobertura vigente y Checkout autorizado | Core solicita un periodo inicial diferido hasta el vencimiento registrado. La titular registra su tarjeta en Stripe. Solo la confirmación comercial efectiva concede cobertura posterior. |
| Cancelación durante el diferimiento | La cobertura manual sigue hasta su fecha original. La cancelación no produce un cobro simulado ni prolonga esa fecha. |
| Fallo del primer cobro | Core informa impago o falta de cobertura confirmada. No se extiende la cobertura manual. |
| Cobertura vencida y suscripción sin confirmar | Se informa estado pendiente, vencido o impago según evidencia de Core. No se concede cobertura por el retorno de Checkout. |
| Checkout interrumpido o respuesta perdida | Se conserva la clave idempotente y se consulta el estado del proveedor. Se reutiliza la operación o se inicia otra únicamente tras confirmar el cierre. |
| Solapamiento o cancelación administrativa | Core rechaza registrar o revocar coberturas cuando existen operaciones o suscripciones incompatibles. Se requiere conciliación. |
| Menos de 48 horas restantes | Core rechaza el diferimiento. Avisar a la titular del vencimiento exacto y coordinar un Checkout ordinario después de vencer. Verificar la cobertura efectiva antes de comunicar la reactivación. Puede existir un intervalo sin cobertura. Cualquier excepción comercial requiere una decisión administrativa explícita y evidencia. No se añaden días automáticamente. |

La contratación posterior usa los cuatro periodos ordinarios. Core valida USD 39.00 mensual, 111.15 trimestral, 198.90 semestral y 374.40 anual antes de impuestos, equivalentes a descuentos del 0 %, 5 %, 15 % y 20 %. Los precios deben existir y verificarse en Stripe Test. La configuración fiscal debe aprobarse antes de contratar.

## Estados y contrato para Fase 4

Core diferencia cobertura confirmada activa o cancelada al vencimiento, cobertura manual vigente, renovación pendiente, impago, cobertura vencida, bloqueo de seguridad, sincronización pendiente y Checkout incierto. Core inaccesible se registra localmente como `core_unavailable`. La indisponibilidad por sí sola no demuestra revocación ni impago. Los estados bloqueados prevalecen sobre la cobertura. Presto invalida derechos ante error, limita la proyección a 30 segundos y nunca la prolonga más allá de la cobertura. Cada proyección está vinculada a la cartera, cuenta, propietario, revisión y ambiente.

Los estados comerciales no se usan todavía para denegar escrituras financieras. La política de suspensión, devengos pendientes y reactivación requiere una fase posterior.

## Validación y límites

Las pruebas sintéticas de Presto cubren vínculos independientes, permisos, fallos parciales, respuesta perdida, cancelación, recuperación administrativa y carreras con procesos separados sobre MariaDB. Las pruebas de Core cubren el contrato firmado, operaciones alojadas, cobertura manual, primer cobro simulado, estados, catálogo y políticas del portal. Se mantienen las suites financieras y de identidad y se compila el frontend.

Presto ejecutó 195 pruebas en SQLite, con 7 omitidas por requerir MariaDB, y 195 en MariaDB 11.4 aislada, con 1547 aserciones. SQLite registró 1474 aserciones. Ambas ejecuciones informaron 7 deprecaciones de PHPUnit. La compilación de Vite terminó correctamente. Core ejecutó 440 pruebas en SQLite, con 2 omitidas y 2806 aserciones. Los resultados adicionales de MariaDB de Core se consignan en el PR.

No se ejecutó Stripe Test real porque no había un cliente y credenciales de prueba autorizados configurados. Antes de la aceptación de extremo a extremo se requieren OAuth confidencial dedicado, clave de prueba compartida, catálogo Stripe Test verificado, portal dedicado, URL HTTPS de retorno y webhooks de prueba firmados. No se habilitó Live ni se usaron datos de Carolina. La aceptación técnica completa queda condicionada a esa validación externa.
