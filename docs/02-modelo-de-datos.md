# 02 — Modelo de Datos Híbrido Destino UNEG, Normativa y Consultas (MySQL 8.4 LTS)

Este documento desarrolla los **Requisitos Técnicos Comunes D y E** definiendo a la **UNEG** (`reglamentos.pdf`) como el **modelo y sistema destino** en **MySQL 8.4 LTS**: justifica qué se referencia y qué se embebe en JSON, define la reconciliación multi-fuente (**UPSERT por `cedula` + *Source of Truth* + `dependencia_faltante` + `calificacion_historial`**) tras la capa de adaptación de las 4 fuentes externas (`ext_admision`, `ext_bienestar`, `ext_registro`, `ext_lms`), presenta el diagrama ERD, el script DDL y el catálogo de 6 consultas verificables con `EXPLAIN`.

---

## 1. Justificación Formal: Embeber vs. Referenciar

| Dato / Entidad | Estrategia | Justificación Técnica |
| :--- | :--- | :--- |
| **`sistemas_fuente` y `periodos_academicos`** | **Referenciada (`1:N`)** | Catálogos maestros que gobiernan precedencias de las fuentes externas (`ext_admision`, `ext_bienestar`, `ext_registro`, `ext_lms`), versiones activas, referencias `.env` (`config_json`) y lapsos UNEG (`semestre_regular`, `civa_intensivo`, `trimestre_postgrado`, `modular_postgrado`). |
| **`estudiantes` (identidad y estatus CACE)** | **Columnas relacionales estables** | **`cedula`** es la única clave natural transversal (`UNIQUE`) en el modelo destino UNEG, acompañada de `nombres`, `apellidos`, `email_institucional`, `sede`, `proyecto_carrera`, `nivel_estudio`, `tipo_alumno`, `cohorte` y los **10 estatus CACE** que participan en `UNIQUE`, `FULLTEXT`, índices compuestos y llaves foráneas. |
| **`estudiantes.perfil_json`** | **Embebida (`JSON`)** | Concentra atributos de evolución frecuente y enriquecimientos parciales: **`beneficio_socioeconomico`** (alimentado por `ext_bienestar` hacia categorías BSEUNEG), `contacto_emergencia`, `datos_ingreso` y bloque `ext` para llaves opcionales desconocidas/aditivas. |
| **`asignaturas` (Unidades Curriculares) e `inscripciones`** | **Referenciada (`N:M` con entidad asociativa)** | Distingue unidades regulares, proyectos y **talleres de Desarrollo Humano (`0 UC`, Art. 31)**; la clave única `(estudiante_id, asignatura_id, periodo_id)` con `seccion`, `intento_numero` (Régimen Condicional) y `modalidad_cursado` garantiza idempotencia al re-sincronizar `ext_registro`. |
| **`calificaciones` (resultado oficial UNEG)** | **Columnas relacionales estables** | `nota_definitiva` entera **`1..10`** (Art. 27–28, `NULL` cuando aplica `OB`/`NP`/`A`/`NA`), `nota_porcentual` (`0.00–100.00`), `tipo_resultado`, `estado_aprobacion` y `porcentaje_asistencia` permiten calcular rápido el **Índice Académico Art. 34** (ponderado con reprobadas), `ORDER BY` y actas sin parsear JSON. |
| **`calificaciones.detalle_evaluacion_json`** | **Embebida (`JSON`)** | Cada unidad curricular aplica planes de evaluación propios (Art. 12–13): desglose por momento (`inicial`, `procesos`, `integrador`), instrumento (`auto_evaluacion`, `co_evaluacion`, `hetero_evaluacion`), `ponderacion`, `competencias[]`, `alertas_reglamentarias[]` (`>25%` / asistencia `<75%`) y `ext`. Embeber evita rigidez DDL ante variaciones de rúbrica entre fuentes externas. |
| **`calificacion_historial`** | **Referenciada (`1:N` inmutable)** | Toda rectificación de nota o transición de `OB` hacia nota definitiva `1..10` inserta una fila inmutable dentro de la misma transacción PDO con nota/resultado anterior, nueva, motivo y `evento_id`. |
| **`ingesta_lotes` e `ingesta_eventos`** | **Híbrida (bitácora + `payload_raw_json`)** | Bitácora simple de trazabilidad de ingesta (`integrado`, `advertencia_adaptacion`, `error_adaptacion`, `dependencia_faltante`, `omitido_precedencia`), `motivo_error`, `payload_raw_json` y `errores_json` con detalle descriptivo del fallo de adaptación sin contaminar tablas académicas. |
| **`almacenamientos` y `reportes_archivados`** | **Referenciada (`1:N`)** | Desacopla snapshots y reportes usando `almacenamiento_id` + `storage_key` + `checksum_sha256` (sin rutas absolutas del SO ni secretos en texto plano en `config_json`). |

---

## 2. Política de Reconciliación Multi-Fuente

1. **UPSERT Idempotente por Clave Natural:**
   - Estudiantes por **`cedula`** (única transversal); Unidades Curriculares por `codigo`; Lapsos por `codigo`; Inscripciones por `(estudiante_id, asignatura_id, periodo_id)`; Calificaciones por `inscripcion_id`.
   - Re-ejecutar una sincronización nunca duplica filas.
2. **Precedencia por Dominio (*Source of Truth*) entre las 4 Fuentes Externas:**
   - **`ext_admision`**: autoridad exclusiva sobre columnas relacionales de `estudiantes` y base de `perfil_json`. Si `ext_registro` o `ext_lms` envían datos personales distintos para una `cedula` ya gobernada por `ext_admision`, **se protegen las columnas maestras** y el conflicto se audita en `auditoria_eventos`.
   - **`ext_bienestar`**: autoridad exclusiva sobre `perfil_json.beneficio_socioeconomico`. Actualiza únicamente esa clave dentro del JSON del estudiante sin poder modificar nombre, sede, carrera ni estatus CACE.
   - **`ext_registro`**: autoridad sobre `asignaturas`, `periodos_academicos` e `inscripciones`.
   - **`ext_lms`**: autoridad sobre `calificaciones` y `detalle_evaluacion_json`.
3. **Dependencias Fuera de Orden (`dependencia_faltante`):**
   - Si `ext_bienestar`, `ext_registro` o `ext_lms` envían eventos para una `cedula` o inscripción inexistente en MySQL, **no se inventan registros provisionales**: el evento queda registrado en `ingesta_eventos` (`estado = 'dependencia_faltante'`, `motivo_error = 'dependencia_faltante'`) sin abortar los registros válidos del lote.
4. **Historial Inmutable de Calificaciones (`calificacion_historial`):**
   - Si `ext_lms` (o una importación `acta_xml`) rectifica `nota_definitiva`, `tipo_resultado` (ej. `OB` → `numerica`) o el hash de `detalle_evaluacion_json`, antes de actualizar `calificaciones` dentro de la misma transacción PDO se inserta la instantánea previa en `calificacion_historial`.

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
        json config_json
    }

    ESTUDIANTES {
        bigint id PK
        varchar cedula UK
        varchar nombres
        varchar apellidos
        varchar email_institucional UK
        enum sede
        varchar proyecto_carrera
        enum nivel_estudio
        enum tipo_alumno
        smallint cohorte
        enum estado_academico
        json perfil_json
        varchar beneficio_tipo_virtual
        bigint fuente_maestra_id FK
    }

    ASIGNATURAS {
        bigint id PK
        varchar codigo UK
        varchar nombre
        enum tipo_unidad
        tinyint creditos
        varchar area_conocimiento
        varchar departamento
    }

    PERIODOS_ACADEMICOS {
        bigint id PK
        varchar codigo UK
        enum tipo_lapso
        date fecha_inicio
        date fecha_fin
        tinyint activo
    }

    INSCRIPCIONES {
        bigint id PK
        bigint estudiante_id FK
        bigint asignatura_id FK
        bigint periodo_id FK
        varchar seccion
        tinyint intento_numero
        enum modalidad_cursado
        enum estado_inscripcion
    }

    CALIFICACIONES {
        bigint id PK
        bigint inscripcion_id UK,FK
        tinyint nota_definitiva
        decimal nota_porcentual
        enum tipo_resultado
        enum escala_origen
        enum estado_aprobacion
        decimal porcentaje_asistencia
        int version_actual
        json detalle_evaluacion_json
        varchar modalidad_eval_virtual
        varchar escala_origen_virtual
    }

    CALIFICACION_HISTORIAL {
        bigint id PK
        bigint calificacion_id FK
        int version_numero
        tinyint nota_anterior
        enum tipo_resultado_anterior
        tinyint nota_nueva
        enum tipo_resultado_nueva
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
        enum entidad_tipo
        varchar clave_natural
        varchar version_contrato
        enum estado
        varchar motivo_error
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

-- 2. Perfiles de almacenamiento desacoplado (solo referencias a variables .env en config_json)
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

-- 3. Registro de sistemas fuente externos, precedencia y referencias .env
CREATE TABLE sistemas_fuente (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    codigo VARCHAR(50) NOT NULL,
    nombre VARCHAR(120) NOT NULL,
    dominio_autoritativo ENUM('estudiantes', 'beneficios_estudiantiles', 'inscripciones', 'calificaciones') NOT NULL,
    version_activa VARCHAR(20) NOT NULL,
    endpoint_base VARCHAR(300) NOT NULL,
    config_json JSON NOT NULL,
    prioridad_precedencia TINYINT UNSIGNED NOT NULL DEFAULT 1,
    activo TINYINT(1) NOT NULL DEFAULT 1,
    CONSTRAINT uq_sistemas_codigo UNIQUE (codigo),
    CONSTRAINT chk_sistemas_config_obj CHECK (JSON_TYPE(config_json) = 'OBJECT')
) ENGINE=InnoDB;

-- 4. Lapsos / Períodos académicos UNEG (Semestre regular, CIVA, Postgrado)
CREATE TABLE periodos_academicos (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    codigo VARCHAR(20) NOT NULL,
    nombre VARCHAR(100) NOT NULL,
    tipo_lapso ENUM('semestre_regular', 'civa_intensivo', 'trimestre_postgrado', 'modular_postgrado') NOT NULL DEFAULT 'semestre_regular',
    fecha_inicio DATE NOT NULL,
    fecha_fin DATE NOT NULL,
    activo TINYINT(1) NOT NULL DEFAULT 1,
    CONSTRAINT uq_periodos_codigo UNIQUE (codigo)
) ENGINE=InnoDB;

-- 5. Estudiantes UNEG (cedula como única clave natural transversal + perfil_json)
CREATE TABLE estudiantes (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    cedula VARCHAR(20) NOT NULL,
    nombres VARCHAR(120) NOT NULL,
    apellidos VARCHAR(120) NOT NULL,
    email_institucional VARCHAR(190) NOT NULL,
    sede ENUM('Puerto Ordaz', 'Ciudad Bolívar', 'Guasipati', 'El Callao') NOT NULL DEFAULT 'Puerto Ordaz',
    proyecto_carrera VARCHAR(150) NOT NULL,
    nivel_estudio ENUM('pregrado_tsu', 'pregrado_profesional', 'postgrado') NOT NULL DEFAULT 'pregrado_profesional',
    tipo_alumno ENUM('aspirante', 'regular', 'especial', 'libre', 'oyente') NOT NULL DEFAULT 'regular',
    cohorte SMALLINT UNSIGNED NOT NULL,
    estado_academico ENUM(
        'activo',
        'inactivo',
        'no_inscrito',
        'regimen_condicional',
        'retiro_temporal',
        'suspension_temporal',
        'retiro_definitivo',
        'suspension_definitiva',
        'egresado',
        'expulsado'
    ) NOT NULL DEFAULT 'activo',
    perfil_json JSON NOT NULL,

    -- Columna VIRTUAL indexada para consultar beneficios BSEUNEG/Preparadurías sin escanear JSON
    beneficio_tipo_virtual VARCHAR(50) GENERATED ALWAYS AS (
        JSON_VALUE(perfil_json, '$.beneficio_socioeconomico.tipo' RETURNING CHAR(50))
    ) VIRTUAL,

    fuente_maestra_id BIGINT UNSIGNED NULL,
    actualizado_en DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),

    CONSTRAINT uq_estudiantes_cedula UNIQUE (cedula),
    CONSTRAINT uq_estudiantes_email UNIQUE (email_institucional),
    CONSTRAINT fk_estudiantes_fuente FOREIGN KEY (fuente_maestra_id)
        REFERENCES sistemas_fuente(id) ON UPDATE CASCADE ON DELETE SET NULL,
    CONSTRAINT chk_estudiantes_perfil_obj CHECK (JSON_TYPE(perfil_json) = 'OBJECT'),
    CONSTRAINT chk_estudiantes_schema_ver CHECK (JSON_CONTAINS_PATH(perfil_json, 'one', '$.schema_version')),

    INDEX idx_estudiantes_sede_carrera (sede, proyecto_carrera, cohorte),
    INDEX idx_estudiantes_estado (estado_academico),
    INDEX idx_estudiantes_beneficio (beneficio_tipo_virtual),
    FULLTEXT INDEX ftx_estudiantes_nombre (nombres, apellidos)
) ENGINE=InnoDB;

-- 6. Asignaturas / Unidades Curriculares UNEG (incluye talleres 0 UC de Desarrollo Humano)
CREATE TABLE asignaturas (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    codigo VARCHAR(25) NOT NULL,
    nombre VARCHAR(150) NOT NULL,
    descripcion TEXT NULL,
    tipo_unidad ENUM('regular', 'taller_desarrollo_humano', 'proyecto_investigacion') NOT NULL DEFAULT 'regular',
    creditos TINYINT UNSIGNED NOT NULL,
    area_conocimiento VARCHAR(120) NOT NULL,
    departamento VARCHAR(120) NOT NULL,
    activa TINYINT(1) NOT NULL DEFAULT 1,
    CONSTRAINT uq_asignaturas_codigo UNIQUE (codigo),
    CONSTRAINT chk_asignaturas_creditos CHECK (
        (tipo_unidad = 'taller_desarrollo_humano' AND creditos = 0)
        OR (tipo_unidad <> 'taller_desarrollo_humano' AND creditos BETWEEN 1 AND 20)
    ),
    FULLTEXT INDEX ftx_asignaturas_texto (nombre, descripcion)
) ENGINE=InnoDB;

-- 7. Inscripciones (UPSERT idempotente por estudiante + unidad curricular + lapso)
CREATE TABLE inscripciones (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    estudiante_id BIGINT UNSIGNED NOT NULL,
    asignatura_id BIGINT UNSIGNED NOT NULL,
    periodo_id BIGINT UNSIGNED NOT NULL,
    seccion VARCHAR(20) NOT NULL DEFAULT '01',
    intento_numero TINYINT UNSIGNED NOT NULL DEFAULT 1,
    modalidad_cursado ENUM('presencial', 'tutorial', 'distancia', 'extraordinaria') NOT NULL DEFAULT 'presencial',
    estado_inscripcion ENUM('inscrito', 'retirado', 'aprobado', 'reprobado', 'abandono', 'observacion_ob') NOT NULL DEFAULT 'inscrito',
    fecha_inscripcion DATE NOT NULL,
    fuente_id BIGINT UNSIGNED NULL,
    actualizado_en DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),

    CONSTRAINT uq_inscripciones_natural UNIQUE (estudiante_id, asignatura_id, periodo_id),
    CONSTRAINT chk_insc_intento CHECK (intento_numero BETWEEN 1 AND 5),
    CONSTRAINT fk_insc_estudiante FOREIGN KEY (estudiante_id) REFERENCES estudiantes(id) ON DELETE RESTRICT,
    CONSTRAINT fk_insc_asignatura FOREIGN KEY (asignatura_id) REFERENCES asignaturas(id) ON DELETE RESTRICT,
    CONSTRAINT fk_insc_periodo FOREIGN KEY (periodo_id) REFERENCES periodos_academicos(id) ON DELETE RESTRICT,
    CONSTRAINT fk_insc_fuente FOREIGN KEY (fuente_id) REFERENCES sistemas_fuente(id) ON DELETE SET NULL,
    INDEX idx_insc_periodo_asig (periodo_id, asignatura_id)
) ENGINE=InnoDB;

-- 8. Calificaciones consolidadas UNEG (1..10 entera Art. 27 + OB/NP/A/NA + detalle_evaluacion_json)
CREATE TABLE calificaciones (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    inscripcion_id BIGINT UNSIGNED NOT NULL,
    nota_definitiva TINYINT UNSIGNED NULL,
    nota_porcentual DECIMAL(5,2) NULL,
    tipo_resultado ENUM('numerica', 'OB', 'NP', 'A', 'NA') NOT NULL DEFAULT 'numerica',
    escala_origen ENUM('0-20', '0-100', '1-10', 'cualitativa_taller', 'observacion') NOT NULL DEFAULT '0-100',
    estado_aprobacion ENUM('aprobado', 'reprobado', 'observacion_ob', 'no_presento', 'en_curso') NOT NULL,
    porcentaje_asistencia DECIMAL(5,2) NULL,
    version_actual INT UNSIGNED NOT NULL DEFAULT 1,
    detalle_evaluacion_json JSON NOT NULL,

    -- Columnas generadas VIRTUAL indexadas
    modalidad_eval_virtual VARCHAR(40) GENERATED ALWAYS AS (
        JSON_VALUE(detalle_evaluacion_json, '$.modalidad_evaluacion' RETURNING CHAR(40))
    ) VIRTUAL,
    escala_origen_virtual VARCHAR(30) GENERATED ALWAYS AS (
        JSON_VALUE(detalle_evaluacion_json, '$.escala_origen' RETURNING CHAR(30))
    ) VIRTUAL,

    fuente_id BIGINT UNSIGNED NULL,
    actualizado_en DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),

    CONSTRAINT uq_calif_inscripcion UNIQUE (inscripcion_id),
    CONSTRAINT fk_calif_inscripcion FOREIGN KEY (inscripcion_id) REFERENCES inscripciones(id) ON DELETE CASCADE,
    CONSTRAINT fk_calif_fuente FOREIGN KEY (fuente_id) REFERENCES sistemas_fuente(id) ON DELETE SET NULL,
    CONSTRAINT chk_calif_nota_rango CHECK (nota_definitiva IS NULL OR (nota_definitiva BETWEEN 1 AND 10)),
    CONSTRAINT chk_calif_pct_rango CHECK (nota_porcentual IS NULL OR (nota_porcentual >= 0.00 AND nota_porcentual <= 100.00)),
    CONSTRAINT chk_calif_asistencia CHECK (porcentaje_asistencia IS NULL OR (porcentaje_asistencia >= 0.00 AND porcentaje_asistencia <= 100.00)),
    CONSTRAINT chk_calif_coherencia CHECK (
        (tipo_resultado = 'numerica' AND nota_definitiva IS NOT NULL)
        OR (tipo_resultado <> 'numerica' AND nota_definitiva IS NULL)
    ),
    CONSTRAINT chk_calif_json_obj CHECK (JSON_TYPE(detalle_evaluacion_json) = 'OBJECT'),
    CONSTRAINT chk_calif_schema_ver CHECK (JSON_CONTAINS_PATH(detalle_evaluacion_json, 'one', '$.schema_version')),
    CONSTRAINT chk_calif_comp_arr CHECK (JSON_TYPE(JSON_EXTRACT(detalle_evaluacion_json, '$.competencias')) = 'ARRAY'),

    INDEX idx_calif_modalidad (modalidad_eval_virtual),
    INDEX idx_calif_estado_nota (estado_aprobacion, nota_definitiva),

    -- Índice Multivaluado MySQL 8 para competencias académicas ($.competencias)
    INDEX idx_calif_competencias ((CAST(detalle_evaluacion_json->'$.competencias' AS CHAR(40) ARRAY)))
) ENGINE=InnoDB;

-- 9. Lotes de ingesta (traza + snapshot opcional archivado en almacenamiento desacoplado)
CREATE TABLE ingesta_lotes (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    uuid_lote CHAR(36) NOT NULL,
    sistema_fuente_id BIGINT UNSIGNED NOT NULL,
    version_contrato VARCHAR(20) NOT NULL,
    estado_lote ENUM('completado', 'completado_con_advertencias', 'parcial_con_errores', 'fallido') NOT NULL,
    total_recibidos INT UNSIGNED NOT NULL DEFAULT 0,
    total_integrados INT UNSIGNED NOT NULL DEFAULT 0,
    total_advertencias INT UNSIGNED NOT NULL DEFAULT 0,
    total_errores INT UNSIGNED NOT NULL DEFAULT 0,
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

-- 10. Eventos individuales de ingesta (bitácora de trazabilidad, advertencias y errores de adaptación)
CREATE TABLE ingesta_eventos (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    lote_id BIGINT UNSIGNED NOT NULL,
    entidad_tipo ENUM('estudiante', 'beneficio_socioeconomico', 'asignatura', 'periodo', 'inscripcion', 'calificacion', 'acta_xml') NOT NULL,
    clave_natural VARCHAR(120) NOT NULL,
    version_contrato VARCHAR(20) NOT NULL,
    estado ENUM('integrado', 'advertencia_adaptacion', 'error_adaptacion', 'dependencia_faltante', 'omitido_precedencia') NOT NULL,
    motivo_error VARCHAR(60) NULL,
    checksum_payload_sha256 CHAR(64) NOT NULL,
    payload_raw_json JSON NOT NULL,
    errores_json JSON NULL,
    creado_en DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),

    CONSTRAINT fk_evento_lote FOREIGN KEY (lote_id) REFERENCES ingesta_lotes(id) ON DELETE CASCADE,
    CONSTRAINT chk_evento_raw_obj CHECK (JSON_TYPE(payload_raw_json) = 'OBJECT'),
    INDEX idx_evento_estado (estado, entidad_tipo, creado_en),
    INDEX idx_evento_motivo (motivo_error),
    INDEX idx_evento_clave (entidad_tipo, clave_natural)
) ENGINE=InnoDB;

-- 11. Historial inmutable de rectificaciones y cierre de OB
CREATE TABLE calificacion_historial (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    calificacion_id BIGINT UNSIGNED NOT NULL,
    version_numero INT UNSIGNED NOT NULL,
    nota_anterior TINYINT UNSIGNED NULL,
    tipo_resultado_anterior ENUM('numerica', 'OB', 'NP', 'A', 'NA') NOT NULL,
    nota_nueva TINYINT UNSIGNED NULL,
    tipo_resultado_nueva ENUM('numerica', 'OB', 'NP', 'A', 'NA') NOT NULL,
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
    tipo_reporte ENUM('kardex', 'rendimiento_asignatura', 'auditoria_ingesta', 'acta_xml') NOT NULL,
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

-- 13. Auditoría de seguridad, precedencia y alertas normativas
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

### Consulta 1 — Kardex consolidado e Índice Académico (Art. 34) de un estudiante por `cedula` *(Autenticado `consulta`+)*
```sql
SELECT
    e.cedula, e.nombres, e.apellidos, e.sede, e.proyecto_carrera, e.nivel_estudio,
    e.tipo_alumno, e.cohorte, e.estado_academico,
    p.codigo AS periodo_codigo, p.tipo_lapso,
    a.codigo AS asignatura_codigo, a.nombre AS asignatura_nombre, a.tipo_unidad, a.creditos,
    i.seccion, i.intento_numero, i.modalidad_cursado, i.estado_inscripcion,
    c.nota_definitiva, c.nota_porcentual, c.tipo_resultado, c.estado_aprobacion,
    c.porcentaje_asistencia, c.version_actual,
    c.detalle_evaluacion_json->'$.evaluaciones' AS evaluaciones_json,
    c.detalle_evaluacion_json->'$.competencias' AS competencias_json,
    c.detalle_evaluacion_json->'$.alertas_reglamentarias' AS alertas_json,
    ROUND(
        SUM(CASE WHEN c.nota_definitiva IS NOT NULL AND a.creditos > 0 THEN c.nota_definitiva * a.creditos ELSE 0 END) OVER ()
        / NULLIF(SUM(CASE WHEN c.nota_definitiva IS NOT NULL AND a.creditos > 0 THEN a.creditos ELSE 0 END) OVER (), 0),
        2
    ) AS indice_academico_art34
FROM estudiantes e
INNER JOIN inscripciones i ON i.estudiante_id = e.id
INNER JOIN asignaturas a ON a.id = i.asignatura_id
INNER JOIN periodos_academicos p ON p.id = i.periodo_id
LEFT JOIN calificaciones c ON c.inscripcion_id = i.id
WHERE e.cedula = :cedula
  AND (:periodo_codigo IS NULL OR p.codigo = :periodo_codigo)
ORDER BY p.fecha_inicio DESC, a.codigo ASC;
```

### Consulta 2 — Estudiantes con beneficio `BSEUNEG` o preparaduría usando columna `VIRTUAL` indexada *(Autenticado `consulta`+)*
```sql
SELECT
    e.cedula, e.nombres, e.apellidos, e.sede, e.proyecto_carrera,
    e.beneficio_tipo_virtual AS tipo_beneficio,
    e.perfil_json->>'$.beneficio_socioeconomico.lapso_vigencia' AS lapso_vigencia,
    CAST(JSON_EXTRACT(e.perfil_json, '$.beneficio_socioeconomico.horas_semanales') AS UNSIGNED) AS horas_semanales
FROM estudiantes e
WHERE e.beneficio_tipo_virtual = :tipo_beneficio
  AND e.sede = :sede
  AND e.estado_academico = 'activo'
ORDER BY e.apellidos ASC, e.nombres ASC;
```

### Consulta 3 — Calificaciones filtradas por competencia (`Índice Multivaluado`) y modalidad (`VIRTUAL`) *(Autenticado `consulta`+)*
```sql
SELECT
    e.cedula, a.codigo AS asignatura_codigo, p.codigo AS periodo,
    c.nota_definitiva, c.tipo_resultado, c.modalidad_eval_virtual AS modalidad,
    c.detalle_evaluacion_json->'$.competencias' AS competencias
FROM calificaciones c
INNER JOIN inscripciones i ON i.id = c.inscripcion_id
INNER JOIN estudiantes e ON e.id = i.estudiante_id
INNER JOIN asignaturas a ON a.id = i.asignatura_id
INNER JOIN periodos_academicos p ON p.id = i.periodo_id
WHERE p.codigo = :periodo_codigo
  AND c.modalidad_eval_virtual = :modalidad
  AND :competencia MEMBER OF (CAST(c.detalle_evaluacion_json->'$.competencias' AS CHAR(40) ARRAY))
ORDER BY c.nota_definitiva DESC, e.cedula ASC;
```

### Consulta 4 — Búsqueda `FULLTEXT` sobre catálogo de unidades curriculares *(Pública — Catálogo)*
```sql
SELECT
    a.codigo AS asignatura_codigo, a.nombre AS asignatura_nombre,
    a.tipo_unidad, a.creditos, a.area_conocimiento, a.departamento,
    MATCH(a.nombre, a.descripcion) AGAINST (:termino IN NATURAL LANGUAGE MODE) AS relevancia
FROM asignaturas a
WHERE a.activa = 1
  AND MATCH(a.nombre, a.descripcion) AGAINST (:termino IN NATURAL LANGUAGE MODE)
ORDER BY relevancia DESC, a.codigo ASC
LIMIT :limit OFFSET :offset;
```

### Consulta 5 — Estadística agregada con `JSON_TABLE`: rendimiento por unidad curricular, momento y tipo de evaluación *(Pública — Estadística Agregada)*
Desagrega el arreglo variable `detalle_evaluacion_json->'$.evaluaciones[*]'` en filas relacionales sin exponer datos nominales individuales:

```sql
SELECT
    a.codigo AS asignatura_codigo,
    a.nombre AS asignatura_nombre,
    jt.momento,
    jt.tipo_evaluacion,
    COUNT(*) AS total_registros,
    ROUND(AVG(jt.nota_porcentaje), 2) AS promedio_porcentual_componente
FROM calificaciones c
INNER JOIN inscripciones i ON i.id = c.inscripcion_id
INNER JOIN asignaturas a ON a.id = i.asignatura_id
INNER JOIN periodos_academicos p ON p.id = i.periodo_id,
JSON_TABLE(
    c.detalle_evaluacion_json,
    '$.evaluaciones[*]' COLUMNS (
        momento VARCHAR(20) PATH '$.momento',
        tipo_evaluacion VARCHAR(40) PATH '$.tipo',
        nota_porcentaje DECIMAL(5,2) PATH '$.nota_porcentaje'
    )
) AS jt
WHERE p.codigo = :periodo_codigo
GROUP BY a.codigo, a.nombre, jt.momento, jt.tipo_evaluacion
ORDER BY a.codigo ASC, promedio_porcentual_componente DESC;
```

### Consulta 6 — Reporte operativo de ingesta, advertencias de adaptación y errores *(Autenticado `operador_integracion`+)*
```sql
SELECT
    sf.codigo AS sistema_fuente,
    ie.version_contrato,
    ie.estado,
    ie.motivo_error,
    COUNT(*) AS total_eventos,
    MAX(ie.creado_en) AS ultimo_evento
FROM ingesta_eventos ie
INNER JOIN ingesta_lotes il ON il.id = ie.lote_id
INNER JOIN sistemas_fuente sf ON sf.id = il.sistema_fuente_id
WHERE il.iniciado_en >= :desde_fecha
GROUP BY sf.codigo, ie.version_contrato, ie.estado, ie.motivo_error
ORDER BY sf.codigo ASC, total_eventos DESC;
```

---

## 6. Verificación Esperada de Planes de Ejecución (`EXPLAIN`)

En las pruebas de integración sobre **MySQL 8.4 LTS** (ver [docs/06-estrategia-tdd-y-pruebas.md](06-estrategia-tdd-y-pruebas.md)), se verificará con `EXPLAIN FORMAT=JSON` que:
1. La Consulta 1 resuelve la búsqueda por `cedula` vía `uq_estudiantes_cedula` (`const`).
2. La Consulta 2 usa `idx_estudiantes_beneficio` sobre la columna `VIRTUAL` `beneficio_tipo_virtual`.
3. La Consulta 3 usa el índice multivaluado `idx_calif_competencias` para `MEMBER OF` (y `idx_calif_modalidad` según selectividad) sin *full table scan*.
4. La Consulta 4 usa `ftx_asignaturas_texto` (`fulltext`).
