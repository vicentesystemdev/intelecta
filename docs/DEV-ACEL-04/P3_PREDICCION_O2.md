# P3 — Predicción experimental O2

Fuente congelada: INTELECTA_ANALITICA_LAB@8f386beed40ff39d1114676e78e2a302500d96e7; autorización v0.15/v0.16 @35205a0b. No se modificó el repositorio científico ni se abrió ningún CSV individual, etiqueta o conjunto de prueba.

Cambios: PrediccionO2Service/Controller, vista Academico/PrediccionO2.jsx, ruta/menú, resources/prediccion (dos JSON originales y parámetros), test unitario y seis vectores ficticios nuevos escritos a mano. Sin migraciones. Solo se ejecuta regresión lineal MAT/FIS, aunque el artefacto original íntegro contiene también el candidato descartado. Sellos exactos MAT 2b1f9955…922fd4, FIS 3cdfeed1…3f440 y parámetros e3e67876…3768c acreditados antes de inferir.

Se conserva orden de diez variables, indicador de faltante congelado, medianas/medias/escalas, coeficientes e intercepto, acotación [0,100], tipos/dominios/unidades y evento/disponibilidad estrictamente anteriores a C6. Rechazo de variables extra, theta/distractores, materias sin modelo, corte cambiado, nulos obligatorios y disponibilidad tardía. No entrena, recalibra, selecciona, consume prueba ni reestima métricas científicas. BASE EXPLORADA, INFERENCIA_INCONCLUSA y ausencia de validación externa se mantienen.

Pruebas: 2 pruebas / 32 aserciones PASS; seis vectores nuevos contrastados con aritmética NumPy a tolerancia de portabilidad 1e-10 puntos. No se reproduce ni reevalúa el conjunto científico de validación/prueba; no se afirma identidad bit a bit con el entorno histórico. Las métricas originales permanecen intactas.

STOP focal para pronósticos individuales de la población operativa: base recién creada, sin seis semanas de FIJADA disponibles al C6 congelado 2027-04-12T04:00:00Z ni disponibilidad verificable de todas las dependencias. No se cambia el contrato a otra cohorte/fecha, no se retrofechan resultados para fabricar cumplimiento. La vista ofrece únicamente cálculo ilustrativo con vectores/fechas contractuales ficticios, identificado como tal; no atribuye la cifra a un postulante. La integración numérica está implementada, la inferencia sobre registros operativos NO acreditada. La limitación no impide P4 independiente.

Incorporación y comprobación HTTP pendientes del acceso Windows beta ya solicitado para P2. Las cinco puertas históricas false, D05 empírico y H01-B/Gate 1 no se declaran cerrados.
