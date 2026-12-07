# 01 — Alcance, Dominio UNEG y Fuentes Académicas (Equipo 3)

## 1. Contexto Normativo Institucional (UNEG)

El diseño de este integrador responde a los lineamientos de **Equipo 3 — Integración de Información Académica** bajo el marco reglamentario de la **Universidad Nacional Experimental de Guayana (UNEG)** (`reglamentos.pdf`):

- **Reglamento de Estudios de Pregrado (Res. CU-O-06-290):** Sedes regionales (`Puerto Ordaz`, `Ciudad Bolívar`, `Guasipati`, `El Callao`), Proyectos de Carrera de Nivel Técnico (`TSU`, 6 semestres) y Profesional (`Licenciado` / `Ingeniero`, 9 semestres), lapsos semestrales regulares (`14–16` semanas), carga académica regular (`2–22 UC`, hasta `26 UC` con índice `≥ 7.00`), **Régimen Condicional** (máx. `16 UC` en 2.ª vez y `12 UC` en 3.ª vez) y los **10 estatus académicos oficiales de CACE**: `activo`, `inactivo`, `no_inscrito`, `regimen_condicional`, `retiro_temporal`, `suspension_temporal`, `retiro_definitivo`, `suspension_definitiva`, `egresado` y `expulsado`.
- **Curso Intensivo Vacacional CIVA-UNEG (Res. CU-O-08-327):** Lapsos intensivos de `5` semanas, carga de `2–7 UC` (máx. `2` unidades curriculares), sin pruebas recuperativas y con ponderación máxima de `25%` (`2.5 pts`) por evaluación.
- **Reglamento de Evaluación del Desempeño Estudiantil (Res. CU-O-06-424):**
  - Modelo integral por **competencias** en 3 momentos (`inicial`, `procesos`, `integrador`) con técnicas de `auto_evaluacion`, `co_evaluacion` y `hetero_evaluacion`.
  - Escala oficial definitiva entera de **1 a 10 puntos**, siendo **6 puntos** la calificación mínima aprobatoria (Art. 28).
  - Tabla oficial de conversión porcentual a nota definitiva entera (**Art. 27**): `01–14% → 1`, `15–24% → 2`, `25–34% → 3`, `35–44% → 4`, `45–54% → 5`, `55–64% → 6`, `65–74% → 7`, `75–84% → 8`, `85–94% → 9`, `95–100% → 10` (abandono sin nota acumulada `→ 1`, Art. 30).
  - Calificaciones especiales y cualitativas: **`OB`** (Nota de Observación, Art. 21, requiere `≥ 4` acumulado), **`NP`** (No Presentó, Postgrado Art. 93) y **`A` / `NA`** para Talleres de Desarrollo Humano y Participación Comunitaria (`0 UC`, Art. 31).
  - Reglas de control: tope de **`25%`** por actividad evaluativa (Art. 10), asistencia mínima **`75%`** en Pregrado (`80%` en Postgrado) e **Índice Académico** ponderado a 2 cifras decimales **incluyendo las unidades curriculares reprobadas** (Art. 34).
  - Reconocimientos de grado (Pregrado Art. 79): `Cum Laude` (`9.23–9.48`), `Magna Cum Laude` (`9.49–9.79`) y `Suma Cum Laude` (`9.80–10.00`).
- **Estudios de Postgrado (Res. CU-O-11-569):** Soporte extensible en catálogos/JSON para períodos trimestrales (`12–14` semanas) o modulares (`4–6` semanas), alumnos `regulares`, `libres` y `oyentes`, y umbral de permanencia con índice `≥ 8.00`.
- **Beneficios Socioeconómicos (`BSEUNEG` — Res. CU-O-05-328, Preparadores CU-O-12-622 y Beca-Trabajo S-O-02-066):** `beca_basica`, `beca_residencia`, `beca_excelencia`, `ayudantia_formacion_integral`, `ayudantia_basica_profesional`, `ayudantia_deportiva`, `ayudantia_cultural`, `preparador` y `estudiante_asesor`.

---

## 2. Las 4 Fuentes REST Heterogéneas y Dominios *Source of Truth*

El identificador natural único y transversal del estudiante en MySQL y en todas las APIs es la **Cédula de Identidad (`cedula`)** (eliminando `carnet` del esquema).

| Sistema Fuente | Código | Dominio Autoritativo (*Source of Truth*) | Endpoints Simulados Base | Particularidades de Contrato y Variación (`JSON`) |
| :--- | :--- | :--- | :--- | :--- |
| **CACE — Admisión y Registro** | `cace_admision` | Identidad del estudiante (`estudiantes`: `cedula`, nombres, correo, `sede`, `proyecto_carrera`, `nivel_estudio`, `tipo_alumno`, `estado_academico` CACE) | `GET /mock/cace-admision/v1/estudiantes` | Datos de ingreso, contacto de emergencia, atributos por sede/carrera y bloque extensible `ext` |
| **BSEUNEG — Desarrollo Estudiantil** | `bseuneg` | Subdocumento `estudiantes.perfil_json.beneficio_socioeconomico` (enriquecimiento parcial sin pisar identidad CACE) | `GET /mock/bseuneg/v1/beneficios` | Tipo de beca o ayudantía, porcentaje/monto referencial, lapso de vigencia, cumplimiento de acción social / horas y bloque `ext` |
| **CACE — Control de Estudios** | `cace_control` | Catálogo de unidades curriculares (`asignaturas`), `periodos_academicos` (`semestre_regular`, `civa_intensivo`, `trimestre_postgrado`, `modular_postgrado`) e `inscripciones` | `GET /mock/cace-control/v1/lapsos`, `/unidades-curriculares`, `/inscripciones` | `seccion`, `intento_numero` (Régimen Condicional), `modalidad_cursado` y metadatos de inscripción/retiro |
| **LMS / Evaluaciones Docentes** | `lms_evaluacion` | `calificaciones` y `detalle_evaluacion_json` (escala `1..10`, tabla Art. 27, `OB`/`NP`/`A`/`NA`, asistencia, competencias, momentos y rectificaciones) | `GET /mock/lms-evaluacion/v1/calificaciones`, `GET /mock/lms-evaluacion/v2/calificaciones` | **Versiones `v1` y `v2` + toggle en vivo (`?simular_cambio_atributo=1` y `/mock/config`)** para demostrar el reto obligatorio: detección de atributo JSON renombrado sin fallo silencioso |

### Las 4 Entidades Académicas Integradas
1. **`estudiantes`**: Identidad (`cedula` única, `nombres`, `apellidos`, `email_institucional`, `sede`, `proyecto_carrera`, `nivel_estudio`, `tipo_alumno`, `cohorte`, los 10 `estado_academico` CACE) + `perfil_json` (enriquecido por `bseuneg` en `beneficio_socioeconomico`, más `contacto_emergencia`, `datos_ingreso` y `ext`).
2. **`asignaturas` (Unidades Curriculares)**: Catálogo institucional (`codigo`, `nombre`, `descripcion`, `tipo_unidad`: `regular` / `taller_desarrollo_humano` / `proyecto_investigacion`, `creditos`: `0` para talleres o `1..20`, `area_conocimiento`, `departamento`, `activa`).
3. **`inscripciones`**: Vínculo único `(estudiante_id, asignatura_id, periodo_id)` con `seccion`, `intento_numero`, `modalidad_cursado` (`presencial`, `tutorial`, `distancia`, `extraordinaria`), `estado_inscripcion` (`inscrito`, `retirado`, `aprobado`, `reprobado`, `abandono`, `observacion_ob`) y fuente origen.
4. **`calificaciones`**: Nota definitiva oficial UNEG entera `1..10` (`nota_definitiva`), acumulado porcentual (`nota_porcentual`), `tipo_resultado` (`numerica`, `OB`, `NP`, `A`, `NA`), `escala_origen`, `estado_aprobacion`, `porcentaje_asistencia`, `version_actual` y `detalle_evaluacion_json` (momentos, instrumentos, ponderaciones, `competencias[]`, `alertas_reglamentarias[]` y `ext`), respaldada por `calificacion_historial`.

---

## 3. Actores, Privacidad y Matriz de Permisos (RBAC)

Por protección de privacidad estudiantil, la lectura anónima se restringe a **catálogo y estadísticas agregadas**; toda consulta nominal por `cedula` exige sesión autenticada:

| Capacidad / Operación | Público *(sin login)* | `consulta` *(Autenticado)* | `operador_integracion` *(Autenticado)* | `admin` *(Autenticado)* |
| :--- | :---: | :---: | :---: | :---: |
| Consultar catálogo de unidades curriculares (`FULLTEXT`) y lapsos académicos | Sí | Sí | Sí | Sí |
| Consultar estadísticas agregadas (`JSON_TABLE` rendimiento y resumen por competencias) | Sí | Sí | Sí | Sí |
| Consultar Kardex individual por `cedula` (JSON y HTML) e Índice Académico (Art. 34) | No | Sí | Sí | Sí |
| Consultar filtros nominales (`beneficios` `VIRTUAL`, detalle `competencias`, historial de notas) y exportar acta (`JSON`/`XML`/`CSV`) | No | Sí | Sí | Sí |
| Ejecutar sincronización individual o completa ordenada (`/sincronizar-todo`) e ingesta *push* | No | No | Sí | Sí |
| Inspeccionar lotes, alertas de cambio de atributo (`drift`), cuarentena y ejecutar *replay* | No | No | Sí | Sí |
| Activar toggle de demo del simulador (`/mock/config`) y aprobar alias explícitos auditados de contrato | No | No | Sí | Sí |
| Importar actas XML externas (anti-XXE/XSD) y archivar/descargar reportes en `ArchiveStorageInterface` | No | No | Sí | Sí |
| Configurar `sistemas_fuente`, `almacenamientos` (referencias `.env`), usuarios RBAC y leer `auditoria_eventos` | No | No | No | Sí |

---

## 4. Historias de Usuario Clave y Reto de Defensa

### Integración, Cambio de Atributo (*Reto Obligatorio*) y Reconciliación
1. **Sincronización ordenada multi-endpoint:** Como operador, quiero ejecutar la sincronización completa (`cace_admision → bseuneg → cace_control → lms_evaluacion`) o por fuente individual mediante cliente HTTP PHP real.
2. **Detección de atributo renombrado obligatorio (Reto de Defensa):** Como operador, quiero que si `lms_evaluacion` cambia el nombre de un campo obligatorio (ej. `nota_porcentual` → `calificacion_porcentaje`) sin avisar, `Draft 2020-12` + `SchemaDriftDetector` lo detecten inmediatamente, aíslen el registro en `cuarentena` sin escribir `0` ni `NULL` en MySQL y muestren exactamente qué llave faltó y qué atributo nuevo apareció, sin abortar los registros válidos del mismo lote.
3. **Detección de atributo opcional renombrado o aditivo:** Como operador, quiero que si llega un campo inesperado en un payload con obligatorios válidos (ej. renombre de un opcional o campo aditivo nuevo), el *Tolerant Reader* lo guarde en `$.ext` y genere alerta `drift_advertencia` en lugar de ignorarlo silenciosamente.
4. **Recuperación por alias auditado / adaptador + *Replay*:** Como operador, quiero activar el switch de demostración en el simulador (`/mock/config`), observar la cuarentena y luego registrar un alias explícito auditado (o activar la versión `v2`) y ejecutar *replay* sobre `payload_raw_json` sin perder ni una nota.
5. **Cuarentena por `dependencia_faltante` y enriquecimiento parcial:** Como operador, quiero que si `bseuneg` o `lms_evaluacion` llegan antes que `cace_admision`/`cace_control`, el registro espere en `cuarentena` (`dependencia_faltante`) apto para *replay*, y que `bseuneg` enriquezca `beneficio_socioeconomico` sin poder alterar nombre, sede ni estatus CACE.
6. **Rectificación `OB` → definitiva y normativa UNEG:** Como coordinador, quiero que cuando una nota `OB` pase a calificación `1..10`, quede traza inmutable en `calificacion_historial`, y que si un acta viene con evaluación `> 25%` o asistencia `< 75%` quede registrada la advertencia normativa en `detalle_evaluacion_json` sin bloquear actas cerradas.

### Consultas, Privacidad e Interoperabilidad
7. **Portal público agregado vs. Kardex protegido:** Como visitante puedo explorar unidades curriculares y estadísticas agregadas (`JSON_TABLE`), pero al consultar un Kardex por `cedula` el sistema exige login (`consulta`+) y calcula el Índice Académico Art. 34 incluyendo reprobadas.
8. **Intercambio XML/XSD anti-XXE y Archivado Desacoplado:** Como operador/admin puedo importar actas XML (`@cedula`, escala UNEG) protegidas contra XXE y archivar snapshots/reportes en `local_mount` (`/mnt/acervo-archivos`) o drivers remotos (`s3_compatible`/`remote_http`) con credenciales referenciadas en `.env`.
