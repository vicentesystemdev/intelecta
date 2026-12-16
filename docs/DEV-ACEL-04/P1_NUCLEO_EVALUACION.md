# P1 — Núcleo de evaluación

Gobierno: CHG-2026-017 v0.13, v0.15/v0.16 @35205a0b. Base: 1f7ee21.

## INC03-R01

Inventario previo: migración nueva `2026_12_16_050400_protect_inc03_response_identity.php`, prueba focal `tests/Postgres/Inc03R01.php` y este registro. Ninguna migración anterior se modifica.

Reproducido con COMMIT real: una respuesta de FIJADA abierta pudo trasladarse a legacy. La función nueva verifica OLD y NEW antes del retorno legacy; impide cambiar intento, pregunta o PK si cualquiera de los padres es FIJADA. Conserva los locks de operaciones válidas y la corrección/expiración existentes. No requiere repetir las carreras históricas: los rechazos de identidad se adelantan, sin adquirir locks adicionales.

Prueba PostgreSQL aislada en `r01_ed2126a210ce` de `intelecta_inc01a_test_20261215_3f9cd69e`: PASS (salida y exit 0, 16/12/2026 01:22:39 America/La_Paz). Incluye origen abierto/finalizado, destino legacy abierto/finalizado y FIJADA, PK/pregunta, DELETE/soft-delete, conservación por huella de padres/hijas/respuestas en negativos, guardado/ACK, cierre repetido, omisiones y vencimiento natural de un minuto. No usa SQLite para acreditar COMMIT. Una primera ejecución falló en el contrato temporal antes de reproducir R01 y se preservó; no se atribuye corrupción a beta. El JSON final del ejecutor de prueba perdió el array de resultados por captura por valor del cierre; se corrigió el registrador para siguientes ejecuciones. Los resultados individuales observados y la salida PASS se conservan en la conversación; no se inventa un manifiesto histórico completo.

Evidencia local: `D:/INTELECTA_BETA03/DEV-ACEL04-20261216/PG-*`. Sin cambios en `intelecta_beta03`, original o F07. La autorización v0.15 sustituye la incorporación a la base anterior por una base nueva de trabajo.

Flujo FIJADA/banco/distractores acreditado en las comprobaciones detalladas abajo. H01-B/Gate 1 no cerrado.

## Banco y base nueva

Inventario P1 adicional: migraciones 050500 (precisión temporal de sello) y 050600 (clasificaciones pedagógicas inmutables por id_alt), ConsistenciaEvaluacionService, BancoIntegridadService/Controller, PreguntaController, rutas web, BancoIntegridad.jsx, DistractorClassification.jsx, Show.jsx, AppSidebar.jsx, DemostracionBaseSeeder y dos pruebas focales. No se cambia ninguna migración ejecutada previamente.

La precisión timestamp(0) del sello podía redondearse antes de una activación en la misma fracción de segundo. La nueva columna conserva seis decimales; no modifica el significado ni reconstruye sellos pasados. La comprobación PG de instalación nueva ejecutó 51 migraciones, banco con cero preguntas no elegibles, 12 postulantes ficticios y transición A0–A5 durable. Rol nuevo beta04_app sin LOGIN durante el corte, sin CONNECT PUBLIC; una única sesión, sin aplicación apuntando al nuevo destino. Se habilitó LOGIN y una regla HBA exacta nueva solo para esa base/rol local; los bytes de reglas anteriores se conservaron. La instancia no se reinició. Base previa intelecta_beta03 sin migrar ni eliminar.

El banco rechaza alternativas duplicadas y taxonomía incompleta; informa coincidencias de enunciado para revisión sin borrados automáticos. Huella de contenido por instrumento convencional. Clasificación MAT opcional, con autor, fecha, procedencia y significado; una entrada por versión de alternativa, sin modificar claves ni parámetros. Su ausencia se conserva como no clasificada.

SQLite focal: suite conservada p1-sqlite.xml con 28 pruebas / 79 aserciones PASS; base y calendario comprobados por separado, versión final 2 pruebas / 9 aserciones PASS. Evidencia PG nueva: `DEV-ACEL04-20261216/P1-*/corte.json`. Incorporación y validación HTTP acreditadas a continuación.

Validación autenticada P1 conforme en BETA-04: banco real de los seeders reutilizados = 100 preguntas (no 125 de la base anterior), 50 temas y cuatro instrumentos. Se preservaron fallos del harness: expectativa incorrecta de 125 y ponderación de plantilla que debía sumar 100; luego un lector HTTP usaba body en lugar de text. Se continuaron los intentos nuevos 1/2 de la base nueva, sin recrearlos ni cambiar reloj/plazos. Se observó guardado, ACK, recarga, vencimiento natural al acceso, cierre e historial únicos, contexto FIJADA. Resultado 50/100 con una omitida; 0/100 sin respuestas. Criterio MAT visible y permisos administrativos/estudiantiles comprobados. No se vuelve a certificar el temporizador DOM histórico: se reutiliza DEV-01 y se acredita el cierre autoritativo FIJADA por HTTP.

Se corrigió el seeder para que sus cuatro plantillas sumen 100 como exige el formulario existente, y las plantillas iniciales aún sin uso se ajustaron mediante su edición normal. Evidencias: p1-http-r3.json, p1-http-continuacion.json y p1-resultados-finales.json. Las incidencias previas no se borraron. P1 acreditado técnicamente; se continúa P2 bajo v0.15/v0.16. Gate 1 sigue abierto.
