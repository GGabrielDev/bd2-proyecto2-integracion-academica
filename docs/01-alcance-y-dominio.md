# 01 — Alcance, Dominio y Actores del Sistema

## 1. Descripción del Dominio Institucional

La institución administra un **acervo digital multimedia** compuesto por cinco tipos de recursos heterogéneos que comparten una identidad archivística común, relaciones hacia entidades transversales (**autores**, **colecciones**, **etiquetas**) y perfiles de **almacenamiento desacoplado**, pero que divergen fuertemente en sus metadatos técnicos y descriptivos.

### Taxonomía de los 5 Tipos de Recurso

| `tipo_recurso` | Descripción en el Acervo | Atributos Estables (Relacionales) | Metadatos Específicos Embebidos (`metadatos_json`) |
| :--- | :--- | :--- | :--- |
| **`libro`** | Monografías, libros digitales, ediciones escaneadas (PDF, EPUB) | Título, descripción, año, estado, archivo lógico, SHA-256 | `isbn`, `editorial`, `edicion`, `numero_paginas`, `idiomas[]`, `indice_capitulos[]`, `formato_digital`, `derechos` |
| **`fotografia`** | Acervo fotográfico histórico o documental (JPEG, PNG, TIFF, WebP) | Título, descripción, año, estado, archivo lógico, SHA-256 | `dimensiones` (`ancho_px`, `alto_px`), `espacio_color`, `exif` (`camara`, `lente`, `iso`, `apertura`, `velocidad_obturacion`, `fecha_captura`), `ubicacion`, `idiomas[]`, `derechos` |
| **`video`** | Grabaciones institucionales, conferencias, documentales (MP4, WebM) | Título, descripción, año, estado, archivo lógico, SHA-256 | `duracion_segundos`, `resolucion` (`ancho_px`, `alto_px`), `fps`, `codec_video`, `codec_audio`, `idiomas[]`, `idiomas_subtitulos[]`, `capitulos[]`, `derechos` |
| **`audio`** | Entrevistas, podcasts, registros sonoros, música (MP3, FLAC, OGG, WAV) | Título, descripción, año, estado, archivo lógico, SHA-256 | `duracion_segundos`, `bitrate_kbps`, `frecuencia_hz`, `canales`, `codec_audio`, `idiomas[]`, `transcripcion_disponible`, `pistas[]`, `derechos` |
| **`documento`** | Actas, informes técnicos, manuscritos, artículos PDF/DOCX/ODT | Título, descripción, año, estado, archivo lógico, SHA-256 | `tipo_documental`, `numero_paginas`, `entidad_emisora`, `codigo_expediente`, `idiomas[]`, `ocr_aplicado`, `palabras_clave_tecnicas[]`, `derechos` |

---

## 2. Actores y Matriz de Permisos (RBAC)

El sistema contempla tres roles bien delimitados:

| Capacidad / Operación | `lector` (Público Anónimo) | `curador` (Autenticado) | `admin` (Autenticado) |
| :--- | :---: | :---: | :---: |
| Explorar catálogo publicado (`estado = 'publicado'`) | Sí | Sí | Sí |
| Filtrar por autor, colección, tipo, etiqueta y atributos JSON | Sí | Sí | Sí |
| Ver ficha técnica y reproducir/descargar archivo público | Sí | Sí | Sí |
| Exportar ficha individual en JSON, XML (Dublin Core) y JSON-LD | Sí | Sí | Sí |
| Ver borradores y recursos archivados (`estado != 'publicado'`) | No | Sí | Sí |
| Crear, editar y publicar/archivar recursos y metadatos JSON | No | Sí | Sí |
| Subir y reemplazar archivos multimedia en almacenamiento asignado | No | Sí | Sí |
| Gestionar autores, colecciones y etiquetas | No | Sí | Sí |
| Importar recursos desde XML externo (validado con XSD + anti-XXE) | No | Sí | Sí |
| Exportar catálogo masivo (CSV / lote JSON / lote XML) | Limitado (solo publicados) | Sí | Sí |
| Gestionar perfiles de `almacenamientos` (local/remoto) | No | No | Sí |
| Administrar usuarios (`curador`, `admin`) y consultar auditoría | No | No | Sí |

---

## 3. Comparativa: MVP Académico vs. Producto de Producción

| Capacidad | MVP Base (Evaluación Mínima) | Producto Completo de Producción (VPS + Dominio) |
| :--- | :--- | :--- |
| **Modelado y Persistencia** | Esquema MySQL híbrido con columnas relacionales + columna JSON | Mismo esquema enriquecido con columnas `VIRTUAL` indexadas, índice multivaluado, `FULLTEXT`, auditoría y migraciones versionadas |
| **Validación** | JSON Schema validado en PHP con ejemplo válido e inválido | JSON Schema Draft 2020-12 modular (`$ref`) + XSD 1.0 para XML + guardas `CHECK` en MySQL + errores RFC 9457 |
| **Consultas** | 3 consultas demostrativas (relacional + semiestructurada) | 6+ consultas facetadas, paginadas y optimizadas con `EXPLAIN` verificado en pruebas de integración |
| **Archivos Multimedia** | Metadatos de referencia o carga simple | Almacenamiento desacoplado configurable (`local_mount`, `s3_compatible`, `remote_http`), validación MIME real (`finfo`), hash SHA-256 y streaming `HTTP Range` (206) |
| **Interfaz Web** | Vistas básicas para consultar e inspeccionar JSON | SPA en React + TypeScript con portal público, reproductor multimedia, panel administrativo y previsualizador JSON/XML |
| **Seguridad y Operación** | PDO preparado, escapado HTML y anti-XXE | Lo anterior + Argon2id, tokens/cookies `HttpOnly`, headers CSP/`nosniff`, Docker Compose con Caddy/Nginx TLS automático y Smoke Tests post-deploy |

---

## 4. Historias de Usuario Clave

### Portal Público de Catálogo (`lector`)
1. **Búsqueda facetada transversal**: Como visitante, quiero buscar por texto libre y combinar filtros por tipo de recurso, autor, colección y etiqueta para localizar materiales específicos del acervo.
2. **Filtrado sobre metadatos específicos**: Como investigador, quiero filtrar libros por ISBN o editorial, videos/audios por idioma o duración máxima, y fotografías por licencia o cámara para acotar resultados técnicos sin revisar ficha por ficha.
3. **Visualización y descarga desacoplada**: Como visitante, quiero previsualizar imágenes, leer/descargar libros o documentos y reproducir audio/video con adelanto (*seeking* vía `HTTP Range`) independientemente de en qué disco o servidor externo resida el binario.
4. **Interoperabilidad de ficha**: Como usuario externo, quiero descargar los metadatos de cualquier recurso publicado en JSON canónico, XML institucional o JSON-LD para reutilizarlos en otros sistemas bibliográficos.

### Panel Administrativo (`curador` / `admin`)
5. **Alta guiada con validación estricta**: Como curador, quiero registrar un recurso eligiendo su `tipo_recurso` y recibir retroalimentación precisa por campo (JSON Pointer) si `metadatos_json` incumple el esquema antes de que llegue a MySQL.
6. **Carga y verificación de archivo real**: Como curador, quiero subir un archivo multimedia seleccionando el perfil de almacenamiento destino (`almacenamientos`), verificando automáticamente su MIME real y su huella `SHA-256`.
7. **Importación XML segura**: Como curador, quiero importar un documento XML externo conforme al esquema XSD institucional para registrarlo en el catálogo, con rechazo seguro de cualquier payload malicioso (XXE/DTD).
8. **Gestión de perfiles de almacenamiento**: Como administrador, quiero configurar y probar conectividad de múltiples destinos de almacenamiento (disco secundario local en el VPS o repositorio remoto S3/HTTP) sin modificar la base de datos de recursos ni el código fuente.
