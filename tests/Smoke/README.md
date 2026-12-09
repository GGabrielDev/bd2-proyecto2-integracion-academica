# Nivel 3 — Smoke Tests Post-Deploy (`< 30s`)

Suite HTTP sin dependencias externas en PHP 8.4 para validar la salud del despliegue (local Docker Compose o VPS HTTPS/Caddy) en menos de 30 segundos.

## Checks Automatizados (10 verificaciones)

1. `SMOKE-01`: `GET /api/v1/health` → `200`, `status=ok`, `checks.database=ok`, `checks.storage=ok`.
2. `SMOKE-02`: Endpoints del simulador externo `/mock/ext-admision/v1/applicants`, `/mock/ext-bienestar/v1/grants`, `/mock/ext-registro/v1/enrollments`, `/mock/ext-lms/v2/grades` y `/mock/ext-lms/v2/actas.xml` activos (`200`).
3. `SMOKE-03`: SPA React/TS (`GET /`) responde `200` `text/html`.
4. `SMOKE-04`: Catálogo público `FULLTEXT` (`?q=MySQL` → `INF-4214`) y lapsos académicos responden `200` sin datos nominales.
5. `SMOKE-05`: Estadísticas agregadas públicas (`competencias` y `rendimiento-evaluaciones` `JSON_TABLE`) responden `200` sin cédulas ni nombres.
6. `SMOKE-06`: Privacidad: Kardex individual anónimo (`kardex` y `kardex.html`) responde `401` JSON estándar.
7. `SMOKE-07`: Seguridad RBAC: `POST /api/v1/ingesta/sincronizar-todo` y `POST /api/v1/mock/config` anónimos responden `401` JSON estándar.
8. `SMOKE-08`: Autenticación + exportación XML institucional (`GET /api/v1/export/acta?asignatura=INF-4214&lapso=2026-I&format=xml`) devuelve `200` `application/xml` con `<actaAcademica>`.
9. `SMOKE-09`: Verificación de cabecera `X-Content-Type-Options: nosniff` en `/api/v1/health`, SPA `/` y export XML.
10. `SMOKE-10`: Verificación de presupuesto de latencia total `< 30s`.

## Ejecución

Las credenciales se inyectan exclusivamente por variables de entorno (sin secretos en el repositorio):

```bash
export SMOKE_BASE_URL="https://tu-dominio-vps.example"
export SMOKE_AUTH_EMAIL="operador@uneg.local"
export SMOKE_AUTH_PASSWORD="<clave-del-entorno>"
# Solo en entornos recién sembrados sin sincronización previa:
# export SMOKE_AUTO_SYNC_FOR_EXPORT=1

php tests/Smoke/run_smoke.php
```
