# AGENTS.md

## Responsabilidades y aprobación Git (D-034)

- **Devin implementa:** trabaja en la rama/worktree indicados por Codex, actualiza
  documentación, ejecuta gates y entrega informe y cambios **sin commit**. Puede
  crear una rama local sólo si el prompt indica nombre y base. No hace push, no
  crea ni actualiza PRs, no mergea ni despliega.
- **Codex coordina y revisa:** define el bloque y su base, comprueba diff, archivos,
  pruebas y evidencia; devuelve correcciones a Devin cuando corresponda. Antes de
  commit/push/publicación presenta una propuesta concreta y pide autorización al
  usuario para ese bloque. Preparar una rama local no autoriza publicarla.
- Con aprobación, Codex ejecuta sólo las acciones Git/GitHub incluidas, comprueba
  HEAD remoto y CI exacto y prepara el siguiente prompt de Devin. No pide de nuevo
  permiso para la misma acción ya autorizada; si cambia el alcance, lo explicita.
- Merge, deploy, cambios de protección y operaciones productivas requieren
  autorización expresa independiente. No tocar `master` ni asumir que la rama
  candidata es la versión desplegada. No reescribir historial o hacer force-push
  sin autorización expresa.

Procedimiento y entregables: `docs/CONTRATO-BLOQUES.md`, sección «Flujo Git».
Una consulta/revisión sin cambios versionables no necesita commit ni PR.

## Contrato permanente de sesiones (D-034)

Aplica a todos los bloques y sesiones de Pallet Control, incluidos Devin y otros
agentes. Antes de planificar o cambiar archivos, leer ROUTER y usar
`.agents/skills/pallet-bloques/SKILL.md`.

Al abrir una sesión o recibir aviso de instrucciones actualizadas, releer AGENTS,
ROUTER y la skill desde los archivos pertinentes; no sustituirlos por un resumen
heredado. Confirmar qué rama/worktree contiene la revisión leída.

Desde la raíz:

```sh
node tools/contexto-proyecto.mjs
node tools/contexto-proyecto.mjs --ids DO-CI,QA-GATE
```

El primer comando muestra identidad Git, estado y router; el segundo añade sólo
las normas elegidas. Seleccionar todas las rutas pertinentes, D/H afectadas y
dominio/producto cuando aplique. No cargar las cinco biblias completas por rutina.

- Respetar alcance autorizado, cambios ajenos y límites de acceso. Una skill no
  concede permisos para operaciones remotas, merge, migración ni deploy.
- Implementado, verificado, aprobado y desplegado son estados distintos; declarar
  evidencia con fecha, origen, alcance y SHA. Un resumen heredado no acredita runtime.
- Actualizar PLAN al cambiar estado/prioridad, EJECUCION al cerrar trabajo
  significativo y AUDITORIA/DECISIONES si cambian H/D. Justificar no aplicables.
  Registrar el cierre en `docs/bloques/` según `docs/CONTRATO-BLOQUES.md`.
- Usar horas reales ISO 8601 con offset y `America/Argentina/Buenos_Aires`.
  No inventar horas históricas ni cerrar H por extrapolación de ensayos.
- Cierre: `node --test tools/tests/coherencia.test.mjs` y
  `node tools/verificar-coherencia.mjs --base <SHA-base-del-bloque>` más gates del router.
  Los checks mecánicos complementan la revisión semántica.
- No versionar secretos, exports en claro, claves, dumps, fotos ni runs de backup.
  Los scripts reutilizables sí se versionan.

Las reglas persisten cuando la rama contiene estos archivos y el agente los carga;
no equivalen a protección de rama ni a configuración de la cuenta de Devin.

## Repo structure

Three-component monorepo:

- `pallet-backend/` — Laravel 12 REST API (PHP 8.4)
- `pallet-frontend/` — React 19 + Vite 7 PWA (builds into `pallet-backend/public/app/`)
- `whatsapp-bot/` — legacy/inactive WhatsApp bot; excluded from active gates and deploys

## Mandatory context routing

Before planning or changing code, read `ROUTER.md` and follow every route that applies.
Technical theory comes only from the canonical `BE-*`, `FE-*`, `DO-*`, `SEC-*` and
`QA-*` sections in the five biblias. `BIBLIAS-GOBERNANZA.md` defines ownership and
precedence; `DOMINIO.md` defines business invariants and `PRODUCTO.md` product intent.
Operational documents may apply that knowledge to Pallet Control, but must not invent or
duplicate it. If the router identifies a theoretical gap, stop and follow its `GAP-XXX`
protocol before implementing the affected behavior.

Backend `package.json` is Laravel's Vite integration (axios + concurrently), **not** the frontend.

## Critical commands

All run inside each subdirectory — there is no root `package.json`.

| Component | Command | Notes |
|---|---|---|
| Backend | `composer dev` | Starts 4 processes concurrently: artisan serve, queue:listen, pail logs, Vite |
| Backend | `composer test` | Runs `config:clear` then `php artisan test` (uses SQLite `:memory:`) |
| Backend | `php artisan test --filter TestName` | Single test |
| Frontend | `npm run dev` | Vite dev server, proxies `/api` and `/storage` to `localhost:8000` |
| Frontend | `npm run build` | Outputs to `../pallet-backend/public/app/` |
| Frontend | `npm run lint` | ESLint |
| Telegram | Laravel webhook | Active bot implementation lives in the backend |

Laravel backend scripts (`composer.json` scripts section) are the source of truth for commands.

## API quirks

- All routes under `/api/v1`, most require `auth:sanctum` (Bearer token in `localStorage`)
- Bot upload uses `X-Bot-Secret` header instead of Bearer
- `/api/v1/admin/*` requires `AdminMiddleware` (role `admin` or `superadmin`)
- First registered user is auto-`superadmin` and skips email verification
- VITE_API_BASE_URL env var overrides default `/api/v1` base (cross-domain setups)
- Frontend API calls go through `src/api/client.js` (apiGet/apiPost/apiPatch/apiDelete)

## Tech stack specifics

- **CSS**: Tailwind CSS 4 + PostCSS — no `tailwind.config.js`
- **Canvas annotations**: Konva / react-konva (lazy-loaded in `features/base-gallery/`)
- **Server state**: TanStack React Query 5
- **Routing**: React Router 7
- **Images**: All uploads auto-converted to WebP (intervention/image GD driver), max 4000×4000
- **OCR**: Azure Computer Vision / Tesseract / PaddleOCR, set via `OCR_PROVIDER` env
- **DB**: SQLite (dev, default), PostgreSQL (prod/OnRender)
- **Storage**: local `public` disk (dev), Cloudflare R2 (prod)
- **Queue**: database driver (async OCR jobs)

## Conventions

- Code comments & variable names: **Spanish** (existing codebase style)
- Commit messages: **English**, imperative mood
- Never add promotional signatures, co-authorship or equivalent attributions to Devin
  or other agents in commits, PRs or other deliverables (including automatic
  Co-authored-by / Signed-off-by trailers). Review full messages before publication.
  Preserve the repository's legitimate Git
  identity and history; do not rewrite history or impersonate another author.
- Never commit unrelated `*.md` files. Modernization work must update the tracking
  documents required by `ROUTER.md` when their state changes.
- Every significant action logs via `App\Helpers\ActivityLogger::log(...)`
- No frontend typecheck command exists. Backend CI also runs Larastan/PHPStan;
  commands and required gates are defined by component manifests and CI.

## Testing

- PHPUnit, tests in `tests/Unit/` and `tests/Feature/`
- Runs with SQLite `:memory:`, `QUEUE_CONNECTION=sync`, `CACHE_STORE=array`
- Frontend: `npm test` runs Vitest; CI also runs lint, build, verify-sw and npm audit.

## Deployment

- Multi-stage Docker: Node 22 builds frontend → PHP 8.4-alpine runs backend
- Render injects `PORT`. The candidate removed RESET_ON_STARTUP (D-011); the old
  deployed code may still honor it. See PLAN and the production runbook for the
  distinction between candidate and deployed SHA. Entrypoint runs `migrate --force`.
- `node_modules` never reaches final image

## Existing instruction files

- `BIBLIAS-GOBERNANZA.md` — ownership, precedence, template and GAP lifecycle
- `ROUTER.md` — mandatory entry point and context selector
- `BACKEND-BIBLIA.md`, `FRONTEND-BIBLIA.md`, `DEVOPS-BIBLIA.md`,
  `SECURITY-BIBLIA.md`, `QUALITY-BIBLIA.md` — sole technical sources
- `DOMINIO.md`, `PRODUCTO.md` — business language and product intent
- `PLAN.md`, `AUDITORIA.md`, `DECISIONES.md`, `EJECUCION.md` — operational state
- `AUDITORIA-BIBLIAS.md` — trace of the foundational documentation restructuring


## Nombres de ramas — preferencia vigente del usuario 2026-12-11

- Usar nombres descriptivos del trabajo con prefijos como `fix/`, `security/`,
  `docs/`, `refactor/`, `release/` o `test/`.
- No usar nombres, marcas ni atribuciones de asistentes, agentes o modelos en
  ramas nuevas o renombradas. Esta preferencia reemplaza el prefijo anterior.
- Conservar commits, autores y evidencia histórica. Un renombrado de ramas no
  autoriza reescribir historial ni sustituir cambios de otros worktrees.
- Antes de renombrar una rama con PR abierto o protección, revisar el impacto y
  obtener autorización sobre cierres/reemplazos de PR y cambios de protección.
