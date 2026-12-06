# 07 — Roadmap de Implementación y Guardrails Agénticos

Este documento define las **6 fases secuenciales de construcción** hasta llevar el producto a producción en el VPS y las reglas operativas para agentes de código.

---

## 1. Roadmap en 6 Fases

| Fase | Nombre | Entregables Principales | Niveles de Prueba Ejecutados |
| :---: | :--- | :--- | :--- |
| **Fase 0** | **Diseño Inicial** *(Actual)* | `README.md`, `AGENTS.md`, `docs/01..07`, `.gitignore`, repositorio público GitHub | Revisión de consistencia documental y enlaces |
| **Fase 1** | **Base Infraestructura, BD y Contratos** | `deploy/` Docker Compose (`db` MySQL 8.4 + `api` PHP 8.4 + `proxy`), migración DDL inicial, seeds base, archivos `schemas/**/*.json` y `schemas/xml/resource-dc.xsd`, `tests/Fixtures/` | Validación sintáctica DDL en MySQL 8.4 real + smoke de arranque de contenedores |
| **Fase 2** | **Núcleo Dominio, Validación, XML y Seguridad (TDD)** | `OpisJsonSchemaValidator`, `HardenedXmlParser`, transformadores `JSON ↔ XML / JSON-LD / CSV`, DTOs con opcionales, seguridad (`Argon2id`, escapado HTML, RFC 9457) | **Nivel 1 Unitarias (≥ 70 casos)** siguiendo Red-Green-Refactor |
| **Fase 3** | **Persistencia PDO, Storage Desacoplado y API Slim 4 (TDD)** | `MediaStorageInterface` + drivers (`LocalMount`, `S3Compatible`, `RemoteHttp`), repositorios PDO, 6 consultas SQL+JSON, endpoints `/api/v1/*` | **Nivel 1 completo (≥ 82)** + **Nivel 2 Integración MySQL 8.4 real (≥ 44)** con aserciones `EXPLAIN` |
| **Fase 4** | **Frontend React/TS + Aceptación E2E** | Portal público de catálogo/búsqueda facetada, visor/reproductor `HTTP Range`, panel admin autenticado, import/export JSON y XML | `tsc --noEmit` + `vite build` + **Nivel 4 Aceptación/Playwright (≥ 10 escenarios)** |
| **Fase 5** | **Despliegue en VPS, Smoke Tests y Cierre Académico** | Configuración dominio + TLS automático, montaje de almacenamiento externo en VPS, ejecución de Smoke Tests post-deploy, reporte final de evidencias A–H | **Nivel 3 Smoke Tests (<30s)** + corrida completa de niveles 1–4 |

---

## 2. *Definition of Done* (DoD) por Fase

Ninguna fase puede marcarse como terminada sin cumplir estos criterios objetivos:

- **DoD Fase 1**: `docker compose up` levanta MySQL 8.4 sin errores; el script DDL crea las 9 tablas, columnas `VIRTUAL`, índice multivaluado y `FULLTEXT`; los fixtures semilla cargan limpiamente.
- **DoD Fase 2**: Las pruebas unitarias de validadores Draft 2020-12, XSD, anti-XXE, transformadores, DTOs y seguridad pasan al 100% con **≥ 85% de cobertura** en el núcleo de dominio/validación.
- **DoD Fase 3**: Todas las pruebas de integración contra MySQL 8.4 real pasan al 100%; `EXPLAIN FORMAT=JSON` confirma uso de índices (`isbn_virtual`, `idx_recursos_idiomas`, `licencia_virtual`, `ftx_recursos_texto`); almacenamiento desacoplado probado con carga y lectura `HTTP Range 206`.
- **DoD Fase 4**: Build de producción React limpio (`tsc` sin errores); los 10 escenarios críticos de aceptación E2E/Playwright pasan sobre Docker Compose; cero usos de `dangerouslySetInnerHTML`.
- **DoD Fase 5**: Aplicación accesible vía HTTPS en el dominio del VPS; Smoke Tests en verde contra producción; reporte final documentando los Requisitos Técnicos Comunes A–H con resultados esperados vs. obtenidos.

---

## 3. Guardrails Operativos para Desarrollo Agéntico

1. **Disciplina de cambios incrementales**: Cada tarea o PR agéntico debe acotarse a una sola historia o módulo coherente, acompañado de sus pruebas TDD correspondientes.
2. **Convención de commits**: Usar **Conventional Commits** en español o inglés consistente (`docs:`, `feat:`, `test:`, `fix:`, `chore:`, `refactor:`).
3. **Verificación antes de reportar éxito**:
   - No afirmar que una prueba o consulta pasa sin haberla ejecutado después del último cambio.
   - Si una herramienta o dependencia de infraestructura (ej. credenciales S3 del VPS) no está disponible todavía, detenerse y reportarlo en lugar de simular resultados como reales en producción.
4. **Higiene de secretos**: Nunca versionar contraseñas, claves privadas, tokens JWT ni `.env` reales; mantener únicamente `.env.example` documentado.
5. **Protección de arquitectura**: Cualquier intento de introducir un ORM que oculte PDO, mover metadatos específicos fuera de `metadatos_json` hacia tablas satélite rígidas, o guardar rutas locales absolutas en `recursos` viola los invariantes de [AGENTS.md](../AGENTS.md) y requiere revisión explícita antes de implementarse.
