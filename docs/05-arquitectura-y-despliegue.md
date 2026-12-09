# 05 — Arquitectura de Software, Simulador Externo, Almacenamiento y VPS

Este documento define la estructura del monorepo, la arquitectura en capas del backend **PHP 8.4 (Slim 4 + PDO)**, la integración con **React + TypeScript (Vite)**, el simulador multi-endpoint de las **4 fuentes externas heterogéneas (JSON/XML)** hacia el **sistema destino UNEG**, la estrategia ante cambios silenciosos de atributos, el almacenamiento desacoplado (`ArchiveStorageInterface`), el contrato `/api/v1` y el despliegue en VPS.

---

## 1. Estructura Propuesta del Monorepo

```text
bd2-proyecto2-integracion-academica/
├── README.md
├── AGENTS.md
├── docs/                                # Guardrails y diseño inicial (01..07)
├── schemas/                             # JSON Schema Draft 2020-12 y XSD 1.0
│   ├── common/
│   ├── canonical/                       # Validación principal destino UNEG (estudiante-perfil, calificacion-detalle, reporte-kardex)
│   ├── sources/                         # Contratos referenciales/diagnósticos de fuentes externas (no bloqueantes)
│   └── xml/acta-academica.xsd
├── database/
│   ├── migrations/                      # DDL versionado MySQL 8.4 LTS (modelo destino UNEG)
│   └── seeds/                           # 4 fuentes externas, lapsos, unidades curriculares y almacenamientos base
├── backend/
│   ├── composer.json
│   ├── phpunit.xml
│   ├── bin/bootstrap_admin.php          # Script CLI de provisionamiento de admin inicial en producción
│   ├── public/index.php                 # Front controller Slim 4
│   └── src/
│       ├── Http/                        # Controllers, Middlewares (Auth, RBAC, Privacidad Kardex, ErrorHandler JSON estándar)
│       ├── Application/                 # SyncSources, Adaptadores JSON/XML -> UNEG, UnegGradeConverter, Reportes
│       ├── Domain/                      # Entidades UNEG, SourceOfTruthPolicy, ContractAdapterInterface, ArchiveStorageInterface
│       ├── Infrastructure/              # PDO Repositories, OpisJsonSchemaValidator, HardenedXmlParser, HttpSourceClient, Drivers Storage
│       └── MockSources/                 # Simulador externo (/mock/ext-admision, /mock/ext-bienestar, /mock/ext-registro, /mock/ext-lms JSON/XML + /mock/config)
├── frontend/
│   ├── package.json
│   ├── vite.config.ts
│   └── src/                             # SPA React + TypeScript (Catálogo/Estadísticas públicas, Login, Kardex protegido, Monitor de Ingesta/Errores)
├── tests/
│   ├── Fixtures/                        # Payloads externos JSON/XML, llaves renombradas, dependencia_faltante, OB/NP/A/NA, XML/XXE
│   ├── Unit/                            # Nivel 1 (PHPUnit sin BD ni red)
│   ├── Integration/                     # Nivel 2 (PHPUnit + MySQL 8.4 real + Slim in-process)
│   ├── Smoke/                           # Nivel 3 (Scripts HTTP/CLI <30s)
│   └── Acceptance/                      # Nivel 4 (Aceptación API + Playwright flujos críticos)
└── deploy/
    ├── docker-compose.yml               # Producción: web interno + PHP 8.4-FPM + MySQL 8.4 + volumen /mnt/acervo-archivos
    ├── docker-compose.test.yml          # Entorno efímero de pruebas (MySQL 8.4 + API)
    ├── caddy/Caddyfile                  # Bloque para el Caddy central del VPS
    └── php/Dockerfile
```

---

## 2. Arquitectura en Capas y Consumo de APIs Externas

| Capa | Responsabilidades | Restricciones de Dependencia |
| :--- | :--- | :--- |
| **`Http`** | Rutas Slim 4, validación de cabeceras, middleware Auth/RBAC (separando catálogo/agregados públicos vs. Kardex protegido), respuestas JSON/XML/CSV/HTML y **manejador uniforme de errores JSON estándar (`400`/`422`/...) + log**. | No ejecuta SQL ni lógica de adaptación; delega en `Application`. |
| **`Application`** | Orquestación **Bitácora cruda → Capa de Adaptación (mapeo externo JSON/XML hacia DTO UNEG) → Validación Canónica Draft 2020-12 / XSD → Reconciliación *Source of Truth***, `UnegGradeConverter` (Art. 27), `SyncAllSources` topológico y reportes/XML. | Depende de interfaces en `Domain` (nunca de PDO concreto ni de `MockSources`). |
| **`Domain`** | Entidades destino UNEG (`cedula` única), `SourceOfTruthPolicy` (4 fuentes externas), `UnegScaleTable`, `ContractAdapterInterface`, `ArchiveStorageInterface`, `SourceHttpClientInterface`. | Cero dependencias de framework o infraestructura. |
| **`Infrastructure`** | `PdoIngestionRepository`, `PdoAcademicQueryRepository`, `OpisJsonSchemaValidator`, `HardenedXmlParser`, `HttpSourceClient` (PSR-18/Guzzle), drivers `ArchiveStorage` (`LocalMount`, `S3Compatible`, `RemoteHttp`). | Único punto con SQL preparado PDO y llamadas HTTP/disco. |
| **`MockSources`** | Endpoints HTTP reales servidos bajo `/mock/...` simulando **fuentes/universidades externas heterogéneas** (`ext_admision`, `ext_bienestar`, `ext_registro` en JSON y `ext_lms` en JSON `v1`/`v2` + XML `v2`), con toggle de cambio de atributo. | Aislado de `Application`: el integrador lo consume exclusivamente vía HTTP usando `EXTERNAL_API_BASE_URL`. |

### Desacoplamiento Cliente HTTP vs. Simulador
`HttpSourceClient` ejecuta peticiones HTTP reales hacia `sistemas_fuente.endpoint_base` / `EXTERNAL_API_BASE_URL`. Aunque `/mock/*` corre en el mismo contenedor backend para simplificar el despliegue en VPS, **conectar APIs reales de universidades o sistemas externos solo requiere actualizar su URL y la referencia al token en `.env`**, adaptando los mapeos si cambian sus formatos sin tocar el núcleo UNEG.

### Estrategia Ante Cambio Silencioso de Atributos (Renombramiento o Alteración de Llaves)
Cuando una API externa renombra o altera silenciosamente una llave JSON (o etiqueta XML) sin previo aviso:
1. **Adaptación primero (sin rechazo ciego inicial):** El adaptador intenta localizar y mapear todos los campos conocidos/equivalentes hacia el DTO UNEG.
2. **Atributos opcionales o desconocidos no críticos:** Se detectan durante la adaptación, se registran de inmediato en consola/bitácora (`advertencia_adaptacion`) y se preservan en `$.ext` o mediante un fallback explícito y documentado (nunca en silencio).
3. **Atributos obligatorios críticos faltantes/renombrados o estructura severamente rota:** Se prohíbe insertar valores por defecto silenciosos (`0`, `''`) en MySQL. La operación se detiene antes de tocar las tablas académicas, queda registrada inmediatamente en consola/bitácora (`ingesta_eventos` con `error_adaptacion`), se aísla el ítem en caso de lote multi-registro y se responde un error HTTP `400` o `422` en JSON estándar indicando qué falló en la adaptación.

---

## 3. Almacenamiento Desacoplado (`ArchiveStorageInterface`) y Credenciales `.env`

Para respaldar **snapshots crudos de lotes** y **reportes/actas archivados** (`json`, `xml`, `csv`, `html`) sin atar la BD a rutas del servidor:
- **Tabla `almacenamientos`**: perfiles configurables (`codigo`, `driver`, `base_uri`, `config_json`).
- **Driver predeterminado activo (`local_mount`)**: `LocalMountArchiveStorage` apunta a un volumen/disco dedicado montado en `/mnt/acervo-archivos` (completamente fuera de `public/`).
- **Drivers remotos listos**: `S3CompatibleArchiveStorage` (`s3_compatible`) y `RemoteHttpArchiveStorage` (`remote_http`) quedan implementados y probados detrás de `ArchiveStorageInterface` para escalar a almacenamiento externo sin cambiar código.
- **Seguridad de credenciales:** `almacenamientos.config_json` y `sistemas_fuente.config_json` **nunca guardan llaves ni tokens en texto plano**; únicamente guardan el nombre de la variable de entorno (ej. `"secret_env": "ARCHIVE_S3_SECRET_KEY"` o `"token_env": "SOURCE_LMS_TOKEN"`), resuelta en runtime desde `.env`.
- **Tablas `ingesta_lotes` y `reportes_archivados`**: guardan únicamente `almacenamiento_id`, `storage_key` lógica, `mime_type`, `tamano_bytes` y `checksum_sha256`.

```mermaid
sequenceDiagram
    participant Op as Operador / API
    participant App as UseCase Sync / Reporte
    participant DB as MySQL 8.4 (PDO)
    participant Arch as ArchiveStorage (LocalMount por defecto / S3 / RemoteHTTP)

    Op->>App: Ejecuta sincronización o solicita archivar Kardex XML/JSON
    App->>DB: Registra lote o consulta académica (transacción PDO)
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
| `POST /api/v1/auth/login` / `POST /api/v1/auth/logout` | Público / Auth | Sesión Argon2id con cookie `HttpOnly; Secure; SameSite=Lax` |
| `GET /api/v1/auth/me` | Autenticado (`consulta`+) | Perfil de usuario autenticado y rol RBAC activo |
| `GET /mock/ext-admision/v1/applicants` | Público *(simulador)* | Respuesta JSON simulada de admisión externa (`student_dni`, `campus_code`, `academic_status`) |
| `GET /mock/ext-bienestar/v1/grants` | Público *(simulador)* | Respuesta JSON simulada de beneficios externos (`citizen_id`, `grant_category`, `coverage_pct`) |
| `GET /mock/ext-registro/v1/terms`, `/courses`, `/enrollments` | Público *(simulador)* | Respuestas JSON simuladas de períodos, asignaturas e inscripciones externas |
| `GET /mock/ext-lms/v1/grades`, `/v2/grades` y `/v2/actas.xml` | Público *(simulador)* | Respuestas externas JSON (`v1`/`v2`) y XML (`v2`) con escalas `0-20`/`0-100` (`?simular_cambio_atributo=1` e `?incluir_rotos=1`) |
| `POST /api/v1/mock/config` | `operador_integracion`, `admin` | Activa/desactiva en vivo la simulación de cambio de nombre de atributo en `/mock/ext-lms/v1/grades` desde la UI |
| `GET /api/v1/academico/catalogo/unidades-curriculares` y `/lapsos` | **Público** | Catálogo `FULLTEXT` de unidades curriculares y lapsos académicos UNEG (sin datos nominales) |
| `GET /api/v1/academico/estadisticas/competencias` | **Público** | Estadística agregada de evaluaciones por competencia (sin cédulas ni nombres) |
| `GET /api/v1/academico/estadisticas/rendimiento-evaluaciones` | **Público** | Analítica agregada `JSON_TABLE` por unidad curricular, momento (`inicial`/`procesos`/`integrador`) y tipo |
| `GET /api/v1/academico/estudiantes/{cedula}/kardex` y `/kardex.html` | **`consulta`, `operador_integracion`, `admin`** | Kardex individual UNEG JSON o ficha HTML escapada con Índice Académico (Art. 34) |
| `GET /api/v1/academico/consultas/beneficios` y `/competencias` | **`consulta`, `operador_integracion`, `admin`** | Consultas nominales indexadas (`VIRTUAL` `beneficio_tipo_virtual` y Multivaluado `MEMBER OF`) |
| `GET /api/v1/academico/calificaciones/{id}/historial` | **`consulta`, `operador_integracion`, `admin`** | Historial inmutable de rectificaciones y cierre de `OB` |
| `GET /api/v1/export/acta` (`?asignatura=...&lapso=...&format=json\|xml\|csv`) | **`consulta`, `operador_integracion`, `admin`** | Exportación nominal de acta académica UNEG (XML XSD, JSON o CSV anti-fórmula) |
| `POST /api/v1/ingesta/sincronizar` y `POST /api/v1/ingesta/sincronizar-todo` | `operador_integracion`, `admin` | Sincroniza una fuente o las 4 fuentes en orden topológico (`ext_admision → ext_bienestar → ext_registro → ext_lms`) |
| `POST /api/v1/ingesta/webhook/{fuente}` | `operador_integracion`, `admin` | Ingesta *push* directa de payloads externos (responde `400`/`422` estándar si falla la adaptación crítica) |
| `GET /api/v1/ingesta/lotes` y `/eventos` | `operador_integracion`, `admin` | Monitor de lotes y bitácora de eventos (`integrado`, `advertencia_adaptacion`, `error_adaptacion`, `dependencia_faltante`) |
| `POST /api/v1/import/acta-xml` | `operador_integracion`, `admin` | Importación segura de acta XML externa o UNEG (anti-XXE + adaptación/XSD + Draft 2020-12 + PDO) |
| `POST /api/v1/reportes/archivar` y `GET /api/v1/reportes/{uuid}/descargar` | `operador_integracion`, `admin` | Genera, archiva y descarga reportes desde `ArchiveStorageInterface` |
| `GET/POST/PUT /api/v1/sistemas-fuente`, `/almacenamientos`, `/usuarios` y `GET /api/v1/auditoria` | `admin` | Gestión de fuentes, perfiles de almacenamiento (refs `.env`), usuarios RBAC y bitácora de auditoría |

---

## 5. Topología de Despliegue en Docker Compose y VPS

> **Nota de entorno local vs. VPS:** El desarrollo/ejecución de contenedores (`PHP 8.4-FPM` + `MySQL 8.4 LTS` + un servidor web interno) corre sobre **Docker Compose** (local con Docker Desktop o directamente en el VPS Linux), evitando inconsistencias con versiones locales de PHP CLI sin extensiones.

1. **Caddy central del VPS**: el Caddy ya existente termina TLS para el dominio elegido, sirve el host público y enruta `bd2.gaboggamer.online` a `bd2-web:80` por la red Docker externa `proxy`. El stack BD2 no levanta un segundo Caddy ni publica puertos propios al host.
2. **`web` (Nginx interno)**: sirve la SPA React compilada y deriva `/api/v1/*` y `/mock/*` a PHP-FPM por la red interna del stack.
3. **`api` (PHP 8.4-FPM)**: ejecuta Slim 4 + `schemas/` + `MockSources`, con extensiones `pdo_mysql`, `dom`, `libxml`, `fileinfo`, `json`, `mbstring` y volumen persistente montado en `/mnt/acervo-archivos` para `local_mount`.
4. **`db` (MySQL 8.4 LTS)**: permanece en una red Docker interna sin exposición pública del puerto `3306` y con volumen persistente InnoDB.

### Estrategia de Respaldos
- **Antes de cada actualización**: un respaldo consistente de MySQL (`mysqldump --single-transaction --routines --triggers`) y un archivo del volumen de archivos, ambos verificados con SHA-256.
- El único respaldo vigente se conserva si la actualización falla y se reemplaza antes del siguiente cambio exitoso.
- **Almacenamiento desacoplado**: la integridad de archivos se verifica con `checksum_sha256` guardado en `ingesta_lotes` y `reportes_archivados`.
