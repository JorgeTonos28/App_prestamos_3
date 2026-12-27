# Diagnóstico y adopción incremental de Presto en Caona Labs

**Fase 0 cerrada.** Las decisiones aprobadas, el inventario y el contrato propuesto están en [la especificación de Fase 0](caona-phase-0.md). Esta especificación prevalece sobre las propuestas iniciales siguientes.

Fecha de revisión 26 de diciembre de 2026. Base local `main` en `e09cba0`, sincronizada con `origin/main` al revisar. Este documento define una propuesta de trabajo. No autoriza cambios en producción, cobros, DNS ni migraciones de datos reales.

## 1. Situación observada

Presto es una aplicación Laravel 11, PHP 8.2+, Inertia 2, Vue 3, Tailwind y Vite. El negocio actual administra una sola cartera. `Loan`, `Client`, `Payment` y `LoanLedgerEntry` relacionan préstamos, clientes, pagos y movimientos. Los servicios de intereses, mora, pagos, refinanciación y estado legal concentran reglas que deben conservarse. Los saldos proceden del ledger y cualquier ajuste financiero debe pasar por sus operaciones contables.

Las rutas web usan principalmente `auth`; el modelo `User` emplea contraseña local. Hay inicio y cierre de sesión, cambio de contraseña y perfil. En `routes/auth.php` no aparecen registro ni recuperación públicos. No se encontró un sistema de organizaciones, membresías, políticas por recurso, suscripciones o bloqueo comercial de solo lectura en el código revisado. La presencia de `verified` en el dashboard no prueba verificación obligatoria para toda la aplicación. Hay Sanctum como dependencia, sin una API de negocio registrada en las rutas examinadas.

Los controladores, consultas de servicios y tareas consultan datos globales. `Setting` usa claves únicas globales y contiene preferencias de cartera, avisos y SMS. Los códigos de clientes y préstamos y el identificador nacional tienen restricciones únicas globales. El dashboard usa caché; los comandos de devengo, mora, legales, correo y SMS operan sobre la cartera sin contexto de tenant. Los webhooks de LabsMobile requieren revisión específica. Existen pruebas de flujos financieros, contraseñas, SMS, visibilidad y rendimiento. Es indispensable preservar su comportamiento.

Core en GitHub expone Passport, Identity, cuentas, organizaciones, App Registry, entitlements y Billing con Stripe. El catálogo público de productos es distinto del registro técnico. El resolvedor de derechos deniega cuentas o apps inactivas. La integración de Vamo aporta un ejemplo de vínculo comercial y licencias con estados diferenciados. Su `LeagueContextResolver` representa lectura restringida y su resolvedor de licencia distingue restricciones de seguridad de falta de cobertura. Son contratos específicos de Vamo, no endpoints reutilizables por Presto. La lectura de código de `main` de Core y Vamo no acredita su configuración en producción.

No se inspeccionó el servidor productivo, sus bases, versiones, cron ni configuración. El único usuario actual y la propiedad de los datos son información aportada por el propietario. La versión desplegada, volúmenes, motores, archivos, credenciales e integraciones reales siguen pendientes de inventario autorizado.

## 2. Decisión de arquitectura

| Componente | Tratamiento | Alcance |
| --- | --- | --- |
| Motor financiero y ledger | Conservar y adaptar | Mantener IDs, importes, fechas y relaciones. Añadir contexto explícito sin cambiar fórmulas. |
| Interfaz Inertia/Vue | Conservar y adaptar | Incorporar selector de cartera cuando corresponda, estado de acceso, administración y diseño responsive. |
| Usuarios locales | Adaptar | Mantener IDs para referencias históricas; vincular identidad global verificada. Delegar credenciales y recuperación a Core. |
| Configuración y notificaciones | Adaptar | Separar preferencias por tenant, claves de infraestructura y secretos de proveedor. Aislar registros, cachés y entregas. |
| Registro y acceso | Integrar | Core es autoridad de identidad y estado global. Presto conserva membresías, roles operativos y autorización de cada recurso. |
| Comercial | Integrar | Core registra producto técnico, precios, facturación y derechos. Presto aplica la decisión comercial por cartera. |
| Panel general | Integrar y ampliar | Core administra identidades, catálogo y suscripciones; Presto administra carteras, membresías y soporte autorizado. |
| Hosting y dominio | Sustituir gradualmente | Nuevo host HTTPS; redirección controlada del anterior tras validar migración y dependencias. |

Se propone un monolito modular y una base relacional por aplicación con aislamiento por filas. Cada cartera constituye un tenant y es la unidad pagadora propuesta. Una persona puede pertenecer a varias carteras. Modelar `tenants` y `tenant_memberships` con propietario explícito y relación estable al identificador público de la cuenta de Core. La correspondencia organización/cuenta de Core se confirmará en el contrato antes de crearla. No duplicar usuarios de Core ni contraseñas como mecanismo alternativo.

Asignar tenant a clientes, préstamos y recursos dependientes según su propiedad. Para datos hijos puede derivarse por padre cuando se garantice la relación; preferir claves e índices que impidan referencias cruzadas en operaciones críticas. Las claves de negocio pasan a ser únicas por tenant según corresponda. Los códigos se generan bajo bloqueo o restricción y reintento. Aplicar contexto autenticado, policies y consultas filtradas a rutas, búsquedas, exportaciones, archivos, métricas, cachés, jobs y webhooks. No aceptar un `tenant_id` del navegador como prueba de pertenencia. Evitar un scope global que impida auditorías autorizadas o filtre silenciosamente tareas sin contexto.

Roles iniciales propuestos de Presto
- Propietario administra su cartera, membresías y facturación. Debe quedar al menos un propietario activo.
- Administrador opera la cartera y gestiona permisos delegados sin transferir propiedad ni administrar cobros salvo permiso explícito.
- Operador registra clientes, préstamos y pagos según permisos; lector consulta sin escribir.
- Personal de Core administra el producto según rol y MFA. No obtiene acceso automático al detalle financiero de carteras. El soporte excepcional requiere autorización, motivo, caducidad y auditoría.

Core gestiona alta, verificación, recuperación, seguridad y Google cuando esté habilitado. Usar Passport Authorization Code, callback exacto, `state` y PKCE según contrato, sesión host-only segura y CSRF. El ID global inmutable vincula al usuario local; nunca enlazar por coincidencia de correo. La titular actual deberá demostrar control de ambas identidades o pasar por un procedimiento de vinculación manual auditado. Conservar referencias históricas aun si se revoca una membresía. Las invitaciones caducan y se aceptan con identidad verificada.

## 3. Suscripciones y suspensión

Propuesta de precios en USD por cartera, calculados sobre USD 39 al mes. Son importes por periodo, sin impuestos. Los cuatro periodos y descuentos fueron aprobados para el diseño. No se han creado precios cobrables.

| Periodo | Descuento propuesto | Total | Equivalente mensual |
| --- | --- | ---: | ---: |
| Mensual | 0 % | 39,00 | 39,00 |
| Trimestral | 5 % | 111,15 | 37,05 |
| Semestral | 15 % | 198,90 | 33,15 |
| Anual | 20 % | 374,40 | 31,20 |

La escala aprobada es 0 %, 5 %, 15 % y 20 %. Los precios y monedas deben fijarse en Core/Stripe con importes enteros en centavos, IDs separados por ambiente y un único escritor comercial.

Crear un contrato específico y versionado para Presto que resuelva por cuenta y tenant el estado, vigencia, derecho de acceso, causa y revisión. Autenticar servicios mediante Passport con scopes exclusivos, principal y ambiente separados. Core verifica firma de webhooks Stripe, persiste eventos idempotentes y proyecta derechos; contemplar reordenamiento, duplicados y reconciliación. El portal de cliente y Checkout se alojan en Stripe mediante Core. No crear cobros automáticamente a la titular durante la migración. Reconocer la cobertura pagada externamente de Carolina mediante un registro temporal auditado, con inicio y vencimiento explícitos. Coordinar el primer cobro de Stripe al finalizar esa cobertura, previa autorización personal en Checkout. No conceder una licencia permanente ni simular pagos. La duración se decidirá antes del corte.

Propuesta de estados y experiencia
- Activa y pagada hasta fecha confirmada permite operar según permisos.
- Pago vencido o cancelación al finalizar la cobertura permite consultar datos existentes después del vencimiento, con aviso persistente, fecha y acceso del propietario a regularizar. Ocultar controles de edición y rechazar escrituras de servidor, incluidas rutas, acciones de cálculo que muten, SMS y tareas automáticas.
- La cancelación al final del periodo conserva operación hasta el vencimiento. Si no existe evidencia comercial vigente, no se concede escritura; una caída de Core no equivale a suspensión de seguridad. Definir vigencia corta de evidencia autenticada, reintento y pantalla de estado. Nunca prolongar la vigencia por fallos.
- Identidad bloqueada, membresía revocada o sospecha de seguridad deniega acceso a datos incluso en lectura. El propietario elegible puede gestionar el pago mediante un canal seguro. Separar esta causa del impago.
- Durante la suspensión no se contabilizan devengos ni cambios financieros. Al reactivar se calculan los devengos contractuales según las reglas originales y se reconcilian por préstamo, periodo y tipo de movimiento. Mora, penalidades y transiciones legales requieren reglas explícitas antes de regularización automática. No se envían mensajes atrasados en masa.

## 4. Plan por fases

Cada fase termina con validación, commits pequeños por unidad coherente y evidencia de aceptación. No avanzar a la siguiente si falla su criterio de salida. Los cambios de Core y Presto se coordinan mediante contratos compatibles y revisables.

### Fase 0 · Línea base y decisiones

Inventariar rutas, esquema, datos sintéticos representativos y procesos. Registrar estado de `main`, contratos de Core y diferencias conocidas. Añadir pruebas de caracterización para pagos, devengos, refinanciación, legal, ajustes y consultas. Unidad pagadora, descuentos, política de suspensión y titular confirmados. El responsable y la ventana del corte se definirán antes de la publicación. Solicitar por separado una lectura productiva acotada cuando sea necesaria. Salida con mapa de dependencias y pruebas reproducibles.

### Fase 1 · Aislamiento de cartera

Migraciones aditivas de tenants y membresías, columnas inicialmente opcionales y restricciones escalonadas. Incorporar contexto validado, policies, ámbito de configuración, códigos, caché y tareas. Añadir backfill en modo simulación, reejecutable y con reporte de huérfanos. Empezar por el recorrido cliente → préstamo → pago → ledger y extender a consultas, ajustes, archivos, SMS y procesos programados. Salida con pruebas negativas entre dos tenants y conciliación de saldos. No activar restricciones obligatorias hasta resolver filas sin asignar.

La implementación y sus verificaciones de desarrollo están documentadas en [Fase 1](caona-phase-1.md). La aceptación del PR funcional precede a cualquier fase posterior.

### Fase 2 · Identidad y membresías

Registrar Presto como cliente de Identity en Core con URI exacta. Implementar callback, vinculación explícita, sesiones, invitaciones y administración de roles. Mantener un mecanismo transitorio restringido para usuarios aún no vinculados; una identidad migrada no puede eludir Core mediante contraseña local. Probar alta, verificación, recuperación en Core, revocación, cambio de cartera y acceso denegado. Salida con recorrido completo y plan de retiro del acceso local.

### Fase 3 · Comercial y panel

Crear app y catálogo técnico de Presto en Core, precios por periodo y ambiente, derechos y contrato de licencia específico. Implementar panel general de Core para usuarios y facturación, y panel de Presto para carteras, miembros, estado y soporte autorizado. Probar Checkout y Portal en Sandbox, firma, idempotencia, renovación, cancelación, impago y reconciliación. No habilitar compras Live durante estas pruebas. Salida con decisión comercial verificable por tenant y auditoría.

### Fase 4 · Modo lectura y experiencia web

Aplicar una política central server-side de mutación por tenant y estado de licencia. Integrarla con controladores, procesos automáticos y servicios; permitir únicamente excepciones explícitas como autenticación y regularización. Mostrar avisos, estado, permisos y acceso al portal de pago. Validar móvil web en anchos 390, 768 y 1440, teclado y estados de error. Probar acceso directo a endpoints, sesiones antiguas y caída de Core. Salida con pruebas de regresión financiera y de seguridad.

### Fase 5 · Ensayo de migración

El [ensayo sintético y procedimiento de migración](caona-phase-5.md) documentan las restauraciones aisladas, la conciliación y las condiciones del corte. La migración real requiere autorización independiente.

Con una copia protegida y autorizada, inventariar esquema, conteos, integridad referencial, ledger, fechas, settings y archivos. Conservar IDs y relaciones, incluidos actores históricos. Vincular toda la cartera a un tenant de la titular verificada; dejar excepciones sin asignar en revisión. Importar a un entorno aislado, ejecutar migraciones aditivas con `php artisan migrate`, comparar conteos, sumas por préstamo y tipo de movimiento, saldos y muestras funcionales. Probar restauración y repetición sin duplicados. Eliminar copias de trabajo solo según retención aprobada. Salida con acta de conciliación sin datos personales en Git.

### Fase 6 · Corte controlado

Preparar DNS, TLS, hosting, configuración, cron y colas del nuevo host. Definir ventana y responsables; requerir autorización específica para archivos, esquema, datos, tráfico y cobros. Detener escritores y drenar trabajos antes de la captura consistente; incluir webhooks. Respaldar y verificar recuperación, importar la última versión, reconciliar y habilitar inicialmente acceso de la titular sin cobro automático. Cambiar tráfico solo tras aceptación funcional. Redirigir GET/HEAD antiguos al host nuevo conservando rutas seguras; migrar callbacks y webhooks mediante configuración específica antes de retirar el receptor anterior. No redirigir POST ni tokens indiscriminadamente. Mantener una única fuente escritora. Si falla la aceptación, detener escrituras y volver al origen mediante procedimiento aprobado que preserve cualquier cambio posterior al corte.

### Fase 7 · Apertura y seguimiento

Tras la aceptación, habilitar registro y cobros Live mediante autorización independiente. Verificar creación de cartera, compra, renovación, suspensión y recuperación con observabilidad y auditoría. Vigilar errores, colas, webhooks, conciliación y aislamiento. Retirar accesos y rutas legacy solo cuando la ventana de recuperación y la vinculación estén confirmadas. Cerrar con evidencia de operación y pendientes.

## 5. API y móvil

La web responsive cubre el uso inicial en teléfono. No se propone una aplicación nativa ni una API pública general sin consumidor confirmado. Sí se requiere el contrato servidor a servidor con Core y los webhooks comerciales y de mensajería. Si aparece un cliente móvil concreto, versionar endpoints, recursos y permisos sobre los mismos servicios de dominio, con tokens de alcance limitado y pruebas de aislamiento. Sanctum instalado no sustituye el contrato federado.

## 6. Riesgos y verificación operativa

- Un filtro faltante puede exponer datos financieros. Probar dos tenants en búsquedas, referencias cruzadas, caché, jobs, archivos y rutas de escritura.
- El ledger y sus relaciones históricas no se recalculan durante una copia. Comparar sumas y hashes normalizados, además de conteos y referencias. Evitar cascadas que eliminen historia financiera.
- Los datos de SMS y sus tokens son sensibles. Separar configuración de cartera de secretos del proveedor y verificar callbacks, costes y destinatarios antes de habilitar envíos.
- El código local no acredita la versión de producción. Inventario, respaldo, migración, cambio de tráfico y rollback requieren alcances específicos conforme a `safe-production-ops`. No se efectuó conexión al hosting, extracción de datos ni cambio en servicios externos.
- Antes del corte faltan verificar runtime web/CLI, topología y permisos, dominio, trabajos, capacidad, copias restaurables y contratos activos de Core. Solicitar un alcance de lectura acotado para el entorno y cuenta concretos. No registrar secretos ni datos de clientes en el repositorio.

## Fuentes de revisión

- Código local de rutas, modelos, migraciones, servicios, comandos y pruebas.
- [Core API](https://github.com/JorgeTonos28/caonalabs_web_portal/blob/main/routes/api.php), [resolución de derechos](https://github.com/JorgeTonos28/caonalabs_web_portal/blob/main/app/Services/Entitlements/EntitlementResolver.php) y [licencia Vamo](https://github.com/JorgeTonos28/caonalabs_web_portal/blob/main/app/Services/Vamo/LeagueLicenseResolver.php).
- [Contexto de liga de Vamo](https://github.com/JorgeTonos28/Vamo_al_game/blob/main/app/Services/Tenancy/LeagueContextResolver.php) y [contrato de identidad](https://github.com/JorgeTonos28/caonalabs_web_portal/blob/main/docs/identity/vamo-owner-status-contract.md).
