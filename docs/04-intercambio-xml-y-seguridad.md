# 04 — Intercambio JSON ↔ XML (XSD) y Guardrails de Seguridad

Este documento desarrolla los **Requisitos Técnicos Comunes B (XML), F (Transformación/Intercambio) y G (Seguridad y Manejo de Errores)**.

---

## 1. Transformación e Intercambio Bidireccional (Requisito F)

El sistema implementa conversión propia en PHP entre el **Documento JSON Canónico** y un formato **XML Institucional basado en Dublin Core (`dc:*`) + bloque técnico estructurado**.

### 1.1 Tabla de Mapeo Bidireccional JSON ↔ XML

| Ruta JSON Canónico | Elemento / Atributo XML | Notas de Transformación |
| :--- | :--- | :--- |
| `$.uuid_publico` | `/recurso/@uuid` | Identificador UUIDv7 del recurso |
| `$.tipo_recurso` | `/recurso/@tipo` | Enumeración (`libro`, `fotografia`, `video`, `audio`, `documento`) |
| `$.estado` | `/recurso/@estado` | En exportaciones públicas siempre `publicado` |
| `$.titulo` | `/recurso/dublinCore/dc:title` | Escapado XML nativo vía `DOMDocument::createTextNode` |
| `$.descripcion` | `/recurso/dublinCore/dc:description` | Elemento opcional (omitido si es `null`) |
| `$.anio_publicacion` | `/recurso/dublinCore/dc:date` | Entero 4 dígitos |
| `$.autores[]` | `/recurso/dublinCore/dc:creator` | Atributos `@slug`, `@rol`, `@orden`, `@orcid` |
| `$.colecciones[]` | `/recurso/taxonomia/colecciones/coleccion` | Atributo `@slug` y texto `nombre` |
| `$.etiquetas[]` | `/recurso/taxonomia/etiquetas/etiqueta` | Atributo `@slug` y texto `nombre` |
| `$.metadatos.idiomas[]` | `/recurso/dublinCore/dc:language` | Repetible (1..15 idiomas) |
| `$.metadatos.derechos` | `/recurso/dublinCore/dc:rights` | Atributos `@licencia`, `@usoComercial`, hijo `titular` |
| `$.archivo` | `/recurso/archivoLogico` | `almacenamientoCodigo`, `storageKey`, `mimeType`, `tamanoBytes`, `checksumSha256` |
| `$.metadatos.*` (resto por tipo) | `/recurso/metadatosTecnicos/<tipo>/...` | Subárbol tipado validado con `xs:choice` en el XSD |

### 1.2 Ejemplo de XML Institucional Válido

```xml
<?xml version="1.0" encoding="UTF-8"?>
<recurso xmlns="https://acervo.local/ns/recurso/1.0"
         xmlns:dc="http://purl.org/dc/elements/1.1/"
         uuid="0193a7b2-5e14-7b22-9c3d-18f40a21bc90"
         tipo="libro"
         estado="publicado"
         schemaVersion="1.0">
  <dublinCore>
    <dc:title>Historia de la Cartografía Urbana Centroamericana</dc:title>
    <dc:creator slug="elena-morales" rol="autor" orden="1" orcid="0000-0002-1825-0097">Elena Morales Alvarado</dc:creator>
    <dc:description>Estudio comparativo de planos históricos entre 1780 y 1940.</dc:description>
    <dc:date>2024</dc:date>
    <dc:type>libro</dc:type>
    <dc:language>es</dc:language>
    <dc:language>en</dc:language>
    <dc:rights licencia="CC-BY-NC-4.0" usoComercial="false">
      <titular>Universidad Nacional — Archivo Central</titular>
      <notaAtribucion>Citar autoría e identificador institucional.</notaAtribucion>
    </dc:rights>
  </dublinCore>
  <taxonomia>
    <colecciones>
      <coleccion slug="patrimonio-cartografico">Patrimonio Cartográfico</coleccion>
    </colecciones>
    <etiquetas>
      <etiqueta slug="cartografia">Cartografía</etiqueta>
      <etiqueta slug="urbanismo">Urbanismo</etiqueta>
    </etiquetas>
  </taxonomia>
  <archivoLogico>
    <almacenamientoCodigo>disco-acervo-01</almacenamientoCodigo>
    <storageKey>libros/2024/0193a7b2-cartografia-urbana.pdf</storageKey>
    <mimeType>application/pdf</mimeType>
    <tamanoBytes>18452910</tamanoBytes>
    <checksumSha256>3b9c8d2a1f44e77c9b0a12d54f67890abc1234567890abcdef1234567890abcd</checksumSha256>
  </archivoLogico>
  <metadatosTecnicos>
    <libro>
      <isbn>978-99923-45-12-8</isbn>
      <editorial>Editorial Universitaria Nacional</editorial>
      <edicion>2da edición revisada</edicion>
      <anioOriginal>2019</anioOriginal>
      <numeroPaginas>342</numeroPaginas>
      <formatoDigital>PDF/A</formatoDigital>
      <capitulos>
        <capitulo numero="1" paginaInicio="15">Fuentes coloniales tempranas</capitulo>
        <capitulo numero="2" paginaInicio="89">Trazado republicano</capitulo>
      </capitulos>
    </libro>
  </metadatosTecnicos>
</recurso>
```

### 1.3 Validación XSD 1.0 y Casos Inválidos XML
- El archivo `schemas/xml/resource-dc.xsd` define el contrato XSD con enumeraciones estrictas para `@tipo`, `@licencia`, formato SHA-256 y un bloque `<xs:choice>` en `<metadatosTecnicos>` según los 5 tipos.
- **Flujo de importación XML (`POST /api/v1/import/xml`)**:
  1. Inspección de seguridad anti-XXE sobre el string crudo.
  2. Parseo con `DOMDocument` endurecido.
  3. Validación contra `schemas/xml/resource-dc.xsd` (`schemaValidate`).
  4. Transformación propia en PHP hacia el DTO/JSON Canónico.
  5. Revalidación con **JSON Schema Draft 2020-12** antes de persistir en MySQL mediante PDO.
- **Casos XML inválidos previstos**:
  - Etiqueta `<numeroPaginas>abc</numeroPaginas>` (viola `xs:positiveInteger`).
  - Mezcla incoherente (`tipo="video"` con nodo `<libro>` dentro de `<metadatosTecnicos>`).
  - Payload XML que incluye `<!DOCTYPE ...>` o `<!ENTITY ...>` (bloqueado en la capa de seguridad antes del XSD).

### 1.4 Exportaciones Adicionales de Interoperabilidad
- **JSON-LD (`application/ld+json`)**: Proyecta cada recurso publicado a vocabulario **Schema.org** (`Book`, `Photograph`, `VideoObject`, `AudioObject`, `DigitalDocument`) para SEO semántico y cosecha externa.
- **CSV (`text/csv; charset=UTF-8`)**: Exportación tabular de listados filtrados (con protección contra inyección de fórmulas CSV prefijando `'` cuando un campo inicia con `=`, `+`, `-` o `@`).

---

## 2. Guardrails de Seguridad y Manejo de Errores (Requisito G)

### 2.1 Persistencia SQL Segura con PDO Nativo
- Configuración obligatoria del `PDO` compartido:
  - `PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION`
  - `PDO::ATTR_EMULATE_PREPARES => false` (fuerza *prepared statements* reales en el protocolo binario de MySQL 8.4)
  - `PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC`
  - `PDO::MYSQL_ATTR_MULTI_STATEMENTS => false` (bloquea sentencias apiladas)
- Prohibido concatenar entrada del usuario en SQL. Para ordenamiento (`sort`) o dirección (`ASC`/`DESC`), usar **listas blancas estrictas** mapeadas a expresiones fijas en PHP.

### 2.2 Validación Estricta Previa a Persistencia
Ningún flujo (`POST`, `PUT`, `PATCH`, importación XML) toca PDO sin superar:
1. Límite de tamaño de cuerpo HTTP (`Content-Length`).
2. Deserialización estricta (`json_decode(..., flags: JSON_THROW_ON_ERROR)`).
3. Validación completa de esquema (JSON Schema Draft 2020-12 o XSD + JSON Schema).
4. Validación de negocio e integridad (existencia de `almacenamiento_id`, slugs de autores/colecciones/etiquetas, consistencia de `tipo_recurso` y MIME).

### 2.3 Protección XML Externa (Anti-XXE, SSRF y Billion Laughs)
Al recibir XML desde archivo o cuerpo HTTP en PHP (`ext-dom` / `ext-libxml`), es **obligatorio**:
1. **Límite de tamaño**: rechazar payloads XML mayores a `2 MiB` con `413 Content Too Large`.
2. **Pre-filtro textual estricto**: rechazar de inmediato con `400 Bad Request` si el contenido coincide (case-insensitive) con `<!DOCTYPE` o `<!ENTITY`, bloqueando de raíz la declaración de DTDs y expansión de entidades recursivas (*Billion Laughs*).
3. **Configuración segura de `libxml` y `DOMDocument`**:
   - Activar `libxml_use_internal_errors(true)` y limpiar buffers (`libxml_clear_errors()`).
   - Parsear **exclusivamente** con `$dom->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT)`.
   - Configurar `$dom->resolveExternals = false` y `$dom->substituteEntities = false`.
   - **Prohibición absoluta** de usar `LIBXML_NOENT` o `LIBXML_DTDLOAD`.
4. **Límite de profundidad**: verificar que la profundidad del árbol XML no supere 25 niveles antes de transformar a JSON.

### 2.4 Escapado de Salida HTML (XSS Defense in Depth)
- Aunque el frontend principal es una SPA en React + TypeScript (donde está prohibido `dangerouslySetInnerHTML` y cualquier HTML crudo), cualquier vista o reporte HTML generado directamente por PHP (ej. ficha catalográfica imprimible `/api/v1/recursos/{uuid}/ficha.html`) debe:
  - Escapar cada variable interpolada con una función helper obligatoria `e(string $v): string` basada en `htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')`.
  - Enviar encabezados de seguridad: `Content-Type: text/html; charset=UTF-8`, `X-Content-Type-Options: nosniff` y `Content-Security-Policy: default-src 'none'; style-src 'self'`.

### 2.5 Seguridad de Archivos Multimedia
- **Detección MIME real**: validar el contenido binario mediante `finfo_open(FILEINFO_MIME_TYPE)` contra una matriz permitida por `tipo_recurso` (ej. `libro` → `application/pdf`, `application/epub+zip`; `fotografia` → `image/jpeg`, `image/png`, `image/webp`, `image/tiff`; nunca permitir `text/html`, `image/svg+xml` sin sanitizar ni `.php`/ejecutables).
- **Nombre opaco y almacenamiento fuera del webroot**: los archivos se guardan bajo `<tipo>/<yyyy>/<uuid_publico>.<ext_segura>`, nunca con el nombre enviado por el cliente y nunca dentro de `public/`.
- **Cabeceras de servicio**: servir descargas con `X-Content-Type-Options: nosniff` y `Content-Disposition` controlado (`inline` para previsualización segura o `attachment` para descarga).

### 2.6 Autenticación y Autorización
- Contraseñas almacenadas con `password_hash($plain, PASSWORD_ARGON2ID)`.
- Sesiones/tokens firmados emitidos en cookie `HttpOnly; Secure; SameSite=Lax` (y soporte Bearer JWT opcional con tiempo de vida corto para clientes API automatizados).
- Middleware RBAC por ruta en Slim 4 (`AuthMiddleware`, `RoleMiddleware(['admin', 'curador'])`) y limitación básica de intentos fallidos en `/api/v1/auth/login`.

### 2.7 Manejo Estructurado de Errores (RFC 9457)
Todos los errores de la API devuelven `Content-Type: application/problem+json` con formato uniforme:

```json
{
  "type": "https://acervo.local/errors/validation-failed",
  "title": "Error de validación de esquema JSON",
  "status": 422,
  "detail": "El bloque metadatos no cumple con el esquema libro v1.0.",
  "instance": "/api/v1/recursos",
  "errors": [
    { "pointer": "/metadatos/editorial", "message": "La propiedad requerida 'editorial' no está presente." }
  ]
}
```

- En `APP_ENV=production`, las excepciones no controladas (`500`) se registran con `correlation_id` en el log estructurado del servidor y retornan un mensaje genérico sin *stack trace*, rutas de archivos ni mensajes internos de MySQL.
