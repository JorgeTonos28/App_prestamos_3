# Fase 0 · Diagnóstico cerrado y especificación de Presto

Revisión del 26 de diciembre de 2026. Rama documental del PR 50. Las decisiones de negocio de esta fase quedan adoptadas. No se ejecutaron migraciones, comandos financieros, cobros, cambios de configuración ni despliegues. La Fase 1 requiere una rama funcional posterior.

## 1. Decisiones aprobadas

Presto será un SaaS de carteras independientes. Cada cartera paga una suscripción y una persona puede pertenecer a varias. Core administra identidad, recuperación, seguridad, suscripciones y derechos. Presto conserva datos financieros, configuración y autorización operativa. Laravel, Inertia, Vue y el motor financiero se mantienen. No hay límites iniciales de miembros, clientes o préstamos. No se crea una API pública general ni una aplicación móvil nativa. La web responsive y los contratos internos son suficientes.

## 2. Inventario productivo de solo lectura

Acceso existente verificado a la cuenta de hosting y ruta autorizadas. La primera conexión al alias genérico agotó su tiempo de conexión; la vía documentada para la misma cuenta respondió y confirmó la ruta. La inspección utilizó consultas de metadatos y agregados sobre la conexión configurada de Presto. No se leyeron valores de registros, secretos ni contenido de préstamos. No se exportó una copia ni se escribieron datos.

| Evidencia | Resultado |
| --- | --- |
| Git desplegado | e09cba065b13ca0c5d344671978ac1e08bb76ed4, igual a la base local revisada |
| Comparación | Coinciden los hashes Git de artisan, composer.lock, proveedor de aplicación, rutas web y motores de interés y pagos. package-lock difiere del blob local; revisar finales de línea o contenido antes de atribuir causa. No se comprobó todo el árbol ni archivos no rastreados. |
| Runtime | PHP CLI 8.4.29; Node no disponible en la sesión. Laravel se identifica por composer.lock coincidente. Versión PHP web y Node de compilación pendientes de verificación independiente. |
| Base | MariaDB 11.4.14, tablas InnoDB, 35 registros de migración. Se inspeccionaron columnas y claves foráneas. Las 16 referencias declaradas consultadas devolvieron cero huérfanos. |
| Procesos | Una entrada cron coincide con la ruta de Presto. No se comprobó su ejecución efectiva ni la configuración de otros mecanismos. Jobs, fallidos y sesiones tenían cero registros en la consulta. |
| Hosting y archivos | Raíz web public/index.php; 12 directorios bajo storage hasta profundidad 3. No se inventariaron nombres ni contenido de archivos. No se identificó handler PHP en el .htaccess raíz. HTTPS, vhost efectivo, webhooks registrados en proveedor y restauración de backups siguen sin verificarse. |
| Respaldo | Se requiere confirmar mecanismo, retención y ensayo de restauración con el titular. No se generó un respaldo en esta fase. |

Conteos agregados observados en un momento de actividad normal, sin barrera común de escritura. No constituyen una copia consistente ni un total definitivo de corte.

| Tabla | Filas | Tabla | Filas |
| --- | ---: | --- | ---: |
| users | 1 | clients | 33 |
| loans | 48 | payments | 164 |
| loan_ledger_entries | 1222 | loan_adjustments | 1 |
| loan_refinances | 0 | settings | 35 |
| sms_notifications | 9 | migrations | 35 |
| cache, cache_locks | 0 cada una | jobs, failed_jobs, job_batches | 0 cada una |
| sessions, password_reset_tokens | 0 cada una | | |

Los índices de unicidad observados incluyen documento y código de cliente, código de préstamo y clave de configuración. Verificar el conjunto completo de índices mediante metadatos en el ensayo. Las claves foráneas no demuestran por sí solas coherencia entre el cliente de un pago y el del préstamo.

## 3. Matriz de aislamiento

| Entidad | Propiedad y estrategia |
| --- | --- |
| tenants | Nueva cartera con identificador público inmutable, estado y vínculo único al contexto comercial de Core. |
| users | Identidad local histórica, ID conservado y vínculo global único nullable durante transición. No pertenece a una sola cartera. |
| tenant_memberships | Relación usuario-cartera única, rol, estado y fechas. Propietario activo obligatorio. |
| clients | tenant_id directo; documento y código únicos por cartera. Incluir borrados lógicos en backfill y unicidad. |
| loans | tenant_id directo y cliente de la misma cartera. Código único por cartera; consolidación solo dentro de ella. |
| payments | Propiedad por préstamo y cliente; validar coincidencia. Considerar tenant_id y claves compuestas para impedir enlaces cruzados. |
| loan_ledger_entries | Propiedad por préstamo; pagos y pagos desencadenantes de la misma cartera. Preservar historia e importes. |
| loan_refinances | Cliente, préstamo anterior y nuevo deben pertenecer a la misma cartera. |
| loan_adjustments | Cartera del préstamo; opened_by y closed_by conservan usuarios históricos. Validar membresía al actuar. |
| sms_notifications | Cartera del cliente y préstamo; preservar actor y subidentificador del proveedor. Resolver callback de forma inequívoca. |
| settings | Separar preferencias por cartera con clave única compuesta de configuración de infraestructura y secretos. |
| archivos | Inventario por propietario, rutas privadas y autorización de descarga. No asumir que todo storage es de cartera. |
| cache, jobs, sesiones | Claves y cargas con contexto explícito; sesión identifica usuario y cartera seleccionada y revalidada. No migrar sesiones ni caché de forma ciega. |
| migrations, tablas técnicas | Globales de aplicación. No asignar tenant a metadatos del framework. |

Introducir columnas opcionales y completar con backfill simulable y reejecutable. Validar conteos, referencias cruzadas y restricciones antes de exigir NOT NULL o cambiar índices. No desplegar consultas sin filtro durante la transición. Resolver cualquier fila ambigua antes de habilitar acceso.

## 4. Superficie operativa

| Superficie | Control requerido |
| --- | --- |
| /dashboard | Lectura de cartera; métricas y caché por tenant y filtros. |
| clients y loans, rutas resource | Consultas y formularios autorizados por cartera; validar referencias y búsquedas. |
| clients/{client}/status | Escritura con rol operativo y cobertura vigente. |
| loans/calculate-amortization, calculate-installment | Cálculo sin efectos permitido por rol; bloquear si alguna implementación persiste. |
| loans/{loan}/payments y eliminación | Verificar préstamo, pago y cartera; transacción y rol, escritura solo con cobertura. |
| cancel, adjustments/open y close, archive, legal-fees | Mutaciones financieras protegidas y auditadas; verificar actor y recurso. |
| loans/legal, legal-contract, legal-summary | Lectura o exportación según permiso, con archivos y consultas limitados. |
| settings, settings/sms, sms/send, settings/sms/balance | Separar preferencias de secretos; envío y cambios requieren permiso y cobertura. |
| profile, password, login, logout | Identidad de Core tras transición; no bloquear salida ni regularización. Evitar eliminación de actores históricos. |
| webhooks/labsmobile/delivery | Validar autenticidad y asociación inequívoca al envío; idempotencia y estado de entrega, sin acceso público al negocio. |
| scheduler y colas | Cada ejecución resuelve cartera y cobertura; sin contexto no procesa datos. |

Comandos actuales y controles previstos

- loans:daily-accrual, diario a la 01:00. Separar interés y mora por cartera; conservar último corte y clave de idempotencia.
- loans:update-legal-status, diario a las 07:30. No abrir estados legales ni registrar cargos durante lectura restringida.
- loans:send-overdue-emails, diario a las 08:00, y loans:send-admin-status-summary a las 08:15. Destinatarios y preferencias por cartera.
- loans:send-overdue-sms, cada minuto con exclusión de solapamiento. Respetar horario y deduplicación por cartera, préstamo, fecha y secuencia.
- labsmobile:send-test es una herramienta de prueba con efecto externo potencial. No usar en el inventario.
- La caché de dashboard y los valores de precio/saldo SMS requieren claves que incluyan cartera o cuenta de proveedor según propiedad. Revisar también bloqueos de concurrencia.

## 5. Modelo de identidad y administración

Core autentica con Passport y administra seguridad y recuperación. Presto conserva su usuario local estable para referencias históricas y un identificador global de Core único. El vínculo exige control probado de ambas identidades o intervención manual auditada. El correo solo sirve como dato de contacto. Invitaciones de duración limitada se aceptan con identidad verificada.

Una membresía relaciona usuario, cartera, rol y estado. Propietario administra miembros y facturación; administrador opera y delega permisos explícitos; operador gestiona préstamos y pagos; lector consulta y exporta únicamente si tiene permiso. La baja del último propietario se impide. Las operaciones críticas registran actor, cartera, acción, fecha y resultado sin secretos.

El panel global de Core administra identidades, producto y facturación con permisos de personal y MFA. El panel de Presto administra carteras y membresías con autorización específica. Ningún rol global permite consultar automáticamente préstamos. El soporte excepcional requiere permiso acotado, motivo, vencimiento y auditoría.

## 6. Contrato propuesto Presto y Core

Las rutas y scopes siguientes son propuestas pendientes de implementación coordinada. Core main ofrece API de entitlements y billing, App Registry y Passport. Vamo tiene rutas y resolvedor propios para ligas y contratos M2M específicos. No se usarán sus endpoints ni sus clientes. El resolvedor de Core comprueba estado de cuenta y aplicación; el de Vamo distingue cobertura, bloqueo y seguridad. Se requiere contrato propio que compruebe la titularidad de cartera.

- Registro idempotente de vínculo entre identificador público de cartera, cuenta pública y organización de Core. La persona propietaria se identifica por ID global inmutable. Core valida la relación cuenta-organización y la titularidad. No acepta un ID de usuario del navegador como prueba.
- Consulta propuesta POST /api/v1/integrations/presto/tenants/{tenant}/license con ambiente explícito. Responde app, tenant_public_id, account_public_id, organization_public_id, owner_caona_user_id, identity_status, commercial_status, access, paid_through, cancel_at_period_end, environment, revision, checked_at y valid_until. Los roles y membresías operativos permanecen en Presto.
- Principal M2M y scope exclusivo propuesto presto:license:read por ambiente. Validar token, audiencia y expiración, cliente y principal exactos, aplicación, ámbito y ambiente. Escritura del vínculo con scope distinto y autorización del propietario. Nunca registrar tokens ni secretos.
- Idempotencia por vínculo y clave de operación. Eventos con ID único y revisión creciente; rechazar revisiones anteriores, reconciliar por consulta y auditar cambios sanitizados. Separar Sandbox y Live en claves, datos y credenciales.
- Propuesta de vigencia máxima de evidencia positiva de 30 segundos. Un rechazo de seguridad o respuesta inválida invalida el acceso inmediatamente. Un fallo transitorio no amplía la vigencia; sin evidencia vigente se deniega escritura y se muestra estado de verificación. No convertir una caída de Core en impago. La lectura requiere identidad y membresía válidas y evidencia suficiente de autorización.

Referencias de código revisadas en main de Core y Vamo. La existencia de contratos en código no demuestra que estén habilitados en producción. En particular, no se ha comprobado la disponibilidad de un contrato Presto ni de precios en Core.

## 7. Precios y ciclo comercial

Todas las modalidades dan las mismas funcionalidades y carecen de límites iniciales. Importes por periodo en USD antes de impuestos.

| Periodo | Descuento | Importe | Centavos |
| --- | ---: | ---: | ---: |
| Mensual | 0 % | 39.00 | 3900 |
| Trimestral | 5 % | 111.15 | 11115 |
| Semestral | 15 % | 198.90 | 19890 |
| Anual | 20 % | 374.40 | 37440 |

Core será el único escritor comercial. El alta de cartera crea el vínculo y ofrece Checkout cuando esté habilitado. Core procesa webhooks firmados e idempotentes, proyecta derechos tras pago confirmado y reconcilia renovación, impago, cancelación y eventos desordenados. El propietario administra su suscripción mediante el portal de Core/Stripe. No se crearon precios cobrables ni suscripciones en esta fase.

## 8. Suspensión y recuperación

| Estado | Decisión |
| --- | --- |
| Cobertura pagada vigente | Operación según rol. |
| Cancelación al final del periodo | Operación hasta paid_through confirmado. |
| Cobertura vencida o impago sin cobertura | Consultas y exportaciones autorizadas; toda mutación financiera o de configuración denegada. Aviso persistente y acceso del propietario a regularización. |
| Seguridad bloqueada o membresía revocada | Acceso a datos denegado, incluso lectura. |
| Core inaccesible sin evidencia vigente | Mostrar verificación pendiente y denegar escrituras; no ampliar la licencia. |

La política se aplica en servidor a rutas directas, servicios y trabajos. Se conserva el acceso a autenticación, cierre de sesión y canal comercial autorizado. Las exportaciones son operaciones de lectura autorizadas y se auditan. No confundir botones ocultos con autorización.

Intereses y mora quedan pendientes de contabilización durante la suspensión, sin modificar las fechas históricas. Registrar el último corte y la ventana pendiente fuera del ledger. El devengo contractual continúa según las reglas originales. Al reactivar, calcular periodos pendientes y reconciliar de forma idempotente por préstamo, periodo y tipo de movimiento. Mora, penalidades y estados legales requieren reglas explícitas antes de regularización automática. No ejecutar cambios financieros mientras esté restringida la cartera.

Correo y SMS se suprimen durante suspensión. Guardar la decisión sin almacenar contenido sensible en logs. Al reactivar se retoman ventanas futuras, sin enviar avisos atrasados en masa. Los callbacks legítimos de entregas previas pueden actualizar su estado técnico sin crear movimientos financieros ni nuevos envíos.

## 9. Migración de Carolina

La cartera existente será el primer tenant. Identificar a la titular mediante un flujo explícito de control de identidad. Conservar IDs, referencias, fechas, decimales, estados archivados, ajustes, ledger, configuraciones y archivos. No copiar contraseñas a Core ni enlazar por correo. Registrar el vínculo de cada usuario histórico sin atribuirle privilegios nuevos automáticamente.

Registrar cobertura externa previamente pagada con tenant, motivo, otorgante, inicio, revisión y vencimiento. La duración se decide antes del corte. Carolina seleccionará cualquiera de los cuatro periodos y autorizará personalmente el método de pago en Stripe Checkout. Coordinar el primer cobro con el fin de la cobertura externa para evitar cobro doble o interrupción. No crear suscripciones ficticias, exenciones permanentes ni cobros automáticos.

Ensayar con copia protegida autorizada en entorno aislado. Comparar conteos, claves, huérfanos, sumas decimales por préstamo y tipo, saldos derivados, fechas y referencias de pagos y refinanciaciones. Revisar diferencias sin reconstruir ledger ni corregirlas automáticamente. Verificar hashes de archivos privados y configuración sin divulgar valores. Comprobar reejecución sin duplicados y restauración. La plataforma actual continúa operativa hasta la ventana aprobada.

En el corte se bloquearán y drenarán todos los escritores, incluidas tareas y webhooks, antes de la captura consistente. Mantener una única fuente escritora. Conciliar antes de habilitar el nuevo host. La vuelta atrás debe preservar escrituras posteriores al corte mediante reconciliación explícita. Redirigir GET/HEAD seguros al nuevo dominio y configurar callbacks por separado. DNS, TLS, redirección, restauración y cobros requieren autorizaciones propias.

## 10. Pruebas y aceptación

Pruebas existentes en tests/Feature/LoanLogicTest.php, DailyLoanAccrualsTest.php y LoanClosureFlowsTest.php cubren cálculos de cuotas, creación, pagos y reaplicación, devengos, mora, legal, refinanciación, cancelación y referencias. PasswordUpdateTest y SmsModuleTest cubren flujos auxiliares. Se preparó una selección reproducible con SQLite en memoria y correo simulado. Consultar resultado de ejecución en el cierre de esta fase.

| Área | Evidencia actual | Pendiente |
| --- | --- | --- |
| Creación y cuotas | LoanLogicTest, DailyLoanAccrualsTest | Prueba de recorrido completo con dos carteras. |
| Pagos y ledger | DailyLoanAccrualsTest, reaplicación y eliminación | Conciliación integral por préstamo y referencias cruzadas en ensayo. |
| Mora y devengo | DailyLoanAccrualsTest, idempotencia y cortes | Suspensión, reanudación y duplicados por corte. |
| Legal, ajustes y cancelación | LoanClosureFlowsTest y pruebas legales en DailyLoanAccrualsTest | Caracterización específica de apertura/cierre de ajustes y auditoría. |
| Refinanciación | LoanClosureFlowsTest | Rechazo de préstamos de otra cartera. |
| Identidad y permisos | PasswordUpdateTest | SSO, recuperación, revocación, roles y fallos de Core. |
| Comercial | Sin pruebas Presto | Ciclo Sandbox, duplicados, orden de eventos y caducidad. |

Ejecutar desde un entorno desechable con APP_ENV=testing, DB_CONNECTION=sqlite, DB_DATABASE=:memory:, MAIL_MAILER=array, QUEUE_CONNECTION=sync y APP_CONFIG_CACHE apuntando a un archivo inexistente. Comando php vendor/phpunit/phpunit/phpunit --no-coverage. No usar datos ni credenciales productivos. Las pruebas existentes caracterizan el comportamiento actual y no prueban aislamiento futuro.

## 11. Riesgos, decisiones y salida

Riesgos principales. Acceso cruzado por consultas globales, códigos únicos, cachés y tareas; pérdida de historia por claves en cascada; cargos duplicados tras reactivación; inconsistencias por webhooks y múltiples escritores; vinculación incorrecta de identidad. Reducirlos con pruebas negativas, migraciones aditivas, reconciliación y auditoría.

Pendientes de intervención. Definir la duración de la cobertura externa de Carolina antes del corte y aprobar las reglas detalladas de mora y estados legales para la regularización. Confirmar permiso y ventana para respaldo/restauración y tráfico cuando corresponda. Verificar PHP web, TLS, cron efectivo, índices completos, respaldos y callbacks con alcance específico si el método requiere acceso adicional. Ninguna de estas verificaciones autoriza escrituras productivas.

Propuesta para Fase 1. Crear rama funcional desde esta base cuando se autorice. Primer corte vertical con dos carteras sintéticas y contexto de membresía, clientes y préstamos; probar denegación cruzada antes de extender a pagos, ledger, settings y trabajos. Mantener migraciones aditivas y backfill en simulación. Validar pruebas financieras e índices en MariaDB aislada. Cada unidad coherente se valida y se registra en un commit independiente. El PR 50 permanece como referencia documental sin merge ni despliegue.

### Resultado de ejecución

PHPUnit 11.5.46, PHP 8.4.7, SQLite en memoria. 86 pruebas, 517 aserciones, 1 fallo y 7 deprecaciones de PHPUnit. Falló ArchivedLoanVisibilityTest::test_client_profile_excludes_archived_loans_from_listing_and_stats por current_arrears_count esperado 0 y obtenido 1. Es un bloqueo de línea base pendiente de diagnosticar antes de la Fase 1. No se modificó lógica financiera para ocultarlo.

### Resolución posterior de la línea base

El resultado anterior se conserva como evidencia histórica. La causa fue la fecha fija del préstamo frente al reloj real. Se fijó el reloj en 2026-03-11 y se restauró después de cada prueba. Las 86 pruebas originales pasaron con 517 aserciones. La comparación de sumas se hizo compatible con DECIMAL de MariaDB sin modificar las reglas financieras. La evidencia de aislamiento y las ejecuciones posteriores figuran en [Fase 1](caona-phase-1.md).
