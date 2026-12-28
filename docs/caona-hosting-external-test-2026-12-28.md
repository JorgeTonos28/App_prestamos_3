# Presto — ensayo externo temporal en PremiumHosting

Fecha 2026-12-28. Alcance autorizado de 24–48 horas en la cuenta cPanel existente. Se usaron identidades, carteras y pagos sintéticos de Stripe Test. No hubo corte productivo, cambios en Carolina, Vamo o Core productivo, ni operaciones Stripe Live.

## Referencias y entorno

- Presto [Draft #57](https://github.com/JorgeTonos28/App_prestamos_3/pull/57), candidato `bca688a2d2946d22ed40b486957d57b0cee57ad1`.
- Core [Draft #37](https://github.com/JorgeTonos28/caonalabs_web_portal/pull/37), candidato `71d56746f9c7ccb866316f26b3fc6b94721de811`.
- Propuesta de conocimientos operativos [Draft #39](https://github.com/JorgeTonos28/caonalabs_web_portal/pull/39), `c17f4cd36082953b563093384235590002cda5f3`, separada de los cambios funcionales.
- Artefactos Linux verificados por archivo. SHA-256 de los paquetes transferidos: Core `5c9aa9d5135a1efb582dec5e3ef365d5975553b2000b49b162254106c32a56b1`, Presto `60ac7ee3a3d0ed3a9bfabe153b9b1b5f18a5b5d0fe4011facdd478ff3275a30f`. El seeder de roles de sistema de Core se verificó por separado.
- Se utilizaron dos raíces públicas y dos aplicaciones privadas, bases y usuarios exclusivos, claves de aplicación, sesiones, cachés y colas independientes. HTTPS válido, cliente OAuth confidencial y claves M2M dedicadas. El acceso a interfaces se limitó al operador. El correo se capturó localmente y SMS quedó deshabilitado.
- Las cuatro entradas cron usaron `flock`, `timeout` y colas de la cuenta de prueba. Se registraron 48 ejecuciones correctas por tarea y 49 para la cola de Core. No hubo trabajos fallidos al cierre.
- Un filtro temporal de entrada verificó la firma antes de procesar eventos Test y descartó eventos ajenos a los espacios de Presto. Un fallo 503 de una entrega ya procesada se inyectó de forma limitada al ensayo.

## Evidencia del ensayo

| Prueba | Resultado observado |
| --- | --- |
| OAuth | Login real entre ambos orígenes HTTPS con PKCE, asociación explícita del usuario sintético, selección de cartera y cierre de sesión. Tras el logout se denegó la ruta protegida. |
| Checkout alojado | El operador completó el Checkout mensual Test desde el navegador. Core recibió los eventos firmados y Presto mostró cobertura activa. Una segunda cartera conservó el estado pendiente tras abandonar y reintentar el mismo Checkout. |
| Catálogo y portal | Cuatro ofertas de USD 39,00, 111,15, 198,90 y 374,40 con intervalos de 1, 3, 6 y 12 meses. Se comprobó la redirección al portal alojado de Stripe. La fiscalidad del ensayo quedó provisional, sin cálculo fiscal. |
| Cancelación | Se canceló al final del periodo y se revirtió la cancelación en Stripe Test. Core reflejó ambos cambios mediante eventos reales. |
| Renovación y fallo | Una tercera cartera sintética usó un Test Clock. El avance produjo una renovación pagada, una renovación fallida y un pago posterior de la factura. Se recibieron eventos HTTPS reales. La suscripción inicial de esta cartera se preparó por API, fuera del Checkout alojado. |
| Webhooks | 16 eventos únicos procesados al cierre: 1 `checkout.session.completed`, 2 `customer.subscription.created`, 8 `customer.subscription.updated`, 4 `invoice.paid` y 1 `invoice.payment_failed`. Firma inválida rechazaba con 400. Tras un 503 controlado, reenvíos manuales reales de Stripe CLI se aceptaron sin duplicar el evento en Core. No se comprobó el intervalo de reintento automático de Stripe ni el desorden de entrega real. |
| Aislamiento y finanzas | Tres carteras; se denegaron una lectura y un pago cruzados y una solicitud desde una pestaña obsoleta. Un préstamo y dos pagos sintéticos, uno retroactivo, sumaron USD 125,00. La comprobación decimal no encontró diferencias entre préstamo y ledger ni en las aplicaciones de pago. Dos ejecuciones de devengo mantuvieron la conciliación. |

El reloj virtual de Stripe avanzó respecto del reloj de las aplicaciones. La política de gracia se evaluó de forma controlada con el evento de renovación y el reloj de aplicación, obteniendo gracia antes de 72 horas y suspensión al cumplirlas. La proyección de la cartera con reloj virtual quedó sin autorización positiva cuando la hora comercial no coincidió con la hora real. El ensayo no acredita el ciclo completo de 90 días ni la recuperación de archivo en tiempo real sobre este hosting. Las pruebas controladas de Fase 4 y la [CI previa](https://github.com/JorgeTonos28/App_prestamos_3/actions/runs/52210138982) cubren esos escenarios en entornos aislados.

Se corrigieron permisos de lectura de los archivos compilados exclusivamente en las raíces públicas temporales. Las cuatro ofertas cargaron en el navegador sin solicitudes fallidas. No se modificó el código financiero candidato.

## Retirada y límites

- Se retiraron el endpoint Test, el Test Clock, los tres clientes sintéticos y la sesión pendiente. Stripe confirmó dos suscripciones canceladas y una sesión expirada. La eliminación de clientes y reloj completó la retirada tras respuestas 400/403 a intentos directos de cancelación. Se conservaron el producto, los cuatro precios y el portal Presto preexistentes. Stripe puede conservar eventos y facturas históricos de Test.
- Se eliminaron solo las cuatro entradas cron identificadas. Se verificó que el resto del crontab no cambió y que los cuatro locks quedaron libres. Se retiraron los dos usuarios y bases exclusivos, los dos subdominios, su certificado y clave exclusivos, y los tres directorios temporales. El DNS autoritativo respondió que ambos nombres ya no existían.
- Después de la retirada, `https://caonalabs.com/up`, `https://core.caonalabs.com/up` y `https://caro.caonalabs.com/up` respondieron 200. La ruta heredada de Carolina sigue siendo `caro.solucionesbtp.com`; su dominio vigente es `caro.caonalabs.com`. No se inspeccionaron registros financieros reales.
- Compartir cPanel mantiene el riesgo de un mismo usuario del sistema. No se verificó la redacción de registros de acceso del proveedor de hosting ni se ensayó aquí una restauración completa del host. La evidencia anterior es agregada y no contiene credenciales ni identificadores de clientes.
- El ensayo externo no autoriza el corte. Siguen pendientes la política fiscal, la revisión jurídica de mora, cargos y conservación, la autorización y custodia de la copia real, la cobertura manual acreditada de Carolina y la aceptación de la conciliación y del escritor único. La cuenta cPanel independiente para pruebas se pospone según el [Issue #40](https://github.com/JorgeTonos28/caonalabs_web_portal/issues/40).
