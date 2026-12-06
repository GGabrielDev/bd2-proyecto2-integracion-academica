# 06 — Estrategia TDD y Matriz de Pruebas en 4 Niveles

Este documento responde al **Requisito Técnico Común H** y establece el esquema obligatorio de **Desarrollo Guiado por Pruebas (TDD)** en **4 niveles de integración**.

> **Alcance de la fase actual:** En esta fase de *Diseño Inicial* **no se escribe código de pruebas ni implementación todavía**. Este documento delimita las reglas TDD, la taxonomía de datos de prueba y la **matriz cuantitativa inicial** (qué componentes deben contar con qué niveles y cantidades mínimas de pruebas) que gobernarán las fases de desarrollo.

---

## 1. Justificación de TDD (Red → Green → Refactor) en Cada Componente

Adoptar TDD centrado en **Backend y Base de Datos** (sin requerir pruebas unitarias obligatorias en la interfaz React) garantiza rigor técnico tanto para la evaluación académica como para la estabilidad en producción:

1. **Contratos JSON Schema Draft 2020-12 y XSD (Requisitos A y B)**:
   - *Por qué TDD:* Los esquemas declarativos fallan silenciosamente si una regla `if/then`, `additionalProperties` o patrón regex queda permisivo. Escribir primero los casos **válidos, inválidos y límite** (*Red*) fuerza a que cada regla del esquema demuestre que rechaza exactamente lo incorrecto antes de integrarlo (*Green*).
2. **Transformación JSON ↔ XML y Defensa Anti-XXE (Requisitos F y G)**:
   - *Por qué TDD:* Los ataques XXE, *Billion Laughs* y errores de pérdida de campos opcionales al convertir JSON ↔ XML son regresiones críticas. Probar primero con payloads maliciosos y documentos con campos opcionales ausentes garantiza que la seguridad y el mapeo bidireccional sean verificables de forma determinista.
3. **Repositorios PDO y Consultas SQL + JSON en MySQL 8.4 (Requisitos D, E y G)**:
   - *Por qué TDD:* Las columnas `VIRTUAL`, el índice multivaluado `ARRAY` y `JSON_TABLE` tienen reglas estrictas de `CAST` y tipos en MySQL 8.4. Ejecutar primero pruebas de integración contra **MySQL 8.4 real** (incluyendo aserciones sobre `EXPLAIN`) evita escribir consultas que parezcan funcionar con datos pequeños pero caigan en *full table scans* o rompan restricciones `CHECK`/`FK`.
4. **`MediaStorageInterface` Desacoplado**:
   - *Por qué TDD:* Al depender de almacenamiento externo o discos separados, probar primero contra el contrato (`LocalMountStorage` en ruta temporal y doubles/adaptadores para S3/HTTP remoto) asegura que nunca se filtren rutas absolutas ni fallen descargas `HTTP Range`.
5. **Controladores HTTP Slim 4 y Errores RFC 9457 (Requisito C y G)**:
   - *Por qué TDD:* Garantiza códigos de estado exactos (`200`, `201`, `206`, `400`, `401`, `403`, `422`), escapado HTML en salidas PHP y ausencia de fugas de trazas internas antes de conectar el frontend React.

---

## 2. Los 4 Niveles de Prueba del Proyecto

```mermaid
flowchart TB
    N4["Nivel 4: Aceptación y E2E (10 escenarios críticos / Playwright + API)"]
    N3["Nivel 3: Smoke Tests Post-Deploy (8 checks HTTP/CLI menores a 30s)"]
    N2["Nivel 2: Integración Real MySQL 8.4 + Slim + Storage (44 casos)"]
    N1["Nivel 1: Unitarias PHPUnit 11 sin BD ni Red (82 casos)"]
    N1 --> N2 --> N3 --> N4
```

| Nivel | Herramienta Principal | Entorno de Ejecución | Frecuencia / Gate |
| :--- | :--- | :--- | :--- |
| **1. Unitarias** | PHPUnit 11 | PHP en memoria (sin MySQL ni red) | En cada ciclo Red-Green-Refactor (`<5s`) |
| **2. Integración** | PHPUnit 11 + MySQL 8.4 LTS | Contenedor efímero MySQL 8.4 + Slim in-process + disco temporal | Antes de cada commit/PR de Backend o BD (`<45s`) |
| **3. Smoke Tests** | Script PHP/Bash HTTP + CLI | Stack Docker Compose levantado (local y VPS tras desplegar) | Post-build y post-deploy en VPS (`<30s`) |
| **4. Aceptación / E2E** | Playwright (navegador mínimo crítico) + Suite Aceptación API | Docker Compose completo (Proxy + React + Slim + MySQL 8.4) | Cierre de fase y previo a entrega/producción |

---

## 3. Matriz Cuantitativa de Presupuesto Inicial de Pruebas

La siguiente tabla delimita **qué partes del desarrollo llevan qué niveles y cuántas pruebas mínimas** (desglosadas en casos **válidos**, **inválidos** y **límite**):

| Módulo / Sección del Sistema | Nivel 1: Unitarias | Nivel 2: Integración | Nivel 3: Smoke | Nivel 4: Aceptación / E2E | Criterio Clave de Verificación |
| :--- | :---: | :---: | :---: | :---: | :--- |
| **1. Validadores JSON Schema (5 tipos + canónico)** | **20** *(5V / 10I / 5L)* | — | — | — | Valida cada tipo (`libro`, `fotografia`, `video`, `audio`, `documento`), rechaza tipos erróneos/faltantes/`additionalProperties` y verifica bordes. |
| **2. Validador XSD + Defensa Anti-XXE / Depth** | **10** *(2V / 5I / 3L)* | — | — | — | Bloquea `<!DOCTYPE`, `<!ENTITY`, Billion Laughs, payload `>2MB`, XML malformado y mezcla de tipo inválida. |
| **3. Transformadores JSON ↔ XML / JSON-LD / CSV** | **14** *(6V / 4I / 4L)* | — | — | — | Round-trip sin pérdida de datos, manejo de opcionales ausentes, neutralización de inyección de fórmulas CSV. |
| **4. DTOs y Procesamiento Defensivo PHP** | **12** *(5V / 3I / 4L)* | — | — | — | Manejo de opcionales (`??`), ausencia de warnings PHP 8.4, normalización de slugs/fechas/UUIDs. |
| **5. `MediaStorage` (Claves, MIME `finfo`, `Range`)** | **12** *(4V / 4I / 4L)* | **6** *(3V / 2I / 1L)* | — | — | Rechaza MIME falsificado, calcula SHA-256, lee disco separado (`LocalMount`) y soporta offsets `206` y drivers remotos. |
| **6. Seguridad (Argon2id, RBAC, Escapado HTML, RFC 9457)** | **14** *(5V / 6I / 3L)* | — | — | — | Escapado `<script>` en ficha HTML, verificación Argon2id, bloqueo de roles no autorizados, formato `problem+json`. |
| **7. DDL MySQL 8.4, Constraints `FK` / `CHECK` / `UNIQUE`** | — | **8** *(3V / 4I / 1L)* | — | — | Rechazo de JSON no-objeto, ausencia de `schema_version`, ISBN duplicado y protección `ON DELETE RESTRICT`. |
| **8. Repositorios PDO CRUD + Transacciones `N:M`** | — | **10** *(5V / 3I / 2L)* | — | — | Alta/edición atómica de recurso + autores/colecciones/etiquetas y rollback completo ante fallo parcial. |
| **9. Consultas SQL+JSON (`VIRTUAL`, Multivaluado, `FULLTEXT`, `JSON_TABLE`)** | — | **10** *(6V / 0I / 4L)* | — | — | Exactitud de las 6 consultas del catálogo + aserciones `EXPLAIN` confirmando uso de índices y cero *table scans* indebidos. |
| **10. API HTTP Slim 4 In-Process** | — | **10** *(4V / 4I / 2L)* | — | — | Flujo completo HTTP sin red: `201`, `422`, `401`, `403`, carga multipart, importación XML y exportación XML/JSON/CSV. |
| **11. Infraestructura, Salud y Guardias Post-Deploy** | — | — | **8** *(6V / 1I / 1L)* | — | `/api/v1/health` (API+MySQL+Storage), SPA 200, catálogo público, `401` sin auth, export XML, rango `206`, `nosniff`. |
| **12. Flujos Críticos Usuario y Admin (Docker + Browser)** | — | — | — | **10** *(6V / 3I / 1L)* | Búsqueda/filtros en React, reproducción desde storage desacoplado, login admin, alta válida/inválida, import XML, ficha HTML escapada. |
| **TOTAL MÍNIMO GARANTIZADO** | **82** | **44** | **8** | **10** | **144 casos/verificaciones automatizadas en los 4 niveles** |

*(Nomenclatura: **V** = Casos Válidos, **I** = Casos Inválidos/Seguridad, **L** = Casos Límite).*

### Metas de Cobertura (Code Coverage) en Backend
- **`Domain/` + Validadores JSON/XSD + Transformadores + Seguridad**: **≥ 85% de líneas** (y **100%** en rutas críticas anti-XXE y validadores de esquema).
- **`Infrastructure/Repositories/`**: cubierto vía **Nivel 2 (Integración con MySQL 8.4 real)**.
- **Frontend React**: sin presupuesto de pruebas unitarias; validado mediante verificación de tipos TypeScript (`tsc --noEmit`), build (`vite build`) y **Nivel 4 (Playwright)** en flujos críticos.

---

## 4. Taxonomía de Fixtures y Datos de Prueba (Requisito H)

Durante las Fases 1 y 2 se materializará el directorio `tests/Fixtures/` con:
1. **Fixtures Válidos (5 tipos)**: 1 documento canónico + `metadatos_json` completo por cada tipo (`libro`, `fotografia`, `video`, `audio`, `documento`), más sus equivalentes XML válidos.
2. **Fixtures Inválidos**: JSON sin campos obligatorios, tipos erróneos, `additionalProperties` prohibidas, ISBN/UUID malformado, XML sin concordancia con `tipo`, archivo `.php` renombrado como `.jpg`.
3. **Fixtures Límite**: opcionales omitidos, listas al mínimo (`1` idioma) y al máximo (`15` idiomas / `255` caracteres Unicode con diacríticos), `duracion_segundos = 1`, rango `Range: bytes=0-0`.
4. **Payloads Maliciosos de Seguridad**: XML con `<!DOCTYPE` apuntando a `/etc/passwd` (XXE clásico), expansión de entidades (*Billion Laughs*), intentos SQLi en búsqueda/ordenamiento, `<script>alert(1)</script>` en título/descripción y fórmulas `=CMD(...)` en campos exportables a CSV.

> **Evidencia académica (Requisito H):** La suite de pruebas generará reportes claros (salida PHPUnit / JUnit + documento de evidencias en Fase 5) mostrando para cada caso clave **entrada, resultado esperado y resultado obtenido**.
