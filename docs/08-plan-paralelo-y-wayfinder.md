# 08 — Plan de Trabajo en Paralelo y Mapa Wayfinder (`docs/` + GitHub Issues)

Este documento traduce el roadmap secuencial de [docs/07-roadmap-y-guardrails-agenticos.md](07-roadmap-y-guardrails-agenticos.md) en un **grafo dirigido de ejecución paralela (DAG)** gestionado mediante **Wayfinder** sobre GitHub Issues (`GGabrielDev/bd2-proyecto2-integracion-academica`), permitiendo que varios integrantes o agentes trabajen simultáneamente con mínimas colisiones de archivos.

- **Mapa maestro en GitHub (`wayfinder:map`):** [Mapa de Integración Académica UNEG — Ejecución Paralela y Despliegue (#1)](https://github.com/GGabrielDev/bd2-proyecto2-integracion-academica/issues/1)
- **Reglas de creación, protección y despliegue de ramas:** [docs/09-flujo-ramas-y-despliegue.md](09-flujo-ramas-y-despliegue.md)
- **Tracker y etiquetas configuradas:** [docs/agents/issue-tracker.md](agents/issue-tracker.md) y [docs/agents/triage-labels.md](agents/triage-labels.md)

---

## 1. Grafo de Dependencias y Olas Paralelas

```mermaid
flowchart LR
    subgraph W1["Ola 1 — Frontera Inicial (5 carriles paralelos, 0 bloqueadores)"]
        T2["#2 Schemas Draft 2020-12, XSD y Fixtures"]
        T3["#3 Docker Compose, DDL MySQL 8.4 y Seeds"]
        T4["#4 Esqueleto Backend Slim 4 + Domain"]
        T5["#5 Esqueleto Frontend React/TS + Vistas Públicas"]
        T6["#6 Grilling: Dominio TLS, Acervo y VPS"]
    end

    subgraph W2["Ola 2 — Núcleo Técnico en Paralelo (5 carriles independientes)"]
        T7["#7 Simulador Externo MockSources (JSON/XML)"]
        T8["#8 Adaptadores ext_*, Normativa UNEG y Validador (TDD)"]
        T9["#9 XML/XSD Anti-XXE, Transformadores y Auth/RBAC (TDD)"]
        T10["#10 Drivers ArchiveStorageInterface y MIME/SHA-256 (TDD)"]
        T11["#11 Repositorios PDO, Source of Truth y SQL+JSON EXPLAIN (TDD)"]
    end

    subgraph W3["Ola 3 — Convergencia API y Frontend Autenticado"]
        T12["#12 Orquestación Ingesta HTTP y API /api/v1 (TDD)"]
        T13["#13 Frontend Autenticado: Kardex, Ingesta y XML"]
    end

    subgraph W4["Ola 4 — Cierre E2E, Smoke Tests y Producción"]
        T14["#14 Smoke Tests, E2E Playwright, VPS TLS y Evidencias A–H"]
    end

    T2 --> T7
    T4 --> T7
    T2 --> T8
    T4 --> T8
    T2 --> T9
    T4 --> T9
    T3 --> T10
    T4 --> T10
    T3 --> T11
    T4 --> T11

    T7 --> T12
    T8 --> T12
    T9 --> T12
    T10 --> T12
    T11 --> T12

    T5 --> T13
    T12 --> T13

    T6 --> T14
    T12 --> T14
    T13 --> T14
```

### Lectura rápida de paralelismo máximo
- **Desde el día 1 (Ola 1):** hasta **5 personas/agentes** pueden trabajar simultáneamente en `#2`, `#3`, `#4`, `#5` y `#6` sin tocar ningún archivo compartido.
- **Tras cerrar `#2`, `#3` y `#4` (Ola 2):** hasta **5 carriles backend/BD/storage** (`#7`, `#8`, `#9`, `#10`, `#11`) avanzan en paralelo porque `#4` deja modularizada la configuración de rutas y contenedor DI y cada carril posee subdirectorios exclusivos.
- **Durante Olas 1 y 2:** el carril frontend (`#5`) avanza de forma independiente contra el contrato REST documentado en [docs/05-arquitectura-y-despliegue.md](05-arquitectura-y-despliegue.md).

---

## 2. Matriz de Propiedad de Directorios (Cero Conflictos de Merge)

Ningún ticket debe editar archivos fuera de su frontera asignada sin coordinación previa en PR dedicado:

| Ticket | Rama Sugerida | Directorios / Archivos Exclusivos | Directorios Prohibidos (Otros Carriles) |
| :--- | :--- | :--- | :--- |
| **`#2`** | `feat/gh-2-schemas-y-fixtures` | `schemas/**`, `tests/Fixtures/**` | `backend/`, `database/`, `deploy/`, `frontend/` |
| **`#3`** | `feat/gh-3-docker-mysql-ddl` | `deploy/**`, `database/**`, `.env.example`, `storage/archives/.gitkeep` | `schemas/`, `frontend/`, `backend/src/` |
| **`#4`** | `feat/gh-4-skeleton-slim-domain` | `backend/composer.json`, `backend/phpunit.xml`, `backend/public/index.php`, `backend/config/**`, `backend/src/Domain/**`, `backend/src/Infrastructure/Database/PdoFactory.php`, `backend/src/Http/ErrorHandler.php` | `schemas/`, `database/`, `deploy/`, `frontend/` |
| **`#5`** | `feat/gh-5-frontend-publico` | `frontend/package.json`, `frontend/vite.config.ts`, `frontend/tsconfig.json`, `frontend/index.html`, `frontend/src/api/**`, `frontend/src/pages/public/**` | `backend/`, `database/`, `schemas/`, `deploy/` |
| **`#6`** | `docs/gh-6-decisiones-vps` | Solo resolución HITL en GitHub `#6` (y actualización acotada de `.env.example` o `docs/adr/` si aplica) | `backend/src/`, `frontend/src/`, `schemas/` |
| **`#7`** | `feat/gh-7-mock-sources` | `backend/src/MockSources/**`, `backend/config/routes/mock.php`, `tests/Unit/MockSources/**` | `backend/src/Application/`, `backend/src/Infrastructure/`, `schemas/`, `frontend/` |
| **`#8`** | `feat/gh-8-adaptadores-uneg` | `backend/src/Application/Adapters/**`, `backend/src/Application/DomainRules/**`, `backend/src/Infrastructure/Validation/**`, `tests/Unit/{Schemas,Adapters,Domain}/**` | `backend/src/MockSources/`, `backend/src/Infrastructure/{Persistence,Storage}/`, `frontend/` |
| **`#9`** | `feat/gh-9-xml-seguridad-auth` | `backend/src/Infrastructure/Xml/**`, `backend/src/Application/Transformers/**`, `backend/src/Http/{Security,Middleware}/**`, `tests/Unit/{Xml,Transformers,Security}/**` | `backend/src/Application/Adapters/`, `backend/src/Infrastructure/Persistence/`, `frontend/` |
| **`#10`** | `feat/gh-10-archive-storage` | `backend/src/Infrastructure/Storage/**`, `tests/{Unit,Integration}/Storage/**` | `backend/src/Infrastructure/Persistence/`, `backend/src/Application/Adapters/`, `frontend/` |
| **`#11`** | `feat/gh-11-repositorios-pdo` | `backend/src/Infrastructure/Persistence/**`, `tests/Integration/Persistence/**` | `backend/src/MockSources/`, `backend/src/Application/Adapters/`, `backend/src/Infrastructure/Storage/`, `frontend/` |
| **`#12`** | `feat/gh-12-api-usecases` | `backend/src/Infrastructure/Http/HttpSourceClient.php`, `backend/src/Application/UseCases/**`, `backend/src/Http/Controllers/**`, `backend/config/routes/api_*.php`, `tests/Integration/Http/**` | `frontend/`, `deploy/` |
| **`#13`** | `feat/gh-13-frontend-autenticado` | `frontend/src/pages/{auth,academic,integration,admin}/**`, `frontend/src/App.tsx` | `backend/`, `database/`, `schemas/`, `deploy/` |
| **`#14`** | `feat/gh-14-e2e-smoke-vps` | `tests/Smoke/**`, `tests/Acceptance/**`, ajustes finales en `deploy/` y documento de cierre A–H en `docs/` | — *(convergencia final)* |

---

## 3. Catálogo de Tickets Wayfinder, Bloqueos y Presupuestos TDD

Todas las cifras de pruebas mantienen exactamente el presupuesto mínimo de **164 verificaciones** definido en [docs/06-estrategia-tdd-y-pruebas.md](06-estrategia-tdd-y-pruebas.md).

### Ola 1 — Frontera Inicial (Arranque inmediato en paralelo)

| Issue | Título | Tipo | Bloqueado por | Entregable Verificable (DoD) |
| :--- | :--- | :---: | :---: | :--- |
| [**#2**](https://github.com/GGabrielDev/bd2-proyecto2-integracion-academica/issues/2) | Contratos JSON Schema Draft 2020-12, XSD y Fixtures de Prueba | `wayfinder:task` *(AFK)* | Ninguno | `schemas/{common,canonical,sources,xml}` + `tests/Fixtures/` completos (válidos, renombrados, límite, XXE/SQLi/XSS/CSV). |
| [**#3**](https://github.com/GGabrielDev/bd2-proyecto2-integracion-academica/issues/3) | Infraestructura Docker Compose, DDL MySQL 8.4 y Seeds Base | `wayfinder:task` *(AFK)* | Ninguno | `deploy/` levanta `db`+`api`+`proxy`; DDL de 13 tablas (`cedula`, 10 estatus CACE, `VIRTUAL`, multivaluado, `FULLTEXT`) + seeds ejecutan en MySQL 8.4 real. |
| [**#4**](https://github.com/GGabrielDev/bd2-proyecto2-integracion-academica/issues/4) | Esqueleto Backend Slim 4, Interfaces Domain y Política de Errores | `wayfinder:task` *(AFK)* | Ninguno | `composer install` + PHPUnit 11 `<5s`, interfaces `Domain/` desacopladas, `PdoFactory` endurecido, `ErrorHandler` JSON estándar y carga modular de rutas. |
| [**#5**](https://github.com/GGabrielDev/bd2-proyecto2-integracion-academica/issues/5) | Esqueleto Frontend React/TS y Vistas Públicas Base | `wayfinder:task` *(AFK)* | Ninguno | SPA Vite React+TS, cliente `/api/v1` tipado, catálogo `FULLTEXT` y tablero agregado público sin datos nominales ni `dangerouslySetInnerHTML`. |
| [**#6**](https://github.com/GGabrielDev/bd2-proyecto2-integracion-academica/issues/6) | Definir Dominio TLS, Perfil de Acervo y Despliegue VPS | `wayfinder:grilling` *(HITL)* | Ninguno | Decisión cerrada con el equipo sobre dominio DNS/Caddy TLS, driver productivo (`local_mount` vs remoto), política de preview vs `main` y reglas de protección GitHub. |

### Ola 2 — Núcleo Técnico en Paralelo (TDD Backend y Persistencia)

| Issue | Título | Tipo | Bloqueado por | Presupuesto TDD y DoD |
| :--- | :--- | :---: | :---: | :--- |
| [**#7**](https://github.com/GGabrielDev/bd2-proyecto2-integracion-academica/issues/7) | Simulador Multi-Endpoint de Fuentes Externas (`MockSources` JSON/XML) | `wayfinder:task` *(AFK)* | `#2`, `#4` | Endpoints `/mock/ext-*` JSON (`v1`/`v2`) y XML (`v2`), `?simular_cambio_atributo=1`, `?incluir_rotos=1` y `/api/v1/mock/config` aislados de `Application/`. |
| [**#8**](https://github.com/GGabrielDev/bd2-proyecto2-integracion-academica/issues/8) | Adaptadores Externos, Normativa UNEG y Validador Draft 2020-12 (TDD) | `wayfinder:task` *(AFK)* | `#2`, `#4` | **≥ 58 unitarias** (22 validadores + 20 adaptadores + 16 normativa UNEG Art. 27/34/`OB`/`NP`/`A`/`NA`/SourceOfTruth). Cero fallos silenciosos (`422` en obligatorios, `$.ext` + log en opcionales). |
| [**#9**](https://github.com/GGabrielDev/bd2-proyecto2-integracion-academica/issues/9) | Blindaje XML/XSD Anti-XXE, Transformadores y Seguridad Auth/RBAC (TDD) | `wayfinder:task` *(AFK)* | `#2`, `#4` | **≥ 31 unitarias** (10 XSD/XXE + 12 transformadores JSON↔XML/CSV/HTML + 9 Auth `Argon2id`/RBAC/HTML/errores JSON). |
| [**#10**](https://github.com/GGabrielDev/bd2-proyecto2-integracion-academica/issues/10) | Drivers `ArchiveStorageInterface` y Validación MIME/SHA-256 (TDD) | `wayfinder:task` *(AFK)* | `#3`, `#4` | **≥ 11 pruebas** (5 unitarias MIME `finfo`/SHA-256/rechazo secretos planos + 6 integración `LocalMount`, `S3Compatible`, `RemoteHttp` con refs `.env`). |
| [**#11**](https://github.com/GGabrielDev/bd2-proyecto2-integracion-academica/issues/11) | Repositorios PDO, Reconciliación *Source of Truth* y Consultas SQL+JSON (TDD) | `wayfinder:task` *(AFK)* | `#3`, `#4` | **≥ 32 integración MySQL 8.4** (8 DDL + 14 PDO UPSERT `cedula`/`ext_bienestar`/`dependencia_faltante`/historial + 10 consultas con aserciones `EXPLAIN FORMAT=JSON`). |

### Olas 3 y 4 — Integración End-to-End, Frontend Completo y Producción

| Issue | Título | Tipo | Bloqueado por | Presupuesto TDD y DoD |
| :--- | :--- | :---: | :---: | :--- |
| [**#12**](https://github.com/GGabrielDev/bd2-proyecto2-integracion-academica/issues/12) | Orquestación de Ingesta HTTP y Endpoints API REST `/api/v1` (TDD) | `wayfinder:task` *(AFK)* | `#7`, `#8`, `#9`, `#10`, `#11` | **≥ 14 integración Slim in-process** contra MySQL 8.4 real (`HttpSourceClient`, `SyncAllSources`, privacidad `401` Kardex vs `200` público, XML, `422` estándar). Completa **52 pruebas Nivel 2**. |
| [**#13**](https://github.com/GGabrielDev/bd2-proyecto2-integracion-academica/issues/13) | Frontend Autenticado: Login RBAC, Kardex UNEG, Monitor de Ingesta y XML | `wayfinder:task` *(AFK)* | `#5`, `#12` | Pantallas autenticadas RBAC, Kardex por `cedula` Art. 34, panel de sincronización, monitor de errores con toggle `/mock/config` e import/export XML. `tsc --noEmit` + `vite build` limpios. |
| [**#14**](https://github.com/GGabrielDev/bd2-proyecto2-integracion-academica/issues/14) | Smoke Tests, Aceptación Playwright E2E y Despliegue VPS con Evidencias A–H | `wayfinder:task` *(AFK/HITL)* | `#6`, `#12`, `#13` | **≥ 8 Smoke Tests (`<30s`)** + **≥ 10 escenarios Playwright/API E2E** + despliegue HTTPS Caddy TLS en VPS desde `main` + evidencias finales A–H. |

---

## 4. Instrucciones Operativas para Tomar un Ticket (Humanos y Agentes)

Antes de empezar una sesión, consulta la **frontera abierta** (tickets sin asignado y con `blocked_by == 0`) y reclama exactamente un ticket:

### Consultar la frontera en Linux / macOS / Git Bash
```bash
gh api --paginate repos/GGabrielDev/bd2-proyecto2-integracion-academica/issues/1/sub_issues \
  --jq '.[] | select(.state == "open" and (.assignees | length) == 0 and .issue_dependencies_summary.blocked_by == 0) | "#\(.number) \(.title)"'
```

### Consultar la frontera en Windows PowerShell
```powershell
$subs = gh api --paginate repos/GGabrielDev/bd2-proyecto2-integracion-academica/issues/1/sub_issues | ConvertFrom-Json
$subs | Where-Object { $_.state -eq 'open' -and $_.assignees.Count -eq 0 -and $_.issue_dependencies_summary.blocked_by -eq 0 } | ForEach-Object { "#$($_.number) $($_.title)" }
```

### Ciclo de vida de la sesión sobre un ticket `#N`
1. **Reclamar en GitHub primero:** `gh issue edit <N> --add-assignee @me`
2. **Crear rama según reglas:** seguir [docs/09-flujo-ramas-y-despliegue.md](09-flujo-ramas-y-despliegue.md) (ej. `git checkout -b feat/gh-<N>-<slug>` desde `main` actualizado).
3. **Ejecutar en TDD:** leer las secciones aplicables de `docs/01`–`06` y respetar exclusivamente el alcance de directorios del ticket.
4. **Abrir PR y cerrar:** tras pasar los checks locales, abrir PR referenciando `Closes #<N>`. Al fusionarse en `main`, publicar el resumen de resolución en `#N`, cerrar `#N` si no se autocerró, y añadir una línea en `## Decisions so far` del mapa `#1`.
