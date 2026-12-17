# Deployment

Production-deployment notes for LeaveFlow. Companion to `docs/ROADMAP.md` (which tracks features) and `CLAUDE.md` (local dev). This doc covers the ops-side concerns that don't fit either: container images, scheduled jobs, env vars, observability.

## Docker images and Compose files

The `Dockerfile` has three targets on top of a shared `base` stage (FrankenPHP 1.x, PHP 8.4, all PHP extensions):

| Target | Code | Dependencies | `APP_ENV` | Used by |
|---|---|---|---|---|
| `dev` | mounted from the host | installed into the mounted `vendor/` | set by `compose.yaml` | `compose.yaml` + `compose.override.yaml` |
| `stage` | baked into the image | with dev packages | `dev` (profiler, debug toolbar) | staging hosts |
| `prod` | baked into the image | `--no-dev`, authoritative class map | `prod` | `compose.prod.yaml` |

`stage` and `prod` are built the same way:

1. `composer.json`, `composer.lock` and `symfony.lock` are copied first and the packages installed without scripts. A code change therefore reuses the vendor layer.
2. The rest of the source is copied (`.dockerignore` keeps tests, tooling, docs, `.env.dev`, `.env.test` and local env files out).
3. The autoloader is dumped, `composer dump-env` compiles the committed `.env` into `.env.local.php`, then `assets:install`, `importmap:install`, `tailwind:build --minify`, `asset-map:compile` and `cache:warmup` run. The compiled assets end up in `public/assets` inside the image; no asset step is needed on the host.

Composer downloads and the Tailwind binary are kept in BuildKit cache mounts, so they speed up the next build without ending up in the image. The build needs network access (Composer, the importmap packages and the Tailwind binary are downloaded).

```bash
docker build --target prod -t leaveflow:prod .
docker build --target stage -t leaveflow:stage .
```

The build steps boot the kernel with a throwaway `APP_SECRET` that exists only inside that build step. The real secret always comes from the container environment.

### APP_SECRET start check

In every environment the kernel refuses to boot when `APP_SECRET` is missing or empty and names the variable in the error. The container entrypoint boots the kernel once before FrankenPHP starts, so an `app` container without a secret stops right away instead of answering every request with an error. The workers fail the same way when they start. `dev` and `test` bring their own secret in `.env.dev` / `.env.test`, so they pass. The `stage` image runs with `APP_ENV=dev` but does not contain `.env.dev`, so it needs `APP_SECRET` from its environment like `prod`.

**Upgrading an existing installation:** the committed `.env` leaves `APP_SECRET` empty. An installation that never set it (and so ran with an empty secret) stops booting after this change, web and workers alike. Set a unique value before updating; changing it signs every user out and invalidates outstanding password-reset and remember-me links.

Generate a value with:

```bash
php -r 'echo bin2hex(random_bytes(32)), PHP_EOL;'
```

### Production stack (`compose.prod.yaml`)

`compose.prod.yaml` is a standalone file; do not combine it with `compose.yaml`. It runs four services from one `prod` image plus MariaDB:

| Service | Command | Purpose |
|---|---|---|
| `app` | FrankenPHP | Web server, plain HTTP on port 80 inside the container |
| `worker-async` | `messenger:consume async` | Outgoing mail and notifications |
| `scheduler-notifications` | `messenger:consume scheduler_notifications` | Expiry, escalation and illness notifications |
| `scheduler-maintenance` | `messenger:consume scheduler_maintenance` | Year transition and exit deactivation |
| `database` | MariaDB 11.4 | Not published on the host |

The workers run with `--time-limit=3600 --memory-limit=128M`; Compose restarts them when they exit (`restart: unless-stopped`).

**Hardening:** the application containers run with `cap_drop: [ALL]` and `security_opt: [no-new-privileges:true]`. Only `app` gets `NET_BIND_SERVICE` back, to bind port 80. The processes run as root inside the container, but root without capabilities can only write files that root owns. The image therefore keeps `var/`, `public/uploads` and the Caddy state directories root-owned. Run one-off commands with the default user, not `--user app`, or they cannot write `var/`:

```bash
docker compose -f compose.prod.yaml exec app php bin/console doctrine:migrations:status
```

**Ports and reverse proxy:** `app` is published on `127.0.0.1:8080` only (change with `LEAVEFLOW_HTTP_PORT`). A reverse proxy on the host terminates TLS and forwards to that port. The proxy has to pass the original `Host` header and set `X-Forwarded-For`, `X-Forwarded-Proto` and `X-Forwarded-Port`. The stack sets `SYMFONY_TRUSTED_PROXIES=REMOTE_ADDR`, which trusts whoever opens the connection. Besides the proxy that includes every local process on the host and every container on the Compose network, and each of them can forge the client address and the scheme (and so get around the per-address login throttling). That is acceptable on a host that runs only this stack; otherwise set `LEAVEFLOW_TRUSTED_PROXIES` in the shell to the address the proxy connects from and `SYMFONY_TRUSTED_HEADERS=x-forwarded-for,x-forwarded-proto,x-forwarded-port`, so Symfony sees the real client address and `https`. `X-Forwarded-Host` is not trusted.

**Image name:** `LEAVEFLOW_IMAGE` (default `leaveflow:prod`) names the image that `build` creates and that all four application services run. Only `app` has a `build` section; the workers use the image it builds, so run `build` before `up`.

**Volumes:**

| Volume | Mounted at | Holds |
|---|---|---|
| `uploads` | `app:/app/public/uploads` | Company logos |
| `app_share` | `app:/app/var/share` | Application cache pools, including the login-throttling counters |
| `scheduler_notifications_share`, `scheduler_maintenance_share` | the matching scheduler service, `/app/var/share` | The schedule's last-run state, see below |
| `database_data` | `database` | MariaDB data |
| `caddy_data`, `caddy_config` | `app` | Caddy state |

Everything else in the container is replaced on each deploy, including `var/cache` and the PHP sessions (PHP's file session handler stores them in the container's `/tmp`): **every deploy signs all users out** and drops half-finished two-factor and password-reset steps.

**Configuration:** two env files next to `compose.prod.yaml`. Git and the image build ignore both (`.env.*.local`).

`.env.prod.local` (app and workers):

```dotenv
APP_SECRET=<output of the command above>
DEFAULT_URI=https://leave.example.com
DATABASE_URL=mysql://leaveflow:<db-password>@database:3306/leaveflow?serverVersion=11.4.2-MariaDB&charset=utf8mb4
MAILER_DSN=smtp://user:pass@smtp.example.com:587
APP_LDAP_ENCRYPTION_KEY=<base64 key, see .env>
```

`.env.database.local` (MariaDB only, so the application containers never see the root password):

```dotenv
MARIADB_DATABASE=leaveflow
MARIADB_USER=leaveflow
MARIADB_PASSWORD=<db-password>
MARIADB_ROOT_PASSWORD=<root-password>
```

Compose expands `$` in env files: write a literal dollar sign as `$$`.

**First start and deploys:**

```bash
docker compose -f compose.prod.yaml build
docker compose -f compose.prod.yaml up -d
docker compose -f compose.prod.yaml exec app php bin/console doctrine:migrations:migrate --no-interaction
```

For a new version, run the same three commands. `up -d` recreates every application container from the new image, so the workers pick up the new code without a separate restart.

**Scheduler state in containers:** each scheduler service keeps its last-run state in `cache.app`, which is `var/share/pools/app` in its own volume (see the table above). The state therefore survives a deploy, and a job that fell due while the containers were being replaced runs when the new container starts (see *How missed and duplicate runs are handled*). The state is lost only if you remove that volume (`docker compose down -v`) or run `cache:pool:clear cache.app` there. Run exactly one replica of each scheduler service: the default `flock` lock only covers processes inside one container and the volumes are not shared. Scaling them out needs a shared `LOCK_DSN` and a shared `cache.app`.

### Stage image

The `stage` image is for a staging host. It runs the Symfony profiler with debug on, as root and without the hardening of `compose.prod.yaml`, and the profiler pages show environment values such as `APP_SECRET` and `DATABASE_URL`. **Never expose it to the internet.** Bind it to a loopback address, put it behind an authenticating proxy or reach it through a VPN, and give it its own secrets and database. One way to run it (the env file needs `APP_SECRET`, `DATABASE_URL` and `MAILER_DSN`, like `.env.prod.local`):

```bash
docker run -d --name leaveflow-stage --restart unless-stopped \
  --cap-drop ALL --cap-add NET_BIND_SERVICE --security-opt no-new-privileges:true \
  --env-file .env.stage.local -e SERVER_NAME=:80 \
  -p 127.0.0.1:8081:80 leaveflow:stage
```

### FrankenPHP worker mode

Not active. `frankenphp/Caddyfile` uses `php_server` in classic mode, so every request boots a fresh kernel, and FrankenPHP worker settings (such as `FRANKENPHP_CONFIG` worker entries or a maximum request count) have no effect. Worker mode keeps the kernel in memory between requests and is switched on only after the stateful services implement `ResetInterface`.

### Development stack

`compose.yaml` + `compose.override.yaml` build the `dev` target and mount the source. All published ports (app `8080`/`8443`, MariaDB `3308`, Mailpit `1027`/`8027`, OpenLDAP `1389`) are bound to `127.0.0.1`, so the dev stack is not reachable from the network.

## Scheduled jobs (systemd / cron)

LeaveFlow uses [Symfony Scheduler](https://symfony.com/doc/current/scheduler.html) for time-driven background work. Five jobs ship today:

| Name | Cadence | Purpose |
|---|---|---|
| `year-transition` | `0 1 1 1 *` (Jan 1, 01:00) | Rolls last year's remaining Regular balance into Carryover entries |
| `entitlement-expiry-check` | `0 3 * * *` (daily 03:00) | Notifies employees about Carryover entries expiring within 30 days |
| `approval-escalation-check` | `0 * * * *` (hourly) | Notifies admins about Pending requests past their company's escalation threshold |
| `illness-alert-check` | `0 6 * * *` (daily 06:00) | Alerts the department lead (admins as fallback) when an employee's continuous illness reaches six weeks (42 calendar days, §3 EntgFG) |
| `exit-deactivation-check` | `0 7 * * *` (daily 07:00) | Deactivates the user accounts of employees whose exit date has been reached |

Each job has a row in `scheduled_job_configs` (DB-backed toggle + last-run state). Admins control the on/off state via:
- `/admin/scheduled-jobs` (UI)
- `bin/console app:scheduled-job:toggle list|on|off <name>` (CLI bridge)

### Two messenger transports

The schedules are split across two messenger transports so a stuck notification queue can't delay the year-end work:

- `scheduler_notifications` — drives the daily expiry sweep, the hourly escalation sweep and the daily illness alert. High-frequency, user-facing.
- `scheduler_maintenance` — drives the annual year-transition and the daily exit deactivation. Low-frequency, mutates entitlement and account state.

In production you run **two separate workers**, one per transport. Both must be alive for the schedule to fire. With `compose.prod.yaml` these are the `scheduler-notifications` and `scheduler-maintenance` services; the systemd and cron options below are for installations without containers.

### How missed and duplicate runs are handled

Both schedules are *stateful* and *locked*:

- **State:** each schedule stores its last run in the application cache (`cache.app`). A worker that starts after a due time, for example after a restart or a short outage, runs the missed job once (only the last missed run per job, not one per missed tick). With the default filesystem cache the state lives in `var/share/pools/app/` on that host. `cache:clear` leaves it alone; deleting `var/share` or running `cache:pool:clear cache.app` resets it, and then a job that fell due while the workers were stopped is not caught up. For the year transition (Jan 1, 01:00) run `app:entitlement:year-transition --year=N` manually if the state was lost or an outage covers that window.
- **Lock:** only one worker per schedule generates messages at a time, so two workers (or an old and a new one during a restart) never run the same job twice. The lock store is set with `LOCK_DSN`. The default `flock` works when all workers run on the same host and see the same lock directory (see the `PrivateTmp` note below).
- **Several hosts or containers:** state and lock must both be shared. A shared `LOCK_DSN` alone is not enough: each host would keep its own last-run state in its own `cache.app`, and a worker with an older state would run a job again that another host already ran. Point `framework.cache.app` at a shared adapter (for example `cache.adapter.redis` with a Redis DSN) and `LOCK_DSN` at the same Redis (`LOCK_DSN=redis://redis-host`). A shared Redis also keeps the state when `var/share` is lost.
- **Killed workers:** a `flock` lock is released by the kernel when the process dies. A lock in a store with an expiry, such as Redis, stays until its time-to-live runs out when a worker is killed (SIGKILL, out-of-memory kill). The job that falls due next can then start up to the lock's time-to-live late (5 minutes by default), but it does not run twice. Prefer `flock` on one host.

### Option A — systemd service (recommended)

Run each worker as a long-running systemd service. `messenger:consume` keeps running and fires every job on time; `--time-limit=3600` and `--memory-limit=128M` make it exit after an hour or when it grows too large, and `Restart=always` starts a fresh process right away. Thanks to the stored state, a job that fell due during such a restart still runs.

```ini
# /etc/systemd/system/leaveflow-scheduler-notifications.service
[Unit]
Description=LeaveFlow scheduler worker (notifications)
After=mariadb.service

[Service]
Type=simple
WorkingDirectory=/var/www/leaveflow
ExecStart=/usr/bin/php bin/console messenger:consume scheduler_notifications --time-limit=3600 --memory-limit=128M
User=www-data
Group=www-data
Restart=always
RestartSec=5
Environment=LOCK_DSN=flock:///var/www/leaveflow/var/lock

# Hardening
ProtectSystem=strict
ProtectHome=true
PrivateTmp=true
NoNewPrivileges=true
ReadWritePaths=/var/www/leaveflow/var

[Install]
WantedBy=multi-user.target
```

Same unit for `scheduler_maintenance`. Activate:

```bash
sudo systemctl daemon-reload
sudo systemctl enable --now leaveflow-scheduler-notifications.service
sudo systemctl enable --now leaveflow-scheduler-maintenance.service
```

`PrivateTmp=true` gives each service its own `/tmp`, where the default `flock` store keeps its lock files. The example units therefore set `LOCK_DSN=flock:///var/www/leaveflow/var/lock`, a directory below the app that every worker process shares (it is created on first use and must be writable by `www-data`). Put the same value into `.env.local` so a worker started by hand sees the same lock as the service.

Examples live at `docs/examples/systemd/`.

**Inspect:**
```bash
systemctl status leaveflow-scheduler-*      # running workers
journalctl -u leaveflow-scheduler-notifications.service --since '1 hour ago'
```

### Deploying a new version

The workers are long-running processes: after a deploy they keep the old code and the old compiled container until they exit. `cache:clear` also removes the container files the old process still loads on demand. After the migrations and `cache:clear`, restart both services:

```bash
sudo systemctl restart leaveflow-scheduler-notifications.service leaveflow-scheduler-maintenance.service
```

`systemctl restart` is the reliable way: `messenger:stop-workers` keeps its signal in `cache.app`, which `cache:clear` has just emptied.

### Upgrading from the timer units

Earlier versions of the examples used `Type=oneshot` services started every minute by `.timer` units. To switch an existing installation:

```bash
sudo systemctl disable --now leaveflow-scheduler-notifications.timer leaveflow-scheduler-maintenance.timer
sudo rm /etc/systemd/system/leaveflow-scheduler-*.timer
sudo cp docs/examples/systemd/*.service /etc/systemd/system/
sudo systemctl daemon-reload
sudo systemctl enable --now leaveflow-scheduler-notifications.service leaveflow-scheduler-maintenance.service
```

Check the paths and the user in the copied units first. Installations that start workers from cron can keep doing so (Option B).

### Option B — crontab (fallback)

If you cannot run services, start a worker every minute from cron. The lock makes overlapping workers safe, and the stored state catches up a job that fell due between two workers.

```cron
# m h dom mon dow command
* * * * * cd /var/www/leaveflow && php bin/console messenger:consume scheduler_notifications --time-limit=60 --memory-limit=128M --quiet
* * * * * cd /var/www/leaveflow && php bin/console messenger:consume scheduler_maintenance --time-limit=60 --memory-limit=128M --quiet
```

A working example lives at `docs/examples/crontab.example`.

**Caveats:**
- `cron` runs commands as the user that owns the crontab. Make sure that user can read your `.env` and write logs.
- Stderr from `messenger:consume` goes nowhere by default. Pipe to syslog or a logfile (`>> /var/log/leaveflow/messenger.log 2>&1`) if you want forensics.

### Verifying the setup

1. Make sure both workers can connect to the database:
   ```bash
   sudo -u www-data php bin/console doctrine:migrations:status
   ```
2. Trigger a manual run for the year-transition (without waiting until January):
   ```bash
   sudo -u www-data php bin/console app:entitlement:year-transition --year=2025 --dry-run
   ```
3. Open `/admin/scheduled-jobs` after a worker has tick'd through at least one cycle. The "Last run" column should populate.

### Monitoring

For now the `/admin/scheduled-jobs` page is the source of truth — it surfaces last-run timestamp, status (Success/Failure/Skipped) and the last error message per job. Admins should bookmark it.

**Future** (not shipped): expose a `/health/scheduled-jobs` JSON endpoint for external uptime monitoring. Open issue if you need it.

**Failure alerting** (not shipped): "send admin email when job fails N runs in a row." Open a separate issue with concrete rules — what counts as "in a row" depends on cadence.

## Environment variables

See `.env` for the defaults and the comments next to them. The non-obvious ones:

- `MESSENGER_TRANSPORT_DSN` — points async messenger work (mail dispatch, etc.) at the right transport. Use `doctrine://default` for SMB-scale deployments; switch to AMQP if you have a real broker.
- `MAILER_DSN` — production should use a real SMTP relay. Local dev is wired to Mailpit on `localhost:1025` via `compose.yaml`.
- `APP_SECRET` — must be unique per deployment. Symfony uses it for CSRF tokens and signing. The committed `.env` leaves it empty; LeaveFlow refuses to start without it (see *APP_SECRET start check*).
- `LOCK_DSN` — lock store for the scheduler workers (login throttling does not use it). `flock` (default) while exactly one worker process per schedule runs, also in a container of its own as in `compose.prod.yaml`; `redis://host` when more than one worker can consume the same schedule (several hosts, or replicas of a scheduler service), together with a shared `cache.app` (see *How missed and duplicate runs are handled*).
- `SYMFONY_TRUSTED_PROXIES`, `SYMFONY_TRUSTED_HEADERS` — set these when a reverse proxy sits in front of the application; `compose.prod.yaml` sets both (see *Production stack*). Without them the application sees the proxy as the client: every visitor shares one address for login throttling, requests count as plain HTTP, and absolute URLs (sign-in redirects, links in e-mails sent from a request) use `http://`.

## Database

Single MariaDB instance. v1 is single-tenant, so one schema per company. Migrations are tracked in `migrations/` and applied via `php bin/console doctrine:migrations:migrate`.

**Backup:** outside this doc's scope — your hosting setup decides. The application doesn't ship a backup scheduler; treat the DB like any other Symfony app.

## Logs

Symfony writes to `var/log/<env>.log`. The scheduler workers also log per-job run summaries (created/skipped counts) at INFO level so a single `grep` shows the year-end report.

Recommend log rotation via `logrotate.d`:

```
/var/www/leaveflow/var/log/*.log {
    daily
    rotate 14
    compress
    delaycompress
    missingok
    notifempty
    copytruncate
}
```
