# Cuando vuelva el acceso al VPS

Checklist corta para retomar deploy sin rehacer investigación.

## Bloqueo actual

- GitHub Actions falla al conectar por SSH (`Permission denied` / timeout / host key).
- Código ya está (o quedará) en `main` de `petflowpe/backend` y `petflowpe/frontend`.
- No hace falta re-commitear para “probar VPS”: basta recuperar SSH y re-lanzar el workflow.

## 1. Recuperar SSH (en el VPS o panel Hostinger)

Ver también `.github/SOLUCION_SSH_ERROR.md`.

```bash
# En el VPS, como el usuario de deploy:
ssh-keygen -t ed25519 -C "github-actions-deploy" -f ~/.ssh/github_actions_deploy -N ""
cat ~/.ssh/github_actions_deploy.pub >> ~/.ssh/authorized_keys
chmod 700 ~/.ssh && chmod 600 ~/.ssh/authorized_keys
cat ~/.ssh/github_actions_deploy   # pegar entero en secret SSH_PRIVATE_KEY
```

Secrets en **ambos** repos (`backend` y `frontend` si aplica):

| Secret | Uso |
|--------|-----|
| `SSH_HOST` | IP o host del VPS |
| `SSH_USER` | Usuario SSH |
| `SSH_PRIVATE_KEY` | Clave privada completa, sin passphrase |
| `DEPLOY_PATH` | Ruta app backend en el servidor |
| `FRONTEND_DEPLOY_PATH` | Ruta del build SPA (si el workflow la usa) |

Probar desde tu PC:

```bash
ssh -i ruta/a/clave -o BatchMode=yes -o ConnectTimeout=15 USUARIO@HOST "echo ok && hostname"
```

## 2. Re-lanzar deploy (sin nuevo código)

En GitHub → **backend** → Actions → **Deploy VPS Hostinger (PRO)** → **Run workflow** (`main`).

El job de frontend suele dispararse después del backend (o vía `repository_dispatch` desde el repo frontend).

## 3. Post-deploy obligatorio en el VPS

```bash
cd "$DEPLOY_PATH"   # mismo path que el secret

# .env debe existir YA en el servidor (rsync no lo sube)
test -f .env || echo "FALTA .env"

php artisan migrate --force
php artisan config:clear && php artisan route:clear && php artisan view:clear
php artisan config:cache && php artisan route:cache
php artisan pe:health || true
```

Migración pendiente conocida del MVP portal/auditoría:

- `2026_12_08_210000_add_company_id_to_audit_logs_table`

## 4. Validar en producción (orden)

1. `GET /api/...` o health → API arriba.
2. Login admin SPA.
3. Portal público: listar servicios + crear reserva invitado + tracking por código.
4. Citas staff: crear / reprogramar / estados.
5. Cobertura vehículo + rutas del día (smoke).
6. SUNAT beta: una boleta de prueba si el `.env`/config empresa está listo.

## 5. Si el deploy vuelve a fallar

1. Logs del step SSH en Actions (host unreachable vs publickey).
2. En VPS: `authorized_keys`, permisos `~/.ssh`, firewall/panel Hostinger.
3. Confirmar que `DEPLOY_PATH` tiene `.env` con `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL` público correcto (webhooks MP/Niubiz).
4. No usar `ALLOW_INSECURE_ENV=true` salvo emergencia temporal.

## No hacer hasta tener SSH

- No repetir pushes solo para “forzar” deploy (llenan Actions en rojo).
- No borrar `vendor` / `.env` en el VPS a mano sin backup.
- No correr `users:ensure-admin` desde CI con passwords fijas; bootstrap admin solo por SSH interactivo.
