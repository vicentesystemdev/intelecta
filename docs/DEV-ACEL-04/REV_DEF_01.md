# REV-DEF-01 — Revisión funcional predefensa

Fecha: 16/12/2026, America/La_Paz. Gobierno consultado: `49794e7d65cc5b03396f85ee0afd000818c852b9`, CHG-2026-017 v0.15–v0.17. Resultado: correcciones ordinarias incorporadas y recorrido práctico acreditado, con los pendientes indicados abajo. No constituye aceptación institucional ni cierre de Gate 1.

## Candidato y destino

- Rama: `fix/rev-def-01-predefensa`; base preservada: `dfb6ac3649f207ca3e8fd4486ac586da63103c14`.
- SHA final del código incorporado: `872af79cf9f32eead6c11f4056d2cdbbc7c8bf0e`; padre: `eb5c96b595587569552ef0b90b199d7ebb330b08`. El commit posterior de esta acta añade únicamente documentación.
- BETA-04: `http://127.0.0.2:8083`, aplicación `D:/INTELECTA_BETA03/app`; identidad SQL observada: `127.0.0.1:5433 / intelecta_beta04_trabajo / beta04_app`.
- Publicación mediante push no forzado, sin PR ni merge. Sin migraciones, seeders, cambios de permisos ni reinicios de servicios.

## Revisión práctica y resultados

| Área | Comprobación efectivamente realizada | Resultado |
| --- | --- | --- |
| Cuatro roles | Autenticación, menús y cierre de sesión de Super Administrador, Administrador, Docente y Estudiante. URL administrativa denegada al estudiante; roles denegados al administrador; grupo ajeno denegado al docente. | PASS |
| Administración | Navegación por usuarios, roles/permisos, postulantes, personal, tutores, programas, grupos, materias, áreas, temas, inscripciones, matrículas/cuotas, habilitación, asistencia, banco, plantillas, simulacros, resultados y bitácora. Búsqueda de usuario; alta de usuario sin roles; alta, edición y archivo de programa ficticio sin dependencias. | PASS en lo observado; no se acredita CRUD exhaustivo de cada módulo |
| Formularios | Requeridos/correo y nombre desde navegador; fecha final inválida de programa e importe negativo de cuota rechazados. Dieciséis envíos inválidos en SQLite: vacíos, espacios, fechas, importes, relaciones y selecciones incompletas; HTTP 422 y sin altas. | PASS; no constituye cobertura de todas las combinaciones o duplicados |
| Convencional | Estudiante 3; intentos nuevos 1001–1004. Guardado, recarga conservando selección, omisión, temporizador, resultado, confirmación/cancelación y finalización explícita. | PASS |
| Vencimiento natural | 1001 finalizó con página abierta: 50/100, una omisión. 1003 venció incluso con modal abierto: 100/100. 1002 finalizó manualmente con 0/100; 1004 confirmó cierre con 100/100. Sin alterar reloj, duración ni fechas. | PASS para estos casos; cierre con navegador cerrado no repetido |
| CAT real | Intento 5: FastAPI, diez respuestas, recuperación tras recarga, avance adaptativo, cierre por máximo de preguntas. Theta 2,136; SD posterior 0,630; intervalo 0,925–3,410; 10/10 correctas. | PASS; no se exigió SD ≤ 0,45 |
| Seguimiento/distractores | Filtros por programas, grupos y materias; docente limitado a sus grupos; denominadores, omisiones y exposición desconocida diferenciados. FIS no presenta distribuciones MAT. | PASS |
| Exportación | Descarga real PDF/Excel de FIS, programa 2/grupo 3: 1.050/6.400, 16,41 %, 64 evaluaciones. PDF de una página renderizado e inspeccionado; Excel abierto offline y contrastado. | PASS |
| O2 | Ejemplos experimentales MAT/FIS y mensajes de limitación revisados visualmente. | PASS de presentación; predicción individual NO ACREDITADA |
| Presentación | Capturas reales 1366×768 y 1920×1080; modales adicionales a 1280×720. Tablas con desplazamiento interno, sin desbordamiento global en las pantallas registradas; estados vacíos y mensajes de acceso revisados. | PASS en las capturas |

La matriz RBAC existente sí permite al docente crear preguntas; se conservó esa capacidad. No se ampliaron ni revocaron permisos para preparar la demostración. No se usaron los intentos 201/202.

## Errores encontrados y correcciones

1. **Matrículas en blanco:** `localToday` no definido provocaba un error JavaScript. Se usa `fechaHoy`, ya suministrada por Laravel. Página y formulario de cuota comprobados después; subtítulo sin literal `null`.
2. **Finalización sin confirmación:** modal existente reutilizado, ligado al ID del intento activo. Cancelar conserva la rendición; confirmar califica; el vencimiento autoritativo sigue cerrando con el modal abierto.
3. **Indicadores históricos confundidos con FIJADA:** dashboard/ficha identifican el agregado histórico y muestran ausencia de registros; remiten a resultados/seguimiento actuales. No se inventó un agregado ni se alteró la calificación.
4. **Filtros y ámbito:** selector de programa con grupos autorizados, nombres legibles, carga/error visible y rechazo 403 uniforme en pantalla y exportaciones de grupos ajenos. Filtros de otras materias no muestran distractores MAT.
5. **Acceso denegado técnico:** reutilizada la pantalla localizada de prohibición para respuestas web 403; JSON conserva el código HTTP y las restricciones del servidor.
6. **Panel lento:** lectura sin hidratar todos los modelos de asistencia y reutilización de fechas/grupos/semanas. Medición local: 6.339 ms a 854 ms; máximo de memoria 92 a 56 MiB. Inventario de asistencia idéntico antes/después y regresiones conformes. Hubo previamente un timeout HTTP 500 de arranque en frío; esta medición no garantiza carga concurrente ni atribuye todo el timeout al panel.

## Pruebas, incorporación y preservación

SQLite **en memoria**, con guarda de destino antes de RefreshDatabase: **6 pruebas, 119 aserciones, 0 fallos**, incluyendo cuatro casos nuevos y dos regresiones del panel directamente afectado. El primer ensayo falló por APP_KEY efímera ausente y fixture sin borrador guardado; se corrigió el arnés y se conservaron ambas salidas. Build final conforme. No se repitieron suites históricas completas. Se reutilizan las pruebas acreditadas de cero/nulo en Excel y manejo de caída/idempotencia CAT; las descargas actuales contienen un porcentaje positivo, no se presentan como un nuevo ensayo cero/nulo o de indisponibilidad.

Incorporación por hashes de archivos y recursos compilados; manifiesto frontend sustituido al final, conservando assets anteriores. Una sustitución inicial del manifiesto falló por el argumento de respaldo vacío de PowerShell; se preservó la incidencia y se completó con ruta explícita, sin repetir operaciones de datos. No se requirió reiniciar la web.

Cierre observado: **1.000 postulantes, 1.004 evaluaciones, 4.006 respuestas convencionales, 5 intentos CAT, 50 respuestas CAT, 55 migraciones; cero intentos abiertos**. Se conservaron configuración, APP_KEY y almacenamiento. `.env` mantiene SHA-256 `AEEC31C2502CABB67F745F15E1AAC8788816A4E41EA48F57744BC03220005F7E`. PostgreSQL/web/CAT siguen en sus listeners locales y PID previos. No se intervino original, base anterior ni F07.

Fixtures nuevas: usuario 1007 `revdef01@demo.intelecta.test` pendiente de activación y sin roles; programa 3 `REVDEF01`, inactivo/archivado, sin grupos ni inscripciones; intentos convencionales 1001–1004 y CAT 5 del postulante ficticio 3. No se eliminaron estas evidencias.

Evidencia privada: `D:/INTELECTA_BETA03/REV-DEF01-20261216`, con capturas y `pantallas.json`, XML de pruebas, builds, incorporación, perfiles, comprobaciones de destino, PDF/Excel y recibo final SHA-256. Los metadatos de viewport prevalecen sobre los sufijos de nombres de capturas. La consola de cierre registró cero errores/avisos nuevos desde la última incorporación; los errores históricos permanecen conservados.

## Backups: impedimento material y propuesta mínima

Se leyó `docs/plan_backup_incremental_intelecta.md`. No se encontró implementación reutilizable. **No implementado ni activado; no se generó un respaldo.** No hay rol/canal separado de mínimo privilegio acreditado: `beta03_admin` es superusuario, `beta04_app` es la credencial de aplicación y `beta03_app` no conecta a la nueva base. Esta observación focal no demuestra que no pueda existir algún rol con otro nombre.

La política exige credenciales separadas, cifrado y ejecución controlada por infraestructura. Reutilizar al superusuario o la credencial web incumpliría esas condiciones. Conforme al encargo, queda únicamente esta propuesta, sin roles, permisos ni infraestructura nuevos:

- Pantalla exclusiva de Super Administrador para solicitar una copia del destino fijo `intelecta_beta04_trabajo`, sin rutas, base ni argumentos proporcionados por el usuario.
- Ejecutor externo supervisado, con credencial dedicada previamente acreditada y entrada segura; `pg_dump` personalizado, fuera de la petición web. Pendiente acreditar rol, permisos de lectura/cobertura y depósito privado cifrado independiente, fuera de public/Git.
- Historial pendiente/ejecutando/completado/fallido, responsable, hora, tamaño, SHA-256 y bitácora saneada. No almacenar contraseña ni ruta privada en la interfaz.
- `pg_restore --list` offline, código de salida y hash para inspección del archivo; restauración probada sería una acreditación distinta. Sin eliminación/rotación/restauración automática.

No se añadió una pantalla simulada ni se usó F07 como depósito. Resolver el impedimento requiere acreditar el canal independiente o autorizar expresamente la ampliación correspondiente.

## Inventario y recorrido de jurado

Diez archivos operativos modificados:

- `app/Domains/LearningAnalytics/Services/DistractorDescriptivoService.php`
- `app/Domains/LearningAnalytics/Services/PanelAcademicoService.php`
- `app/Http/Controllers/DashboardController.php`
- `app/Http/Controllers/PanelAcademicoController.php`
- `bootstrap/app.php`
- `resources/js/Pages/Academico/Panel.jsx`
- `resources/js/Pages/Admin/Dashboard.jsx`
- `resources/js/Pages/Estudiante/Evaluaciones.jsx`
- `resources/js/Pages/Institucional/FichaAcademica/Show.jsx`
- `resources/js/Pages/Institucional/MatriculasCuotas/Index.jsx`

Nuevos: `tests/Feature/Resultados/RevDef01Test.php` y esta acta. Doce archivos en total respecto a la base, sin migraciones ni cambios científicos.

Recorrido recomendado, con contraseñas bajo custodia y nunca en Git:

1. Super Administrador `adriana.choque@avalancha.edu.bo`: dashboard, usuarios/roles, programa ficticio archivado y bitácora.
2. Administrador `marco.torrez@avalancha.edu.bo`: postulantes/ficha, matrículas/cuotas, resultados y seguimiento; FIS programa 2/grupo 3 y descargas.
3. Docente `rodrigo.salazar@avalancha.edu.bo`: seguimiento de su grupo y rechazo de otro; distractores MAT y sus denominadores.
4. Estudiante `mariana.quispe@postulante.avalancha.edu.bo`: resultados 1001/1003/1004, recuperación en un intento nuevo si se desea y resultado CAT 5. Una nueva rendición genera sus propios datos; no reutilizar intentos cerrados.
5. O2: mostrar exclusivamente ejemplos MAT/FIS, carácter experimental y ausencia de acreditación individual.

Límites reales: no se certifica CRUD exhaustivo de todos los módulos, concurrencia general, recuperación ante una nueva caída CAT ni cierre con navegador cerrado en esta revisión. Simulacros futuros permanecen fuera de ventana y no se forzaron. P3 individual sigue NO ACREDITADO, Gate 1 abierto, cinco puertas históricas false; datos sintéticos y lectura descriptiva. Backups pendientes por el impedimento explícito. Dirección 00 conserva la aceptación posterior.
