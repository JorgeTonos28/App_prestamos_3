# Fase 4 · Evidencia y configuración Sandbox

Este documento separa las pruebas externas de la política implementada. Solo se usan identidades, carteras y métodos de pago sintéticos. La credencial Test se lee mediante el mecanismo DPAPI local de Core. Nunca se incluye en Git ni se imprime.

## Preparación segura

Usar una copia de desarrollo de Core con PHP, Composer y las dependencias instaladas. El script comprueba que la clave tiene prefijo Test y verifica conectividad y cuenta autorizada. El archivo protegido se configura o reemplaza con el script de entrada enmascarada. No pegar claves en comandos, mensajes ni archivos del repositorio.

```powershell
$core = '<directorio local de Core de desarrollo>'
& '.\tools\sandbox\Set-PrestoStripeTestKey.ps1' -CorePath $core
```

Si ya existe una credencial válida, no es necesario volver a introducirla. El script utiliza protección DPAPI y permisos locales restrictivos. La configuración de prueba usa SQLite en memoria y recursos Test separados para Presto. No habilita Stripe Live.

## Reproducción

```powershell
python tools/sandbox/presto-oauth-smoke.py --core-path $core --presto-path (Get-Location).Path
& '.\tools\sandbox\Invoke-PrestoCoreSandbox.ps1' -CorePath $core
& '.\tools\sandbox\Invoke-PrestoCoreSandbox.ps1' -CorePath $core -Lifecycle
& '.\tools\sandbox\Invoke-PrestoCoreSandbox.ps1' -CorePath $core -Webhook
& '.\tools\sandbox\Invoke-PrestoCoreSandbox.ps1' -CorePath $core -Reconcile
```

El catálogo comprueba los cuatro precios aprobados. El ciclo crea recursos sintéticos, verifica idempotencia de Checkout, portal, cobertura manual, diferimiento, cobro, renovación, fallo y reactivación. El reloj Test permite avanzar periodos. La prueba de gracia reproduce un evento real de factura Test con una firma local y verifica el límite desde el periodo pagado. El ensayo de CLI usa eventos firmados reales en un listener de loopback. La firma local del ensayo y la entrega de CLI son verificaciones distintas.

La opción adicional de Checkout alojado requiere Microsoft Edge y Playwright Core en la carpeta temporal indicada por el script.

```powershell
& '.\tools\sandbox\Invoke-PrestoCoreSandbox.ps1' -CorePath $core -Lifecycle -HostedCheckout
```

El script solo acepta una sesión completada y pagada que Stripe Test confirme. Si el navegador presenta un aviso sin completar la sesión, informa el estado y limpia los recursos. El ciclo no debe considerarse una prueba de Checkout alojado cuando esa sesión sigue abierta.

## Resultado de la validación

- OAuth con TLS local completó PKCE, consulta de perfil, alta explícita, sesión y cierre.
- El ciclo de Stripe Test verificó catálogo, Checkout y portal por contrato, cobertura manual diferida, cancelación, renovación, pago fallido y reactivación. La gracia se comprobó con una factura Test y una reproducción firmada localmente de su evento.
- Stripe CLI entregó eventos firmados de creación y actualización al listener local de Core. La limpieza de los recursos sintéticos terminó correctamente.
- El ensayo adicional del Checkout alojado se detuvo ante un desafío del navegador. Stripe confirmó que la sesión seguía abierta. Se limpiaron los recursos y no se eludió el desafío. La finalización interactiva alojada queda pendiente de un entorno de navegador autorizado.

## Límites

La política fiscal sigue pendiente. El ensayo fija el tratamiento fiscal exclusivamente en memoria para permitir el flujo sintético. No establece una política fiscal comercial. La entrega a un endpoint HTTPS persistente de staging sigue pendiente. El OAuth local verifica PKCE, asociación, sesión y cierre con TLS local. No prueba Google externo ni entrega de correo de recuperación.

Los recursos temporales se cancelan o eliminan al finalizar. Si la limpieza resulta ambigua, la conciliación usa únicamente manifiestos protegidos y referencias de la ejecución sintética. Los productos, precios y portal Test de Presto se conservan para desarrollo. No ejecutar estas pruebas con credenciales Live.
