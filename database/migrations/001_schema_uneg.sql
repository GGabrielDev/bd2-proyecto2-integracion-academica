-- ==============================================================================
-- Hub de Integracion Academica UNEG - DDL Hibrido MySQL 8.4 LTS
-- Referencia normativa: docs/02-modelo-de-datos.md (13 tablas destino UNEG)
-- Ejecutable contra la BD activa (integracion_academica o integracion_academica_test).
-- ==============================================================================

SET NAMES utf8mb4;
SET time_zone = '+00:00';

-- 1. Usuarios RBAC del hub integrador
CREATE TABLE IF NOT EXISTS usuarios (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    nombre VARCHAR(150) NOT NULL,
    email VARCHAR(190) NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    rol ENUM('admin', 'operador_integracion', 'consulta') NOT NULL DEFAULT 'consulta',
    activo TINYINT(1) NOT NULL DEFAULT 1,
    creado_en DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    actualizado_en DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
    CONSTRAINT uq_usuarios_email UNIQUE (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- 2. Perfiles de almacenamiento desacoplado (solo referencias a variables .env en config_json)
CREATE TABLE IF NOT EXISTS almacenamientos (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- 3. Registro de sistemas fuente externos, precedencia y referencias .env
CREATE TABLE IF NOT EXISTS sistemas_fuente (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- 4. Lapsos / Periodos academicos UNEG (Semestre regular, CIVA, Postgrado)
CREATE TABLE IF NOT EXISTS periodos_academicos (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    codigo VARCHAR(20) NOT NULL,
    nombre VARCHAR(100) NOT NULL,
    tipo_lapso ENUM('semestre_regular', 'civa_intensivo', 'trimestre_postgrado', 'modular_postgrado') NOT NULL DEFAULT 'semestre_regular',
    fecha_inicio DATE NOT NULL,
    fecha_fin DATE NOT NULL,
    activo TINYINT(1) NOT NULL DEFAULT 1,
    CONSTRAINT uq_periodos_codigo UNIQUE (codigo),
    CONSTRAINT chk_periodos_fechas CHECK (fecha_fin >= fecha_inicio)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- 5. Estudiantes UNEG (cedula como unica clave natural transversal + perfil_json)
CREATE TABLE IF NOT EXISTS estudiantes (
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

    -- Columna VIRTUAL indexada para consultar beneficios BSEUNEG / Preparadurias sin escanear JSON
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- 6. Asignaturas / Unidades Curriculares UNEG (incluye talleres 0 UC de Desarrollo Humano)
CREATE TABLE IF NOT EXISTS asignaturas (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- 7. Inscripciones (UPSERT idempotente por estudiante + unidad curricular + lapso)
CREATE TABLE IF NOT EXISTS inscripciones (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- 8. Calificaciones consolidadas UNEG (1..10 entera Art. 27 + OB/NP/A/NA + detalle_evaluacion_json)
CREATE TABLE IF NOT EXISTS calificaciones (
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

    -- Indice Multivaluado MySQL 8 para competencias academicas ($.competencias)
    INDEX idx_calif_competencias ((CAST(detalle_evaluacion_json->'$.competencias' AS CHAR(40) ARRAY)))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- 9. Lotes de ingesta (traza + snapshot opcional archivado en almacenamiento desacoplado)
CREATE TABLE IF NOT EXISTS ingesta_lotes (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- 10. Eventos individuales de ingesta (bitacora de trazabilidad, advertencias y errores de adaptacion)
CREATE TABLE IF NOT EXISTS ingesta_eventos (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- 11. Historial inmutable de rectificaciones y cierre de OB
CREATE TABLE IF NOT EXISTS calificacion_historial (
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
    CONSTRAINT fk_hist_evento FOREIGN KEY (evento_id) REFERENCES ingesta_eventos(id) ON DELETE SET NULL,
    CONSTRAINT chk_hist_detalle_obj CHECK (JSON_TYPE(detalle_anterior_json) = 'OBJECT')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- 12. Reportes y actas archivados en almacenamiento desacoplado
CREATE TABLE IF NOT EXISTS reportes_archivados (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- 13. Auditoria de seguridad, precedencia y alertas normativas
CREATE TABLE IF NOT EXISTS auditoria_eventos (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
