# AGENTS.md — Guardrails para Desarrollo Agéntico (UNEG / Equipo 3)

Este archivo define las reglas obligatorias para cualquier agente o desarrollador que trabaje en `bd2-proyecto2-integracion-academica`.

## 1. Lectura Obligatoria Antes de Modificar Código

Antes de proponer o escribir código en cualquier fase, consulta en este orden:
1. [README.md](README.md) — Visión general, trazabilidad A–H, modelo destino UNEG y arquitectura del integrador académico.
2. [docs/01-alcance-y-dominio.md](docs/01-alcance-y-dominio.md) — Normativa UNEG del sistema destino, 4 fuentes externas heterogéneas (`ext_admision`, `ext_bienestar`, `ext_registro`, `ext_lms`), clave única `cedula` y matriz RBAC de privacidad.
3. [docs/02-modelo-de-datos.md](docs/02-modelo-de-datos.md) — Esquema MySQL 8.4 LTS UNEG, escala `1..10` + `OB`/`NP`/`A`/`NA`, 10 estatus CACE, reconciliación UPSERT/*Source of Truth*, historial de calificaciones, columnas `VIRTUAL` e índice multivaluado.
4. [docs/03-documento-json-y-validacion.md](docs/03-documento-json-y-validacion.md) — Pipeline **Adaptación primero → Validación canónica Draft 2020-12**, manejo pragmático de cambios de nombre de atributos y esquemas JSON modulares.
5. [docs/04-intercambio-xml-y-seguridad.md](docs/04-intercambio-xml-y-seguridad.md) — Intercambio XML/XSD, PDO, anti-XXE, escapado HTML, auth Argon2id/RBAC, referencias `.env` y política de errores HTTP/JSON estándar.
6. [docs/05-arquitectura-y-despliegue.md](docs/05-arquitectura-y-despliegue.md) — Capas PHP Slim 4, simulador multi-endpoint de fuentes externas heterogéneas (JSON/XML), `ArchiveStorageInterface` desacoplado y contratos `/api/v1`.
7. [docs/06-estrategia-tdd-y-pruebas.md](docs/06-estrategia-tdd-y-pruebas.md) — Ciclo TDD obligatorio y matriz cuantitativa de pruebas por módulo.
8. [docs/07-roadmap-y-guardrails-agenticos.md](docs/07-roadmap-y-guardrails-agenticos.md) — Fases de ejecución y *Definition of Done* (DoD).
9. [docs/08-plan-paralelo-y-wayfinder.md](docs/08-plan-paralelo-y-wayfinder.md) — Mapa Wayfinder en GitHub Issues (`#1`–`#14`), olas paralelas y propiedad exclusiva de directorios por ticket.
10. [docs/09-flujo-ramas-y-despliegue.md](docs/09-flujo-ramas-y-despliegue.md) — Protección de `main`, nomenclatura/creación de ramas, gates antes de PR y reglas explícitas de despliegue.
11. [GLOSSARY.md](GLOSSARY.md) — Lenguaje ubicuo oficial del dominio UNEG (términos canónicos y vocabulario a evitar).

---

## 2. Invariantes No Negociables

1. **Cero ORM mágico en persistencia**:
   - Todo acceso a MySQL debe usar **PDO nativo** con sentencias preparadas (`PDO::ATTR_EMULATE_PREPARES => false`, `PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION`, `PDO::MYSQL_ATTR_MULTI_STATEMENTS => false`).
   - Prohibido interpolar variables de usuario en SQL (incluyendo `ORDER BY`, `LIMIT`, columnas o rutas JSON): usar listas blancas explícitas y parámetros enlazados.
2. **Pipeline obligatorio: Adaptación primero → Validación Canónica UNEG → Reconciliación (cero fallos silenciosos)**:
   - Ningún payload externo puede mutar tablas académicas (`estudiantes`, `asignaturas`, `inscripciones`, `calificaciones`) sin atravesar el pipeline: **Staging/Bitácora (`ingesta_eventos.payload_raw_json`) → Capa de Adaptación (mapeo de campos conocidos/equivalentes y escalas externas hacia DTO UNEG) → Validación canónica Draft 2020-12 (`opis/json-schema` local) o XSD → Reconciliación (UPSERT + Precedencia *Source of Truth*)**.
   - **Prohibido rechazar ciegamente en entrada por diferencias de nombres externos** cuando los campos sean mapeables por el adaptador (`schemas/sources/` es solo referencial/diagnóstico).
   - **Prohibido silenciar errores críticos o insertar datos corruptos**: si faltan campos obligatorios no recuperables (o fueron renombrados de forma irrecuperable) o la estructura viene severamente rota, el sistema **no inserta** en tablas académicas; registra el error en consola/bitácora y en `ingesta_eventos`, y responde con error HTTP estándar (`400`/`422`) y mensaje descriptivo.
   - Para campos **opcionales** no críticos ausentes, desconocidos o renombrados: registrar advertencia inmediata en consola/bitácora (`advertencia_adaptacion`), conservar en `$.ext` o aplicar un fallback explícito documentado (nunca silencioso).
   - En sincronización por lotes, un registro con error de adaptación o `dependencia_faltante` se aísla en `ingesta_eventos` sin abortar los registros válidos del mismo lote; las peticiones individuales o fallos totales del lote responden HTTP `400`/`422`.
   - No degradar los esquemas canónicos a Draft 4 ni desactivar MySQL 8.4 LTS sin autorización explícita.
3. **Invariantes del Dominio Destino UNEG**:
   - La **UNEG** es exclusivamente el **modelo/sistema destino** de integración; las APIs mock simulan fuentes/universidades externas heterogéneas (JSON y XML con nombres y escalas distintas).
   - **`cedula`** es la única clave natural transversal del estudiante (`UNIQUE`); no reintroducir `carnet` ni identificadores paralelos.
   - Respetar la escala oficial entera **`1..10`** (tabla porcentual **Art. 27**, aprobación **`≥ 6`**), estados especiales **`OB`/`NP`/`A`/`NA`** (talleres `0 UC`), los **10 estatus CACE** e **Índice Académico Art. 34** (promedio ponderado con 2 decimales incluyendo reprobadas).
   - Las violaciones de ponderación (`> 25%`) o asistencia (`< 75%` pregrado / `< 80%` postgrado) en actas ya emitidas se registran como **advertencias normativas no bloqueantes** dentro de `detalle_evaluacion_json` y `auditoria_eventos`.
4. **Privacidad y Almacenamiento desacoplado (`ArchiveStorageInterface`)**:
   - Catálogo de unidades curriculares, lapsos y estadísticas agregadas son públicos; **toda consulta de Kardex individual por `cedula`, historial de notas o acta nominal exige autenticación** (`consulta`, `operador_integracion` o `admin`).
   - Nunca almacenar rutas absolutas del sistema operativo (`/var/...`, `/mnt/...`), URLs rígidas ni **secretos/tokens en texto plano** dentro de MySQL (`almacenamientos.config_json`, `sistemas_fuente.config_json`, `ingesta_lotes` ni `reportes_archivados`). Usar `almacenamiento_id` + `storage_key` + `mime_type` + `tamano_bytes` + `checksum_sha256` y referencias a nombres de variables `.env`.
   - Driver predeterminado: `local_mount` en volumen Docker separado (`/mnt/acervo-archivos`, fuera de `public/`), manteniendo `s3_compatible` y `remote_http` implementados y verificando MIME real con `finfo`.
5. **Blindaje XML estricto (anti-XXE / Billion Laughs / SSRF)**:
   - Rechazar antes de parsear cualquier payload XML que contenga `<!DOCTYPE` o `<!ENTITY`.
   - Usar `libxml_use_internal_errors(true)` y únicamente `LIBXML_NONET | LIBXML_COMPACT`.
   - **Prohibido** usar `LIBXML_NOENT` o `LIBXML_DTDLOAD`. Validar XML de actas UNEG contra `schemas/xml/acta-academica.xsd` y adaptar XML externos heterogéneos antes de transformar al modelo canónico.
6. **Escapado de salida HTML**:
   - Cualquier HTML generado en PHP (actas imprimibles, kardex HTML, errores fallback) debe escapar cada valor dinámico con `htmlspecialchars($valor, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')`.
   - En el frontend React + TypeScript está **prohibido** usar `dangerouslySetInnerHTML`.
7. **Política de errores uniforme y sin fugas de información**:
   - La API `/api/v1` responde errores de forma uniforme con `Content-Type: application/json`, código de estado HTTP adecuado (`400`, `401`, `403`, `404`, `422`, `500`), estructura estándar (`error`, `status`, `message`, `details`) y registro claro en consola/bitácora.
   - Nunca exponer *stack traces*, credenciales, rutas internas del servidor ni errores SQL crudos en respuestas HTTP.
8. **TDD obligatorio en Backend y Base de Datos**:
   - Seguir el ciclo **Red → Green → Refactor** antes de dar por terminado cualquier adaptador, validador canónico, transformador, servicio de reconciliación, repositorio PDO, consulta SQL+JSON, driver de archivo o endpoint Slim.
   - Respetar los presupuestos cuantitativos de casos válidos, inválidos y límite definidos en [docs/06-estrategia-tdd-y-pruebas.md](docs/06-estrategia-tdd-y-pruebas.md).

---

## 3. Flujo de Trabajo Esperado por Fase

- Trabajar respetando las dependencias del roadmap ([docs/07-roadmap-y-guardrails-agenticos.md](docs/07-roadmap-y-guardrails-agenticos.md)) y la frontera paralela/propiedad de archivos definida en [docs/08-plan-paralelo-y-wayfinder.md](docs/08-plan-paralelo-y-wayfinder.md).
- Cumplir estrictamente el protocolo de creación, protección, commits y despliegue de ramas en [docs/09-flujo-ramas-y-despliegue.md](docs/09-flujo-ramas-y-despliegue.md).
- Escribir primero las pruebas unitarias/integración fallidas (*Red*), implementar el mínimo código limpio (*Green*) y refactorizar sin duplicación (*Refactor*).
- No cerrar una fase ni marcarla como completada sin ejecutar las pruebas aplicables y comprobar que `EXPLAIN` en MySQL 8.4 utiliza los índices diseñados cuando aplique.
- Si una decisión entra en conflicto con los invariantes de la Sección 2 o con el modelo híbrido de [docs/02-modelo-de-datos.md](docs/02-modelo-de-datos.md), detenerse y consultar antes de alterar el contrato.

---

## Agent skills

### Issue tracker

Issues, mapas Wayfinder y tickets paralelos se gestionan en GitHub (`GGabrielDev/bd2-proyecto2-integracion-academica`) mediante `gh` CLI. Ver [docs/agents/issue-tracker.md](docs/agents/issue-tracker.md).

### Triage labels

Cinco roles canónicos de triage (`needs-triage`, `needs-info`, `ready-for-agent`, `ready-for-human`, `wontfix`). Ver [docs/agents/triage-labels.md](docs/agents/triage-labels.md).

### Domain docs

Repositorio *single-context* usando [GLOSSARY.md](GLOSSARY.md) en la raíz y `docs/adr/` bajo demanda. Ver [docs/agents/domain.md](docs/agents/domain.md).
