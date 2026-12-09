# Nivel 4 — Suite de Aceptación y E2E (Playwright + API)

Suite de **10 escenarios críticos E2E** (`6V / 3I / 1L`) sobre el stack Docker Compose completo (`Caddy` + `React/TS` + `PHP 8.4 Slim 4` + `MySQL 8.4 LTS` + `ArchiveStorageInterface`).

## Requisitos Previos

1. Levantar el stack completo (`deploy/docker-compose.yml`) con `frontend/dist` compilado.
2. Instalar dependencias de Playwright en este directorio:
   ```bash
   cd tests/Acceptance
   npm ci
   npx playwright install chromium
   ```
3. Exportar las credenciales del entorno de pruebas sin versionar secretos en Git:
   ```bash
   export E2E_BASE_URL="http://localhost"
   export E2E_CONSULTA_EMAIL="consulta@uneg.local"
   export E2E_CONSULTA_PASSWORD="<clave-del-entorno>"
   export E2E_OPERADOR_EMAIL="operador@uneg.local"
   export E2E_OPERADOR_PASSWORD="<clave-del-entorno>"
   export E2E_ADMIN_EMAIL="admin@uneg.local"
   export E2E_ADMIN_PASSWORD="<clave-del-entorno>"
   ```

## Ejecución

```bash
cd tests/Acceptance
npm run typecheck
npm test
```

En entorno HTTPS de staging/VPS con certificado autofirmado temporal:

```bash
E2E_IGNORE_HTTPS_ERRORS=true E2E_BASE_URL="https://tu-dominio-vps.example" npm test
```
