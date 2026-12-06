# 05 — Arquitectura de Software, Simulador API, Almacenamiento Desacoplado y VPS

Este documento define la estructura del monorepo, la arquitectura en capas del backend **PHP 8.3/8.4 (Slim 4 + PDO)**, la integración con **React + TypeScript (Vite)**, el simulador multi-endpoint de APIs externas, el diseño de **almacenamiento desacoplado (`ArchiveStorageInterface`)**, el contrato `/api/v1` y el despliegue en VPS.

---

## 1. Estructura Propuesta del Monorepo

```text
bd2-proyecto2-integracion-academica/
├── README.md
├── AGENTS.md
├── docs/                                # Guardrails y diseño inicial (01..07)
├── schemas/                             # JSON Schema Draft 2020-12 y XSD 1.0
│   ├── common/
│   ├── sources/                         # admision-v1, matricula-v1, lms-v1, lms-v2
│   ├── canonical/                       # estudiante-perfil, calificacion-detalle, reporte-kardex
│   └── xml/acta-academica.xsd
├── database/
│   ├── migrations/                      # DDL versionado MySQL 8.4 LTS
│   └── seeds/                           # Fuentes iniciales, períodos y almacenamientos base
├── backend/
│   ├── composer.json
│   ├── phpunit.xml
│   ├── public/index.php                 # Front controller Slim 4
│   └── src/
│       ├── Http/                        # Controllers, Middlewares (Auth, RBAC, RFC 9457)
│       ├── Application/                 # SyncSources, Adaptadores v1/v2, TolerantReader, Replay, Reportes
│       ├── Domain/                      # Entidades, SourceOfTruthPolicy, ArchiveStorageInterface
│       ├── Infrastructure/              # PDO Repositories, OpisJsonSchemaValidator, HardenedXmlParser, Drivers Storage
│       └── MockSources/                 # Simulador API REST multi-endpoint (/mock/admision, /mock/matricula, /mock/lms)
├── frontend/
│   ├── package.json
│   ├── vite.config.ts
│   └── src/                             # SPA React + TypeScript (Consultas, Kardex, Monitor Drift/Cuarentena)
├── tests/
│   ├── Fixtures/                        # Payloads v1/v2, breaking, conflicto precedencia, actas XML, XXE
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

## 2. Arquitectura en Capas y Consumo de APIs Externas

| Capa | Responsabilidades | Restricciones de Dependencia |
| :--- | :--- | :--- |
| **`Http`** | Rutas Slim 4, validación de cabeceras, middleware Auth/RBAC, respuestas JSON/XML/CSV/HTML y errores **RFC 9457**. | No ejecuta SQL ni lógica de adaptación; delega en `Application`. |
| **`Application`** | Orquestación del pipeline **Staging → Adaptador versionado → Validación → Tolerant Reader / Cuarentena → Reconciliación**, *replay* de cuarentena y generadores de reportes/XML. | Depende de interfaces en `Domain` (nunca de PDO concreto ni de `MockSources`). |
| **`Domain`** | Entidades académicas, `SourceOfTruthPolicy`, `ContractAdapterInterface`, `ArchiveStorageInterface`, `SourceHttpClientInterface`. | Cero dependencias de framework o infraestructura. |
| **`Infrastructure`** | `PdoIngestionRepository`, `PdoAcademicQueryRepository`, `OpisJsonSchemaValidator`, `HardenedXmlParser`, `HttpSourceClient` (PSR-18/Guzzle), drivers `ArchiveStorage`. | Único punto con SQL preparado PDO y llamadas HTTP/disco. |
| **`MockSources`** | Endpoints HTTP reales servidos bajo `/mock/...` que simulan **Admisión v1**, **Matrícula v1**, **LMS v1** y **LMS v2** (con casos de *drift* y registros *breaking* configurables para demos). | Aislado de `Application`: el integrador lo consume exclusivamente por HTTP usando `EXTERNAL_API_BASE_URL`. |

### Desacoplamiento Cliente HTTP vs. Simulador
El servicio `HttpSourceClient` realiza peticiones HTTP reales hacia la URL configurada en `sistemas_fuente.endpoint_base` / `EXTERNAL_API_BASE_URL`. Aunque el simulador `/mock/*` reside dentro del mismo contenedor backend para simplificar el despliegue en el VPS, **migrar una fuente hacia una API universitaria real solo requiere cambiar su URL y credenciales de origen**, sin modificar adaptadores ni casos de uso.

---

## 3. Almacenamiento Desacoplado (`ArchiveStorageInterface`) como Caso Base

Para respaldar **snapshots crudos de lotes de ingesta** (auditoría de payloads externos tal como llegaron) y **reportes/actas oficiales archivados** (`json`, `xml`, `csv`, `html`) sin atar la base de datos a un disco específico, se mantiene una abstracción obligatoria de almacenamiento externo:

- **Tabla `almacenamientos`**: perfiles configurables (`codigo`, `driver`, `base_uri`, `config_json`).
- **Tablas `ingesta_lotes` y `reportes_archivados`**: guardan únicamente `almacenamiento_id`, `storage_key` lógica (ej. `lotes/2026-12/lms-v2-uuid.json` o `reportes/2026/kardex-2024-0198.xml`), `mime_type`, `tamano_bytes` y `checksum_sha256`.

### Drivers Previstos
1. **`LocalMountArchiveStorage` (`local_mount`)**: disco, partición o montaje NFS/SMB distinto en el mismo host (`base_uri = "/mnt/acervo-archivos"`, fuera de `public/`).
2. **`S3CompatibleArchiveStorage` (`s3_compatible`)**: almacenamiento remoto en otro servidor o proveedor (MinIO, Cloudflare R2, AWS S3) con URL prefirmada o descarga vía stream.
3. **`RemoteHttpArchiveStorage` (`remote_http`)**: servidor HTTP de archivos separado en red institucional con autenticación por firma/token en variables de entorno.

```mermaid
sequenceDiagram
    participant Op as Operador / API
    participant App as UseCase Sync / Reporte
    participant DB as MySQL 8.4 (PDO)
    participant Arch as ArchiveStorage Driver (LocalMount / S3 / RemoteHTTP)

    Op->>App: Ejecuta sincronización o solicita archivar Kardex XML/JSON
    App->>DB: Registra lote/consulta académica (transacción PDO)
    App->>Arch: put(storage_key, contenido, mime_type)
    Arch-->>App: checksum_sha256 + tamano_bytes
    App->>DB: Persiste almacenamiento_id + storage_key + checksum_sha256
    App-->>Op: Retorna respuesta JSON / metadatos del reporte archivado
```

---

## 4. Contrato Preliminar de API REST (`/api/v1` y `/mock/*`)

| Método y Ruta | Acceso | Propósito |
| :--- | :--- | :--- |
| `GET /api/v1/health` | Público | Estado de API, conexión MySQL 8.4 y `healthCheck()` de `ArchiveStorageInterface` |
| `POST /api/v1/auth/login` / `POST /api/v1/auth/logout` | Público / Auth | Sesión con cookie `HttpOnly` (Argon2id) |
| `GET /mock/admision/v1/estudiantes` | Público *(simulador)* | Respuesta JSON simulada de Admisión v1 |
| `GET /mock/matricula/v1/asignaturas` y `/inscripciones` | Público *(simulador)* | Respuestas JSON simuladas de Matrícula v1 |
| `GET /mock/lms/v1/calificaciones` y `/mock/lms/v2/calificaciones` | Público *(simulador)* | Respuestas `v1` y `v2` (con cambio de escala, renombre, campos aditivos y opcionalmente `?incluir_rotos=1`) |
| `POST /api/v1/ingesta/sincronizar` | `operador_integracion`, `admin` | Consume una fuente vía HTTP, archiva snapshot crudo y ejecuta el pipeline de 3 capas |
| `POST /api/v1/ingesta/webhook/{fuente}` | `operador_integracion`, `admin` | Ingesta *push* directa de payloads JSON externos |
| `GET /api/v1/ingesta/lotes` y `/eventos` | `operador_integracion`, `admin` | Consulta de lotes, alertas `drift_advertencia` y registros en `cuarentena` |
| `POST /api/v1/ingesta/eventos/{id}/replay` | `operador_integracion`, `admin` | Reprocesa un evento desde `payload_raw_json` tras corregir contrato o adaptador |
| `GET /api/v1/academico/estudiantes/{carnet}/kardex` | `consulta` *(y superiores)* | Reporte JSON consolidado de kardex del estudiante |
| `GET /api/v1/academico/estudiantes/{carnet}/kardex.html` | `consulta` | Ficha imprimible HTML generada en PHP con `htmlspecialchars` estricto |
| `GET /api/v1/academico/consultas/becas`, `/competencias`, `/buscar` | `consulta` | Consultas indexadas (`VIRTUAL`, Multivaluado `MEMBER OF` y `FULLTEXT`) |
| `GET /api/v1/academico/reportes/rendimiento-evaluaciones` | `consulta` | Analítica con `JSON_TABLE` por tipo de evaluación, asignatura y período |
| `GET /api/v1/academico/calificaciones/{id}/historial` | `consulta` | Historial inmutable de rectificaciones de nota |
| `GET /api/v1/export/acta` (`?format=json\|xml\|csv`) | `consulta` | Exportación estándar de acta académica (XML XSD, JSON o CSV seguro) |
| `POST /api/v1/import/acta-xml` | `operador_integracion`, `admin` | Importación segura de acta XML externa (anti-XXE + XSD + Draft 2020-12 + PDO) |
| `POST /api/v1/reportes/archivar` y `GET /api/v1/reportes/{uuid}/descargar` | `operador_integracion`, `admin` | Genera, archiva y descarga reportes desde `ArchiveStorageInterface` |
| `GET/POST/PUT /api/v1/sistemas-fuente` y `/almacenamientos` | `admin` | Gestión de fuentes, precedencias y perfiles de almacenamiento local/remoto |

---

## 5. Topología de Despliegue en VPS (Docker Compose)

1. **`proxy` (Caddy 2 o Nginx)**: TLS automático Let's Encrypt sobre el dominio del VPS, sirve la SPA React compilada (`frontend/dist`) y enruta `/api/v1/*` y `/mock/*` hacia PHP-FPM.
2. **`api` (PHP 8.4-FPM)**: Ejecuta Slim 4 + `schemas/` + `MockSources`, con extensiones `pdo_mysql`, `dom`, `libxml`, `fileinfo`, `json`, `mbstring` y montaje del volumen externo cuando se usa `local_mount`.
3. **`db` (MySQL 8.4 LTS)**: Red interna Docker sin exposición pública del puerto `3306`, volumen persistente InnoDB (`mysql_data`).

### Estrategia de Respaldos
- **MySQL 8.4**: respaldo diario consistente (`mysqldump --single-transaction --routines --triggers`) cifrado fuera del VPS.
- **Almacenamiento desacoplado**: sincronización incremental independiente (`rsync` / `rclone`), verificable con `checksum_sha256` guardado en `ingesta_lotes` y `reportes_archivados`.
