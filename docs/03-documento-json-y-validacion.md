# 03 — Reto de Cambio de Atributo, Documento JSON UNEG y Validación (Draft 2020-12)

Este documento desarrolla los **Requisitos Técnicos Comunes A, B, C (parcial) y H (casos de validación)** y detalla la solución técnica al **Reto Obligatorio de Defensa**: detectar cualquier cambio de nombre de un atributo JSON en la API REST para evitar fallos silenciosos en la integración hacia MySQL.

---

## 1. Estrategia Frente al Cambio de Nombre de Atributo (*Schema Evolution & Drift*)

Cuando sistemas universitarios independientes (**CACE Admisión**, **BSEUNEG**, **CACE Control**, **LMS Evaluación**) evolucionan sus contratos JSON —o una API REST cambia inesperadamente el nombre de un atributo— una integración ingenua que use accesos permisivos (`$raw['nota_porcentual'] ?? 0` o `?? null`) **fallará silenciosamente**, guardando `0`, `NULL` o perdiendo datos académicos reales.

Para garantizar **cero fallos silenciosos**, el hub aplica un **pipeline en 3 capas con doble barrera de detección**:

```mermaid
flowchart LR
    API["Payload JSON API REST (CACE / BSEUNEG / LMS)"] -->|"1. Persistencia inmediata"| Stage["Staging Crudo Inmutable (ingesta_eventos.payload_raw_json)"]
    Stage -->|"2. Adaptador versionado o Alias auditado"| Adapter["Normalización de Contrato + SchemaDriftDetector"]
    Adapter -->|"3. Validación Draft 2020-12"| Val{"¿Resultado de doble barrera?"}
    Val -->|"Exacto sin llaves extra"| Ok["Integrado (UPSERT + Source of Truth)"]
    Val -->|"Obligatorios OK + llave desconocida (posible opcional renombrado o aditivo)"| Drift["Tolerant Reader -> $.ext + alerta drift_advertencia"]
    Drift --> Ok
    Val -->|"Falta requerido (renombre breaking) / tipo roto / dependencia faltante"| Quar["Cuarentena por Registro (errores_json + sin tocar tablas académicas)"]
    Quar -->|"Tras aprobar alias o adaptador / sincronizar CACE"| Replay["Replay desde payload_raw_json"]
```

### 1.1 Doble Barrera de Detección de Cambio de Atributo

| Escenario en la API REST | Ejemplo Concreto UNEG | Respuesta de la Doble Barrera | Estado en `ingesta_eventos` |
| :--- | :--- | :--- | :--- |
| **1. Renombre de atributo obligatorio (sin aviso en `v1`)** | `lms_evaluacion` deja de enviar `"nota_porcentual"` y envía `"calificacion_porcentaje": 78.5` | **Barrera 1 (`opis/json-schema` + `SchemaDriftDetector`):** falla `required` en Draft 2020-12; el detector compara llaves esperadas vs. recibidas y registra `missing_required: ["nota_porcentual"]` + `unexpected_keys: ["calificacion_porcentaje"]` con JSON Pointer. **Nunca** inserta `0` ni `NULL`; aísla el registro sin abortar los válidos del lote. | `cuarentena` (`motivo_cuarentena = 'schema_drift_attribute_rename'`) |
| **2. Renombre o adición de atributo opcional** | `"porcentaje_asistencia"` pasa a `"asistencia_pct": 92.5` o aparece campo aditivo `"proctoring_score": 98` | **Barrera 2 (`SchemaDriftDetector` + *Tolerant Reader*):** aunque `required` no falle, ninguna llave fuera de la lista blanca del contrato se descarta en silencio. El valor se conserva en `$.ext` y se emite una alerta explícita de esquema inesperado para revisar si corresponde a un renombre opcional. | `drift_advertencia` *(el dato válido se integra)* |
| **3. Evolución versionada oficial (`v1` → `v2`)** | `lms_evaluacion` migra de `v1` plano (`nota_porcentual`, `actividades[]`) a `v2` anidado (`evaluacion_global.puntaje_porcentaje`, `plan_evaluacion.actividades[]`) | **Adaptador Versionado (`LmsEvaluacionV2Adapter`):** mapea la estructura `v2` al mismo modelo canónico UNEG y normaliza la nota a escala entera `1..10` (Art. 27), manteniendo `v1` operativo durante la transición. | `integrado` *(o `drift_advertencia` si además trae llaves extra)* |
| **4. Dependencia padre aún ausente** | Llega calificación o beneficio `BSEUNEG` para una `cedula` o inscripción aún no cargada desde CACE | El *Source of Truth* impide inventar estudiantes o inscripciones; aísla el registro para *replay* automático luego de sincronizar CACE. | `cuarentena` (`motivo_cuarentena = 'dependencia_faltante'`) |

### 1.2 Flujo de Demostración en Vivo (Reto de Defensa) y *Replay*
1. **Estado base:** `GET /mock/lms-evaluacion/v1/calificaciones` entrega los registros con `"nota_porcentual"` y se integran normalmente.
2. **Inyección de cambio de atributo en vivo:** El operador activa el interruptor de demostración desde la UI (`POST /api/v1/mock/config`) o parámetro `?simular_cambio_atributo=1`. El simulador pasa a emitir `"calificacion_porcentaje"` en lugar de `"nota_porcentual"`.
3. **Detección sin fallo silencioso:** Al sincronizar, `ingesta_lotes` registra `total_cuarentena > 0`, `ingesta_eventos` guarda el `payload_raw_json` intacto con `motivo_cuarentena = 'schema_drift_attribute_rename'`, `calificaciones` en MySQL **permanece intacta** y la UI/API muestra la alerta RFC 9457 detallando el atributo faltante y el candidato detectado.
4. **Recuperación auditada (`Alias` o `v2` + `Replay`):** El operador/admin aprueba el mapeo explícito (`{"calificacion_porcentaje": "nota_porcentual"}`) en `sistemas_fuente.config_json` (registrado obligatoriamente en `auditoria_eventos`) o selecciona la versión de adaptador declarada, y ejecuta `POST /api/v1/ingesta/eventos/{id}/replay` (o *replay* de lote). El evento se reprocesa desde `payload_raw_json`, **vuelve a validarse contra Draft 2020-12 canónico** y se integra en MySQL sin pérdida de información.

---

## 2. Arquitectura Modular de JSON Schema (Draft 2020-12)

```text
schemas/
├── common/
│   ├── ext.schema.json                           # Bloque controlado para llaves aditivas/inesperadas
│   └── evaluacion-item.schema.json               # Actividad normalizada (momento, instrumento, ponderación)
├── sources/
│   ├── cace-admision-v1.schema.json              # Contrato API CACE Admisión (estudiantes)
│   ├── bseuneg-v1.schema.json                    # Contrato API BSEUNEG (beneficios socioeconómicos)
│   ├── cace-control-lapso-v1.schema.json         # Contrato API CACE Control (lapsos)
│   ├── cace-control-asignatura-v1.schema.json    # Contrato API CACE Control (unidades curriculares)
│   ├── cace-control-inscripcion-v1.schema.json   # Contrato API CACE Control (inscripciones)
│   ├── lms-evaluacion-v1.schema.json             # Contrato API LMS Evaluación v1
│   └── lms-evaluacion-v2.schema.json             # Contrato API LMS Evaluación v2 (anidado)
├── canonical/
│   ├── estudiante-perfil.schema.json             # Validación de estudiantes.perfil_json
│   ├── calificacion-detalle.schema.json          # Validación de calificaciones.detalle_evaluacion_json
│   └── reporte-kardex.schema.json                # Validación del Reporte JSON de Kardex UNEG
└── xml/
    └── acta-academica.xsd                        # Esquema XSD 1.0 para actas XML UNEG
```

### Resolución Local en PHP (`opis/json-schema`)
- Todos los `$id` usan el prefijo lógico `https://uneg-academico.local/schemas/` y se resuelven localmente contra `schemas/` mediante `ResourceResolver` (cero peticiones de red).
- Los esquemas de entrada (`sources/*.schema.json`) validan `required` y tipos estrictos mientras permiten a `SchemaDriftDetector` capturar llaves desconocidas para activar *Tolerant Reader* (`ext`) o diagnosticar renombres; los esquemas canónicos (`canonical/*.schema.json`) imponen `additionalProperties: false` con bloque `ext` controlado.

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
    "escala_origen": { "type": "string", "enum": ["1-10", "0-100", "cualitativa_taller", "observacion"] },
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

## 3. Ejemplos JSON Válidos Completos UNEG (Requisito A)

### 3.1 Entradas de las 4 Fuentes Externas

#### `cace-admision-v1` (Autoridad sobre `estudiantes`)
```json
{
  "contract_version": "cace_admision-v1",
  "cedula": "V-28456789",
  "nombres": "María Gabriela",
  "apellidos": "Rondón Salazar",
  "email_institucional": "mg.rondon@uneg.edu.ve",
  "sede": "Puerto Ordaz",
  "proyecto_carrera": "Ingeniería en Informática",
  "nivel_estudio": "pregrado_profesional",
  "tipo_alumno": "regular",
  "cohorte": 2024,
  "estado_academico": "activo",
  "contacto_emergencia": {
    "nombre": "Luis Rondón",
    "parentesco": "Padre",
    "telefono": "+58-414-8523410"
  }
}
```

#### `bseuneg-v1` (Enriquecimiento parcial sobre `perfil_json.beneficio_socioeconomico`)
```json
{
  "contract_version": "bseuneg-v1",
  "cedula": "V-28456789",
  "tipo_beneficio": "beca_excelencia",
  "lapso_vigencia": "2026-I",
  "porcentaje_cobertura": 100,
  "horas_semanales": 0,
  "actividad_social_cumplida": true,
  "resolucion": "CU-O-05-328"
}
```

#### `cace-control-v1` (Inscripción en Unidad Curricular / Lapso)
```json
{
  "contract_version": "cace_control-v1",
  "cedula": "V-28456789",
  "unidad_curricular_codigo": "INF-4214",
  "lapso_codigo": "2026-I",
  "seccion": "01",
  "intento_numero": 1,
  "modalidad_cursado": "presencial",
  "estado_inscripcion": "inscrito",
  "fecha_inscripcion": "2026-03-16"
}
```

#### `lms-evaluacion-v1` vs. `lms-evaluacion-v2` (Evolución de Contrato)
```json
{
  "contract_version": "lms_evaluacion-v1",
  "cedula": "V-28456789",
  "unidad_curricular_codigo": "INF-4214",
  "lapso_codigo": "2026-I",
  "nota_porcentual": 78.5,
  "tipo_resultado": "numerica",
  "porcentaje_asistencia": 92.5,
  "modalidad_evaluacion": "presencial",
  "competencias": ["modelado-json", "sql-avanzado"],
  "actividades": [
    { "momento": "inicial", "instrumento": "auto_evaluacion", "tipo": "taller", "titulo": "Diagnóstico Relacional", "nota_porcentaje": 80, "ponderacion": 0.15 },
    { "momento": "procesos", "instrumento": "hetero_evaluacion", "tipo": "parcial", "titulo": "Parcial SQL/JSON", "nota_porcentaje": 75, "ponderacion": 0.25 },
    { "momento": "procesos", "instrumento": "co_evaluacion", "tipo": "laboratorio", "titulo": "Laboratorio MySQL 8.4", "nota_porcentaje": 82, "ponderacion": 0.25 },
    { "momento": "integrador", "instrumento": "hetero_evaluacion", "tipo": "actividad_integradora", "titulo": "Proyecto Integrador", "nota_porcentaje": 78, "ponderacion": 0.35 }
  ]
}
```

```json
{
  "contract_version": "lms_evaluacion-v2",
  "estudiante": { "cedula": "V-28456789" },
  "unidad_curricular": { "codigo": "INF-4214", "lapso": "2026-I" },
  "evaluacion_global": {
    "puntaje_porcentaje": 78.5,
    "tipo_resultado": "numerica",
    "asistencia_pct": 92.5,
    "modalidad": "presencial"
  },
  "competencias": ["modelado-json", "sql-avanzado"],
  "plan_evaluacion": {
    "actividades": [
      { "fase": "inicial", "tecnica": "auto_evaluacion", "clase": "taller", "nombre": "Diagnóstico Relacional", "porcentaje": 80, "peso": 0.15 },
      { "fase": "procesos", "tecnica": "hetero_evaluacion", "clase": "parcial", "nombre": "Parcial SQL/JSON", "porcentaje": 75, "peso": 0.25 },
      { "fase": "procesos", "tecnica": "co_evaluacion", "clase": "laboratorio", "nombre": "Laboratorio MySQL 8.4", "porcentaje": 82, "peso": 0.25 },
      { "fase": "integrador", "tecnica": "hetero_evaluacion", "clase": "actividad_integradora", "nombre": "Proyecto Integrador", "porcentaje": 78, "peso": 0.35 }
    ]
  },
  "proctoring_score": 99
}
```
*(Nota: `78.5%` convierte según la tabla oficial **Art. 27** (`75–84% → 8` puntos); además, como la actividad integradora tiene `ponderacion = 0.35 > 0.25`, el servicio registra la advertencia reglamentaria Art. 10 en `alertas_reglamentarias[]`, y en `v2` el campo aditivo `proctoring_score` queda en `$.ext` con `drift_advertencia`).*

### 3.2 Modelos Canónicos Persistidos y Reporte Kardex JSON

#### `estudiantes.perfil_json`
```json
{
  "schema_version": "1.0",
  "fuente_version": "cace_admision-v1",
  "beneficio_socioeconomico": {
    "tipo": "beca_excelencia",
    "lapso_vigencia": "2026-I",
    "porcentaje_cobertura": 100,
    "horas_semanales": 0,
    "actividad_social_cumplida": true,
    "fuente": "bseuneg-v1"
  },
  "contacto_emergencia": {
    "nombre": "Luis Rondón",
    "parentesco": "Padre",
    "telefono": "+58-414-8523410"
  },
  "datos_ingreso": {
    "modalidad_ingreso": "curso_introductorio",
    "sede_origen": "Puerto Ordaz"
  },
  "ext": {}
}
```

#### `calificaciones.detalle_evaluacion_json`
```json
{
  "schema_version": "1.0",
  "fuente_version": "lms_evaluacion-v2",
  "escala_origen": "0-100",
  "tipo_resultado": "numerica",
  "nota_original": 78.5,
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
  "generado_en": "2026-12-07T04:00:00Z",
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

## 4. Casos Inválidos y Casos Límite (Requisitos B, H y Reto de Defensa)

### 4.1 Casos Inválidos (`cuarentena` o RFC 9457 `422`)

| ID | Caso Inválido | Motivo de Violación en Draft 2020-12 / Detector | JSON Pointer / Resultado Esperado |
| :--- | :--- | :--- | :--- |
| **INV-01** | `lms_evaluacion-v1` con atributo obligatorio renombrado: falta `nota_porcentual` y aparece `calificacion_porcentaje: 78.5` | Renombre *breaking* de campo requerido (Reto de Defensa) | `/` (`missing_required: ["nota_porcentual"]`, `unexpected_keys: ["calificacion_porcentaje"]`) → **Cuarentena (`schema_drift_attribute_rename`)** |
| **INV-02** | `lms_evaluacion-v2` con `"puntaje_porcentaje": "pendiente"` o `105` | Tipo roto o fuera de rango `0..100` | `/evaluacion_global/puntaje_porcentaje` → **Cuarentena** |
| **INV-03** | `cace_admision-v1` sin propiedad requerida `cedula` o con `cedula: ""` | Identificador natural único ausente | `/cedula`: propiedad requerida faltante / `minLength` |
| **INV-04** | `calificacion-detalle` con `"competencias": []` o propiedad raíz no permitida `"campo_raiz_ilegal": true` | `minItems: 1` o `additionalProperties: false` en modelo canónico | `/competencias` (`minItems`) / `/` (`additionalProperties`) |
| **INV-05** | `bseuneg-v1` o `lms_evaluacion-v1` para `cedula` inexistente en `estudiantes` | Integridad referencial y precedencia *Source of Truth* | **Cuarentena (`dependencia_faltante`)**, apto para *Replay* tras sincronizar CACE |

### 4.2 Casos Límite (*Border Cases*)

| ID | Caso Límite | Comportamiento Esperado |
| :--- | :--- | :--- |
| **LIM-01** | **Conversión Art. 27 en frontera aprobatoria:** `54.99%` vs `55.00%`, y mínimo `0.00%` / máximo `100.00%` | `54.99% → 5` (`reprobado`), `55.00% → 6` (`aprobado`), `0% → 1` (`reprobado`), `100% → 10` (`aprobado`); rechazado en `-0.01` o `100.01`. |
| **LIM-02** | **Atributo opcional renombrado o aditivo** (ej. `asistencia_pct` o `proctoring_score: 99`) | **No se ignora en silencio:** *Tolerant Reader* lo guarda en `$.ext` y marca `estado = 'drift_advertencia'`. |
| **LIM-03** | **Calificaciones especiales UNEG:** `OB`, `NP` y taller `0 UC` con `A` / `NA` | `nota_definitiva = NULL` en MySQL, excluidos del divisor de Créditos del Índice Art. 34; cuando `OB` pasa a nota `1..10`, `calificacion_historial` registra la transición. |
| **LIM-04** | **Advertencia normativa no bloqueante:** actividad con `ponderacion: 0.35` (`> 25%`) o `asistencia: 70%` (`< 75%`) | Se integra el acta sin enviarla a cuarentena, registrando la alerta en `detalle_evaluacion_json.alertas_reglamentarias[]` y `auditoria_eventos`. |
| **LIM-05** | **Unicode y XSS en observaciones/nombres:** `"José Ángel Peña"`, `"<script>alert(1)</script>"` | Preservado en `utf8mb4` en JSON y neutralizado vía `htmlspecialchars` en Kardex HTML PHP. |

---

## 5. Procesamiento Defensivo en PHP (Requisito C)

- **Adaptadores tipados sin warnings:** `CaceAdmisionV1Adapter`, `BseunegV1Adapter`, `CaceControlV1Adapter`, `LmsEvaluacionV1Adapter`, `LmsEvaluacionV2Adapter` y `UnegGradeConverter` usan `?? null` únicamente en campos declarados como opcionales dentro del contrato validado, aplican mapeos explícitos auditados y lanzan `ContractAdaptationException` ante inconsistencias.
- **`SchemaDriftDetector`:** Compara las llaves recibidas contra la lista blanca de contrato de esa fuente/versión después de aplicar alias aprobados; cualquier llave desconocida pasa a `$canonical['ext'][$key]` (límite `maxProperties: 25`) disparando `hasDrift = true` (`drift_advertencia`), y cualquier campo obligatorio ausente activa `cuarentena` con diagnóstico exacto de candidato de renombre.
