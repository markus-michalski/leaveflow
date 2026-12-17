# Deployment

Production-deployment notes for LeaveFlow. Companion to `docs/ROADMAP.md` (which tracks features) and `CLAUDE.md` (local dev). This doc covers the ops-side concerns that don't fit either: scheduled jobs, env vars, observability.

## Scheduled jobs (systemd / cron)

LeaveFlow uses [Symfony Scheduler](https://symfony.com/doc/current/scheduler.html) for time-driven background work. Three jobs ship today:

| Name | Cadence | Purpose |
|---|---|---|
| `year-transition` | `0 1 1 1 *` (Jan 1, 01:00) | Rolls last year's remaining Regular balance into Carryover entries |
| `entitlement-expiry-check` | `0 3 * * *` (daily 03:00) | Notifies employees about Carryover entries expiring within 30 days |
| `approval-escalation-check` | `0 * * * *` (hourly) | Notifies admins about Pending requests past their company's escalation threshold |

Each job has a row in `scheduled_job_configs` (DB-backed toggle + last-run state). Admins control the on/off state via:
- `/admin/scheduled-jobs` (UI)
- `bin/console app:scheduled-job:toggle list|on|off <name>` (CLI bridge)

### Two messenger transports

The schedules are split across two messenger transports so a stuck notification queue can't delay the year-end work:

- `scheduler_notifications` — drives the daily expiry sweep + hourly escalation sweep. High-frequency, user-facing.
- `scheduler_maintenance` — drives the annual year-transition. Low-frequency, mutates entitlement state.

In production you run **two separate workers**, one per transport. Both must be alive for the schedule to fire.

### How missed and duplicate runs are handled

Both schedules are *stateful* and *locked*:

- **State:** each schedule stores its last run in the application cache (`cache.app`). A worker that starts after a due time, for example after a restart or a short outage, runs the missed job once (only the last missed run per job, not one per missed tick). The cache lives in `var/cache/`, so `cache:clear` during a deploy resets the state: a job that fell due while the workers were stopped for the deploy is not caught up. For the year transition (Jan 1, 01:00) run `app:entitlement:year-transition --year=N` manually if a deploy or a longer outage covers that window.
- **Lock:** only one worker per schedule generates messages at a time, so two workers (or an old and a new one during a restart) never run the same job twice. The lock store is set with `LOCK_DSN`. The default `flock` works when all workers run on the same host and see the same lock directory (see the `PrivateTmp` note below). Workers on several hosts or in separate containers need a store they all reach, for example Redis (`LOCK_DSN=redis://redis-host`).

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

`PrivateTmp=true` gives each service its own `/tmp`, where the default `flock` store keeps its lock files. Point the store at a directory every worker process shares instead, for example `LOCK_DSN=flock:///var/www/leaveflow/var/lock` in `.env.local` (the directory must exist and be writable by `www-data`), so a worker started by hand sees the same lock as the service.

Examples live at `docs/examples/systemd/`.

**Inspect:**
```bash
systemctl status leaveflow-scheduler-*      # running workers
journalctl -u leaveflow-scheduler-notifications.service --since '1 hour ago'
```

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

See `.env.example` for the canonical list. The non-obvious ones:

- `MESSENGER_TRANSPORT_DSN` — points async messenger work (mail dispatch, etc.) at the right transport. Use `doctrine://default` for SMB-scale deployments; switch to AMQP if you have a real broker.
- `MAILER_DSN` — production should use a real SMTP relay. Local dev is wired to Mailpit on `localhost:1025` via `compose.yaml`.
- `APP_SECRET` — must be unique per deployment. Symfony uses it for CSRF tokens and signing.
- `LOCK_DSN` — lock store for the scheduler workers. `flock` (default) for workers on one host; a shared store such as `redis://host` when workers run on several hosts or in separate containers.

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
