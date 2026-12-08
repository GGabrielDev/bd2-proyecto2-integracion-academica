# 07 — Roadmap de Implementación y Guardrails Agénticos

Este documento define las **6 fases secuenciales de construcción** hasta desplegar el integrador académico con **UNEG como sistema destino** (Equipo 3) en producción sobre el VPS y las reglas operativas para agentes de código.

---

## 1. Roadmap en 6 Fases

| Fase | Nombre | Entregables Principales | Niveles de Prueba Ejecutados |
| :---: | :--- | :--- | :--- |
| **Fase 0** | **Diseño Inicial** *(Actual)* | `README.md`, `AGENTS.md`, `docs/01..07`, `.gitignore`, bitácoras en `logs/` | Revisión de consistencia documental, DDL UNEG y enlaces |
| **Fase 1** | **Infraestructura, BD MySQL 8.4, Schemas y Simulador Externo** | `deploy/` Docker Compose (`db` MySQL 8.4 + `api` PHP 8.4 + `proxy` Caddy + volumen `/mnt/acervo-archivos`), migración DDL destino UNEG, seeds base (`4` fuentes externas `ext_*`, lapsos, unidades curriculares, `almacenamientos` con refs `.env`), `schemas/` Draft 2020-12 (`canonical/` + `sources/` referencial) y XSD, `MockSources` (`/mock/ext-*` JSON/XML + toggle cambio atributo), `tests/Fixtures/` | Validación sintáctica DDL en MySQL 8.4 real + smoke de arranque de contenedores y endpoints `/mock/ext-*` |
| **Fase 2** | **Capa de Adaptación, Validación Canónica, Normativa UNEG, XML y Seguridad (TDD)** | Adaptadores `ext_admision`, `ext_bienestar`, `ext_registro`, `ext_lms` (JSON `v1`/`v2` y XML), `OpisJsonSchemaValidator` (canónico Draft 2020-12), `UnegGradeConverter` (`0-20`/`0-100` → Art. 27 `1..10`, `OB`/`NP`/`A`/`NA`, Índice Art. 34), `SourceOfTruthPolicy`, `HardenedXmlParser`, transformadores JSON↔XML/CSV, seguridad (`Argon2id`, `htmlspecialchars`, `.env` secrets, errores HTTP/JSON estándar + log) | **Nivel 1 Unitarias (≥ 94 casos)** siguiendo ciclo Red-Green-Refactor |
| **Fase 3** | **Persistencia PDO, Reconciliación, `ArchiveStorage` y API Slim 4 (TDD)** | Repositorios PDO (bitácora `ingesta_eventos`, UPSERT `cedula`, `ext_bienestar` parcial, `dependencia_faltante`, `calificacion_historial`), 6 consultas SQL+JSON, `ArchiveStorageInterface` (`LocalMount` predeterminado + `S3Compatible`, `RemoteHttp`), cliente HTTP `HttpSourceClient`, middleware privacidad Kardex vs agregados públicos y endpoints `/api/v1/*` | **Nivel 1 (≥ 94)** + **Nivel 2 Integración MySQL 8.4 real (≥ 52)** con aserciones `EXPLAIN` |
| **Fase 4** | **Frontend React/TS + Aceptación E2E** | SPA React+TS: catálogo y estadísticas `JSON_TABLE` públicas, login RBAC, Kardex UNEG protegido por `cedula` con Índice Art. 34, panel de sincronización ordenada, monitor de bitácora de ingesta/errores de adaptación (toggle `/mock/config`, registro inmediato de fallos) e import/export XML | `tsc --noEmit` + `vite build` + **Nivel 4 Aceptación/Playwright (≥ 10 escenarios)** |
| **Fase 5** | **Despliegue en VPS, Smoke Tests y Cierre Académico** | Dominio + TLS automático Caddy, montaje `/mnt/acervo-archivos` (o perfil remoto configurado en `.env`), Smoke Tests post-deploy y documento final de evidencias A–H + adaptación de fuentes externas y cambios de atributo | **Nivel 3 Smoke Tests (<30s, ≥ 8 checks)** + corrida completa de niveles 1–4 |

---

## 2. *Definition of Done* (DoD) por Fase

Ninguna fase puede declararse completada sin verificar sus criterios objetivos:

- **DoD Fase 1**: `docker compose up` levanta Caddy, PHP 8.4-FPM y MySQL 8.4 sin errores; el DDL crea las 13 tablas destino UNEG (`cedula` única, 10 estatus CACE, escala `1..10`, talleres `0 UC`, `VIRTUAL`, índice multivaluado `idx_calif_competencias` y `FULLTEXT`); `/mock/ext-{admision,bienestar,registro,lms}/...` responden payloads JSON y XML externos válidos.
- **DoD Fase 2**: Las ≥ 94 pruebas unitarias de adaptadores `ext_*` JSON/XML, validadores canónicos Draft 2020-12, `UnegGradeConverter`, XSD, anti-XXE, transformadores, seguridad y política de errores pasan al 100% con **≥ 85% de cobertura** en el núcleo.
- **DoD Fase 3**: Las ≥ 52 pruebas de integración contra MySQL 8.4 real pasan al 100%; `EXPLAIN FORMAT=JSON` confirma uso de índices (`uq_estudiantes_cedula`, `idx_estudiantes_beneficio`, `idx_calif_competencias`, `ftx_asignaturas_texto`); `dependencia_faltante`, `calificacion_historial`, aislamiento de errores por registro en lote, privacidad Kardex (`401` anónimo) y `ArchiveStorageInterface` verificados.
- **DoD Fase 4**: `tsc --noEmit` y `vite build` limpios; los ≥ 10 escenarios críticos de aceptación E2E/Playwright pasan sobre Docker Compose (incluyendo el flujo de cambio de atributo sin inserción errónea en BD); cero usos de `dangerouslySetInnerHTML`.
- **DoD Fase 5**: Aplicación servida bajo HTTPS en el dominio del VPS; los ≥ 8 Smoke Tests pasan en producción; evidencias completas de los Requisitos A–H y del flujo de adaptación/manejo de errores documentadas.

---

## 3. Guardrails Operativos para Desarrollo Agéntico

1. **Disciplina de cambios incrementales**: Cada tarea debe abordar una sola historia o módulo acotado junto con sus pruebas TDD correspondientes.
2. **Convención de commits**: Usar **Conventional Commits** (`docs:`, `feat:`, `test:`, `fix:`, `chore:`, `refactor:`).
3. **Verificación antes de reportar éxito**:
   - No afirmar que una prueba, consulta o `EXPLAIN` pasa sin haberlo ejecutado tras el último cambio.
   - Si falta alguna credencial o infraestructura externa (ej. bucket S3 remoto del VPS o Docker local aún no instalado), reportar el bloqueo en lugar de simular resultados de producción.
4. **Higiene de secretos**: Nunca versionar contraseñas, tokens ni `.env` reales; tampoco almacenar secretos en texto plano dentro de MySQL (`config_json`), manteniendo referencias a variables de `.env` y `.env.example`.
5. **Protección de arquitectura**: Cualquier intento de usar un ORM que oculte PDO, rechazar ciegamente en entrada antes de intentar adaptar, silenciar errores de campos obligatorios con valores por defecto en BD, reintroducir `carnet`, exponer Kardex individuales sin login, almacenar rutas absolutas en BD o debilitar la política anti-XXE viola [AGENTS.md](../AGENTS.md) y debe detenerse para consulta.
