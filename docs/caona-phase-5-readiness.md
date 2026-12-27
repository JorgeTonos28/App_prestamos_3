# Presto · Informe de preparación previo al corte

**Estado** El ensayo sintético de Fase 5 está aceptado. La copia real, su ensayo y el corte siguen sin autorización. Este informe no ejecuta operaciones sobre producción ni habilita la Fase 6.

## 1. Corrección de conciliación

El laboratorio anterior convertía importes a `float` y redondeaba el resultado. Esto podía ocultar diferencias pequeñas y hacía depender la suma de la representación binaria. La corrección queda limitada a `tools/migration/` y a sus informes.

- La lectura SQL solicita cada decimal como texto. `MinorUnits` valida signo, dígitos y escala, y convierte a un entero sin operaciones de punto flotante. Se rechazan exponentes, entradas ambiguas, exceso de escala y desbordamientos.
- Los saldos, pagos y componentes del ledger se comparan con igualdad exacta por préstamo. Las sumas se hacen por fila en unidades menores. Los valores de cuatro decimales de SMS conservan su escala. Las columnas decimales del hash usan también su representación escalada.
- Se probaron límites, negativos, centavos, escala de cuatro dígitos, entradas inválidas y desbordamientos. El ensayo interrumpe una comparación con una diferencia de un centavo y comprueba el rechazo.
- SQLite puede haber perdido representación o precisión por su afinidad numérica antes de que el laboratorio lea el valor. La validación no recupera esa información. Para el ensayo real se debe inspeccionar el tipo efectivo de origen y validar con aritmética decimal exacta de MariaDB por moneda.

Las 27 comprobaciones de unidades menores, las 5 pruebas del ejecutor y las dos restauraciones independientes por motor aprobaron. Los informes vigentes están en `reports/phase-5-sqlite.json` y `reports/phase-5-mariadb.json`. No se modificaron servicios financieros ni migraciones de la aplicación. Las suites completas de la entrega anterior siguen documentadas en `reports/phase-5-regression-*.json`. No se repitieron esas suites porque esta corrección solo afecta el laboratorio.

```powershell
php tools/migration/test_minor_units.php
python -m unittest discover -s tools/migration -p 'test_*.py'
python tools/migration/rehearse.py --engine both --report-dir docs/reports
```

## 2. Ensayo futuro con una copia real autorizada

Este procedimiento requiere un permiso independiente para la copia de ensayo. La autorización debe identificar a Carolina como titular, responsable del tratamiento, operador, finalidad, sistemas y datos incluidos, destino aislado, plazo de custodia, destinatarios y eliminación. La eventual barrera de escritura en origen requiere una ventana y autorización propias. No se han extraído datos reales.

### Preparación y custodia

1. Nombrar responsables de origen, custodia, restauración y aceptación. Acordar la ventana, el canal privado de intercambio, la retención y el procedimiento de incidentes. Registrar el alcance aprobado sin incluir datos financieros en GitHub.
2. Verificar el entorno y la identidad del operador mediante el perfil autorizado. Inventariar versiones de aplicación, PHP, motor, esquema, tablas, motores de almacenamiento, claves, migraciones, zona horaria, colación y precisión. Contar registros activos y eliminados lógicamente. Inventariar archivos y referencias externas, tamaños, hashes y propietarios, sin publicar nombres sensibles.
3. Clasificar secretos, cuentas locales, sesiones, colas, credenciales de proveedores y configuraciones. Separar las preferencias funcionales de los secretos de infraestructura. Guardar cualquier material heredado imprescindible en custodia cifrada y restringida. No habilitar sesiones ni claves de proveedores en la copia de aplicación. Las claves desconocidas bloquean la transformación hasta su clasificación.
4. Seleccionar el mecanismo de respaldo ya aprobado para el entorno. Cifrar con el certificado y custodio verificados, usando cifrado autenticado aprobado. Mantener las claves separadas del respaldo. Registrar versión, hora, tamaño, hash y procedencia en un manifiesto privado autenticado. Verificar descifrado e integridad en el destino. No pegar claves en comandos, registros o GitHub.

### Consistencia y restauración

5. Identificar todos los escritores de origen, incluidos web, cron, trabajadores, colas, webhooks, archivos y herramientas administrativas. Verificar si existe una captura transaccional consistente de todas las tablas y archivos en un mismo punto. Si no existe, solicitar autorización para una barrera coordinada. Drenar trabajos activos, retener y registrar eventos entrantes de forma segura y detener escritores durante la captura. No declarar consistente una colección de exportaciones tomadas en momentos distintos.
6. Obtener un respaldo lógico consistente y una copia coordinada de archivos. Para InnoDB, validar las condiciones de una transacción consistente y ausencia de DDL durante el volcado. Para tablas no transaccionales o almacenamiento externo, emplear el mecanismo aprobado que garantice el mismo corte. Si no puede garantizarse, abortar el ensayo. Reabrir el origen solo al cerrar y verificar la captura autorizada.
7. Restaurar en una base nueva y almacenamiento privado aislados, con credenciales exclusivas y acceso limitado. Bloquear salidas a Stripe Live, SMS, correo y endpoints de producción. No ejecutar scheduler ni workers de negocio. Verificar hashes, integridad del motor, conteos y referencias antes de transformar. Conservar intacto el respaldo de origen.
8. Aplicar solo migraciones pendientes. Simular el backfill, revisar huérfanos, duplicados, ciclos y referencias cruzadas. Asignar la cartera verificada y validar las restricciones antes de exigir propiedad obligatoria. Preservar IDs históricos. Las identidades se vinculan con prueba de control de ambas cuentas o intervención administrativa auditada, nunca por correo. La prueba de identidad de Carolina requiere autorización y un procedimiento separado.

### Conciliación y cierre del ensayo

9. Comparar origen restaurado y destino por tabla y préstamo. Exigir conteos, IDs, relaciones, estados, fechas efectivas, cortes, moneda, tasas, precisión, pagos y distribuciones idénticos. Conciliar capital, interés, mora, cargos legales, ajustes y refinanciaciones con cada asiento del ledger. Sumar decimales exactos por moneda y escala. Una diferencia, incluso de una unidad menor, detiene la aceptación. No reparar saldos automáticamente.
10. Verificar cada archivo contra su manifiesto, propietario, tamaño y hash. Probar la descarga autorizada y la denegación cruzada. Verificar contratos generados con las mismas entradas y fecha de referencia. Documentos ausentes, desconocidos o sin propietario requieren revisión antes de continuar.
11. Repetir desde una restauración limpia y comprobar que el backfill no duplica registros. Validar aislamiento, permisos y estados comerciales con servicios simulados o Sandbox autorizado. Registrar tiempos observados y diferencias en un informe restringido. El resumen para GitHub contiene únicamente agregados aprobados y resultados sin datos personales.
12. Obtener aceptación de la conciliación y registrar quién la aprobó. Tras el plazo acordado, eliminar copias de trabajo y archivos temporales por el procedimiento seguro del almacenamiento. Confirmar eliminación o destrucción de claves cuando corresponda y conservar el acta. Los respaldos sujetos a retención se mantienen cifrados hasta su vencimiento aprobado.

Abortar ante procedencia incierta, hash distinto, restauración fallida, escritor no controlado, dato sin propietario, diferencia financiera o exposición de secretos. La recuperación del ensayo consiste en aislar la copia fallida y volver a restaurar en una base nueva. El corte posterior requiere un plan independiente que contemple escrituras y efectos externos posteriores a la apertura del destino.

## 3. Infraestructura de staging pendiente

| Componente | Requisito y verificación |
| --- | --- |
| Core y Presto | Dos orígenes HTTPS persistentes de staging con certificados válidos y renovación, URLs estables, relojes sincronizados y confianza de proxy revisada. Confirmar propiedad del host y restricciones de acceso antes de crear DNS. No se ha creado ni cambiado ningún dominio. |
| Identidad | Cliente OAuth confidencial exclusivo de Presto para staging, PKCE y `state`, callback exacto `https://<presto-staging>/auth/caona/callback`. Configurar `PRESTO_CAONA_ORIGIN`, `PRESTO_CAONA_CALLBACK`, `PRESTO_CAONA_CLIENT_ID`, `PRESTO_CAONA_CLIENT_SECRET` y habilitación solo tras aprobación. Usar scopes admitidos y verificar login, revocación y logout. |
| Sesiones | `APP_URL` HTTPS, `APP_KEY` propia, cookies seguras y HttpOnly, `SameSite=lax`, dominio de cookie nulo y sesión persistente aislada. Verificar bloqueo de sesión para el flujo OAuth y almacenamiento privado de secretos. |
| Comercial | En Core de staging, `BILLING_SANDBOX_ENABLED`, `BILLING_ENVIRONMENT=sandbox`, lista `BILLING_SANDBOX_APPS` limitada a Presto, `PRESTO_WORKSPACE_ENABLED`, `PRESTO_WORKSPACE_STATUS_ENABLED`, catálogo y portal Test exclusivos. En Presto, `PRESTO_COMMERCIAL_ENABLED`, `PRESTO_WORKSPACE_PROOF_KEY` y `PRESTO_WORKSPACE_STATUS_KEY` distintos y compartidos solo con Core de staging. Ninguna clave o permiso de Vamo se reutiliza. |
| Stripe Test | Clave Test restringida, producto, cuatro precios y portal dedicados. Configurar la política fiscal aprobada antes de habilitar contratación. Revisar `BILLING_APP_RETURN_URLS` y destinos de retorno permitidos de Core. Live deshabilitado y sin credenciales Live. Los secretos se inyectan desde el custodio del entorno. |
| Webhooks | Stripe Test entrega a `https://<core-staging>/api/webhooks/stripe`. Core verifica `Stripe-Signature` con `STRIPE_SANDBOX_WEBHOOK_SECRET` y procesa eventos idempotentes. Suscribir los eventos requeridos de Checkout, suscripción e invoice según `StripeWebhookController`. Validar reintentos, orden y rechazo de firma inválida. Presto consulta la proyección de Core. Mantener SMS y correo externos deshabilitados o dirigidos a un sumidero de pruebas. |
| Servicios de fondo | Base MariaDB 11.4 aislada, almacenamiento privado y respaldos ensayados, cola y caché separadas por entorno, scheduler y trabajadores supervisados con reinicio y exclusión de solapamientos. Verificar `schedule:run`, `commercial:resume-accruals` y la cola de eventos de Core. Usar datos sintéticos para efectos externos. |
| Operación | Monitorear disponibilidad HTTPS, expiración de certificados, cola, errores de webhook, retraso de sincronización y recuperación. Redactar tokens, cabeceras firmadas, callbacks y datos personales en logs. Probar rotación, revocación y recuperación de secretos por ambiente. |

Estas son condiciones propuestas para staging persistente. El contrato revisado está en Core `7d966982` y en la rama de Presto del PR #56. La presencia de variables en el código no acredita infraestructura ni credenciales configuradas. No se aprovisionó ningún recurso.

## 4. Validación manual del Checkout alojado

1. Obtener autorización para la cuenta Stripe Test y un navegador con acceso a staging. Confirmar por separado el modo Test, el catálogo de Presto, el dominio HTTPS y el cliente OAuth dedicado. Usar una identidad y cartera sintéticas. Si no hay acceso autorizado o aparece un desafío, registrar el bloqueo y solicitar al operador que lo complete por el canal normal.
2. Iniciar sesión en Core desde Presto. Verificar la identidad, seleccionar la cartera sintética y abrir su membresía. Confirmar importe y periodicidad antes de seleccionar un plan. Revisar que el navegador llegue al dominio alojado de Stripe.
3. La persona autorizada introduce un método de pago de prueba en Stripe y completa los desafíos legítimos. No capturar tarjetas, cookies, tokens ni URL completas de sesiones. Registrar únicamente referencias de prueba y resultados sanitizados.
4. Al volver a Presto, verificar que el retorno por sí solo no concede cobertura. Comprobar la proyección confirmada de Core y los eventos firmados procesados. Verificar el periodo, el portal, una cancelación al vencimiento y la ausencia de duplicación. Probar abandono y reintento con sesiones sintéticas separadas.
5. Para renovación, impago y reactivación, usar herramientas Test autorizadas y relojes de prueba cuando sean compatibles. Contrastar estado y fechas de Core con la vista de Presto. No simular una transacción Live. Si el Checkout alojado no termina, conservar el estado pendiente y conciliar o cerrar los recursos de prueba mediante el procedimiento autorizado.

La validación previa documentó un desafío que impidió completar el Checkout alojado. No se ha repetido ni eludido en esta entrega. La autorización interactiva y el HTTPS persistente siguen pendientes.

## 5. Condiciones obligatorias para autorizar el corte

- [ ] Política fiscal decidida y aprobada para los cuatro planes. Validar configuración de Stripe y el tratamiento de impuestos antes de habilitar cobros reales.
- [ ] Revisión jurídica de mora, cargos legales, estados y conservación de datos, con decisiones registradas por los responsables competentes.
- [ ] Acceso de Carolina a Core verificado y vínculo de identidad local probado por el procedimiento autorizado, con sus referencias históricas intactas.
- [ ] Fecha de fin de cobertura manual acreditada con evidencia administrativa. Registro temporal auditado, sin licencia gratuita permanente ni pago Stripe ficticio. Coordinar el primer cobro y verificar solapamientos. Si quedan menos de 48 horas, aplicar el procedimiento de Fase 3.
- [ ] Checkout alojado y webhooks de staging validados con acceso autorizado. Confirmar que las credenciales, el catálogo y el ambiente de prueba están aislados de Live.
- [ ] Inventario y respaldo real autorizados, restauración probada, conciliación por tabla, préstamo y archivo aceptada por los responsables. Custodia y eliminación definidas.
- [ ] Plan de comunicación aprobado con responsables, ventana, aviso a Carolina y canal de soporte.
- [ ] Plan de reversión aprobado para antes y después de la primera escritura en destino. Incluir operaciones nuevas, pagos y efectos externos que puedan requerir conciliación.
- [ ] Barrera verificable de un único escritor, incluidos cron, colas, webhooks y archivos. Definir el traspaso y la detención ante discrepancias. El origen permanece como único escritor hasta la aceptación y autorización del corte.
- [ ] Aprobación explícita del corte y del artefacto exacto, con responsables de ejecución y verificación. Ningún resultado de esta entrega sustituye esa autorización.

## 6. Estado de CI y comprobaciones propuestas

La consulta de GitHub del 27 de diciembre de 2026 para Presto `1d05515` encontró cero check runs, cero estados de commit y cero ejecuciones de Actions. El repositorio de Presto no mostró workflows registrados. En Core `7d96698`, la consulta encontró cero checks y ejecuciones para ese commit. Core tiene workflows activos registrados, incluidos `tests`, `Linux release candidate` y `Vamo MariaDB 11.4`. Su existencia no acredita una ejecución sobre ese SHA. Las pruebas locales no constituyen evidencia de CI.

Propuesta para revisión antes de desplegar

1. Configurar un workflow de PR y push para Presto en runners efímeros sin secretos ni acceso a producción, con permiso `contents: read`. Evitar `pull_request_target` para código no confiable. Fijar acciones por SHA revisado, versiones de PHP, Node, Python y digest aprobado de MariaDB 11.4. Registrar versiones y lockfiles.
2. Instalar dependencias desde `composer.lock` y `package-lock.json`. Preparar exclusivamente configuración de prueba y clave efímera. Ejecutar `composer validate --strict`, `composer install --no-interaction --prefer-dist`, `npm ci` y `npm run build`. Revisar los hooks de Composer antes de ejecutarlos.
3. Ejecutar `php tools/migration/test_minor_units.php`, `python -m unittest discover -s tools/migration -p 'test_*.py'` y `python tools/migration/rehearse.py --engine both --report-dir <directorio-temporal>`. Preparar la imagen MariaDB aprobada con el nombre local que exige el ejecutor. No conectar bases externas.
4. Ejecutar `python tools/migration/regression.py --engine both --report-dir <directorio-temporal>`. Conservar las suites existentes, incluidos aislamiento, identidad, política comercial y finanzas. Ejecutar en Core sus checks existentes sobre el SHA candidato, con Sandbox simulado y base aislada. Registrar omisiones y deprecaciones.
5. Exigir checks satisfactorios para el SHA exacto de ambos candidatos y revisión independiente de los artefactos. Guardar solo informes sanitizados, versiones y hashes. Configurar protección de rama y aprobaciones mediante una decisión separada. Un check verde acredita la prueba offline, no el corte ni Checkout interactivo.

Para consultar el candidato de Presto con GitHub CLI autorizado

```powershell
$sha = (git rev-parse HEAD).Trim()
gh api "repos/JorgeTonos28/App_prestamos_3/commits/$sha/check-runs" --jq '{total_count, checks:[.check_runs[]|{name,status,conclusion}]}'
gh api "repos/JorgeTonos28/App_prestamos_3/actions/runs?head_sha=$sha" --jq '{total_count, runs:[.workflow_runs[]|{name,status,conclusion}]}'
```

Para Core, ejecutar `composer ci:check` en un entorno aislado conforme a su workflow `tests`, además de la comprobación MariaDB que corresponda. Confirmar los resultados del SHA y no interpretar la ausencia de checks como aprobación.

No se añadió ni activó un workflow de despliegue. El estado final debe comprobarse de nuevo después de cada cambio de commit.
