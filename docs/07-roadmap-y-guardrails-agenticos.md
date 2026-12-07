# 07 — Roadmap de Implementación y Guardrails Agénticos

Este documento define las **6 fases secuenciales de construcción** hasta desplegar el integrador académico **UNEG (Equipo 3)** en producción sobre el VPS y las reglas operativas para agentes de código.

---

## 1. Roadmap en 6 Fases

| Fase | Nombre | Entregables Principales | Niveles de Prueba Ejecutados |
| :---: | :--- | :--- | :--- |
| **Fase 0** | **Diseño Inicial** *(Actual)* | `README.md`, `AGENTS.md`, `docs/01..07`, `.gitignore`, bitácoras en `logs/` | Revisión de consistencia documental, DDL UNEG y enlaces |
| **Fase 1** | **Infraestructura, BD MySQL 8.4, Schemas y Simulador UNEG** | `deploy/` Docker Compose (`db` MySQL 8.4 + `api` PHP 8.4 + `proxy` Caddy + volumen `/mnt/acervo-archivos`), migración DDL UNEG, seeds base (`4` fuentes UNEG, lapsos, unidades curriculares, `almacenamientos` con refs `.env`), `schemas/` Draft 2020-12 y XSD, `MockSources` (`/mock/*` + toggle cambio atributo), `tests/Fixtures/` | Validación sintáctica DDL en MySQL 8.4 real + smoke de arranque de contenedores y endpoints `/mock/*` |
| **Fase 2** | **Núcleo Adaptadores, `SchemaDriftDetector`, Normativa UNEG, XML y Seguridad (TDD)** | `OpisJsonSchemaValidator`, `SchemaDriftDetector`, adaptadores `4` fuentes + `lms v1/v2`, *Tolerant Reader* (`ext`), `UnegGradeConverter` (Art. 27, `OB`/`NP`/`A`/`NA`, Índice Art. 34), `SourceOfTruthPolicy`, `HardenedXmlParser`, transformadores JSON↔XML/CSV, seguridad (`Argon2id`, `htmlspecialchars`, `.env` secrets, RFC 9457) | **Nivel 1 Unitarias (≥ 94 casos)** siguiendo ciclo Red-Green-Refactor |
| **Fase 3** | **Persistencia PDO, Reconciliación, `ArchiveStorage` y API Slim 4 (TDD)** | Repositorios PDO (`Staging`, UPSERT `cedula`, `bseuneg` parcial, `dependencia_faltante`, `calificacion_historial`, `Replay` con alias auditado), 6 consultas SQL+JSON, `ArchiveStorageInterface` (`LocalMount` predeterminado + `S3Compatible`, `RemoteHttp`), cliente HTTP `HttpSourceClient`, middleware privacidad Kardex vs agregados públicos y endpoints `/api/v1/*` | **Nivel 1 (≥ 94)** + **Nivel 2 Integración MySQL 8.4 real (≥ 52)** con aserciones `EXPLAIN` |
| **Fase 4** | **Frontend React/TS + Aceptación E2E** | SPA React+TS: catálogo y estadísticas `JSON_TABLE` públicas, login RBAC, Kardex protegido por `cedula` con Índice Art. 34, panel de sincronización ordenada, **demostrador en vivo de cambio de atributo** (toggle `/mock/config`, alerta drift/cuarentena, registro de alias auditado y *replay*) e import/export XML | `tsc --noEmit` + `vite build` + **Nivel 4 Aceptación/Playwright (≥ 10 escenarios)** |
| **Fase 5** | **Despliegue en VPS, Smoke Tests y Cierre Académico** | Dominio + TLS automático Caddy, montaje `/mnt/acervo-archivos` (o perfil remoto configurado en `.env`), Smoke Tests post-deploy y documento final de evidencias A–H + Reto de Defensa UNEG | **Nivel 3 Smoke Tests (<30s, ≥ 8 checks)** + corrida completa de niveles 1–4 |

---

## 2. *Definition of Done* (DoD) por Fase

Ninguna fase puede declararse completada sin verificar sus criterios objetivos:

- **DoD Fase 1**: `docker compose up` levanta Caddy, PHP 8.4-FPM y MySQL 8.4 sin errores; el DDL crea las 13 tablas UNEG (`cedula` única, 10 estatus CACE, escala `1..10`, talleres `0 UC`, `VIRTUAL`, índice multivaluado `idx_calif_competencias` y `FULLTEXT`); `/mock/{cace-admision,bseuneg,cace-control,lms-evaluacion}/...` responden JSON válidos.
- **DoD Fase 2**: Las ≥ 94 pruebas unitarias de validadores Draft 2020-12, `SchemaDriftDetector`, adaptadores, *Tolerant Reader*, `UnegGradeConverter`, XSD, anti-XXE, transformadores y seguridad pasan al 100% con **≥ 85% de cobertura** en el núcleo.
- **DoD Fase 3**: Las ≥ 52 pruebas de integración contra MySQL 8.4 real pasan al 100%; `EXPLAIN FORMAT=JSON` confirma uso de índices (`uq_estudiantes_cedula`, `idx_estudiantes_beneficio`, `idx_calif_competencias`, `ftx_asignaturas_texto`); `dependencia_faltante`, *replay* con alias auditado, `calificacion_historial`, privacidad Kardex (`401` anónimo) y `ArchiveStorageInterface` verificados.
- **DoD Fase 4**: `tsc --noEmit` y `vite build` limpios; los ≥ 10 escenarios críticos de aceptación E2E/Playwright pasan sobre Docker Compose (incluyendo la demo en vivo de cambio de atributo); cero usos de `dangerouslySetInnerHTML`.
- **DoD Fase 5**: Aplicación servida bajo HTTPS en el dominio del VPS; los ≥ 8 Smoke Tests pasan en producción; evidencias completas de los Requisitos A–H y demostración del reto obligatorio (`lms_evaluacion` con atributo renombrado detectado, cuarentenado, mapeado y recuperado vía *replay*) documentadas.

---

## 3. Guardrails Operativos para Desarrollo Agéntico

1. **Disciplina de cambios incrementales**: Cada tarea debe abordar una sola historia o módulo acotado junto con sus pruebas TDD correspondientes.
2. **Convención de commits**: Usar **Conventional Commits** (`docs:`, `feat:`, `test:`, `fix:`, `chore:`, `refactor:`).
3. **Verificación antes de reportar éxito**:
   - No afirmar que una prueba, consulta o `EXPLAIN` pasa sin haberlo ejecutado tras el último cambio.
   - Si falta alguna credencial o infraestructura externa (ej. bucket S3 remoto del VPS o Docker local aún no instalado), reportar el bloqueo en lugar de simular resultados de producción.
4. **Higiene de secretos**: Nunca versionar contraseñas, tokens ni `.env` reales; tampoco almacenar secretos en texto plano dentro de MySQL (`config_json`), manteniendo referencias a variables de `.env` y `.env.example`.
5. **Protección de arquitectura**: Cualquier intento de usar un ORM que oculte PDO, silenciar atributos renombrados/faltantes con valores por defecto, saltarse el pipeline de *staging*/cuarentena, reintroducir `carnet`, exponer Kardex individuales sin login, almacenar rutas absolutas en BD o debilitar la política anti-XXE viola [AGENTS.md](../AGENTS.md) y debe detenerse para consulta.
