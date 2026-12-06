# 01 — Alcance, Dominio y Fuentes Académicas

## 1. Descripción del Dominio Institucional

La institución universitaria recibe, normaliza e integra información académica proveniente de **tres sistemas heterogéneos** expuestos mediante API REST JSON:

| Sistema Fuente | Código | Dominio Autoritativo (*Source of Truth*) | Endpoints Simulados Base | Variaciones / Atributos Variables (`JSON`) |
| :--- | :--- | :--- | :--- | :--- |
| **Sistema de Admisión y Registro** | `admision` | Datos personales del estudiante, cohorte de ingreso y becas iniciales | `/mock/admision/v1/estudiantes` | Becas dinámicas, contactos de emergencia, atributos específicos por facultad y campo `ext` |
| **Sistema de Matrícula** | `matricula` | Catálogo de asignaturas, períodos académicos e inscripciones | `/mock/matricula/v1/asignaturas`, `/mock/matricula/v1/inscripciones` | Modalidades de cursado, sede/sección y metadatos de inscripción |
| **LMS / Plataforma de Evaluaciones** | `lms` | Calificaciones parciales, finales, rúbricas y rectificaciones de nota | `/mock/lms/v1/calificaciones`, `/mock/lms/v2/calificaciones` | **Versiones `v1` y `v2`** para demostrar *schema drift* en vivo (cambio de escala `0–100` → `0–10`, renombre de llaves, rúbricas anidadas, `competencias[]` y atributos aditivos) |

### Las 4 Entidades Académicas Integradas
1. **`estudiantes`**: Identidad (`carnet`, `nombres`, `apellidos`, `email_institucional`, `carrera`, `cohorte`, `estado_academico`) + `perfil_json` (beca, contacto de emergencia, atributos de facultad y bloque extensible `ext`).
2. **`asignaturas`**: Catálogo institucional (`codigo`, `nombre`, `descripcion`, `creditos`, `departamento`, `activa`).
3. **`inscripciones`**: Vínculo único `(estudiante, asignatura, periodo)` con `grupo`, `estado_inscripcion` (`inscrito`, `retirado`, `aprobado`, `reprobado`) y origen de fuente.
4. **`calificaciones`**: Nota final consolidada en escala institucional `0.00–10.00`, escala original (`0-100`, `0-10`, `literal`), `estado_aprobacion`, versión actual y `detalle_evaluacion_json` (desglose variable de evaluaciones, `competencias[]`, `modalidad_evaluacion` y bloque `ext`), respaldada por un historial inmutable de rectificaciones (`calificacion_historial`).

---

## 2. Actores y Matriz de Permisos (RBAC)

El sistema contempla tres perfiles de acceso claramente delimitados:

| Capacidad / Operación | `consulta` (Público / Académico) | `operador_integracion` (Autenticado) | `admin` (Autenticado) |
| :--- | :---: | :---: | :---: |
| Consultar catálogo de asignaturas y períodos académicos | Sí | Sí | Sí |
| Consultar kardex / expediente JSON por carnet y reportes de rendimiento | Sí *(datos académicos públicos o demo autorizada)* | Sí | Sí |
| Descargar reportes exportados (JSON consolidado, XML, CSV, Kardex HTML) | Sí | Sí | Sí |
| Ejecutar sincronización manual contra `/mock/*` o API externa configurada | No | Sí | Sí |
| Ingestar payloads *push* JSON o importar actas académicas XML (anti-XXE) | No | Sí | Sí |
| Inspeccionar lotes, alertas de *schema drift* y ejecutar *replay* de cuarentena | No | Sí | Sí |
| Archivar y descargar snapshots crudos/reportes en `ArchiveStorageInterface` | No | Sí | Sí |
| Configurar `sistemas_fuente` (URLs, tokens, precedencia) y `almacenamientos` | No | No | Sí |
| Administrar usuarios RBAC y auditar eventos de seguridad | No | No | Sí |

---

## 3. Comparativa: MVP Académico vs. Producto de Producción

| Capacidad | MVP Base (Evaluación Mínima) | Producto Completo de Producción (VPS + Dominio) |
| :--- | :--- | :--- |
| **Consumo API REST** | Simulador multi-endpoint documentado (`/mock/*`) consumido vía PHP | Cliente HTTP configurable (`EXTERNAL_API_BASE_URL`) que permite alternar entre el simulador multi-endpoint y APIs reales sin tocar código |
| **Cambios de Estructura** | Explicación y demo entre payload `v1` y `v2` | Pipeline persistente de 3 capas: *Staging crudo inmutable* (`payload_raw_json`) + *Adaptadores versionados* + *Tolerant Reader (`ext` + alerta de drift)* + *Cuarentena por registro con replay* |
| **Persistencia y Reconciliación** | MySQL híbrido (tablas relacionales + JSON) | MySQL 8.4 LTS con UPSERT idempotente, reglas *Source of Truth* por dominio, `calificacion_historial` inmutable, columnas `VIRTUAL`, índice multivaluado, `FULLTEXT` y `JSON_TABLE` |
| **Reportes e Intercambio** | Consultas académicas + reporte JSON | Reportes JSON (kardex, rendimiento, ingesta/drift), intercambio bidireccional XML/XSD anti-XXE, CSV seguro y Kardex HTML escapado |
| **Almacenamiento Externo** | Opcional o en memoria | `ArchiveStorageInterface` desacoplado (`local_mount` en disco aparte, `s3_compatible`, `remote_http`) para snapshots de lotes crudos y reportes archivados con `SHA-256` |
| **Interfaz, Seguridad y Despliegue** | Vistas de consulta y validación | SPA React + TypeScript, Argon2id, cookies `HttpOnly`, RFC 9457, Docker Compose + Caddy/Nginx TLS en VPS y TDD en 4 niveles |

---

## 4. Historias de Usuario Clave

### Integración, Drift y Reconciliación (`operador_integracion` / `admin`)
1. **Sincronización multi-endpoint**: Como operador, quiero disparar la sincronización de `admision v1`, `matricula v1`, `lms v1` y `lms v2` mediante cliente HTTP para consolidar estudiantes, asignaturas, inscripciones y calificaciones en MySQL 8.4.
2. **Tolerancia a campos nuevos (*drift* aditivo)**: Como operador, quiero que si el LMS agrega campos nuevos no previstos (ej. `proctoring_score` o `insignia`), el integrador los preserve en `ext` sin fallar, registrando una alerta visible de *schema drift*.
3. **Aislamiento en cuarentena y *replay***: Como operador, quiero que un registro con estructura *breaking* (ej. nota no numérica o `carnet` ausente) quede aislado en cuarentena con su diagnóstico JSON Pointer sin abortar los demás registros válidos del lote, pudiendo reprocesarlo tras ajustar el adaptador o corregir el origen.
4. **Reconciliación autoritativa y rectificaciones**: Como coordinador académico, quiero que los datos personales provengan siempre de Admisión, las inscripciones de Matrícula y las calificaciones del LMS, conservando el historial completo si el LMS rectifica una nota posteriormente.

### Consultas, Reportes e Interoperabilidad (`consulta` / `operador_integracion`)
5. **Kardex JSON consolidado e imprimible**: Como usuario o sistema consumidor, quiero consultar el kardex de un estudiante por carnet y obtener tanto el reporte JSON consolidado como una ficha HTML escapada o XML validado con XSD.
6. **Analítica sobre JSON en MySQL 8.4**: Como analista académico, quiero filtrar estudiantes por tipo de beca (`VIRTUAL`), calificaciones por competencia (`Índice Multivaluado`) y calcular promedios por tipo de evaluación (`JSON_TABLE`).
7. **Importación segura de actas XML**: Como operador, quiero importar un acta de calificaciones externa en XML validada contra XSD y protegida contra ataques XXE/DTD.
8. **Archivado desacoplado**: Como administrador, quiero almacenar snapshots crudos de lotes y reportes oficiales en un disco separado o almacenamiento remoto S3/HTTP mediante perfiles configurables (`almacenamientos`) sin guardar rutas absolutas en MySQL.
