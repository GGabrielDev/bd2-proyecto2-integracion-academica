# 09 — Flujo Explícito de Protección de Ramas, Creación y Despliegue (Guía Agéntica)

Este documento define las reglas obligatorias de ciclo de vida Git, protección de ramas y despliegue para **humanos y agentes de código** en `bd2-proyecto2-integracion-academica`. Está redactado de forma imperativa y verificable para consumo agéntico directo.

---

## 1. Reglas Invariantes de Protección de Ramas

1. **`main` es rama protegida y siempre desplegable:**
   - **PROHIBIDO** realizar `git commit` directo sobre `main` en flujo ordinario de desarrollo.
   - **PROHIBIDO** ejecutar `git push --force`, `git push --force-with-lease` o eliminar `main`.
   - **PROHIBIDO** ejecutar `git push origin main` sin haber pasado por **Pull Request (PR)** revisado y con verificaciones en verde.
2. **Aislamiento obligatorio por ticket:**
   - Cada rama implementa **exactamente un ticket** (o una historia acotada), asignado previamente en GitHub (`gh issue edit <n> --add-assignee @me`).
   - Ningún agente debe trabajar dos carriles paralelos incompatibles en una misma rama.
3. **Resguardo de secretos y datos locales:**
   - **PROHIBIDO** incluir `.env` reales, llaves privadas, tokens o archivos generados en `storage/archives/*` o `vendor/`/`node_modules/` dentro de un commit.

---

## 2. Taxonomía y Convención de Nombres de Ramas

Toda rama nueva debe seguir exactamente el patrón:

```text
<tipo>/gh-<numero>-<slug-kebab-case>
```
*(Para tareas administrativas previas o transversales sin número de issue único, usar `<tipo>/<slug-kebab-case>`, ej. `chore/wayfinder-y-flujo-ramas`.)*

| Prefijo | Uso Permitido | ¿Se fusiona a `main`? |
| :--- | :--- | :---: |
| `feat/` | Nueva funcionalidad, módulo, esquema, adaptador, endpoint o vista | Sí (vía PR) |
| `fix/` | Corrección de bug, vulnerabilidad de seguridad o fallo de contrato | Sí (vía PR) |
| `test/` | Incorporación o ampliación de pruebas TDD / fixtures sin cambio productivo | Sí (vía PR) |
| `refactor/` | Reestructuración interna manteniendo contratos e invariantes existentes | Sí (vía PR) |
| `docs/` | Actualizaciones de `README.md`, `docs/`, `GLOSSARY.md` o `docs/adr/` | Sí (vía PR) |
| `chore/` | Tooling, Docker, CI/CD, configuración de skills o higiene del repositorio | Sí (vía PR) |
| `research/` | Rama efímera de investigación (`/wayfinder` `research`) con hallazgos en markdown | **NO (nunca se fusiona; sin PR)** |

### Reglas sintácticas de nombre
- Solo minúsculas `[a-z0-9-/]`, sin espacios, tildes, `ñ` ni guiones bajos.
- Longitud recomendada ≤ `55` caracteres.
- Ejemplos válidos: `feat/gh-2-schemas-y-fixtures`, `feat/gh-8-adaptadores-uneg`, `fix/gh-14-xxe-depth-limit`, `research/vps-tls-caddy`.

---

## 3. Protocolo Agéntico para Crear y Trabajar una Rama Nueva

Todo agente debe ejecutar esta secuencia exacta antes de modificar archivos:

```mermaid
flowchart LR
    A["1. Consultar frontera (gh sub_issues)"] --> B["2. Reclamar ticket (--add-assignee @me)"]
    B --> C["3. Verificar main limpio y actualizado"]
    C --> D["4. Crear rama (<tipo>/gh-<n>-<slug>)"]
    D --> E["5. Verificar propiedad de archivos del carril"]
    E --> F["6. Ciclo TDD + Commits convencionales"]
    F --> G["7. Rebase contra origin/main + Gates locales"]
    G --> H["8. Push rama + Abrir PR (Closes #<n>)"]
```

### Pasos obligatorios
1. **Verificar frontera y bloqueos:** confirmar con `gh` que el ticket esté abierto, sin asignado y con `blocked_by == 0` (ver [docs/08-plan-paralelo-y-wayfinder.md](08-plan-paralelo-y-wayfinder.md)).
2. **Reclamar antes de editar:** ejecutar `gh issue edit <n> --add-assignee @me` antes de crear la rama para evitar trabajo duplicado entre sesiones paralelas.
3. **Partir desde `main` actualizado:**
   ```bash
   git fetch origin
   git checkout main
   git pull --ff-only origin main
   git checkout -b <tipo>/gh-<n>-<slug>
   ```
   - *Excepción por dependencia abierta:* si el ticket depende explícitamente de otra rama aún en PR abierto y necesitas validar integración previa, documenta la rama base en el PR y ejecuta `git rebase origin/main` apenas se fusione el bloqueador.
4. **Respetar la frontera de archivos del carril:** antes de escribir código, comprobar que los archivos a modificar pertenecen al alcance exclusivo del ticket. Si es imprescindible tocar un archivo compartido (`AGENTS.md`, `backend/composer.json`, `database/migrations/`, `schemas/`), detenerse o aislar ese cambio en un PR previo pequeño para no generar conflictos en otras ramas paralelas.
5. **Commits atómicos con Conventional Commits:**
   - Formato: `<tipo>(<ambito>): <resumen imperativo en español o inglés>` (ej. `feat(adapters): implementar ExtLmsJsonAdapter con Art. 27`).
   - Prohibido mezclar cambios de tickets distintos en el mismo commit.
6. **Sincronización previa al PR:**
   - Actualizar la rama propia mediante `git fetch origin` y `git rebase origin/main` (resuelve conflictos localmente antes del PR; prohibido hacer rebase de `main` o ramas compartidas de terceros sin acuerdo explícito).
   - Volver a correr las pruebas aplicables **después** del último rebase o edición.

---

## 4. Gates de Calidad y Criterios de Merge (PR hacia `main`)

Un Pull Request hacia `main` debe enlazar el ticket (`Closes #<n>`), reportar exclusivamente comandos/pruebas ejecutados después de la última edición y superar los checks según el área modificada:

| Área Modificada | Verificación Obligatoria Antes del PR | Condición de Aprobación |
| :--- | :--- | :--- |
| **Schemas / PHP (`Domain`, `Adapters`, `Xml`, `Security`)** | Nivel 1 PHPUnit (`<5s`) | 100% de pruebas unitarias verdes + cobertura ≥ `85%` en núcleo |
| **SQL (`database/`) / PDO / `ArchiveStorage` / API Slim** | Nivel 2 Integración MySQL 8.4 real (`deploy/docker-compose.test.yml`) | 100% pruebas integración verdes + aserciones `EXPLAIN` válidas |
| **Frontend (`frontend/`)** | `tsc --noEmit` y `vite build` | 0 errores de tipos/build + `0` ocurrencias de `dangerouslySetInnerHTML` |
| **Infraestructura (`deploy/`, `tests/Smoke/`, `tests/Acceptance/`)** | `docker compose up` + Nivel 3 Smoke (`<30s`) + Nivel 4 Playwright | 100% escenarios críticos en verde sin fugas de secretos |
| **Solo documentación (`docs/`, `README.md`, `GLOSSARY.md`)** | Revisión de enlaces, consistencia con `AGENTS.md` e invariantes | Sin contradicciones con Secciones 1–2 de `AGENTS.md` |

---

## 5. Política de Protección de Ramas en GitHub (Configuración Objetivo)

Para garantizar en el servidor remoto (`GGabrielDev/bd2-proyecto2-integracion-academica`) el cumplimiento técnico de la Sección 1, el administrador del repositorio debe mantener activa la protección sobre `main` con los siguientes parámetros:

- **Require a pull request before merging:** `true` (`required_approving_review_count: 1`, `dismiss_stale_reviews: true`).
- **Require conversation resolution before merging:** `true`.
- **Require linear history:** `true` (vía *Squash and merge* o *Rebase and merge*).
- **Allow force pushes:** `false`.
- **Allow deletions:** `false`.
- **Require status checks to pass before merging:** `true` (`strict: true`, exigiendo la rama actualizada respecto a `main` cuando exista workflow CI de GitHub Actions con checks `phpunit-unit`, `phpunit-integration-mysql`, `frontend-build`).
- **Enforce admins (`enforce_admins`):** recomendado `true` una vez configurado el pipeline CI.

### Plantilla de verificación / aplicación vía `gh api` (solo administrador)
```bash
# Consultar estado actual de protección en main
gh api repos/GGabrielDev/bd2-proyecto2-integracion-academica/branches/main/protection

# Aplicar protección base sobre main (añadir status checks de CI al crear .github/workflows/)
gh api --method PUT repos/GGabrielDev/bd2-proyecto2-integracion-academica/branches/main/protection \
  -F required_pull_request_reviews[required_approving_review_count]=1 \
  -F required_pull_request_reviews[dismiss_stale_reviews]=true \
  -F enforce_admins=false \
  -F required_linear_history=true \
  -F allow_force_pushes=false \
  -F allow_deletions=false \
  -F required_conversation_resolution=true \
  -f required_status_checks=null
```

---

## 6. Reglas Explícitas para Creación y Despliegue de Ramas Nuevas

El despliegue sigue un **modelo estricto de promoción por niveles** que impide exponer código no verificado o dañar la base de datos del VPS:

| Nivel de Entorno | Ramas Permitidas | Base de Datos y Acervo | Condición de Despliegue |
| :--- | :--- | :--- | :--- |
| **1. Local / Efímero de Pruebas** | Cualquier rama (`feat/*`, `fix/*`, `test/*`, `chore/*`) | Contenedor efímero local (`deploy/docker-compose.test.yml`) con datos semilla/fixtures | Libre para desarrollo y ciclo TDD del integrante o agente |
| **2. Preview / Staging (opcional en VPS)** | Ramas con PR abierto y checks Nivel 1 + Nivel 2 verdes | Instancia/BD aislada de *staging* (nunca BD ni `/mnt/acervo-archivos` de producción) | Prohibido desplegar ramas con migraciones DDL destructivas sobre BD compartida; destruir preview al cerrar PR |
| **3. Producción VPS (Caddy TLS)** | **Exclusivamente `main`** (o tag anotado `vX.Y.Z` creado sobre `main`) | MySQL 8.4 productivo (`mysql_data`) + `/mnt/acervo-archivos` (o driver `.env`) | PR aprobado y fusionado + respaldo previo MySQL (`mysqldump --single-transaction`) + Smoke Tests Nivel 3 (`<30s`) verdes post-deploy |

### Reglas de Rollback y Cierre de Rama
1. **Rollback en Producción:** si los Smoke Tests post-deploy fallan o surge una regresión en `main`, **prohibido** usar `git push --force`. Se crea un PR inmediato con `git revert <commit_sha>` o se re-despliega el último tag estable verificado sobre `main`.
2. **Limpieza post-merge:** tras fusionar el PR en GitHub, borrar la rama remota en GitHub (`gh pr merge --delete-branch`) y eliminar la rama local (`git branch -d <rama>`) para evitar trabajo accidental sobre ramas obsoletas.

---

## 7. Quick-Check Obligatorio para Agentes (Resumen Ejecutivo)

Antes de ejecutar comandos Git o despliegues, el agente valida los 7 puntos:
1. ¿Estoy en una rama distinta de `main` y nombrada `<tipo>/gh-<n>-<slug>`?
2. ¿El ticket está reclamado (`assignee`) y desbloqueado en la frontera GitHub?
3. ¿Mis ediciones respetan los directorios exclusivos del ticket?
4. ¿Pasaron los tests aplicables (Nivel 1 / Nivel 2 / `tsc`+`vite build`) tras mi **última** edición?
5. ¿El diff está libre de secretos `.env`, rutas rígidas del SO y código fuera de alcance?
6. ¿El commit usa Conventional Commits y **no** hace push directo ni force-push a `main`?
7. ¿Si voy a desplegar a producción VPS, el artefacto proviene únicamente de `main` tras merge aprobado y respaldo de MySQL?
