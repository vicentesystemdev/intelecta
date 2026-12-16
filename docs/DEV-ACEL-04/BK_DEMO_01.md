# BK-DEMO-01 — Copias funcionales de BETA-04

16/12/2026, America/La_Paz. Gobierno consultado íntegramente: `2f1caa141100825267b4641f4dd5acdc7a2fdc6d`, CHG-2026-017 v0.18, blob `25c491a88437ef54315110c840b287f94b7821ab`. Base preservada: `c0a9c32c42cfc1ea6824d3b660842fe46d2ee43e`.

**Resultado: módulo incorporado y una copia real completada e inspeccionada. Restauración NO ACREDITADA.** Rama `feat/bk-demo-01-backups`; SHA final operativo `29e7069e23f8114a372cb74cb65dd9656d0f8fba`, sobre `26cf62b`. El commit posterior de esta acta solo añade documentación. Push no forzado, sin PR ni merge.

## Cambios

- Sistema → Copias de seguridad, exclusivamente Super Administrador activo, con protección de servidor y menú. Solicitud, historial paginado, responsable, fechas, estados, tamaño, identificador, SHA-256 y mensajes saneados; sin descarga ni restauración web.
- Una tabla aditiva `copias_seguridad`, migración `2026_12_16_150000_create_copias_seguridad_table`. Índices únicos para repetición del identificador de solicitud y una sola solicitud activa. Se conservan las 55 migraciones anteriores; total actual 56. Sin cambios a reglas académicas o científicas.
- Comando manual `beta:backup`, separado de HTTP. La web no acepta base, rutas, contraseña, comando ni argumentos. No hay worker permanente, instalación de paquetes ni servicio nuevo.
- Ejecutor con destino fijo `127.0.0.1:5433 / intelecta_beta04_trabajo`, `pg_dump` 17.2 personalizado, transacción de lectura y snapshot exportado compartido para conteos y dump. Inventario de relaciones/secuencias contrastado con TOC de `pg_restore --list` 17.2; código de salida, tamaño y hash comprobados antes de completar. Fallos conservan evidencia/partes y no se reintentan automáticamente.

## Credencial, aislamiento y custodia acreditados

La inspección focal inicial encontró solo administrador y cuenta de aplicación con lectura completa de la base; no una credencial independiente reutilizable. PROME intervino personalmente en la consola administrativa y eligió la contraseña del nuevo **`beta04_backup`** mediante `\password`, bajo SCRAM. Sin contraseña en argumentos, archivos, `.env` web, Git o registros; el ejecutor la recibe oculta en consola y la utiliza en memoria.

Rol LOGIN sin SUPERUSER, CREATEROLE, CREATEDB, REPLICATION, BYPASSRLS ni membresías. CONNECT a la base fija, USAGE de esquemas y SELECT de objetos/secuencias necesarios; no `pg_read_all_data`, escritura académica, USAGE/UPDATE de secuencias ni propiedad nueva de objetos. Cobertura efectiva: cero relaciones sin lectura y cero con escritura. No se deshabilitó RLS ni se modificaron roles preexistentes.

Tres reglas HBA antepuestas exclusivamente para ese rol: permitir la base fija por loopback con SCRAM y rechazar otros destinos IPv4/IPv6. Se conservaron íntegramente los bytes anteriores, comprobados como sufijo; sin errores de análisis. Recarga focal autorizada, sin reinicio. Algunos CONNECT/TEMP heredados de PUBLIC siguen figurando en ACL; **el aislamiento de otras bases lo impone HBA**, no una falsa ausencia de privilegios PUBLIC. El propio ejecutor acreditó el rechazo HBA al intentar conectar a `postgres`; no ejecutó SQL allí ni accedió a la base anterior.

Depósito exclusivo fuera de public/Git, sin usar F07. BitLocker D: FullyEncrypted, protección On, 100 %, XtsAes128, volumen desbloqueado; espacio libre observado superior a 900 GB. Raíz sin reanálisis, propietario PROME, herencia deshabilitada, ACL solo PROME/SYSTEM/Administradores. Dump y temporales heredan la ACL privada; el archivo final tiene propietario Administradores, autorizado por esa ACL. La cuenta web beta no tiene concesión de acceso. Custodia de recuperación confirmada previamente por PROME, sin solicitar ni registrar la clave. Cada ejecución revalida cifrado, capacidad, ACL y huella de HBA antes de admitir la credencial.

## Copia real y pruebas

Solicitud del Super Administrador ficticio Adriana Choque Mamani, creada desde el navegador:

- ID: `da97d0ce-afbe-49dc-a986-fbf0ad0e4990`.
- Finalización: **16/12/2026 11:17:07 America/La_Paz**.
- Tamaño: **1.837.337 bytes**. Duración observada del ejecutor: 4,71 s; no es una garantía futura.
- SHA-256: `1388377AB5F1B55DF75B5A90791EEF186F46EDEBBBB7B3E7F04A3549D6534C49`, recalculado sobre el archivo conservado y coincidente con historial/recibo.
- **217 relaciones, 162 secuencias, 2.623 entradas TOC** de los esquemas existentes de la única base autorizada. Conteos del snapshot guardados en inventario privado. `pg_dump=0`, `pg_restore --list=0`; formato CUSTOM, servidor y cliente 17.2. No se restauró ni se hizo una copia de clúster/WAL.

| Comprobación | Resultado/evidencia |
| --- | --- |
| SA autorizado; otros tres roles y URL directa rechazados | PASS en navegador y pruebas backend GET/POST; enlace ausente para los otros roles |
| CSRF, parámetros arbitrarios, repetición y única solicitud activa | PASS, pruebas focales y tres índices efectivos en PostgreSQL |
| Solicitud → ejecutando → completado | PASS real; bytes/hash visibles; sin descarga pública |
| Fallo sin éxito falso ni archivo utilizable | PASS real y focal; solicitud anterior conservada como fallida |
| Hash, TOC/cobertura y credencial separada | PASS real; lectura completa, cero escrituras/membresías y rechazo de otra base |
| Historial y bitácora | PASS, dos solicitudes y seis eventos de sus ciclos; comprobación visual |
| Pruebas automatizadas | **9 SQLite en memoria, 87 aserciones, 0 fallos**; build conforme. Fixtures exclusivamente en memoria, sin seeders operativos |
| Preservación | PASS: mismos 1.000 postulantes, 1.004 evaluaciones, 4.006 respuestas, 5 CAT/50 respuestas, decisiones y observaciones; cero intentos o solicitudes abiertos |

APP_KEY y `.env` conservaron sus huellas previas. Los listeners PostgreSQL/web/CAT permanecen locales con los mismos procesos. No se intervino original, base anterior, F07 ni otros frentes. Se conservan las reservas de Gate 1 y predicción individual.

Incidencia resuelta: la primera solicitud `4077210e-6595-4ada-afbe-e9ca4065c0b1` falló **antes de pg_dump** porque PDO envuelve el rechazo HBA en SQLSTATE 08006. El servidor acreditó el rechazo correcto. Se corrigió únicamente su clasificación: exige el rechazo explícito y host/rol/base exactos; errores de contraseña, red o destinos distintos no se aceptan. Nueve pruebas focales conformes y posterior copia nueva; no se reejecutó la solicitud fallida ni se alteró su historial. El primer ensayo SQLite carecía del driver en la configuración CLI beta; se habilitaron extensiones existentes solo en ese proceso de pruebas, sin cambiar la configuración beta.

## Demostración habitual

1. Entrar como `adriana.choque@avalancha.edu.bo` y abrir Sistema → Copias de seguridad. Las contraseñas quedan bajo custodia; no están en este documento.
2. Mostrar la copia completada existente, tamaño, hash y bitácora. Si se requiere una nueva, pulsar **Solicitar copia de seguridad** y copiar su UUID. Solo una activa a la vez.
3. PROME abre PowerShell administrativo para la comprobación BitLocker y ejecuta:

   ```powershell
   powershell.exe -NoProfile -ExecutionPolicy RemoteSigned -File "D:\INTELECTA_BETA03\app\ops\bk-demo-01\Ejecutar-Copia.ps1" -Id "UUID-DE-LA-SOLICITUD"
   ```

   Sustituir solo el UUID; introducir la contraseña de **beta04_backup** en el prompt oculto. No volver a ejecutar `Preparar-Rol.ps1`: el rol ya existe. No introducir la contraseña en la línea de comandos.
4. Actualizar el historial: debe mostrar completado, bytes y SHA-256. El custodio conserva el archivo, inventario y recibo privados; no se publican ni se descargan desde la web. Si falla, mostrar fallido, conservar evidencia y diagnosticar antes de crear otra solicitud.

Límites: inspeccionar el archivo no prueba una restauración. Sin programación periódica, rotación/borrado automático, recuperación web, respaldo institucional o PITR. Una interrupción abrupta puede dejar una solicitud ejecutando: conservar estado y parciales para conciliación humana, sin liberar/reintentar a ciegas. Nuevos objetos/ACL incompatibles, RLS, cambio de HBA, falta de cifrado/capacidad o cobertura indeterminada impiden completar la copia.

## Archivos afectados

Diecisiete archivos respecto a la base:

- `app/Console/Commands/ProcesarCopiaBeta.php`
- `app/Domains/Backups/Models/CopiaSeguridad.php`
- `app/Domains/Backups/Services/BackupService.php`
- `app/Domains/Backups/Services/BetaBackupTarget.php`
- `app/Domains/Backups/Services/PostgresBackup.php`
- `app/Http/Controllers/Admin/CopiaSeguridadController.php`
- `database/migrations/2026_12_16_150000_create_copias_seguridad_table.php`
- `ops/bk-demo-01/Custodia.ps1`
- `ops/bk-demo-01/Ejecutar-Copia.ps1`
- `ops/bk-demo-01/Preparar-Rol.ps1`
- `ops/bk-demo-01/administrar.php`
- `ops/bk-demo-01/crear-rol.sql`
- `resources/js/Components/AppSidebar.jsx`
- `resources/js/Pages/Admin/Backups/Index.jsx`
- `routes/web.php`
- `tests/Feature/Seguridad/BackupDemoTest.php`
- Esta acta.
