# P1 — Núcleo de evaluación

Gobierno: CHG-2026-017 v0.13, v0.15/v0.16 @35205a0b. Base: 1f7ee21.

## INC03-R01

Inventario previo: migración nueva `2026_12_16_050400_protect_inc03_response_identity.php`, prueba focal `tests/Postgres/Inc03R01.php` y este registro. Ninguna migración anterior se modifica.

Reproducido con COMMIT real: una respuesta de FIJADA abierta pudo trasladarse a legacy. La función nueva verifica OLD y NEW antes del retorno legacy; impide cambiar intento, pregunta o PK si cualquiera de los padres es FIJADA. Conserva los locks de operaciones válidas y la corrección/expiración existentes. No requiere repetir las carreras históricas: los rechazos de identidad se adelantan, sin adquirir locks adicionales.

Prueba PostgreSQL aislada en `r01_ed2126a210ce` de `intelecta_inc01a_test_20261215_3f9cd69e`: PASS (salida y exit 0, 16/12/2026 01:22:39 America/La_Paz). Incluye origen abierto/finalizado, destino legacy abierto/finalizado y FIJADA, PK/pregunta, DELETE/soft-delete, conservación por huella de padres/hijas/respuestas en negativos, guardado/ACK, cierre repetido, omisiones y vencimiento natural de un minuto. No usa SQLite para acreditar COMMIT. Una primera ejecución falló en el contrato temporal antes de reproducir R01 y se preservó; no se atribuye corrupción a beta. El JSON final del ejecutor de prueba perdió el array de resultados por captura por valor del cierre; se corrigió el registrador para siguientes ejecuciones. Los resultados individuales observados y la salida PASS se conservan en la conversación; no se inventa un manifiesto histórico completo.

Evidencia local: `D:/INTELECTA_BETA03/DEV-ACEL04-20261216/PG-*`. Sin cambios en `intelecta_beta03`, original o F07. La autorización v0.15 sustituye la incorporación a la base anterior por una base nueva de trabajo.

P1 restante (flujo FIJADA/banco/distractores): en ejecución. H01-B/Gate 1 no cerrado.
