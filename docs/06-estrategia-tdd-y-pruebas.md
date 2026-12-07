# 06 — Estrategia TDD y Matriz de Pruebas en 4 Niveles

Este documento responde al **Requisito Técnico Común H** y fija el esquema obligatorio de **Desarrollo Guiado por Pruebas (TDD)** en **4 niveles de integración**.

> **Alcance de la fase actual:** En esta fase de *Diseño Inicial* **todavía no se escribe código de pruebas ni implementación**. Este documento justifica la integración de TDD en cada componente, define los fixtures requeridos y delimita la **matriz cuantitativa inicial** de pruebas por módulo y nivel.

---

## 1. Justificación de TDD (Red → Green → Refactor) por Componente

Aplicamos TDD estricto en **Backend y Base de Datos** (sin requerir pruebas unitarias en componentes visuales React) por razones directas de diseño:

1. **Contratos JSON Schema Draft 2020-12 (Requisitos A y B):**
   - *Por qué TDD:* Un contrato permisivo deja pasar datos corruptos hacia columnas `VIRTUAL` o silencia campos faltantes. Escribir primero casos **válidos, inválidos y límite** (*Red*) verifica que `opis/json-schema` rechace cada violación antes de implementar los casos de uso (*Green*).
2. **Reto de Defensa: `SchemaDriftDetector`, Adaptadores `v1`/`v2`, *Tolerant Reader* (`ext`) y Alias Auditados:**
   - *Por qué TDD:* Cuando una API REST renombra un atributo, los fallos silenciosos (`?? 0` / `?? null`) son difíciles de notar a simple vista. Probar primero renombres de campos obligatorios (cuarentena con `missing_required` + `unexpected_keys`), renombres/adiciones opcionales (`ext` + `drift_advertencia`) y *replay* con alias auditados garantiza **cero fallos silenciosos**.
3. **Normativa UNEG (`UnegGradeConverter` Art. 27, `OB`/`NP`/`A`/`NA`, Índice Art. 34) y *Source of Truth*:**
   - *Por qué TDD:* Los límites exactos de la tabla del Art. 27 (`54.99% → 5` vs `55.00% → 6`), la exclusión de `OB`/`0 UC` con inclusión de reprobadas en el Índice Art. 34, y el enriquecimiento parcial de `bseuneg` sin pisar identidad CACE requieren pruebas deterministas antes de persistir.
4. **Intercambio XML/XSD y Blindaje Anti-XXE (Requisitos F y G):**
   - *Por qué TDD:* Las vulnerabilidades XXE, *Billion Laughs* y errores de mapeo `@cedula` deben bloquearse con payloads hostiles desde el minuto cero antes de exponer `/api/v1/import/acta-xml`.
5. **Reconciliación UPSERT por `cedula`, `dependencia_faltante`, `calificacion_historial` y Consultas SQL+JSON (Requisitos D y E):**
   - *Por qué TDD:* Validar idempotencia por `cedula`, cuarentena por orden de llegada, historial `OB → definitiva`, y aserciones `EXPLAIN FORMAT=JSON` sobre `VIRTUAL` / índice multivaluado / `FULLTEXT` / `JSON_TABLE` exige ejecutar contra **MySQL 8.4 real**.
6. **`ArchiveStorageInterface` (`.env` refs), Privacidad Kardex y RFC 9457 (Requisitos C y G):**
   - *Por qué TDD:* Verifica que no existan rutas absolutas ni secretos en BD, que `finfo`/SHA-256 validen cada archivo, que el Kardex por `cedula` devuelva `401` sin login mientras catálogo/agregados responden `200`, y que todo error HTTP devuelva `application/problem+json`.

---

## 2. Los 4 Niveles de Prueba del Proyecto

```mermaid
flowchart TB
    N4["Nivel 4: Aceptación y E2E (10 escenarios críticos / Playwright + API)"]
    N3["Nivel 3: Smoke Tests Post-Deploy (8 checks HTTP/CLI menores a 30s)"]
    N2["Nivel 2: Integración Real MySQL 8.4 + Slim + ArchiveStorage (52 casos)"]
    N1["Nivel 1: Unitarias PHPUnit 11 sin BD ni Red (94 casos)"]
    N1 --> N2 --> N3 --> N4
```

| Nivel | Herramienta Principal | Entorno de Ejecución | Frecuencia / Gate |
| :--- | :--- | :--- | :--- |
| **1. Unitarias** | PHPUnit 11 | PHP en memoria (sin MySQL ni red) | En cada ciclo Red-Green-Refactor (`<5s`) |
| **2. Integración** | PHPUnit 11 + MySQL 8.4 LTS | Contenedor efímero MySQL 8.4 + Slim in-process + disco temporal | Antes de cada commit/PR de Backend o BD (`<45s`) |
| **3. Smoke Tests** | Script PHP/Bash HTTP + CLI | Stack Docker Compose levantado (local y VPS post-deploy) | Post-build y post-deploy en VPS (`<30s`) |
| **4. Aceptación / E2E** | Playwright (mínimo crítico) + Suite Aceptación API | Docker Compose completo (Caddy + React + Slim + MySQL 8.4) | Cierre de fase y previo a entrega/producción |

---

## 3. Matriz Cuantitativa de Presupuesto Inicial de Pruebas

| Módulo / Sección del Sistema | Nivel 1: Unitarias | Nivel 2: Integración | Nivel 3: Smoke | Nivel 4: Aceptación / E2E | Criterio Clave de Verificación |
| :--- | :---: | :---: | :---: | :---: | :--- |
| **1. Validadores JSON Schema (`sources/` 4 fuentes + `canonical/` + `reporte_kardex`)** | **22** *(8V / 10I / 4L)* | — | — | — | Valida `cace_admision-v1`, `bseuneg-v1`, `cace_control-v1`, `lms_evaluacion-v1/v2`, perfiles, detalle y Kardex UNEG; rechaza tipos rotos, faltantes y rangos inválidos. |
| **2. `SchemaDriftDetector`, Adaptadores `v1`/`v2`, *Tolerant Reader* (`ext`) y Alias** | **20** *(6V / 8I / 6L)* | — | — | — | Detecta renombre de atributo obligatorio (`missing_required` + `unexpected_keys` → cuarentena), renombre/aditivo opcional (`ext` + `drift_advertencia`), alias auditado y `v2`. |
| **3. Validador XSD (`acta-academica.xsd`) + Blindaje Anti-XXE / Depth** | **10** *(2V / 5I / 3L)* | — | — | — | Bloquea `<!DOCTYPE`, `<!ENTITY`, *Billion Laughs*, payload `>2MiB`, profundidad `>25` y XML inválido contra XSD (`@cedula`, `1..10`). |
| **4. Transformadores JSON ↔ XML / CSV y Reportes Kardex UNEG** | **12** *(5V / 3I / 4L)* | — | — | — | Round-trip acta JSON↔XML sin pérdida, serialización de `OB`/`NP`/`A`/`NA`, opcionales ausentes y neutralización de inyección CSV. |
| **5. Normativa UNEG (`UnegGradeConverter`, Índice Art. 34, *Source of Truth*)** | **16** *(6V / 4I / 6L)* | — | — | — | Tabla Art. 27 (`54.99%→5` vs `55.00%→6`), talleres `0 UC` (`A/NA`), advertencias no bloqueantes (`>25%` / `<75%`), precedencia 4 fuentes y cálculo Índice Art. 34. |
| **6. `ArchiveStorage` Claves/MIME/`.env` y Seguridad (`Argon2id`, RBAC, HTML, RFC 9457)** | **14** *(5V / 6I / 3L)* | — | — | — | Validación `finfo`, `SHA-256`, rechazo de secretos planos en config, escapado `<script>` en HTML PHP, Argon2id, bloqueo RBAC y `problem+json`. |
| **7. Esquema MySQL 8.4 DDL UNEG, Constraints `FK` / `CHECK` / `UNIQUE`** | — | **8** *(3V / 4I / 1L)* | — | — | 10 estatus CACE, taller `0 UC`, coherencia `tipo_resultado` vs `nota_definitiva 1..10`, array `competencias`, `UNIQUE cedula` y rechazo de JSON inválido. |
| **8. Repositorios PDO: Staging, UPSERT `cedula`, `bseuneg`, `dependencia_faltante`, Historial y *Replay*** | — | **14** *(6V / 5I / 3L)* | — | — | Idempotencia por `cedula`, enriquecimiento parcial `bseuneg`, cuarentena `dependencia_faltante`, `calificacion_historial` (`OB→numerica`) y *replay* con alias. |
| **9. Consultas SQL+JSON (Kardex Art. 34, `VIRTUAL`, Multivaluado, `FULLTEXT`, `JSON_TABLE`, Drift)** | — | **10** *(6V / 0I / 4L)* | — | — | Exactitud de las 6 consultas UNEG + aserciones `EXPLAIN FORMAT=JSON` confirmando uso de índices y cero *table scans* indebidos. |
| **10. Drivers `ArchiveStorage` (`LocalMount` + Remotos `S3`/`RemoteHTTP` + `.env`)** | — | **6** *(3V / 2I / 1L)* | — | — | Escritura/lectura/verificación `SHA-256` en disco separado temporal, mocks HTTP S3/remoto y resolución de credenciales vía `.env`. |
| **11. Endpoints HTTP Slim 4 In-Process (4 fuentes `/mock/*`, toggle cambio atributo, privacidad RBAC, XML)** | — | **14** *(6V / 6I / 2L)* | — | — | Sincronización ordenada, flujo en vivo de atributo renombrado → cuarentena → alias → *replay*, `401` en Kardex anónimo vs `200` en agregados públicos, XML y RFC 9457. |
| **12. Infraestructura, Salud, Privacidad y Guardias Post-Deploy** | — | — | **8** *(6V / 1I / 1L)* | — | `/api/v1/health`, `/mock/*` activo, SPA `200`, estadísticas agregadas públicas `200`, Kardex anónimo `401`, sync anónimo `401`, export XML autenticado y `nosniff`. |
| **13. Flujos Críticos E2E en Docker Compose (API + Playwright Mínimo)** | — | — | — | **10** *(6V / 3I / 1L)* | Sincronización ordenada 4 fuentes, **demo completa del Reto de Defensa en UI** (toggle cambio de atributo → alerta/cuarentena → alias → *replay*), login + Kardex `cedula` Art. 34, `OB→definitiva`, import XML vs XXE, archivado reporte. |
| **TOTAL MÍNIMO GARANTIZADO** | **94** | **52** | **8** | **10** | **164 casos/verificaciones automatizadas en los 4 niveles** |

*(Nomenclatura: **V** = Casos Válidos, **I** = Casos Inválidos/Seguridad, **L** = Casos Límite).*

### Metas de Cobertura (Code Coverage) en Backend
- **`Domain/` + Adaptadores `v1`/`v2` + `SchemaDriftDetector` + `UnegGradeConverter` + Validadores + Transformadores + Seguridad**: **≥ 85% de líneas** (y **100%** en rutas críticas anti-XXE, detección de atributo renombrado y validadores de esquema).
- **`Infrastructure/Repositories/`**: cubierto mediante **Nivel 2 (Integración contra MySQL 8.4 real)**.
- **Frontend React**: sin presupuesto de pruebas unitarias; validado con `tsc --noEmit`, `vite build` y **Nivel 4 (Playwright)** en flujos críticos.

---

## 4. Taxonomía de Fixtures y Datos de Prueba (Requisito H)

Durante las Fases 1 y 2 se creará `tests/Fixtures/` con:
1. **Fixtures Válidos UNEG:** respuestas de `cace_admision-v1`, `bseuneg-v1`, `cace_control-v1`, `lms_evaluacion-v1`, `lms_evaluacion-v2` y actas XML válidas (`@cedula`).
2. **Fixtures del Reto Obligatorio y Evolución:** payload `lms_evaluacion-v1` con atributo obligatorio renombrado (`nota_porcentual` → `calificacion_porcentaje`), atributo opcional renombrado (`porcentaje_asistencia` → `asistencia_pct`), lote mixto (válidos + cuarentena), evento con `dependencia_faltante`, intento de sobrescritura de identidad CACE desde `lms_evaluacion`/`cace_control`, enriquecimiento parcial `bseuneg` y rectificación `OB` → definitiva `8`.
3. **Fixtures Inválidos y Límite UNEG:** bordes `54.99%` (`5` reprobado) vs `55.00%` (`6` aprobado), `0%` (`1`), `100%` (`10`), taller `0 UC` con `A`/`NA`, actividad `> 25%` ponderación / asistencia `< 75%`, estudiante sin beneficio `BSEUNEG`, ausencia de `cedula` y Unicode/diacríticos.
4. **Payloads Maliciosos:** XML con `<!DOCTYPE` / `<!ENTITY` (*XXE* y *Billion Laughs*), intentos SQLi en filtros, `<script>` en observaciones/nombres y fórmulas `=CMD(...)` para exportación CSV.

> **Evidencia académica (Requisito H):** Cada corrida generará reporte claro detallando entrada, resultado esperado y resultado obtenido para casos válidos, inválidos, límite y reto de cambio de atributo.
