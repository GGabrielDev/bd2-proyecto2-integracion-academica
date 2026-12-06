# 02 — Modelo de Datos Híbrido (MySQL 8.4 LTS)

Este documento cumple y desarrolla los **Requisitos Técnicos Comunes D y E**: justifica qué datos se embeben y cuáles se referencian, define el esquema DDL completo para **MySQL 8.4 LTS** e incluye el catálogo de consultas relacionales y semiestructuradas con su estrategia de indexación.

---

## 1. Justificación Formal: Embeber vs. Referenciar

Se adopta un **modelo híbrido estricto** en MySQL 8.4 LTS (`InnoDB`): las entidades con identidad propia y ciclo de vida compartido se normalizan y referencian mediante claves foráneas, mientras que la variabilidad polimórfica de cada tipo de recurso se embebe en una columna `JSON` nativa.

| Dato / Entidad | Estrategia | Justificación Técnica y de Modelado |
| :--- | :--- | :--- |
| **Identidad del recurso** (`id`, `uuid_publico`, `tipo_recurso`, `titulo`, `descripcion`, `anio_publicacion`, `estado`) | **Columnas relacionales estables** en `recursos` | Presentes en el 100% de los 5 tipos; participan en llaves primarias, filtros obligatorios, índices `FULLTEXT`, ordenamiento y control de visibilidad (`publicado` / `borrador`). |
| **Ubicación lógica del binario** (`almacenamiento_id`, `storage_key`, `mime_type`, `tamano_bytes`, `checksum_sha256`) | **Columnas relacionales + FK** a `almacenamientos` | La integridad referencial garantiza que ningún recurso apunte a un perfil de almacenamiento inexistente; `checksum_sha256` permite detectar duplicados y verificar integridad sin parsear JSON. |
| **`autores` (+ `recurso_autor`)** | **Referenciada (`N:M`)** | Un autor participa en múltiples libros, videos o fotografías y un recurso tiene múltiples autores con `rol` (`autor`, `director`, `fotografo`, `editor`, `interprete`) y `orden`. Embeber duplicaría biografías/ORCID y provocaría anomalías de actualización al corregir el nombre de un autor. |
| **`colecciones` (+ `recurso_coleccion`)** | **Referenciada (`N:M`)** | Las colecciones son agrupaciones institucionales curadas con jerarquía (`coleccion_padre_id`), slug único y descripción propia. Referenciarlas permite renombrar o reorganizar una colección en una sola fila. |
| **`etiquetas` (+ `recurso_etiqueta`)** | **Referenciada (`N:M`)** | Vocabulario controlado y normalizado (`slug` único) para evitar variaciones tipográficas (`historia` vs `Historia`) y facilitar conteos por etiqueta con índices B-Tree clásicos. |
| **`usuarios` y `auditoria_eventos`** | **Referenciada (`1:N`)** | Seguridad, autenticación RBAC y trazabilidad de operaciones administrativas requieren integridad referencial y restricciones relacionales estrictas. |
| **Atributos específicos por tipo y estructuras anidadas** (`isbn`, `exif`, `duracion_segundos`, `fps`, `codec_video`, `idiomas[]`, `capitulos[]`, `pistas[]`, `derechos`) | **Embebida en `recursos.metadatos_json`** | Son atributos dispersos (un libro no tiene `fps`; una fotografía no tiene `isbn`) y con anidamiento natural (objetos `exif`, arreglos de `capitulos` o `idiomas`). Normalizarlos en 5+ tablas satélite con múltiples `LEFT JOIN` añadiría complejidad innecesaria, filas nulas y migraciones DDL cada vez que evolucione un campo técnico. |

---

## 2. Diagrama Entidad-Relación (ERD)

```mermaid
erDiagram
    ALMACENAMIENTOS ||--o{ RECURSOS : "aloja"
    USUARIOS ||--o{ RECURSOS : "crea"
    USUARIOS ||--o{ AUDITORIA_EVENTOS : "ejecuta"
    RECURSOS ||--o{ AUDITORIA_EVENTOS : "registra"
    RECURSOS ||--o{ RECURSO_AUTOR : "tiene"
    AUTORES ||--o{ RECURSO_AUTOR : "participa"
    RECURSOS ||--o{ RECURSO_COLECCION : "pertenece"
    COLECCIONES ||--o{ RECURSO_COLECCION : "agrupa"
    COLECCIONES ||--o{ COLECCIONES : "subcoleccion"
    RECURSOS ||--o{ RECURSO_ETIQUETA : "clasifica"
    ETIQUETAS ||--o{ RECURSO_ETIQUETA : "etiqueta"

    ALMACENAMIENTOS {
        bigint id PK
        varchar codigo UK
        enum driver
        varchar base_uri
        json config_json
        tinyint activo
    }

    USUARIOS {
        bigint id PK
        varchar nombre
        varchar email UK
        varchar password_hash
        enum rol
        tinyint activo
    }

    RECURSOS {
        bigint id PK
        char uuid_publico UK
        enum tipo_recurso
        varchar titulo
        text descripcion
        smallint anio_publicacion
        enum estado
        bigint almacenamiento_id FK
        varchar storage_key
        varchar mime_type
        bigint tamano_bytes
        char checksum_sha256
        json metadatos_json
        varchar isbn_virtual
        varchar licencia_virtual
        int duracion_seg_virtual
        smallint anio_meta_virtual
        bigint creado_por FK
    }

    AUTORES {
        bigint id PK
        varchar nombre_completo
        varchar slug UK
        varchar orcid UK
        varchar pais_origen
    }

    RECURSO_AUTOR {
        bigint recurso_id PK,FK
        bigint autor_id PK,FK
        enum rol PK
        smallint orden
    }

    COLECCIONES {
        bigint id PK
        varchar nombre
        varchar slug UK
        bigint coleccion_padre_id FK
    }

    RECURSO_COLECCION {
        bigint recurso_id PK,FK
        bigint coleccion_id PK,FK
        int orden
    }

    ETIQUETAS {
        bigint id PK
        varchar nombre
        varchar slug UK
    }

    RECURSO_ETIQUETA {
        bigint recurso_id PK,FK
        bigint etiqueta_id PK,FK
    }

    AUDITORIA_EVENTOS {
        bigint id PK
        bigint usuario_id FK
        bigint recurso_id FK
        varchar accion
        json detalle_json
        datetime creado_en
    }
```

---

## 3. Esquema SQL Preliminar (MySQL 8.4 LTS)

> **Nota sobre compatibilidad:** Este DDL usa características nativas de **MySQL 8.4 LTS** (columna binaria `JSON`, `JSON_VALUE(..., RETURNING ...)`, columnas `VIRTUAL` indexadas, índice multivaluado `ARRAY`, `FULLTEXT` y restricciones `CHECK`). No es compatible con MariaDB ni MySQL 5.7.

```sql
CREATE DATABASE IF NOT EXISTS acervo_institucional
    CHARACTER SET utf8mb4
    COLLATE utf8mb4_0900_ai_ci;

USE acervo_institucional;

-- 1. Usuarios administrativos y curadores
CREATE TABLE usuarios (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    nombre VARCHAR(150) NOT NULL,
    email VARCHAR(190) NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    rol ENUM('admin', 'curador') NOT NULL DEFAULT 'curador',
    activo TINYINT(1) NOT NULL DEFAULT 1,
    creado_en DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    actualizado_en DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
    CONSTRAINT uq_usuarios_email UNIQUE (email)
) ENGINE=InnoDB;

-- 2. Perfiles de almacenamiento multimedia desacoplado (disco distinto o servidor remoto)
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
    actualizado_en DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
    CONSTRAINT uq_almacenamientos_codigo UNIQUE (codigo),
    CONSTRAINT chk_almacenamientos_config_obj CHECK (JSON_TYPE(config_json) = 'OBJECT')
) ENGINE=InnoDB;

-- 3. Tabla central híbrida: columnas relacionales estables + metadatos_json polimórficos
CREATE TABLE recursos (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    uuid_publico CHAR(36) NOT NULL,
    tipo_recurso ENUM('libro', 'fotografia', 'video', 'audio', 'documento') NOT NULL,
    titulo VARCHAR(255) NOT NULL,
    descripcion TEXT NULL,
    anio_publicacion SMALLINT UNSIGNED NULL,
    estado ENUM('borrador', 'publicado', 'archivado') NOT NULL DEFAULT 'borrador',

    -- Referencia lógica al archivo multimedia real (desacoplado)
    almacenamiento_id BIGINT UNSIGNED NOT NULL,
    storage_key VARCHAR(512) NOT NULL,
    mime_type VARCHAR(127) NOT NULL,
    tamano_bytes BIGINT UNSIGNED NOT NULL,
    checksum_sha256 CHAR(64) NOT NULL,

    -- Documento semiestructurado con metadatos específicos por tipo
    metadatos_json JSON NOT NULL,

    -- Columnas generadas VIRTUAL para indexar atributos JSON frecuentes sin duplicar fila
    isbn_virtual VARCHAR(20) GENERATED ALWAYS AS (
        JSON_VALUE(metadatos_json, '$.isbn' RETURNING CHAR(20))
    ) VIRTUAL,
    licencia_virtual VARCHAR(64) GENERATED ALWAYS AS (
        JSON_VALUE(metadatos_json, '$.derechos.licencia' RETURNING CHAR(64))
    ) VIRTUAL,
    duracion_seg_virtual INT UNSIGNED GENERATED ALWAYS AS (
        JSON_VALUE(metadatos_json, '$.duracion_segundos' RETURNING UNSIGNED)
    ) VIRTUAL,
    anio_meta_virtual SMALLINT UNSIGNED GENERATED ALWAYS AS (
        JSON_VALUE(metadatos_json, '$.anio_original' RETURNING UNSIGNED)
    ) VIRTUAL,

    creado_por BIGINT UNSIGNED NULL,
    creado_en DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    actualizado_en DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),

    CONSTRAINT uq_recursos_uuid UNIQUE (uuid_publico),
    CONSTRAINT uq_recursos_storage UNIQUE (almacenamiento_id, storage_key),
    CONSTRAINT uq_recursos_isbn UNIQUE (isbn_virtual),
    CONSTRAINT fk_recursos_almacenamiento FOREIGN KEY (almacenamiento_id)
        REFERENCES almacenamientos(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_recursos_usuario FOREIGN KEY (creado_por)
        REFERENCES usuarios(id) ON UPDATE CASCADE ON DELETE SET NULL,

    -- Guardas estructurales ligeras en motor de BD (la validación completa corre en PHP Draft 2020-12)
    CONSTRAINT chk_recursos_json_obj CHECK (JSON_TYPE(metadatos_json) = 'OBJECT'),
    CONSTRAINT chk_recursos_schema_ver CHECK (JSON_CONTAINS_PATH(metadatos_json, 'one', '$.schema_version')),
    CONSTRAINT chk_recursos_tamano CHECK (tamano_bytes > 0),

    -- Índices relacionales y virtuales
    INDEX idx_recursos_tipo_estado_anio (tipo_recurso, estado, anio_publicacion),
    INDEX idx_recursos_licencia (licencia_virtual),
    INDEX idx_recursos_duracion (duracion_seg_virtual),
    INDEX idx_recursos_checksum (checksum_sha256),

    -- Índice Multivaluado MySQL 8 para arreglos de idiomas ($.idiomas)
    INDEX idx_recursos_idiomas ((CAST(metadatos_json->'$.idiomas' AS CHAR(10) ARRAY))),

    -- Índice de texto completo sobre columnas relacionales
    FULLTEXT INDEX ftx_recursos_texto (titulo, descripcion)
) ENGINE=InnoDB;

-- 4. Autores normalizados y relación N:M con rol
CREATE TABLE autores (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    nombre_completo VARCHAR(180) NOT NULL,
    slug VARCHAR(190) NOT NULL,
    orcid VARCHAR(32) NULL,
    pais_origen CHAR(2) NULL,
    biografia TEXT NULL,
    creado_en DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    CONSTRAINT uq_autores_slug UNIQUE (slug),
    CONSTRAINT uq_autores_orcid UNIQUE (orcid),
    INDEX idx_autores_nombre (nombre_completo)
) ENGINE=InnoDB;

CREATE TABLE recurso_autor (
    recurso_id BIGINT UNSIGNED NOT NULL,
    autor_id BIGINT UNSIGNED NOT NULL,
    rol ENUM('autor', 'coautor', 'director', 'fotografo', 'interprete', 'editor', 'compilador') NOT NULL DEFAULT 'autor',
    orden SMALLINT UNSIGNED NOT NULL DEFAULT 1,
    PRIMARY KEY (recurso_id, autor_id, rol),
    CONSTRAINT fk_ra_recurso FOREIGN KEY (recurso_id) REFERENCES recursos(id) ON DELETE CASCADE,
    CONSTRAINT fk_ra_autor FOREIGN KEY (autor_id) REFERENCES autores(id) ON DELETE RESTRICT,
    INDEX idx_ra_autor (autor_id, recurso_id)
) ENGINE=InnoDB;

-- 5. Colecciones jerárquicas y relación N:M
CREATE TABLE colecciones (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    nombre VARCHAR(150) NOT NULL,
    slug VARCHAR(160) NOT NULL,
    descripcion TEXT NULL,
    coleccion_padre_id BIGINT UNSIGNED NULL,
    creado_en DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    CONSTRAINT uq_colecciones_slug UNIQUE (slug),
    CONSTRAINT fk_colecciones_padre FOREIGN KEY (coleccion_padre_id)
        REFERENCES colecciones(id) ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE recurso_coleccion (
    recurso_id BIGINT UNSIGNED NOT NULL,
    coleccion_id BIGINT UNSIGNED NOT NULL,
    orden INT UNSIGNED NOT NULL DEFAULT 1,
    PRIMARY KEY (recurso_id, coleccion_id),
    CONSTRAINT fk_rc_recurso FOREIGN KEY (recurso_id) REFERENCES recursos(id) ON DELETE CASCADE,
    CONSTRAINT fk_rc_coleccion FOREIGN KEY (coleccion_id) REFERENCES colecciones(id) ON DELETE RESTRICT,
    INDEX idx_rc_coleccion (coleccion_id, orden)
) ENGINE=InnoDB;

-- 6. Etiquetas normalizadas y relación N:M
CREATE TABLE etiquetas (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    nombre VARCHAR(80) NOT NULL,
    slug VARCHAR(90) NOT NULL,
    CONSTRAINT uq_etiquetas_slug UNIQUE (slug)
) ENGINE=InnoDB;

CREATE TABLE recurso_etiqueta (
    recurso_id BIGINT UNSIGNED NOT NULL,
    etiqueta_id BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (recurso_id, etiqueta_id),
    CONSTRAINT fk_re_recurso FOREIGN KEY (recurso_id) REFERENCES recursos(id) ON DELETE CASCADE,
    CONSTRAINT fk_re_etiqueta FOREIGN KEY (etiqueta_id) REFERENCES etiquetas(id) ON DELETE CASCADE,
    INDEX idx_re_etiqueta (etiqueta_id, recurso_id)
) ENGINE=InnoDB;

-- 7. Registro de auditoría de operaciones críticas
CREATE TABLE auditoria_eventos (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    usuario_id BIGINT UNSIGNED NULL,
    recurso_id BIGINT UNSIGNED NULL,
    accion VARCHAR(80) NOT NULL,
    detalle_json JSON NULL,
    ip_origen VARCHAR(45) NULL,
    creado_en DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    CONSTRAINT fk_auditoria_usuario FOREIGN KEY (usuario_id) REFERENCES usuarios(id) ON DELETE SET NULL,
    CONSTRAINT fk_auditoria_recurso FOREIGN KEY (recurso_id) REFERENCES recursos(id) ON DELETE SET NULL,
    INDEX idx_auditoria_fecha (creado_en),
    INDEX idx_auditoria_recurso (recurso_id)
) ENGINE=InnoDB;
```

---

## 4. Catálogo de Consultas Objetivo (Requisito E)

Todas las consultas se ejecutarán desde PHP mediante **PDO con sentencias preparadas** (`?` o `:param`).

### Consulta 1 — Filtrado relacional combinado (autor, colección, tipo y etiqueta)
Resuelve el caso base del catálogo combinando los ejes principales del requerimiento:

```sql
SELECT DISTINCT
    r.id, r.uuid_publico, r.tipo_recurso, r.titulo, r.anio_publicacion,
    r.mime_type, r.tamano_bytes, a.codigo AS almacenamiento_codigo
FROM recursos r
INNER JOIN almacenamientos a ON a.id = r.almacenamiento_id
INNER JOIN recurso_autor ra ON ra.recurso_id = r.id
INNER JOIN autores au ON au.id = ra.autor_id
INNER JOIN recurso_coleccion rc ON rc.recurso_id = r.id
INNER JOIN colecciones c ON c.id = rc.coleccion_id
INNER JOIN recurso_etiqueta re ON re.recurso_id = r.id
INNER JOIN etiquetas e ON e.id = re.etiqueta_id
WHERE r.estado = 'publicado'
  AND r.tipo_recurso = :tipo_recurso
  AND au.slug = :autor_slug
  AND c.slug = :coleccion_slug
  AND e.slug = :etiqueta_slug
ORDER BY r.anio_publicacion DESC, r.id DESC
LIMIT :limit OFFSET :offset;
```

### Consulta 2 — Búsqueda de libros por ISBN o editorial usando columna `VIRTUAL` indexada
Aprovecha `uq_recursos_isbn` sobre `isbn_virtual` sin escanear `metadatos_json` fila por fila:

```sql
SELECT
    r.id, r.uuid_publico, r.titulo, r.isbn_virtual AS isbn,
    r.metadatos_json->>'$.editorial' AS editorial,
    JSON_EXTRACT(r.metadatos_json, '$.numero_paginas') AS numero_paginas
FROM recursos r
WHERE r.estado = 'publicado'
  AND r.tipo_recurso = 'libro'
  AND (
      r.isbn_virtual = :isbn
      OR r.metadatos_json->>'$.editorial' = :editorial
  );
```

### Consulta 3 — Filtrado de videos/audios por duración (`VIRTUAL`) e idioma (`Índice Multivaluado`)
Combina el índice B-Tree en `duracion_seg_virtual` con el índice multivaluado `idx_recursos_idiomas`:

```sql
SELECT
    r.id, r.uuid_publico, r.tipo_recurso, r.titulo,
    r.duracion_seg_virtual AS duracion_segundos,
    r.metadatos_json->'$.idiomas' AS idiomas
FROM recursos r
WHERE r.estado = 'publicado'
  AND r.tipo_recurso IN ('video', 'audio')
  AND r.duracion_seg_virtual BETWEEN :duracion_min AND :duracion_max
  AND :idioma MEMBER OF (CAST(r.metadatos_json->'$.idiomas' AS CHAR(10) ARRAY))
ORDER BY r.duracion_seg_virtual ASC;
```

### Consulta 4 — Filtrado de fotografías por metadatos EXIF anidados y licencia (`VIRTUAL`)
Combina filtrado por columna generada (`licencia_virtual`) y rutas anidadas dentro del JSON (`$.exif.camara`, `$.exif.iso`, `$.ubicacion.pais`):

```sql
SELECT
    r.id, r.uuid_publico, r.titulo, r.licencia_virtual AS licencia,
    r.metadatos_json->>'$.exif.camara' AS camara,
    CAST(JSON_EXTRACT(r.metadatos_json, '$.exif.iso') AS UNSIGNED) AS iso,
    r.metadatos_json->>'$.ubicacion.pais' AS pais
FROM recursos r
WHERE r.estado = 'publicado'
  AND r.tipo_recurso = 'fotografia'
  AND r.licencia_virtual = :licencia
  AND r.metadatos_json->>'$.exif.camara' LIKE CONCAT(:camara_prefijo, '%')
  AND JSON_VALUE(r.metadatos_json, '$.exif.iso' RETURNING UNSIGNED) <= :iso_max;
```

### Consulta 5 — Búsqueda de texto completo (`FULLTEXT`) con facetas
Combina relevancia textual de MySQL (`MATCH ... AGAINST`) con filtros por tipo y colección:

```sql
SELECT
    r.id, r.uuid_publico, r.tipo_recurso, r.titulo, r.anio_publicacion,
    MATCH(r.titulo, r.descripcion) AGAINST (:termino IN NATURAL LANGUAGE MODE) AS relevancia
FROM recursos r
INNER JOIN recurso_coleccion rc ON rc.recurso_id = r.id
INNER JOIN colecciones c ON c.id = rc.coleccion_id
WHERE r.estado = 'publicado'
  AND c.slug = :coleccion_slug
  AND MATCH(r.titulo, r.descripcion) AGAINST (:termino IN NATURAL LANGUAGE MODE)
ORDER BY relevancia DESC
LIMIT :limit OFFSET :offset;
```

### Consulta 6 — Reporte analítico con `JSON_TABLE` por idioma y tipo de recurso
Desagrega el arreglo semiestructurado `$.idiomas` en filas relacionales virtuales para generar estadísticas del acervo:

```sql
SELECT
    r.tipo_recurso,
    jt.codigo_idioma,
    COUNT(*) AS total_recursos,
    ROUND(SUM(r.tamano_bytes) / 1048576, 2) AS total_mb
FROM recursos r,
JSON_TABLE(
    r.metadatos_json,
    '$.idiomas[*]' COLUMNS (
        codigo_idioma VARCHAR(10) PATH '$'
    )
) AS jt
WHERE r.estado = 'publicado'
GROUP BY r.tipo_recurso, jt.codigo_idioma
ORDER BY total_recursos DESC, r.tipo_recurso ASC;
```

---

## 5. Verificación Esperada de Planes de Ejecución (`EXPLAIN`)

En las pruebas de integración contra **MySQL 8.4 real** (ver [docs/06-estrategia-tdd-y-pruebas.md](06-estrategia-tdd-y-pruebas.md)), se verificará mediante `EXPLAIN FORMAT=JSON` que:
1. La búsqueda por ISBN exacto usa el índice `uq_recursos_isbn` (`access_type: "const"` o `"ref"`).
2. El filtro `:idioma MEMBER OF (CAST(metadatos_json->'$.idiomas' AS CHAR(10) ARRAY))` utiliza `idx_recursos_idiomas` (`type: "ref"` o `"range"` en índice multivaluado) y no un *full table scan*.
3. El filtro `licencia_virtual` y `duracion_seg_virtual` emplean `idx_recursos_licencia` / `idx_recursos_duracion`.
4. La búsqueda textual utiliza `ftx_recursos_texto` (`type: "fulltext"`).
