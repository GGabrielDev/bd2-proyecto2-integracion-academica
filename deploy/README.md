# Despliegue manual del integrador BD2 en VPS

Este runbook define el despliegue productivo manual y asistido del integrador académico UNEG sobre Docker Compose, Nginx interno, PHP 8.4-FPM, MySQL 8.4 y el Caddy central del VPS.

## Decisiones cerradas de Issue #6

- Dominio operativo elegido: `bd2.gaboggamer.online`.
- `gaboggamer.online` es un dominio disponible en el entorno del proyecto, no una dependencia funcional ni contractual de la aplicación. El dominio debe permanecer configurable mediante `APP_DOMAIN`; otro entorno puede usar cualquier dominio o subdominio que apunte al VPS.
- El código versionado vive en `/home/gabogg/Proyects/bd2-proyecto2-integracion-academica`.
- La configuración operativa y el Compose de producción viven en `/home/gabogg/docker/bd2`.
- El Caddy central ya existente termina TLS y enruta hacia el stack BD2 a través de la red Docker externa `proxy`.
- El servicio web interno escucha en `80` y no publica puertos propios al host.
- MySQL 8.4 solo pertenece a la red interna del Compose; no se publica `3306`.
- El driver de archivos inicial es `local_mount`, montado en el contenedor como `/mnt/acervo-archivos` mediante un volumen persistente separado.
- **Sin despliegues de previsualización (*staging*) por rama en el VPS (Q3):** no se habilitan despliegues *preview*/*staging* por rama en el VPS; las ramas de desarrollo/PR se validan localmente con `deploy/docker-compose.test.yml`.
- Todo despliegue al VPS se realiza manualmente desde `main`, después de revisión y checks aprobados.
- No se usará GitHub Actions para transportar secretos ni ejecutar el despliegue.
- Antes de cada actualización se crea un único respaldo vigente de MySQL y del volumen de archivos.
- El respaldo se conserva si la actualización falla. Después de una actualización exitosa puede reemplazarse por el respaldo previo a la siguiente actualización.

## Topología esperada

```text
Internet :443
    |
    v
Caddy central (contenedor existente, red proxy)
    |
    +--> bd2-web:80 (red proxy + red interna BD2)
             |
             +--> bd2-api (red interna BD2)
             +--> bd2-db / MySQL 8.4 (red interna BD2)

bd2-api --> volumen bd2_archive_data:/mnt/acervo-archivos
bd2-db  --> volumen bd2_mysql_data
```

El Caddy central no debe conectarse directamente a PHP-FPM. `bd2-web` es la frontera HTTP interna del stack y decide cómo servir la SPA y derivar `/api/v1` y `/mock` hacia la API.

## DNS y TLS

1. Crear o verificar un registro `A`:

   ```text
   bd2.gaboggamer.online -> IP pública del VPS
   ```

2. Verificar que un registro `AAAA` existente no apunte a una IPv6 no funcional. Corregirlo o retirarlo si corresponde.
3. Añadir al Caddy central una ruta equivalente a (ver [`deploy/caddy/Caddyfile`](caddy/Caddyfile)):

   ```caddy
   {$APP_DOMAIN:bd2.gaboggamer.online} {
       reverse_proxy bd2-web:80
   }
   ```

   El nombre `bd2-web` debe resolverse desde la red Docker externa `proxy` mediante el alias del servicio `web`.
4. Caddy gestiona automáticamente el certificado TLS. No se deben versionar certificados, claves privadas ni archivos de ACME.

El host `bd2.gaboggamer.online` es una elección de despliegue de este entorno. El código no debe asumir ese dominio en URLs, lógica de negocio, validaciones ni pruebas unitarias.

## Secretos y configuración

El archivo real de producción debe existir únicamente en:

```text
/home/gabogg/docker/bd2/.env
```

Requisitos mínimos:

```bash
chmod 600 /home/gabogg/docker/bd2/.env
```

El repositorio solo contiene `deploy/.env.example`, con nombres de variables y marcadores no funcionales. Nunca se deben versionar:

- contraseñas de MySQL;
- tokens de fuentes externas;
- claves privadas SSH;
- certificados TLS;
- dumps reales;
- `.env` o copias del `.env`;
- credenciales de almacenamiento remoto;
- logs de producción que contengan secretos o datos nominales.

Las tablas de la aplicación deben almacenar únicamente referencias a variables de entorno (`*_ENV`), nunca el valor secreto.

## Actualización manual segura

Todas las operaciones se ejecutan desde el VPS y requieren inspección humana. Los comandos siguientes son una guía; confirmar los nombres de servicios y volúmenes con `docker compose config` y `docker volume ls` antes de ejecutarlos.

### 1. Inspeccionar el estado actual

La configuración operativa y el `.env` real viven en `/home/gabogg/docker/bd2`; el Compose versionado vive dentro del checkout. Definir primero la ruta del checkout:

```bash
export PROJECT_DIR=/home/gabogg/Proyects/bd2-proyecto2-integracion-academica
export DEPLOY_DIR=/home/gabogg/docker/bd2

cd "$DEPLOY_DIR"
git -C "$PROJECT_DIR" status --short --branch
docker compose --env-file "$DEPLOY_DIR/.env" -f "$PROJECT_DIR/deploy/docker-compose.yml" ps
docker compose --env-file "$DEPLOY_DIR/.env" -f "$PROJECT_DIR/deploy/docker-compose.yml" config --quiet
```

### 2. Crear el único respaldo previo

```bash
export PROJECT_DIR=/home/gabogg/Proyects/bd2-proyecto2-integracion-academica
export DEPLOY_DIR=/home/gabogg/docker/bd2

# Crear el backup en un directorio temporal y promoverlo solo al terminar.
export BACKUP_TMP="$DEPLOY_DIR/.backup-tmp"
export BACKUP_DIR=/home/gabogg/backups/bd2/current
mkdir -p "$BACKUP_TMP"

# Reemplazar los nombres de servicio/volumen solo si el Compose final los cambia.
docker compose --env-file "$DEPLOY_DIR/.env" \
  -f "$PROJECT_DIR/deploy/docker-compose.yml" exec -T db \
  sh -c 'exec mysqldump -uroot -p"$MYSQL_ROOT_PASSWORD" \
    --single-transaction --routines --triggers "$MYSQL_DATABASE"' \
  | gzip -c > "$BACKUP_TMP/mysql.sql.gz"

docker run --rm \
  -v bd2_archive_data:/source:ro \
  -v "$BACKUP_TMP":/backup \
  alpine:3.20 \
  tar -czf /backup/archive-data.tar.gz -C /source .

git -C "$PROJECT_DIR" rev-parse HEAD > "$BACKUP_TMP/commit.txt"
( cd "$BACKUP_TMP" && sha256sum mysql.sql.gz archive-data.tar.gz ) \
  > "$BACKUP_TMP/manifest.txt"

gzip -t "$BACKUP_TMP/mysql.sql.gz"
tar -tzf "$BACKUP_TMP/archive-data.tar.gz" >/dev/null
sha256sum -c "$BACKUP_TMP/manifest.txt"

rm -rf "$BACKUP_DIR"
mkdir -p "$(dirname "$BACKUP_DIR")"
mv "$BACKUP_TMP" "$BACKUP_DIR"
```

### 3. Actualizar el código

```bash
git -C /home/gabogg/Proyects/bd2-proyecto2-integracion-academica fetch origin main
git -C /home/gabogg/Proyects/bd2-proyecto2-integracion-academica checkout main
git -C /home/gabogg/Proyects/bd2-proyecto2-integracion-academica pull --ff-only origin main
```

La ejecución productiva debe corresponder exactamente a un commit identificado de `main`.

### 4. Construir, migrar y levantar

```bash
export PROJECT_DIR=/home/gabogg/Proyects/bd2-proyecto2-integracion-academica
export DEPLOY_DIR=/home/gabogg/docker/bd2

docker compose --env-file "$DEPLOY_DIR/.env" -f "$PROJECT_DIR/deploy/docker-compose.yml" config --quiet
docker compose --env-file "$DEPLOY_DIR/.env" -f "$PROJECT_DIR/deploy/docker-compose.yml" build
docker compose --env-file "$DEPLOY_DIR/.env" -f "$PROJECT_DIR/deploy/docker-compose.yml" up -d
```

Las migraciones deben ejecutarse después de verificar el respaldo y antes de considerar la actualización exitosa. Las migraciones destructivas, restauraciones de BD, eliminación de volúmenes y truncados requieren confirmación humana explícita en ese momento; no se ejecutan como parte de un flujo automático.

En un primer despliegue limpio en producción (el archivo `database/seeds/002_seed_dev_users.sql` es exclusivo para dev/test y no se monta en `deploy/docker-compose.yml`), provisionar el administrador inicial usando `BOOTSTRAP_ADMIN_EMAIL`, `BOOTSTRAP_ADMIN_PASSWORD` (≥ 12 caracteres) y `BOOTSTRAP_ADMIN_NAME` en `/home/gabogg/docker/bd2/.env`:

```bash
docker compose --env-file "$DEPLOY_DIR/.env" -f "$PROJECT_DIR/deploy/docker-compose.yml" \
  exec -T api php /var/www/html/backend/bin/bootstrap_admin.php
```

### 5. Ejecutar smoke tests

Como mínimo (también automatizado vía `php tests/Smoke/run_smoke.php` desde un host con PHP 8.4 o desde un contenedor de pruebas con `tests/` montado, como `api_test` en `deploy/docker-compose.test.yml`; el contenedor productivo `api` solo empaqueta `backend/` y `schemas/`):

```text
GET /                                         -> 200 (SPA React)
GET /api/v1/health                            -> 200
GET /mock/ext-admision/v1/applicants          -> 200
GET /mock/ext-bienestar/v1/grants             -> 200
GET /mock/ext-registro/v1/terms               -> 200
GET /mock/ext-lms/v2/grades                   -> 200
GET /api/v1/academico/estadisticas/competencias -> 200 sin login
GET /api/v1/academico/estudiantes/V-18234567/kardex -> 401 sin login
```

También verificar TLS, `Content-Type`, ausencia de `3306` publicado y logs de Caddy/API/MySQL.

Solo después de que todos los checks pasen se considera confirmada la actualización.

## Fallo y rollback

Si el smoke test falla:

1. No borrar el respaldo vigente.
2. No restaurar automáticamente la base de datos.
3. Conservar logs y commit desplegado para diagnóstico.
4. Volver a la imagen/commit anterior y reiniciar servicios si el problema es de aplicación.
5. Restaurar la BD únicamente cuando una migración incompatible lo requiera y después de confirmación humana explícita.
6. Verificar nuevamente salud, privacidad y conectividad antes de declarar rollback exitoso.

El respaldo previo no se reemplaza mientras la actualización esté en estado fallido.

## Protección de `main` (Q4)

La configuración de GitHub se administra manualmente sobre `main` (alineada con [`docs/09-flujo-ramas-y-despliegue.md`](../docs/09-flujo-ramas-y-despliegue.md)):

- Pull Request obligatorio antes de fusionar a `main` (`required_approving_review_count: 1`, `dismiss_stale_reviews: true`);
- resolución de conversaciones e historial lineal (`required_linear_history: true`);
- sin push directo ordinario, sin force-push y sin eliminación de la rama;
- actualmente no existen workflows en `.github/workflows/` (`required_status_checks: null` hasta habilitar los checks objetivo `phpunit-unit`, `phpunit-integration-mysql` y `frontend-build` definidos en `docs/09-flujo-ramas-y-despliegue.md`);
- sin secretos de producción en GitHub;
- despliegue posterior manual y asistido por SSH desde `main`.

GitHub Actions no transporta secretos ni forma parte de este diseño de despliegue al VPS.

## Criterios de cierre operativo

Issue #6 se considera implementado cuando:

- DNS resuelve el subdominio elegido;
- Caddy central sirve HTTPS y enruta a `bd2-web`;
- el stack no publica MySQL;
- `.env` real existe solo en el VPS con permisos restrictivos;
- el respaldo previo único puede generarse, verificarse y listar su contenido;
- el procedimiento manual de actualización y rollback está probado;
- no hay secretos ni datos de producción en el historial Git.
