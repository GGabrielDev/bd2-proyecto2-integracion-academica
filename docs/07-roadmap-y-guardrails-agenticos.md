# 07 — Roadmap de Implementación y Guardrails Agénticos

Este documento define las **6 fases secuenciales de construcción** hasta desplegar el integrador académico en producción sobre el VPS y las reglas operativas para agentes de código.

---

## 1. Roadmap en 6 Fases

| Fase | Nombre | Entregables Principales | Niveles de Prueba Ejecutados |
| :---: | :--- | :--- | :--- |
| **Fase 0** | **Diseño Inicial** *(Actual)* | `README.md`, `AGENTS.md`, `docs/01..07`, `.gitignore`, repositorio público GitHub | Revisión de consistencia documental, DDL y enlaces |
| **Fase 1** | **Infraestructura, BD MySQL 8.4, Schemas y Simulador** | `deploy/` Docker Compose (`db` MySQL 8.4 + `api` PHP 8.4 + `proxy`), migración DDL, seeds base (`sistemas_fuente`, `periodos`, `almacenamientos`), `schemas/` Draft 2020-12 y XSD, `MockSources` (`/mock/*`), `tests/Fixtures/` | Validación sintáctica DDL en MySQL 8.4 real + smoke de arranque de contenedores y endpoints `/mock/*` |
| **Fase 2** | **Núcleo Adaptadores, Validación, Drift/Cuarentena, XML y Seguridad (TDD)** | `OpisJsonSchemaValidator`, adaptadores `v1`/`v2`, *Tolerant Reader* (`ext`), `SourceOfTruthPolicy`, `HardenedXmlParser`, transformadores JSON↔XML/CSV, seguridad (`Argon2id`, `htmlspecialchars`, RFC 9457) | **Nivel 1 Unitarias (≥ 84 casos)** siguiendo ciclo Red-Green-Refactor |
| **Fase 3** | **Persistencia PDO, Reconciliación, `ArchiveStorage` y API Slim 4 (TDD)** | Repositorios PDO (`Staging`, `UPSERT`, `calificacion_historial`, `Replay`), 6 consultas SQL+JSON, `ArchiveStorageInterface` (`LocalMount`, `S3Compatible`, `RemoteHttp`), cliente HTTP `HttpSourceClient` y endpoints `/api/v1/*` | **Nivel 1 (≥ 84)** + **Nivel 2 Integración MySQL 8.4 real (≥ 48)** con aserciones `EXPLAIN` |
| **Fase 4** | **Frontend React/TS + Aceptación E2E** | SPA React+TS: buscador académico y Kardex JSON/HTML, panel de sincronización `v1`/`v2`, monitor de *schema drift* y cuarentena con *replay*, import/export XML | `tsc --noEmit` + `vite build` + **Nivel 4 Aceptación/Playwright (≥ 10 escenarios)** |
| **Fase 5** | **Despliegue en VPS, Smoke Tests y Cierre Académico** | Dominio + TLS automático, montaje/conexión de almacenamiento desacoplado en VPS, Smoke Tests post-deploy y documento final de evidencias A–H + *Drift* | **Nivel 3 Smoke Tests (<30s)** + corrida completa de niveles 1–4 |

---

## 2. *Definition of Done* (DoD) por Fase

Ninguna fase puede declararse completada sin verificar sus criterios objetivos:

- **DoD Fase 1**: `docker compose up` levanta MySQL 8.4 y PHP-FPM sin errores; el DDL crea las 13 tablas, columnas `VIRTUAL`, índice multivaluado `idx_calif_competencias` y `FULLTEXT`; `/mock/{admision,matricula,lms}/...` responden JSON válidos.
- **DoD Fase 2**: Las ≥ 84 pruebas unitarias de validadores Draft 2020-12, adaptadores `v1`/`v2`, Tolerant Reader (`ext`), XSD, anti-XXE, transformadores, reconciliación y seguridad pasan al 100% con **≥ 85% de cobertura** en el núcleo.
- **DoD Fase 3**: Las ≥ 48 pruebas de integración contra MySQL 8.4 real pasan al 100%; `EXPLAIN FORMAT=JSON` confirma uso de índices (`idx_estudiantes_beca`, `idx_calif_competencias`, `ftx_asignaturas_texto`); *replay* de cuarentena, `calificacion_historial` y `ArchiveStorageInterface` verificados.
- **DoD Fase 4**: `tsc --noEmit` y `vite build` limpios; los ≥ 10 escenarios críticos de aceptación E2E/Playwright pasan sobre Docker Compose; cero usos de `dangerouslySetInnerHTML`.
- **DoD Fase 5**: Aplicación servida bajo HTTPS en el dominio del VPS; los ≥ 8 Smoke Tests pasan en producción; evidencias completas de los Requisitos A–H y demostración de cambio de estructura (`lms-v1` → `lms-v2` + *drift* + cuarentena) documentadas.

---

## 3. Guardrails Operativos para Desarrollo Agéntico

1. **Disciplina de cambios incrementales**: Cada tarea debe abordar una sola historia o módulo acotado junto con sus pruebas TDD correspondientes.
2. **Convención de commits**: Usar **Conventional Commits** (`docs:`, `feat:`, `test:`, `fix:`, `chore:`, `refactor:`).
3. **Verificación antes de reportar éxito**:
   - No afirmar que una prueba, consulta o `EXPLAIN` pasa sin haberlo ejecutado tras el último cambio.
   - Si falta alguna credencial o infraestructura externa (ej. bucket S3 remoto del VPS), reportar el bloqueo en lugar de simular resultados de producción.
4. **Higiene de secretos**: Nunca versionar contraseñas, tokens ni `.env` reales; mantener únicamente `.env.example`.
5. **Protección de arquitectura**: Cualquier intento de usar un ORM que oculte PDO, saltarse el pipeline de *staging*/cuarentena, almacenar rutas absolutas en `ingesta_lotes`/`reportes_archivados` o debilitar la política anti-XXE viola [AGENTS.md](../AGENTS.md) y debe detenerse para consulta.
