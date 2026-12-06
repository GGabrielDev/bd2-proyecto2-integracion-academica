# 03 — Documento JSON y Validación Modular (Draft 2020-12)

Este documento especifica los **Requisitos Técnicos Comunes A, B, C (parcial) y H (casos de validación)**: define el documento JSON canónico, el bloque semiestructurado `metadatos_json`, su arquitectura de esquemas modulares en **JSON Schema Draft 2020-12**, ejemplos válidos para los 5 tipos de recurso, casos inválidos y casos límite.

---

## 1. Dos Vistas del Documento JSON

Para mantener limpio el modelo híbrido sin duplicar relaciones dentro de MySQL, el sistema distingue dos representaciones JSON complementarias:

1. **JSON Persistido (`recursos.metadatos_json` en MySQL)**:
   - Contiene **únicamente** la versión del esquema (`schema_version`), los metadatos técnicos/específicos del `tipo_recurso`, el arreglo `idiomas` (indexado con el Índice Multivaluado de MySQL 8.4) y el objeto `derechos` (cuya `licencia` se indexa vía columna `VIRTUAL`).
   - Se valida directamente contra `schemas/types/{tipo_recurso}.schema.json` antes de ejecutar el `INSERT` o `UPDATE` en PDO.
2. **Documento JSON Canónico Completo (API `/api/v1` e Intercambio)**:
   - Ensambla dinámicamente en PHP las columnas relacionales de `recursos`, la referencia lógica de almacenamiento (`almacenamiento`), las entidades hidratadas (`autores`, `colecciones`, `etiquetas`) y el objeto `metadatos` (`metadatos_json`).
   - Se valida contra el esquema maestro `schemas/resource.schema.json`.

---

## 2. Arquitectura Modular de JSON Schema (Draft 2020-12)

```text
schemas/
├── resource.schema.json          # Esquema canónico completo (API / intercambio)
├── common/
│   └── rights.schema.json        # Objeto reutilizable de derechos y licencias
├── types/
│   ├── libro.schema.json         # Sub-esquema para metadatos_json de tipo libro
│   ├── fotografia.schema.json    # Sub-esquema para metadatos_json de tipo fotografia
│   ├── video.schema.json         # Sub-esquema para metadatos_json de tipo video
│   ├── audio.schema.json         # Sub-esquema para metadatos_json de tipo audio
│   └── documento.schema.json     # Sub-esquema para metadatos_json de tipo documento
└── xml/
    └── resource-dc.xsd           # Esquema XSD 1.0 para intercambio XML
```

### Resolución local en PHP (`opis/json-schema`)
- Todos los `$id` usan un espacio de nombres lógico institucional (`https://acervo.local/schemas/...`), **nunca** se realizan peticiones HTTP externas en tiempo de ejecución.
- Al iniciar `Opis\JsonSchema\Validator`, se registra un *resolver* local (`ResourceResolver::registerPrefix('https://acervo.local/schemas/', __DIR__ . '/../../schemas/')`) para mapear cada `$ref` directamente al sistema de archivos.
- La misma carpeta `schemas/types/*.schema.json` sirve tanto para validar el payload parcial en `POST /api/v1/recursos` como para validar el nodo `$.metadatos` del documento completo mediante `$ref`.

### Esquema Maestro Preliminar (`schemas/resource.schema.json`)

```json
{
  "$schema": "https://json-schema.org/draft/2020-12/schema",
  "$id": "https://acervo.local/schemas/resource.schema.json",
  "title": "Recurso Documental Institucional Canónico",
  "type": "object",
  "additionalProperties": false,
  "required": [
    "uuid_publico",
    "tipo_recurso",
    "titulo",
    "estado",
    "archivo",
    "autores",
    "colecciones",
    "etiquetas",
    "metadatos"
  ],
  "properties": {
    "uuid_publico": { "type": "string", "format": "uuid" },
    "tipo_recurso": {
      "type": "string",
      "enum": ["libro", "fotografia", "video", "audio", "documento"]
    },
    "titulo": { "type": "string", "minLength": 1, "maxLength": 255 },
    "descripcion": { "type": ["string", "null"], "maxLength": 10000 },
    "anio_publicacion": { "type": ["integer", "null"], "minimum": 1000, "maximum": 2100 },
    "estado": { "type": "string", "enum": ["borrador", "publicado", "archivado"] },
    "archivo": {
      "type": "object",
      "additionalProperties": false,
      "required": ["almacenamiento_codigo", "storage_key", "mime_type", "tamano_bytes", "checksum_sha256"],
      "properties": {
        "almacenamiento_codigo": { "type": "string", "pattern": "^[a-z0-9_-]{2,50}$" },
        "storage_key": { "type": "string", "minLength": 3, "maxLength": 512 },
        "mime_type": { "type": "string", "pattern": "^[a-z0-9.+-]+/[a-z0-9.+-]+$" },
        "tamano_bytes": { "type": "integer", "minimum": 1 },
        "checksum_sha256": { "type": "string", "pattern": "^[a-f0-9]{64}$" }
      }
    },
    "autores": {
      "type": "array",
      "items": {
        "type": "object",
        "additionalProperties": false,
        "required": ["slug", "nombre_completo", "rol", "orden"],
        "properties": {
          "slug": { "type": "string", "minLength": 1 },
          "nombre_completo": { "type": "string", "minLength": 1, "maxLength": 180 },
          "rol": { "type": "string", "enum": ["autor", "coautor", "director", "fotografo", "interprete", "editor", "compilador"] },
          "orden": { "type": "integer", "minimum": 1 },
          "orcid": { "type": ["string", "null"], "pattern": "^[0-9]{4}-[0-9]{4}-[0-9]{4}-[0-9]{3}[0-9X]$" }
        }
      }
    },
    "colecciones": {
      "type": "array",
      "items": {
        "type": "object",
        "additionalProperties": false,
        "required": ["slug", "nombre"],
        "properties": {
          "slug": { "type": "string", "minLength": 1 },
          "nombre": { "type": "string", "minLength": 1, "maxLength": 150 }
        }
      }
    },
    "etiquetas": {
      "type": "array",
      "items": {
        "type": "object",
        "additionalProperties": false,
        "required": ["slug", "nombre"],
        "properties": {
          "slug": { "type": "string", "minLength": 1 },
          "nombre": { "type": "string", "minLength": 1, "maxLength": 80 }
        }
      }
    },
    "metadatos": { "type": "object" }
  },
  "allOf": [
    {
      "if": { "properties": { "tipo_recurso": { "const": "libro" } }, "required": ["tipo_recurso"] },
      "then": { "properties": { "metadatos": { "$ref": "https://acervo.local/schemas/types/libro.schema.json" } } }
    },
    {
      "if": { "properties": { "tipo_recurso": { "const": "fotografia" } }, "required": ["tipo_recurso"] },
      "then": { "properties": { "metadatos": { "$ref": "https://acervo.local/schemas/types/fotografia.schema.json" } } }
    },
    {
      "if": { "properties": { "tipo_recurso": { "const": "video" } }, "required": ["tipo_recurso"] },
      "then": { "properties": { "metadatos": { "$ref": "https://acervo.local/schemas/types/video.schema.json" } } }
    },
    {
      "if": { "properties": { "tipo_recurso": { "const": "audio" } }, "required": ["tipo_recurso"] },
      "then": { "properties": { "metadatos": { "$ref": "https://acervo.local/schemas/types/audio.schema.json" } } }
    },
    {
      "if": { "properties": { "tipo_recurso": { "const": "documento" } }, "required": ["tipo_recurso"] },
      "then": { "properties": { "metadatos": { "$ref": "https://acervo.local/schemas/types/documento.schema.json" } } }
    }
  ]
}
```

### Sub-esquema Compartido (`schemas/common/rights.schema.json`) y Ejemplo de Tipo (`schemas/types/libro.schema.json`)

```json
{
  "$schema": "https://json-schema.org/draft/2020-12/schema",
  "$id": "https://acervo.local/schemas/common/rights.schema.json",
  "title": "Derechos y Licenciamiento",
  "type": "object",
  "additionalProperties": false,
  "required": ["licencia", "titular_derechos", "uso_comercial"],
  "properties": {
    "licencia": {
      "type": "string",
      "enum": ["CC-BY-4.0", "CC-BY-NC-4.0", "CC-BY-SA-4.0", "CC0-1.0", "DOMINIO-PUBLICO", "RESERVADOS"]
    },
    "titular_derechos": { "type": "string", "minLength": 1, "maxLength": 180 },
    "uso_comercial": { "type": "boolean" },
    "nota_atribucion": { "type": "string", "maxLength": 400 }
  }
}
```

```json
{
  "$schema": "https://json-schema.org/draft/2020-12/schema",
  "$id": "https://acervo.local/schemas/types/libro.schema.json",
  "title": "Metadatos de Libro",
  "type": "object",
  "additionalProperties": false,
  "required": ["schema_version", "editorial", "numero_paginas", "idiomas", "formato_digital", "derechos"],
  "properties": {
    "schema_version": { "type": "string", "const": "1.0" },
    "isbn": { "type": "string", "pattern": "^(97[89][- ]?)?[0-9]{1,5}[- ]?[0-9]{1,7}[- ]?[0-9]{1,7}[- ]?[0-9X]$" },
    "editorial": { "type": "string", "minLength": 1, "maxLength": 150 },
    "edicion": { "type": "string", "maxLength": 60 },
    "anio_original": { "type": "integer", "minimum": 1450, "maximum": 2100 },
    "numero_paginas": { "type": "integer", "minimum": 1, "maximum": 25000 },
    "formato_digital": { "type": "string", "enum": ["PDF", "EPUB", "PDF/A", "MOBI"] },
    "idiomas": {
      "type": "array",
      "minItems": 1,
      "maxItems": 15,
      "uniqueItems": true,
      "items": { "type": "string", "pattern": "^[a-z]{2}(-[A-Z]{2})?$" }
    },
    "indice_capitulos": {
      "type": "array",
      "maxItems": 200,
      "items": {
        "type": "object",
        "additionalProperties": false,
        "required": ["numero", "titulo", "pagina_inicio"],
        "properties": {
          "numero": { "type": "integer", "minimum": 1 },
          "titulo": { "type": "string", "minLength": 1, "maxLength": 200 },
          "pagina_inicio": { "type": "integer", "minimum": 1 }
        }
      }
    },
    "derechos": { "$ref": "https://acervo.local/schemas/common/rights.schema.json" }
  }
}
```

> Los sub-esquemas `fotografia.schema.json`, `video.schema.json`, `audio.schema.json` y `documento.schema.json` siguen la misma convención (`additionalProperties: false`, `schema_version: "1.0"`, `idiomas`, `derechos` y propiedades específicas de su tipo).

---

## 3. Ejemplos Válidos por Tipo (Requisito A)

### 3.1 Documento JSON Canónico Completo (`libro`)

```json
{
  "uuid_publico": "0193a7b2-5e14-7b22-9c3d-18f40a21bc90",
  "tipo_recurso": "libro",
  "titulo": "Historia de la Cartografía Urbana Centroamericana",
  "descripcion": "Estudio comparativo de planos históricos entre 1780 y 1940.",
  "anio_publicacion": 2024,
  "estado": "publicado",
  "archivo": {
    "almacenamiento_codigo": "disco-acervo-01",
    "storage_key": "libros/2024/0193a7b2-cartografia-urbana.pdf",
    "mime_type": "application/pdf",
    "tamano_bytes": 18452910,
    "checksum_sha256": "3b9c8d2a1f44e77c9b0a12d54f67890abc1234567890abcdef1234567890abcd"
  },
  "autores": [
    {
      "slug": "elena-morales",
      "nombre_completo": "Elena Morales Alvarado",
      "rol": "autor",
      "orden": 1,
      "orcid": "0000-0002-1825-0097"
    }
  ],
  "colecciones": [
    { "slug": "patrimonio-cartografico", "nombre": "Patrimonio Cartográfico" }
  ],
  "etiquetas": [
    { "slug": "cartografia", "nombre": "Cartografía" },
    { "slug": "urbanismo", "nombre": "Urbanismo" }
  ],
  "metadatos": {
    "schema_version": "1.0",
    "isbn": "978-99923-45-12-8",
    "editorial": "Editorial Universitaria Nacional",
    "edicion": "2da edición revisada",
    "anio_original": 2019,
    "numero_paginas": 342,
    "formato_digital": "PDF/A",
    "idiomas": ["es", "en"],
    "indice_capitulos": [
      { "numero": 1, "titulo": "Fuentes coloniales tempranas", "pagina_inicio": 15 },
      { "numero": 2, "titulo": "Trazado republicano", "pagina_inicio": 89 }
    ],
    "derechos": {
      "licencia": "CC-BY-NC-4.0",
      "titular_derechos": "Universidad Nacional — Archivo Central",
      "uso_comercial": false,
      "nota_atribucion": "Citar autoría e identificador institucional."
    }
  }
}
```

### 3.2 `metadatos_json` Válidos para los Otros 4 Tipos

#### `fotografia`
```json
{
  "schema_version": "1.0",
  "dimensiones": { "ancho_px": 6000, "alto_px": 4000 },
  "espacio_color": "sRGB",
  "exif": {
    "camara": "Nikon D850",
    "lente": "AF-S NIKKOR 24-70mm f/2.8E",
    "iso": 200,
    "apertura": "f/5.6",
    "velocidad_obturacion": "1/250",
    "fecha_captura": "2023-05-14T10:22:00-06:00"
  },
  "ubicacion": { "pais": "SV", "ciudad": "San Salvador" },
  "idiomas": ["es"],
  "derechos": {
    "licencia": "CC-BY-4.0",
    "titular_derechos": "Fondo Fotográfico Institucional",
    "uso_comercial": true
  }
}
```

#### `video`
```json
{
  "schema_version": "1.0",
  "duracion_segundos": 2740,
  "resolucion": { "ancho_px": 1920, "alto_px": 1080 },
  "fps": 29.97,
  "codec_video": "H.264",
  "codec_audio": "AAC",
  "idiomas": ["es", "en"],
  "idiomas_subtitulos": ["es", "en", "fr"],
  "capitulos": [
    { "titulo": "Apertura del simposio", "inicio_segundo": 0 },
    { "titulo": "Panel sobre preservación digital", "inicio_segundo": 620 }
  ],
  "derechos": {
    "licencia": "CC-BY-NC-4.0",
    "titular_derechos": "Dirección de Medios Académicos",
    "uso_comercial": false
  }
}
```

#### `audio`
```json
{
  "schema_version": "1.0",
  "duracion_segundos": 1835,
  "bitrate_kbps": 320,
  "frecuencia_hz": 48000,
  "canales": "estereo",
  "codec_audio": "MP3",
  "idiomas": ["es"],
  "transcripcion_disponible": true,
  "pistas": [
    { "numero": 1, "titulo": "Entrevista parte I: Contexto histórico", "inicio_segundo": 0 }
  ],
  "derechos": {
    "licencia": "CC-BY-SA-4.0",
    "titular_derechos": "Archivo Sonoro Oral",
    "uso_comercial": true
  }
}
```

#### `documento`
```json
{
  "schema_version": "1.0",
  "tipo_documental": "acta_institucional",
  "numero_paginas": 28,
  "entidad_emisora": "Consejo Académico Superior",
  "codigo_expediente": "CAS-2025-041",
  "idiomas": ["es"],
  "ocr_aplicado": true,
  "palabras_clave_tecnicas": ["reglamento", "preservacion", "metadatos"],
  "derechos": {
    "licencia": "DOMINIO-PUBLICO",
    "titular_derechos": "Institución Pública",
    "uso_comercial": true
  }
}
```

---

## 4. Casos Inválidos y Casos Límite Esperados (Requisitos B y H)

### 4.1 Casos Inválidos (deben ser rechazados antes de MySQL con RFC 9457 `422 Unprocessable Entity`)

| ID | Caso Inválido | Motivo de Violación en Draft 2020-12 | JSON Pointer / Error Esperado |
| :--- | :--- | :--- | :--- |
| **INV-01** | `libro` sin propiedad `editorial` ni `numero_paginas` | Omite campos requeridos en `libro.schema.json` | `/metadatos`: faltan propiedades requeridas `editorial`, `numero_paginas` |
| **INV-02** | `video` con `"duracion_segundos": "cuarenta"` | Tipo incorrecto (`string` en lugar de `integer >= 1`) | `/metadatos/duracion_segundos`: tipo esperado `integer` |
| **INV-03** | `fotografia` con propiedad desconocida `"isbn": "123"` | `additionalProperties: false` prohíbe campos de otro tipo | `/metadatos/isbn`: propiedad adicional no permitida |
| **INV-04** | `libro` con `"isbn": "ABC-NO-VALIDO"` o `"idiomas": []` | Falla patrón regex de ISBN o `minItems: 1` | `/metadatos/isbn` (pattern) / `/metadatos/idiomas` (`minItems`) |

### 4.2 Casos Límite (Border Cases)

| ID | Caso Límite | Comportamiento Esperado |
| :--- | :--- | :--- |
| **LIM-01** | **Campos opcionales omitidos** (ej. `libro` sin `isbn` ni `indice_capitulos`; `fotografia` sin `exif`) | **Aceptado**: `isbn_virtual` queda como `NULL` en MySQL (permitiendo múltiples `NULL` bajo `UNIQUE`) y el DTO PHP normaliza opcionales con valores seguros sin lanzar *warnings*. |
| **LIM-02** | **Valor `null` explícito vs. ausencia** en campo opcional no anulable (ej. `"edicion": null`) | **Rechazado** en validación estricta si el tipo definido es `"string"`, forzando al cliente a omitir la clave o enviar cadena válida; documentado en normalizador de entrada. |
| **LIM-03** | **Límites numéricos y de arreglo** (`duracion_segundos = 1`, `numero_paginas = 1`, `idiomas` con 1 elemento y con 15 elementos, `titulo` de 255 caracteres Unicode con diacríticos/ñ) | **Aceptado** dentro del límite exacto; **Rechazado** en `duracion_segundos = 0`, `idiomas` con 16 elementos o `titulo` de 256 caracteres. |
| **LIM-04** | **Caracteres especiales y payloads densos** (títulos con acentos, comillas, `<script>` literal en JSON y capítulos cercanos al tope de 200 entradas) | **Aceptado** en almacenamiento JSON preservando UTF-8 (`utf8mb4`); en salida HTML PHP se escapa neutralizando `<script>` sin alterar los datos almacenados. |

---

## 5. Procesamiento Defensivo en PHP y Versionado de Esquemas

- **Manejo de opcionales (Requisito C)**: Las clases DTO (`LibroMetadata`, `FotografiaMetadata`, etc.) leen el arreglo validado mediante accesos tipados (`$data['isbn'] ?? null`, `$data['indice_capitulos'] ?? []`), nunca con acceso directo no verificado (`$data['isbn']`) que generaría *Undefined array key* en PHP 8.4.
- **Evolución (`schema_version`)**: Todos los documentos actuales fijan `"schema_version": "1.0"`. Si en el futuro surge `"2.0"`, `JsonSchemaValidator` seleccionará el directorio `schemas/v2/` según `schema_version` antes de persistir, manteniendo retrocompatibilidad con registros históricos `"1.0"`.
