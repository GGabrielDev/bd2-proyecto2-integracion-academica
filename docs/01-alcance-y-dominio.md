# 01 — Alcance, Dominio Destino UNEG y Fuentes Externas Heterogéneas (Equipo 3)

## 1. Contexto Normativo del Sistema Destino (UNEG)

El diseño de este integrador responde a los lineamientos de **Equipo 3 — Integración de Información Académica**, definiendo a la **Universidad Nacional Experimental de Guayana (UNEG)** (`reglamentos.pdf`) exclusivamente como el **modelo y sistema destino** hacia el cual se normalizan e integran datos provenientes de fuentes externas heterogéneas:

- **Reglamento de Estudios de Pregrado (Res. CU-O-06-290):** Sedes regionales (`Puerto Ordaz`, `Ciudad Bolívar`, `Guasipati`, `El Callao`), Proyectos de Carrera de Nivel Técnico (`TSU`, 6 semestres) y Profesional (`Licenciado` / `Ingeniero`, 9 semestres), lapsos semestrales regulares (`14–16` semanas), carga académica regular (`2–22 UC`, hasta `26 UC` con índice `≥ 7.00`), **Régimen Condicional** (máx. `16 UC` en 2.ª vez y `12 UC` en 3.ª vez) y los **10 estatus académicos oficiales del modelo destino UNEG/CACE**: `activo`, `inactivo`, `no_inscrito`, `regimen_condicional`, `retiro_temporal`, `suspension_temporal`, `retiro_definitivo`, `suspension_definitiva`, `egresado` y `expulsado`.
- **Curso Intensivo Vacacional CIVA-UNEG (Res. CU-O-08-327):** Lapsos intensivos de `5` semanas, carga de `2–7 UC` (máx. `2` unidades curriculares), sin pruebas recuperativas y con ponderación máxima de `25%` (`2.5 pts`) por evaluación.
- **Reglamento de Evaluación del Desempeño Estudiantil (Res. CU-O-06-424):**
  - Modelo integral por **competencias** en 3 momentos (`inicial`, `procesos`, `integrador`) con técnicas de `auto_evaluacion`, `co_evaluacion` y `hetero_evaluacion`.
  - Escala oficial definitiva entera de **1 a 10 puntos**, siendo **6 puntos** la calificación mínima aprobatoria (Art. 28).
  - Tabla oficial de conversión porcentual a nota definitiva entera (**Art. 27**): `01–14% → 1`, `15–24% → 2`, `25–34% → 3`, `35–44% → 4`, `45–54% → 5`, `55–64% → 6`, `65–74% → 7`, `75–84% → 8`, `85–94% → 9`, `95–100% → 10` (abandono sin nota acumulada `→ 1`, Art. 30). Las escalas externas (ej. `0–20` o `0–100`) se normalizan porcentualmente en la capa de adaptación antes de aplicar el Art. 27.
  - Calificaciones especiales y cualitativas: **`OB`** (Nota de Observación, Art. 21, requiere `≥ 4` acumulado), **`NP`** (No Presentó, Postgrado Art. 93) y **`A` / `NA`** para Talleres de Desarrollo Humano y Participación Comunitaria (`0 UC`, Art. 31).
  - Reglas de control: tope de **`25%`** por actividad evaluativa (Art. 10), asistencia mínima **`75%`** en Pregrado (`80%` en Postgrado) e **Índice Académico** ponderado a 2 cifras decimales **incluyendo las unidades curriculares reprobadas** (Art. 34).
  - Reconocimientos de grado (Pregrado Art. 79): `Cum Laude` (`9.23–9.48`), `Magna Cum Laude` (`9.49–9.79`) y `Suma Cum Laude` (`9.80–10.00`).
- **Estudios de Postgrado (Res. CU-O-11-569):** Soporte extensible en catálogos/JSON para períodos trimestrales (`12–14` semanas) o modulares (`4–6` semanas), alumnos `regulares`, `libres` y `oyentes`, y umbral de permanencia con índice `≥ 8.00`.
- **Beneficios Socioeconómicos (`BSEUNEG` en destino — Res. CU-O-05-328, Preparadores CU-O-12-622 y Beca-Trabajo S-O-02-066):** `beca_basica`, `beca_residencia`, `beca_excelencia`, `ayudantia_formacion_integral`, `ayudantia_basica_profesional`, `ayudantia_deportiva`, `ayudantia_cultural`, `preparador` y `estudiante_asesor`.

---

## 2. Las 4 Fuentes Externas Heterogéneas (API Mock) y Dominio Destino UNEG

La API Mock simula **4 fuentes/universidades externas heterogéneas** (en **JSON** y **XML**) con nombres de atributos, jerarquías, códigos de estado y escalas distintas a las de la UNEG. La **capa de adaptación** mapea y transforma cada entrada hacia el modelo destino UNEG, cuyo identificador natural único y transversal en MySQL es la **Cédula de Identidad (`cedula`)** (eliminando `carnet`).

| Fuente Externa Simulada | Código | Dominio Autoritativo en Destino (*Source of Truth*) | Endpoints Mock (JSON / XML) | Particularidades Externas que Traduce el Adaptador |
| :--- | :--- | :--- | :--- | :--- |
| **Sistema de Admisión Externo** | `ext_admision` | Identidad del estudiante UNEG (`estudiantes`: `cedula`, nombres, correo, `sede`, `proyecto_carrera`, `nivel_estudio`, `tipo_alumno`, `estado_academico`) | `GET /mock/ext-admision/v1/applicants` *(JSON)* | Atributos externos (`student_dni`, `first_name`, `last_name`, `campus_code`, `academic_status`, `emergency_contact`) que el adaptador traduce al catálogo de sedes y 10 estatus UNEG. |
| **Fondo de Bienestar Externo** | `ext_bienestar` | Subdocumento `estudiantes.perfil_json.beneficio_socioeconomico` (enriquecimiento parcial sin pisar identidad) | `GET /mock/ext-bienestar/v1/grants` *(JSON)* | Llaves como `citizen_id`, `grant_category`, `term_code`, `coverage_pct`, `weekly_hours`; el adaptador homologa hacia categorías BSEUNEG. |
| **Registro Académico Externo** | `ext_registro` | Catálogo UNEG (`asignaturas`, `periodos_academicos`) e `inscripciones` | `GET /mock/ext-registro/v1/terms`, `/courses`, `/enrollments` *(JSON)* | Estructuras externas (`course_code`, `credit_units`, `unit_category`, `student_dni`, `section_id`, `attempt`) mapeadas al esquema relacional UNEG. |
| **LMS / Evaluaciones Externas** | `ext_lms` | `calificaciones` y `detalle_evaluacion_json` (escala destino UNEG `1..10`, Art. 27, `OB`/`NP`/`A`/`NA`, asistencia, competencias y rectificaciones) | `GET /mock/ext-lms/v1/grades` *(JSON v1)*, `/v2/grades` *(JSON v2)* y `GET /mock/ext-lms/v2/actas.xml` *(XML)* | Recibe escalas `0–20` o `0–100`, payloads planos (`v1`), anidados (`v2`) y XML externo con etiquetas no-UNEG (`<studentRecord>`, `<score scale="20">`); incluye `?simular_cambio_atributo=1` y `/api/v1/mock/config`. |

### Las 4 Entidades Académicas en el Sistema Destino (UNEG)
1. **`estudiantes`**: Identidad UNEG (`cedula` única, `nombres`, `apellidos`, `email_institucional`, `sede`, `proyecto_carrera`, `nivel_estudio`, `tipo_alumno`, `cohorte`, los 10 `estado_academico` CACE) + `perfil_json` (enriquecido en `beneficio_socioeconomico`, más `contacto_emergencia`, `datos_ingreso` y `ext`).
2. **`asignaturas` (Unidades Curriculares)**: Catálogo institucional UNEG (`codigo`, `nombre`, `descripcion`, `tipo_unidad`: `regular` / `taller_desarrollo_humano` / `proyecto_investigacion`, `creditos`: `0` para talleres o `1..20`, `area_conocimiento`, `departamento`, `activa`).
3. **`inscripciones`**: Vínculo único `(estudiante_id, asignatura_id, periodo_id)` con `seccion`, `intento_numero`, `modalidad_cursado`, `estado_inscripcion` y fuente origen.
4. **`calificaciones`**: Nota definitiva oficial UNEG entera `1..10` (`nota_definitiva`), acumulado porcentual (`nota_porcentual`), `tipo_resultado` (`numerica`, `OB`, `NP`, `A`, `NA`), `escala_origen` (`0-20`, `0-100`, `1-10`, `cualitativa_taller`, `observacion`), `estado_aprobacion`, `porcentaje_asistencia`, `version_actual` y `detalle_evaluacion_json` (momentos, instrumentos, ponderaciones, `competencias[]`, `alertas_reglamentarias[]` y `ext`), respaldada por `calificacion_historial`.

---

## 3. Actores, Privacidad y Matriz de Permisos (RBAC)

Por protección de privacidad estudiantil en el sistema destino UNEG, la lectura anónima se restringe a **catálogo y estadísticas agregadas**; toda consulta nominal por `cedula` exige sesión autenticada:

| Capacidad / Operación | Público *(sin login)* | `consulta` *(Autenticado)* | `operador_integracion` *(Autenticado)* | `admin` *(Autenticado)* |
| :--- | :---: | :---: | :---: | :---: |
| Consultar catálogo de unidades curriculares (`FULLTEXT`) y lapsos académicos UNEG | Sí | Sí | Sí | Sí |
| Consultar estadísticas agregadas (`JSON_TABLE` rendimiento y resumen por competencias) | Sí | Sí | Sí | Sí |
| Consultar Kardex individual UNEG por `cedula` (JSON y HTML) e Índice Académico (Art. 34) | No | Sí | Sí | Sí |
| Consultar filtros nominales (`beneficios` `VIRTUAL`, detalle `competencias`, historial de notas) y exportar acta (`JSON`/`XML`/`CSV`) | No | Sí | Sí | Sí |
| Ejecutar sincronización individual o completa ordenada (`ext_admision → ext_bienestar → ext_registro → ext_lms`) e ingesta *push* | No | No | Sí | Sí |
| Inspeccionar lotes, bitácora de errores/advertencias de adaptación (`ingesta_eventos`) y activar simulación en `/mock/config` | No | No | Sí | Sí |
| Importar actas XML externas o UNEG (anti-XXE/adaptación/XSD) y archivar/descargar reportes en `ArchiveStorageInterface` | No | No | Sí | Sí |
| Configurar `sistemas_fuente`, `almacenamientos` (referencias `.env`), usuarios RBAC y leer `auditoria_eventos` | No | No | No | Sí |

---

## 4. Historias de Usuario Clave y Adaptación Pragmática

### Integración, Adaptación y Manejo de Fallos
1. **Sincronización ordenada desde fuentes externas heterogéneas:** Como operador, quiero ejecutar la sincronización completa (`ext_admision → ext_bienestar → ext_registro → ext_lms` JSON y XML) mediante cliente HTTP PHP real para transformar datos externos al modelo UNEG.
2. **Adaptación antes de validación (sin rechazos ciegos):** Como operador, quiero que el adaptador mapee campos conocidos/equivalentes y escalas (`0–20` / `0–100` → `1..10` Art. 27) al DTO UNEG antes de validar el esquema canónico, evitando rechazar payloads válidos solo por usar nombres externos.
3. **Detección pragmática de atributo renombrado o faltante:** Como operador, quiero que si `ext_lms` renombra o altera silenciosamente un campo **obligatorio** (ej. `score_value` → `nota_final_desconocida`), el sistema no inserte `0` ni `NULL` en MySQL, registre el error inmediatamente en consola/bitácora (`ingesta_eventos`) y responda con HTTP `400`/`422` estándar y mensaje descriptivo; si el atributo faltante o desconocido es **opcional**, se registre la advertencia en bitácora y se conserve en `$.ext` o con fallback explícito documentado.
4. **Aislamiento en lotes y `dependencia_faltante`:** Como operador, quiero que en lotes multi-registro los ítems dañados o con `dependencia_faltante` se registren en `ingesta_eventos` sin abortar los registros válidos del mismo lote, y que `ext_bienestar` enriquezca `beneficio_socioeconomico` sin alterar identidad ni estatus CACE.
5. **Rectificación `OB` → definitiva y normativa UNEG:** Como coordinador, quiero que cuando una nota `OB` pase a calificación `1..10`, quede traza inmutable en `calificacion_historial`, y que si un acta viene con evaluación `> 25%` o asistencia `< 75%` quede registrada la advertencia normativa en `detalle_evaluacion_json` sin bloquear actas cerradas.

### Consultas, Privacidad e Interoperabilidad
6. **Portal público agregado vs. Kardex protegido:** Como visitante puedo explorar unidades curriculares y estadísticas agregadas (`JSON_TABLE`), pero al consultar un Kardex por `cedula` el sistema exige login (`consulta`+) y calcula el Índice Académico Art. 34 incluyendo reprobadas.
7. **Intercambio XML/XSD anti-XXE y Archivado Desacoplado:** Como operador/admin puedo importar actas XML externas o UNEG protegidas contra XXE y archivar snapshots/reportes en `local_mount` (`/mnt/acervo-archivos`) o drivers remotos (`s3_compatible`/`remote_http`) con credenciales referenciadas en `.env`.
