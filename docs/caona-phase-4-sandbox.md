# Fase 4 · Validación aislada de OAuth y Stripe Test

Este documento separa la configuración local y la evidencia de las decisiones comerciales del producto. No habilita Stripe Live ni modifica producción. Los usuarios, cuentas y carteras creados durante las pruebas son sintéticos.

## Credencial local

En Windows, desde la raíz de Presto, con el clon de Core de desarrollo disponible, se puede preparar y comprobar la ubicación mediante PowerShell.

```powershell
& '.\tools\sandbox\Set-PrestoStripeTestKey.ps1' -CorePath "$env:TEMP\presto-phase3-f2263156722643f8a274e81d0f9d2ce1\core" -PrepareOnly
& '.\tools\sandbox\Set-PrestoStripeTestKey.ps1' -CorePath "$env:TEMP\presto-phase3-f2263156722643f8a274e81d0f9d2ce1\core"
```

El segundo comando solicita una clave restringida `rk_test_` mediante entrada oculta. Para sustituirla se añade `-Replace`. Si el clon se encuentra en otra ubicación, se cambia `-CorePath`. El script exige el remoto y la rama de desarrollo esperados, comprueba la exclusión de Git, DPAPI, permisos y conectividad antes de solicitar la clave. Verifica el producto, los precios y el portal Test autorizados mediante HTTPS.

El archivo está cifrado con DPAPI para el usuario actual de Windows. La carpeta y el archivo tienen permisos explícitos para ese usuario y SYSTEM. Se usa `icacls.exe` y las API nativas de .NET. El script limita `PSModulePath` al proceso y lo restaura al salir. La sustitución usa un archivo temporal protegido y restauración del cifrado anterior ante un fallo. `-PrepareOnly` comprueba existencia y permisos sin mostrar ni descifrar el archivo. Una advertencia de permisos previos insuficientes requiere rotar la clave en Stripe.

La clave no se escribe en Git, argumentos, historial ni salida. El proceso de prueba la recibe temporalmente en su entorno. No se comparte entre aplicaciones ni se reutiliza una clave de Vamo. La rotación y el acceso al usuario de Windows son responsabilidad del operador.

## Recursos autorizados

La cuenta seleccionada es **Entorno de prueba de Caona Labs**. La validación exige `livemode=false` y compara los identificadores esperados. Los identificadores de recursos no son credenciales.

| Recurso Test | Identificador | Condición |
| --- | --- | --- |
| Producto Presto | `prod_Vt6kLQ2MJLmcka` | Activo, metadatos Presto y Sandbox |
| Mensual | `price_1UrKXO3zeQolFQK8ONvsBIDV` | USD 39.00 por mes |
| Trimestral | `price_1UrKXS3zeQolFQK8Gf3Rfd0h` | USD 111.15 por tres meses |
| Semestral | `price_1UrKXW3zeQolFQK8kfsEBH1J` | USD 198.90 por seis meses |
| Anual | `price_1UrKXZ3zeQolFQK81t3fh8cD` | USD 374.40 por año |
| Portal dedicado | `bpc_1UrKXk3zeQolFQK8hsCdI9eL` | Configuración Presto Sandbox |

Los importes están expresados antes de impuestos. La categoría y la obligación fiscal siguen pendientes. El ensayo fija `tax_mode=none` únicamente en memoria para permitir una transacción sintética. La configuración del producto permanece sin definir hasta una decisión fiscal explícita.

## OAuth

`tools/sandbox/presto-oauth-smoke.py` arranca Core y Presto localmente con bases SQLite temporales, claves efímeras y una identidad sintética. Verifica autorización con PKCE, callback, asociación local, sesión protegida y cierre. La prueba se ejecutó correctamente. No valida Google externo ni la entrega de correo de recuperación. Las pruebas automatizadas de Core y Presto cubren los contratos adicionales.

```powershell
python tools/sandbox/presto-oauth-smoke.py --help
```

Consultar las opciones del script antes de ejecutar para indicar los dos directorios locales. Los artefactos temporales se eliminan al finalizar.

## Stripe Test

```powershell
& '.\tools\sandbox\Invoke-PrestoCoreSandbox.ps1' -CorePath "$env:TEMP\presto-phase3-f2263156722643f8a274e81d0f9d2ce1\core"
& '.\tools\sandbox\Invoke-PrestoCoreSandbox.ps1' -CorePath "$env:TEMP\presto-phase3-f2263156722643f8a274e81d0f9d2ce1\core" -Lifecycle
& '.\tools\sandbox\Invoke-PrestoCoreSandbox.ps1' -CorePath "$env:TEMP\presto-phase3-f2263156722643f8a274e81d0f9d2ce1\core" -Lifecycle -HostedCheckout
& '.\tools\sandbox\Invoke-PrestoCoreSandbox.ps1' -CorePath "$env:TEMP\presto-phase3-f2263156722643f8a274e81d0f9d2ce1\core" -Webhook
& '.\tools\sandbox\Invoke-PrestoCoreSandbox.ps1' -CorePath "$env:TEMP\presto-phase3-f2263156722643f8a274e81d0f9d2ce1\core" -Reconcile
```

La primera orden verifica el catálogo sin escribir. La segunda usa una base SQLite en memoria para publicar las ofertas locales, crea carteras sintéticas y llama a los servicios reales de Core y Stripe Test. Verifica creación y repetición de Checkout, portal, cobertura manual con vencimiento, contratación diferida, cancelación durante el diferimiento, primer cobro, renovación, fallo de pago y reactivación mediante un reloj de prueba. La suscripción del reloj se crea mediante la API de Stripe después de expirar el Checkout pendiente. La firma del evento se genera localmente sobre un evento recuperado de Stripe y se prueba también su duplicación. El resultado aprobado terminó con limpieza de los recursos sintéticos. La tercera orden concilia manifiestos locales de intentos con limpieza incompleta. Solo modifica recursos cuya pertenencia a la ejecución sintética puede comprobar.

El modo opcional `-Lifecycle -HostedCheckout` completó el formulario alojado mediante Edge y Playwright Core. Core verificó la sesión completada y proyectó la suscripción. La URL se transmite por entrada estándar al navegador, sin la clave API. La prueba solo usa la tarjeta y los datos sintéticos de Stripe. Para preparar la herramienta se puede instalar `playwright-core@1.56.1` con `npm install --prefix "$env:TEMP\presto-phase4-browser-tools" --no-save --ignore-scripts --no-audit --no-fund playwright-core@1.56.1`. Requiere Microsoft Edge instalado en Windows.

La prueba `-Webhook` completó el reenvío firmado mediante Stripe CLI hacia un servidor ligado a `127.0.0.1`. Core procesó eventos reales de creación y actualización de suscripción, incluida la cancelación al final del periodo. La base SQLite y la configuración de CLI son temporales y privadas. El filtro valida la firma y el modo, y descarta los eventos de otros clientes antes de enviarlos al controlador de Core. La salida de CLI y servidor se suprime para evitar registrar datos o secretos. El secreto de firma permanece en la memoria del proceso.

Para reproducir el ensayo de CLI en Windows se puede instalar `@stripe/cli@1.57.0` en una carpeta temporal con `npm install --prefix "$env:TEMP\presto-phase4-stripe-cli" --no-save --ignore-scripts --no-audit --no-fund '@stripe/cli@1.57.0'`. El paquete de plataforma contiene el ejecutable oficial. `-WebhookProbe` comprueba únicamente que la clave puede obtener una sesión de firma.

Un destino HTTPS persistente de desarrollo o staging sigue pendiente. Antes de habilitarlo se necesita una URL autorizada, un secreto `whsec_` propio y un filtro de aplicación que impida procesar eventos de Vamo. Nunca reutilizar un secreto Live. El reenvío local verificado no acredita una entrega a un servidor desplegado.

La prueba requiere permisos Test sobre productos y precios de lectura, clientes, Checkout, portal, suscripciones, facturas, métodos de pago, eventos y relojes de prueba. Algunos permisos dependen de la configuración de la clave restringida. Los recursos de catálogo y el portal se conservan para desarrollo. Los recursos temporales se cancelan o eliminan. Si falla la limpieza, el script guarda únicamente identificadores y la referencia de ejecución en un manifiesto dentro de la carpeta privada protegida para conciliación.
