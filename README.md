# Integración de Información Académica Universitaria — UNEG (Equipo 3 / BD2 Proyecto 2)

> **Estado actual:** Fase 0 — **Diseño Inicial y Guardrails Agénticos** (especificación completa adaptada a los reglamentos de la **Universidad Nacional Experimental de Guayana — UNEG**, formato **API REST / JSON**, persistencia híbrida **MySQL 8.4 LTS**, detección de **cambio de nombre de atributo JSON** sin fallos silenciosos y estrategia **TDD** en 4 niveles antes de iniciar el código).

## 1. Propósito y Contexto Institucional (UNEG)

La **Universidad Nacional Experimental de Guayana (UNEG)** articula su gestión académica entre unidades y sistemas heterogéneos: **CACE — Admisión y Registro** (`cace_admision`), **BSEUNEG — Desarrollo Estudiantil** (`bseuneg`), **CACE — Control de Estudios / Proyectos de Carrera** (`cace_control`) y las plataformas de **Evaluación Docente / LMS** (`lms_evaluacion`). Cada servicio opera con su propia estructura JSON, convenciones de nombres de atributos, escalas de puntaje y ritmo de evolución de contratos.

Este repositorio recoge el **diseño arquitectónico y normativo completo** para **Equipo 3 — Integración de Información Académica** (cubriendo los Requisitos Técnicos Comunes **A–H** de Base de Datos II, las reglas de Pregrado, CIVA-UNEG, Evaluación del Desempeño, BSEUNEG y Postgrado de `reglamentos.pdf`, y el **reto obligatorio de defensa** ante cambios de nombre de atributos en la API REST), preparado para evolucionar hacia un producto funcional de producción en **VPS con Docker Compose y HTTPS/TLS**.

### Objetivos centrales
1. Consumir vía cliente HTTP real en PHP (`HttpSourceClient`) una **API REST simuladora multi-endpoint** (`/mock/cace-admision/v1/...`, `/mock/bseuneg/v1/...`, `/mock/cace-control/v1/...`, `/mock/lms-evaluacion/v1/...` y `/v2/...`), desacoplada mediante configuración (`EXTERNAL_API_BASE_URL`) para conectarse a APIs reales sin tocar el núcleo.
2. **Superar el Reto de Defensa Obligatorio (Cero fallos silenciosos ante cambio de nombre de atributo JSON)**:
   - Aplicar un **pipeline en 3 capas** (*Staging crudo inmutable `payload_raw_json`* → *Adaptadores versionados / alias auditados + `SchemaDriftDetector`* → *Validación JSON Schema Draft 2020-12 / Tolerant Reader (`ext`) / Cuarentena por registro*).
   - Si la API REST renombra un atributo **obligatorio** (ej. `nota_porcentual` → `calificacion_porcentaje`), el detector bloquea la escritura en MySQL, aísla el evento en `cuarentena` con JSON Pointer exacto (`missing_required` + `unexpected_keys`) y emite alerta **RFC 9457**; si renombra o agrega un atributo **opcional**, *Tolerant Reader* lo preserva en `ext` con alerta `drift_advertencia` (nunca descarta en silencio).
   - El simulador incluye un *toggle* en vivo (`?simular_cambio_atributo=1` y control `/mock/config`) para demostrar la detección en tiempo real y recuperar los eventos mediante **adaptador/alias aprobado + `Replay`** desde `payload_raw_json`.
3. Integrar la información en **MySQL 8.4 LTS** combinando columnas relacionales normalizadas (con **`cedula`** como clave natural única transversal del estudiante), columnas `JSON`, reconciliación por **UPSERT idempotente + Precedencia *Source of Truth* + Historial inmutable (`calificacion_historial`)**, columnas **`VIRTUAL` indexadas**, **Índice Multivaluado**, **`FULLTEXT`** y **`JSON_TABLE`**, aplicando las reglas UNEG (escala entera **`1..10`** vía tabla del **Art. 27**, estados **`OB` / `NP` / `A` / `NA`**, talleres `0 UC`, 10 estatus CACE e **Índice Académico Art. 34**).
4. Generar reportes académicos consolidados en **JSON** (Kardex UNEG, rendimiento con `JSON_TABLE`, auditoría de *drift* y cuarentena), intercambio bidireccional **JSON ↔ XML (XSD 1.0)** de actas académicas anti-XXE, exportación **CSV** y ficha/kardex **HTML** escapado, con privacidad por rol (`consulta` autenticado para Kardex por `cedula`) y archivo desacoplado (`ArchiveStorageInterface` con `local_mount` predeterminado y credenciales únicamente por referencias `.env`).
5. Aplicar **TDD-first en Backend y Base de Datos** articulado en **4 niveles de prueba** con presupuestos cuantitativos por módulo.

---

## 2. Alcance: MVP Académico vs. Producto en Producción

| Dimensión | Alcance Base (MVP de Evaluación) | Alcance Objetivo de Producción (VPS + Dominio) |
| :--- | :--- | :--- |
| **Consumo API REST** | Simulador multi-endpoint UNEG (`/mock/*`) consumido por cliente HTTP PHP | Mismo simulador desacoplado en contenedor + sincronización por fuente, sincronización completa ordenada (`cace_admision → bseuneg → cace_control → lms_evaluacion`) e ingesta *push* |
| **Reto Cambio de Atributo (*Drift*)** | Demostración en vivo de detección de atributo renombrado (`v1` alterado vs `v1`/`v2`) sin fallo silencioso | Pipeline 3 capas persistente: `payload_raw_json` (replay), `SchemaDriftDetector`, bloque `ext` (`drift_advertencia`), cuarentena con JSON Pointer, alias explícitos auditados y *Replay* |
| **Dominio y Persistencia UNEG** | Esquema híbrido MySQL (relacional + JSON) con `cedula` única y escala `1..10` | MySQL 8.4 LTS con 10 estatus CACE, sedes UNEG, CIVA y Postgrado extensibles, tabla Art. 27 (`1..10` + `OB`/`NP`/`A`/`NA`), Índice Art. 34, *Source of Truth*, `calificacion_historial`, `VIRTUAL`, Índice Multivaluado, `FULLTEXT` y `JSON_TABLE` |
| **Consultas y Reportes** | Consultas académicas + reporte JSON | Estadísticas agregadas y catálogo públicos; Kardex individual por `cedula` protegido con login (`consulta`+), reportes JSON/XML(XSD)/CSV/HTML escapado |
| **Almacenamiento Externo** | Respuestas al vuelo | `ArchiveStorageInterface` (`local_mount` predeterminado en volumen separado + `s3_compatible` y `remote_http` listos) con `SHA-256`, `finfo` y secretos solo en `.env` |
| **Interfaz y Seguridad** | Vistas de consulta y demostración | SPA **React + TypeScript (Vite)** + Auth **Argon2id** + RBAC + errores **RFC 9457** + Caddy TLS en Docker Compose |

El detalle completo de normativa UNEG aplicada, fuentes, roles RBAC e historias de usuario está en [docs/01-alcance-y-dominio.md](docs/01-alcance-y-dominio.md).

---

## 3. Decisiones Arquitectónicas Clave

| Área | Decisión Adoptada | Justificación Resumida |
| :--- | :--- | :--- |
| **Consumo de Fuentes** | **Hub PHP 8.4 Slim 4 + Simulador multi-endpoint UNEG** | Cliente HTTP real (`HttpSourceClient` con `EXTERNAL_API_BASE_URL`) consumiendo `/mock/{cace-admision,bseuneg,cace-control,lms-evaluacion}/...`; migración directa a APIs reales cambiando configuración. |
| **Reto Cambio de Atributo** | **Doble barrera: `Draft 2020-12` + `SchemaDriftDetector` + Cuarentena / `ext` + Alias auditado / *Replay*** | Detecta al instante atributos obligatorios renombrados (cuarentena sin abortar válidos del lote) y opcionales desconocidos (`ext` + `drift_advertencia`), eliminando fallos silenciosos y recuperando vía `payload_raw_json`. |
| **Reconciliación Multi-Fuente** | **UPSERT por `cedula` + *Source of Truth* + `dependencia_faltante` + Historial** | `cedula` como única clave transversal del estudiante (sin `carnet`); `cace_admision` manda en identidad, `bseuneg` enriquece solo `beneficio_socioeconomico`, `cace_control` en unidades curriculares/inscripciones y `lms_evaluacion` en calificaciones; eventos fuera de orden pasan a cuarentena para *replay*. |
| **Modelado y Normativa UNEG** | **Híbrido estricto en MySQL 8.4 LTS** | Reglas oficiales UNEG: escala entera `1..10` (Art. 27, mínima `6`), `OB`/`NP`/`A`/`NA` en talleres `0 UC`, 10 estatus CACE, sedes UNEG, CIVA/Postgrado extensible e Índice Académico Art. 34 incluyendo reprobadas. |
| **Indexación JSON** | **`VIRTUAL` + Índice Multivaluado + `FULLTEXT` + `JSON_TABLE`** | Consultas rápidas por `beneficio_tipo_virtual`, `modalidad_eval_virtual` y arreglo `competencias[]` sin *full table scans*, más desagregación analítica de `evaluaciones[*]` con `JSON_TABLE`. |
| **Validación JSON** | **JSON Schema Draft 2020-12 modular (`opis/json-schema`)** | Valida contratos por fuente/versión y modelos canónicos/reportes sin tráfico de red; MySQL refuerza con guardas `CHECK`. |
| **Privacidad, XML y Archivado** | **RBAC estricto + XML/XSD anti-XXE + `ArchiveStorageInterface`** | Catálogo y estadísticas agregadas públicas; Kardex individual por `cedula` exige login (`consulta`+); `local_mount` predeterminado (`/mnt/acervo-archivos`), `s3_compatible`/`remote_http` listos y credenciales referenciadas en `.env`. |
| **Estrategia de Calidad** | **TDD-first Backend/BD en 4 niveles** | PHPUnit 11 (Unitarias + Integración MySQL 8.4 real con `EXPLAIN`), Smoke Tests (`<30s`) y Aceptación API/Playwright en flujos críticos (incluyendo renombre de atributo y *replay*). |

---

## 4. Arquitectura de Alto Nivel

```mermaid
flowchart LR
    Sim["Simulador REST UNEG (cace_admision, bseuneg, cace_control, lms_evaluacion v1/v2 + toggle cambio atributo)"] -->|"HTTP GET / JSON"| Client["Cliente HTTP + Pipeline 3 Capas (PHP 8.4 Slim 4)"]
    Client -->|"1. Guarda crudo"| DB["MySQL 8.4 LTS (Staging + Modelo Híbrido UNEG + Historial)"]
    Client -->|"2. Adaptador / Alias + Draft 2020-12 + SchemaDriftDetector"| Trans["Tolerant Reader (ext) o Cuarentena (Renombre / Dependencia)"]
    Trans -->|"3. UPSERT + Source of Truth"| DB
    Client -->|"Snapshots y Reportes (SHA-256)"| Arch["ArchiveStorageInterface (local_mount por defecto, S3/RemoteHTTP)"]
    User["Navegador / Cliente API"] -->|HTTPS TLS| Proxy["Caddy (SPA React + Proxy /api)"]
    Proxy -->|"Archivos estáticos SPA"| SPA["Frontend React + TypeScript"]
    Proxy -->|"/api/v1/*"| API["API Consultas, Kardex Protegido, Reportes JSON y XML/XSD (Slim 4 + PDO)"]
    API <-->|"PDO Prepared"| DB
    API <-->|"Lectura/Descarga"| Arch
```

---

## 5. Matriz de Trazabilidad — Requisitos Técnicos Comunes (A–H) y Reto de Defensa

| Req. | Enunciado Resumido | Documento de Especificación | Mecanismo de Implementación y Verificación |
| :--- | :--- | :--- | :--- |
| **A** | Modelo semiestructurado JSON con ejemplos válidos, jerarquía, atributos y tipos | [docs/03-documento-json-y-validacion.md](docs/03-documento-json-y-validacion.md) | Payloads de las 4 fuentes (`cace-admision-v1`, `bseuneg-v1`, `cace-control-v1`, `lms-evaluacion-v1/v2`), modelos canónicos (`perfil_json`, `detalle_evaluacion_json`) y Kardex JSON UNEG. |
| **B** | Validación con JSON Schema (y XML/XSD), mostrando caso válido e inválido | [docs/03-documento-json-y-validacion.md](docs/03-documento-json-y-validacion.md) y [docs/04-intercambio-xml-y-seguridad.md](docs/04-intercambio-xml-y-seguridad.md) | Esquemas Draft 2020-12 modulares (`opis/json-schema`) + XSD 1.0 (`acta-academica.xsd`), con casos válidos, inválidos y límite en PHPUnit. |
| **C** | Procesamiento propio en PHP con manejo de opcionales y errores | [docs/05-arquitectura-y-despliegue.md](docs/05-arquitectura-y-despliegue.md) y [docs/03-documento-json-y-validacion.md](docs/03-documento-json-y-validacion.md) | Adaptadores tipados, `UnegGradeConverter` (Art. 27), DTOs defensivos (`??`), `SchemaDriftDetector`, *Tolerant Reader* (`ext`), cuarentena + *replay* y RFC 9457. |
| **D** | Script SQL e integración híbrida relacional + JSON en MySQL | [docs/02-modelo-de-datos.md](docs/02-modelo-de-datos.md) | DDL MySQL 8.4 LTS UNEG (`cedula` única, 10 estatus CACE, `1..10` + `OB`/`NP`/`A`/`NA`), *Source of Truth*, `calificacion_historial`, `VIRTUAL` y Multivaluado. |
| **E** | Al menos 3 consultas útiles, incluyendo filtrado sobre semiestructurado | [docs/02-modelo-de-datos.md](docs/02-modelo-de-datos.md) | 6 consultas documentadas (Kardex con Índice Art. 34, `beneficio_tipo_virtual`, `MEMBER OF` competencias, `FULLTEXT`, `JSON_TABLE` evaluaciones y auditoría de *drift*/cuarentena) con `EXPLAIN`. |
| **F** | Transformación o intercambio de datos (JSON ↔ XML / reporte estandarizado) | [docs/04-intercambio-xml-y-seguridad.md](docs/04-intercambio-xml-y-seguridad.md) | Reportes JSON consolidados UNEG + conversión bidireccional **JSON ↔ XML (XSD)** de actas académicas + exportación **CSV** y HTML imprimible. |
| **G** | Seguridad: PDO preparado, validación previa, escapado HTML, protección XML | [docs/04-intercambio-xml-y-seguridad.md](docs/04-intercambio-xml-y-seguridad.md) | `ATTR_EMULATE_PREPARES => false`, validación previa a PDO, `htmlspecialchars` en HTML PHP, rechazo `DOCTYPE/ENTITY` + `LIBXML_NONET`, Argon2id + privacidad Kardex, `finfo`, secretos en `.env` y RFC 9457. |
| **H + TDD** | Casos válidos, inválidos, límite y esquema TDD en 4 niveles con presupuestos | [docs/06-estrategia-tdd-y-pruebas.md](docs/06-estrategia-tdd-y-pruebas.md) | Matriz cuantitativa por módulo (Unitarias, Integración MySQL 8.4, Smoke Tests y Aceptación/Playwright) + fixtures UNEG y reto de cambio de atributo. |
| **Reto Defensa** | Detección de cambio de nombre de atributo JSON sin fallo silencioso | [docs/03-documento-json-y-validacion.md](docs/03-documento-json-y-validacion.md) y [docs/05-arquitectura-y-despliegue.md](docs/05-arquitectura-y-despliegue.md) | Doble barrera (`Draft 2020-12` + `SchemaDriftDetector`), cuarentena con diagnóstico exacto o `drift_advertencia`, toggle en vivo `/mock/*`, alias explícito auditado y *Replay*. |

---

## 6. Índice de Documentación y Guardrails (`docs/`)

Todo desarrollo futuro (humano o agéntico) debe leer primero [AGENTS.md](AGENTS.md) y consultar los documentos normativos de `docs/`:

1. [docs/01-alcance-y-dominio.md](docs/01-alcance-y-dominio.md) — Normativa UNEG aplicada (`Pregrado`, `CIVA`, `Evaluación`, `BSEUNEG`, `Postgrado`), las 4 fuentes REST, clave `cedula`, matriz RBAC de privacidad e historias de usuario.
2. [docs/02-modelo-de-datos.md](docs/02-modelo-de-datos.md) — Justificación Embeber vs. Referenciar, reconciliación UPSERT + *Source of Truth* + `dependencia_faltante` + `calificacion_historial`, ERD Mermaid, DDL MySQL 8.4 LTS UNEG y 6 consultas con `EXPLAIN`.
3. [docs/03-documento-json-y-validacion.md](docs/03-documento-json-y-validacion.md) — Defensa ante **cambio de nombre de atributo JSON** (doble barrera + *Tolerant Reader* + Cuarentena + Alias auditado + *Replay*), Draft 2020-12 modular, ejemplos JSON UNEG de las 4 fuentes, canónicos y Kardex, casos inválidos y casos límite.
4. [docs/04-intercambio-xml-y-seguridad.md](docs/04-intercambio-xml-y-seguridad.md) — Intercambio bidireccional JSON ↔ XML (Acta UNEG, XSD 1.0), CSV seguro, Kardex HTML escapado, anti-XXE, PDO preparado, Argon2id, privacidad de consultas, manejo de secretos `.env` y RFC 9457.
5. [docs/05-arquitectura-y-despliegue.md](docs/05-arquitectura-y-despliegue.md) — Monorepo, capas Slim 4 + PDO + React/TS, simulador multi-endpoint `/mock/*` con toggle en vivo de cambio de atributo, `ArchiveStorageInterface` (`local_mount` predeterminado), endpoints `/api/v1` y despliegue Docker Compose + Caddy en VPS.
6. [docs/06-estrategia-tdd-y-pruebas.md](docs/06-estrategia-tdd-y-pruebas.md) — Justificación TDD, los 4 niveles de prueba, matriz cuantitativa por módulo y fixtures UNEG + pruebas del reto obligatorio.
7. [docs/07-roadmap-y-guardrails-agenticos.md](docs/07-roadmap-y-guardrails-agenticos.md) — Roadmap en 6 fases, criterios *Definition of Done* (DoD) por fase y guardrails agénticos.
