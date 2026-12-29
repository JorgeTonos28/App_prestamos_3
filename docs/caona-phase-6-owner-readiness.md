# Presto · Preparación comercial y de migración

**Estado** Preparación técnica para revisión. No autoriza extracción, despliegue, cobros reales ni corte. Los borradores legales no están aprobados.

## Decisión de precios

Los precios finales por periodo son los siguientes. Los descuentos se calculan respecto de USD 39 por mes.

| Periodo | Precio final USD | Base de comparación USD | Descuento |
| --- | ---: | ---: | ---: |
| Mensual | 39.00 | 39.00 | 0 % |
| Trimestral | 111.15 | 117.00 | 5 % |
| Semestral | 198.90 | 234.00 | 15 % |
| Anual | 374.40 | 468.00 | 20 % |

Los importes incluyen los impuestos aplicables. El desglose fiscal no puede aumentar el total anunciado por efecto del impuesto. La jurisdicción, clasificación fiscal y obligaciones de registro y declaración requieren confirmación profesional.

## Inspección fiscal de Stripe

Consulta autorizada de solo lectura del 29 de diciembre de 2026. No se modificaron productos, precios, registros, sesiones, cuentas ni configuraciones.

| Superficie | Evidencia observada | Alcance |
| --- | --- | --- |
| Cuenta Caona Labs en Live | Tax Settings indicó `active`, comportamiento predeterminado `inferred_by_currency`, código predeterminado `txcd_10103001` y domicilio de empresa en Estados Unidos. | La configuración activa no demuestra registros fiscales ni cumplimiento. |
| Registros Live | La consulta de registros devolvió cero. | No determina por sí sola dónde existe obligación de registro. |
| Vamo Live | Producto activo y cuatro precios USD con comportamiento fiscal `unspecified`. Una sesión de Checkout consultada indicó `automatic_tax.enabled=false`. | Es una muestra de una sesión. No se extrapola a todas las operaciones de Vamo. |
| Presto Live | No se encontró producto activo de Presto en el listado consultado. | No hay precio Live de Presto validado. |
| Presto Test | Producto dedicado y cuatro precios de 3900, 11115, 19890 y 37440 unidades menores. Los precios figuran como `exclusive`; el producto no tenía código fiscal asignado. Core configuró la opción fiscal de prueba de forma provisional. | Los precios Test no cumplen por sí solos la política final. No se cambiaron. |

Stripe Tax puede calcular y recaudar el impuesto cuando se configura correctamente, según la integración y los registros pertinentes. El propietario debe determinar obligaciones, registrar la empresa donde corresponda y comprobar los servicios de declaración y remisión efectivamente contratados. No se presume que Stripe presente declaraciones o remita todos los impuestos. Un profesional debe confirmar las jurisdicciones, categoría, registro, recaudación, facturación y tratamiento de precios incluidos.

### Ajuste mínimo propuesto

1. Aprobar con asesoría fiscal las jurisdicciones, código del producto y obligaciones. Documentar la decisión y si procede `automatic_tax`.
2. Crear en Core un catálogo Live exclusivo de Presto con cuatro precios recurrentes USD, importes aprobados y `tax_behavior=inclusive`. Si un precio ya quedó fijado como exclusivo, crear un precio nuevo y versionar su asociación. No cambiar los precios de Vamo ni sus suscripciones.
3. Exigir en Core que el catálogo verifique moneda, importe, intervalo, producto y comportamiento inclusivo. Configurar Checkout para el tratamiento aprobado, verificar el total y la factura y comprobar que no se sumen impuestos al precio final. La opción automática requiere la configuración y registros pertinentes.
4. Validar en Test con precios inclusivos nuevos antes de cualquier habilitación Live. La activación del catálogo, claves, portal y webhooks Live requiere autorización independiente. El código de esta entrega solo expone consulta Live deshabilitada por defecto. La contratación Live de Presto sigue bloqueada hasta implementar y validar el flujo comercial y fiscal aprobado.

Referencias técnicas de Stripe

- [Configuración de Stripe Tax](https://docs.stripe.com/tax/set-up)
- [Precios y comportamiento fiscal](https://docs.stripe.com/tax/products-prices-tax-codes)
- [Registros fiscales](https://docs.stripe.com/api/tax/registrations)
- [Facturación con Stripe Tax](https://docs.stripe.com/tax/invoicing)
- [Declaración y remisión](https://docs.stripe.com/tax/filing)

## Excepción comercial histórica

El caso histórico tiene deudas anteriores que el propietario gestionará fuera de Stripe. No existe un periodo prepagado que deba convertirse en cobertura. No se crearán facturas, pagos, periodos diferidos ni suscripciones ficticias. Los importes anteriores se mantienen fuera del contrato nuevo. La evidencia individual y la identificación de la persona se custodiarán fuera de Git.

Core incorpora una autorización excepcional de duración limitada, ligada a una única cartera Live de Presto, con actor, motivo, referencia y vencimiento explícitos. Se administra desde la sección de excepciones comerciales del panel de Core con autorización administrativa y MFA. El operador puede solicitar la activación o revocar la excepción. No se renueva automáticamente y no vuelve a aplicarse después de existir cobertura pagada. El bloqueo de seguridad prevalece. La fecha de finalización efectiva es la primera entre vencimiento, solicitud de activación y revocación.

La administración y la consulta Live están deshabilitadas por defecto. La excepción no crea una cuenta ni un vínculo por correo. Se requiere aprovisionar y verificar la cuenta comercial de la cartera y su propietario mediante el procedimiento de corte autorizado.

Cuando el administrador solicite activación, Core devuelve `activation_required` con el corte efectivo y sin cobertura pagada. Presto conserva acceso a identidad, facturación, soporte y recuperación autorizada, y muestra el aviso. La contratación deberá abrir Checkout de Core, iniciar el periodo con el primer pago ordinario confirmado y proyectar esa cobertura a la misma cartera. El retorno del navegador no concede acceso. La excepción no se recupera después de una suscripción pagada vencida. Si el primer pago falla, el acceso operativo sigue suspendido y no nace gracia para una nueva contratación.

El contrato de lectura, la administración y la ruta de Checkout y portal por cartera están implementados. Las acciones Live requieren habilitación explícita y credenciales independientes en ambas aplicaciones. No se han activado opciones Live. La configuración fiscal y la publicación del catálogo Live siguen pendientes.

## Contrato de consulta comercial

Core ofrece `POST /api/v1/workspaces/presto/{tenant}/live/status-service`. La petición no lleva cuerpo y presenta una prueba HMAC con aplicación, identificador público de cartera, ambiente, scope `workspaces:status:read` y expiración máxima de 60 segundos. La clave dedicada de Live debe ser distinta de las claves Sandbox y del flujo de escritura. El endpoint exige host HTTPS esperado, aplicación activa, ambiente de despliegue y habilitación explícita. El endpoint Sandbox no acepta la prueba Live.

La respuesta identifica cartera, cuenta comercial, organización, propietario y revisión. Incluye estado, política operativa, fechas de cobertura y validación. No se almacena una autorización positiva por más de 30 segundos ni después del vencimiento. Core determina elegibilidad de gracia con evidencia de renovación fallida del ambiente correspondiente. Ante fallo o respuesta inválida no se concede escritura; un bloqueo de seguridad prevalece sobre la excepción. Presto valida el vínculo previo y la membresía, conserva el corte y reutiliza la recuperación financiera de Fase 4. Las acciones comerciales Live requieren una prueba HMAC independiente y opt-in en ambas aplicaciones.

Variables de preparación, todas deshabilitadas por defecto

- Core `PRESTO_LIVE_STATUS_ENABLED`, `PRESTO_LIVE_STATUS_KEY`, `PRESTO_LIVE_GRANTS_ENABLED`.
- Presto `PRESTO_COMMERCIAL_ENVIRONMENT`, `PRESTO_LIVE_STATUS_ENABLED`, `PRESTO_LIVE_STATUS_KEY`.
- Core requiere también sus controles de registro de aplicación y ambiente comercial Live, que no se han cambiado.

Los nombres describen la futura configuración. No incluir valores en Git, logs o evidencias. Antes de activar el flujo se deben provisionar la asociación de la cartera y las claves aisladas mediante autorización independiente.

## Ensayo con copia real

El permiso de ensayo requiere identificar responsable y custodio, finalidad, categorías de datos, sistemas, destinatarios, entorno aislado, ventana, plazo de conservación y procedimiento de incidentes y destrucción. Autorizar por separado cualquier barrera de escritores en el origen. No se ha extraído información real.

1. Inventariar versiones, esquema, migraciones, zona horaria, colaciones, motores, precisión decimal, tablas con borrado lógico, documentos y almacenamiento externo. Registrar conteos agregados y dependencias sin incorporar datos personales a Git.
2. Clasificar secretos y datos de operación. Conservar configuraciones funcionales permitidas. Excluir sesiones, tokens, claves de proveedores, cachés y colas de la importación operativa. Un respaldo completo puede contener secretos y exige custodia específica. Detener ante una clave desconocida o un archivo sin propietario.
3. Acordar una instantánea consistente de base y archivos mediante la barrera autorizada. Cifrar el respaldo con una clave de custodia independiente, verificar integridad, registrar SHA-256, versión, hora, tamaños, conteos y responsable. Transferir por canal privado y registrar cada acceso.
4. Restaurar en base y almacenamiento aislados, con comunicaciones, credenciales externas y tareas automáticas deshabilitadas. Verificar el hash antes de restaurar y comparar el origen restaurado con el manifiesto. Nunca conectar la copia a proveedores reales.
5. Aplicar migraciones y validar en seco `tenants:backfill-legacy` y `tenants:stage-assets` sobre la copia identificada. Aplicar solo después de aceptar las validaciones. Conservar identificadores, fechas efectivas, estados, referencias y precisión. Repetir en una segunda restauración limpia para comprobar idempotencia.
6. Conciliar por tabla y por préstamo, moneda y tipo de movimiento en unidades monetarias menores sin tolerancia. Comparar capital, interés, mora, pagos y distribuciones, ajustes, refinanciaciones, ledger, fechas y estados. Verificar claves y referencias, archivos por hash y contratos con fecha fija. Documentar diferencias y detener ante cualquier descuadre. No reconstruir el ledger ni modificar importes para forzar igualdad.
7. Vincular el usuario histórico con Core mediante prueba explícita de control de ambas identidades o intervención administrativa auditada. Conservar el ID local, asignar la cartera existente y comprobar sus referencias. El correo no constituye prueba. Verificar el vínculo comercial, el propietario y la excepción de Core sin crear otra cartera.
8. Registrar el acta de aceptación o rechazo y retirar la copia según el plazo autorizado. Verificar eliminación de bases, archivos, temporales y claves según política de custodia. Conservar solo evidencia sanitizada y el registro de destrucción.

Las herramientas de Fase 5 son de laboratorio sintético. No ejecutarlas contra bases reales ni interpretar sus marcadores como autorización de producción. Antes del ensayo se debe preparar y revisar el procedimiento específico para el esquema y las ubicaciones efectivamente inventariados.

### Autorización propuesta para el ensayo protegido

Esta autorización se solicita por separado del corte y aún no está concedida.

- **Origen y alcance** La instalación heredada utilizada desde [caro.caonalabs.com](https://caro.caonalabs.com), ubicada en el directorio heredado `caro.solucionesbtp.com`. Incluir base de datos, archivos asociados y manifiestos necesarios para comprobar la migración. No incluir credenciales operativas en el destino.
- **Finalidad** Restaurar y conciliar una copia protegida para verificar integridad y aislamiento. No habilitar comunicaciones, sesiones heredadas ni acceso de proveedores.
- **Responsables** El propietario designará por nombre al autorizante, custodio, operador y responsable de aceptación. El custodio documentará el destino aislado, canal privado, cifrado, ubicación de claves y registro de accesos.
- **Ventana y retención propuestas** Definir por escrito el inicio y fin del ensayo. Proponemos eliminar las copias de trabajo dentro de las 48 horas posteriores a la aceptación o rechazo, salvo obligación de conservación aprobada. Confirmar por separado el ciclo del respaldo protegido y la destrucción de claves.
- **Escrituras en origen** El ensayo no autoriza suspender la operación de Carolina. Si la consistencia de todos los motores y archivos exige una barrera, presentar la ventana y el impacto para aprobación independiente. Una copia sin consistencia demostrable no se acepta.
- **Evidencia y cierre** Registrar hashes y conteos sanitizados, resultados por tabla y préstamo, incidentes y acta de eliminación. Ante diferencias o acceso indebido, detener el ensayo, aislar la copia y avisar al custodio.

La aprobación debe identificar los responsables, el entorno de destino y las fechas exactas. El permiso de ensayo no autoriza cambiar DNS, habilitar cobros ni abrir el destino como escritor.

## Corte y reversión con un único escritor

1. Aprobar artefactos Linux, hashes, versiones, ventana, responsables y comunicación. Mantener el sistema heredado como único escritor hasta la barrera. El destino permanece inaccesible a escrituras.
2. Cerrar escrituras web y API del origen, detener cron, colas, devengos, importaciones, mensajes y callbacks con efectos. Inventariar trabajos en vuelo y resultados externos pendientes. Confirmar drenaje y bloqueo efectivo mediante verificaciones independientes. Los callbacks autenticados pendientes se registran y concilian bajo control, sin disparar nuevas acciones.
3. Obtener respaldo definitivo consistente de base y archivos con el origen detenido. Verificar cifrado, hash y restauración. Migrar al destino aislado y conciliar contra ese respaldo. Mantener tareas y comunicaciones desactivadas.
4. Obtener aceptación de identidad, excepción comercial, permisos y conciliación financiera. Antes de abrir el destino, verificar que el origen continúa sin escritores. Activar únicamente el destino y después sus procesos programados y callbacks con claves y locks propios. La modificación de DNS o redirección requiere autorización específica de corte.
5. Si falla antes de la primera escritura de destino, aislar la copia, verificar el origen y solicitar la reapertura controlada del único escritor anterior. Si ya hubo escrituras, detener ambos lados, inventariar operaciones nuevas, ledger, documentos y efectos externos, preservar sus evidencias y conciliar una aplicación controlada al origen o corregir el destino. No restaurar simplemente el respaldo anterior. Reabrir un solo escritor tras aceptación y conciliación firmadas.

## Condiciones de autorización

- Política fiscal y textos legales aprobados, incluidas mora, cargos, conservación y solicitudes de derechos.
- Acceso de la persona propietaria a Core y prueba explícita de vínculo con el usuario histórico.
- Acuerdo comercial excepcional, actor, referencia, vencimiento y procedimiento de solicitud de activación aprobados. Las deudas anteriores quedan fuera de Stripe.
- Checkout, portal, catálogo inclusivo y confirmación de primer pago validados antes de habilitar Live.
- Ensayo de copia real autorizado, custodia y destrucción definidas, conciliación por tabla, préstamo y archivo aceptada.
- Comunicación, soporte, responsables, ventana, barrera de escritores, plan de reversión y aprobación explícita del corte.

## Integración de cambios

La cadena Presto es #50 documental, #51 aislamiento, #52 identidad, #53 comercial, #54 política operativa, #56 ensayo y #57 preparación técnica. Esta rama parte de #57. Core #35 incorpora carteras, #36 consulta operativa y #37 catálogo de prueba. La extensión de Core parte de #37 y es dependencia del contrato Live. Los PR siguen abiertos y sin fusionar.

Se compararon las ramas candidatas con las ramas principales disponibles. Presto main `e09cba065b13ca0c5d344671978ac1e08bb76ed4` y Core main `76dcb32b76eb3159e46182e536a07a327b199fbf` eran ancestros de sus candidatos y la simulación de integración no señaló conflictos de archivos. Revalidar los SHA y el resultado antes de integrar. Integrar en orden de dependencia conservando cambios posteriores de main, con revisión y CI sobre el resultado de integración. Si cambia una base, resolver conflictos en una rama de integración, revisar migraciones y repetir las pruebas afectadas. No fusionar automáticamente.

El trabajo de skills del Issue #38 y PR #39 permanece separado. El Issue #40 de cuenta cPanel independiente sigue pospuesto y el Issue #55 de métricas queda para después del lanzamiento. No se modificó Vamo.

## Estado observado de CI

El commit base de Presto `951e548` tenía dos ejecuciones de Presto CI completadas con éxito. El commit base de Core `71d5674` tenía una ejecución fallida de [tests](https://github.com/JorgeTonos28/caonalabs_web_portal/actions/runs/52206055896). Falló en la comprobación de formato de cuatro archivos preexistentes. La comprobación posterior de PHPStan no llegó a ejecutarse en ese trabajo.

La comprobación local de Core confirma que los cuatro archivos de formato pendientes son `docs/identity/phase5-production-acceptance-closure-20261213.md`, `skills/caona-app-architect/SKILL.md`, `skills/caona-app-architect/agents/openai.yaml` y `skills/caona-app-architect/references/delivery-ops.md`. Quedan fuera de esta entrega para mantener separado el trabajo de skills. El análisis global local de PHPStan informó 26 errores. Los archivos PHP modificados del contrato comercial y del panel pasaron el análisis dirigido sin errores. La reparación global de CI debe hacerse en un cambio acotado separado y revisarse antes de integrar.

### Cierre de contratación por cartera

La ruta de Checkout y portal Live queda implementada con habilitación explícita e independiente. La excepción temporal conserva su vigencia hasta el vencimiento, solicitud de activación o revocación administrativa. El retorno de Stripe no concede cobertura. Las acciones Live siguen deshabilitadas por defecto y no se efectuaron cobros reales.

Los cuatro precios inclusivos se prepararon en el Sandbox de Stripe sin modificar el catálogo anterior. Se crearon sesiones de prueba sin completar pagos y se verificaron sus totales en USD. Stripe Tax informó configuración pendiente, por lo que estas sesiones no acreditan recaudación fiscal. El SDK con impuesto automático se verificó mediante transporte simulado. La configuración fiscal y la activación Live requieren decisiones y autorizaciones separadas.

Core conserva el vínculo comercial por cartera y publica versiones de catálogo seleccionables. Su procedimiento y los controles pendientes están en `docs/presto-live-checkout.md` del repositorio de Core.

Presto ejecutó 36 pruebas comerciales y de aislamiento, con 305 aserciones, y compiló el frontend. Core ejecutó 24 pruebas comerciales, con 184 aserciones. La comprobación de tipos del frontend de Core pasó. Su compilación pasó con `CAONA_SKIP_REMOTE_FONTS=true` después de que la descarga de fuentes remotas agotara el tiempo de conexión. Estos resultados locales son sintéticos y no acreditan pagos Live.

## Validación y riesgos

Las pruebas sintéticas de Core verifican la separación de ambientes, autenticación M2M, excepción, revocación, caducidad, seguridad, suscripción confirmada y gracia. Las pruebas de Presto verifican la proyección, el límite de 30 segundos, revocación de membresía, fallo de Core y rechazo de acciones Live. La evidencia de CI se debe verificar sobre los SHA finales. El build de Core puede omitir fuentes remotas mediante su opción existente `CAONA_SKIP_REMOTE_FONTS=true` cuando la red no esté disponible.

Quedan pendientes el flujo de contratación Live de Presto y su validación fiscal, la aprobación jurídica, la autorización de custodia y ensayo real, la aceptación de la conciliación y el permiso de corte. Los flags y claves del contrato Live no se han habilitado en ningún entorno productivo.
