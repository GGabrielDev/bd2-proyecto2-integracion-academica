# 06 — Estrategia TDD y Matriz de Pruebas en 4 Niveles

Este documento responde al **Requisito Técnico Común H** y fija el esquema obligatorio de **Desarrollo Guiado por Pruebas (TDD)** en **4 niveles de integración**.

> **Alcance de la fase actual:** En esta fase de *Diseño Inicial* **todavía no se escribe código de pruebas ni implementación**. Este documento justifica la integración de TDD en cada componente, define los fixtures requeridos y delimita la **matriz cuantitativa inicial** de pruebas por módulo y nivel.

---

## 1. Justificación de TDD (Red → Green → Refactor) por Componente

Aplicamos TDD estricto en **Backend y Base de Datos** (sin requerir pruebas unitarias en componentes visuales React) por razones directas de diseño:

1. **Contratos JSON Schema Draft 2020-12 (Requisitos A y B)**:
   - *Por qué TDD:* Un contrato permisivo deja pasar datos corruptos hacia las columnas `VIRTUAL` o rompe el reporte JSON. Escribir primero los casos **válidos, inválidos y límite** (*Red*) verifica que `opis/json-schema` rechace exactamente cada violación antes de implementar los casos de uso (*Green*).
2. **Adaptadores Versionados (`v1`/`v2`), Tolerant Reader y Cuarentena (Manejo de Cambios)**:
   - *Por qué TDD:* La conversión de escalas (`0–100` → `0–10`), la absorción de atributos desconocidos en `ext` y el aislamiento por registro sin abortar el lote son lógica pura de transformación donde los errores silenciosos son fáciles. Probar primero `lms-v1`, `lms-v2` con *drift* y lotes mixtos (válidos + *breaking*) garantiza determinismo total.
3. **Intercambio XML/XSD y Blindaje Anti-XXE (Requisitos F y G)**:
   - *Por qué TDD:* Las vulnerabilidades XXE, *Billion Laughs* y fallos de mapeo de campos opcionales deben demostrarse con payloads hostiles desde el minuto cero antes de exponer `/api/v1/import/acta-xml`.
4. **Reconciliación UPSERT, Source of Truth e Historial de Calificaciones (Requisitos D y G)**:
   - *Por qué TDD:* Garantizar idempotencia ante re-sincronizaciones, proteger atributos de `admision` frente a actualizaciones de `lms`, y registrar filas en `calificacion_historial` en transacciones atómicas requiere probar contra **MySQL 8.4 real** desde la fase de persistencia.
5. **Consultas SQL+JSON e Índices en MySQL 8.4 (Requisito E)**:
   - *Por qué TDD:* Los índices sobre columnas `VIRTUAL`, el índice multivaluado `ARRAY` y `JSON_TABLE` exigen concordancia exacta de tipos y `CAST`. Incluir aserciones sobre `EXPLAIN FORMAT=JSON` en pruebas de integración evita degradación a *full table scans*.
6. **`ArchiveStorageInterface` y Endpoints Slim RFC 9457 (Requisitos C y G)**:
   - *Por qué TDD:* Verifica que nunca se filtren rutas del SO, que `finfo`/SHA-256 validen cada archivo archivado y que todo error HTTP devuelva `application/problem+json` sin *stack traces*.

---

## 2. Los 4 Niveles de Prueba del Proyecto

```mermaid
flowchart TB
    N4["Nivel 4: Aceptación y E2E (10 escenarios críticos / Playwright + API)"]
    N3["Nivel 3: Smoke Tests Post-Deploy (8 checks HTTP/CLI menores a 30s)"]
    N2["Nivel 2: Integración Real MySQL 8.4 + Slim + ArchiveStorage (48 casos)"]
    N1["Nivel 1: Unitarias PHPUnit 11 sin BD ni Red (84 casos)"]
    N1 --> N2 --> N3 --> N4
```

| Nivel | Herramienta Principal | Entorno de Ejecución | Frecuencia / Gate |
| :--- | :--- | :--- | :--- |
| **1. Unitarias** | PHPUnit 11 | PHP en memoria (sin MySQL ni red) | En cada ciclo Red-Green-Refactor (`<5s`) |
| **2. Integración** | PHPUnit 11 + MySQL 8.4 LTS | Contenedor efímero MySQL 8.4 + Slim in-process + disco temporal | Antes de cada commit/PR de Backend o BD (`<45s`) |
| **3. Smoke Tests** | Script PHP/Bash HTTP + CLI | Stack Docker Compose levantado (local y VPS post-deploy) | Post-build y post-deploy en VPS (`<30s`) |
| **4. Aceptación / E2E** | Playwright (mínimo crítico) + Suite Aceptación API | Docker Compose completo (Proxy + React + Slim + MySQL 8.4) | Cierre de fase y previo a entrega/producción |

---

## 3. Matriz Cuantitativa de Presupuesto Inicial de Pruebas

La siguiente matriz delimita **qué partes del sistema llevan qué niveles y cuántas pruebas mínimas** (desglosadas en casos **válidos**, **inválidos** y **límite**):

| Módulo / Sección del Sistema | Nivel 1: Unitarias | Nivel 2: Integración | Nivel 3: Smoke | Nivel 4: Aceptación / E2E | Criterio Clave de Verificación |
| :--- | :---: | :---: | :---: | :---: | :--- |
| **1. Validadores JSON Schema (`sources/` + `canonical/` + `reporte_kardex`)** | **20** *(6V / 10I / 4L)* | — | — | — | Valida `admision-v1`, `matricula-v1`, `lms-v1/v2`, perfiles, detalle de calificación y reporte Kardex; rechaza tipos rotos, faltantes y rangos inválidos. |
| **2. Adaptadores Versionados (`v1`/`v2`), Tolerant Reader (`ext`) y Drift** | **16** *(5V / 5I / 6L)* | — | — | — | Mapea `v1` y `v2` al mismo canónico, convierte escalas `0–100`→`0–10`, absorbe aditivos en `ext` con alerta y aísla *breaking* para cuarentena. |
| **3. Validador XSD (`acta-academica.xsd`) + Blindaje Anti-XXE / Depth** | **10** *(2V / 5I / 3L)* | — | — | — | Bloquea `<!DOCTYPE`, `<!ENTITY`, *Billion Laughs*, payload `>2MiB`, profundidad `>25` y XML inválido contra XSD. |
| **4. Transformadores JSON ↔ XML / CSV y Reportes Kardex** | **12** *(5V / 3I / 4L)* | — | — | — | Round-trip acta JSON↔XML sin pérdida, cálculo de promedio ponderado, opcionales ausentes y neutralización de inyección CSV. |
| **5. Lógica de Reconciliación (*Source of Truth* y Escalas)** | **12** *(5V / 4I / 3L)* | — | — | — | Reglas de precedencia (`admision` vs `lms`), detección de cambio de nota para historial y manejo determinista de bordes `0` y `10`. |
| **6. `ArchiveStorage` Claves/MIME y Seguridad (`Argon2id`, RBAC, HTML, RFC 9457)** | **14** *(5V / 6I / 3L)* | — | — | — | Validación `finfo`, cálculo `SHA-256`, escapado `<script>` en HTML PHP, verificación Argon2id, bloqueo RBAC y formato `problem+json`. |
| **7. Esquema MySQL 8.4 DDL, Constraints `FK` / `CHECK` / `UNIQUE`** | — | **8** *(3V / 4I / 1L)* | — | — | Rechazo de JSON no-objeto, ausencia `schema_version`, `nota_final > 10`, duplicado natural y restricciones `FK`. |
| **8. Repositorios PDO: Staging, UPSERT, Source of Truth, Historial y Replay** | — | **12** *(6V / 4I / 2L)* | — | — | Idempotencia al re-sincronizar, preservación de `payload_raw_json`, inserción en `calificacion_historial` al rectificar nota y *replay* de cuarentena. |
| **9. Consultas SQL+JSON (Kardex, `VIRTUAL`, Multivaluado, `FULLTEXT`, `JSON_TABLE`, Drift)** | — | **10** *(6V / 0I / 4L)* | — | — | Exactitud de las 6 consultas académicas + aserciones `EXPLAIN` confirmando uso de índices y cero *table scans* indebidos. |
| **10. Drivers `ArchiveStorage` (`LocalMount` + Adaptadores Remotos S3/HTTP)** | — | **6** *(3V / 2I / 1L)* | — | — | Escritura/lectura/verificación `SHA-256` en disco separado temporal y comportamiento de drivers remotos sin rutas absolutas en BD. |
| **11. Endpoints HTTP Slim 4 In-Process (Sync `/mock/*`, Cuarentena, Kardex, XML/CSV/HTML)** | — | **12** *(5V / 5I / 2L)* | — | — | Consumo HTTP del simulador multi-endpoint, flujo completo con lote mixto (válidos + cuarentena), importación XML y códigos RFC 9457. |
| **12. Infraestructura, Salud y Guardias Post-Deploy** | — | — | **8** *(6V / 1I / 1L)* | — | `/api/v1/health` (API+MySQL+Storage), `/mock/*` activo, SPA `200`, Kardex público, `401` sin auth en sincronización, export XML y cabeceras `nosniff`. |
| **13. Flujos Críticos E2E en Docker Compose (API + Playwright Mínimo)** | — | — | — | **10** *(6V / 3I / 1L)* | Sincronización `Admisión + Matrícula + LMS v1/v2`, alerta *drift* y *replay* cuarentena en UI, Kardex JSON y HTML escapado, rectificación de nota, import XML vs XXE, archivado reporte. |
| **TOTAL MÍNIMO GARANTIZADO** | **84** | **48** | **8** | **10** | **150 casos/verificaciones automatizadas en los 4 niveles** |

*(Nomenclatura: **V** = Casos Válidos, **I** = Casos Inválidos/Seguridad, **L** = Casos Límite).*

### Metas de Cobertura (Code Coverage) en Backend
- **`Domain/` + Adaptadores `v1`/`v2` + Validadores JSON/XSD + Transformadores + Seguridad**: **≥ 85% de líneas** (y **100%** en rutas críticas anti-XXE y validadores de esquema).
- **`Infrastructure/Repositories/`**: cubierto mediante **Nivel 2 (Integración contra MySQL 8.4 real)**.
- **Frontend React**: sin presupuesto de pruebas unitarias; validado con `tsc --noEmit`, `vite build` y **Nivel 4 (Playwright)** en flujos críticos.

---

## 4. Taxonomía de Fixtures y Datos de Prueba (Requisito H)

Durante las Fases 1 y 2 se creará `tests/Fixtures/` con:
1. **Fixtures Válidos**: respuestas completas de `admision-v1`, `matricula-v1`, `lms-v1`, `lms-v2` y actas XML válidas.
2. **Fixtures de Evolución y Conflicto**: payload `lms-v2` con campo aditivo nuevo (`proctoring_score`), lote mixto con 1 registro *breaking* para probar aislamiento en cuarentena, intento de sobrescritura de datos de `admision` desde `lms` y rectificación posterior de nota.
3. **Fixtures Inválidos y Límite**: notas fuera de rango, ausencia de `carnet`, escalas desconocidas, opcionales omitidos (`beca` ausente), conversión límite `0/100` y `100/100`, Unicode/diacríticos.
4. **Payloads Maliciosos**: XML con `<!DOCTYPE` / `<!ENTITY` (*XXE* y *Billion Laughs*), intentos SQLi en filtros, `<script>` en observaciones/nombres y fórmulas `=CMD(...)` para exportación CSV.

> **Evidencia académica (Requisito H):** Cada corrida generará reporte claro detallando entrada, resultado esperado y resultado obtenido para casos válidos, inválidos y límite.
