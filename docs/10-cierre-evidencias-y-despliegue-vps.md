# 10 — Cierre de Proyecto, Evidencias A–H y Checklist de Despliegue VPS

Documento de cierre técnico del **Hub de Integración Académica UNEG (Equipo 3 / BD2 Proyecto 2)** correspondiente al **Issue #14**. Consolida la arquitectura de los 4 niveles de prueba (**253 verificaciones automatizadas** sobre un presupuesto mínimo de **164**), la matriz de evidencias de los **Requisitos Técnicos Comunes A–H** y **Evolución de Contratos**, y el protocolo verificable de **despliegue en VPS con Caddy TLS automático, respaldo MySQL 8.4 y Acervo desacoplado**.

---

## 1. Resumen de los 4 Niveles de Prueba (Presupuesto ≥ 164 → 253 Estructuradas)

| Nivel | Suite / Ubicación | Presupuesto Mínimo (`docs/06`) | Implementadas en Repo | Tecnología y Alcance | Estado de Verificación |
| :---: | :--- | :---: | :---: | :--- | :--- |
| **1. Unitarias** | `tests/Unit/**` | **94** | **178** *(984 aserciones)* | PHPUnit 11 en memoria (sin BD ni red): adaptadores `ext_*` JSON/XML, normativa UNEG Art. 27/34/`OB`/`NP`/`A`/`NA`, validadores Draft 2020-12, anti-XXE/XSD, transformadores JSON↔XML/CSV/HTML, `ArchiveContentGuard`/`.env`, Argon2id/RBAC/ErrorHandler y `MockSources`. | **Ejecutado y aprobado localmente** (`178/178` con PHP 8.6 + extensiones). |
| **2. Integración** | `tests/Integration/**` | **52** | **55** | PHPUnit 11 contra MySQL 8.4 LTS real + Slim 4 in-process + disco temporal: 8 DDL/constraints (`SchemaConstraintsIntegrationTest`), 14 repositorios PDO + *Source of Truth* + `calificacion_historial` (`PdoRepositoriesIntegrationTest`), 10 consultas SQL+JSON + `EXPLAIN FORMAT=JSON` (`SqlJsonQueriesIntegrationTest`), 9 drivers `ArchiveStorage` (`LocalMount`, `S3Compatible`, `RemoteHttp`) y 14 endpoints HTTP Slim 4 (`HttpApiIntegrationTest`). | **55 descubiertas en PHPUnit**; 9 unit/mock-HTTP ejecutables sin MySQL y 46 pendientes de corrida en vivo sobre `deploy/docker-compose.test.yml` (MySQL 8.4). |
| **3. Smoke Tests** | `tests/Smoke/run_smoke.php` | **8** | **10** | Script PHP 8.4 sin dependencias externas (`<30s`): `/api/v1/health`, 5 endpoints `/mock/ext-*` JSON/XML, SPA `200`, catálogo `FULLTEXT` y lapsos `200`, estadísticas agregadas `200`, Kardex anónimo `401`, sync/mock anónimo `401`, login + export XML `<actaAcademica>` `200`, `X-Content-Type-Options: nosniff` y presupuesto `<30s`. | **Sintaxis verificada (`php -l`)**; ejecución HTTP en vivo pendiente sobre Docker Compose / VPS. |
| **4. Aceptación / E2E** | `tests/Acceptance/e2e/hub-academico.spec.ts` | **10** | **10** *(6V / 3I / 1L)* | Playwright + API sobre stack Docker Compose completo (`Caddy` + `React/TS` + `Slim 4` + `MySQL 8.4`): portal público/privacidad 401, sync ordenada 4 fuentes, toggle cambio atributo `422` sin corrupción BD, login + Kardex `cedula` Art. 34, consultas `VIRTUAL`/`MEMBER OF`/export, frontera RBAC `403`, transición `OB → definitiva`, importación XML UNEG/externo, bloqueo XXE/Billion Laughs `400` y archivado SHA-256 + refs `.env`. | **Implementado sin secretos**; corrida en vivo pendiente sobre Docker Compose / VPS. |
| **TOTAL** | **Niveles 1–4** | **164** | **253** | Cobertura integral Backend, MySQL 8.4, Caddy/TLS, React/TS y seguridad. | — |

### Desglose Verificado de Casos en `tests/Unit/` (178) y `tests/Integration/` (55)

- **Nivel 1 (`tests/Unit/`, 178 casos en PHPUnit):**
  - `Adapters/ExternalAdaptersTest.php` (23 métodos / casos con proveedores de datos)
  - `Schemas/CanonicalSchemaValidatorTest.php` (25)
  - `Domain/UnegDomainRulesTest.php` (17) + `Domain/DomainContractsTest.php` (9)
  - `Xml/HardenedXmlParserTest.php` (10)
  - `Transformers/JsonXmlActaTransformerTest.php` (6) + `CsvFormulaSafeExporterTest.php` (4) + `KardexHtmlRendererTest.php` (2)
  - `MockSources/MockConfigEndpointTest.php` (5) + `MockExternalJsonSourcesTest.php` (4) + `MockExtLmsSourcesTest.php` (5)
  - `Security/AuthRbacRateLimitMiddlewareTest.php` (6) + `PasswordHasherAndCookieTest.php` (4)
  - `Storage/ArchiveContentGuardTest.php` (5) + `ArchiveStorageFactoryUnitTest.php` (3) + `EnvSecretResolverTest.php` (3)
  - `Http/ErrorHandlerTest.php` (6) + `Http/HealthEndpointTest.php` (3) + `Infrastructure/PdoFactoryTest.php` (4)
- **Nivel 2 (`tests/Integration/`, 55 casos en PHPUnit):**
  - `Persistence/SchemaConstraintsIntegrationTest.php` (8)
  - `Persistence/PdoRepositoriesIntegrationTest.php` (14)
  - `Persistence/SqlJsonQueriesIntegrationTest.php` (10)
  - `Storage/ArchiveStorageFactoryIntegrationTest.php` (2) + `LocalMountArchiveStorageTest.php` (3) + `RemoteHttpArchiveStorageTest.php` (2) + `S3CompatibleArchiveStorageTest.php` (2)
  - `Http/HttpApiIntegrationTest.php` (14)

---

## 2. Matriz de Evidencias Finales — Requisitos Técnicos Comunes (A–H)

| Req. | Criterio Evaluado | Evidencia Concreta en el Repositorio | Verificación Automatizada |
| :---: | :--- | :--- | :--- |
| **A** | **Modelo semiestructurado JSON** (jerarquía, tipos, ejemplos válidos externos vs. destino UNEG) | - Contratos canónicos UNEG: `schemas/canonical/estudiante-perfil.schema.json`, `calificacion-detalle.schema.json`, `reporte-kardex.schema.json`, `schemas/common/{ext,evaluacion-item}.schema.json`.<br>- Payloads heterogéneos externos (4 fuentes) y canónicos: `tests/Fixtures/valid/{ext_admision-v1,ext_bienestar-v1,ext_registro-v1,ext_lms-v1,ext_lms-v2,canonical-*}.json`.<br>- Simulador multi-endpoint en `backend/src/MockSources/`. | `CanonicalSchemaValidatorTest`, `MockExternalJsonSourcesTest`, `MockExtLmsSourcesTest`. |
| **B** | **Validación con JSON Schema (Draft 2020-12) y XSD 1.0** (válidos e inválidos) | - Validador local sin tráfico de red: `backend/src/Infrastructure/Validation/OpisJsonSchemaValidator.php`.<br>- XSD 1.0 institucional: `schemas/xml/acta-academica.xsd` y parser `backend/src/Infrastructure/Xml/HardenedXmlParser.php`.<br>- Fixtures inválidos: `tests/Fixtures/invalid/*.{json,xml}`. | `CanonicalSchemaValidatorTest` (25 casos) y `HardenedXmlParserTest` (10 casos). |
| **C** | **Procesamiento propio en PHP** (adaptadores, escalas, opcionales y errores sin silencio) | - Adaptadores propios: `ExtAdmisionAdapter`, `ExtBienestarAdapter`, `ExtRegistroAdapter`, `ExtLmsJsonAdapter`, `ExtLmsXmlAdapter` en `backend/src/Application/Adapters/`.<br>- Normativa UNEG Art. 27/34 y `OB`/`NP`/`A`/`NA`: `UnegGradeConverter.php` y `SourceOfTruthPolicy.php`.<br>- Opcionales desconocidos → `advertencia_adaptacion` + `$.ext`; obligatorios faltantes/renombrados → `AdaptationException` (`422` estándar sin inserción en BD). | `ExternalAdaptersTest`, `UnegDomainRulesTest`, `E2E-03` (`simular_cambio_atributo`). |
| **D** | **Script SQL e integración híbrida relacional + JSON en MySQL 8.4 LTS** | - DDL destino UNEG (13 tablas): `database/migrations/001_schema_uneg.sql` (`cedula UNIQUE`, 10 estatus CACE, escala `1..10` + `OB`/`NP`/`A`/`NA`, talleres `0 UC`, `VIRTUAL` `beneficio_tipo_virtual` / `modalidad_eval_virtual`, índice multivaluado `idx_calif_competencias`, `FULLTEXT`, `CHECK` constraints, `calificacion_historial`).<br>- Seeds idempotentes: `database/seeds/001_seed_uneg.sql`.<br>- Persistencia PDO nativa: `PdoIngestionRepository.php`. | `SchemaConstraintsIntegrationTest` (8) y `PdoRepositoriesIntegrationTest` (14). |
| **E** | **Mínimo 3 consultas útiles incluyendo semiestructurado + `EXPLAIN`** | - 6 consultas implementadas en `backend/src/Infrastructure/Persistence/PdoAcademicQueryRepository.php` con listas blancas estrictas:<br>  1. Kardex UNEG por `cedula` + Índice Art. 34 (`uq_estudiantes_cedula`)<br>  2. Filtro de beneficios BSEUNEG sobre columna `VIRTUAL` (`idx_estudiantes_beneficio`)<br>  3. Búsqueda de competencias con `MEMBER OF` sobre índice multivaluado (`idx_calif_competencias`)<br>  4. Catálogo curricular `FULLTEXT` (`ftx_asignaturas_texto`)<br>  5. Analítica agregada `JSON_TABLE` sobre `$.evaluaciones[*]`<br>  6. Reporte operativo agrupado de `ingesta_lotes`/`ingesta_eventos`. | `SqlJsonQueriesIntegrationTest` (10 casos con `ANALYZE TABLE` + aserciones `EXPLAIN FORMAT=JSON`), `SMOKE-04`, `SMOKE-05`, `E2E-04`, `E2E-05`. |
| **F** | **Transformación / intercambio bidireccional JSON ↔ XML + CSV + HTML** | - `JsonXmlActaTransformer.php` (round-trip JSON ↔ `<actaAcademica>` validado contra XSD 1.0).<br>- `ExtLmsXmlAdapter.php` (adaptación de XML externo `<externalAcademicReport>` a UNEG).<br>- `CsvFormulaSafeExporter.php` (neutralización anti-fórmula `=`, `+`, `-`, `@`) y `KardexHtmlRenderer.php`.<br>- Casos de uso: `ExportActaUseCase.php` e `ImportActaXmlUseCase.php`. | `JsonXmlActaTransformerTest`, `CsvFormulaSafeExporterTest`, `KardexHtmlRendererTest`, `SMOKE-08`, `E2E-07`, `E2E-08`. |
| **G** | **Seguridad integral y manejo uniforme de errores** | - PDO nativo sin ORM (`ATTR_EMULATE_PREPARES => false`, `MYSQL_ATTR_MULTI_STATEMENTS => false`) en `PdoFactory.php` y `AbstractPdoRepository.php`.<br>- Anti-XXE / Billion Laughs / límite 2 MiB y profundidad ≤ 25 (`LIBXML_NONET \| LIBXML_COMPACT`, bloqueo `<!DOCTYPE`/`<!ENTITY`) en `HardenedXmlParser.php`.<br>- Escapado HTML (`htmlspecialchars` + CSP `default-src 'none'` + `X-Content-Type-Options: nosniff`), cero `dangerouslySetInnerHTML` en `frontend/src/`.<br>- Auth `PASSWORD_ARGON2ID`, cookie `HttpOnly; SameSite=Lax`, RBAC 3 roles, rate limiting `429`, privacidad Kardex (`401` anónimo), `ArchiveStorageInterface` con `finfo` + `SHA-256` y referencias `.env` sin secretos planos en BD. | `AuthRbacRateLimitMiddlewareTest`, `PasswordHasherAndCookieTest`, `ArchiveContentGuardTest`, `EnvSecretResolverTest`, `ErrorHandlerTest`, `HttpApiIntegrationTest`, `SMOKE-06`, `SMOKE-07`, `SMOKE-09`, `E2E-06`, `E2E-09`, `E2E-10`. |
| **H + TDD** | **Casos válidos, inválidos, límite, evolución de contratos y 4 niveles** | - Taxonomía completa de fixtures en `tests/Fixtures/{valid,invalid,boundary,evolution,hostile}/`.<br>- Flujo demostrable de cambio silencioso de atributo (`?simular_cambio_atributo=1` y `POST /api/v1/mock/config`) con detección `422` + bitácora sin corrupción de MySQL. | **253 verificaciones automatizadas** en `tests/{Unit,Integration,Smoke,Acceptance}/`. |

---

## 3. Checklist de Despliegue y Validación Post-Deploy en VPS (Exclusivo desde `main`)

> **Regla inviolable (`docs/09-flujo-ramas-y-despliegue.md`):** El despliegue productivo al VPS se ejecuta **exclusivamente desde la rama `main`** (o tag anotado `vX.Y.Z` sobre `main`) tras aprobar e integrar todos los Pull Requests en `dev` → `main`.

### Fase A — Pre-Despliegue, Secretos `.env` y Respaldo MySQL 8.4

> Referencia operativa detallada y ADR de decisiones VPS (Issue #6): [`deploy/README.md`](../deploy/README.md) y [`docs/adr/0001-despliegue-vps-bd2.md`](adr/0001-despliegue-vps-bd2.md).

- [ ] Confirmar repositorio limpio en `main` (`git checkout main && git pull --ff-only origin main`) y registrar SHA del commit desplegado.
- [ ] Verificar `.env` productivo en el VPS (`/home/gabogg/docker/bd2/.env`, plantilla [`deploy/.env.example`](../deploy/.env.example); nunca versionado en Git; permisos `chmod 600 .env`):
  - `APP_ENV=production` y `APP_DEBUG=false`.
  - `APP_DOMAIN=<dominio-publico-vps>` (ej. `bd2.gaboggamer.online`) y `APP_PUBLIC_BASE_URL=https://<dominio-publico-vps>`.
  - `EXTERNAL_API_BASE_URL=http://web`.
  - `SESSION_COOKIE_SECURE=true` y `SESSION_SECRET` generado aleatoriamente (`openssl rand -hex 32`).
  - Claves fuertes únicas para `DB_PASSWORD`, `DB_ROOT_PASSWORD` y tokens de fuentes externas (`SOURCE_*_TOKEN`).
  - Perfil de almacenamiento (`ARCHIVE_DEFAULT_DRIVER=local_mount` con volumen persistente `bd2_archive_data` montado en `/mnt/acervo-archivos` fuera de `public/`, o variables `ARCHIVE_S3_*` / `ARCHIVE_REMOTE_HTTP_*` si se usa driver remoto).
- [ ] Provisionar el usuario administrador inicial en producción con `php /var/www/html/backend/bin/bootstrap_admin.php` usando `BOOTSTRAP_ADMIN_EMAIL`, `BOOTSTRAP_ADMIN_PASSWORD` (≥ 12 caracteres) y `BOOTSTRAP_ADMIN_NAME` en `.env` (los usuarios semilla de `database/seeds/002_seed_dev_users.sql` son exclusivos para dev/test y no se cargan en `deploy/docker-compose.yml`).
- [ ] **Respaldo previo obligatorio único y verificado con SHA-256** de MySQL (`bd2_mysql_data`) y acervo (`bd2_archive_data`) siguiendo el procedimiento de [`deploy/README.md`](../deploy/README.md#2-crear-el-%C3%BAnico-respaldo-previo) (conservado intacto ante fallo para rollback).

### Fase B — Construcción Docker Compose, Red `proxy` y Verificación Caddy TLS

- [ ] Confirmar que la red externa `proxy` existe y que el Caddy central del VPS incluye el bloque de [`deploy/caddy/Caddyfile`](../deploy/caddy/Caddyfile) apuntando a `bd2-web:80`.
- [ ] Construir y levantar el stack productivo (`deploy/web/Dockerfile` compila la SPA React/TS dentro de la imagen `bd2-web`, y `deploy/php/Dockerfile` empaqueta `backend/` + `schemas/` en `bd2-api`):
  ```bash
  export PROJECT_DIR=/home/gabogg/Proyects/bd2-proyecto2-integracion-academica
  export DEPLOY_DIR=/home/gabogg/docker/bd2
  docker compose --env-file "$DEPLOY_DIR/.env" -f "$PROJECT_DIR/deploy/docker-compose.yml" config --quiet
  docker compose --env-file "$DEPLOY_DIR/.env" -f "$PROJECT_DIR/deploy/docker-compose.yml" up -d --build
  docker compose --env-file "$DEPLOY_DIR/.env" -f "$PROJECT_DIR/deploy/docker-compose.yml" ps
  ```
- [ ] Verificar que **MySQL (`3306`) NO está expuesto** al exterior ni al host y que `web` no publica puertos directos:
  ```bash
  ss -tulpn | grep -E ':(80|443|3306|8081)\b'
  ```
- [ ] Verificar emisión automática de certificado **TLS Let's Encrypt en Caddy** y cabeceras de seguridad:
  ```bash
  curl -sSI "https://${APP_DOMAIN}/api/v1/health"
  ```
  - Confirmar HTTP `200`, certificado TLS válido emitido para `${APP_DOMAIN}`, `X-Content-Type-Options: nosniff`, `X-Frame-Options: SAMEORIGIN`, ausencia de versión de servidor expuesta, y cuerpo JSON `{"status":"ok","checks":{"api":{"status":"ok"},"database":{"status":"ok"},"storage":{"status":"ok"}}}`.

### Fase C — Ejecución Post-Deploy de los 4 Niveles de Prueba

- [ ] **Nivel 1 (Unitarias, ≥ 94)** + **Nivel 2 (Integración MySQL 8.4 + `EXPLAIN`, ≥ 52)** sobre entorno efímero `deploy/docker-compose.test.yml`:
  ```bash
  docker compose --env-file .env -f deploy/docker-compose.test.yml up -d --build db_test api_test
  docker compose --env-file .env -f deploy/docker-compose.test.yml exec -T api_test \
    php /var/www/html/backend/vendor/bin/phpunit -c /var/www/html/backend/phpunit.xml --testsuite Unit
  docker compose --env-file .env -f deploy/docker-compose.test.yml exec -T api_test \
    php /var/www/html/backend/vendor/bin/phpunit -c /var/www/html/backend/phpunit.xml /var/www/html/tests/Integration
  docker compose --env-file .env -f deploy/docker-compose.test.yml down -v
  ```
- [ ] **Nivel 3 (Smoke Tests Post-Deploy, ≥ 8 checks en `< 30s`)** contra el dominio HTTPS del VPS:
  ```bash
  export SMOKE_BASE_URL="https://${APP_DOMAIN}"
  export SMOKE_AUTH_EMAIL="operador@uneg.local"
  export SMOKE_AUTH_PASSWORD="<clave-operador-del-entorno>"
  php tests/Smoke/run_smoke.php
  ```
- [ ] **Nivel 4 (Aceptación / E2E Playwright + API, ≥ 10 escenarios)** contra entorno Docker Compose de validación (o staging aislado antes de promover):
  ```bash
  cd tests/Acceptance
  npm ci
  npx playwright install chromium
  E2E_BASE_URL="http://localhost" \
  E2E_CONSULTA_EMAIL="consulta@uneg.local" E2E_CONSULTA_PASSWORD="<clave-consulta>" \
  E2E_OPERADOR_EMAIL="operador@uneg.local" E2E_OPERADOR_PASSWORD="<clave-operador>" \
  E2E_ADMIN_EMAIL="admin@uneg.local" E2E_ADMIN_PASSWORD="<clave-admin>" \
  npm test
  ```

### Fase D — Procedimiento de Rollback en Producción

Si algún Smoke Test post-deploy falla o se detecta una regresión en `main`:
1. **Prohibido** usar `git push --force` sobre `main`.
2. Crear rama `fix/gh-revert-<sha>` desde `main`, ejecutar `git revert <commit_sha>` y fusionar vía PR urgente.
3. Si hubo mutación de esquema o datos, restaurar tras confirmación humana explícita el respaldo MySQL (`mysql.sql.gz`) y acervo (`archive-data.tar.gz`) desde `/home/gabogg/backups/bd2/current` conforme a [`deploy/README.md`](../deploy/README.md#fallo-y-rollback).

---

## 4. Plantilla / Registro de Evidencias Post-Deploy (Para Completar en VPS)

> *Nota de transparencia:* Las pruebas Unitarias (`178/178`) y validaciones estáticas de sintaxis se verificaron en este entorno local; la tabla siguiente registra las evidencias finales una vez ejecutado el stack Docker Compose en el VPS con acceso a red/dominio.

| Campo de Evidencia | Valor / Resultado Registrado |
| :--- | :--- |
| **Fecha y Hora UTC del Deploy** | `____-__-__T__:__:__Z` |
| **Commit `main` / Tag Desplegado** | `________________` |
| **Dominio Público HTTPS (Caddy TLS)** | `https://________________` *(Certificado Let's Encrypt: Válido / Emisor: ______)* |
| **Driver de Acervo Activo (`ARCHIVE_DEFAULT_DRIVER`)** | `local_mount (/mnt/acervo-archivos)` / `s3_compatible` / `remote_http` |
| **Respaldo Previo Único (MySQL + Acervo)** | `/home/gabogg/backups/bd2/current/mysql.sql.gz` + `archive-data.tar.gz` + `manifest.txt` *(Tamaño: _____ MB / SHA-256: ____________)* |
| **Nivel 1 — PHPUnit Unitarias (`--testsuite Unit`)** | `178 / 178` *(ejecutado localmente; revalidar en `api_test`: ___ / ___)* |
| **Nivel 2 — PHPUnit Integración MySQL 8.4 + `EXPLAIN`** | `___ / 55` *(Duración: ___ s)* |
| **Nivel 3 — Smoke Tests (`tests/Smoke/run_smoke.php`)** | `___ / 10` *(Duración total: ___ s < 30s)* |
| **Nivel 4 — Aceptación Playwright (`tests/Acceptance/`)** | `___ / 10` *(Chromium E2E + API)* |
| **Verificación Seguridad Puertos (`3306` cerrado, `nosniff`)** | `Confirmado / Pendiente` |
| **Responsable de Validación** | `________________` |
