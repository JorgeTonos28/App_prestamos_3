# Fase 2 · Caona Identity en Presto

La revisión posterior de sesiones, concurrencia y contrato de Core se encuentra en [la auditoría de Fase 2](caona-phase-2-audit.md). Sus resultados complementan la validación inicial de este documento.

## Alcance y dependencias

La rama de Fase 2 parte de `bcfcb5e60101545cc720729e627bbd1a24a2ada2`, el candidato aceptado de [Fase 1, PR #51](https://github.com/JorgeTonos28/App_prestamos_3/pull/51). El PR de esta fase debe dirigirse a `codex/presto-multitenant-phase-1` mientras #51 siga sin fusionar. [PR #50](https://github.com/JorgeTonos28/App_prestamos_3/pull/50) conserva la especificación de referencia.

Se revisaron las ramas main de [Core](https://github.com/JorgeTonos28/caonalabs_web_portal/tree/76dcb32b76eb3159e46182e536a07a327b199fbf) y [Vamo](https://github.com/JorgeTonos28/Vamo_al_game/tree/a4519e11d1816bf4acf6bc6c4786307b7c325b65). Vamo aporta patrones de sesión y vinculación. Presto no utiliza sus rutas de ligas ni sus permisos comerciales.

Core ya ofrece el contrato de identidad requerido. No se modificaron Core ni Vamo. Quedan fuera de esta fase las suscripciones, los derechos comerciales, la creación pública de carteras y la conversión comercial de Carolina.

## Contrato de identidad

| Operación | Contrato de Core utilizado |
| --- | --- |
| Autorización | `GET /oauth/authorize` con cliente confidencial registrado, redirect URI exacta, `response_type=code`, `state`, PKCE S256 y scope `read:me` |
| Intercambio | `POST /oauth/token` desde el servidor con código, verificador, cliente y secreto |
| Perfil y estado | `GET /api/v1/me` con bearer del usuario. El middleware de Core comprueba cliente activo, identidad activa, correo verificado y cuenta individual autorizada |
| Cierre del acceso de Presto | `POST /oauth/revoke` desde el servidor con el token y las credenciales del cliente |
| Registro y recuperación | El mismo authorize con `prompt=create` o `prompt=recover`. Core controla el proceso y devuelve al cliente al completarlo |
| Google | `prompt=google` cuando Core tiene Google habilitado. La opción de Presto permanece desactivada por defecto |

La fuente de identidad es `data.caona_user_id`, ULID inmutable de Core. Se exige además `data.account.public_id` válido, cuenta individual activa, `data.email.verified=true` y correo válido. El correo sirve para dirigir invitaciones y como atributo verificado, nunca como clave de vinculación. La cuenta individual de Core no se toma como cartera de Presto ni concede acceso financiero.

El contrato actual emite tokens de usuario de 30 minutos sin refresh token. Presto limita la sesión a ese máximo, cifra el token en la sesión del servidor y consulta `/me` en cada solicitud protegida. Una respuesta inválida, revocada o con identidad distinta termina la sesión local. Un fallo temporal o límite de Core deniega la solicitud con 503. La recuperación y retirada de identidad de Core revocan sus grants. Un cambio de membresía se aplica en la siguiente solicitud mediante el resolver de Fase 1.

El logout local intenta revocar el token de Presto y siempre elimina la sesión local. La auditoría distingue la confirmación de la petición de revocación del cierre exclusivamente local. Core no expone un cierre federado iniciado por el cliente con retorno registrado. Su logout de navegador no revoca por sí solo todos los tokens emitidos. Si la revocación falla, el token podría seguir vigente en Core hasta su expiración. El usuario puede abrir Core para cerrar allí la sesión. El enlace «Usar otra cuenta» solicita `prompt=login` y Core reinicia su sesión de navegador.

## Flujo web y configuración

1. `/login` ofrece inicio, registro, recuperación y, si se habilita, Google. La navegación hacia Core ocurre en el navegador.
2. Presto genera `state` y un verificador aleatorio, guarda el desafío de sesión durante cinco minutos y envía solo el desafío S256 a Core.
3. El callback valida el estado, lo consume una sola vez bajo bloqueo de sesión y realiza el intercambio desde el servidor. Rechaza respuestas incompletas, scopes inesperados y perfiles no verificados.
4. Un ID global ya vinculado recupera el mismo usuario local. Para un ID nuevo, la pantalla permite vincular una cuenta local con su contraseña o confirmar la creación de un usuario sin cartera.
5. Presto regenera la sesión. Las rutas protegidas vuelven a validar el perfil contra Core y después aplican la selección y las capacidades locales.

La configuración permanece desactivada por defecto. `.env.example` enumera los valores requeridos. Cada ambiente necesita su propio cliente Passport confidencial, registrado para la app Presto en Core, con scope `read:me` y un único callback HTTPS exacto. La URL del callback prevista para el futuro subdominio es `https://presto.caonalabs.com/auth/caona/callback`. La raíz HTTPS de Core debe coincidir con el servidor que ofrece OAuth y la API. No se crean clientes ni credenciales en esta fase.

Para las sesiones se requiere un almacén de servidor y un caché compatible con bloqueos. La configuración de referencia usa `SESSION_DRIVER=database`, `SESSION_DOMAIN=null`, `SESSION_SECURE_COOKIE=true`, `SESSION_HTTP_ONLY=true`, `SESSION_SAME_SITE=lax`. Se exige sesión del servidor con cookie host-only, HttpOnly y SameSite Lax. En ambientes no locales se exige Secure. La configuración rechaza sesiones basadas en cookies y orígenes que no sean HTTPS. Las rutas OAuth no devuelven tokens de acceso a Inertia. Los registros del proxy deben ocultar los parámetros `code` y `state` del callback. No se deben registrar cuerpos del intercambio, encabezados de autorización ni secretos.

## Vinculación de Carolina

La prueba es explícita y requiere tanto la sesión verificada de Core como la contraseña local vigente. En el futuro corte, Carolina deberá iniciar sesión en Core desde Presto, escoger «Vincular cuenta existente», introducir su correo local y contraseña, confirmar y verificar que ve su cartera habitual. Si no puede acreditar la cuenta local, el vínculo queda pendiente de un procedimiento administrativo revisado y auditado. No existe un botón de sustitución de identidad.

La transacción conserva el ID de usuario, las membresías y todas las referencias históricas. Solo agrega el ID global y la fecha de vínculo, elimina la contraseña local y el token remember, y registra el evento. La coincidencia de correo por sí sola nunca vincula. Si el correo ya existe, la creación de una segunda cuenta se rechaza. El ensayo sintético compara clientes, préstamos, pagos, ledger y membresías completos antes y después.

Antes del corte se requiere respaldo y reconciliación autorizados, una sola fuente escritora y validación de que el ID local y la cartera correctos se conservaron. Este procedimiento no crea una nueva cartera ni altera movimientos. Carolina contratará la suscripción ordinaria en Fase 3 y en el corte posterior. No se creó una licencia, suscripción o cobro.

## Invitaciones y permisos

Solo un propietario activo de la cartera seleccionada puede invitar y revocar invitaciones. Puede asignar administrador, operador o lector. La transferencia de propiedad sigue la administración de membresías y protege al último propietario activo.

El servidor genera un token aleatorio de un solo uso y guarda únicamente su hash. La respuesta privada de creación muestra el enlace una vez para compartirlo por un canal seguro. El token viaja en el fragmento del enlace, se retira del historial visible y se envía mediante POST protegido por CSRF. El receptor debe autenticarse en Core y confirmar con el correo verificado correspondiente. El enlace por sí solo no concede acceso.

La aceptación y el rechazo bloquean la invitación y la cartera durante la transacción. Las invitaciones vencen a las 48 horas. El comando programado `invitations:expire` registra la expiración. Creación, aceptación, rechazo, caducidad, revocación y cambios de membresía quedan auditados sin tokens. Una invitación anterior a la revocación de una membresía no puede reactivarla. Para reingresar se necesita una invitación nueva. La revocación de membresía afecta a las nuevas solicitudes de sesiones ya abiertas.

La creación local de carteras y el alta por ID de usuario se deshabilitan al activar Identity. Los roles globales de Core no conceden roles locales. La selección de cartera y los encabezados de pestaña obsoleta conservan los controles de Fase 1.

## Migraciones y operación futura

Las migraciones agregan el identificador global único y nullable, permiten contraseña nula para usuarios federados y crean invitaciones y auditoría con claves foráneas. Los pasos de índice y restricciones son reejecutables tras un fallo de DDL de MariaDB. La reversión se detiene cuando existen identidades vinculadas, invitaciones o auditoría. No se debe ejecutar rollback destructivo sobre datos vinculados.

En un futuro ambiente autorizado se aplican las migraciones de desarrollo antes de habilitar Identity. El vínculo de usuarios se hace después mediante el flujo explícito. No se ejecutaron migraciones en producción. La activación requiere registrar el cliente de Core, configurar secretos mediante el mecanismo del ambiente, HTTPS, sesión y caché con bloqueo de sesión, y confirmar el procedimiento de Carolina.

## Validación

Se conservan las 122 pruebas previas y se agregan 27. La ejecución completa aprobó 149 pruebas en SQLite con 1.048 aserciones y 149 en MariaDB 11.4.13 con 1.051 aserciones. Se observan siete deprecaciones preexistentes de metadatos de PHPUnit. La compilación de Vite terminó correctamente.

La suite nueva usa identidades y respuestas HTTP sintéticas, sin conectarse a Core real. Incluye PKCE, estado vencido o reutilizado, perfiles inválidos, token inválido, revalidación y revocación, vinculación y conservación financiera, invitaciones de otro usuario, caducidad, revocación, reinvitación y último propietario.

La configuración `phpunit.xml` usa SQLite en memoria. `phpunit.mariadb.xml` exige MariaDB local aislada y una base sintética. Se pueden ejecutar con `php vendor/phpunit/phpunit/phpunit --no-coverage` y `php vendor/phpunit/phpunit/phpunit --configuration phpunit.mariadb.xml --no-coverage`. Para iniciar una instancia desechable en Windows con el puerto predeterminado de la configuración de pruebas

```powershell
docker run --rm -d --name presto-phase2-identity-local -e MARIADB_ROOT_PASSWORD=presto-synthetic-only -e MARIADB_DATABASE=presto_phase1_audit_test -p 127.0.0.1:33317:3306 mariadb:11.4
```

Espera a que el motor acepte conexiones antes de ejecutar la suite. Al terminar, detén únicamente ese contenedor con `docker stop presto-phase2-identity-local`. El puerto local se selecciona con `DB_PORT`. El contenedor debe ser desechable y no debe apuntar a ninguna base compartida. El frontend se valida con `npm run build`.

## Riesgos y criterios de aceptación

- La prueba automatizada simula Core. Antes del corte se requiere una prueba real en un ambiente de desarrollo autorizado con un cliente dedicado y sus redirect URI exactos.
- La disponibilidad y el límite de solicitudes de `/me` afectan cada solicitud protegida. La aplicación deniega acceso cuando Core no puede verificar la identidad.
- El logout global entre aplicaciones depende de un contrato futuro. El contrato actual permite revocar el token del cliente y cerrar la sesión local.
- Los enlaces de invitación son credenciales de un solo uso. Deben compartirse por un canal seguro. La aplicación no envía correos ni SMS de invitación.
- Los roles y derechos comerciales de Core no habilitan operaciones financieras. La elegibilidad comercial de cada cartera y el flujo de cobro corresponden a Fase 3.
- Se necesita confirmar el vínculo de Carolina y su continuidad comercial antes del corte. No se enlazaron cuentas reales, no se activaron flags productivos y no se publicaron cambios en infraestructura.
