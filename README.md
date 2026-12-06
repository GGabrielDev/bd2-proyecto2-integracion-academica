# Integración de Información Académica Universitaria (BD2 — Proyecto 2)

> **Estado actual:** Fase 0 — **Diseño Inicial y Guardrails Agénticos** (documentación completa de arquitectura, pipeline de manejo de cambios estructurales, modelado híbrido MySQL 8.4 + JSON, validación Draft 2020-12, intercambio XML/XSD y estrategia TDD en 4 niveles antes de iniciar la implementación).

## 1. Propósito y Situación del Proyecto

Una institución universitaria recibe datos de **estudiantes, inscripciones, asignaturas y calificaciones** provenientes de sistemas internos y externos heterogéneos (**Admisión**, **Matrícula** y **LMS / Evaluaciones**), cada uno con sus propias convenciones de nombres, escalas, anidamientos y ritmo de evolución de contratos JSON.

Este repositorio define el **planteamiento académico completo** (cubriendo los Requisitos Técnicos Comunes A–H de Base de Datos II y la explicación detallada de cómo se manejan cambios en la estructura recibida) junto con la **arquitectura de ingeniería para desplegar un producto funcional de producción** en un servidor VPS con dominio propio, HTTPS/TLS automático y almacenamiento desacoplado de snapshots y reportes.

### Objetivos centrales
1. Consumir vía cliente HTTP real una **API REST simuladora multi-endpoint** (`/mock/admision/v1/...`, `/mock/matricula/v1/...`, `/mock/lms/v1/...` y `/mock/lms/v2/...` para demostrar *schema drift* en vivo), desacoplada mediante configuración para conectarse a APIs reales sin cambiar el núcleo.
2. Resolver cambios en la estructura recibida (**Schema Evolution & Drift**) mediante un **pipeline en 3 capas**: *Staging crudo inmutable* → *Adaptadores versionados por fuente* → *Tolerant Reader (`ext`) + Cuarentena por registro*.
3. Validar contratos de entrada y modelos canónicos con **JSON Schema Draft 2020-12 modular (`opis/json-schema`)**.
4. Integrar la información en **MySQL 8.4 LTS** combinando tablas relacionales normalizadas, columnas `JSON`, reconciliación por **UPSERT idempotente + Precedencia por Dominio (*Source of Truth*) + Historial inmutable de rectificaciones de nota**, columnas **`VIRTUAL` indexadas**, **Índice Multivaluado**, **`FULLTEXT`** y **`JSON_TABLE`**.
5. Generar reportes académicos consolidados en **JSON** (kardex, rendimiento por asignatura/período, auditoría de *drift* y cuarentena), intercambio bidireccional **JSON ↔ XML (XSD 1.0)** de actas académicas, exportación **CSV** y ficha/kardex **HTML** escapado, con archivo opcional de snapshots crudos y reportes en almacenamiento desacoplado (`ArchiveStorageInterface`).
6. Aplicar **TDD-first en Backend y Base de Datos** articulado en **4 niveles de prueba** con presupuestos cuantitativos por módulo.

---

## 2. Alcance: MVP Académico vs. Producto en Producción

| Dimensión | Alcance Base (MVP de Evaluación) | Alcance Objetivo de Producción (VPS + Dominio) |
| :--- | :--- | :--- |
| **Consumo API REST** | Simulador multi-endpoint documentado + cliente HTTP propio | Mismo simulador desacoplado en contenedor + endpoints de sincronización manual/programada e ingesta *push* |
| **Cambios de Estructura** | Demostración documentada y funcional (`v1` vs `v2`) | Pipeline 3 capas persistente: `payload_raw_json` (replay), adaptadores versionados, bloque `ext` con alertas de *drift* y panel de cuarentena |
| **Persistencia y Reconciliación** | Esquema híbrido MySQL (relacional + JSON) | MySQL 8.4 LTS con UPSERT idempotente, reglas *Source of Truth*, historial inmutable de notas, `VIRTUAL`, Índice Multivaluado, `FULLTEXT` y `JSON_TABLE` |
| **Consultas y Reportes** | Consultas académicas + respuesta/reporte JSON | Reportes JSON (kardex, rendimiento, ingesta/drift), intercambio XML/XSD anti-XXE, CSV seguro y kardex HTML imprimible |
| **Almacenamiento Externo** | Respuestas al vuelo | `ArchiveStorageInterface` desacoplado (disco/montaje separado o S3/HTTP remoto) para snapshots de lotes y reportes exportados con SHA-256 |
| **Interfaz y Seguridad** | Consultas y pruebas demostrables | SPA en **React + TypeScript (Vite)** + Auth **Argon2id** + RBAC + errores **RFC 9457** + Caddy/Nginx TLS en Docker Compose |

El detalle completo de actores, fuentes y casos de uso está en [docs/01-alcance-y-dominio.md](docs/01-alcance-y-dominio.md).

---

## 3. Decisiones Arquitectónicas Clave

| Área | Decisión Adoptada | Justificación Resumida |
| :--- | :--- | :--- |
| **Consumo de Fuentes** | **Hub PHP Slim 4 + Simulador multi-endpoint en el mismo backend** | Cliente HTTP real (`HttpSourceClient` con `EXTERNAL_API_BASE_URL` configurable) consumiendo `/mock/{admision,matricula,lms}/...`; despliegue simple en VPS y migración directa a APIs reales. |
| **Manejo de Cambios** | **Staging crudo + Adaptadores versionados + Tolerant Reader / Cuarentena** | Evita que un campo nuevo o cambio de versión en un sistema universitario rompa todo el lote; conserva el crudo para *replay* y aísla registros *breaking* con error RFC 9457 / JSON Pointer. |
| **Reconciliación Multi-Fuente** | **UPSERT idempotente + Precedencia por Dominio + Historial de Notas** | Claves naturales (`carnet`, `codigo`, `periodo`) evitan duplicados; Admisión manda en datos personales, Matrícula en inscripciones y LMS en calificaciones, auditando cambios en `calificacion_historial`. |
| **Modelado de Datos** | **Híbrido estricto en MySQL 8.4 LTS** | Entidades y notas finales en columnas relacionales; perfiles variables (`estudiantes.perfil_json`), rúbricas/evaluaciones (`calificaciones.detalle_evaluacion_json`) y crudos en `JSON`. |
| **Indexación JSON** | **`VIRTUAL` + Índice Multivaluado + `FULLTEXT` + `JSON_TABLE`** | Consultas rápidas por tipo de beca, modalidad de evaluación y arreglo `competencias[]` sin *full table scans*, más desagregación analítica de `evaluaciones[*]` con `JSON_TABLE`. |
| **Validación JSON** | **JSON Schema Draft 2020-12 modular (`$ref` locales)** | `opis/json-schema` valida contratos por fuente/versión y modelos canónicos/reportes sin tráfico de red; MySQL refuerza con guardas `CHECK`. |
| **Intercambio y Archivado** | **JSON + XML/XSD bidireccional + CSV + HTML + `ArchiveStorageInterface`** | Cubre interoperabilidad de actas académicas (anti-XXE estricto) y archiva snapshots de lotes/reportes en almacenamiento local separado o remoto con `SHA-256`. |
| **Estrategia de Calidad** | **TDD-first Backend/BD en 4 niveles** | PHPUnit 11 (Unitarias + Integración MySQL 8.4 real con `EXPLAIN`), Smoke Tests (`<30s`) y Aceptación API/Playwright mínimo para flujos críticos. |

---

## 4. Arquitectura de Alto Nivel

```mermaid
flowchart LR
    Sim["API Simulador Multi-Endpoint (Admisión v1, Matrícula v1, LMS v1 y v2)"] -->|"HTTP GET / JSON"| Client["Cliente HTTP + Pipeline 3 Capas (PHP 8.4 Slim 4)"]
    Client -->|"1. Guarda crudo"| DB["MySQL 8.4 LTS (Staging + Modelo Híbrido + Historial)"]
    Client -->|"2. Adaptador v1/v2 + Draft 2020-12"| Trans["Tolerant Reader (ext) o Cuarentena"]
    Trans -->|"3. UPSERT + Source of Truth"| DB
    Client -->|"Snapshots y Reportes (SHA-256)"| Arch["ArchiveStorageInterface (Disco Local Externo o S3/HTTP)"]
    User["Navegador / Cliente API"] -->|HTTPS TLS| Proxy["Caddy o Nginx (SPA React + Proxy /api)"]
    Proxy -->|"Archivos estáticos SPA"| SPA["Frontend React + TypeScript"]
    Proxy -->|"/api/v1/*"| API["API Consultas, Reportes JSON y XML/XSD (Slim 4 + PDO)"]
    API <-->|"PDO Prepared"| DB
    API <-->|"Lectura/Descarga"| Arch
```

---

## 5. Matriz de Trazabilidad — Requisitos Técnicos Comunes (A–H) y Cambio Estructural

| Req. | Enunciado Resumido | Documento de Especificación | Mecanismo de Implementación y Verificación |
| :--- | :--- | :--- | :--- |
| **A** | Modelo semiestructurado JSON con ejemplos válidos, jerarquía, atributos y tipos | [docs/03-documento-json-y-validacion.md](docs/03-documento-json-y-validacion.md) | Payloads de entrada (`admision-v1`, `matricula-v1`, `lms-v1`, `lms-v2`), modelos canónicos (`perfil_json`, `detalle_evaluacion_json`) y Reporte JSON de Kardex. |
| **B** | Validación con JSON Schema (y XML/XSD), mostrando caso válido e inválido | [docs/03-documento-json-y-validacion.md](docs/03-documento-json-y-validacion.md) y [docs/04-intercambio-xml-y-seguridad.md](docs/04-intercambio-xml-y-seguridad.md) | Esquemas Draft 2020-12 modulares (`opis/json-schema`) + XSD 1.0 (`acta-academica.xsd`), con casos válidos, inválidos y límite en PHPUnit. |
| **C** | Procesamiento propio en PHP con manejo de opcionales y errores | [docs/05-arquitectura-y-despliegue.md](docs/05-arquitectura-y-despliegue.md) y [docs/03-documento-json-y-validacion.md](docs/03-documento-json-y-validacion.md) | Adaptadores versionados, DTOs defensivos (`??`), Tolerant Reader (`ext`), cola de cuarentena y manejador RFC 9457 en PHP 8.4. |
| **D** | Script SQL e integración híbrida relacional + JSON en MySQL | [docs/02-modelo-de-datos.md](docs/02-modelo-de-datos.md) | DDL MySQL 8.4 LTS, justificación Embeber vs. Referenciar, reconciliación UPSERT + Source of Truth, `calificacion_historial`, `VIRTUAL` y Multivaluado. |
| **E** | Al menos 3 consultas útiles, incluyendo filtrado sobre semiestructurado | [docs/02-modelo-de-datos.md](docs/02-modelo-de-datos.md) | 6 consultas documentadas (kardex, `beca_tipo_virtual`, competencias con `MEMBER OF`, `FULLTEXT`, `JSON_TABLE` de evaluaciones y reporte de *drift*/cuarentena) verificadas con `EXPLAIN`. |
| **F** | Transformación o intercambio de datos (JSON ↔ XML / reporte estandarizado) | [docs/04-intercambio-xml-y-seguridad.md](docs/04-intercambio-xml-y-seguridad.md) | Reportes JSON consolidados + conversión bidireccional **JSON ↔ XML (XSD)** de actas académicas + exportación **CSV** y HTML imprimible. |
| **G** | Seguridad: PDO preparado, validación previa, escapado HTML, protección XML | [docs/04-intercambio-xml-y-seguridad.md](docs/04-intercambio-xml-y-seguridad.md) | `ATTR_EMULATE_PREPARES => false`, validación previa a PDO, `htmlspecialchars` en HTML PHP, rechazo `DOCTYPE/ENTITY` + `LIBXML_NONET`, Argon2id, `finfo` y RFC 9457. |
| **H + TDD** | Casos válidos, inválidos, límite y esquema TDD en 4 niveles con presupuestos | [docs/06-estrategia-tdd-y-pruebas.md](docs/06-estrategia-tdd-y-pruebas.md) | Matriz cuantitativa por módulo (Unitarias, Integración MySQL 8.4, Smoke Tests y Aceptación/Playwright) + taxonomía de fixtures incluyendo `lms-v1`/`v2` y cuarentena. |
| **Drift** | Explicación y manejo de cambios en la estructura recibida | [docs/03-documento-json-y-validacion.md](docs/03-documento-json-y-validacion.md) | Pipeline de 3 capas (Staging crudo + Adaptadores versionados + Tolerant Reader `ext` / Cuarentena + *Replay*). |

---

## 6. Índice de Documentación y Guardrails (`docs/`)

Todo desarrollo futuro (humano o agéntico) debe leer primero [AGENTS.md](AGENTS.md) y consultar los documentos normativos de `docs/`:

1. [docs/01-alcance-y-dominio.md](docs/01-alcance-y-dominio.md) — Dominio académico, sistemas fuente (`Admisión`, `Matrícula`, `LMS`), roles RBAC, MVP vs. producción e historias de usuario.
2. [docs/02-modelo-de-datos.md](docs/02-modelo-de-datos.md) — Justificación Embeber vs. Referenciar, reconciliación UPSERT + Source of Truth + historial de notas, diagrama ERD, DDL MySQL 8.4 LTS y 6 consultas con `EXPLAIN`.
3. [docs/03-documento-json-y-validacion.md](docs/03-documento-json-y-validacion.md) — Manejo de cambios estructurales (*Schema Evolution & Drift* `v1` vs `v2`), arquitectura Draft 2020-12 modular, ejemplos JSON completos (entrada, canónico y reporte), casos inválidos y casos límite.
4. [docs/04-intercambio-xml-y-seguridad.md](docs/04-intercambio-xml-y-seguridad.md) — Intercambio bidireccional JSON ↔ XML (XSD 1.0) de actas académicas, exportación CSV/HTML, blindaje anti-XXE, PDO preparado, Argon2id y RFC 9457.
5. [docs/05-arquitectura-y-despliegue.md](docs/05-arquitectura-y-despliegue.md) — Monorepo, capas Slim 4 + PDO + React/TS, simulador multi-endpoint `/mock/*`, almacenamiento desacoplado (`ArchiveStorageInterface`), endpoints `/api/v1` y despliegue Docker Compose en VPS.
6. [docs/06-estrategia-tdd-y-pruebas.md](docs/06-estrategia-tdd-y-pruebas.md) — Justificación de TDD por componente, los 4 niveles de prueba, matriz cuantitativa de presupuesto por módulo y taxonomía de fixtures.
7. [docs/07-roadmap-y-guardrails-agenticos.md](docs/07-roadmap-y-guardrails-agenticos.md) — Roadmap en 6 fases, criterios *Definition of Done* (DoD) por fase y guardrails agénticos.
