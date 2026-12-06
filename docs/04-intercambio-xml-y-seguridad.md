# 04 — Intercambio JSON ↔ XML (XSD) y Guardrails de Seguridad

Este documento desarrolla los **Requisitos Técnicos Comunes B (XML), F (Transformación/Intercambio) y G (Seguridad y Manejo de Errores)**.

---

## 1. Transformación e Intercambio Bidireccional (Requisito F)

Además de los reportes académicos nativos en **JSON**, el sistema implementa conversión propia en PHP entre el **Expediente / Acta Académica en JSON Canónico** y un formato estándar **XML Institucional de Acta Académica** validado contra **XSD 1.0**.

### 1.1 Tabla de Mapeo Bidireccional JSON ↔ XML

| Ruta JSON Canónico | Elemento / Atributo XML | Notas de Transformación |
| :--- | :--- | :--- |
| `$.periodo` | `/actaAcademica/@periodo` | Código del período (`2026-01`) |
| `$.asignatura.codigo` | `/actaAcademica/asignatura/@codigo` | Código único de asignatura |
| `$.asignatura.nombre` | `/actaAcademica/asignatura/nombre` | Texto escapado vía `DOMDocument::createTextNode` |
| `$.asignatura.creditos` | `/actaAcademica/asignatura/creditos` | Entero `1..20` |
| `$.registros[].carnet` | `.../calificacion/@carnet` | Clave natural del estudiante |
| `$.registros[].nota_final` | `.../calificacion/notaFinal` | `DECIMAL(5,2)` en escala `0.00–10.00` |
| `$.registros[].escala_origen` | `.../calificacion/escalaOrigen` | Enumeración `0-10`, `0-100`, `literal` |
| `$.registros[].estado_aprobacion` | `.../calificacion/estadoAprobacion` | `aprobado`, `reprobado`, `en_curso` |
| `$.registros[].detalle.modalidad_evaluacion` | `.../calificacion/modalidad` | `presencial`, `virtual`, `hibrida` |
| `$.registros[].detalle.competencias[]` | `.../calificacion/competencias/competencia` | Repetible (`1..20`) |
| `$.registros[].detalle.evaluaciones[]` | `.../calificacion/evaluaciones/evaluacion` | Atributo `@tipo`, título y `notaNormalizada` |

### 1.2 Ejemplo de XML Institucional Válido (`Acta Académica`)

```xml
<?xml version="1.0" encoding="UTF-8"?>
<actaAcademica xmlns="https://academico.local/ns/acta/1.0"
               periodo="2026-01"
               fuenteOrigen="lms-v2"
               schemaVersion="1.0">
  <asignatura codigo="BD2-401">
    <nombre>Bases de Datos II</nombre>
    <creditos>4</creditos>
    <departamento>Ciencias de la Computación</departamento>
  </asignatura>
  <calificaciones>
    <calificacion carnet="2024-0198">
      <notaFinal>8.65</notaFinal>
      <escalaOrigen>0-10</escalaOrigen>
      <estadoAprobacion>aprobado</estadoAprobacion>
      <modalidad>hibrida</modalidad>
      <competencias>
        <competencia>modelado-json</competencia>
        <competencia>sql-avanzado</competencia>
      </competencias>
      <evaluaciones>
        <evaluacion tipo="parcial" ponderacion="0.4">
          <titulo>Parcial 1</titulo>
          <notaNormalizada>8.50</notaNormalizada>
        </evaluacion>
        <evaluacion tipo="proyecto" ponderacion="0.6">
          <titulo>Proyecto Integrador</titulo>
          <notaNormalizada>8.80</notaNormalizada>
        </evaluacion>
      </evaluaciones>
    </calificacion>
  </calificaciones>
</actaAcademica>
```

### 1.3 Validación XSD 1.0 y Casos Inválidos XML
- El contrato `schemas/xml/acta-academica.xsd` valida estructura, rango decimal `0.00–10.00` en `<notaFinal>`, enumeraciones de `<estadoAprobacion>`/`<modalidad>` y cardinalidad mínima de `<competencia>` y `<evaluacion>`.
- **Flujo de importación de actas XML (`POST /api/v1/import/acta-xml`)**:
  1. Inspección anti-XXE sobre el texto XML crudo.
  2. Parseo con `DOMDocument` endurecido.
  3. Validación contra `schemas/xml/acta-academica.xsd` (`schemaValidate`).
  4. Conversión propia en PHP al DTO canónico.
  5. Revalidación contra **JSON Schema Draft 2020-12** y paso por el pipeline de staging/reconciliación PDO (con registro en `calificacion_historial` si rectifica nota).
- **Casos XML inválidos previstos**:
  - `<notaFinal>14.00</notaFinal>` o `<notaFinal>abc</notaFinal>` (rechazado por XSD `maxInclusive=10.00` / `xs:decimal`).
  - Falta atributo obligatorio `@carnet` en `<calificacion>` (rechazado por XSD).
  - Presencia de `<!DOCTYPE ...>` o `<!ENTITY ...>` (bloqueado antes del parser XML).

### 1.4 Exportaciones Complementarias y Archivado
- **Reporte JSON Consolidado (`application/json`)**: kardex por estudiante, rendimiento por asignatura y resumen de *schema drift*.
- **CSV (`text/csv; charset=UTF-8`)**: exportación tabular de calificaciones o eventos en cuarentena, neutralizando inyección de fórmulas (`=`, `+`, `-`, `@` prefijados con `'`).
- **Kardex / Acta HTML imprimible (`text/html; charset=UTF-8`)**: generada en PHP con escapado estricto y opción de archivado en `ArchiveStorageInterface` (ver [docs/05-arquitectura-y-despliegue.md](05-arquitectura-y-despliegue.md)).

---

## 2. Guardrails de Seguridad y Manejo de Errores (Requisito G)

### 2.1 Persistencia SQL Segura con PDO Nativo
- Configuración obligatoria del `PDO` compartido:
  - `PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION`
  - `PDO::ATTR_EMULATE_PREPARES => false` (*prepared statements* nativos en MySQL 8.4)
  - `PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC`
  - `PDO::MYSQL_ATTR_MULTI_STATEMENTS => false` (bloquea sentencias SQL apiladas)
- Prohibido concatenar entrada del usuario en SQL; ordenamiento dinámico (`sort`, `dir`) y filtros opcionales se resuelven exclusivamente con listas blancas explícitas en PHP.

### 2.2 Validación Estricta Previa a Persistencia
Ninguna operación de escritura en tablas académicas ejecuta PDO sin superar:
1. Límite de tamaño de payload HTTP (`Content-Length`).
2. Deserialización segura (`json_decode(..., flags: JSON_THROW_ON_ERROR)`).
3. Adaptación versionada + validación **Draft 2020-12** (o **XSD + Draft 2020-12**).
4. En ingesta multi-registro, un registro inválido pasa a `ingesta_eventos` (`cuarentena`) sin ejecutar `INSERT`/`UPDATE` sobre `estudiantes`, `inscripciones` ni `calificaciones`.

### 2.3 Protección XML Externa (Anti-XXE, SSRF y Billion Laughs)
Al procesar XML externo (`ext-dom` / `ext-libxml`) es **obligatorio**:
1. **Límite de tamaño**: rechazar XML mayores a `2 MiB` con `413 Content Too Large`.
2. **Pre-filtro textual estricto**: rechazar de inmediato con `400 Bad Request` si el payload coincide (case-insensitive) con `<!DOCTYPE` o `<!ENTITY`, bloqueando DTDs externas y expansión recursiva (*Billion Laughs*).
3. **Flags seguras de `libxml`**:
   - Activar `libxml_use_internal_errors(true)` y limpiar errores (`libxml_clear_errors()`).
   - Parsear únicamente con `$dom->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT)`.
   - Fijar `$dom->resolveExternals = false` y `$dom->substituteEntities = false`.
   - **Prohibición absoluta** de `LIBXML_NOENT` y `LIBXML_DTDLOAD`.
4. **Límite de profundidad**: rechazar árboles XML con profundidad superior a `25` niveles.

### 2.4 Escapado de Salida HTML (XSS Defense in Depth)
- En el frontend React + TypeScript está **prohibido** usar `dangerouslySetInnerHTML`.
- Cualquier vista HTML generada desde PHP (ej. `/api/v1/reportes/kardex/{carnet}/ficha.html`) debe:
  - Escapar cada valor dinámico (incluyendo campos provenientes de `perfil_json`, `detalle_evaluacion_json` o `ext`) con `htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')`.
  - Enviar cabeceras: `Content-Type: text/html; charset=UTF-8`, `X-Content-Type-Options: nosniff` y `Content-Security-Policy: default-src 'none'; style-src 'self'`.

### 2.5 Seguridad en Archivado Desacoplado (`ArchiveStorageInterface`)
- Al archivar snapshots crudos de lotes o reportes exportados: validar el MIME real con `finfo_open(FILEINFO_MIME_TYPE)`, calcular `checksum_sha256`, generar claves opacas (`reportes/<yyyy>/<uuid>.<ext>`) fuera de `public/` y servir descargas con `X-Content-Type-Options: nosniff` y `Content-Disposition: attachment`.

### 2.6 Autenticación y Autorización
- Contraseñas almacenadas con `password_hash($plain, PASSWORD_ARGON2ID)`.
- Sesiones/tokens emitidos en cookie `HttpOnly; Secure; SameSite=Lax` + middleware RBAC Slim (`consulta`, `operador_integracion`, `admin`) y limitación básica de intentos fallidos en `/api/v1/auth/login`.

### 2.7 Manejo Estructurado de Errores (RFC 9457)
Todos los errores de `/api/v1` responden `Content-Type: application/problem+json`:

```json
{
  "type": "https://academico.local/errors/schema-validation-failed",
  "title": "Error de validación de contrato JSON",
  "status": 422,
  "detail": "El evento del sistema lms-v2 fue enviado a cuarentena por incumplir el esquema.",
  "instance": "/api/v1/ingesta/sincronizar",
  "errors": [
    { "pointer": "/score/value", "message": "Se esperaba tipo number; se recibió string." }
  ]
}
```

- En `APP_ENV=production`, los fallos internos (`500`) se registran con `correlation_id` en logs y jamás exponen *stack traces*, credenciales ni errores crudos de MySQL.
