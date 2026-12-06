# Repositorio Documental Multimedia Institucional (BD2 — Proyecto 2)

> **Estado actual:** Fase 0 — **Diseño Inicial y Guardrails Agénticos** (documentación de arquitectura, modelado híbrido MySQL 8.4 + JSON, validación Draft 2020-12, intercambio XML/XSD, seguridad y estrategia TDD en 4 niveles antes de iniciar la implementación).

## 1. Propósito y Situación del Proyecto

Una institución administra un acervo digital heterogéneo compuesto por **libros, fotografías, videos, audios y documentos**, relacionados con **autores, colecciones y etiquetas**.

Este repositorio define tanto el **planteamiento académico completo** (cumpliendo con rigor los Requisitos Técnicos Comunes A–H de la asignatura Base de Datos II) como la **especificación de ingeniería para llevarlo a un producto de producción completamente funcional** sobre un servidor VPS con dominio propio, TLS automático y almacenamiento multimedia desacoplado.

### Objetivos centrales
1. Modelar metadatos semiestructurados en **JSON** validados con **JSON Schema Draft 2020-12** modular.
2. Justificar formalmente qué información se **referencia** en tablas relacionales normalizadas y qué información se **embebe** en `JSON` dentro de **MySQL 8.4 LTS**.
3. Resolver consultas relacionales y semiestructuradas de alto rendimiento mediante **columnas generadas `VIRTUAL` indexadas**, **índices multivaluados**, **índices `FULLTEXT`** y **`JSON_TABLE`**.
4. Demostrar procesamiento propio en **PHP 8.3/8.4 (Slim 4 + PDO nativo)** con **intercambio bidireccional JSON ↔ XML (XSD)**, exportación **JSON-LD / CSV** y endurecimiento de seguridad (**PDO prepared statements**, **anti-XXE**, **Argon2id**, **escapado HTML**, **RFC 9457**).
5. Desacoplar el almacenamiento real de archivos multimedia (`MediaStorageInterface`) como caso base arquitectónico, permitiendo discos/montajes locales distintos o servidores/objetos remotos.
6. Garantizar la calidad desde el día uno mediante una **estrategia TDD (Red-Green-Refactor) enfocada en Backend/BD** articulada en **4 niveles de prueba** con presupuestos cuantitativos por módulo.

---

## 2. Alcance: MVP Académico vs. Producto en Producción

| Dimensión | Alcance MVP (Requerimiento Base) | Alcance Objetivo de Producción (VPS + Dominio) |
| :--- | :--- | :--- |
| **Catálogo y Metadatos** | Documentos JSON para 5 tipos de recursos + validación estructural | Portal público de catálogo/consulta + panel administrativo autenticado (RBAC) |
| **Persistencia** | MySQL híbrido (relacional + JSON) y consultas básicas | MySQL 8.4 LTS con columnas `VIRTUAL`, índice multivaluado, `FULLTEXT`, `JSON_TABLE` y auditoría |
| **Archivos Multimedia** | Referencia lógica o enlace ilustrativo | Carga real MIME/SHA-256 + streaming `HTTP Range` (audio/video) sobre almacenamiento desacoplado (`local_mount`, `s3_compatible`, `remote_http`) |
| **Intercambio** | Conversión/exportación demostrable | API REST `/api/v1` con intercambio bidireccional **JSON ↔ XML (XSD)** + **JSON-LD** + **CSV** + blindaje anti-XXE |
| **Interfaz** | Consultas y demos funcionales | Frontend SPA desacoplado en **React + TypeScript (Vite)** consumiendo la API PHP Slim 4 |
| **Despliegue y Calidad** | Pruebas válidas, inválidas y límite documentadas | Docker Compose (Caddy/Nginx TLS + PHP 8.4-FPM + MySQL 8.4) + TDD en 4 niveles |

El desglose completo de actores, permisos e historias de usuario se encuentra en [docs/01-alcance-y-dominio.md](docs/01-alcance-y-dominio.md).

---

## 3. Decisiones Arquitectónicas Clave

| Área | Decisión Adoptada | Justificación Resumida |
| :--- | :--- | :--- |
| **Modelado de Datos** | **Híbrido estricto en MySQL 8.4 LTS** | Entidades compartidas (`autores`, `colecciones`, `etiquetas`, `almacenamientos`) referenciadas en tablas `N:M`/`1:N` para evitar anomalías de actualización; metadatos polimórficos por tipo y estructuras anidadas embebidos en `recursos.metadatos_json`. |
| **Validación JSON** | **JSON Schema Draft 2020-12 modular (`$ref`)** | `opis/json-schema` en PHP valida el esquema canónico y los 5 sub-esquemas por tipo sin tráfico de red; MySQL refuerza con `CHECK` estructurales ligeros (`JSON_TYPE`, `schema_version`). |
| **Indexación JSON** | **`VIRTUAL` + Índice Multivaluado + `FULLTEXT` + `JSON_TABLE`** | Evita *full table scans* al consultar escalares frecuentes (`isbn`, `licencia`, `duracion_seg`) y arreglos (`idiomas`), manteniendo compatibilidad nativa con MySQL 8.4 oficial. |
| **Backend PHP** | **PHP 8.3/8.4 + Slim 4 + PDO puro (arquitectura en capas)** | Cero ORM mágico: SQL explícito con sentencias preparadas (`ATTR_EMULATE_PREPARES => false`), control fino de consultas JSON y fácil auditoría académica/seguridad. |
| **Frontend Web** | **SPA desacoplada en React + TypeScript (Vite)** | Separación limpia vía API `/api/v1`; prohibición de `dangerouslySetInnerHTML` y escapado estricto en cualquier salida HTML generada por PHP. |
| **Almacenamiento Real** | **Desacoplado (`MediaStorageInterface`) como caso base** | La BD guarda `almacenamiento_id` + `storage_key` + `sha256` (nunca rutas absolutas ni URLs rígidas), permitiendo discos locales separados o servidores/S3 remotos. |
| **Intercambio XML** | **Bidireccional JSON ↔ XML + XSD (estilo Dublin Core)** | Cubre interoperabilidad bibliotecológica/institucional y demuestra validación XSD y defensa estricta contra XXE/DTD/Billion Laughs. |
| **Estrategia de Calidad** | **TDD-first Backend/BD en 4 niveles** | PHPUnit 11 (Unitarias + Integración con MySQL 8.4 real), Smoke Tests HTTP/CLI (<30s) y Aceptación API/Playwright mínimo para flujos críticos. |

---

## 4. Arquitectura de Alto Nivel

```mermaid
flowchart LR
    Usuario["Navegador / Cliente API"] -->|HTTPS TLS| Proxy["Caddy o Nginx (SPA React + Proxy /api)"]
    Proxy -->|"Archivos estáticos SPA"| SPA["Frontend React + TypeScript"]
    Proxy -->|"/api/v1/*"| API["Backend PHP 8.4 (Slim 4 + PDO)"]
    API -->|"Validación Draft 2020-12 y XSD"| Schemas["Esquemas Modulares (JSON Schema y XSD)"]
    API -->|"Sentencias preparadas PDO"| DB["MySQL 8.4 LTS (Relacional + JSON + Índices)"]
    API -->|"MediaStorageInterface"| StoreLocal["Disco o Montaje Local Externo"]
    API -->|"MediaStorageInterface"| StoreRemote["Storage Remoto (S3 o HTTP Medios)"]
```

---

## 5. Matriz de Trazabilidad — Requisitos Técnicos Comunes (A–H)

| Req. | Enunciado Resumido | Documento de Especificación | Mecanismo de Implementación y Verificación |
| :--- | :--- | :--- | :--- |
| **A** | Modelo semiestructurado JSON con ejemplos válidos, jerarquía, atributos y tipos | [docs/03-documento-json-y-validacion.md](docs/03-documento-json-y-validacion.md) | Documento JSON canónico completo + bloque `metadatos_json` para los 5 tipos (`libro`, `fotografia`, `video`, `audio`, `documento`). |
| **B** | Validación con JSON Schema (y XML/XSD), mostrando caso válido e inválido | [docs/03-documento-json-y-validacion.md](docs/03-documento-json-y-validacion.md) y [docs/04-intercambio-xml-y-seguridad.md](docs/04-intercambio-xml-y-seguridad.md) | Esquemas Draft 2020-12 modulares (`opis/json-schema`) + XSD 1.0 (`DOMDocument::schemaValidate`), con fixtures válidos, inválidos y límite en PHPUnit. |
| **C** | Procesamiento propio en PHP con manejo de opcionales y errores | [docs/05-arquitectura-y-despliegue.md](docs/05-arquitectura-y-despliegue.md) y [docs/03-documento-json-y-validacion.md](docs/03-documento-json-y-validacion.md) | Capas `Application`/`Domain` en PHP 8.4 (normalizadores DTO, transformadores, manejador RFC 9457) probadas unitariamente antes de integrar. |
| **D** | Script SQL e integración híbrida relacional + JSON en MySQL | [docs/02-modelo-de-datos.md](docs/02-modelo-de-datos.md) | DDL completo MySQL 8.4 LTS, justificación formal Embeber vs. Referenciar, `CHECK` estructurales e índices `VIRTUAL` + Multivaluado. |
| **E** | Al menos 3 consultas útiles, incluyendo filtrado sobre semiestructurado | [docs/02-modelo-de-datos.md](docs/02-modelo-de-datos.md) | 6 consultas SQL documentadas (relacional combinada, `isbn_virtual`, `MEMBER OF` multivaluado, EXIF anidado, `FULLTEXT`, `JSON_TABLE`) verificadas con `EXPLAIN`. |
| **F** | Transformación o intercambio de datos (JSON ↔ XML u otro estándar) | [docs/04-intercambio-xml-y-seguridad.md](docs/04-intercambio-xml-y-seguridad.md) | Conversión bidireccional **JSON ↔ XML (Dublin Core + metadatos técnicos)** validada con XSD, más exportación **JSON-LD** y **CSV**. |
| **G** | Seguridad: PDO preparado, validación previa, escapado HTML, protección XML | [docs/04-intercambio-xml-y-seguridad.md](docs/04-intercambio-xml-y-seguridad.md) | `ATTR_EMULATE_PREPARES => false`, pipeline de validación pre-PDO, `htmlspecialchars` en HTML PHP, rechazo `DOCTYPE/ENTITY` + `LIBXML_NONET`, Argon2id, MIME `finfo`. |
| **H + TDD** | Casos válidos, inválidos, límite y esquema TDD en 4 niveles con presupuestos | [docs/06-estrategia-tdd-y-pruebas.md](docs/06-estrategia-tdd-y-pruebas.md) | Matriz cuantitativa por módulo (Unitarias, Integración MySQL 8.4, Smoke Tests y Aceptación/Playwright) + taxonomía de fixtures. |

---

## 6. Índice de Documentación y Guardrails (`docs/`)

Cualquier desarrollo futuro (humano o agéntico) debe leer primero [AGENTS.md](AGENTS.md) y consultar los documentos normativos de la carpeta `docs/`:

1. [docs/01-alcance-y-dominio.md](docs/01-alcance-y-dominio.md) — Dominio institucional, los 5 tipos de recurso, roles RBAC, comparativa MVP vs. producción e historias de usuario.
2. [docs/02-modelo-de-datos.md](docs/02-modelo-de-datos.md) — Justificación formal Embeber vs. Referenciar, diagrama ERD, DDL preliminar MySQL 8.4 LTS y catálogo de 6 consultas con `EXPLAIN`.
3. [docs/03-documento-json-y-validacion.md](docs/03-documento-json-y-validacion.md) — Contrato JSON canónico vs. `metadatos_json`, arquitectura modular Draft 2020-12, ejemplos completos para los 5 tipos, casos inválidos y casos límite.
4. [docs/04-intercambio-xml-y-seguridad.md](docs/04-intercambio-xml-y-seguridad.md) — Mapeo bidireccional JSON ↔ XML, esquema XSD, exportación JSON-LD/CSV, blindaje anti-XXE, PDO preparado, escapado HTML, Argon2id y RFC 9457.
5. [docs/05-arquitectura-y-despliegue.md](docs/05-arquitectura-y-despliegue.md) — Estructura del monorepo, arquitectura en capas PHP Slim 4 + React/TS, diseño de `MediaStorageInterface` desacoplado, contrato REST `/api/v1` y topología Docker Compose en VPS.
6. [docs/06-estrategia-tdd-y-pruebas.md](docs/06-estrategia-tdd-y-pruebas.md) — Justificación de TDD por componente, los 4 niveles de prueba, matriz cuantitativa de presupuesto por módulo y catálogo de fixtures.
7. [docs/07-roadmap-y-guardrails-agenticos.md](docs/07-roadmap-y-guardrails-agenticos.md) — Roadmap en 6 fases, criterios *Definition of Done* (DoD) por fase y reglas operativas de desarrollo agéntico.
