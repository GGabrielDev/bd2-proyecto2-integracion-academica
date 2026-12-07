# AGENTS.md — Guardrails para Desarrollo Agéntico (UNEG / Equipo 3)

Este archivo define las reglas obligatorias para cualquier agente o desarrollador que trabaje en `bd2-proyecto2-integracion-academica`.

## 1. Lectura Obligatoria Antes de Modificar Código

Antes de proponer o escribir código en cualquier fase, consulta en este orden:
1. [README.md](README.md) — Visión general, trazabilidad A–H, contexto UNEG y arquitectura del integrador académico.
2. [docs/01-alcance-y-dominio.md](docs/01-alcance-y-dominio.md) — Normativa UNEG aplicada, 4 sistemas fuente (`cace_admision`, `bseuneg`, `cace_control`, `lms_evaluacion`), clave única `cedula` y matriz RBAC de privacidad.
3. [docs/02-modelo-de-datos.md](docs/02-modelo-de-datos.md) — Esquema MySQL 8.4 LTS UNEG, escala `1..10` + `OB`/`NP`/`A`/`NA`, 10 estatus CACE, reconciliación UPSERT/*Source of Truth*, historial de calificaciones, columnas `VIRTUAL` e índice multivaluado.
4. [docs/03-documento-json-y-validacion.md](docs/03-documento-json-y-validacion.md) — Pipeline contra **cambio de nombre de atributo JSON** (doble barrera `Draft 2020-12` + `SchemaDriftDetector`), esquemas JSON Draft 2020-12 modulares y DTOs defensivos.
5. [docs/04-intercambio-xml-y-seguridad.md](docs/04-intercambio-xml-y-seguridad.md) — Intercambio XML/XSD, PDO, anti-XXE, escapado HTML, auth Argon2id/RBAC, referencias `.env` y errores RFC 9457.
6. [docs/05-arquitectura-y-despliegue.md](docs/05-arquitectura-y-despliegue.md) — Capas PHP Slim 4, simulador multi-endpoint con toggle en vivo, `ArchiveStorageInterface` desacoplado y contratos `/api/v1`.
7. [docs/06-estrategia-tdd-y-pruebas.md](docs/06-estrategia-tdd-y-pruebas.md) — Ciclo TDD obligatorio y matriz cuantitativa de pruebas por módulo.
8. [docs/07-roadmap-y-guardrails-agenticos.md](docs/07-roadmap-y-guardrails-agenticos.md) — Fases de ejecución y *Definition of Done* (DoD).

---

## 2. Invariantes No Negociables

1. **Cero ORM mágico en persistencia**:
   - Todo acceso a MySQL debe usar **PDO nativo** con sentencias preparadas (`PDO::ATTR_EMULATE_PREPARES => false`, `PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION`, `PDO::MYSQL_ATTR_MULTI_STATEMENTS => false`).
   - Prohibido interpolar variables de usuario en SQL (incluyendo `ORDER BY`, `LIMIT`, columnas o rutas JSON): usar listas blancas explícitas y parámetros enlazados.
2. **Pipeline obligatorio de ingesta, detección de cambio de atributo y manejo de errores (cero fallos silenciosos)**:
   - Ningún payload externo puede mutar tablas académicas (`estudiantes`, `asignaturas`, `inscripciones`, `calificaciones`) sin atravesar el pipeline **Staging crudo (`ingesta_eventos.payload_raw_json`) → Adaptador versionado / Alias explícito auditado → Validación JSON Schema Draft 2020-12 (`opis/json-schema` local) + `SchemaDriftDetector` → Tolerant Reader (`ext` + `drift_advertencia`) o Cuarentena por registro → Reconciliación (UPSERT + Precedencia *Source of Truth*)**.
   - **Prohibido silenciar atributos faltantes o renombrados** con valores por defecto (`?? 0`, `?? ''`) o ignorar llaves desconocidas sin alertar: todo renombre de atributo obligatorio va a `cuarentena` (`missing_required` + `unexpected_keys`) y todo campo opcional desconocido o renombrado dispara `drift_advertencia` en `$.ext`.
   - Un registro *breaking* o con `dependencia_faltante` debe aislarse en cuarentena sin abortar los registros válidos del mismo lote, quedando apto para `replay` desde `payload_raw_json`.
   - Cualquier alias de atributo aprobado en runtime debe registrarse en `auditoria_eventos` y el payload resultante **siempre** debe revalidarse contra el esquema canónico Draft 2020-12 antes de tocar MySQL.
   - No degradar los esquemas a Draft 4 ni desactivar MySQL 8.4 LTS sin autorización explícita.
3. **Invariantes del Dominio UNEG**:
   - **`cedula`** es la única clave natural transversal del estudiante (`UNIQUE`); no reintroducir `carnet` ni identificadores paralelos.
   - Respetar la escala oficial entera **`1..10`** (tabla porcentual **Art. 27**, aprobación **`≥ 6`**), estados especiales **`OB`/`NP`/`A`/`NA`** (talleres `0 UC`), los **10 estatus CACE** e **Índice Académico Art. 34** (promedio ponderado con 2 decimales incluyendo reprobadas).
   - Las violaciones de ponderación (`> 25%`) o asistencia (`< 75%` pregrado / `< 80%` postgrado) en actas ya emitidas se registran como **advertencias normativas no bloqueantes** dentro de `detalle_evaluacion_json` y `auditoria_eventos` (no enviar a cuarentena por esa sola razón).
4. **Privacidad y Almacenamiento desacoplado (`ArchiveStorageInterface`)**:
   - Catálogo de unidades curriculares, lapsos y estadísticas agregadas son públicos; **toda consulta de Kardex individual por `cedula`, historial de notas o acta nominal exige autenticación** (`consulta`, `operador_integracion` o `admin`).
   - Nunca almacenar rutas absolutas del sistema operativo (`/var/...`, `/mnt/...`), URLs rígidas ni **secretos/tokens en texto plano** dentro de MySQL (`almacenamientos.config_json`, `sistemas_fuente.config_json`, `ingesta_lotes` ni `reportes_archivados`). Usar `almacenamiento_id` + `storage_key` + `mime_type` + `tamano_bytes` + `checksum_sha256` y referencias a nombres de variables `.env`.
   - Driver predeterminado: `local_mount` en volumen Docker separado (`/mnt/acervo-archivos`, fuera de `public/`), manteniendo `s3_compatible` y `remote_http` implementados y verificando MIME real con `finfo`.
5. **Blindaje XML estricto (anti-XXE / Billion Laughs / SSRF)**:
   - Rechazar antes de parsear cualquier payload XML que contenga `<!DOCTYPE` o `<!ENTITY`.
   - Usar `libxml_use_internal_errors(true)` y únicamente `LIBXML_NONET | LIBXML_COMPACT`.
   - **Prohibido** usar `LIBXML_NOENT` o `LIBXML_DTDLOAD`. Validar contra `schemas/xml/acta-academica.xsd` antes de transformar al modelo canónico.
6. **Escapado de salida HTML**:
   - Cualquier HTML generado en PHP (actas imprimibles, kardex HTML, errores fallback) debe escapar cada valor dinámico con `htmlspecialchars($valor, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')`.
   - En el frontend React + TypeScript está **prohibido** usar `dangerouslySetInnerHTML`.
7. **Errores estructurados y sin fugas de información**:
   - La API `/api/v1` responde errores bajo **RFC 9457 (`application/problem+json`)**.
   - Nunca exponer *stack traces*, credenciales, rutas internas del servidor ni errores SQL crudos en respuestas HTTP.
8. **TDD obligatorio en Backend y Base de Datos**:
   - Seguir el ciclo **Red → Green → Refactor** antes de dar por terminado cualquier adaptador, detector de *drift*, validador, transformador, servicio de reconciliación, repositorio PDO, consulta SQL+JSON, driver de archivo o endpoint Slim.
   - Respetar los presupuestos cuantitativos de casos válidos, inválidos y límite definidos en [docs/06-estrategia-tdd-y-pruebas.md](docs/06-estrategia-tdd-y-pruebas.md).

---

## 3. Flujo de Trabajo Esperado por Fase

- Trabajar respetando el orden del roadmap en [docs/07-roadmap-y-guardrails-agenticos.md](docs/07-roadmap-y-guardrails-agenticos.md).
- Escribir primero las pruebas unitarias/integración fallidas (*Red*), implementar el mínimo código limpio (*Green*) y refactorizar sin duplicación (*Refactor*).
- No cerrar una fase ni marcarla como completada sin ejecutar las pruebas aplicables y comprobar que `EXPLAIN` en MySQL 8.4 utiliza los índices diseñados cuando aplique.
- Si una decisión entra en conflicto con los invariantes de la Sección 2 o con el modelo híbrido de [docs/02-modelo-de-datos.md](docs/02-modelo-de-datos.md), detenerse y consultar antes de alterar el contrato.
