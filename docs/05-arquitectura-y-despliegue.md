# 05 — Arquitectura de Software, Almacenamiento Desacoplado y Despliegue en VPS

Este documento define la estructura del monorepo, la arquitectura en capas del backend **PHP 8.3/8.4 (Slim 4 + PDO)**, la integración con **React + TypeScript (Vite)**, el diseño de **almacenamiento multimedia desacoplado como caso base**, el contrato preliminar de la API REST y la topología de producción en el VPS.

---

## 1. Estructura Propuesta del Monorepo

```text
bd2-proyecto2-repositorio-documental/
├── README.md
├── AGENTS.md
├── docs/                                # Guardrails y diseño inicial (01..07)
├── schemas/                             # Contratos JSON Schema Draft 2020-12 y XSD 1.0
│   ├── resource.schema.json
│   ├── common/rights.schema.json
│   ├── types/{libro,fotografia,video,audio,documento}.schema.json
│   └── xml/resource-dc.xsd
├── database/
│   ├── migrations/                      # DDL versionado MySQL 8.4 LTS
│   └── seeds/                           # Datos iniciales y perfiles de almacenamiento
├── backend/
│   ├── composer.json
│   ├── phpunit.xml
│   ├── public/index.php                 # Front controller Slim 4
│   └── src/
│       ├── Http/                        # Controllers, Middlewares (Auth, RBAC, ErrorHandler RFC 9457)
│       ├── Application/                 # UseCases, DTOs, Normalizadores, Transformers (JSON/XML/LD/CSV)
│       ├── Domain/                      # Entidades, Value Objects, MediaStorageInterface, Reglas
│       └── Infrastructure/              # Repositorios PDO, OpisJsonSchemaValidator, XmlSecurityParser, Drivers Storage
├── frontend/
│   ├── package.json
│   ├── vite.config.ts
│   └── src/                             # SPA React + TypeScript (Catálogo público + Panel Admin)
├── tests/
│   ├── Fixtures/                        # Documentos JSON/XML válidos, inválidos, límite y payloads XXE
│   ├── Unit/                            # Nivel 1 (PHPUnit sin BD ni red)
│   ├── Integration/                     # Nivel 2 (PHPUnit + MySQL 8.4 real + Slim in-process)
│   ├── Smoke/                           # Nivel 3 (Scripts HTTP/CLI <30s)
│   └── Acceptance/                      # Nivel 4 (Aceptación API + Playwright flujos críticos)
└── deploy/
    ├── docker-compose.yml               # Producción / Staging en VPS
    ├── docker-compose.test.yml          # Entorno efímero de pruebas (MySQL 8.4 + API)
    ├── caddy/Caddyfile                  # Reverse proxy TLS automático + SPA estática
    └── php/Dockerfile
```

---

## 2. Arquitectura en Capas (Backend PHP Slim 4 + PDO)

| Capa | Responsabilidades | Restricciones de Dependencia |
| :--- | :--- | :--- |
| **`Http`** | Enrutamiento Slim 4, lectura de PSR-7 `ServerRequest`, middleware de Auth/RBAC, serialización de respuestas y errores **RFC 9457**. | No contiene SQL ni lógica de negocio; invoca exclusivamente casos de uso de `Application`. |
| **`Application`** | Casos de uso (`RegistrarRecurso`, `BuscarRecursos`, `ImportarXml`, `ExportarFormato`), normalización defensiva de campos opcionales, transformadores **JSON ↔ XML / JSON-LD / CSV**. | Depende de interfaces en `Domain`, nunca de detalles PDO o drivers físicos. |
| **`Domain`** | Modelos centrales, enums (`TipoRecurso`, `EstadoRecurso`, `RolAutor`), `MediaStorageInterface`, `ResourceValidatorInterface`. | Cero dependencias de framework, HTTP o PDO. |
| **`Infrastructure`** | Implementaciones concretas: `PdoResourceRepository`, `PdoQueryCatalogRepository`, `OpisJsonSchemaValidator`, `HardenedXmlParser`, drivers `LocalMountStorage` / `S3CompatibleStorage` / `RemoteHttpMediaStorage`. | Único lugar autorizado para ejecutar SQL (siempre con PDO preparado) o E/S de red/disco. |

El frontend **React + TypeScript (Vite)** consume exclusivamente `/api/v1/*` vía `fetch` tipado, manteniendo separación total respecto a MySQL y al almacenamiento físico.

---

## 3. Almacenamiento Multimedia Desacoplado (Caso Base Obligatorio)

Dado que los archivos reales (libros PDF, fotografías de alta resolución, videos, audios y documentos) residen en **un disco/montaje distinto en el mismo servidor o en un servidor/servicio completamente separado**, el sistema **prohíbe almacenar rutas del sistema operativo o URLs absolutas fijas** dentro de `recursos`.

### 3.1 Modelo de Referencia en Base de Datos
- Tabla `almacenamientos`: registra perfiles activos (`codigo`, `driver`, `base_uri`, `config_json`).
- Tabla `recursos`: almacena únicamente `almacenamiento_id`, `storage_key` (ej. `videos/2026/0193a7b2-simposio.mp4`), `mime_type`, `tamano_bytes` y `checksum_sha256`.

### 3.2 Contrato `MediaStorageInterface` y Drivers Base

```php
interface MediaStorageInterface
{
    public function put(string $storageKey, string $localTempPath, string $mimeType): StoredObjectMeta;
    public function exists(string $storageKey): bool;
    public function getStream(string $storageKey, ?int $offset = null, ?int $length = null): MediaStreamResult;
    public function resolveDownloadStrategy(string $storageKey, string $mimeType): DownloadStrategy;
    public function delete(string $storageKey): void;
    public function healthCheck(): StorageHealthStatus;
}
```

Un `StorageRegistry` instancia dinámicamente el driver según `almacenamientos.driver` + credenciales inyectadas por entorno:

1. **`LocalMountStorage` (`local_mount`)**:
   - Caso base cuando los binarios viven en **otro disco, partición o montaje NFS/SMB** del VPS (ej. `base_uri = "/mnt/acervo-disco2"` montado en el contenedor PHP únicamente en ese punto, fuera de `public/`).
   - Implementa `stream_range` en PHP (`206 Partial Content`, cabeceras `Accept-Ranges: bytes`, `Content-Range`) para reproducción fluida de video y audio.
2. **`S3CompatibleStorage` (`s3_compatible`)**:
   - Caso base para **almacenamiento en otro servidor o nube** (MinIO en servidor dedicado, Cloudflare R2, AWS S3, Backblaze B2).
   - `resolveDownloadStrategy` puede emitir **URL prefirmada efímera (redirect `302` seguro)** o hacer proxy por stream cuando el bucket es privado.
3. **`RemoteHttpMediaStorage` (`remote_http`)**:
   - Caso base para un **servidor de medios HTTP separado** en la red privada o pública de la institución (`base_uri = "https://media.institucion.tld/vault"`), con firma HMAC o token de servicio configurado fuera de BD.

### 3.3 Secuencia de Descarga y Streaming Desacoplado

```mermaid
sequenceDiagram
    participant C as Cliente / Reproductor
    participant P as Proxy Caddy/Nginx
    participant A as Backend Slim 4
    participant DB as MySQL 8.4
    participant S as MediaStorage Driver (LocalMount / S3 / RemoteHTTP)

    C->>P: GET /api/v1/recursos/{uuid}/media (Range: bytes=0-1048575)
    P->>A: Reenvía solicitud
    A->>DB: Consulta metadatos y perfil almacenamiento_id (PDO)
    DB-->>A: storage_key, mime_type, driver, base_uri
    A->>S: resolveDownloadStrategy(storage_key)
    alt Driver local_mount o proxy privado
        A->>S: getStream(storage_key, offset, length)
        S-->>A: Flujo de bytes
        A-->>C: HTTP 206 Partial Content + X-Content-Type-Options: nosniff
    else Driver s3_compatible o remote_http con firma
        A->>S: Generar URL firmada temporal
        S-->>A: URL efímera
        A-->>C: HTTP 302 Found hacia servidor de medios
    end
```

---

## 4. Contrato Preliminar de API REST (`/api/v1`)

| Método y Ruta | Acceso | Propósito |
| :--- | :--- | :--- |
| `GET /api/v1/health` | Público | Estado de API, conexión MySQL 8.4 y `healthCheck()` del almacenamiento predeterminado |
| `POST /api/v1/auth/login` / `POST /api/v1/auth/logout` | Público / Auth | Inicio/cierre de sesión con cookie `HttpOnly` (Argon2id) |
| `GET /api/v1/recursos` | Público | Búsqueda paginada y facetada (`q`, `tipo`, `autor`, `coleccion`, `etiqueta`, `isbn`, `licencia`, `idioma`, `duracion_min`, `duracion_max`, `camara`) |
| `GET /api/v1/recursos/{uuid}` | Público (`publicado`) / Auth | Ficha JSON canónica completa |
| `GET /api/v1/recursos/{uuid}/media` | Público (`publicado`) / Auth | Descarga o streaming `HTTP Range` desde el storage desacoplado |
| `GET /api/v1/recursos/{uuid}/export?format=xml\|json\|jsonld` | Público (`publicado`) | Exportación en formato estándar (XML Dublin Core, JSON, JSON-LD) |
| `GET /api/v1/recursos/{uuid}/ficha.html` | Público (`publicado`) | Ficha HTML imprimible generada en PHP con `htmlspecialchars` estricto |
| `GET /api/v1/export/catalogo.csv` | Público (solo `publicado`) / Auth | Exportación tabular CSV segura |
| `GET /api/v1/reportes/idiomas` | Público / Auth | Analítica agregada mediante consulta `JSON_TABLE` |
| `GET /api/v1/autores`, `/colecciones`, `/etiquetas` | Público | Catálogos normalizados para filtros y facetas |
| `POST /api/v1/recursos`, `PUT /api/v1/recursos/{uuid}`, `DELETE` | `curador`, `admin` | Alta, edición y archivado/eliminación previa validación Draft 2020-12 |
| `POST /api/v1/recursos/{uuid}/media` | `curador`, `admin` | Carga multipart real (`finfo`, SHA-256) hacia el almacenamiento asignado |
| `POST /api/v1/import/xml` | `curador`, `admin` | Importación segura XML externo (anti-XXE + XSD + JSON Schema + PDO) |
| `GET/POST/PUT /api/v1/almacenamientos` | `admin` | Configuración y prueba de conectividad de perfiles locales/remotos |

---

## 5. Topología de Despliegue en VPS (Docker Compose)

1. **`proxy` (Caddy 2 o Nginx)**: Terminación HTTPS/TLS automática con Let's Encrypt sobre el dominio institucional, sirve el build estático de React (`frontend/dist`) y hace proxy reverso de `/api/v1/*` hacia PHP-FPM, con `client_max_body_size` acorde a cargas multimedia.
2. **`api` (PHP 8.4-FPM)**: Contiene el código Slim 4, `schemas/` y extensiones requeridas (`pdo_mysql`, `dom`, `libxml`, `fileinfo`, `json`, `mbstring`). Monta el disco/volumen externo de medios únicamente cuando existen perfiles `local_mount`.
3. **`db` (MySQL 8.4 LTS)**: Red interna Docker aislada (puerto `3306` no expuesto a Internet), volumen persistente dedicado para datos InnoDB (`mysql_data`).

### Estrategia de Respaldos en Producción
- **Base de datos**: Dump consistente diario (`mysqldump --single-transaction --routines --triggers`) cifrado y rotado fuera del VPS.
- **Almacenamiento multimedia**: Sincronización incremental (`rclone` / `rsync` según driver) independiente de la BD, verificable mediante `checksum_sha256` almacenado en `recursos`.
