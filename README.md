# Integración de Información Académica Universitaria — Hub UNEG (Equipo 3 / BD2 Proyecto 2)

> **Estado actual:** Fase 0 — **Diseño Inicial y Guardrails Agénticos** (especificación completa del integrador académico con **UNEG como sistema/modelo destino**, consumo de fuentes/universidades externas heterogéneas en JSON y XML, capa de adaptación previa a validación canónica **MySQL 8.4 LTS**, política pragmática de errores sin fallos silenciosos y estrategia **TDD** en 4 niveles antes de iniciar el código).

## 1. Propósito y Contexto Institucional (UNEG como Sistema Destino)

La **Universidad Nacional Experimental de Guayana (UNEG)** es el **sistema y modelo destino** de nuestro hub de integración académica. Para simular un ecosistema universitario real de intercambio, movilidad y equivalencias externas, el sistema consume payloads provenientes de **4 fuentes/universidades externas heterogéneas** (`ext_admision`, `ext_bienestar`, `ext_registro` en JSON y `ext_lms` en JSON/XML), cada una con sus propias estructuras, nombres de atributos en inglés o formatos legados y escalas de calificación distintas (`0–20`, `0–100`, cualitativas).

La **capa de adaptación** asume la responsabilidad de traducir, normalizar y mapear esas entradas heterogéneas hacia el **modelo canónico y normativo UNEG** (`reglamentos.pdf`), cubriendo además los Requisitos Técnicos Comunes **A–H** de Base de Datos II y el manejo pragmático de cambios de nombre de atributos, preparado para producción en **VPS con Docker Compose y HTTPS/TLS**.

### Objetivos centrales
1. Consumir vía cliente HTTP real en PHP (`HttpSourceClient`) una **API REST/XML simuladora multi-endpoint** de fuentes externas (`/mock/ext-admision/v1/...`, `/mock/ext-bienestar/v1/...`, `/mock/ext-registro/v1/...`, `/mock/ext-lms/v1/...` y `/v2/...` en JSON y XML), desacoplada mediante configuración (`EXTERNAL_API_BASE_URL`) para conectarse a sistemas externos reales sin tocar el núcleo.
2. **Adaptación primero → Validación canónica y manejo pragmático de cambios de atributo:**
   - Eliminar cualquier rechazo ciego inicial: el pipeline aplica primero **Staging crudo (`payload_raw_json`) → Capa de Adaptación (mapeo de campos conocidos/equivalentes y escalas externas) → Validación JSON Schema Draft 2020-12 sobre el modelo destino UNEG (`schemas/canonical/`) o XSD**.
   - **Cero fallos silenciosos ante renombre/alteración de llaves:** los campos **opcionales** desconocidos o ausentes disparan registro inmediato en bitácora (`advertencia_adaptacion`) con preservación en `$.ext` o fallback explícito documentado; si la estructura está severamente rota o faltan campos **obligatorios** no recuperables (por ejemplo, `nota_porcentaje` renombrada sin mapeo), el sistema **no inserta en BD**, registra el detalle en consola/bitácora (`ingesta_eventos`) y responde un error HTTP estándar (`400`/`422`) con mensaje descriptivo.
   - En lotes multi-registro, el evento fallido se aísla sin abortar los registros válidos del mismo lote.
3. Integrar la información en **MySQL 8.4 LTS** combinando columnas relacionales normalizadas (con **`cedula`** como clave natural única transversal del estudiante en UNEG), columnas `JSON`, reconciliación por **UPSERT idempotente + Precedencia *Source of Truth* + Historial inmutable (`calificacion_historial`)**, columnas **`VIRTUAL` indexadas**, **Índice Multivaluado**, **`FULLTEXT`** y **`JSON_TABLE`**, aplicando las reglas UNEG (escala entera **`1..10`** vía tabla del **Art. 27**, estados **`OB` / `NP` / `A` / `NA`**, talleres `0 UC`, 10 estatus CACE e **Índice Académico Art. 34**).
4. Generar reportes académicos consolidados UNEG en **JSON** (Kardex UNEG, rendimiento con `JSON_TABLE`, bitácora de ingesta/adaptación), intercambio bidireccional **JSON ↔ XML (XSD 1.0)** de actas académicas anti-XXE, exportación **CSV** y ficha/kardex **HTML** escapado, con privacidad por rol (`consulta` autenticado para Kardex por `cedula`) y archivo desacoplado (`ArchiveStorageInterface` con `local_mount` predeterminado y credenciales únicamente por referencias `.env`).
5. Aplicar **TDD-first en Backend y Base de Datos** articulado en **4 niveles de prueba** con presupuestos cuantitativos por módulo.

---

## 2. Alcance: MVP Académico vs. Producto en Producción

| Dimensión | Alcance Base (MVP de Evaluación) | Alcance Objetivo de Producción (VPS + Dominio) |
| :--- | :--- | :--- |
| **Consumo API Mock Externa** | Simulador de fuentes externas heterogéneas (`/mock/ext-*` en JSON y XML) consumido por cliente HTTP PHP | Mismo simulador desacoplado + sincronización por fuente, sincronización completa ordenada (`ext_admision → ext_bienestar → ext_registro → ext_lms`) e ingesta *push* |
| **Adaptación y Evolución de Atributos** | Capa de adaptación mapeando nombres/escalas externas al modelo UNEG + detección de llaves faltantes/desconocidas con `?simular_cambio_atributo=1` | Pipeline persistente: `payload_raw_json` → Adaptadores JSON/XML → Validación canónica Draft 2020-12 → `ext`/fallback documentado (`advertencia_adaptacion`) o rechazo/aislamiento explícito (`400`/`422` + bitácora) sin inserción errónea |
| **Dominio Destino y Persistencia UNEG** | Esquema híbrido MySQL (relacional + JSON) con `cedula` única y escala `1..10` | MySQL 8.4 LTS con 10 estatus CACE, sedes UNEG, CIVA y Postgrado extensibles, tabla Art. 27 (`1..10` + `OB`/`NP`/`A`/`NA`), Índice Art. 34, *Source of Truth*, `calificacion_historial`, `VIRTUAL`, Índice Multivaluado, `FULLTEXT` y `JSON_TABLE` |
| **Consultas y Reportes** | Consultas académicas + reporte JSON | Estadísticas agregadas y catálogo públicos; Kardex individual por `cedula` protegido con login (`consulta`+), reportes JSON/XML(XSD)/CSV/HTML escapado |
| **Almacenamiento Externo** | Respuestas al vuelo | `ArchiveStorageInterface` (`local_mount` predeterminado en volumen separado + `s3_compatible` y `remote_http` listos) con `SHA-256`, `finfo` y secretos solo en `.env` |
| **Interfaz y Seguridad** | Vistas de consulta y monitoreo | SPA **React + TypeScript (Vite)** + Auth **Argon2id** + RBAC + errores HTTP/JSON estándar + bitácora clara + Caddy TLS en Docker Compose |

El detalle completo de normativa UNEG aplicada en destino, fuentes externas, roles RBAC e historias de usuario está en [docs/01-alcance-y-dominio.md](docs/01-alcance-y-dominio.md).

---

## 3. Decisiones Arquitectónicas Clave

| Área | Decisión Adoptada | Justificación Resumida |
| :--- | :--- | :--- |
| **Frontera del Sistema** | **Fuentes externas heterogéneas (`/mock/ext-*` JSON y XML) → UNEG como destino único** | El simulador representa universidades/servicios externos con estructuras y escalas distintas (`0–20`, `0–100`, nombres en inglés/legado); la capa de adaptación traduce todo al modelo oficial UNEG. |
| **Validación vs. Adaptación** | **Adaptar primero → Validar modelo canónico UNEG (Draft 2020-12 / XSD)** | Evita rechazar ciegamente entradas válidas con nombres distintos; primero se mapean campos conocidos al DTO UNEG y luego se valida el contrato canónico antes de tocar MySQL (`schemas/sources/` es solo referencial). |
| **Cambio Silencioso de Atributos** | **Detección en adaptación + `$.ext`/fallback documentado o error explícito sin escritura en BD** | Opcionales desconocidos/ausentes se registran en bitácora (`advertencia_adaptacion` + `$.ext`/fallback controlado); obligatorios faltantes o estructura rota detienen la escritura en BD y devuelven error estándar `400`/`422`. |
| **Política de Errores** | **Uniforme: log claro a consola/bitácora + JSON HTTP estándar (`400`/`422`)** | Evita arquitecturas complejas de manejo de errores o flujos pesados de *replay* manual; responde `application/json` estándar (`error`, `status`, `message`, `details`) con diagnóstico preciso de qué falló en la adaptación. |
| **Reconciliación Multi-Fuente** | **UPSERT por `cedula` + *Source of Truth* + `dependencia_faltante` + Historial** | `cedula` como única clave transversal en UNEG (sin `carnet`); `ext_admision` manda en identidad, `ext_bienestar` enriquece solo `beneficio_socioeconomico`, `ext_registro` en asignaturas/inscripciones y `ext_lms` en calificaciones. |
| **Modelado y Normativa UNEG** | **Híbrido estricto en MySQL 8.4 LTS** | Reglas oficiales UNEG en destino: escala entera `1..10` (Art. 27, mínima `6`), `OB`/`NP`/`A`/`NA` en talleres `0 UC`, 10 estatus CACE, sedes UNEG, CIVA/Postgrado extensible e Índice Académico Art. 34 incluyendo reprobadas. |
| **Indexación JSON** | **`VIRTUAL` + Índice Multivaluado + `FULLTEXT` + `JSON_TABLE`** | Consultas rápidas por `beneficio_tipo_virtual`, `modalidad_eval_virtual` y arreglo `competencias[]` sin *full table scans*, más desagregación analítica de `evaluaciones[*]` con `JSON_TABLE`. |
| **Privacidad, XML y Archivado** | **RBAC estricto + XML/XSD anti-XXE + `ArchiveStorageInterface`** | Catálogo y estadísticas agregadas públicas; Kardex individual por `cedula` exige login (`consulta`+); `local_mount` predeterminado (`/mnt/acervo-archivos`), `s3_compatible`/`remote_http` listos y credenciales referenciadas en `.env`. |
| **Estrategia de Calidad** | **TDD-first Backend/BD en 4 niveles** | PHPUnit 11 (Unitarias + Integración MySQL 8.4 real con `EXPLAIN`), Smoke Tests (`<30s`) y Aceptación API/Playwright en flujos críticos. |

---

## 4. Arquitectura de Alto Nivel

```mermaid
flowchart LR
    Sim["API Mock Fuentes Externas Heterogéneas (ext_admision, ext_bienestar, ext_registro, ext_lms JSON/XML)"] -->|"HTTP GET (JSON/XML)"| Client["Cliente HTTP + Capa de Adaptación (PHP 8.4 Slim 4)"]
    Client -->|"1. Log crudo"| Stage["Staging/Bitácora (ingesta_eventos.payload_raw_json + consola)"]
    Client -->|"2. Adaptar campos/escalas al modelo UNEG"| Val["Validación Canónica UNEG (Draft 2020-12 / XSD)"]
    Val -->|"Opcional desconocido/faltante"| Warn["Log bitácora + $.ext / fallback explícito"]
    Warn --> DB
    Val -->|"OK"| DB["MySQL 8.4 LTS (Modelo Destino UNEG + Historial)"]
    Val -->|"Obligatorio faltante / estructura rota"| Err["Sin inserción en BD: log bitácora + HTTP 400/422 JSON"]
    Client -->|"Snapshots y Reportes (SHA-256)"| Arch["ArchiveStorageInterface (local_mount por defecto, S3/RemoteHTTP)"]
    User["Navegador / Cliente API"] -->|HTTPS TLS| Proxy["Caddy (SPA React + Proxy /api)"]
    Proxy -->|"Archivos estáticos SPA"| SPA["Frontend React + TypeScript"]
    Proxy -->|"/api/v1/*"| API["API Consultas UNEG, Kardex Protegido, Reportes JSON y XML/XSD (Slim 4 + PDO)"]
    API <-->|"PDO Prepared"| DB
    API <-->|"Lectura/Descarga"| Arch
```

---

## 5. Matriz de Trazabilidad — Requisitos Técnicos Comunes (A–H) y Evolución de Contratos

| Req. | Enunciado Resumido | Documento de Especificación | Mecanismo de Implementación y Verificación |
| :--- | :--- | :--- | :--- |
| **A** | Modelo semiestructurado JSON con ejemplos válidos, jerarquía, atributos y tipos | [docs/03-documento-json-y-validacion.md](docs/03-documento-json-y-validacion.md) | Payloads heterogéneos de las 4 fuentes externas (`ext_*`), modelos canónicos UNEG (`perfil_json`, `detalle_evaluacion_json`) y Kardex JSON UNEG. |
| **B** | Validación con JSON Schema (y XML/XSD), mostrando caso válido e inválido | [docs/03-documento-json-y-validacion.md](docs/03-documento-json-y-validacion.md) y [docs/04-intercambio-xml-y-seguridad.md](docs/04-intercambio-xml-y-seguridad.md) | Esquemas Draft 2020-12 modulares (`opis/json-schema`) sobre el modelo canónico UNEG adaptado + XSD 1.0 (`acta-academica.xsd`), con casos válidos, inválidos y límite en PHPUnit. |
| **C** | Procesamiento propio en PHP con manejo de opcionales y errores | [docs/05-arquitectura-y-despliegue.md](docs/05-arquitectura-y-despliegue.md) y [docs/03-documento-json-y-validacion.md](docs/03-documento-json-y-validacion.md) | Adaptadores JSON/XML propios hacia UNEG, `UnegGradeConverter` (`0-20`/`0-100` → Art. 27 `1..10`), bitácora + `ext`/fallback controlado en opcionales y error HTTP `400`/`422` estándar ante fallos críticos. |
| **D** | Script SQL e integración híbrida relacional + JSON en MySQL | [docs/02-modelo-de-datos.md](docs/02-modelo-de-datos.md) | DDL MySQL 8.4 LTS destino UNEG (`cedula` única, 10 estatus CACE, `1..10` + `OB`/`NP`/`A`/`NA`), *Source of Truth*, `calificacion_historial`, `VIRTUAL` y Multivaluado. |
| **E** | Al menos 3 consultas útiles, incluyendo filtrado sobre semiestructurado | [docs/02-modelo-de-datos.md](docs/02-modelo-de-datos.md) | 6 consultas documentadas (Kardex con Índice Art. 34, `beneficio_tipo_virtual`, `MEMBER OF` competencias, `FULLTEXT`, `JSON_TABLE` evaluaciones y reporte operativo de ingesta/adaptación) con `EXPLAIN`. |
| **F** | Transformación o intercambio de datos (JSON ↔ XML / reporte estandarizado) | [docs/04-intercambio-xml-y-seguridad.md](docs/04-intercambio-xml-y-seguridad.md) | Adaptación de XML externo hacia UNEG, reportes JSON consolidados, conversión bidireccional **JSON ↔ XML (XSD)** de actas académicas, exportación **CSV** y HTML imprimible. |
| **G** | Seguridad: PDO preparado, validación previa, escapado HTML, protección XML | [docs/04-intercambio-xml-y-seguridad.md](docs/04-intercambio-xml-y-seguridad.md) | `ATTR_EMULATE_PREPARES => false`, validación canónica previa a PDO, `htmlspecialchars` en HTML PHP, rechazo `DOCTYPE/ENTITY` + `LIBXML_NONET`, Argon2id + privacidad Kardex, `finfo`, secretos en `.env` y errores JSON HTTP estándar. |
| **H + TDD** | Casos válidos, inválidos, límite y esquema TDD en 4 niveles con presupuestos | [docs/06-estrategia-tdd-y-pruebas.md](docs/06-estrategia-tdd-y-pruebas.md) | Matriz cuantitativa por módulo (Unitarias, Integración MySQL 8.4, Smoke Tests y Aceptación/Playwright) + fixtures externos/UNEG y pruebas de cambio de atributos. |
| **Evolución de Contratos** | Detección pragmática de cambio de nombre de atributo sin fallo silencioso | [docs/03-documento-json-y-validacion.md](docs/03-documento-json-y-validacion.md) y [docs/05-arquitectura-y-despliegue.md](docs/05-arquitectura-y-despliegue.md) | Adaptación tolerante para campos mapeables/opcionales (`ext` / fallback explícito + log inmediato) y bloqueo sin inserción en BD con error `400`/`422` + bitácora si faltan obligatorios críticos; toggle `?simular_cambio_atributo=1` en el mock. |

---

## 6. Índice de Documentación y Guardrails (`docs/`)

Todo desarrollo futuro (humano o agéntico) debe leer primero [AGENTS.md](AGENTS.md) y consultar los documentos normativos de `docs/`:

1. [docs/01-alcance-y-dominio.md](docs/01-alcance-y-dominio.md) — Normativa UNEG del sistema destino (`Pregrado`, `CIVA`, `Evaluación`, `BSEUNEG`, `Postgrado`), las 4 fuentes externas heterogéneas JSON/XML, clave `cedula`, matriz RBAC de privacidad e historias de usuario.
2. [docs/02-modelo-de-datos.md](docs/02-modelo-de-datos.md) — Justificación Embeber vs. Referenciar, reconciliación UPSERT + *Source of Truth* + `dependencia_faltante` + `calificacion_historial`, ERD Mermaid, DDL MySQL 8.4 LTS UNEG y 6 consultas con `EXPLAIN`.
3. [docs/03-documento-json-y-validacion.md](docs/03-documento-json-y-validacion.md) — Estrategia **Adaptación primero → Validación canónica Draft 2020-12**, manejo pragmático de cambio de nombre de atributo, ejemplos JSON externos vs. canónicos UNEG, casos inválidos y casos límite.
4. [docs/04-intercambio-xml-y-seguridad.md](docs/04-intercambio-xml-y-seguridad.md) — Intercambio bidireccional JSON ↔ XML (Acta UNEG, XSD 1.0), adaptación de XML externo, CSV seguro, Kardex HTML escapado, anti-XXE, PDO preparado, Argon2id, privacidad de consultas, manejo de secretos `.env` y política uniforme de errores JSON/HTTP.
5. [docs/05-arquitectura-y-despliegue.md](docs/05-arquitectura-y-despliegue.md) — Monorepo, capas Slim 4 + PDO + React/TS, simulador multi-endpoint de fuentes externas (`/mock/ext-*` JSON/XML con toggle de cambio de atributo), `ArchiveStorageInterface`, contratos `/api/v1` y despliegue Docker Compose + Caddy en VPS.
6. [docs/06-estrategia-tdd-y-pruebas.md](docs/06-estrategia-tdd-y-pruebas.md) — Justificación TDD, los 4 niveles de prueba, matriz cuantitativa por módulo y fixtures externos/UNEG.
7. [docs/07-roadmap-y-guardrails-agenticos.md](docs/07-roadmap-y-guardrails-agenticos.md) — Roadmap en 6 fases, criterios *Definition of Done* (DoD) por fase y guardrails agénticos.
8. [docs/08-plan-paralelo-y-wayfinder.md](docs/08-plan-paralelo-y-wayfinder.md) — División del proyecto en olas paralelas y mapa Wayfinder en GitHub Issues (`#1`–`#14`) con fronteras de archivos sin colisiones.
9. [docs/09-flujo-ramas-y-despliegue.md](docs/09-flujo-ramas-y-despliegue.md) — Reglas agénticas de protección de `main`, nomenclatura/creación de ramas, PR gates y despliegue escalonado.
10. [GLOSSARY.md](GLOSSARY.md) y `docs/agents/` — Vocabulario ubicuo UNEG y configuración de skills (`issue-tracker.md`, `triage-labels.md`, `domain.md`).
