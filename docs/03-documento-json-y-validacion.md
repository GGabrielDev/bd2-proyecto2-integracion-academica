# 03 — Adaptación, Documento JSON Destino UNEG y Validación (Draft 2020-12)

Este documento desarrolla los **Requisitos Técnicos Comunes A, B, C (parcial) y H (casos de validación)** y detalla la arquitectura pragmática para integrar fuentes externas heterogéneas hacia el **modelo destino UNEG**, evitando tanto los rechazos ciegos iniciales como los fallos silenciosos ante cambios de nombre de atributos JSON.

---

## 1. Validación vs. Adaptación y Estrategia Ante Cambio Silencioso de Atributos

En versiones preliminares existía la contradicción de rechazar ciegamente en la entrada todo payload que no coincidiera con un esquema rígido antes de intentar adaptarlo. Para resolverlo de forma pragmática y segura, el hub invierte la secuencia y aplica el pipeline **Staging → Adaptación primero → Validación canónica UNEG**:

```mermaid
flowchart LR
    API["Payload Externo JSON/XML (ext_admision, ext_bienestar, ext_registro, ext_lms)"] -->|"1. Registro crudo"| Stage["Bitácora/Staging (ingesta_eventos.payload_raw_json + consola)"]
    Stage -->|"2. Capa de Adaptación primero"| Adapter["Mapeo de campos conocidos, sinónimos y escalas (0-20/0-100 -> UNEG)"]
    Adapter -->|"Faltan obligatorios críticos o estructura rota"| Err["Abortar sin insertar en BD: log inmediato + error HTTP 400/422 JSON"]
    Adapter -->|"Campos mapeados -> DTO UNEG"| Val{"3. Validación Canónica UNEG (Draft 2020-12 / XSD)"}
    Val -->|"Exacto"| Ok["Integrado en MySQL (UPSERT + Source of Truth)"]
    Val -->|"Opcionales desconocidos o ausentes no críticos"| Warn["Log inmediato en bitácora + $.ext / fallback explícito documentado"]
    Warn --> Ok
```

### 1.1 Reglas Frente a Renombramiento o Alteración Silenciosa de Llaves JSON

| Escenario en la API Externa | Ejemplo Concreto | Respuesta del Pipeline | Estado en `ingesta_eventos` y HTTP |
| :--- | :--- | :--- | :--- |
| **1. Estructura válida con nombres/escalas externas mapeables** | `ext_lms` envía `student_dni`, `subject_code`, `score_20: 15.7` (escala `0–20`) | El adaptador mapea los nombres conocidos y convierte `15.7 / 20 → 78.5% → 8` (Art. 27 UNEG); luego Draft 2020-12 valida el DTO canónico resultante. | `integrado` |
| **2. Renombre o ausencia de atributo obligatorio crítico** | `ext_lms` renombra silenciosamente `"score_pct"` a `"nota_oculta_xyz"` sin mapeo conocido, o omite `student_dni` | **Cero fallos silenciosos (`?? 0` prohibido en críticos):** el adaptador detecta la ausencia del dato obligatorio no recuperable, **no inserta en MySQL**, registra el detalle exacto en consola/bitácora y `ingesta_eventos`, y responde error HTTP `422`/`400` descriptivo. En lotes mixtos, aísla el registro fallido sin abortar los válidos. | `error_adaptacion` (`motivo_error = 'missing_required_field'`) + HTTP `422` en petición unitaria/fallo total |
| **3. Atributo opcional desconocido, renombrado o aditivo** | `"attendance_pct"` llega como `"asistencia_aprox"` o aparece `"proctoring_score": 99` | Se registra advertencia inmediata en consola/bitácora (`advertencia_adaptacion`), conservando el campo inesperado en `$.ext` o aplicando un fallback explícito y documentado para opcionales no críticos. | `advertencia_adaptacion` *(dato válido integrado sin silenciar)* |
| **4. Dependencia padre aún ausente** | Llega beneficio de `ext_bienestar` o calificación de `ext_lms` para una `cedula` aún no integrada por `ext_admision` | El *Source of Truth* impide crear estudiantes ficticios; registra el evento con `dependencia_faltante` sin alterar las tablas académicas. | `dependencia_faltante` |

### 1.2 Flujo Demostrable con Toggle de Simulación
1. **Estado base:** `GET /mock/ext-lms/v1/grades` entrega registros externos con `"score_pct"` y el adaptador los convierte a notas UNEG `1..10`.
2. **Simulación de cambio silencioso de llave:** Al activar `?simular_cambio_atributo=1` (o `POST /api/v1/mock/config`), el simulador emite `"renamed_grade_pct"` en lugar de `"score_pct"`.
3. **Detección pragmática sin corrupción en BD:** El adaptador identifica que el campo obligatorio mapeable para la calificación no está presente, aborta la escritura en `calificaciones`, escribe en consola y en `ingesta_eventos` qué llave faltó y qué llaves desconocidas llegaron, y devuelve una respuesta JSON HTTP `422` estándar con mensaje descriptivo.

---

## 2. Arquitectura Modular de JSON Schema (Draft 2020-12)

```text
schemas/
├── common/
│   ├── ext.schema.json                           # Bloque controlado para llaves aditivas/opcionales desconocidas
│   └── evaluacion-item.schema.json               # Actividad normalizada UNEG (momento, instrumento, ponderación)
├── canonical/                                    # VALIDACIÓN PRINCIPAL: modelo destino UNEG post-adaptación
│   ├── estudiante-perfil.schema.json             # Validación de estudiantes.perfil_json
│   ├── calificacion-detalle.schema.json          # Validación de calificaciones.detalle_evaluacion_json
│   └── reporte-kardex.schema.json                # Validación del Reporte JSON de Kardex UNEG
├── sources/                                      # CONTRATOS REFERENCIALES/DIAGNÓSTICOS (no bloquean adaptaciones válidas)
│   ├── ext-admision-v1.schema.json
│   ├── ext-bienestar-v1.schema.json
│   ├── ext-registro-v1.schema.json
│   └── ext-lms-v1.schema.json
└── xml/
    └── acta-academica.xsd                        # Esquema XSD 1.0 para actas XML institucionales UNEG
```

### Resolución Local en PHP (`opis/json-schema`)
- Todos los `$id` usan el prefijo lógico `https://uneg-academico.local/schemas/` y se resuelven localmente contra `schemas/` mediante `ResourceResolver` (cero tráfico de red).
- La validación estricta (`additionalProperties: false` con bloque `ext` controlado) se aplica sobre **`schemas/canonical/*.schema.json` una vez ejecutada la capa de adaptación**. `schemas/sources/` actúa únicamente como referencia documental y diagnóstico opcional, evitando rechazar ciegamente payloads externos que el adaptador sí puede transformar al modelo UNEG.

### Esquema Canónico (`schemas/canonical/calificacion-detalle.schema.json`)

```json
{
  "$schema": "https://json-schema.org/draft/2020-12/schema",
  "$id": "https://uneg-academico.local/schemas/canonical/calificacion-detalle.schema.json",
  "title": "Detalle Canónico de Evaluación Académica UNEG",
  "type": "object",
  "additionalProperties": false,
  "required": [
    "schema_version",
    "fuente_version",
    "escala_origen",
    "tipo_resultado",
    "nota_original",
    "modalidad_evaluacion",
    "competencias",
    "evaluaciones"
  ],
  "properties": {
    "schema_version": { "type": "string", "const": "1.0" },
    "fuente_version": { "type": "string", "pattern": "^[a-z_]+-v[0-9]+$" },
    "escala_origen": { "type": "string", "enum": ["0-20", "0-100", "1-10", "cualitativa_taller", "observacion"] },
    "tipo_resultado": { "type": "string", "enum": ["numerica", "OB", "NP", "A", "NA"] },
    "nota_original": { "type": ["number", "string"] },
    "modalidad_evaluacion": { "type": "string", "enum": ["presencial", "tutorial", "distancia", "extraordinaria"] },
    "competencias": {
      "type": "array",
      "minItems": 1,
      "maxItems": 20,
      "uniqueItems": true,
      "items": { "type": "string", "pattern": "^[a-z0-9-]{2,40}$" }
    },
    "evaluaciones": {
      "type": "array",
      "minItems": 1,
      "maxItems": 50,
      "items": {
        "type": "object",
        "additionalProperties": false,
        "required": ["momento", "instrumento", "tipo", "titulo", "nota_porcentaje"],
        "properties": {
          "momento": { "type": "string", "enum": ["inicial", "procesos", "integrador"] },
          "instrumento": { "type": "string", "enum": ["auto_evaluacion", "co_evaluacion", "hetero_evaluacion"] },
          "tipo": { "type": "string", "enum": ["parcial", "laboratorio", "proyecto", "taller", "actividad_integradora", "extraordinaria"] },
          "titulo": { "type": "string", "minLength": 1, "maxLength": 120 },
          "nota_porcentaje": { "type": "number", "minimum": 0, "maximum": 100 },
          "ponderacion": { "type": "number", "minimum": 0, "maximum": 1 }
        }
      }
    },
    "alertas_reglamentarias": {
      "type": "array",
      "maxItems": 20,
      "items": { "type": "string", "maxLength": 200 }
    },
    "observaciones": { "type": "string", "maxLength": 500 },
    "ext": { "$ref": "https://uneg-academico.local/schemas/common/ext.schema.json" }
  }
}
```

---

## 3. Ejemplos JSON Válidos: Entradas Externas vs. Modelo Destino UNEG (Requisito A)

### 3.1 Entradas Simuladas de las 4 Fuentes Externas Heterogéneas

#### `ext_admision-v1` (Mapeado al destino `estudiantes` UNEG)
```json
{
  "source_version": "ext_admision-v1",
  "student_dni": "V-28456789",
  "first_name": "María Gabriela",
  "last_name": "Rondón Salazar",
  "institutional_email": "mg.rondon@uneg.edu.ve",
  "campus_code": "POZ",
  "program_name": "Ingeniería en Informática",
  "study_level": "undergraduate_eng",
  "student_type": "regular",
  "cohort_year": 2024,
  "academic_status": "enrolled_active",
  "emergency_contact": {
    "name": "Luis Rondón",
    "relationship": "Padre",
    "phone": "+58-414-8523410"
  }
}
```

#### `ext_bienestar-v1` (Mapeado a `estudiantes.perfil_json.beneficio_socioeconomico`)
```json
{
  "source_version": "ext_bienestar-v1",
  "citizen_id": "V-28456789",
  "grant_category": "excellence_scholarship",
  "term_code": "2026-I",
  "coverage_pct": 100,
  "weekly_hours": 0,
  "social_service_done": true,
  "external_ref": "EXT-SCH-2026-01"
}
```

#### `ext_registro-v1` (Mapeado a `inscripciones` UNEG)
```json
{
  "source_version": "ext_registro-v1",
  "student_dni": "V-28456789",
  "course_code": "INF-4214",
  "term_code": "2026-I",
  "section_id": "01",
  "attempt": 1,
  "delivery_mode": "in_person",
  "enrollment_state": "active",
  "enrolled_at": "2026-03-16"
}
```

#### `ext_lms-v1` vs. `ext_lms-v2` (Escalas y Estructuras Externas Heterogéneas)
```json
{
  "source_version": "ext_lms-v1",
  "student_dni": "V-28456789",
  "course_code": "INF-4214",
  "term_code": "2026-I",
  "scale": "0-100",
  "score_pct": 78.5,
  "result_kind": "numeric",
  "attendance_pct": 92.5,
  "eval_mode": "in_person",
  "skills": ["modelado-json", "sql-avanzado"],
  "assessments": [
    { "phase": "initial", "technique": "self", "kind": "workshop", "label": "Diagnóstico Relacional", "pct": 80, "weight": 0.15 },
    { "phase": "process", "technique": "teacher", "kind": "midterm", "label": "Parcial SQL/JSON", "pct": 75, "weight": 0.25 },
    { "phase": "process", "technique": "peer", "kind": "lab", "label": "Laboratorio MySQL 8.4", "pct": 82, "weight": 0.25 },
    { "phase": "integrative", "technique": "teacher", "kind": "capstone", "label": "Proyecto Integrador", "pct": 78, "weight": 0.35 }
  ]
}
```

```json
{
  "source_version": "ext_lms-v2",
  "learner": { "dni": "V-28456789" },
  "course": { "code": "INF-4214", "term": "2026-I" },
  "summary": {
    "grade_scale": "0-20",
    "final_score": 15.7,
    "result_kind": "numeric",
    "attendance": 92.5,
    "modality": "in_person"
  },
  "skills": ["modelado-json", "sql-avanzado"],
  "rubric": {
    "items": [
      { "stage": "inicial", "method": "auto_evaluacion", "type": "taller", "title": "Diagnóstico Relacional", "score_pct": 80, "weight": 0.15 },
      { "stage": "procesos", "method": "hetero_evaluacion", "type": "parcial", "title": "Parcial SQL/JSON", "score_pct": 75, "weight": 0.25 },
      { "stage": "procesos", "method": "co_evaluacion", "type": "laboratorio", "title": "Laboratorio MySQL 8.4", "score_pct": 82, "weight": 0.25 },
      { "stage": "integrador", "method": "hetero_evaluacion", "type": "actividad_integradora", "title": "Proyecto Integrador", "score_pct": 78, "weight": 0.35 }
    ]
  },
  "proctoring_score": 99
}
```
*(Nota: En `ext_lms-v2`, `15.7` sobre `0–20` se adapta a `78.5%` y luego a `8` puntos según Art. 27 UNEG; `weight = 0.35 > 0.25` genera alerta reglamentaria Art. 10 no bloqueante, y el atributo aditivo `proctoring_score` se registra en bitácora y queda preservado en `$.ext`).*

### 3.2 Modelos Canónicos Persistidos en Destino UNEG y Reporte Kardex JSON

#### `estudiantes.perfil_json`
```json
{
  "schema_version": "1.0",
  "fuente_version": "ext_admision-v1",
  "beneficio_socioeconomico": {
    "tipo": "beca_excelencia",
    "lapso_vigencia": "2026-I",
    "porcentaje_cobertura": 100,
    "horas_semanales": 0,
    "actividad_social_cumplida": true,
    "fuente": "ext_bienestar-v1"
  },
  "contacto_emergencia": {
    "nombre": "Luis Rondón",
    "parentesco": "Padre",
    "telefono": "+58-414-8523410"
  },
  "datos_ingreso": {
    "modalidad_ingreso": "equivalencia_externa",
    "sede_destino": "Puerto Ordaz"
  },
  "ext": {}
}
```

#### `calificaciones.detalle_evaluacion_json`
```json
{
  "schema_version": "1.0",
  "fuente_version": "ext_lms-v2",
  "escala_origen": "0-20",
  "tipo_resultado": "numerica",
  "nota_original": 15.7,
  "modalidad_evaluacion": "presencial",
  "competencias": ["modelado-json", "sql-avanzado"],
  "evaluaciones": [
    { "momento": "inicial", "instrumento": "auto_evaluacion", "tipo": "taller", "titulo": "Diagnóstico Relacional", "nota_porcentaje": 80, "ponderacion": 0.15 },
    { "momento": "procesos", "instrumento": "hetero_evaluacion", "tipo": "parcial", "titulo": "Parcial SQL/JSON", "nota_porcentaje": 75, "ponderacion": 0.25 },
    { "momento": "procesos", "instrumento": "co_evaluacion", "tipo": "laboratorio", "titulo": "Laboratorio MySQL 8.4", "nota_porcentaje": 82, "ponderacion": 0.25 },
    { "momento": "integrador", "instrumento": "hetero_evaluacion", "tipo": "actividad_integradora", "titulo": "Proyecto Integrador", "nota_porcentaje": 78, "ponderacion": 0.35 }
  ],
  "alertas_reglamentarias": [
    "Art. 10 Res. CU-O-06-424: actividad 'Proyecto Integrador' con ponderación 0.35 excede el tope sugerido de 0.25."
  ],
  "ext": {
    "proctoring_score": 99
  }
}
```

#### Reporte JSON Consolidado de Salida (Kardex Académico UNEG)
```json
{
  "schema_version": "1.0",
  "generado_en": "2026-12-08T12:00:00Z",
  "estudiante": {
    "cedula": "V-28456789",
    "nombre_completo": "María Gabriela Rondón Salazar",
    "sede": "Puerto Ordaz",
    "proyecto_carrera": "Ingeniería en Informática",
    "nivel_estudio": "pregrado_profesional",
    "tipo_alumno": "regular",
    "cohorte": 2024,
    "estado_academico": "activo",
    "beneficio_socioeconomico_tipo": "beca_excelencia"
  },
  "resumen": {
    "unidades_cursadas": 2,
    "unidades_aprobadas": 2,
    "creditos_cursados": 4,
    "creditos_aprobados": 4,
    "indice_academico_art34": 8.0,
    "mencion_proyectada": null
  },
  "historial_academico": [
    {
      "lapso": "2026-I",
      "tipo_lapso": "semestre_regular",
      "asignatura_codigo": "INF-4214",
      "asignatura_nombre": "Bases de Datos II",
      "tipo_unidad": "regular",
      "creditos": 4,
      "seccion": "01",
      "intento_numero": 1,
      "nota_definitiva": 8,
      "nota_porcentual": 78.5,
      "tipo_resultado": "numerica",
      "estado_aprobacion": "aprobado",
      "porcentaje_asistencia": 92.5,
      "version_calificacion": 1,
      "competencias": ["modelado-json", "sql-avanzado"]
    },
    {
      "lapso": "2026-I",
      "tipo_lapso": "semestre_regular",
      "asignatura_codigo": "DHU-0001",
      "asignatura_nombre": "Taller de Ecología y Medio Ambiente",
      "tipo_unidad": "taller_desarrollo_humano",
      "creditos": 0,
      "seccion": "02",
      "intento_numero": 1,
      "nota_definitiva": null,
      "nota_porcentual": null,
      "tipo_resultado": "A",
      "estado_aprobacion": "aprobado",
      "porcentaje_asistencia": 90.0,
      "version_calificacion": 1,
      "competencias": ["conciencia-ambiental"]
    }
  ]
}
```

---

## 4. Casos Inválidos y Casos Límite (Requisitos B y H)

### 4.1 Casos Inválidos (Sin inserción en BD + Bitácora + HTTP `400`/`422`)

| ID | Caso Inválido | Motivo en Adaptación / Draft 2020-12 | Resultado Esperado |
| :--- | :--- | :--- | :--- |
| **INV-01** | `ext_lms-v1` con campo obligatorio renombrado sin mapeo: falta `score_pct` y llega `renamed_grade_pct: 78.5` | Campo obligatorio no recuperable en adaptación | No inserta en `calificaciones`; registra `error_adaptacion` en bitácora/`ingesta_eventos` y responde HTTP `422` JSON estándar (`details`: llave faltante y llaves desconocidas). |
| **INV-02** | `ext_lms-v2` con `"final_score": "pendiente"` o `25` en escala `0-20` | Tipo roto o nota fuera de rango tras normalización | Rechazado por adaptador / validación canónica UNEG; HTTP `422` estándar y registro en bitácora sin tocar `calificaciones`. |
| **INV-03** | `ext_admision-v1` sin `student_dni` (o vacío `""`) | Clave natural única `cedula` ausente | Rechazado con HTTP `422` / `error_adaptacion` sin insertar en `estudiantes`. |
| **INV-04** | `calificacion-detalle` con `"competencias": []` o propiedad raíz ilegal | Violación de `minItems: 1` o `additionalProperties: false` en esquema canónico | Rechazado en validación canónica Draft 2020-12 previa a PDO. |
| **INV-05** | `ext_bienestar-v1` o `ext_lms-v1` para `cedula` inexistente en `estudiantes` | Integridad referencial y *Source of Truth* | Registrado en `ingesta_eventos` (`dependencia_faltante`) sin inventar registros en BD ni abortar otros ítems válidos del lote. |

### 4.2 Casos Límite (*Border Cases*)

| ID | Caso Límite | Comportamiento Esperado |
| :--- | :--- | :--- |
| **LIM-01** | **Conversión externa → Art. 27 en frontera aprobatoria:** `54.99%` (`10.99/20`) vs `55.00%` (`11.00/20`), `0%` y `100%` | `54.99% → 5` (`reprobado`), `55.00% → 6` (`aprobado`), `0% → 1` (`reprobado`), `100% → 10` (`aprobado`); rechazado en `< 0` o `> 100`. |
| **LIM-02** | **Atributo opcional desconocido o ausente** (ej. `proctoring_score: 99` o ausencia de `attendance_pct`) | **No se silencia:** log inmediato en consola/bitácora (`advertencia_adaptacion`), se conserva en `$.ext` o aplica fallback explícito documentado (`null`) e integra el registro válido. |
| **LIM-03** | **Calificaciones especiales UNEG:** `OB`, `NP` y taller `0 UC` con `A` / `NA` | `nota_definitiva = NULL` en MySQL, excluidos del divisor de Créditos del Índice Art. 34; cuando `OB` pasa a nota `1..10`, `calificacion_historial` registra la transición. |
| **LIM-04** | **Advertencia normativa no bloqueante:** actividad con `ponderacion: 0.35` (`> 25%`) o `asistencia: 70%` (`< 75%`) | Se integra el acta sin bloquearla, registrando la alerta en `detalle_evaluacion_json.alertas_reglamentarias[]` y `auditoria_eventos`. |
| **LIM-05** | **Unicode y XSS en observaciones/nombres:** `"José Ángel Peña"`, `"<script>alert(1)</script>"` | Preservado en `utf8mb4` en JSON y neutralizado vía `htmlspecialchars` en Kardex HTML PHP. |

---

## 5. Procesamiento Defensivo en PHP (Requisito C)

- **Adaptadores JSON/XML propios:** `ExtAdmisionAdapter`, `ExtBienestarAdapter`, `ExtRegistroAdapter`, `ExtLmsJsonAdapter`, `ExtLmsXmlAdapter` y `UnegGradeConverter` traducen estructuras y escalas externas hacia DTOs canónicos UNEG antes de la validación Draft 2020-12.
- **Tolerancia controlada sin fallos silenciosos:** Los adaptadores inspeccionan llaves conocidas y sinónimos declarados; los campos **opcionales** no críticos ausentes o desconocidos generan log inmediato (`advertencia_adaptacion`) y pasan a `$.ext` o fallback explícito documentado, mientras que la ausencia de campos **obligatorios** o una estructura severamente rota lanza `AdaptationException` (log en consola/bitácora + registro en `ingesta_eventos` + respuesta HTTP `400`/`422` estándar sin inserción en BD).
