# Presto · Ensayo protegido de Carolina

## Estado y límite

Preparación técnica. No se ha obtenido una copia real, detenido un escritor ni modificado la instalación. El ensayo requiere autorización de custodia y de ventana antes de ejecutar `capture.py`. No autoriza un corte, despliegue, cobro, vinculación real ni activación comercial. Los instrumentos de `tools/migration/` quedan reservados a datos sintéticos.

## Inventario observado

El 29/12/2026 se verificó por SSH de solo lectura que el origen es `/home/solucionesbtp/caro.solucionesbtp.com`. cPanel informa que `caro.caonalabs.com` sirve su directorio `public`; `HEAD /up` respondió 200 con PHP 8.4.29 y LiteSpeed. El código tiene HEAD `e09cba065b13ca0c5d344671978ac1e08bb76ed4`. Se observaron tres diferencias rastreadas, en `package-lock.json`, `public/.htaccess` y un archivo de almacenamiento. No aparecieron diferencias PHP en los directorios de código examinados. No se inspeccionó contenido de archivos.

El [recibo de metadatos](../reports/carolina-source-metadata-2026-12-29.json) registra 35 migraciones, 17 tablas InnoDB con clave primaria, 16 claves foráneas y cero huérfanos declarados. MariaDB 11.4.14, PHP CLI 8.4.29, Laravel fijado en lockfile 11.47.0. La zona de aplicación es `America/Santo_Domingo`; la sesión SQL usa `SYSTEM`. El recibo contiene conteos agregados y huellas de esquema e identidad, nunca filas. Los tamaños de tablas son estimaciones del motor, 638.976 bytes de datos y 573.440 de índices. `storage` contenía 65 archivos regulares y 670.467 bytes, `storage/app` seis y 576.034 bytes. `public/storage` es un enlace. El inventario no identifica documentos individuales ni acredita ausencia de referencias externas.

La cuota UAPI de la cuenta mostraba 7.543,46 MB y 4.861.977 inodos libres de 10.240 MB y 5.000.000 respectivamente. Son valores variables de la cuenta compartida. Hay una entrada cron coincidente con `schedule:run`; no se observó un proceso Artisan coincidente en ese instante. El código heredado programa devengos, estado legal, resúmenes y SMS/correos. Cola `sync`, caché y sesiones `file`; tablas de jobs vacías en la observación. HTTP, scheduler, comandos manuales, accesos de archivos, integraciones entrantes y escrituras directas siguen siendo escritores potenciales. No se ha demostrado una barrera activa.

Están disponibles `mariadb-dump`, `mysqldump`, `gpg`, `openssl`, `flock` y `timeout` en el hosting. Se comprobó la capacidad histórica de restauración sintética por el [procedimiento de Core](https://github.com/JorgeTonos28/caonalabs_web_portal/blob/7d9669824d371048053fbc991072be39dd25a332/docs/ops/database-backup-execution.md). No se verificaron permisos de un lector dedicado a Carolina, objetos ocultos por privilegios ni un respaldo real. La cuota, disponibilidad y versión de clientes deben revalidarse antes de la ventana.

## Custodia que se solicita

Propuesta sujeta a aprobación expresa del propietario y a la autorización de tratamiento correspondiente.

| Punto | Alcance propuesto |
| --- | --- |
| Origen | Instalación anterior, su base configurada, `storage/app/public` y `storage/app/private` si existe y se confirma su alcance. Solo ese esquema y esos archivos. |
| Datos | Usuarios e identificadores históricos, clientes, préstamos, pagos, ledger, refinanciaciones, ajustes, estados, SMS, configuraciones y archivos asociados. Las credenciales, sesiones y secretos quedan en cuarentena cifrada y se excluyen de la copia operativa. |
| Destino | Estación local de Jorge, `C:/Users/jorge/AppData/Local/PrestoRehearsal/presto-rehearsal-carolina-20270105`, fuera de Git y sincronización. MariaDB independiente en loopback, sin salida a servicios externos. Destino todavía no aprovisionado ni acreditado. |
| Responsable y custodio | Jorge, si acepta expresamente la custodia. Acceso exclusivo del custodio autorizado. Los revisores reciben únicamente evidencia sanitizada. |
| Cifrado | SSH con host verificado y CMS AES-256-GCM con RSA-OAEP. Certificado público fijado por SHA-256; clave privada protegida con contraseña y conservada separadamente en almacén autorizado. Volumen local cifrado y ACL privadas obligatorios. |
| Plazo | Eliminar al aceptar o abortar el ensayo, como máximo el 05/01/2027 a las 23:59 UTC. La fecha es propuesta. Cualquier ampliación exige nueva aprobación. |
| Ventana de pausa | Propuesta del 30/12/2026 de 06:00 a 06:30 UTC, equivalente a 02:00–02:30 en Santo Domingo. Si la captura no termina, abortar y restaurar los escritores. Requiere aprobación expresa aparte de la custodia. |
| Incidente | Detener el proceso, aislar la copia, revocar acceso, notificar al propietario y al responsable de datos por canal privado, conservar solo evidencia mínima y acordar recuperación o eliminación. |
| Eliminación | Retirar la instancia/esquema exclusivo, archivos restaurados, cifrados, temporales y claves efímeras conforme a la custodia aprobada. Registrar alcance, hora, operador, verificación y limitaciones de borrado del dispositivo. |

La autorización debe incluir una ventana concreta de pausa de escritores y, si falta, la provisión y retirada del lector limitado. Sin ellas no se ejecuta captura. Verificar cifrado de volumen, ACL, aislamiento de red y capacidad del motor local antes de aceptar el destino. Si no se cumplen, se solicita otro destino concreto. No se utilizan cuentas de producción para el destino.

## Procedimiento ejecutable

### 1. Preparación privada

1. El custodio registra la autorización, la ventana UTC, el destino, los límites de tamaño y el recibo de barrera. Verifica identidad SSH, cuota, versión exacta del cliente de volcado y espacio para respaldo y restauración. Se requiere un MariaDB 11.4 aislado, esquema vacío con nombre `presto_rehearsal_*` y usuario restringido solo a ese esquema, sin privilegios globales. Confirma `CURRENT_USER`, servidor, puerto y grants sin publicar secretos.
2. Prepara los clientes `mariadb` y `mariadb-dump` de la misma distribución que el origen, Python 3, PHP compatible con el candidato y OpenSSL con CMS/GCM. Instala el candidato verificado por SHA en una copia privada sin `.env`, caché ni acceso externo. No inicia web pública, cron, colas ni servicios de negocio. La configuración privada contiene los campos usados por los scripts. Los ejemplos de campos figuran abajo.
3. El lector de origen debe tener solo permisos de lectura del esquema correcto. `capture.py` espera su archivo de opciones en `/home/solucionesbtp/.caona-ops/presto-carolina-readonly.cnf`. No se ha comprobado su existencia. No reutilizar la credencial de Core o Vamo. Un administrador autorizado debe provisionarla si falta. Verificar visibilidad de vistas, rutinas, eventos y disparadores con una identidad capaz de verlos; el usuario de aplicación puede no verlos todos.
4. Validar los `approved_pending_migrations` contra el SHA candidato y las 35 migraciones observadas. Preparar la clasificación privada de `settings` y los identificadores de usuario y cartera aprobados. El propietario histórico se identifica mediante evidencia administrativa explícita. No se hace vinculación por correo. Si hay claves desconocidas o archivos fuera de alcance, detener y revisar.

### 2. Barrera y captura

Durante la ventana autorizada el operador coordina mantenimiento solo para la aplicación heredada, detiene su entrada web y la entrada de eventos, preserva o difiere eventos entrantes de forma durable, pausa exclusivamente su entrada cron y espera a que terminen los procesos ya iniciados. El modo de mantenimiento de Laravel por sí solo no detiene comandos, webhooks ni escrituras por SSH. Confirmar con el responsable de la aplicación la ausencia de esos escritores y de DDL, de modificaciones de archivos y de accesos administrativos. No modificar crontab global ni otros sitios. Registrar el recibo de barrera. Si no puede garantizarse el mismo corte para base y archivos, abortar.

Con la barrera vigente, el operador ejecuta desde el entorno privado el comando siguiente. Los archivos de configuración y claves se preparan fuera del repositorio. El indicador de ejecución no sustituye la autorización humana ni establece por sí mismo la barrera.

```powershell
$r = 'C:/Users/jorge/AppData/Local/PrestoRehearsal/presto-rehearsal-carolina-20270105'
python tools/custody/capture.py --config "$r/capture.json" --execute-authorized-capture
```

El script coteja huella de servidor/esquema, InnoDB, claves primarias, objetos visibles y huérfanos; cifra los streams SQL y tar en destino mediante SSH, compara metadatos antes y después y registra hashes. Captura también la huella lógica determinista del volcado y tamaños agregados de archivos. Los resultados parciales quedan en cuarentena. El custodio verifica el hash del recibo por un canal independiente y autentica ambos archivos cifrados con `envelope.py check`, con las opciones de certificado, clave protegida y hash del recibo. No se imprime texto descifrado. Solo entonces el operador libera la barrera, restablece la entrada exacta y confirma la continuidad del origen. Si falla, no se aceptan las copias y se libera la barrera mediante el procedimiento acordado.

### 3. Restauración y migración de la copia

```powershell
python tools/custody/restore.py --config "$r/clone.json" --execute-isolated-restore
php tools/custody/verify.php "$r/clone.json" "$r/baseline.json"
php tools/custody/clone-upgrade.php "$r/clone.json" --apply-isolated
php tools/custody/verify.php "$r/clone.json" "$r/migrated.json" "$r/baseline.json"
php tools/custody/check-ownership.php "$r/clone.json"
```

La restauración exige un esquema vacío, identidad fijada y clave de recibo verificada. Compara conteos y huella lógica exacta del volcado con el origen antes de modificar la copia. La extracción rechaza enlaces, rutas ascendentes y archivos que exceden los límites aprobados. Se comparan conteos y tamaños y se crea un inventario HMAC por ruta y contenido. La migración corre exclusivamente sobre la copia aislada. Aplica migraciones aprobadas, crea una sola cartera, simula y ejecuta el backfill, traslada los activos admitidos, conserva el ID del propietario y elimina credenciales, sesiones y secretos clasificados de la copia operativa. No vincula ninguna identidad Core ni crea cobertura. Las migraciones MariaDB pueden confirmar DDL parcialmente; ante error se conserva la evidencia privada y se restaura en otro esquema vacío antes de repetir.

La conciliación compara columnas originales, IDs, referencias y filas financieras mediante HMAC y sumas exactas en unidades de cada `DECIMAL`, también por préstamo. Incluye clientes, pagos, ledger, ajustes, refinanciaciones y SMS. Verificar además preferencias funcionales y la correspondencia documentada entre archivos originales y activos trasladados. `check-ownership.php` comprueba cartera, relaciones, propietario local y ausencia de identidad federada o cobertura. La aceptación de permisos y acceso cruzado requiere pruebas con identidades sintéticas en otra copia de prueba. No iniciar sesión con credenciales heredadas. Los informes completos y los HMAC quedan en custodia privada.

### 4. Conciliación y retirada

Revisar diferencias por tabla y préstamo, integridad de todas las claves foráneas, documentos y archivos, configuración funcional y clasificación de secretos. Verificar documentos renderizados en el entorno aislado contra su referencia histórica sin publicar contenido. Registrar únicamente resultado, conteos autorizados, huellas del artefacto y versión del código en la evidencia compartida. No corregir importes ni reconstruir ledger para hacer coincidir resultados. El custodio y el propietario aceptan o rechazan la conciliación.

La eliminación se limita al esquema, usuario, directorio y claves de este ensayo una vez verificada su identidad. Usar el mecanismo de borrado criptográfico del volumen o la política del dispositivo, retirar claves y copias temporales, comprobar ausencia y registrar el recibo. Si se requiere conservar la copia o hay incidente, acordar custodia nueva antes del vencimiento. Nunca borrar recursos globales ni restaurar sobre producción.

Para la retirada del directorio local, después de confirmar la identidad de la instancia y la autorización de eliminación, el custodio puede ejecutar la comprobación y eliminación acotada siguiente. La eliminación de la base y del usuario se realiza por el administrador de la instancia aislada después de comprobar su identidad y sus grants. La eliminación de claves y la política del volumen siguen el procedimiento del custodio.

```powershell
$expected = 'C:\Users\jorge\AppData\Local\PrestoRehearsal\presto-rehearsal-carolina-20270105'
$item = Get-Item -LiteralPath $expected -Force -ErrorAction Stop
if ($item.FullName -ne $expected -or ($item.Attributes -band [IO.FileAttributes]::ReparsePoint)) { throw 'Ruta inesperada' }
$links = @(Get-ChildItem -LiteralPath $expected -Force -Recurse -ErrorAction Stop | Where-Object { $_.Attributes -band [IO.FileAttributes]::ReparsePoint })
if ($links.Count) { throw 'Revisar enlaces antes de eliminar' }
Remove-Item -LiteralPath $expected -Recurse -Force -ErrorAction Stop
if (Test-Path -LiteralPath $expected) { throw 'Retirada incompleta' }
```

## Campos privados de configuración

Las plantillas [captura](presto-capture.example.json) y [copia](presto-clone.example.json) están cerradas por defecto. Copiarlas a la ruta privada solo después de aprobar la custodia. Crear el marcador privado `.presto-isolated` con el mismo valor aleatorio de `guard`. Mantener el recibo y los archivos de evidencia fuera del repositorio.

Para obtener la lista candidata de migraciones, comparar los nombres del inventario con los del candidato y revisar la lista antes de autorizarla.

```powershell
$observed = (Get-Content docs/reports/carolina-source-metadata-2026-12-29.json -Raw | ConvertFrom-Json).inventory.migrations.migration
Get-ChildItem database/migrations/*.php | Where-Object { $_.BaseName -notin $observed } | Select-Object -ExpandProperty BaseName
```

`capture.json` requiere `approval_ref`, `barrier_receipt`, `window_start_utc`, `window_end_utc`, `objects_visibility_verified`, `source_schema`, `source_identity_sha256`, `asset_roots`, `output_dir`, `certificate`, `certificate_sha256` y, opcionalmente, `openssl`. `asset_roots` admite únicamente `storage/app/public` y `storage/app/private`. El directorio de salida debe existir con permisos exclusivos. Los valores de autorización y el esquema se completan por el custodio tras la aprobación.

`clone.json` requiere `driver=mysql`, `host=127.0.0.1`, `port`, `database`, `username`, `password`, `server_hostname`, `server_id`, `current_user`, `client_options`, `guard`, `key_file`, `network_isolated=true`, `legacy_owner_id`, `tenant_public_id`, `approved_pending_migrations`, `discard_setting_keys`, `capture_dir`, `receipt_sha256`, `source_identity_sha256`, `certificate`, `certificate_sha256`, `key`, `key_pass_file`, `max_archive_entries` y `max_archive_bytes`. Opcionalmente admite `openssl`, `mariadb` y `mariadb_dump`. El archivo `.presto-isolated` del directorio privado contiene el mismo `guard` aleatorio. Las claves de cifrado y HMAC se custodian separadamente. Los archivos con credenciales nunca se incluyen en Git o logs. En Windows se verifican ACL exclusivas y cifrado mediante el procedimiento del custodio. En Linux los scripts exigen propietario y permisos privados.

## Contrato comercial y deuda de Core

Noviembre y diciembre siguen pendientes fuera de Stripe. La excepción temporal se administra desde Core. Solo un pago ordinario nuevo confirmado inicia la suscripción. No se generan cargos retroactivos, pagos ficticios ni cobertura simulada. El ensayo no activa la exigencia de suscripción.

El candidato de Core tiene 28 archivos con diferencias de Pint y 23 errores PHPStan. En una copia independiente de `7d966982`, Pint detectó 23 archivos y PHPStan 62 errores con el bootstrap de Larastan. Al menos cuatro rutas adicionales con formato pendiente pertenecen al contrato comercial, entre ellas modelos y rutas. Los 23 errores actuales se concentran en `RecordWorkspaceCoverage` (2), `StripeWebhookController` (1) y `WorkspaceTransfers` (20). Estos últimos pertenecen al contrato comercial anterior de transferencias. Las rutas no cambiaron desde la base indicada, aunque las dependencias de tipos pueden afectar el análisis. No procede afirmar que toda la deuda sea ajena a comercial. Resolver el formato de las rutas afectadas en un cambio separado y acotado. Corregir tipos de las entradas y resultados de consultas en sus clases con pruebas específicas. Evitar una refactorización global o cambios de comportamiento de Vamo.

## Evidencia y límites

`python -m unittest discover -s tools/custody -p 'test_*.py' -v` ejercita con SQLite sintética cifrado autenticado, alteración de ciphertext, archivo seguro, restauración lógica, migración, repetición, propiedad y diferencia de un centavo. Otra prueba cubre la orquestación de restauración con un cliente MariaDB simulado. La prueba usa el laboratorio de Fase 5 solo para sembrar datos sintéticos. La regresión dirigida de aislamiento, identidad y política comercial aprobó 28 pruebas y 174 aserciones en SQLite. Las herramientas nuevas para MariaDB y el transporte SSH de copia real no se han ejecutado contra datos reales. El motor Docker local no estaba disponible para probar el nuevo recorrido en MariaDB; comprobarlo con un esquema sintético aislado antes de la ventana real. La evidencia histórica de Fase 5 sigue válida para sus propias herramientas. La preparación no habilita el ensayo real hasta cerrar ese control y obtener la autorización de custodia y barrera.
