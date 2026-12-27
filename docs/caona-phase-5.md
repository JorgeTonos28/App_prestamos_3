# Fase 5 · Ensayo de migración de Presto

## Alcance y decisión

El ensayo convierte una instalación monocartera sintética en una cartera de Presto y comprueba dos restauraciones independientes. No utiliza la base de Carolina, su identidad, archivos ni credenciales. Las herramientas de `tools/migration/` aceptan únicamente las bases desechables del laboratorio y no son una herramienta de importación productiva. No se modifica Core, Vamo, DNS, Stripe ni el despliegue original.

El esquema de origen del laboratorio se construye con las migraciones anteriores a `2026_12_26_000001` y registros sintéticos. Se aproxima al esquema heredado identificado en Fase 0. No es una copia de producción. La evidencia productiva de Fase 0 fue de solo lectura, puntual y sin barrera común de escritura. Antes del corte habrá que confirmar el esquema y los volúmenes vigentes, los archivos externos y el estado de cada escritor mediante un inventario autorizado.

## Inventario y transformación

Los inventarios de columnas, índices y claves foráneas por tabla se encuentran en `reports/phase-5-sqlite.json` y `reports/phase-5-mariadb.json`, en `source_schema` y `target_schema`. La conciliación de registros incluye todas las columnas originales de las tablas financieras, salvo los campos de identidad que deben cambiar de forma explícita. Los valores sensibles no se incluyen en los informes.

| Origen | Destino y control |
| --- | --- |
| `users` | Conservar ID, nombre y referencias históricas. Los usuarios sin prueba de identidad no obtienen acceso federado. El titular demuestra control de ambas cuentas mediante `LocalIdentityLinker`; el vínculo elimina la contraseña local y queda auditado. |
| `clients` | Conservar ID, documento, código y borrado lógico. Asignar `tenant_id`; la unicidad pasa a ser por cartera. |
| `loans` | Conservar ID, código, tasas, fechas, estado, marcas legales y saldos. Asignar primero el préstamo destino de cada consolidación. Detectar ciclos y referencias cruzadas. |
| `payments` | Conservar ID, préstamo, cliente, fecha efectiva, importe y distribución. Validar que el cliente coincide con el préstamo. |
| `loan_ledger_entries` | Conservar ID, tipo, fecha, deltas, metadatos y enlaces a pagos. No regenerar asientos ni recalcular saldos durante la migración. |
| `loan_refinances`, `loan_adjustments` | Mantener referencias a préstamos, cliente y usuarios históricos, incluidas referencias opcionales. |
| `sms_notifications` | Conservar historial y referencias al cliente, préstamo y actor cuando existen. No enviar mensajes. Mantener la correlación de proveedor sin importar credenciales. |
| `settings` | Copiar solo claves funcionales permitidas. Clasificar cualquier clave desconocida antes de migrar. Los secretos de infraestructura se custodian por un procedimiento separado. Las imágenes de marca admitidas se copian a almacenamiento privado por cartera y se verifican por hash. |
| `sessions`, `password_reset_tokens`, caché y colas | No trasladar sesiones, tokens, cachés ni trabajos antiguos a operación. Inventariar pendientes antes del corte y resolverlos individualmente. Los respaldos completos pueden contener material sensible y requieren custodia cifrada. |
| Contratos y archivos | El renderizador actual genera contratos desde préstamo, cliente y plantilla. Inventariar además cualquier documento físico o almacenamiento externo existente, con propietario, tamaño y hash. Un archivo sin propietario confirmado impide el corte. |

Las claves originales no se renumeran. Se conservan los decimales y las fechas almacenadas, incluidos los registros eliminados lógicamente. Registrar la zona horaria del origen, la sesión de base de datos y las convenciones de fecha efectiva antes del corte. Un cambio de zona horaria o precisión requiere conciliación explícita. El laboratorio utiliza fechas fijas y fechas de pago anteriores a su registro.

La secuencia de esquema parte de las migraciones heredadas ya registradas en `migrations`. Las migraciones `2026_12_26_000001` a `000003` incorporan carteras, propiedad opcional y referencias compuestas. Las siguientes migraciones de esa fecha refuerzan los identificadores y consolidaciones. Las de diciembre posteriores incorporan identidad, contratos comerciales y continuidad. La migración separada `database/tenancy-migrations/2026_12_26_000004_require_tenant_ownership.php` se ejecuta al final del backfill validado. Las migraciones históricas de transformación de datos no se deben volver a ejecutar sobre una base que ya las registra.

## Orden del ensayo

1. Crear un origen sintético con el esquema heredado y casos activos, vencidos, refinanciados, cancelados, archivados, legales y en ajuste. Incluir pagos retroactivos, un cliente eliminado lógicamente y referencias opcionales.
2. Obtener un respaldo lógico y un archivo de recursos sintéticos. Registrar SHA-256, versión y conteos. En MariaDB se usa `mariadb-dump` con transacción consistente y orden por clave primaria. En SQLite se usa un volcado SQL lógico.
3. Restaurar cada copia en una base vacía diferente. Verificar el hash del respaldo antes de cada restauración y comparar el contenido restaurado con el origen antes de modificar el esquema.
4. Ejecutar las migraciones de esquema de la aplicación. El ensayo interrumpe una operación DDL y comprueba que la reejecución recupera el esquema. MariaDB puede confirmar DDL implícitamente.
5. Crear la cartera verificada y simular `tenants:backfill-legacy` sin `--apply`. El ensayo introduce una referencia inconsistente y comprueba el rechazo antes de escribir. Después interrumpe el backfill y verifica el rollback de la transacción.
6. Aplicar y repetir el backfill. Validar los vínculos de cliente, préstamo, pago, ledger, refinanciación, ajuste y SMS. Ejecutar y repetir `tenants:stage-assets`. Retirar secretos de configuración y sesiones heredadas en la copia.
7. Vincular únicamente al usuario sintético mediante prueba dual. Conservar su ID y crear su membresía propietaria. La autorización comercial permanece denegada hasta disponer de una proyección confirmada de Core.
8. Ejecutar las migraciones de `database/tenancy-migrations` después de comprobar que no quedan registros sin cartera. Verificar restricciones, aislamiento, balances y permisos. Repetir la migración para comprobar que no añade cambios.
9. Comparar hashes por tabla, conteos, sumas en unidades monetarias menores, referencias y archivos. Restaurar desde cero una segunda vez. Volver a generar el respaldo lógico del origen para demostrar que permaneció intacto.

## Ejecución reproducible

Requisitos locales `php` con PDO SQLite y MySQL, dependencias de Composer instaladas, Python 3.11 o posterior y Docker con la imagen local `mariadb:11.4`. El laboratorio no descarga imágenes. El contenedor se publica solo en `127.0.0.1` con puerto asignado y se elimina al terminar. Un marcador aleatorio identifica la instancia antes de ejecutar operaciones. Los respaldos sintéticos se alojan en un directorio temporal y se eliminan al finalizar.

```powershell
python tools/migration/rehearse.py --engine both --report-dir docs/reports
python tools/migration/regression.py --engine both --report-dir docs/reports
```

`--engine sqlite` y `--engine mariadb` permiten ejecutar cada motor por separado. La segunda orden ejecuta la suite existente en SQLite en memoria y MariaDB aislada. Para revisar los cambios de evidencia, comparar los informes JSON. Los hashes y tiempos pueden variar entre ejecuciones por marcas temporales del esquema y compresión. Los conteos y sumas deben coincidir dentro de cada ensayo. Los informes no contienen respaldos ni filas individuales.

## Conciliación

Cada tabla se recorre ordenada por ID con una representación determinista de sus columnas originales y se compara por SHA-256. También se renderizan los contratos con una fecha fija y se comparan sus hashes. Para los recursos de marca se compara el nombre lógico, la ruta de destino autorizada y el hash del archivo privado. La lista de columnas omite contraseñas y tokens, y la marca de actualización del usuario puede cambiar al vincular la identidad. Las claves en cuarentena se excluyen únicamente tras clasificarlas explícitamente. El conteo conciliado de `settings` excluye una clave sintética de infraestructura retirada del destino.

Las sumas monetarias se expresan en centavos. El laboratorio solicita los decimales como texto y los convierte en enteros escalados sin redondeo. Los costos SMS conservan cuatro decimales. Los valores con escala inesperada y los desbordamientos se rechazan. Además del hash por fila, el ensayo verifica cada préstamo contra las sumas del ledger y cada pago contra sus componentes. Los movimientos de interés, mora y cargo legal conservan tipo, metadatos, fecha e importes en el hash. Una discrepancia sintética de un centavo debe ser detectada y revertida. Se prueban referencias compuestas entre carteras y códigos repetidos en carteras independientes dentro de una transacción que se revierte. No se corrigen importes para conseguir coincidencias. En una conciliación real se deben usar decimales exactos por moneda y préstamo, y verificar los límites del motor antes de aprobar el corte.

SQLite aplica afinidad numérica y no conserva necesariamente la representación decimal original. La conversión valida el texto que devuelve SQLite. No permite recuperar precisión perdida antes de la lectura. MariaDB conserva el tipo `DECIMAL` declarado y es la referencia del ensayo para esa precisión.

Los informes contienen los tiempos observados de respaldo, restauración y transformación. Son mediciones de una muestra pequeña en este equipo y no estiman la duración del corte real. Los checks comerciales usan proyecciones sintéticas de Core. No demuestran una suscripción real ni sustituyen la validación de cobertura de Core en el corte.

## Procedimiento futuro para Carolina

1. Obtener autorización específica de corte, responsable, ventana, plan de comunicación y política de custodia. Confirmar el período manual pagado con evidencia administrativa y fecha de vencimiento real. La cobertura se registra en Core con vencimiento explícito y auditoría cuando ese mecanismo esté habilitado. No crear una suscripción ni un pago Stripe ficticios.
2. Inventariar la versión desplegada, migraciones, tablas, almacenamiento, procesos y referencias. Clasificar cada ajuste y secreto. Identificar inequívocamente el usuario histórico y su cartera. Resolver inconsistencias antes de copiar datos.
3. Ensayar con una copia autorizada, cifrada y aislada cuando exista autorización específica. Mantener la instancia original como única escritora. No habilitar escrituras en destino ni ejecutar cron, colas, webhooks o mensajería sobre la copia.
4. En la ventana aprobada, detener todos los escritores de origen, incluidos procesos programados y efectos externos. Confirmar la barrera y obtener respaldo consistente final de base y archivos. Registrar hashes, versiones y conteos, y restaurar en destino aislado.
5. Aplicar únicamente migraciones pendientes y el backfill validado. Conservar los IDs locales. Carolina inicia sesión en Core y demuestra control del usuario local mediante el procedimiento de Fase 2, o se usa una intervención administrativa autorizada y auditada. El correo por sí solo nunca vincula identidades. Si no puede demostrar control, detener el vínculo y revisar el procedimiento.
6. Conciliar datos y archivos con el respaldo final. Comprobar el acceso de la propietaria, el aislamiento y la cobertura efectiva en Core. Coordinar el inicio de la suscripción ordinaria y su primer cobro con el fin de la cobertura manual. Carolina introduce su método de pago en Stripe y autoriza el contrato. No habilitar acceso por el retorno del navegador.
7. Solicitar aceptación explícita de los resultados. Solo entonces habilitar un único escritor en destino y el enrutamiento aprobado. Mantener el origen protegido contra escrituras. La redirección, DNS, infraestructura y activación comercial requieren un cambio separado autorizado.

Si quedan menos de 48 horas de cobertura manual, aplicar el procedimiento de Fase 3. Coordinar la contratación ordinaria al vencer la cobertura y comunicar cualquier intervalo sin acceso operativo. Una excepción requiere decisión comercial explícita y evidencia. La cancelación durante el diferimiento conserva la fecha manual original. Un primer cobro fallido no extiende la cobertura.

## Resultados y aceptación del ensayo

| Control | Resultado sintético |
| --- | --- |
| Restauración | Dos restauraciones independientes por motor, conciliadas antes y después de migrar. El origen lógico y el archivo de marca conservaron sus hashes. |
| Registros conciliados | 2 usuarios, 2 clientes, 5 préstamos, 4 pagos, 17 asientos, 1 refinanciación, 1 ajuste, 2 notificaciones y 5 configuraciones funcionales. Una configuración sintética de infraestructura quedó en cuarentena. |
| Finanzas | Capital inicial DOP 4,920.00, saldo DOP 3,266.00 y pagos DOP 1,970.00. Los pagos distribuyen DOP 1,659.00 a capital, DOP 246.00 a intereses y DOP 65.00 a cargos. Se compararon también fechas, estados y referencias por hash. |
| Recuperación | La interrupción DDL dejó la tabla creada en ambos motores y la migración pudo reanudarse. El backfill rechazó una relación inválida y revirtió una escritura interrumpida. |
| Seguridad | Se verificaron claves compuestas, códigos repetidos entre carteras, aislamiento sin contexto, vinculación con prueba dual y denegación comercial ante ausencia, caída y bloqueo de Core simulado. |
| Regresión | SQLite en memoria aprobó 215 pruebas con 1,608 aserciones y 8 omitidas por requerir MariaDB. MariaDB aislada aprobó 215 pruebas con 1,692 aserciones, sin omisiones. Ambas informaron 7 deprecaciones de PHPUnit. Las 5 pruebas del ejecutor también aprobaron, incluidas pérdida, duplicación y cambio de importes. |

Los resultados se encuentran en `reports/phase-5-regression-*.json` y `reports/phase-5-*.json`. Las pruebas comerciales usan respuestas sintéticas verificadas por el cliente de Presto. No se contactó Core ni Stripe reales. La aceptación de este ensayo no autoriza el corte productivo.

| Motor | Respaldo | Restauraciones A / B | Transformaciones A / B | Ensayo completo |
| --- | ---: | ---: | ---: | ---: |
| SQLite 3.46.0 en PHP | 0.021 s | 0.021 / 0.064 s | 5.894 / 6.349 s | 24.896 s |
| MariaDB 11.4.13 | 0.632 s | 2.071 / 1.944 s | 15.494 / 14.195 s | 51.459 s |

El volcado SQLite usa Python 3.50.4. Los tiempos de restauración cubren la base de datos. El tiempo total incluye preparación y verificaciones. Se observaron 35 migraciones heredadas y 50 después de la transformación, incluida la migración de propiedad obligatoria. MariaDB conservó la definición `decimal(14,2)` de los saldos. SQLite utiliza afinidad numérica y no sustituye esa comprobación.

El ensayo sintético cumple sus controles de restauración, integridad, repetición y aislamiento. Quedan pendientes el inventario vigente del origen real, la custodia y validación de sus archivos, el ensayo con copia autorizada y la aprobación del corte. La muestra pequeña no acredita tiempos ni compatibilidad de toda la producción.

Las comprobaciones exactas se ejecutan con `php tools/migration/test_minor_units.php`. El [informe de preparación](caona-phase-5-readiness.md) define las condiciones pendientes y el procedimiento de ensayo autorizado.

## Aborto, reejecución y reversión

Abortar ante hashes distintos, respaldo no restaurable, referencias huérfanas o cruzadas, claves duplicadas, diferencias de importes, fechas o ledger, archivos sin propietario, identidad ambigua, cobertura no confirmada o ausencia de barrera de escritura. Conservar evidencia restringida y no corregir saldos automáticamente.

Antes de habilitar escrituras en destino, la reversión consiste en aislar y descartar la copia fallida y mantener el origen como escritor. Repetir desde el respaldo verificado en una base nueva. Si una migración DDL falló, inspeccionar esquema y tabla `migrations` antes de reintentar. No confiar en un rollback transaccional de DDL de MariaDB.

Después de que destino acepte escrituras, una reversión exige detener ambos lados, inventariar y conciliar las operaciones nuevas y los efectos externos, y aprobar un plan de aplicación controlada al origen. Restaurar un respaldo anterior o revertir código puede perder movimientos. No reabrir el origen hasta resolver esos movimientos y la titularidad comercial.

## Condiciones previas al corte real

- Autorización separada para acceso, extracción cifrada, custodia, retención, restauración y corte. Ensayar la recuperación y verificar los permisos del entorno real.
- Confirmar versiones, esquema, datos y archivos efectivos, incluidos registros eliminados lógicamente, secretos y posibles objetos fuera de la base. Verificar compatibilidad de las migraciones sobre una copia autorizada.
- Confirmar identidad y titularidad de Carolina, evidencia y vencimiento del pago manual, disponibilidad de Checkout y ausencia de cobros solapados.
- Resolver Checkout interactivo pendiente, HTTPS persistente de staging, política fiscal y revisión jurídica de mora, cargos legales y conservación. Completar ensayo y conciliación del corte real.
- Definir responsables y criterios de aceptación, observabilidad y reversión después de la primera escritura. No ejecutar la Fase 6 desde este procedimiento.
