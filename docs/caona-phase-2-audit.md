# Fase 2 · Verificación de sesiones y contrato

Revisión del candidato `d2c72f3fc8e8a9b535ad5dde1b176276cc482256` del [PR #52](https://github.com/JorgeTonos28/App_prestamos_3/pull/52). La base sigue siendo el PR #51. No se modificaron Core, Vamo, producción ni datos reales.

## Contrato comprobado

Se inspeccionó [Core main en `76dcb32`](https://github.com/JorgeTonos28/caonalabs_web_portal/tree/76dcb32b76eb3159e46182e536a07a327b199fbf). Las rutas, el controlador OAuth, el registro de clientes y el proveedor de Passport establecen lo siguiente.

| Contrato | Resultado |
| --- | --- |
| Autorización | `/oauth/authorize` exige código, `state`, PKCE S256, cliente confidencial activo, redirect exacto y scopes permitidos. |
| Intercambio | `/oauth/token` recibe cliente, secreto, código, redirect y verificador en el cuerpo. Core rechaza credenciales en `Authorization` y secretos mayores de 72 bytes. |
| Perfil | `/api/v1/me` exige bearer de usuario y `read:me`. Devuelve `data.caona_user_id`, `display_name`, `email.address`, `email.verified` y `account.public_id`, `type`, `status`. |
| Intenciones | `create` depende del flag de registro de Core. `recover` abre recuperación, `google` abre Google y `login` termina la sesión interna de navegador para pedir acceso de nuevo. |
| Vigencia | Passport configura 30 minutos para usuario. `NoRefreshTokens` impide emitir refresh tokens. Presto limita la sesión a 30 minutos y vuelve a autorizar cuando vence. |
| Revocación | `/oauth/revoke` autentica al cliente y devuelve 200 vacío incluso para un token desconocido. Un 200 confirma la petición, sin demostrar por sí solo la revocación. Recuperar contraseña o desactivar la identidad revoca sus grants. |

El cliente de Presto necesita su propio registro Passport confidencial de `authorization_code`, `read:me`, callback HTTPS exacto y secreto de hasta 72 bytes. El origen debe ser el host de Core que sirve OAuth y API. La configuración local no tenía cliente ni origen Sandbox autorizados, por lo que no se hizo una prueba de red contra Core. No se usaron credenciales productivas.

Las pruebas del propio Core se ejecutaron en una copia temporal, con Passport real, claves RSA sintéticas y SQLite en memoria. Pasaron siete pruebas de Core con 69 aserciones. La prueba complementaria [PrestoCoreOAuthContractTest](contracts/PrestoCoreOAuthContractTest.php) pasó con 34 aserciones y verificó un cambio real de identidad de navegador, la vigencia del token anterior y su revocación explícita. Para reproducirla, copiar ese archivo a `tests/Feature/Identity/` de una copia desechable de Core y ejecutar PHPUnit con `APP_ENV=testing`, `DB_CONNECTION=sqlite`, `DB_DATABASE=:memory:`, `DB_URL` y `DB_SOCKET` vacíos y una clave de aplicación sintética. Core requiere la extensión PHP sodium.

## Sesiones y límites

- Una indisponibilidad, respuesta mal formada, redirección o error inesperado de Core devuelve 503 y conserva la sesión local para una nueva verificación. Una denegación 401/403, una cuenta explícitamente bloqueada o un sujeto o cuenta distintos terminan el acceso local. No se permite acceso durante la verificación fallida.
- El sujeto y el identificador de cuenta de Core quedan vinculados al token cifrado de la sesión. El vencimiento local, la membresía y el contexto de cartera se verifican antes de cada operación protegida.
- El logout guarda primero la huella SHA-256 del token en una lista local de denegación. Una solicitud concurrente que recupere una sesión antigua queda bloqueada aunque Core no responda. Se comprueba la lista antes y después de consultar Core. La tarea horaria elimina únicamente denegaciones vencidas. Una operación ya autorizada antes del logout puede terminar.
- El resultado remoto queda auditado como petición reconocida, rechazada o incierta. Un fallo de red o una respuesta inesperada no prueban revocación en Core.
- Un cambio de cuenta en el navegador de Core por sí solo conserva el grant anterior. La prueba con Passport confirmó que `/me` sigue identificando al usuario anterior hasta revocar el token o vencer. Presto no puede conocer ese cambio usando solo el bearer. El cambio del sujeto devuelto por `/me` sí invalida la sesión local. La invalidación inmediata entre aplicaciones requiere un contrato adicional de Core que vincule y revoque grants de la sesión de navegador, o una decisión explícita de aceptar sesiones independientes.

## Vinculación e invitaciones

La vinculación requiere identidad Core vigente y contraseña local correcta. Los bloqueos de fila y el índice único protegen las carreras entre sujetos y usuarios. Las pruebas conservan el ID local y comparan clientes, préstamos, pagos, ledger y membresías antes y después. No se vincula Carolina ni se modifican sus datos.

Las invitaciones comprueban el correo verificado en cada solicitud. Una modificación del correo entre revisión y aceptación impide aceptar. La aceptación y revocación se serializan sobre la cartera. Las pruebas con procesos independientes en MariaDB cubren dos sujetos para un usuario, un sujeto para dos usuarios, dos aceptaciones y la carrera entre aceptación y revocación.

El token de invitación solo se comparte en el fragmento y se acepta por POST. Las rutas OAuth y de entrada de invitaciones usan `no-store` y `no-referrer`. Las validaciones excluyen secretos del input conservado y la auditoría admite únicamente valores enumerados e identificadores. El proxy deberá ocultar `code` y `state` del callback OAuth en sus registros. La aplicación no controla esos registros externos.

## Resultado y aceptación

| Validación final | Resultado |
| --- | --- |
| `php vendor/phpunit/phpunit/phpunit --no-coverage` | SQLite en memoria, 179 pruebas registradas, 175 aprobadas, 4 omitidas, 1.343 aserciones. |
| `php vendor/phpunit/phpunit/phpunit --configuration phpunit.mariadb.xml --no-coverage` | MariaDB 11.4.13 aislada, 179 aprobadas, 1.384 aserciones. |
| `npm run build` | Compilación correcta. |
| Core OAuth | 7 pruebas existentes y 1 prueba contractual complementaria, 103 aserciones en total. |

Se conservan las 149 pruebas anteriores y se agregan 30. Las cuatro pruebas de carreras con procesos independientes requieren MariaDB y se omiten en SQLite en memoria. Persisten siete deprecaciones anteriores de metadatos de PHPUnit. No cambiaron reglas financieras ni movimientos históricos.

La revisión técnica puede continuar. La aceptación completa queda pendiente de resolver la semántica del cambio de cuenta entre aplicaciones y de una prueba real con un cliente Sandbox autorizado. La conversión comercial y el corte de Carolina siguen fuera de esta fase.
