# Fase 4 · Inventario de escritores

Base de desarrollo de Presto #53. Este inventario incluye entradas HTTP, servicios, tareas y excepciones técnicas. Las consultas masivas y SQL directo no disparan eventos Eloquent. Toda nueva vía de escritura requiere revisión explícita.

| Entrada | Efecto | Control |
| --- | --- | --- |
| `clients.store/update/status/destroy` · ClientController | Clientes y eliminación lógica | Capacidad local, transacción comercial y guardia del modelo |
| `loans.store` · LoanController | Préstamos, desembolsos y consolidación | Capacidad, transacción por cartera y relaciones validadas |
| `loans.cancel/archive` · LoanController | Estado y asientos, actualización masiva al archivar | Transacción comercial exterior y nueva comprobación antes de confirmar |
| `loans.payments.store/destroy` · PaymentController y PaymentService | Registro, reversión y reaplicación de pagos y ledger | Permiso específico y bloqueo de préstamo dentro de la transacción |
| `loans.adjustments.open/close` · LoanController | Ajustes y asientos | Capacidad de ajustes, guardia comercial |
| `loans.legal-fees.store` · LoanController | Cargos legales | Capacidad específica y transacción comercial |
| RefinanceService y consolidación | Préstamos de origen y destino, relaciones y asientos | Contexto único de cartera y transacción del escritor |
| InterestEngine, LateFeeService, PaymentService | Devengos y saldos derivados | Operación financiera autorizada con bloqueo de préstamo |
| LegalStatusService | Estado y cargos legales internos | Capacidad de continuidad o recuperación, sin acciones externas |
| `settings.update` · SettingsController | Configuración funcional, plantillas y archivos | Permiso de configuración y transacción comercial. Tarifas y credenciales de plataforma fuera del alcance de la cartera |
| `sms.send` · SmsDispatchService | Registro y entrega externa | Revisión de cartera y conciliación antes del envío. La respuesta ambigua no se reintenta automáticamente |
| `tenants:run loans:daily-accrual` | Interés, mora y estado legal | Lista cerrada de tareas, contexto explícito, continuidad solo en activa, gracia o suspensión dentro de plazo |
| `tenants:run loans:update-legal-status` | Estado legal interno | Misma capacidad de continuidad y bloqueos por préstamo |
| `tenants:run loans:send-overdue-emails` y `send-admin-status-summary` | Encolado de correos | Job con cartera, verificación antes de enviar y descarte de trabajos anteriores a la recuperación |
| `tenants:run loans:send-overdue-sms` | SMS de cobranza | Verificación comercial y conciliación antes del envío |
| `commercial:resume-accruals` | Recuperación financiera por lotes | Solicitud durable, cursor y verificación vigente en cada transacción |
| `webhooks.labsmobile.delivery` | Resultado de entrega ya realizada | Token del proveedor, referencia única, contexto de la notificación, bloqueo e idempotencia. Sin nuevos envíos |
| `tenants.members.update` e invitaciones | Permisos y membresías | Propietario vigente. Durante suspensión solo revocaciones, sin ampliaciones |
| `portfolio.reconciliation.confirm` | Confirmación de hechos externos | Propietario activo y cobertura vigente, auditoría |
| `portfolio.recovery.*` y `platform.recovery.approve` | Autorización y consumo de descarga integral | Propietario y operador independientes, expiración, un solo uso y auditoría |
| `commercial.*` y `platform.commercial.*` | Vínculo, contratación y estados | Contrato Core por cartera y rol comercial. Sin acceso financiero implícito |

Las vistas de consulta no deben ejecutar motores que escriben. Las rutas históricas, los filtros y las exportaciones leen capturas inmutables. El dashboard y la configuración operativa se bloquean durante suspensión. El contenido compartido por Inertia fuera de rutas operativas se limita a presentación.

Los comandos de respaldo, restauración, migración de estructura y mantenimiento autorizado tienen contratos administrativos separados. `tenants:backfill-legacy` requiere validaciones propias y no forma parte del ciclo comercial. El comando de prueba directa de LabsMobile está deshabilitado en modo multicar­tera. Las tareas nuevas no deben usar una excepción general por ejecutar en CLI.

La guardia de modelos protege escrituras Eloquent individuales. El middleware y las transacciones cubren las actualizaciones masivas del controlador y los métodos de servicio que las realizan. El callback técnico es una excepción limitada al resultado de un envío previo. Se debe revisar cada nuevo `DB::table`, `update`, `delete`, `insert` y consulta sin alcance antes de incorporarlo.
