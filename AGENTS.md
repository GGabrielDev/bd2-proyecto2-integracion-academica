# AGENTS.md — Guardrails para Desarrollo Agéntico

Este archivo define las reglas obligatorias para cualquier agente o desarrollador que trabaje en `bd2-proyecto2-integracion-academica`.

## 1. Lectura Obligatoria Antes de Modificar Código

Antes de proponer o escribir código en cualquier fase, consulta en este orden:
1. [README.md](README.md) — Visión general, trazabilidad A–H y arquitectura del integrador académico.
2. [docs/02-modelo-de-datos.md](docs/02-modelo-de-datos.md) — Esquema MySQL 8.4, reconciliación UPSERT/Source of Truth, historial de calificaciones, columnas `VIRTUAL` e índice multivaluado.
3. [docs/03-documento-json-y-validacion.md](docs/03-documento-json-y-validacion.md) — Pipeline de manejo de cambios estructurales (*Schema Evolution & Drift*), esquemas JSON Draft 2020-12 modulares y DTOs defensivos.
4. [docs/04-intercambio-xml-y-seguridad.md](docs/04-intercambio-xml-y-seguridad.md) — Intercambio XML/XSD, PDO, anti-XXE, escapado HTML, auth y errores RFC 9457.
5. [docs/05-arquitectura-y-despliegue.md](docs/05-arquitectura-y-despliegue.md) — Capas PHP Slim 4, simulador multi-endpoint, `ArchiveStorageInterface` desacoplado y contratos `/api/v1`.
6. [docs/06-estrategia-tdd-y-pruebas.md](docs/06-estrategia-tdd-y-pruebas.md) — Ciclo TDD obligatorio y matriz cuantitativa de pruebas por módulo.
7. [docs/07-roadmap-y-guardrails-agenticos.md](docs/07-roadmap-y-guardrails-agenticos.md) — Fases de ejecución y *Definition of Done* (DoD).

---

## 2. Invariantes No Negociables

1. **Cero ORM mágico en persistencia**:
   - Todo acceso a MySQL debe usar **PDO nativo** con sentencias preparadas (`PDO::ATTR_EMULATE_PREPARES => false`, `PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION`, `PDO::MYSQL_ATTR_MULTI_STATEMENTS => false`).
   - Prohibido interpolar variables de usuario en SQL (incluyendo `ORDER BY`, `LIMIT`, columnas o rutas JSON): usar listas blancas explícitas y parámetros enlazados.
2. **Pipeline obligatorio de ingesta, validación y manejo de cambios**:
   - Ningún payload externo puede mutar tablas académicas (`estudiantes`, `asignaturas`, `inscripciones`, `calificaciones`) sin atravesar el pipeline **Staging crudo (`ingesta_eventos`) → Adaptador versionado → Validación JSON Schema Draft 2020-12 (`opis/json-schema` local) → Tolerant Reader (`ext`) o Cuarentena → Reconciliación (UPSERT + Precedencia Source of Truth)**.
   - Un registro *breaking* debe aislarse en cuarentena sin abortar los registros válidos del mismo lote.
   - No degradar los esquemas a Draft 4 ni desactivar MySQL 8.4 LTS sin autorización explícita.
3. **Almacenamiento desacoplado para snapshots y reportes**:
   - Nunca almacenar rutas absolutas del sistema operativo (`/var/...`, `/mnt/...`) ni URLs completas rígidas en `ingesta_lotes` ni `reportes_archivados`.
   - Persistir siempre `almacenamiento_id` + `storage_key` lógica + `mime_type` + `tamano_bytes` + `checksum_sha256` y resolver operaciones mediante `ArchiveStorageInterface`.
   - Validar el MIME real de archivos/archivos generados mediante `finfo` cuando aplique.
4. **Blindaje XML estricto (anti-XXE / Billion Laughs / SSRF)**:
   - Rechazar antes de parsear cualquier payload XML que contenga `<!DOCTYPE` o `<!ENTITY`.
   - Usar `libxml_use_internal_errors(true)` y únicamente `LIBXML_NONET | LIBXML_COMPACT`.
   - **Prohibido** usar `LIBXML_NOENT` o `LIBXML_DTDLOAD`. Validar contra `schemas/xml/acta-academica.xsd` antes de transformar al modelo canónico.
5. **Escapado de salida HTML**:
   - Cualquier HTML generado en PHP (actas imprimibles, kardex HTML, errores fallback) debe escapar cada valor dinámico con `htmlspecialchars($valor, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')`.
   - En el frontend React + TypeScript está **prohibido** usar `dangerouslySetInnerHTML`.
6. **Errores estructurados y sin fugas de información**:
   - La API `/api/v1` responde errores bajo **RFC 9457 (`application/problem+json`)**.
   - Nunca exponer *stack traces*, credenciales, rutas internas del servidor ni errores SQL crudos en respuestas HTTP.
7. **TDD obligatorio en Backend y Base de Datos**:
   - Seguir el ciclo **Red → Green → Refactor** antes de dar por terminado cualquier adaptador, validador, transformador, servicio de reconciliación, repositorio PDO, consulta SQL+JSON, driver de archivo o endpoint Slim.
   - Respetar los presupuestos cuantitativos de casos válidos, inválidos y límite definidos en [docs/06-estrategia-tdd-y-pruebas.md](docs/06-estrategia-tdd-y-pruebas.md).

---

## 3. Flujo de Trabajo Esperado por Fase

- Trabajar respetando el orden del roadmap en [docs/07-roadmap-y-guardrails-agenticos.md](docs/07-roadmap-y-guardrails-agenticos.md).
- Escribir primero las pruebas unitarias/integración fallidas (*Red*), implementar el mínimo código limpio (*Green*) y refactorizar sin duplicación (*Refactor*).
- No cerrar una fase ni marcarla como completada sin ejecutar las pruebas aplicables y comprobar que `EXPLAIN` en MySQL 8.4 utiliza los índices diseñados cuando aplique.
- Si una decisión entra en conflicto con los invariantes de la Sección 2 o con el modelo híbrido de [docs/02-modelo-de-datos.md](docs/02-modelo-de-datos.md), detenerse y consultar antes de alterar el contrato.
