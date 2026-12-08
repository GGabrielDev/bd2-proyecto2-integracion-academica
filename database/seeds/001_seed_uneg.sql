-- ==============================================================================
-- Hub de Integracion Academica UNEG - Seeds Base Idempotentes
-- Incluye:
--   1. Perfiles de almacenamiento desacoplado (solo referencias a variables .env)
--   2. Las 4 fuentes externas heterogeneas (ext_admision, ext_bienestar, ext_registro, ext_lms)
--   3. Lapsos academicos UNEG (Regular, CIVA, Postgrado)
--   4. Unidades curriculares UNEG (incluyendo talleres de Desarrollo Humano 0 UC)
--   5. Usuarios RBAC iniciales con hashes PASSWORD_ARGON2ID (solo entorno dev/test)
-- ==============================================================================

SET NAMES utf8mb4;
SET time_zone = '+00:00';

-- 1. Perfiles de almacenamiento desacoplado (sin rutas absolutas del SO ni secretos planos)
INSERT INTO almacenamientos (codigo, nombre, driver, base_uri, config_json, es_predeterminado, activo)
VALUES
    (
        'local_default',
        'Acervo Local Montado',
        'local_mount',
        'local://acervo-archivos',
        JSON_OBJECT('base_path_env', 'ARCHIVE_LOCAL_BASE_PATH'),
        1,
        1
    ),
    (
        's3_compatible_standby',
        'Acervo S3 Compatible (Inactivo por defecto)',
        's3_compatible',
        's3://env-bucket',
        JSON_OBJECT(
            'endpoint_env', 'ARCHIVE_S3_ENDPOINT',
            'bucket_env', 'ARCHIVE_S3_BUCKET',
            'region_env', 'ARCHIVE_S3_REGION',
            'access_key_env', 'ARCHIVE_S3_ACCESS_KEY',
            'secret_env', 'ARCHIVE_S3_SECRET_KEY'
        ),
        0,
        0
    ),
    (
        'remote_http_standby',
        'Acervo HTTP Remoto (Inactivo por defecto)',
        'remote_http',
        'https://env-remote-archive',
        JSON_OBJECT(
            'base_url_env', 'ARCHIVE_REMOTE_HTTP_BASE_URL',
            'token_env', 'ARCHIVE_REMOTE_HTTP_TOKEN'
        ),
        0,
        0
    )
ON DUPLICATE KEY UPDATE
    nombre = VALUES(nombre),
    driver = VALUES(driver),
    base_uri = VALUES(base_uri),
    config_json = VALUES(config_json),
    es_predeterminado = VALUES(es_predeterminado),
    activo = VALUES(activo);

-- 2. Las 4 fuentes externas heterogeneas (URL base y tokens resueltos en runtime desde .env)
INSERT INTO sistemas_fuente (codigo, nombre, dominio_autoritativo, version_activa, endpoint_base, config_json, prioridad_precedencia, activo)
VALUES
    (
        'ext_admision',
        'Sistema de Admisión Externo',
        'estudiantes',
        'v1',
        '/mock/ext-admision',
        JSON_OBJECT(
            'base_url_env', 'EXTERNAL_API_BASE_URL',
            'token_env', 'SOURCE_ADMISION_TOKEN',
            'format', 'json',
            'endpoints', JSON_OBJECT('applicants', '/mock/ext-admision/v1/applicants')
        ),
        1,
        1
    ),
    (
        'ext_bienestar',
        'Fondo de Bienestar Externo',
        'beneficios_estudiantiles',
        'v1',
        '/mock/ext-bienestar',
        JSON_OBJECT(
            'base_url_env', 'EXTERNAL_API_BASE_URL',
            'token_env', 'SOURCE_BIENESTAR_TOKEN',
            'format', 'json',
            'endpoints', JSON_OBJECT('grants', '/mock/ext-bienestar/v1/grants')
        ),
        2,
        1
    ),
    (
        'ext_registro',
        'Registro Académico Externo',
        'inscripciones',
        'v1',
        '/mock/ext-registro',
        JSON_OBJECT(
            'base_url_env', 'EXTERNAL_API_BASE_URL',
            'token_env', 'SOURCE_REGISTRO_TOKEN',
            'format', 'json',
            'endpoints', JSON_OBJECT(
                'terms', '/mock/ext-registro/v1/terms',
                'courses', '/mock/ext-registro/v1/courses',
                'enrollments', '/mock/ext-registro/v1/enrollments'
            )
        ),
        3,
        1
    ),
    (
        'ext_lms',
        'LMS y Evaluaciones Externas',
        'calificaciones',
        'v2',
        '/mock/ext-lms',
        JSON_OBJECT(
            'base_url_env', 'EXTERNAL_API_BASE_URL',
            'token_env', 'SOURCE_LMS_TOKEN',
            'formats', JSON_ARRAY('json', 'xml'),
            'endpoints', JSON_OBJECT(
                'grades_v1', '/mock/ext-lms/v1/grades',
                'grades_v2', '/mock/ext-lms/v2/grades',
                'actas_xml', '/mock/ext-lms/v2/actas.xml'
            )
        ),
        4,
        1
    )
ON DUPLICATE KEY UPDATE
    nombre = VALUES(nombre),
    dominio_autoritativo = VALUES(dominio_autoritativo),
    version_activa = VALUES(version_activa),
    endpoint_base = VALUES(endpoint_base),
    config_json = VALUES(config_json),
    prioridad_precedencia = VALUES(prioridad_precedencia),
    activo = VALUES(activo);

-- 3. Lapsos / Periodos academicos UNEG
INSERT INTO periodos_academicos (codigo, nombre, tipo_lapso, fecha_inicio, fecha_fin, activo)
VALUES
    ('2026-I', 'Semestre Regular 2026-I', 'semestre_regular', '2026-03-16', '2026-07-03', 1),
    ('CIVA-2026', 'Curso Intensivo Vacacional CIVA 2026', 'civa_intensivo', '2026-07-20', '2026-08-21', 1),
    ('2026-T1', 'Trimestre Postgrado 2026-T1', 'trimestre_postgrado', '2026-01-19', '2026-04-17', 1),
    ('2026-M1', 'Módulo Postgrado 2026-M1', 'modular_postgrado', '2026-05-04', '2026-06-12', 1)
ON DUPLICATE KEY UPDATE
    nombre = VALUES(nombre),
    tipo_lapso = VALUES(tipo_lapso),
    fecha_inicio = VALUES(fecha_inicio),
    fecha_fin = VALUES(fecha_fin),
    activo = VALUES(activo);

-- 4. Catalogo base de Unidades Curriculares UNEG (incluye talleres 0 UC Art. 31)
INSERT INTO asignaturas (codigo, nombre, descripcion, tipo_unidad, creditos, area_conocimiento, departamento, activa)
VALUES
    (
        'INF-4214',
        'Bases de Datos II',
        'Modelado híbrido relacional y semiestructurado JSON, XML/XSD, índices avanzados, transacciones y optimización en MySQL 8.4.',
        'regular',
        4,
        'Ingeniería en Informática',
        'Ciencia y Tecnología',
        1
    ),
    (
        'INF-4215',
        'Ingeniería de Software',
        'Arquitectura en capas, contratos de integración, pruebas automatizadas TDD y control de calidad de software.',
        'regular',
        4,
        'Ingeniería en Informática',
        'Ciencia y Tecnología',
        1
    ),
    (
        'MAT-1113',
        'Matemática I',
        'Fundamentos de cálculo diferencial, límites, continuidad y aplicaciones en ingeniería.',
        'regular',
        3,
        'Ciencias Básicas',
        'Ciencia y Tecnología',
        1
    ),
    (
        'INF-5900',
        'Trabajo Especial de Grado',
        'Proyecto de investigación aplicada y desarrollo tecnológico para optar al título profesional.',
        'proyecto_investigacion',
        6,
        'Ingeniería en Informática',
        'Ciencia y Tecnología',
        1
    ),
    (
        'DHU-0001',
        'Taller de Ecología y Medio Ambiente',
        'Taller de Desarrollo Humano orientado a sustentabilidad ambiental y gestión ecológica regional.',
        'taller_desarrollo_humano',
        0,
        'Desarrollo Humano',
        'Formación General',
        1
    ),
    (
        'DHU-0002',
        'Participación Comunitaria y Ciudadanía',
        'Taller de Desarrollo Humano sobre vinculación social, ética ciudadana y servicio comunitario universitario.',
        'taller_desarrollo_humano',
        0,
        'Desarrollo Humano',
        'Formación General',
        1
    )
ON DUPLICATE KEY UPDATE
    nombre = VALUES(nombre),
    descripcion = VALUES(descripcion),
    tipo_unidad = VALUES(tipo_unidad),
    creditos = VALUES(creditos),
    area_conocimiento = VALUES(area_conocimiento),
    departamento = VALUES(departamento),
    activa = VALUES(activa);

-- 5. Usuarios RBAC semilla (PASSWORD_ARGON2ID solo para entorno local/pruebas; rotar en produccion)
-- Claves de desarrollo local:
--   admin@uneg.local    -> AdminUneg2026!
--   operador@uneg.local -> OperadorUneg2026!
--   consulta@uneg.local -> ConsultaUneg2026!
INSERT INTO usuarios (nombre, email, password_hash, rol, activo)
VALUES
    (
        'Administrador UNEG Hub',
        'admin@uneg.local',
        '$argon2id$v=19$m=65536,t=4,p=1$c3FWS3lmclo5RE52cG9Seg$51deyQ7QPO0IG7SAUMPtjzdWHtw2tihHyUs3s42B+JU',
        'admin',
        1
    ),
    (
        'Operador Integración UNEG',
        'operador@uneg.local',
        '$argon2id$v=19$m=65536,t=4,p=1$Lm95ZUpZVUJlSnl0eDl5Sg$bBcnq1cNtCefs8P6GI6YjgDYduwlvwIPhUPL1HfEvGE',
        'operador_integracion',
        1
    ),
    (
        'Usuario Consulta Kardex',
        'consulta@uneg.local',
        '$argon2id$v=19$m=65536,t=4,p=1$TExRWUdSbVh5akxMTEJpRA$7mLuryhLxrSeRTcoflk30DaWByTKXB9rc1fPSVJ7UwM',
        'consulta',
        1
    )
ON DUPLICATE KEY UPDATE
    nombre = VALUES(nombre),
    password_hash = VALUES(password_hash),
    rol = VALUES(rol),
    activo = VALUES(activo);
