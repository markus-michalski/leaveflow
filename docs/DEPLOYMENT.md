# Deployment

Production-deployment notes for LeaveFlow. Companion to `docs/ROADMAP.md` (which tracks features) and `CLAUDE.md` (local dev). This doc covers the ops-side concerns that don't fit either: scheduled jobs, env vars, observability.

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

In production you run **two separate workers**, one per transport. Both must be alive for the schedule to fire.

### How missed and duplicate runs are handled

Both schedules are *stateful* and *locked*:

- **State:** each schedule stores its last run in the application cache (`cache.app`). A worker that starts after a due time, for example after a restart or a short outage, runs the missed job once (only the last missed run per job, not one per missed tick). With the default filesystem cache the state lives in `var/cache/` on that host, so `cache:clear` during a deploy resets it: a job that fell due while the workers were stopped for the deploy is not caught up. For the year transition (Jan 1, 01:00) run `app:entitlement:year-transition --year=N` manually if a deploy or a longer outage covers that window.
- **Lock:** only one worker per schedule generates messages at a time, so two workers (or an old and a new one during a restart) never run the same job twice. The lock store is set with `LOCK_DSN`. The default `flock` works when all workers run on the same host and see the same lock directory (see the `PrivateTmp` note below).
- **Several hosts or containers:** state and lock must both be shared. A shared `LOCK_DSN` alone is not enough: each host would keep its own last-run state in its own `cache.app`, and a worker with an older state would run a job again that another host already ran. Point `framework.cache.app` at a shared adapter (for example `cache.adapter.redis` with a Redis DSN) and `LOCK_DSN` at the same Redis (`LOCK_DSN=redis://redis-host`). A shared Redis also keeps the state across `cache:clear`.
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
- `APP_SECRET` — must be unique per deployment. Symfony uses it for CSRF tokens and signing.
- `LOCK_DSN` — lock store for the scheduler workers (login throttling does not use it). `flock` (default) for workers on one host; `redis://host` when workers run on several hosts or in separate containers, together with a shared `cache.app` (see *How missed and duplicate runs are handled*).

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
