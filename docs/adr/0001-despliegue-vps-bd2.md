# Decisión de despliegue VPS y dominio configurable

Issue #6 cierra el despliegue inicial del integrador BD2 con Compose en el VPS, el Caddy central como terminador TLS y `local_mount` como almacenamiento de archivos. Para este entorno se usará `bd2.gaboggamer.online`, pero `gaboggamer.online` es únicamente un dominio disponible que facilita la configuración existente: no es una dependencia de la aplicación, del modelo UNEG ni de sus contratos. El dominio se configura mediante entorno (`APP_DOMAIN`), de modo que otro VPS pueda utilizar cualquier dominio o subdominio equivalente.

## Decisiones

- El código permanece en `/home/gabogg/Proyects/bd2-proyecto2-integracion-academica`; el Compose y la configuración operativa permanecen en `/home/gabogg/docker/bd2`.
- El Caddy central existente enruta `bd2.gaboggamer.online` a un servicio web interno del stack mediante la red Docker externa `proxy`. No se despliega un segundo Caddy.
- El stack no publica puertos propios al host; MySQL 8.4 queda en la red interna y no expone `3306`.
- El almacenamiento inicial usa `local_mount` en `/mnt/acervo-archivos`, con un volumen persistente separado de MySQL.
- No se habilitan despliegues de previsualización (*staging*) por rama en el VPS (Issue #6 Q3): todo despliegue al VPS sale exclusivamente desde `main` de forma manual, después de revisión y checks aprobados. Las ramas de desarrollo y Pull Requests se validan localmente con `deploy/docker-compose.test.yml`.
- La protección de `main` en GitHub (Issue #6 Q4) exige Pull Request obligatorio (`required_approving_review_count: 1`, `dismiss_stale_reviews: true`), resolución de conversaciones, historial lineal y prohíbe push directo o force-push. Actualmente no existen workflows en `.github/workflows/` (`required_status_checks: null` hasta habilitar los checks objetivo `phpunit-unit`, `phpunit-integration-mysql` y `frontend-build` definidos en `docs/09-flujo-ramas-y-despliegue.md`), y GitHub Actions no transporta secretos ni ejecuta despliegues al VPS.
- Antes de cada actualización se crea y verifica un único respaldo vigente de MySQL y del volumen de archivos, con SHA-256. Si la actualización falla, el respaldo se conserva para rollback; tras una actualización exitosa puede reemplazarse antes del siguiente cambio.
- Las migraciones destructivas, restauraciones, eliminación de volúmenes y cambios DNS requieren confirmación humana explícita.
- El `.env` real vive únicamente en `/home/gabogg/docker/bd2/.env` con permisos restrictivos. El repositorio solo contiene `deploy/.env.example` sin valores funcionales.

## Consecuencias

El despliegue inicial tiene menos automatización y requiere una intervención asistida, pero evita transportar secretos a CI y mantiene una frontera pública única. El dominio puede cambiarse sin alterar código de aplicación. El procedimiento completo, incluidos backup, smoke tests y rollback, está en [`deploy/README.md`](../../deploy/README.md).
