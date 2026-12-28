# Presto — preparación técnica previa a Fase 6

> La [validación temporal en PremiumHosting](caona-hosting-external-test-2026-12-28.md) actualiza el estado de OAuth, Checkout y webhooks de este informe. Los recursos temporales se retiraron al cerrar el ensayo.

Fecha de verificación 2026-12-28. Referencia principal [preparación de Fase 5](caona-phase-5-readiness.md). Este ciclo no autoriza migración real, corte, despliegue ni cambios de producción.

## Referencias y estado

- Presto [Draft #57](https://github.com/JorgeTonos28/App_prestamos_3/pull/57), rama `codex/presto-technical-readiness`, dependiente de [#56](https://github.com/JorgeTonos28/App_prestamos_3/pull/56) en `b22e0355653734dec976f4b704d151a76f68d205`. Política de Fase 4 en `41b6d4865a432e64a264fbbac5e0b85cc3780b92`.
- Core [Draft #37](https://github.com/JorgeTonos28/caonalabs_web_portal/pull/37), rama `codex/presto-staging-catalog`, dependiente de [#36](https://github.com/JorgeTonos28/caonalabs_web_portal/pull/36) en `7d9669824d371048053fbc991072be39dd25a332`. El cambio mínimo permite el catálogo Presto en staging, exige Sandbox exclusivo y mantiene Live deshabilitado. La opción de compilación sin fuentes remotas solo actúa cuando se habilita expresamente.
- Los PR permanecen en borrador y sin fusionar. Vamo y el Issue #55 quedan fuera del alcance.

| Requisito | Estado | Evidencia y alcance |
| --- | --- | --- |
| 1. Ramas y PR | Completado y verificado | Dependencias anteriores comprobadas en GitHub. |
| 2. CI Presto | Completado y verificado | Workflow de permisos de lectura, acciones y MariaDB fijados por SHA/digest, lockfiles y artefactos sintéticos. [Ejecución de PR](https://github.com/JorgeTonos28/App_prestamos_3/actions/runs/52206443646). |
| 3. Infraestructura | Pendiente de autorización | Inventario documental y pila local. No se verificó capacidad ni acceso a un host persistente autorizado. |
| 4. Aislamiento staging | Implementado, pendiente de validación | Compose, imágenes, proxy, preflight, bases y volúmenes separados. Ensayo Docker local y alta sintética idempotente. Falta el host HTTPS persistente. |
| 5. OAuth | Implementado, pendiente de validación | Core y Presto reales verificados con TLS local, PKCE, identidad, alta explícita, sesión y logout sintéticos. Cliente y callback HTTPS persistentes pendientes. |
| 6. Stripe Test | Implementado, pendiente de validación | Cuenta Test autorizada, catálogo y portal comprobados. Contratación directa de prueba y escenarios indicados abajo. Falta verificar el flujo desde Core staging. |
| 7. Checkout alojado | Pendiente de autorización | Requiere staging público autorizado y sesión humana si Stripe presenta un desafío. Procedimiento en [runbook](../ops/staging/README.md). |
| 8. Webhooks HTTPS | Pendiente de autorización | No existe endpoint persistente autorizado. Firma e idempotencia cubiertas en pruebas sintéticas previas. Entrega real y reintentos quedan pendientes. |
| 9. Ciclo comercial | Completado y verificado en aplicación | Suites y ensayos de Fase 4 con reloj controlado. La prueba directa de Stripe no acredita el ciclo completo de Presto. |
| 10. Servicios de fondo | Implementado, pendiente de validación | Dos bases, dos aplicaciones, dos workers y dos schedulers verificados en Docker aislado. Reinicio de workers comprobado. Persistencia en host real pendiente. |
| 11. Seguridad y aislamiento | Completado y verificado en pruebas | Suites SQLite/MariaDB, pruebas negativas, preflight y verificación de procedencia de imágenes. Red pública, cookies y certificado real pendientes. |
| 12. Operación y recuperación | Implementado, pendiente de validación | [Runbook](../ops/staging/README.md) y restauraciones sintéticas verificadas. Falta ensayar respaldo y restauración del host staging. |
| 13. Riesgos | Completado y verificado | Riesgos identificados y detallados abajo. |
| 14. Ensayo con copia real | Bloqueado | Falta autorización específica de custodia, extracción y uso de datos de Carolina. No se extrajeron datos reales. |

## Pruebas reproducibles

Presto usa PHP 8.4.7, Node 22.22.1, Python 3.12.10, Composer 2.11.4 y MariaDB 11.4 por digest. El workflow instala desde lockfiles, compila, ejecuta precisión monetaria, pruebas del ejecutor y de staging, restaura dos veces por motor y corre PHPUnit completo con guardas de base aislada. Los informes JSON sintéticos se publican como artefactos por siete días. No hay despliegue automático ni secretos productivos.

- SQLite, 215 pruebas, 1.608 aserciones y ocho omisiones dependientes de MariaDB. MariaDB 11.4.14, 215 pruebas y 1.692 aserciones. [La última ejecución de código](https://github.com/JorgeTonos28/App_prestamos_3/actions/runs/52207817394) tardó 11,300 y 29,534 segundos de PHPUnit. Las dos restauraciones independientes por motor se conciliaron en 9,294 y 6,105 segundos respectivamente. Pasaron 27 comprobaciones de unidades menores, siete pruebas del ejecutor y seis de staging.
- Las siete deprecaciones de metadatos de `LoanLogicTest` se sustituyeron por `#[Test]` conservando los métodos y las aserciones. Una deprecación adicional del entorno Linux procedía de `APP_URL` ausente al evaluar `config/filesystems.php`. CI fija una URL sintética para evitarla. La ejecución posterior confirma el resultado.
- [La ejecución candidata](https://github.com/JorgeTonos28/App_prestamos_3/actions/runs/52210138982) pasó. GitHub advirtió que las acciones fijadas aún declaran Node 20 y actualmente se ejecutan con Node 24. Es una deuda de actualización del runtime de las acciones, independiente de Node 22 usado para compilar. Las imágenes base del staging están fijadas por digest, aunque los paquetes de `apt` se resuelven al construir. Para reproducir una instancia exacta se conservan los identificadores de las imágenes construidas.
- Core [ejecución específica](https://github.com/JorgeTonos28/caonalabs_web_portal/actions/runs/52206055896), 447 pruebas, 2.841 aserciones y dos omisiones, además de `npm run types:check`. El control general falla por formato en cuatro archivos preexistentes. [La misma comprobación en la base aprobada](https://github.com/JorgeTonos28/caonalabs_web_portal/actions/runs/52206532750) falla en esos mismos cuatro archivos. El análisis PHPStan local de esa base informó 62 errores y requiere tratamiento separado. Se evitó reformatear o modificar funcionalidades ajenas.
- OAuth se ejecutó contra el código real de Core `71d56746` y Presto `d93cba9f` mediante TLS de loopback con certificado temporal. Se verificaron redirección, PKCE, perfil, alta explícita, ruta protegida y logout. Se usaron SQLite, claves e identidades temporales. No acredita HTTPS público ni un cliente persistente.
- Se construyeron localmente imágenes de esos SHA. Los identificadores fueron `sha256:c5000ea8b6bbbdc17a79ec4105aeae1de34f734fec06353ddf60c03bda744717` para Core y `sha256:028ca934a39b374f89b3152671fa65ddf583999b16b8b91b75ba99d080fe3ec7` para Presto. Las etiquetas de procedencia se verificaron antes de ejecutar el ensayo aislado. La compilación de Core en staging usa fuentes CSS de reserva para evitar una dependencia de red en el build.

Los siete métodos afectados por `@test` eran `arrears_calculator_respects_start_of_day_for_overdue`, `arrears_calculator_counts_past_due_correctly`, `amortization_service_generates_schedule`, `arrears_calculator_respects_as_of_cutoff_for_payments`, `arrears_calculator_uses_installment_net_paid_without_fees`, `arrears_calculator_treats_interest_only_payment_as_current` y `arrears_calculator_marks_partial_interest_coverage_as_fractional_overdue`. El reporte final de ambos motores no registra deprecaciones.

## Stripe Test

El conector confirmó la cuenta autorizada `acct_1U9u5q3zeQolFQK8` con `livemode=false`. Se verificaron un producto Presto, cuatro precios activos asociados y un portal dedicado. Los importes son 3.900, 11.115, 19.890 y 37.440 centavos USD, con intervalos de 1, 3, 6 y 12 meses. El catálogo tiene impuestos exclusivos y la prueba no activa cálculo fiscal. No hay decisión fiscal productiva.

Se creó un reloj Test y dos clientes sintéticos independientes sin correo. En el primero se confirmó una factura Test pagada por USD 39, una cancelación al fin del periodo, su reversión y la cancelación final. En el segundo, el método de prueba que falla al cobrar dejó la suscripción incompleta y una factura con intento de pago. La suscripción se canceló al finalizar. No se creó ningún producto ni precio nuevo. Los objetos de prueba permanecen asociados al reloj y a su política de conservación de Stripe.

Referencias Test para auditoría en la cuenta autorizada

- Reloj `clock_1UrTKJ3zeQolFQK8BBrHYhAS`.
- Pago exitoso y cancelación `sub_1UrTKp3zeQolFQK8939tlTgQ`.
- Intento fallido `sub_1UrTN93zeQolFQK8WVpSHERK`.

Estas llamadas se hicieron directamente con el conector de Stripe Test. No prueban Checkout alojado, renovación natural por avance del reloj, entrega de webhooks HTTPS ni proyección a Presto. El conector disponible no expone el avance del reloj. La clave DPAPI no se encontró en las ubicaciones de desarrollo conocidas, por lo que no se utilizó para una prueba de Core contra Stripe. La verificación de solo lectura con `verify-stripe.py` queda pendiente de que el custodio habilite el secreto de Test en staging. Ninguna clave se imprimió o incorporó al repositorio.

## Infraestructura y propuesta de autorización

Se revisaron los perfiles y procedimientos versionados de Core, incluidos `docs/ops/production-profile.md`, `docs/ops/preproduction-readiness.md` y `docs/ops/runbook.md`. Describen alojamiento cPanel compartido y servicios productivos de otras aplicaciones. No demuestran capacidad libre actual ni un host de staging independiente. No se accedió a producción ni se alteraron sus servicios. No se identificó una conexión de staging persistente autorizada disponible en esta sesión.

La consulta de metadatos de GitHub de Presto, Core y Vamo devolvió cero entornos registrados y ninguna de las 20 implementaciones más recientes por repositorio. Core y Vamo tienen workflows de pruebas y de candidatos de lanzamiento. Estos metadatos no descartan infraestructura administrada fuera de GitHub. No se inspeccionaron secretos ni se ejecutaron despliegues.

La pila propuesta usa un host Linux aislado con Docker Compose, proxy Caddy HTTPS, dos MariaDB 11.4, redes internas separadas, volúmenes privados, workers, schedulers y correo capturado localmente. SMS permanece deshabilitado. El acceso normal se limita a redes autorizadas y el webhook Test se valida por firma. Se proponen `core-staging.caonalabs.com` y `presto-staging.caonalabs.com`. Son nombres propuestos y no URLs operativas.

Las imágenes locales informaron tamaños lógicos de 1.015.975.537 bytes para Core y 978.300.928 para Presto. Pueden compartir capas. El ensayo se ejecutó en Docker Desktop con 8 CPU y 8.279.191.552 bytes de memoria asignada. No se midió el consumo máximo de un servidor persistente. Dimensionar disco adicional para bases, respaldos, capas y retención, y verificar capacidad libre antes de aprobar. Un cPanel compartido no acredita capacidad para esta pila ni aislamiento de recursos.

No se contrataron servicios ni se generaron costos adicionales. El costo futuro depende de capacidad existente, almacenamiento, tráfico y certificados. Se recomienda confirmar primero si hay un host Docker aislado disponible. Si no existe, solicitar una cotización antes de contratar. Requieren autorización concreta el host y su presupuesto, DNS, puertos, contacto ACME, redes de operadores, salida HTTPS y custodia de secretos. No se solicita acceso a producción.

## Seguridad y recuperación

El preflight rechaza claves Live, bases compartidas, claves de aplicación repetidas, redes públicas abiertas, imágenes sin digest y configuraciones de cartera incompatibles. La inspección de etiquetas verifica SHA y tipo de aplicación. El proxy no publica la ruta de webhook Live. El contenedor de correo solo se expone en loopback y los procesos no disponen de credenciales SMS. La prueba local usa redes internas sin publicar puertos, valida el alta sintética idempotente y comprueba que se eliminan los recursos de su proyecto aleatorio.

Durante el ensayo se detectó que Compose dejaba servicios de perfiles inactivos al limpiar. Se retiraron los proyectos sintéticos identificados y se corrigió el procedimiento para activar todos los perfiles al desmontar y verificar contenedores, redes y volúmenes restantes. La prueba no debe informar éxito si falla la limpieza.

El [runbook](../ops/staging/README.md) explica inicialización, comprobación de catálogo, cliente OAuth, firma de webhooks, Checkout manual y recuperación. Antes de exponer staging se deben probar certificados, cookies seguras, restricciones IP, proxy, firma inválida, reintentos y eventos fuera de orden. Una entrega real de Stripe todavía no está demostrada.

## Condiciones previas al ensayo real

Se necesitan la autorización y custodia específica de la copia, barrera de escritor único, respaldo consistente de base y archivos con cifrado, inventario y clasificación de secretos, restauración aislada y conciliación exacta por tabla y préstamo. Deben verificarse documentos y referencias, controlar copias temporales y obtener aceptación del resultado. Carolina debe poder vincular su identidad mediante prueba explícita y contar con cobertura manual acreditada hasta su fecha real. Permanecen pendientes la política fiscal, la revisión jurídica de mora, cargos y conservación, el plan de comunicación y la reversión operativa. El corte exige una autorización independiente.

## Riesgos residuales

La falta de HTTPS persistente impide acreditar Checkout, OAuth entre dominios, entrega y recuperación real de webhooks. La capacidad y el costo del host aún son desconocidos. Los controles generales de formato y PHPStan de Core conservan deuda previa. La fiscalidad de Test es provisional. La validación local no sustituye pruebas del proxy, reinicios del host, restauración de staging ni seguridad perimetral. No se habilita Fase 6 con este informe.
