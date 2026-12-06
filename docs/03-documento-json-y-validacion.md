# 03 — Manejo de Cambios Estructurales, Documento JSON y Validación (Draft 2020-12)

Este documento desarrolla los **Requisitos Técnicos Comunes A, B, C (parcial) y H (casos de validación)** y detalla la estrategia para **manejar cambios en la estructura JSON recibida (*Schema Evolution & Drift*)** desde sistemas universitarios heterogéneos.

---

## 1. Manejo de Cambios en la Estructura Recibida (*Schema Evolution & Drift*)

Cuando la institución recibe datos desde sistemas independientes (**Admisión**, **Matrícula**, **LMS**), los contratos JSON cambian con el tiempo (renombres de atributos, cambios de escala de calificación, reorganización de arreglos o campos nuevos opcionales).

Para evitar caídas en cascada o corrupción silenciosa, el hub integrador aplica un **pipeline en 3 capas**:

```mermaid
flowchart LR
    API["Payload JSON externo (Admisión / Matrícula / LMS)"] -->|"1. Persistencia inmediata"| Stage["Staging Crudo Inmutable (ingesta_eventos.payload_raw_json)"]
    Stage -->|"2. Selección por fuente y versión"| Adapter["Adaptadores Versionados (v1, v2 -> Canónico)"]
    Adapter -->|"3. Validación Draft 2020-12"| Val{"¿Cumple contrato?"}
    Val -->|"Sí exacto"| Ok["Integrado (UPSERT + Source of Truth)"]
    Val -->|"Solo campos aditivos nuevos"| Drift["Tolerant Reader -> ext + drift_advertencia"]
    Drift --> Ok
    Val -->|"Cambio breaking (falta clave o tipo roto)"| Quar["Cuarentena por Registro (errores_json + sin abortar lote)"]
    Quar -->|"Tras corregir adaptador"| Replay["Replay desde payload_raw_json"]
```

### 1.1 Taxonomía de Cambios y Reacción del Sistema

| Tipo de Cambio en la API Fuente | Ejemplo Concreto | Estrategia de Respuesta | Estado en `ingesta_eventos` |
| :--- | :--- | :--- | :--- |
| **1. Cambio Aditivo (no *breaking*)** | El LMS agrega `"proctoring_score": 98` o `"insignia_digital": "oro"` sin avisar | **Tolerant Reader**: extrae campos conocidos al modelo canónico y encapsula las llaves desconocidas dentro de `detalle_evaluacion_json.ext` (o `perfil_json.ext`) junto con una alerta de *drift*. | `drift_advertencia` *(el dato académico sí se integra)* |
| **2. Renombre o Reanidamiento Versionado** | LMS pasa de `v1` (`grade_100`, `items[]`) a `v2` (`score.value`, `rubric.components[]`) | **Adaptador Versionado (`LmsV2Adapter`)**: mapea la estructura `v2` hacia el mismo **Modelo Canónico Interno** antes de tocar MySQL; `LmsV1Adapter` sigue operativo durante la transición. | `integrado` |
| **3. Cambio de Escala / Formato** | Escala `0–100` en `lms-v1` vs escala `0–10` en `lms-v2` o literal (`A/B/C`) | El adaptador normaliza `nota_final` a `DECIMAL(5,2)` en rango `0.00–10.00` y conserva `escala_origen` + valor original dentro de `detalle_evaluacion_json`. | `integrado` |
| **4. Cambio *Breaking* en un Registro** | Falta `carnet`, `score.value` llega como `"pendiente"`, o versión desconocida `v3` | **Aislamiento en Cuarentena**: el registro falla la validación Draft 2020-12 y se guarda en cuarentena con JSON Pointer exacto (`errores_json`); **el resto del lote continúa integrándose**. | `cuarentena` *(apto para `replay`)* |

### 1.2 Ejemplo Concreto de Evolución: `LMS v1` vs. `LMS v2`

#### Payload `LMS v1` (estructura plana en escala `0–100`)
```json
{
  "contract_version": "lms-v1",
  "student_id": "2024-0198",
  "course_code": "BD2-401",
  "term": "2026-01",
  "grade_100": 86.5,
  "modality": "presencial",
  "competencies": ["modelado-json", "sql-avanzado"],
  "items": [
    { "type": "parcial", "title": "Parcial 1", "score_100": 85 },
    { "type": "proyecto", "title": "Proyecto Integrador", "score_100": 88 }
  ]
}
```

#### Payload `LMS v2` (anidado en escala `0–10` + campo aditivo nuevo `proctoring_score`)
```json
{
  "contract_version": "lms-v2",
  "learner": { "carnet": "2024-0198" },
  "course": { "code": "BD2-401", "term_code": "2026-01" },
  "score": { "value": 8.65, "scale": "0-10", "status": "aprobado" },
  "delivery_mode": "hibrida",
  "skills": ["modelado-json", "sql-avanzado"],
  "rubric": {
    "components": [
      { "kind": "parcial", "label": "Parcial 1", "points": 8.5, "weight": 0.4 },
      { "kind": "proyecto", "label": "Proyecto Integrador", "points": 8.8, "weight": 0.6 }
    ]
  },
  "proctoring_score": 99
}
```

Ambos payloads se transforman al **mismo JSON canónico** `calificaciones.detalle_evaluacion_json` (y en el caso `v2`, `"proctoring_score": 99` queda preservado bajo `$.ext.proctoring_score` con alerta `drift_advertencia`).

---

## 2. Arquitectura Modular de JSON Schema (Draft 2020-12)

```text
schemas/
├── common/
│   ├── ext.schema.json                    # Objeto controlado para campos aditivos (drift)
│   └── evaluacion-item.schema.json        # Elemento normalizado de evaluación
├── sources/
│   ├── admision-v1.schema.json            # Contrato de entrada API Admisión v1
│   ├── matricula-v1.schema.json           # Contrato de entrada API Matrícula v1
│   ├── lms-v1.schema.json                 # Contrato de entrada API LMS v1
│   └── lms-v2.schema.json                 # Contrato de entrada API LMS v2
├── canonical/
│   ├── estudiante-perfil.schema.json      # Validación de estudiantes.perfil_json
│   ├── calificacion-detalle.schema.json   # Validación de calificaciones.detalle_evaluacion_json
│   └── reporte-kardex.schema.json         # Validación de la respuesta/reporte JSON de Kardex
└── xml/
    └── acta-academica.xsd                 # Esquema XSD 1.0 para intercambio XML de actas
```

### Resolución Local en PHP (`opis/json-schema`)
- Todos los `$id` emplean el prefijo lógico `https://academico.local/schemas/` y se resuelven localmente contra `schemas/` mediante `ResourceResolver` (cero peticiones de red).
- En la frontera de entrada (`sources/*.schema.json`) se permite detectar atributos aditivos desconocidos para activar el *Tolerant Reader* (`ext`), mientras que los modelos internos (`canonical/*.schema.json`) imponen tipos estrictos (`additionalProperties: false`) con un bloque controlado `ext` para conservar trazabilidad.

### Esquema Canónico Preliminar (`schemas/canonical/calificacion-detalle.schema.json`)

```json
{
  "$schema": "https://json-schema.org/draft/2020-12/schema",
  "$id": "https://academico.local/schemas/canonical/calificacion-detalle.schema.json",
  "title": "Detalle Canónico de Evaluación Académica",
  "type": "object",
  "additionalProperties": false,
  "required": [
    "schema_version",
    "fuente_version",
    "escala_origen",
    "nota_original",
    "modalidad_evaluacion",
    "competencias",
    "evaluaciones"
  ],
  "properties": {
    "schema_version": { "type": "string", "const": "1.0" },
    "fuente_version": { "type": "string", "pattern": "^[a-z]+-v[0-9]+$" },
    "escala_origen": { "type": "string", "enum": ["0-10", "0-100", "literal"] },
    "nota_original": { "type": ["number", "string"] },
    "modalidad_evaluacion": { "type": "string", "enum": ["presencial", "virtual", "hibrida"] },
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
        "required": ["tipo", "titulo", "nota_normalizada"],
        "properties": {
          "tipo": { "type": "string", "enum": ["parcial", "laboratorio", "proyecto", "tarea", "examen_final"] },
          "titulo": { "type": "string", "minLength": 1, "maxLength": 120 },
          "nota_normalizada": { "type": "number", "minimum": 0, "maximum": 10 },
          "ponderacion": { "type": "number", "minimum": 0, "maximum": 1 }
        }
      }
    },
    "observaciones": { "type": "string", "maxLength": 500 },
    "ext": {
      "type": "object",
      "maxProperties": 25,
      "additionalProperties": { "type": ["string", "number", "boolean", "null"] }
    }
  }
}
```

---

## 3. Ejemplos JSON Válidos Completos (Requisito A)

### 3.1 `estudiantes.perfil_json` (Normalizado desde `admision-v1`)
```json
{
  "schema_version": "1.0",
  "fuente_version": "admision-v1",
  "beca": {
    "tipo": "excelencia",
    "porcentaje": 75,
    "patrocinador": "Fondo Institucional de Becas"
  },
  "contacto_emergencia": {
    "nombre": "Carlos Mendoza",
    "parentesco": "Padre",
    "telefono": "+503-7123-4567"
  },
  "atributos_facultad": {
    "campus": "Central",
    "modalidad_ingreso": "examen_admision"
  },
  "ext": {}
}
```

### 3.2 `calificaciones.detalle_evaluacion_json` (Normalizado desde `lms-v2` con *drift* aditivo)
```json
{
  "schema_version": "1.0",
  "fuente_version": "lms-v2",
  "escala_origen": "0-10",
  "nota_original": 8.65,
  "modalidad_evaluacion": "hibrida",
  "competencias": ["modelado-json", "sql-avanzado"],
  "evaluaciones": [
    { "tipo": "parcial", "titulo": "Parcial 1", "nota_normalizada": 8.5, "ponderacion": 0.4 },
    { "tipo": "proyecto", "titulo": "Proyecto Integrador", "nota_normalizada": 8.8, "ponderacion": 0.6 }
  ],
  "ext": {
    "proctoring_score": 99
  }
}
```

### 3.3 Reporte JSON Consolidado de Salida (Kardex Académico)
```json
{
  "schema_version": "1.0",
  "generado_en": "2026-12-06T19:00:00Z",
  "estudiante": {
    "carnet": "2024-0198",
    "nombre_completo": "Ana Sofía Mendoza",
    "carrera": "Ingeniería en Ciencias de la Computación",
    "cohorte": 2024,
    "beca_tipo": "excelencia"
  },
  "resumen": {
    "asignaturas_cursadas": 1,
    "asignaturas_aprobadas": 1,
    "creditos_aprobados": 4,
    "promedio_ponderado": 8.65
  },
  "historial_academico": [
    {
      "periodo": "2026-01",
      "asignatura_codigo": "BD2-401",
      "asignatura_nombre": "Bases de Datos II",
      "creditos": 4,
      "nota_final": 8.65,
      "estado_aprobacion": "aprobado",
      "version_calificacion": 1,
      "competencias": ["modelado-json", "sql-avanzado"]
    }
  ]
}
```

---

## 4. Casos Inválidos y Casos Límite (Requisitos B y H)

### 4.1 Casos Inválidos (aislados en cuarentena o rechazados con RFC 9457 `422`)

| ID | Caso Inválido | Motivo de Violación en Draft 2020-12 | JSON Pointer / Resultado Esperado |
| :--- | :--- | :--- | :--- |
| **INV-01** | `lms-v2` con `"score": { "value": "pendiente", "scale": "0-10" }` | Tipo `string` en lugar de `number` en nota | `/score/value`: esperado `number`, recibido `string` → **Cuarentena** |
| **INV-02** | `calificacion-detalle` con `"nota_normalizada": 12.5` o `-1` | Excede rango permitido `0..10` | `/evaluaciones/0/nota_normalizada`: máximo `10` |
| **INV-03** | `admision-v1` sin propiedad requerida `carnet` o con `carnet: ""` | Identificador natural obligatorio ausente | `/carnet`: propiedad requerida faltante / `minLength` |
| **INV-04** | `calificacion-detalle` con `"competencias": []` o propiedad raíz no permitida `"campo_raiz_ilegal": true` | `minItems: 1` o `additionalProperties: false` en modelo canónico | `/competencias` (`minItems`) / `/` (`additionalProperties`) |

### 4.2 Casos Límite (*Border Cases*)

| ID | Caso Límite | Comportamiento Esperado |
| :--- | :--- | :--- |
| **LIM-01** | **Campos opcionales omitidos** (estudiante sin `beca` ni `contacto_emergencia`; calificación sin `observaciones`) | **Aceptado**: `beca_tipo_virtual` queda como `NULL` en MySQL y los DTOs PHP resuelven opcionales con `?? null` / `[]` sin warnings. |
| **LIM-02** | **Cambio aditivo desconocido** en fuente externa (`"proctoring_score": 99`) | **Aceptado con alerta (*Tolerant Reader*)**: no rompe el lote, guarda la clave en `$.ext` y marca `ingesta_eventos.estado = 'drift_advertencia'`. |
| **LIM-03** | **Límites de escala y redondeo** (`grade_100 = 0` → `0.00`, `grade_100 = 100` → `10.00`, `competencias` con `1` o `20` ítems) | **Aceptado** dentro de los límites exactos; **Rechazado** en `100.01`, `-0.01` o `21` competencias. |
| **LIM-04** | **Caracteres Unicode y payload XSS** en nombres/observaciones (`"María José Peña"`, `"<script>alert(1)</script>"`) | **Aceptado** en almacenamiento JSON preservando `utf8mb4`; neutralizado vía `htmlspecialchars` al renderizar actas/kardex HTML en PHP. |

---

## 5. Procesamiento Defensivo en PHP (Requisito C)

- **Adaptadores tipados sin warnings**: Todos los adaptadores (`AdmisionV1Adapter`, `MatriculaV1Adapter`, `LmsV1Adapter`, `LmsV2Adapter`) acceden a campos opcionales con null coalescing (`$raw['observaciones'] ?? null`), validan conversiones de escala explícitamente y lanzan excepciones de dominio tipadas (`ContractAdaptationException`) capturadas por el manejador de cuarentena.
- **Separación de llaves conocidas vs. `ext`**: El adaptador compara las llaves de entrada contra su lista blanca de contrato; cualquier llave escalar aditiva adicional se mueve automáticamente a `$canonical['ext'][$key]` (respetando el límite `maxProperties: 25` del esquema) y dispara la bandera `hasDrift = true`.
