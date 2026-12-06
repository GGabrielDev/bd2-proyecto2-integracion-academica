# 02 — Modelo de Datos Híbrido, Reconciliación y Consultas (MySQL 8.4 LTS)

Este documento desarrolla los **Requisitos Técnicos Comunes D y E**: justifica formalmente qué se referencia y qué se embebe en JSON, define las reglas de reconciliación multi-fuente (**UPSERT + Precedencia Source of Truth + Historial Inmutable**), presenta el diagrama ERD, el script DDL preliminar para **MySQL 8.4 LTS** y el catálogo de 6 consultas verificables con `EXPLAIN`.

---

## 1. Justificación Formal: Embeber vs. Referenciar

En un integrador que recibe datos heterogéneos desde sistemas universitarios distintos, se aplica un **modelo híbrido estricto**:

| Dato / Entidad | Estrategia | Justificación Técnica |
| :--- | :--- | :--- |
| **`sistemas_fuente` y `periodos_academicos`** | **Referenciada (`1:N`)** | Catálogos maestros pequeños que gobiernan precedencias, versiones activas de contrato y ventanas académicas oficiales. |
| **`estudiantes` (datos base)** | **Columnas relacionales estables** | `carnet`, `nombres`, `apellidos`, `email_institucional`, `carrera` y `cohorte` son transversales a todos los sistemas, participan en `UNIQUE`, `FULLTEXT` y llaves foráneas. |
| **`estudiantes.perfil_json`** | **Embebida (`JSON`)** | Agrupa atributos opcionales o cambiantes según facultad/programa (becas variables, contactos de emergencia, historial previo y bloque `ext` para *drift* aditivo de Admisión). |
| **`asignaturas` e `inscripciones`** | **Referenciada (`N:M` con entidad asociativa)** | Un estudiante cursa muchas asignaturas a lo largo de períodos académicos; la clave única `(estudiante_id, asignatura_id, periodo_id)` garantiza idempotencia sin duplicados al re-sincronizar Matrícula. |
| **`calificaciones` (nota consolidada)** | **Columnas relacionales estables** | `nota_final` (normalizada `0.00–10.00`), `escala_origen` y `estado_aprobacion` permiten cálculos agregados rápidos (`AVG`, `MIN`, `MAX`), `ORDER BY` y reportes de kardex sin parsear JSON. |
| **`calificaciones.detalle_evaluacion_json`** | **Embebida (`JSON`)** | Cada asignatura o versión del LMS (`v1` vs `v2`) evalúa con rúbricas distintas (parciales, laboratorios, proyectos, ponderaciones, `competencias[]` y atributos nuevos absorbidos en `ext`). Embeber evita docenas de columnas nulas o cambios DDL ante cada nueva rúbrica. |
| **`calificacion_historial`** | **Referenciada (`1:N` inmutable)** | Cada rectificación de nota enviada por el LMS añade una fila inmutable con nota anterior, nota nueva, motivo y lote de origen para auditoría académica. |
| **`ingesta_lotes` e `ingesta_eventos`** | **Híbrida (relacional + `payload_raw_json`)** | Registra el estado del pipeline (`procesado`, `drift_advertencia`, `cuarentena`, `omitido_precedencia`), conserva intacto el `payload_raw_json` tal como llegó de la API para *replay* y almacena `errores_json` estructurados. |
| **`almacenamientos` y `reportes_archivados`** | **Referenciada (`1:N`)** | Desacopla la ubicación física real de snapshots de lotes y reportes exportados mediante `almacenamiento_id` + `storage_key` + `checksum_sha256` (sin rutas absolutas del SO). |

---

## 2. Política de Reconciliación Multi-Fuente

Cuando el hub integra múltiples sistemas universitarios en momentos distintos, aplican tres reglas deterministas:

1. **UPSERT Idempotente por Clave Natural**:
   - Estudiantes se reconcilian por `carnet`; Asignaturas por `codigo`; Períodos por `codigo`; Inscripciones por `(estudiante_id, asignatura_id, periodo_id)`; Calificaciones actuales por `inscripcion_id`.
   - Re-ejecutar una sincronización sobre los mismos datos **nunca genera duplicados**.
2. **Precedencia por Dominio (*Source of Truth*)**:
   - **`admision`**: autoridad exclusiva sobre identidad de `estudiantes` y `perfil_json`. Si `matricula` o `lms` envían un nombre o correo distinto para un `carnet` existente cuyo origen maestro ya es `admision`, el integrador **protege la columna maestra**, actualiza únicamente los datos de su propio dominio (ej. inscripción o nota) y deja traza en `auditoria_eventos`.
   - **`matricula`**: autoridad sobre `asignaturas`, `periodos_academicos` e `inscripciones`.
   - **`lms`**: autoridad sobre `calificaciones` y `detalle_evaluacion_json`.
3. **Historial Inmutable de Calificaciones (`calificacion_historial`)**:
   - Si el LMS envía una nueva evaluación para una inscripción ya calificada y cambia `nota_final` o el hash del desglose, antes de actualizar `calificaciones` (dentro de la misma transacción PDO), se inserta una fila en `calificacion_historial` preservando la versión previa y el `ingesta_evento_id` desencadenante.

---

## 3. Diagrama Entidad-Relación (ERD)

```mermaid
erDiagram
    ALMACENAMIENTOS ||--o{ INGESTA_LOTES : "archiva_snapshot"
    ALMACENAMIENTOS ||--o{ REPORTES_ARCHIVADOS : "aloja"
    SISTEMAS_FUENTE ||--o{ INGESTA_LOTES : "origina"
    INGESTA_LOTES ||--o{ INGESTA_EVENTOS : "contiene"
    SISTEMAS_FUENTE ||--o{ ESTUDIANTES : "autoridad_origen"
    ESTUDIANTES ||--o{ INSCRIPCIONES : "cursa"
    ASIGNATURAS ||--o{ INSCRIPCIONES : "se_imparte"
    PERIODOS_ACADEMICOS ||--o{ INSCRIPCIONES : "enmarca"
    INSCRIPCIONES ||--o| CALIFICACIONES : "obtiene"
    CALIFICACIONES ||--o{ CALIFICACION_HISTORIAL : "versiona"
    USUARIOS ||--o{ REPORTES_ARCHIVADOS : "genera"
    USUARIOS ||--o{ AUDITORIA_EVENTOS : "ejecuta"

    SISTEMAS_FUENTE {
        bigint id PK
        varchar codigo UK
        enum dominio_autoritativo
        varchar version_activa
        varchar endpoint_base
    }

    ESTUDIANTES {
        bigint id PK
        varchar carnet UK
        varchar nombres
        varchar apellidos
        varchar email_institucional UK
        varchar carrera
        smallint cohorte
        enum estado_academico
        json perfil_json
        varchar beca_tipo_virtual
        bigint fuente_maestra_id FK
    }

    ASIGNATURAS {
        bigint id PK
        varchar codigo UK
        varchar nombre
        text descripcion
        tinyint creditos
        varchar departamento
    }

    PERIODOS_ACADEMICOS {
        bigint id PK
        varchar codigo UK
        date fecha_inicio
        date fecha_fin
        tinyint activo
    }

    INSCRIPCIONES {
        bigint id PK
        bigint estudiante_id FK
        bigint asignatura_id FK
        bigint periodo_id FK
        varchar grupo
        enum estado_inscripcion
    }

    CALIFICACIONES {
        bigint id PK
        bigint inscripcion_id UK,FK
        decimal nota_final
        varchar escala_origen
        enum estado_aprobacion
        int version_actual
        json detalle_evaluacion_json
        varchar modalidad_eval_virtual
        varchar escala_origen_virtual
    }

    CALIFICACION_HISTORIAL {
        bigint id PK
        bigint calificacion_id FK
        int version_numero
        decimal nota_anterior
        decimal nota_nueva
        json detalle_anterior_json
        bigint evento_id FK
    }

    INGESTA_LOTES {
        bigint id PK
        char uuid_lote UK
        bigint sistema_fuente_id FK
        varchar version_contrato
        enum estado_lote
        bigint almacenamiento_id FK
        varchar snapshot_storage_key
        char snapshot_sha256
    }

    INGESTA_EVENTOS {
        bigint id PK
        bigint lote_id FK
        varchar entidad_tipo
        varchar clave_natural
        varchar version_contrato
        enum estado
        json payload_raw_json
        json errores_json
    }

    ALMACENAMIENTOS {
        bigint id PK
        varchar codigo UK
        enum driver
        varchar base_uri
        json config_json
    }

    REPORTES_ARCHIVADOS {
        bigint id PK
        char uuid_reporte UK
        enum tipo_reporte
        enum formato
        bigint almacenamiento_id FK
        varchar storage_key
        char checksum_sha256
    }
```

---

## 4. Esquema SQL Preliminar (MySQL 8.4 LTS)

> **Compatibilidad:** Usa capacidades nativas de **MySQL 8.4 LTS** (`JSON`, `JSON_VALUE(..., RETURNING ...)`, columnas `VIRTUAL` indexadas, índice multivaluado `ARRAY`, `FULLTEXT` y restricciones `CHECK`).

```sql
CREATE DATABASE IF NOT EXISTS integracion_academica
    CHARACTER SET utf8mb4
    COLLATE utf8mb4_0900_ai_ci;

USE integracion_academica;

-- 1. Usuarios RBAC del hub integrador
CREATE TABLE usuarios (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    nombre VARCHAR(150) NOT NULL,
    email VARCHAR(190) NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    rol ENUM('admin', 'operador_integracion', 'consulta') NOT NULL DEFAULT 'consulta',
    activo TINYINT(1) NOT NULL DEFAULT 1,
    creado_en DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    actualizado_en DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
    CONSTRAINT uq_usuarios_email UNIQUE (email)
) ENGINE=InnoDB;

-- 2. Perfiles de almacenamiento desacoplado (snapshots crudos de ingesta y reportes archivados)
CREATE TABLE almacenamientos (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    codigo VARCHAR(50) NOT NULL,
    nombre VARCHAR(120) NOT NULL,
    driver ENUM('local_mount', 's3_compatible', 'remote_http') NOT NULL,
    base_uri VARCHAR(500) NOT NULL,
    config_json JSON NOT NULL,
    es_predeterminado TINYINT(1) NOT NULL DEFAULT 0,
    activo TINYINT(1) NOT NULL DEFAULT 1,
    creado_en DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    CONSTRAINT uq_almacenamientos_codigo UNIQUE (codigo),
    CONSTRAINT chk_almacenamientos_config_obj CHECK (JSON_TYPE(config_json) = 'OBJECT')
) ENGINE=InnoDB;

-- 3. Registro de sistemas universitarios fuente y dominio autoritativo (Source of Truth)
CREATE TABLE sistemas_fuente (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    codigo VARCHAR(50) NOT NULL,
    nombre VARCHAR(120) NOT NULL,
    dominio_autoritativo ENUM('estudiantes', 'inscripciones', 'calificaciones') NOT NULL,
    version_activa VARCHAR(20) NOT NULL,
    endpoint_base VARCHAR(300) NOT NULL,
    prioridad_precedencia TINYINT UNSIGNED NOT NULL DEFAULT 1,
    activo TINYINT(1) NOT NULL DEFAULT 1,
    CONSTRAINT uq_sistemas_codigo UNIQUE (codigo)
) ENGINE=InnoDB;

-- 4. Períodos académicos
CREATE TABLE periodos_academicos (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    codigo VARCHAR(20) NOT NULL,
    nombre VARCHAR(100) NOT NULL,
    fecha_inicio DATE NOT NULL,
    fecha_fin DATE NOT NULL,
    activo TINYINT(1) NOT NULL DEFAULT 1,
    CONSTRAINT uq_periodos_codigo UNIQUE (codigo)
) ENGINE=InnoDB;

-- 5. Estudiantes (relacional estable + perfil semiestructurado JSON)
CREATE TABLE estudiantes (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    carnet VARCHAR(30) NOT NULL,
    nombres VARCHAR(120) NOT NULL,
    apellidos VARCHAR(120) NOT NULL,
    email_institucional VARCHAR(190) NOT NULL,
    carrera VARCHAR(120) NOT NULL,
    cohorte SMALLINT UNSIGNED NOT NULL,
    estado_academico ENUM('activo', 'egresado', 'suspendido', 'retirado') NOT NULL DEFAULT 'activo',
    perfil_json JSON NOT NULL,

    -- Columna VIRTUAL indexada para consultas de becas sin escanear JSON
    beca_tipo_virtual VARCHAR(40) GENERATED ALWAYS AS (
        JSON_VALUE(perfil_json, '$.beca.tipo' RETURNING CHAR(40))
    ) VIRTUAL,

    fuente_maestra_id BIGINT UNSIGNED NULL,
    actualizado_en DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),

    CONSTRAINT uq_estudiantes_carnet UNIQUE (carnet),
    CONSTRAINT uq_estudiantes_email UNIQUE (email_institucional),
    CONSTRAINT fk_estudiantes_fuente FOREIGN KEY (fuente_maestra_id)
        REFERENCES sistemas_fuente(id) ON UPDATE CASCADE ON DELETE SET NULL,
    CONSTRAINT chk_estudiantes_perfil_obj CHECK (JSON_TYPE(perfil_json) = 'OBJECT'),
    CONSTRAINT chk_estudiantes_schema_ver CHECK (JSON_CONTAINS_PATH(perfil_json, 'one', '$.schema_version')),

    INDEX idx_estudiantes_carrera_cohorte (carrera, cohorte),
    INDEX idx_estudiantes_beca (beca_tipo_virtual),
    FULLTEXT INDEX ftx_estudiantes_nombre (nombres, apellidos)
) ENGINE=InnoDB;

-- 6. Asignaturas
CREATE TABLE asignaturas (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    codigo VARCHAR(25) NOT NULL,
    nombre VARCHAR(150) NOT NULL,
    descripcion TEXT NULL,
    creditos TINYINT UNSIGNED NOT NULL,
    departamento VARCHAR(120) NOT NULL,
    activa TINYINT(1) NOT NULL DEFAULT 1,
    CONSTRAINT uq_asignaturas_codigo UNIQUE (codigo),
    CONSTRAINT chk_asignaturas_creditos CHECK (creditos BETWEEN 1 AND 20),
    FULLTEXT INDEX ftx_asignaturas_texto (nombre, descripcion)
) ENGINE=InnoDB;

-- 7. Inscripciones (UPSERT idempotente por estudiante + asignatura + período)
CREATE TABLE inscripciones (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    estudiante_id BIGINT UNSIGNED NOT NULL,
    asignatura_id BIGINT UNSIGNED NOT NULL,
    periodo_id BIGINT UNSIGNED NOT NULL,
    grupo VARCHAR(20) NOT NULL DEFAULT '01',
    estado_inscripcion ENUM('inscrito', 'retirado', 'aprobado', 'reprobado') NOT NULL DEFAULT 'inscrito',
    fecha_inscripcion DATE NOT NULL,
    fuente_id BIGINT UNSIGNED NULL,
    actualizado_en DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),

    CONSTRAINT uq_inscripciones_natural UNIQUE (estudiante_id, asignatura_id, periodo_id),
    CONSTRAINT fk_insc_estudiante FOREIGN KEY (estudiante_id) REFERENCES estudiantes(id) ON DELETE RESTRICT,
    CONSTRAINT fk_insc_asignatura FOREIGN KEY (asignatura_id) REFERENCES asignaturas(id) ON DELETE RESTRICT,
    CONSTRAINT fk_insc_periodo FOREIGN KEY (periodo_id) REFERENCES periodos_academicos(id) ON DELETE RESTRICT,
    CONSTRAINT fk_insc_fuente FOREIGN KEY (fuente_id) REFERENCES sistemas_fuente(id) ON DELETE SET NULL,
    INDEX idx_insc_periodo_asig (periodo_id, asignatura_id)
) ENGINE=InnoDB;

-- 8. Calificaciones consolidadas (relacional normalizada 0..10 + detalle_evaluacion_json)
CREATE TABLE calificaciones (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    inscripcion_id BIGINT UNSIGNED NOT NULL,
    nota_final DECIMAL(5,2) NOT NULL,
    escala_origen ENUM('0-10', '0-100', 'literal') NOT NULL DEFAULT '0-10',
    estado_aprobacion ENUM('aprobado', 'reprobado', 'en_curso') NOT NULL,
    version_actual INT UNSIGNED NOT NULL DEFAULT 1,
    detalle_evaluacion_json JSON NOT NULL,

    -- Columnas generadas VIRTUAL indexadas
    modalidad_eval_virtual VARCHAR(40) GENERATED ALWAYS AS (
        JSON_VALUE(detalle_evaluacion_json, '$.modalidad_evaluacion' RETURNING CHAR(40))
    ) VIRTUAL,
    escala_origen_virtual VARCHAR(20) GENERATED ALWAYS AS (
        JSON_VALUE(detalle_evaluacion_json, '$.escala_origen' RETURNING CHAR(20))
    ) VIRTUAL,

    fuente_id BIGINT UNSIGNED NULL,
    actualizado_en DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),

    CONSTRAINT uq_calif_inscripcion UNIQUE (inscripcion_id),
    CONSTRAINT fk_calif_inscripcion FOREIGN KEY (inscripcion_id) REFERENCES inscripciones(id) ON DELETE CASCADE,
    CONSTRAINT fk_calif_fuente FOREIGN KEY (fuente_id) REFERENCES sistemas_fuente(id) ON DELETE SET NULL,
    CONSTRAINT chk_calif_rango CHECK (nota_final >= 0.00 AND nota_final <= 10.00),
    CONSTRAINT chk_calif_json_obj CHECK (JSON_TYPE(detalle_evaluacion_json) = 'OBJECT'),
    CONSTRAINT chk_calif_schema_ver CHECK (JSON_CONTAINS_PATH(detalle_evaluacion_json, 'one', '$.schema_version')),

    INDEX idx_calif_modalidad (modalidad_eval_virtual),
    INDEX idx_calif_estado_nota (estado_aprobacion, nota_final),

    -- Índice Multivaluado MySQL 8 para competencias académicas ($.competencias)
    INDEX idx_calif_competencias ((CAST(detalle_evaluacion_json->'$.competencias' AS CHAR(40) ARRAY)))
) ENGINE=InnoDB;

-- 9. Lotes de ingesta (traza + snapshot opcional archivado en almacenamiento desacoplado)
CREATE TABLE ingesta_lotes (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    uuid_lote CHAR(36) NOT NULL,
    sistema_fuente_id BIGINT UNSIGNED NOT NULL,
    version_contrato VARCHAR(20) NOT NULL,
    estado_lote ENUM('completado', 'completado_con_advertencias', 'parcial_con_cuarentena', 'fallido') NOT NULL,
    total_recibidos INT UNSIGNED NOT NULL DEFAULT 0,
    total_integrados INT UNSIGNED NOT NULL DEFAULT 0,
    total_drift INT UNSIGNED NOT NULL DEFAULT 0,
    total_cuarentena INT UNSIGNED NOT NULL DEFAULT 0,
    almacenamiento_id BIGINT UNSIGNED NULL,
    snapshot_storage_key VARCHAR(512) NULL,
    snapshot_sha256 CHAR(64) NULL,
    iniciado_en DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    finalizado_en DATETIME(3) NULL,

    CONSTRAINT uq_lote_uuid UNIQUE (uuid_lote),
    CONSTRAINT fk_lote_fuente FOREIGN KEY (sistema_fuente_id) REFERENCES sistemas_fuente(id) ON DELETE RESTRICT,
    CONSTRAINT fk_lote_almacenamiento FOREIGN KEY (almacenamiento_id) REFERENCES almacenamientos(id) ON DELETE SET NULL,
    INDEX idx_lote_fuente_fecha (sistema_fuente_id, iniciado_en)
) ENGINE=InnoDB;

-- 10. Eventos individuales de staging (payload crudo inmutable + cuarentena / replay)
CREATE TABLE ingesta_eventos (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    lote_id BIGINT UNSIGNED NOT NULL,
    entidad_tipo ENUM('estudiante', 'asignatura', 'inscripcion', 'calificacion', 'acta_xml') NOT NULL,
    clave_natural VARCHAR(120) NOT NULL,
    version_contrato VARCHAR(20) NOT NULL,
    estado ENUM('integrado', 'drift_advertencia', 'cuarentena', 'omitido_precedencia', 'reprocesado') NOT NULL,
    checksum_payload_sha256 CHAR(64) NOT NULL,
    payload_raw_json JSON NOT NULL,
    errores_json JSON NULL,
    creado_en DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),

    CONSTRAINT fk_evento_lote FOREIGN KEY (lote_id) REFERENCES ingesta_lotes(id) ON DELETE CASCADE,
    CONSTRAINT chk_evento_raw_obj CHECK (JSON_TYPE(payload_raw_json) = 'OBJECT'),
    INDEX idx_evento_estado (estado, entidad_tipo, creado_en),
    INDEX idx_evento_clave (entidad_tipo, clave_natural)
) ENGINE=InnoDB;

-- 11. Historial inmutable de rectificaciones de calificación
CREATE TABLE calificacion_historial (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    calificacion_id BIGINT UNSIGNED NOT NULL,
    version_numero INT UNSIGNED NOT NULL,
    nota_anterior DECIMAL(5,2) NOT NULL,
    nota_nueva DECIMAL(5,2) NOT NULL,
    detalle_anterior_json JSON NOT NULL,
    motivo VARCHAR(255) NOT NULL,
    evento_id BIGINT UNSIGNED NULL,
    registrado_en DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),

    CONSTRAINT uq_calif_hist_ver UNIQUE (calificacion_id, version_numero),
    CONSTRAINT fk_hist_calificacion FOREIGN KEY (calificacion_id) REFERENCES calificaciones(id) ON DELETE CASCADE,
    CONSTRAINT fk_hist_evento FOREIGN KEY (evento_id) REFERENCES ingesta_eventos(id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- 12. Reportes y actas archivados en almacenamiento desacoplado
CREATE TABLE reportes_archivados (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    uuid_reporte CHAR(36) NOT NULL,
    tipo_reporte ENUM('kardex', 'rendimiento_asignatura', 'auditoria_drift', 'acta_xml') NOT NULL,
    formato ENUM('json', 'xml', 'csv', 'html') NOT NULL,
    almacenamiento_id BIGINT UNSIGNED NOT NULL,
    storage_key VARCHAR(512) NOT NULL,
    mime_type VARCHAR(127) NOT NULL,
    tamano_bytes BIGINT UNSIGNED NOT NULL,
    checksum_sha256 CHAR(64) NOT NULL,
    parametros_json JSON NULL,
    generado_por BIGINT UNSIGNED NULL,
    creado_en DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),

    CONSTRAINT uq_reporte_uuid UNIQUE (uuid_reporte),
    CONSTRAINT uq_reporte_storage UNIQUE (almacenamiento_id, storage_key),
    CONSTRAINT fk_reporte_almacenamiento FOREIGN KEY (almacenamiento_id) REFERENCES almacenamientos(id) ON DELETE RESTRICT,
    CONSTRAINT fk_reporte_usuario FOREIGN KEY (generado_por) REFERENCES usuarios(id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- 13. Auditoría de seguridad, conflictos de precedencia y operaciones administrativas
CREATE TABLE auditoria_eventos (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    usuario_id BIGINT UNSIGNED NULL,
    accion VARCHAR(80) NOT NULL,
    entidad VARCHAR(60) NULL,
    referencia_id VARCHAR(120) NULL,
    detalle_json JSON NULL,
    ip_origen VARCHAR(45) NULL,
    creado_en DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    CONSTRAINT fk_auditoria_usuario FOREIGN KEY (usuario_id) REFERENCES usuarios(id) ON DELETE SET NULL,
    INDEX idx_auditoria_fecha (creado_en),
    INDEX idx_auditoria_accion (accion)
) ENGINE=InnoDB;
```

---

## 5. Catálogo de Consultas Objetivo (Requisito E)

Todas las consultas se ejecutan mediante **PDO con sentencias preparadas**.

### Consulta 1 — Kardex consolidado de un estudiante (relacional + desglose JSON)
```sql
SELECT
    e.carnet, e.nombres, e.apellidos, e.carrera, e.cohorte,
    p.codigo AS periodo_codigo,
    a.codigo AS asignatura_codigo, a.nombre AS asignatura_nombre, a.creditos,
    i.grupo, i.estado_inscripcion,
    c.nota_final, c.escala_origen, c.estado_aprobacion, c.version_actual,
    c.detalle_evaluacion_json->'$.evaluaciones' AS evaluaciones_json,
    c.detalle_evaluacion_json->'$.competencias' AS competencias_json
FROM estudiantes e
INNER JOIN inscripciones i ON i.estudiante_id = e.id
INNER JOIN asignaturas a ON a.id = i.asignatura_id
INNER JOIN periodos_academicos p ON p.id = i.periodo_id
LEFT JOIN calificaciones c ON c.inscripcion_id = i.id
WHERE e.carnet = :carnet
  AND (:periodo_codigo IS NULL OR p.codigo = :periodo_codigo)
ORDER BY p.fecha_inicio DESC, a.codigo ASC;
```

### Consulta 2 — Estudiantes becados por tipo de beca usando columna `VIRTUAL` indexada
```sql
SELECT
    e.carnet, e.nombres, e.apellidos, e.carrera,
    e.beca_tipo_virtual AS tipo_beca,
    CAST(JSON_EXTRACT(e.perfil_json, '$.beca.porcentaje') AS UNSIGNED) AS porcentaje_beca,
    e.perfil_json->>'$.beca.patrocinador' AS patrocinador
FROM estudiantes e
WHERE e.beca_tipo_virtual = :tipo_beca
  AND e.carrera = :carrera
  AND e.estado_academico = 'activo'
ORDER BY e.apellidos ASC, e.nombres ASC;
```

### Consulta 3 — Calificaciones filtradas por competencia (`Índice Multivaluado`) y modalidad (`VIRTUAL`)
```sql
SELECT
    e.carnet, a.codigo AS asignatura_codigo, p.codigo AS periodo,
    c.nota_final, c.modalidad_eval_virtual AS modalidad,
    c.detalle_evaluacion_json->'$.competencias' AS competencias
FROM calificaciones c
INNER JOIN inscripciones i ON i.id = c.inscripcion_id
INNER JOIN estudiantes e ON e.id = i.estudiante_id
INNER JOIN asignaturas a ON a.id = i.asignatura_id
INNER JOIN periodos_academicos p ON p.id = i.periodo_id
WHERE p.codigo = :periodo_codigo
  AND c.modalidad_eval_virtual = :modalidad
  AND :competencia MEMBER OF (CAST(c.detalle_evaluacion_json->'$.competencias' AS CHAR(40) ARRAY))
ORDER BY c.nota_final DESC;
```

### Consulta 4 — Búsqueda `FULLTEXT` sobre estudiantes o asignaturas en un período
```sql
SELECT
    e.carnet, e.nombres, e.apellidos,
    a.codigo AS asignatura_codigo, a.nombre AS asignatura_nombre,
    c.nota_final, c.estado_aprobacion,
    MATCH(a.nombre, a.descripcion) AGAINST (:termino IN NATURAL LANGUAGE MODE) AS relevancia
FROM inscripciones i
INNER JOIN estudiantes e ON e.id = i.estudiante_id
INNER JOIN asignaturas a ON a.id = i.asignatura_id
INNER JOIN periodos_academicos p ON p.id = i.periodo_id
LEFT JOIN calificaciones c ON c.inscripcion_id = i.id
WHERE p.codigo = :periodo_codigo
  AND MATCH(a.nombre, a.descripcion) AGAINST (:termino IN NATURAL LANGUAGE MODE)
ORDER BY relevancia DESC, c.nota_final DESC
LIMIT :limit OFFSET :offset;
```

### Consulta 5 — Analítica con `JSON_TABLE`: rendimiento promedio por tipo de evaluación
Desagrega el arreglo variable `detalle_evaluacion_json->'$.evaluaciones[*]'` en filas relacionales:

```sql
SELECT
    a.codigo AS asignatura_codigo,
    a.nombre AS asignatura_nombre,
    jt.tipo_evaluacion,
    COUNT(*) AS total_registros,
    ROUND(AVG(jt.nota_normalizada), 2) AS promedio_componente
FROM calificaciones c
INNER JOIN inscripciones i ON i.id = c.inscripcion_id
INNER JOIN asignaturas a ON a.id = i.asignatura_id
INNER JOIN periodos_academicos p ON p.id = i.periodo_id,
JSON_TABLE(
    c.detalle_evaluacion_json,
    '$.evaluaciones[*]' COLUMNS (
        tipo_evaluacion VARCHAR(40) PATH '$.tipo',
        nota_normalizada DECIMAL(5,2) PATH '$.nota_normalizada'
    )
) AS jt
WHERE p.codigo = :periodo_codigo
GROUP BY a.codigo, a.nombre, jt.tipo_evaluacion
ORDER BY a.codigo ASC, promedio_componente DESC;
```

### Consulta 6 — Reporte operativo de ingesta, *schema drift* y cuarentena por sistema fuente
```sql
SELECT
    sf.codigo AS sistema_fuente,
    ie.version_contrato,
    ie.estado,
    COUNT(*) AS total_eventos,
    MAX(ie.creado_en) AS ultimo_evento
FROM ingesta_eventos ie
INNER JOIN ingesta_lotes il ON il.id = ie.lote_id
INNER JOIN sistemas_fuente sf ON sf.id = il.sistema_fuente_id
WHERE il.iniciado_en >= :desde_fecha
GROUP BY sf.codigo, ie.version_contrato, ie.estado
ORDER BY sf.codigo ASC, total_eventos DESC;
```

---

## 6. Verificación Esperada de Planes de Ejecución (`EXPLAIN`)

En las pruebas de integración sobre **MySQL 8.4 LTS** (ver [docs/06-estrategia-tdd-y-pruebas.md](06-estrategia-tdd-y-pruebas.md)), se verificará con `EXPLAIN FORMAT=JSON` que:
1. La Consulta 2 usa `idx_estudiantes_beca` sobre la columna `VIRTUAL` `beca_tipo_virtual`.
2. La Consulta 3 usa el índice multivaluado `idx_calif_competencias` para `MEMBER OF` (y `idx_calif_modalidad` según selectividad) sin *full table scan*.
3. La Consulta 4 usa `ftx_asignaturas_texto` (`fulltext`).
4. La Consulta 1 resuelve la búsqueda por carnet vía `uq_estudiantes_carnet` (`const`).
