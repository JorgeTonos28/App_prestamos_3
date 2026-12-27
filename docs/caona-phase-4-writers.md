# Fase 4 · Inventario previo de escritores

Base aprobada `ebdab58f782f086654df4bad4105c475c3402589`. Inventario realizado antes de modificar código. Las referencias corresponden al código de Presto de Fase 3.

| Entrada | Escritores y efectos | Control previsto |
| --- | --- | --- |
| `clients.store/update/status/destroy` | `ClientController` crea, modifica y elimina clientes. | Autorización local y comercial en la transacción HTTP. |
| `loans.store` | `LoanController::store` escribe préstamos, desembolsos, consolidaciones y ledger. Invoca motores de intereses, pagos y estado legal. | Transacción comercial exterior y controles de servicios. |
| `loans.cancel/archive/adjustments/legal-fees` | `LoanController` modifica estado, ajustes y asientos, incluido un update masivo al archivar. | Control comercial para toda la operación, incluido el lote. |
| `loans.payments.store/destroy` | `PaymentController` y `PaymentService` registran, revierten y reaplican pagos, purgan y recalculan asientos derivados. | Control al iniciar y antes de confirmar. Proteger los métodos de dominio reutilizables. |
| Consolidación y refinanciación | `LoanController::store` y `RefinanceService::refinance` mueven estados y asientos de origen y destino. | Mismo tenant, transacción y control de escritura. |
| Interés y mora | `InterestEngine::accrueUpTo`, `LateFeeService::checkAndAccrueLateFees`, `PaymentService::postAccrualsThroughDueDates` y `recalculateLedgerBalances`. | Control en los métodos que escriben y bloqueo de préstamo durante el devengo. Las funciones calculate son de lectura. |
| Legal | `LegalStatusService::moveToLegalIfNeeded/ensureLegalEntryFeeExists/recalculateLegalEntry` modifica estado y cargos. | Control comercial, transacción y revisión de duplicados bajo bloqueo. |
| Configuración | `SettingsController::update` guarda parámetros financieros, mensajería y archivos. | Control comercial de la mutación completa. |
| Cron y comandos | `routes/console.php`, `RunTenantTask`, `RunDailyLoanAccruals`, `UpdateLegalLoans`, `SendOverdueEmails`, `SendOverdueSms`, `SendAdminLoanStatusSummary`. | Verificar cada cartera en ejecución. Saltar las suspendidas sin modificar cortes ni enviar mensajes. |
| Mensajería | `SmsController`, `SmsDispatchService::send`, `DeliverTenantEmail` y el envío de correo legado de los comandos. `labsmobile:send-test` es una prueba de proveedor no acotada. | Revalidar al ejecutar y antes del envío. Mantener la prueba de proveedor fuera del modo multicar­tera. No reproducir mensajes atrasados. |
| Callback SMS | `LabsMobileWebhookController` actualiza únicamente el comprobante de entrega después de autenticar al proveedor y resolver el tenant. | Permitir evidencia técnica de un envío ya efectuado. Nunca iniciar envíos ni modificar finanzas. |
| Lecturas y exportaciones | `DashboardController`, `ClientController::show`, `LoanController::show/legalIndex/legalSummary/downloadLegalContract` calculan vistas y documentos; consultas agregadas con DB::raw. | Conservar lectura y exportación con identidad y rol vigentes. Verificar que no escriban. |
| Administración técnica | `tenants:backfill-legacy`, `tenants:stage-assets`, migraciones, identidad, membresías, operadores y auditoría comercial. | Contratos administrativos propios, fuera de la política financiera. No conceden acceso a finanzas. Restringir operaciones de datos financieros a procedimientos explícitos. |

## Límite de Core

El contrato de Fase 3 `/api/v1/workspaces/.../status` exige un token de usuario propietario y una prueba ligada al propietario. Un operador, lector o proceso de cola no dispone de ese token. Guardarlo para tareas de fondo expondría credenciales personales. Una proyección de 30 segundos no basta para renovar derechos de forma autónoma. Se requiere una lectura M2M de solo estado, acotada a la aplicación y ambiente, mediante un cliente dedicado. El contrato comercial y las operaciones Stripe existentes permanecen intactos.
