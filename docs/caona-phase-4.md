# Fase 4 · Política comercial y recuperación

La política aprobada sustituye el bloqueo general anterior. Core determina cobertura, impago involuntario y gracia. Presto aplica permisos, cortes históricos, continuidad, archivo y recuperación. El desarrollo depende de Presto #53 y Core #35. Los cambios se revisan en Presto #54 y Core #36. Ningún PR se fusiona o despliega en esta fase.

## Estados y transiciones

```mermaid
stateDiagram-v2
    [*] --> Activa: Cobertura confirmada
    Activa --> Activa: Renovación sin interrupción
    Activa --> Gracia: Renovación involuntaria fallida verificada
    Activa --> Suspendida: Cobertura terminada sin gracia
    Gracia --> Activa: Nueva cobertura confirmada
    Gracia --> Suspendida: Fin de gracia
    Suspendida --> Archivada: 90 días desde la suspensión efectiva
    Suspendida --> Reactivacion: Nueva cobertura confirmada
    Archivada --> Reactivacion: Nueva cobertura confirmada
    Reactivacion --> Activa: Recuperación técnica verificada
```

La gracia dura 72 horas desde el fin de la cobertura pagada anterior. Core exige evidencia de una factura de renovación fallida, firmada, procesada y asociada a la misma suscripción y al inicio del periodo. Un reintento no mueve el inicio. Una cancelación voluntaria no recibe gracia. Una contratación nueva sin pago tampoco. La cobertura manual tiene vencimiento explícito y no se convierte en una factura ficticia.

La suspensión comienza al final de cobertura o de gracia, según corresponda. El archivo comienza exactamente a los 90 días de la suspensión efectiva. Los valores se configuran mediante variables de entorno controladas por los administradores del despliegue. Los cambios deben revisarse y auditarse antes de aplicarlos. No hay borrado automático ni cierre de préstamos.

Seguridad, sincronización y disponibilidad son dimensiones independientes. Un bloqueo de seguridad prevalece sobre cualquier cobertura y deniega también el histórico. Una respuesta ausente, inválida o tardía de Core no demuestra impago ni concede gracia. Sin una verificación positiva vigente se deniegan las escrituras y los efectos externos. Se permite el histórico autorizado si existe un corte probado. Una proyección positiva dura como máximo 30 segundos y nunca más allá de su límite comercial.

## Acceso

| Módulo | Activa y gracia | Suspendida, archivada y reactivación |
| --- | --- | --- |
| Dashboard, reportes operativos, simuladores | Según rol | Denegados |
| Clientes y préstamos | Operación según rol | Consulta al corte según rol |
| Pagos, ledger, balances, mora y estado legal | Operación según capacidad | Consulta al corte según rol |
| Contratos existentes | Descarga autorizada | Copia del contrato al corte |
| Exportación ordinaria | Según rol | Solo registros del corte y permiso de exportación |
| Configuración, ajustes, reversión, cargos y refinanciación | Según capacidad | Denegados |
| Miembros | Administración autorizada | Solo revocación de accesos, sin altas ni ampliaciones |
| SMS y correos | Según rol y conciliación | Denegados |
| Identidad, seguridad, facturación y soporte | Según autorización | Disponibles según autorización |
| Recuperación integral | Procedimiento independiente | Solicitud del propietario y aprobación independiente |

| Capacidad local en operación normal | Propietario | Administrador | Operador | Lector |
| --- | --- | --- | --- | --- |
| Consultar clientes y préstamos, exportar y simular | Sí | Sí | Sí | Sí |
| Crear y editar clientes, crear préstamos, registrar pagos | Sí | Sí | Sí | No |
| Eliminar clientes, revertir pagos, cancelar o archivar préstamos | Sí | Sí | No | No |
| Ajustes, cargos legales y consolidación | Sí | Sí | No | No |
| Configuración funcional de cartera | Sí | Sí | No | No |
| Enviar SMS | Sí | Sí | Sí | No |
| Administrar miembros y facturación | Sí | No | No | No |

Durante suspensión se aplica además la restricción de la tabla anterior. La matriz exacta está en `app/Tenancy/TenantCapabilities.php`. El administrador global no adquiere acceso financiero por su rol comercial.

## Corte histórico

`WorkspaceCommercialService` recibe de Core el instante efectivo de suspensión. `HistoricalPortfolio` crea una captura única por cartera y corte dentro de la transacción de proyección. Antes comprueba que la guardia de escrituras existía en el corte, que no hubo escrituras de dominio desde ese instante y que no existen pagos o asientos con fecha posterior ya registrados. Captura campos de clientes, préstamos, pagos, ledger, mora calculada al corte y contratos generados con la plantilla vigente. Las rutas históricas consultan exclusivamente esa captura por cartera. No usan los balances actuales del motor.

Si la suspensión se descubre tarde y la captura no puede demostrarse fiel, se registra como no disponible. La vista y la exportación ordinaria afectadas devuelven 423. No se reemplaza el corte por datos actuales. Un operador debe revisar respaldos y trazas en un entorno autorizado para establecer una reconstrucción verificable. La recuperación integral independiente permite solicitar los datos propios disponibles, identificados expresamente como actuales, con aprobación específica.

Las capturas agregan datos personales y financieros sensibles. Requieren los mismos controles de acceso, cifrado de almacenamiento, respaldo y conservación que la base. La generación actual recorre los registros dentro de una transacción y debe medirse con volúmenes reales antes del corte. No se implementa eliminación automática.

El renderizador compartido conserva literalmente la plantilla predeterminada anterior, incluida su codificación heredada. Una corrección editorial de esa plantilla requiere una revisión separada para evitar cambios silenciosos en documentos.

## Continuidad y reactivación

Los procesos internos identificados ejecutan devengos contractuales, mora y evaluación legal durante los primeros 90 días de suspensión confirmada. No envían comunicaciones ni inician acciones legales externas. Cuando Core está inaccesible, hay bloqueo de seguridad o la evidencia es incierta, tampoco se ejecuta continuidad. El archivo detiene los procesos automáticos.

Tras nueva cobertura confirmada, `commercial:resume-accruals` recupera préstamos por lotes y cursor durable. Cada préstamo y el cursor se actualizan bajo la misma transacción y bloqueo de cartera. Se reutilizan los motores existentes y los cortes ya contabilizados. El verificador compara deltas decimales del ledger y saldos, considerando el orden de contabilización y los asientos legales retroactivos que admite el motor actual. Una discrepancia detiene el préstamo y no avanza su cursor. Si cambia el día durante la recuperación se inicia otra pasada. La falta de verificación vigente pausa la recuperación.

Una vez completada la recuperación técnica, el propietario puede registrar hechos externos, incluidos pagos retroactivos mediante el servicio existente. Debe revisar intereses, mora y estado legal antes de confirmar la conciliación. La mensajería permanece detenida hasta esa confirmación. Los trabajos de correo anteriores a la recuperación se descartan y no se reproducen automáticamente. La fecha comercial confirmada se conserva. No se cobran periodos sin cobertura ni se condonan facturas existentes.

## Recuperación integral independiente

1. El propietario autenticado solicita recuperación con referencia del caso y propósito en la pantalla de estado.
2. Un operador de plataforma distinto verifica la identidad y autorización del solicitante mediante el procedimiento de soporte. Registra su referencia de revisión y aprueba la solicitud. La aplicación no concede al operador acceso a los datos financieros.
3. El propietario vigente descarga una sola vez el archivo JSONL durante las 24 horas de aprobación. Se revalidan membresía, propiedad, seguridad y habilitación del operador. La autorización exige una decisión comercial y de seguridad vigente de Core. Si la verificación está vencida y Core no responde, la descarga integral se deniega. El archivo contiene registros de la cartera, configuraciones permitidas y archivos locales de configuración en fragmentos. Los campos ocultos del proveedor y las credenciales globales quedan excluidos.
4. Verificar el registro final `complete` antes de aceptar la descarga. Si la conexión falla o la autorización cambia, solicitar una nueva revisión. Registrar la entrega por el canal seguro de soporte y proteger el archivo como información sensible.

El registro de auditoría conserva actor, cartera, referencia y transición. La descarga es una excepción explícita para portabilidad y soporte. La exportación ordinaria siempre permanece limitada al corte.

## Configuración y operación

- Core usa `PRESTO_RENEWAL_GRACE_HOURS` con valor inicial 72. Un valor inválido no concede gracia.
- Presto usa `PRESTO_ARCHIVE_DAYS` con valor inicial 90. Valores fuera de 1 a 3650 deniegan la decisión.
- La proyección M2M usa una clave dedicada distinta de la de contratación, alcance `workspaces:status:read` y endpoint exclusivo de Sandbox. Verificar `PRESTO_COMMERCIAL_ENABLED`, `PRESTO_WORKSPACE_STATUS_KEY` y el origen HTTPS autorizado de Core.
- Programar `schedule:run` en el entorno autorizado. La recuperación se intenta cada minuto y las tareas existentes conservan sus horarios. No habilitar los modos de desarrollo heredados en producción.
- Preparar las migraciones aditivas con `php artisan migrate` únicamente en entornos autorizados. No ejecutar migraciones productivas como parte de esta fase.

## Aceptación y riesgos

Las pruebas cubren límites temporales, interrupciones, dos carteras, permisos, consultas al corte, exportación, continuidad, archivo, reactivación y concurrencia. El inventario está en [escritores](caona-phase-4-writers.md) y las pruebas externas en [Sandbox](caona-phase-4-sandbox.md).

| Suite completa | Pruebas | Aserciones | Omitidas |
| --- | ---: | ---: | ---: |
| Presto SQLite | 215 | 1608 | 8 |
| Presto MariaDB 11.4 aislada | 215 | 1692 | 0 |
| Core SQLite | 445 | 2832 | 2 |
| Core MariaDB 11.4 aislada | 445 | 2832 | 2 |

Todas terminaron sin fallos. Presto informa siete advertencias de metadatos antiguos de PHPUnit. Las pruebas que requieren concurrencia real se ejecutan en MariaDB. Ambas aplicaciones compilaron el frontend.

La comparación de una cartera continua y otra archivada verifica balances y asientos decimales bajo las mismas condiciones. MariaDB prueba dos trabajadores sobre 106 préstamos. La prueba de pagos retroactivos después del archivo verifica la fecha real, la aplicación contable, la mora y la eliminación del cargo legal automático cuando el recálculo lo exige. Las pruebas existentes del motor mantienen sus escenarios financieros originales.

Quedan pendientes el endpoint HTTPS persistente de staging, la política fiscal, la validación jurídica de mora, cargos legales y conservación, y el ensayo y conciliación de la migración real. Los cortes no reconstruibles requieren revisión administrativa. Las escrituras SQL directas nuevas deberán incorporarse a la guardia y al inventario. Una respuesta ambigua del proveedor exige conciliación antes de reenviar. No se probaron datos reales ni se modificaron producción, DNS, Stripe Live o Vamo.
