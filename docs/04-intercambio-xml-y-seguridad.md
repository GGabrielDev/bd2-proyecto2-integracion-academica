# 04 — Intercambio JSON ↔ XML (XSD), Política de Errores y Seguridad

Este documento desarrolla los **Requisitos Técnicos Comunes B (XML), F (Transformación/Intercambio) y G (Seguridad y Manejo de Errores)** considerando a la **UNEG** como sistema destino (capaz de recibir XML externo heterogéneo y emitir/importar el **Acta Académica XML UNEG**) bajo una política uniforme y pragmática de errores.

---

## 1. Transformación e Intercambio Bidireccional (Requisito F)

Además de los reportes académicos nativos en **JSON**, el sistema implementa conversión propia en PHP entre el **Acta Académica en JSON Canónico UNEG** y el formato estándar **XML Institucional de Acta Académica** validado contra **XSD 1.0**.

### 1.1 Tabla de Mapeo Bidireccional JSON ↔ XML

| Ruta JSON Canónico | Elemento / Atributo XML | Notas de Transformación |
| :--- | :--- | :--- |
| `$.lapso` | `/actaAcademica/@lapso` | Código de lapso (`2026-I`, `CIVA-2026`, `2026-T1`) |
| `$.sede` | `/actaAcademica/@sede` | `Puerto Ordaz`, `Ciudad Bolívar`, `Guasipati`, `El Callao` |
| `$.asignatura.codigo` | `/actaAcademica/unidadCurricular/@codigo` | Código único de unidad curricular |
| `$.asignatura.nombre` | `/actaAcademica/unidadCurricular/nombre` | Texto escapado vía `DOMDocument::createTextNode` |
| `$.asignatura.creditos` | `/actaAcademica/unidadCurricular/creditos` | Entero `0..20` (`0` para talleres Desarrollo Humano) |
| `$.registros[].cedula` | `.../calificacion/@cedula` | Clave natural única del estudiante |
| `$.registros[].tipo_resultado` | `.../calificacion/tipoResultado` | `numerica`, `OB`, `NP`, `A`, `NA` |
| `$.registros[].nota_definitiva` | `.../calificacion/notaDefinitiva` | Opcional: entero `1..10` (presente cuando `tipoResultado = numerica`) |
| `$.registros[].nota_porcentual` | `.../calificacion/notaPorcentual` | Opcional: decimal `0.00–100.00` |
| `$.registros[].porcentaje_asistencia` | `.../calificacion/porcentajeAsistencia` | Opcional: decimal `0.00–100.00` |
| `$.registros[].estado_aprobacion` | `.../calificacion/estadoAprobacion` | `aprobado`, `reprobado`, `observacion_ob`, `no_presento`, `en_curso` |
| `$.registros[].detalle.modalidad_evaluacion` | `.../calificacion/modalidad` | `presencial`, `tutorial`, `distancia`, `extraordinaria` |
| `$.registros[].detalle.competencias[]` | `.../calificacion/competencias/competencia` | Repetible (`1..20`) |
| `$.registros[].detalle.evaluaciones[]` | `.../calificacion/evaluaciones/evaluacion` | Atributos `@momento`, `@instrumento`, `@tipo`, `@ponderacion`, título y `notaPorcentaje` |

### 1.2 Ejemplo de XML Externo Heterogéneo vs. XML Institucional UNEG

#### Entrada XML Externa Simulada (`GET /mock/ext-lms/v2/actas.xml`)
La fuente externa `ext_lms` emite etiquetas y escalas propias (`0–20`) que `ExtLmsXmlAdapter` adapta al modelo canónico UNEG tras pasar el filtro anti-XXE:

```xml
<?xml version="1.0" encoding="UTF-8"?>
<externalAcademicReport term="2026-I" scale="0-20">
  <course code="INF-4214" name="Bases de Datos II" />
  <records>
    <studentRecord dni="V-28456789" modality="in_person" attendance="92.5">
      <score kind="numeric">15.70</score>
      <skills>
        <skill>modelado-json</skill>
        <skill>sql-avanzado</skill>
      </skills>
      <items>
        <item stage="initial" method="self" type="workshop" weight="0.15" pct="80.00">Diagnóstico Relacional</item>
        <item stage="process" method="teacher" type="midterm" weight="0.25" pct="75.00">Parcial SQL/JSON</item>
      </items>
    </studentRecord>
  </records>
</externalAcademicReport>
```

#### XML Institucional Destino (`Acta Académica UNEG`, validado con `schemas/xml/acta-academica.xsd`)

```xml
<?xml version="1.0" encoding="UTF-8"?>
<actaAcademica xmlns="https://uneg-academico.local/ns/acta/1.0"
               lapso="2026-I"
               sede="Puerto Ordaz"
               fuenteOrigen="ext_lms-v2"
               schemaVersion="1.0">
  <unidadCurricular codigo="INF-4214" tipo="regular">
    <nombre>Bases de Datos II</nombre>
    <creditos>4</creditos>
    <departamento>Ciencia y Tecnología</departamento>
  </unidadCurricular>
  <calificaciones>
    <calificacion cedula="V-28456789">
      <tipoResultado>numerica</tipoResultado>
      <notaDefinitiva>8</notaDefinitiva>
      <notaPorcentual>78.50</notaPorcentual>
      <porcentajeAsistencia>92.50</porcentajeAsistencia>
      <estadoAprobacion>aprobado</estadoAprobacion>
      <modalidad>presencial</modalidad>
      <competencias>
        <competencia>modelado-json</competencia>
        <competencia>sql-avanzado</competencia>
      </competencias>
      <evaluaciones>
        <evaluacion momento="inicial" instrumento="auto_evaluacion" tipo="taller" ponderacion="0.15">
          <titulo>Diagnóstico Relacional</titulo>
          <notaPorcentaje>80.00</notaPorcentaje>
        </evaluacion>
        <evaluacion momento="procesos" instrumento="hetero_evaluacion" tipo="parcial" ponderacion="0.25">
          <titulo>Parcial SQL/JSON</titulo>
          <notaPorcentaje>75.00</notaPorcentaje>
        </evaluacion>
      </evaluaciones>
    </calificacion>
  </calificaciones>
</actaAcademica>
```

### 1.3 Validación XSD 1.0 y Casos Inválidos XML
- `schemas/xml/acta-academica.xsd` valida estructura, rango entero `1..10` en `<notaDefinitiva>`, porcentaje `0.00–100.00` en `<notaPorcentual>`, enumeraciones UNEG (`tipoResultado`, `estadoAprobacion`, `momento`, `instrumento`) y cardinalidad de `<competencia>` y `<evaluacion>`.
- **Flujo de importación (`POST /api/v1/import/acta-xml`):**
  1. Inspección anti-XXE sobre el XML crudo (`<!DOCTYPE`, `<!ENTITY`, tamaño `≤ 2 MiB`).
  2. Parseo con `DOMDocument` endurecido (`LIBXML_NONET | LIBXML_COMPACT`).
  3. Detección de formato: si es XML institucional UNEG (`actaAcademica`), valida contra `schemas/xml/acta-academica.xsd` (`schemaValidate`); si es XML externo heterogéneo (`externalAcademicReport`), pasa primero por `ExtLmsXmlAdapter`.
  4. Conversión propia en PHP al DTO canónico (`UnegGradeConverter`, Art. 27 UNEG).
  5. Validación del DTO resultante contra **JSON Schema Draft 2020-12** (`schemas/canonical/`) antes de la persistencia PDO (registro en `ingesta_eventos` si falta estudiante/inscripción, y `calificacion_historial` si rectifica una nota o cierra una `OB`).
- **Casos XML inválidos previstos:**
  - `<notaDefinitiva>14</notaDefinitiva>`, `<notaDefinitiva>0</notaDefinitiva>` o `<notaDefinitiva>abc</notaDefinitiva>` (rechazados por XSD `1..10`).
  - Falta atributo obligatorio `@cedula` en `<calificacion>` (rechazado por XSD).
  - Presencia de `<!DOCTYPE ...>` o `<!ENTITY ...>` (bloqueado antes del parser XML).

### 1.4 Exportaciones Complementarias y Archivado
- **Reporte JSON Consolidado (`application/json`):** Kardex por `cedula` con Índice Art. 34, estadísticas agregadas con `JSON_TABLE` y reporte operativo de ingesta/adaptación.
- **CSV (`text/csv; charset=UTF-8`):** Exportación tabular de actas o bitácora de eventos de ingesta, neutralizando inyección de fórmulas (`=`, `+`, `-`, `@`, tabulador y retorno de carro prefijados con `'`).
- **Kardex HTML imprimible (`text/html; charset=UTF-8`):** Generado en PHP con escapado estricto y archivable en `ArchiveStorageInterface`.

---

## 2. Guardrails de Seguridad, Privacidad y Manejo de Errores (Requisito G)

### 2.1 Persistencia SQL Segura con PDO Nativo
- Configuración obligatoria del `PDO` compartido:
  - `PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION`
  - `PDO::ATTR_EMULATE_PREPARES => false` (*prepared statements* nativos en MySQL 8.4)
  - `PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC`
  - `PDO::MYSQL_ATTR_MULTI_STATEMENTS => false` (bloquea sentencias SQL apiladas)
- Prohibido concatenar entrada del usuario en SQL; ordenamiento dinámico y filtros opcionales se resuelven únicamente mediante listas blancas explícitas en PHP.

### 2.2 Validación Canónica Previa a Persistencia
Ninguna operación de escritura en tablas académicas ejecuta PDO sin superar:
1. Límite de tamaño de payload HTTP (`Content-Length`).
2. Deserialización segura (`json_decode(..., flags: JSON_THROW_ON_ERROR)` o `DOMDocument` endurecido).
3. Capa de adaptación hacia el DTO UNEG + validación **Draft 2020-12** (`schemas/canonical/`) o **XSD**.
4. En ingesta multi-registro, un evento inválido o con `dependencia_faltante` se registra en `ingesta_eventos` sin ejecutar `INSERT`/`UPDATE` sobre tablas académicas.

### 2.3 Protección XML Externa (Anti-XXE, SSRF y Billion Laughs)
1. **Límite de tamaño:** rechazar XML mayores a `2 MiB` con `413 Content Too Large`.
2. **Pre-filtro textual estricto:** rechazar de inmediato con `400 Bad Request` si el payload coincide (case-insensitive) con `<!DOCTYPE` o `<!ENTITY`.
3. **Flags seguras de `libxml`:**
   - Activar `libxml_use_internal_errors(true)` y limpiar errores (`libxml_clear_errors()`).
   - Parsear únicamente con `$dom->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT)`.
   - Fijar `$dom->resolveExternals = false` y `$dom->substituteEntities = false`.
   - **Prohibición absoluta** de `LIBXML_NOENT` y `LIBXML_DTDLOAD`.
4. **Límite de profundidad:** rechazar árboles XML con profundidad superior a `25` niveles.

### 2.4 Escapado de Salida HTML (XSS Defense in Depth)
- En el frontend React + TypeScript está **prohibido** usar `dangerouslySetInnerHTML`.
- Toda vista HTML generada en PHP (ej. `/api/v1/academico/estudiantes/{cedula}/kardex.html`) debe escapar cada valor dinámico con `htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')` y enviar `Content-Type: text/html; charset=UTF-8`, `X-Content-Type-Options: nosniff` y `Content-Security-Policy: default-src 'none'; style-src 'self'`.

### 2.5 Seguridad en `ArchiveStorageInterface` y Credenciales en `.env`
- Al archivar snapshots o reportes: validar MIME real con `finfo_open(FILEINFO_MIME_TYPE)`, calcular `checksum_sha256`, generar claves opacas fuera de `public/` y servir descargas con `X-Content-Type-Options: nosniff` y `Content-Disposition: attachment`.
- **Cero secretos en MySQL:** `almacenamientos.config_json` y `sistemas_fuente.config_json` jamás almacenan contraseñas, llaves S3 ni tokens Bearer reales; únicamente almacenan nombres de variables de entorno (ej. `"secret_env": "ARCHIVE_S3_SECRET_KEY"`) resueltos en runtime desde `.env`.

### 2.6 Autenticación, RBAC y Privacidad de Consultas
- Contraseñas almacenadas con `password_hash($plain, PASSWORD_ARGON2ID)`.
- Sesiones/tokens emitidos en cookie `HttpOnly; Secure; SameSite=Lax` + middleware RBAC Slim (`consulta`, `operador_integracion`, `admin`) + límite de intentos fallidos en `/api/v1/auth/login`.
- **Privacidad por defecto:** únicamente el catálogo de unidades curriculares/lapsos y las estadísticas agregadas (`JSON_TABLE`, resumen por competencias) son públicas sin login; consultar un Kardex individual por `cedula`, historial de notas, beneficios nominales o exportar actas nominales exige sesión autenticada (`consulta`+).

### 2.7 Política Pragmática y Uniforme de Errores (Log + HTTP/JSON Estándar)
Para evitar arquitecturas complejas de manejo de errores, todo fallo de adaptación, validación, autenticación o infraestructura sigue una **política uniforme**:
1. **Registro inmediato en consola/bitácora:** Se escribe una entrada clara y estructurada en `stderr`/archivo de log (y en `ingesta_eventos` si proviene de sincronización/ingesta), indicando fuente, clave natural (si existe) y motivo exacto del fallo.
2. **Respuesta HTTP/JSON estándar (`Content-Type: application/json`):** Código de estado adecuado (`400 Bad Request` para sintaxis/XXE/JSON malformado, `422 Unprocessable Entity` para fallos de adaptación o campos obligatorios faltantes, `401`/`403` para auth/RBAC, `404` para recurso inexistente, `500` para fallos internos sin exponer trazas ni SQL crudo):

```json
{
  "error": true,
  "status": 422,
  "message": "Error al adaptar el payload de ext_lms-v1: falta el atributo obligatorio mapeable para la calificación ('score_pct').",
  "details": {
    "source": "ext_lms-v1",
    "missing_fields": ["score_pct"],
    "unexpected_keys": ["renamed_grade_pct"]
  }
}
```

- En `APP_ENV=production`, los errores `500` se registran con `correlation_id` en logs internos y jamás exponen *stack traces*, credenciales ni errores crudos de MySQL.
