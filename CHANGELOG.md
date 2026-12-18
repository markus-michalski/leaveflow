# Changelog

All notable changes to LeaveFlow will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added
- Nothing yet

### Changed
- Nothing yet

### Deprecated
- Nothing yet

### Removed
- Nothing yet

### Fixed
- Nothing yet

### Security
- Nothing yet

## [2.0.1] - 2026-12-18

### Fixed
- `DELETE /api/v1/employees/{id}` answers `422` for an `exitDate` that is empty, a list or not a valid `YYYY-MM-DD` date, and for an exit date (default: today) before the join date. Before, a wrongly formatted or empty value deactivated the employee as of today, a list returned `400`, and an exit before the join date returned `500`.

## [2.0.0] - 2026-12-18

### Added
- `compose.prod.yaml` for production: hardened app container (`cap_drop: ALL` with only `NET_BIND_SERVICE`, `no-new-privileges`, port bound to `127.0.0.1`, trusted reverse proxy settings), worker services for the async transport and both schedules with volumes that keep the schedule state across deploys, and MariaDB. The Dockerfile has a `stage` target next to `prod`; both bake the compiled assets and the Composer dependencies into the image, and the vendor layer survives code changes. `symfonycasts/tailwind-bundle` is now a regular dependency because the `prod` image needs it to build the stylesheet. `docs/DEPLOYMENT.md` describes the stack, the stage image and the reverse proxy requirements (#239)

### Changed
- **Upgrade note:** LeaveFlow refuses to start (web and workers) when `APP_SECRET` is empty or missing, in every environment. The committed `.env` leaves it empty, so an installation that never set it must set a unique value before updating (`php -r 'echo bin2hex(random_bytes(32)), PHP_EOL;'`); changing it signs all users out. In the container images the entrypoint checks this at start, so the container stops right away (#239)
- Controllers no longer touch the Doctrine `EntityManager`: all writes of the admin, profile, notification, two-factor and setup screens now go through Application services that own the `flush()`. Deptrac forbids `EntityManagerInterface` in the presentation layer, covers every library used in `src/` and fails on uncovered dependencies (`make deptrac` and CI run with `--fail-on-uncovered`). Behaviour of the screens is unchanged (#238)
- The current time is read through `ClockInterface`, so tests can pin it with `MockClock`. `BlackoutPeriod` takes the time as a parameter. PHPStan reports the usual ways of reading the current time in `src/` (`new \DateTimeImmutable()` without a date, `createFromFormat()` without `!` or `|`, `time()`, `date()` without a timestamp and similar). Dates from the employee API and the CSV import are parsed to midnight instead of the time of day of the request (#240)
- All published ports of the development stack, including OpenLDAP, are bound to `127.0.0.1`; the Docker build context no longer contains `tests/`, `.env.dev` and `.env.test` (#239)
- All Symfony components on the 8.2 release line (8.2.2); scheb/2fa 8.10.0, Guzzle 8.8.1 and further dependency updates (doctrine/migrations 3.10, monolog 3.14, league/oauth2-client 2.10, firebase/php-jwt 7.3). Dependabot keeps Symfony on the pinned line (#232)
- CI rolls back and re-applies the latest migration; it also runs `composer audit` and smoke tests (container, Twig, translations, Doctrine mapping); PHPStan now checks level 9. New `make audit` and `make smoke` targets, both part of `make ci` (#233)
- Faster lists and calendars with many leave requests: two composite indexes on `leave_requests` (status with end and start date; employee with status and start date, migration). The approval list loads employee and absence type in the same query, so it needs the same number of queries for any number of requests; the team calendar feed does the same; the escalation job loads employee, company and absence type with the requests and compares the bare `requested_at` column (#241)
- Smaller controllers: the large admin, approval, calendar, 2FA, leave-request and Slack controllers are split by task (exports, exit, corrections, cancellations, account actions and more get their own controller); URLs and route names stay the same. Shared helpers replace copies: one company lookup for the admin screens, one CSV builder for both exports, the carryover expiry floor (31 March) and the calendar-day count in one place each, role and workflow transition names as constants (#243)
- Entitlement CSV export: name and employee-number cells that a spreadsheet would read as a formula get a leading `'`, like the employee export already did (#243)
- Slack buttons and the `/urlaub` dialog: the messages are now translated; replies only the acting person sees follow their LeaveFlow language, the updated channel message and the stored rejection reason stay in the default language (#243)
- More tests for the login paths (password reset, Google, Microsoft Entra, LDAP against the OpenLDAP service of the dev stack and CI), the company holiday and holiday override screens, the employee API and the approval decisions; the PHPUnit run shows no notices any more. The app service of the dev stack gets the OpenLDAP admin bind (`LDAP_ADMIN_DN`, `LDAP_ADMIN_PASSWORD`, `LDAP_BASE_DN`) for these tests (#242)
- Scheduler workers: both schedules keep their last run in the cache and hold a lock (new dependency `symfony/lock`, new env variable `LOCK_DSN`, default `flock`; login throttling does not use it). A job that fell due while no worker ran (restart, short outage) runs when the next worker starts, and two workers no longer run the same job twice. Workers on several hosts need a shared lock store and a shared `cache.app`. The deployment guide now recommends long-running systemd workers (with a restart after every deploy and an upgrade path from the timer units) instead of a worker started every minute (#236)

### Removed
- Example systemd `.timer` units for the scheduler workers; the example `.service` units now run permanently (#236)

### Fixed
- Google and Microsoft login show a clear error message when the provider returns no account ID (#233)
- `app:entitlement:year-transition` rejects a `--year` that is not a four-digit year instead of running for year 0 (#233)
- Approving the same leave request twice at the same time (for example in the web UI and via Slack) no longer books the hours twice. Approve, reject, both cancellation decisions and the employee's own withdrawal or cancellation request run in one locked transaction; a decision that lost the race gets a clear message, and so does an admin who edits an entitlement or changes an absence type at the same moment. Deleting an entitlement is refused when hours were booked on it a moment earlier. Leave requests and entitlements carry a version column (migration) (#234)
- Approving a request that the remaining entitlement no longer covers shows an error message in the web UI and in Slack instead of a server error, and no "approved" notification goes out. Confirming a cancellation whose hours cannot be booked back shows a message as well. Slack and Teams decision posts and notification e-mails are sent only after the decision has been committed, so a decision that is rolled back never announces itself (#235)
- The approval escalation job saves the in-app notifications and the "escalated" mark of a request together and sends the e-mails only after that has succeeded. If saving fails, nothing is saved or sent for that request and the next hourly run retries, so admins no longer get the same escalation again and again. A job that fails after a failed save is still recorded on the scheduled jobs page (#237)
- Slack `/urlaub` dialog: a start date in the past, inside a blackout period or in a year without an entitlement now shows an error on the start date instead of failing with a server error (#243)
- Long-running workers (FrankenPHP worker mode): after the setup wizard has created the company, requests are no longer sent back to `/setup` until the worker restarts (#244)
- No more deprecation notices from our own configuration and code in `lint:container` and `doctrine:schema:validate`: Doctrine mapping aliases and the controller resolver option removed, the approval workflow is injected via `#[Target]`, leave days are ordered with `SortDirection`, the Doctrine schema editor API is switched on, the logout routes come from `security.route_loader`, and the deprecated profiler option `collect_serializer_data` is gone. The remaining notice comes from nelmio/api-doc-bundle (#244)
- Company profile: changing the company name is saved instead of failing with a server error. The setup wizard shows an error for a company name over 200 characters instead of failing the same way (#249)

## [1.1.1] - 2026-12-17

### Fixed
- LDAP login now rejects an empty password

## [1.1.0] - 2026-12-11

### Added
- `robots.txt` that keeps crawlers away from the login page and the API (the API docs stay crawlable)

### Changed
- API requests without valid authentication now return 401 with a `WWW-Authenticate` header, and requests lacking permission return 403 (both previously 500) (#212)
- Composer resolves dependencies for PHP 8.4.1 (`config.platform.php`) (#226)
- Unexpected API errors now return a generic message

### Fixed
- `DELETE /api/v1/employees/{id}` now saves the exit date and deactivates the user account (#211)
- Server errors on API requests are written to the application log

### Security
- Requests with a malformed `_locale` query parameter are rejected with 400 (#171)

## [1.0.3] - 2026-05-26

### Changed
- add PolyForm NC license headers to all PHP files (#112)

### Fixed
- handle turbo:frame-missing for session expiry (#111) (#111)

## [1.0.2] - 2026-05-26

### Fixed
- move CSS to <link> tags to fix preload warnings (#109) (#110)

## [1.0.1] - 2026-05-25

### Changed
- support running make inside the container (#107)

## [1.0.0] - 2026-05-24

### Changed
- ignore /logs/ directory (#106)
- ignore Symfony and Doctrine major version bumps in Dependabot (#104)
- bump the actions-all group with 3 updates (#100)
- bump twig/twig from 3.24.0 to 3.26.0 (#102)
- add CHANGELOG.md covering v0.1.0–v0.18.0 (#103)
- add PolyForm NC license, CLA, and community files (#99)
- add phases 15-17 and mark phase 14 as complete

## [0.18.0] - 2026-05-23

### Added
- Machine-to-machine REST API with Bearer token authentication (#98)
- Dedicated exit dialog with branding for employee offboarding (#97)
- Probation end date field and BUrlG §4 leave cap for probationary employees (#83)
- Employee active/inactive status filter in employee overview (#88)
- Employee CSV export with filter modal (#89)
- Flatpickr date picker for all date input fields (#87)
- Holiday highlights in team calendar

### Fixed
- Calendar CSV and iCal export edge cases; holiday fixture alignment
- Validate that Freistellung AbsenceType exists before saving company settings (#84)
- Include unexpired prior-year carryovers in exit balance calculation (#85)
- Render `probationEndsAt` field above action buttons in employee form
- Reduce help/description text size across all templates for visual consistency
- Inject Flatpickr via form theme to avoid duplicate date widget rendering
- Add `bin/.phpunit.result.cache` to `.gitignore`
---

## [0.17.1] - 2026-05-22

### Added
- User-selectable UI language (German / English) in profile settings (#93)
---

## [0.17.0] - 2026-05-22

### Added
- Daily scheduler automatically deactivates user accounts on exit date (#81, #82)
- DSGVO anonymization engine for former employees with configurable retention period
- Pro-rata entitlement calculation and employee exit workflow (Phase 13)

### Fixed
- Wrap anonymization lock call in transaction to prevent partial state
- Center anonymization confirmation dialog
---

## [0.16.0] - 2026-05-21

### Added
- Slack integration for leave request workflow notifications (#79)
- Microsoft Teams incoming webhook notifications (#77)
---

## [0.15.1] - 2026-05-21

### Security
- Encrypt LDAP bind password at rest using `sodium_crypto_secretbox` (#65, #66)
- Validate LDAP user filter on save (wildcards, injection chars, parentheses) (#65, #66)
- Throw `AuthenticationException` on decrypt failure — no silent anonymous bind (#70, #71)
- Validate-before-mutate in `setLdap()` controller, skip validation on disable (#70, #71)
---

## [0.15.0] - 2026-05-18

### Added
- Personal dashboards for employees and managers with leave balance summary (Phase 12, #68)
---

## [0.14.0] - 2026-05-17

### Added
- LDAP / Active Directory login with group-to-role mapping (Phase 11.3, #67)
- Microsoft Entra ID OAuth2 / Azure AD login (Phase 11.2, #62)
- Google OAuth2 / Google Workspace login (Phase 11.1, #61)
- Auth adapter foundation with `AuthSource` and `UserProvisioningService` (Phase 11.0, #60)

### Fixed
- Wrap each statistics dashboard section in its own card (#59)
- Remove explanatory subtext from statistics all-clear banner (#58)
- Use separate save and toggle forms for Google/Entra OAuth settings in admin
---

## [0.13.0] - 2026-05-13

### Added
- Editable company profile at `/admin/company/settings`: name, address, tax ID,
  commercial register, accent color, retention period, escalation days (Phase 10.6)
- Company logo upload (PNG/JPG/SVG, 1 MB max) with PDF letterhead rendering
- First-run setup wizard at `/setup` for initial admin and company bootstrapping
- Pre-flight system check in setup wizard (PHP version, extensions, DB, write permissions)

### Fixed
- Docker image gains `gd`, `mbstring`, `fileinfo` extensions for QR code and logo pipeline
- dompdf chroot whitelists `public/` so logo renders in PDF export
---

## [0.12.0] - 2026-05-13

### Added
- TOTP-based 2FA via `scheb/2fa-bundle` 8.5, compatible with Google Authenticator,
  Authy, 1Password, Microsoft Authenticator (Phase 10.5, #55)
- Backup codes: 10 one-time codes per user, 8-char alphabet, SHA-256 hashed in DB,
  plaintext shown once with copy + TXT download
- Admin lockout recovery via `/admin/users/{id}/2fa-reset` with CSRF confirmation
- Company-wide 2FA enforcement with configurable grace deadline and site-wide banner
---

## [0.11.0] - 2026-05-11

### Added
- Admin statistics dashboard with KPIs (utilization, illness rate, pending,
  avg remaining), Chart.js monthly and per-department bar charts, and k=3
  anonymity for team aggregates (Phase 10, #53)
- PDF export of statistics dashboard as printable A4 letterhead via dompdf
- CSV export of entitlements (semicolon-delimited, UTF-8 BOM, year filter)
- iCal subscription feeds for personal (`/ical/personal/{token}.ics`) and
  team (`/ical/team/{token}.ics`) calendars via `eluceo/ical`

### Fixed
- Fix DQL property name in `findIllnessRequestsForEmployee` (latent Phase 9 bug
  that would raise `QueryException` on the illness-alert cron job)
- Upgrade PHPUnit 12.5.21 → 12.5.22 (CVE-2026-41570 argument injection patch)
---

## [0.10.0] - 2026-05-10

### Added
- Admin leave type reclassification with audit trail and notification (#27)
- Manual entitlement overrides with full audit trail (#45, #46)
- 6-week illness alert sweep for §3 EntgFG threshold (#41, #42)
- Employee CSV import with dry-run preview (#40)
- Location-scoped `HolidayOverride` for municipality-level public holidays (#47, #48)
- Manual per-day WorkSchedule distribution UI in admin (#43, #44)
- Database-backed scheduler with admin UI, toggles, and run-state tracking (#35)
- Year-transition entitlement carry-over runs annually via scheduler (#35)
- Cron and systemd setup documentation for scheduled jobs (#35, #39)
- Manager approval history and per-employee request drilldown (#17, #18, #33)
- Edit granted hours and delete unused entitlements in admin (#32)
- Carryover source-year hint in entitlement view (#25, #34)
- Admin user list: status filter, search, and pagination (#3, #4, #30)
- Global app header on every authenticated page (#14, #29)
- Per-row delete and bulk clear-read for notifications (#26)
---

## [0.9.0] - 2026-05-03

### Added
- Full notification system: in-app notifications for all leave request state changes,
  manager assignment events, and admin broadcasts (Phase 8)
---

## [0.8.0] - 2026-05-01

### Added
- Team calendar with month/week view, colleague absence overlay, and capacity
  indicator per day (Phase 7)
---

## [0.7.0] - 2026-04-22

### Added
- Approval workflow: managers approve/reject requests with comment; automated
  state machine (Pending → Approved/Rejected/Cancelled); audit log (Phase 6)
---

## [0.6.0] - 2026-04-22

### Added
- Leave request creation with Turbo-Frame live preview showing per-day breakdown
  (weekends, public holidays, work schedule, employee active window) (Phase 5)
- Per-year balance check at request creation time
- Admin read-only leave request overview with filters
- Employee self-service cancellation for own Pending/Recorded requests
---

## [0.5.1] - 2026-04-20

### Added
- Dashboard header with admin and user dropdown menus (#11)
---

## [0.5.0] - 2026-04-20

### Added
- Absence types management (paid leave, sick leave, Freistellung, custom types)
- Annual entitlement management with pro-rata calculation and carryover
  configuration per absence type (Phase 4)
---

## [0.4.1] - 2026-04-19

### Fixed
- Test naming conventions, fixture honesty, and assertion alignment for Phase 3
  test suite
---

## [0.4.0] - 2026-04-19

### Added
- Holiday engine with German state-specific public holidays via
  `azuyalabs/yasumi` (Phase 3)
- Holiday admin CRUD with year-based filtering
- Holiday import from Yasumi presets
- WorkSchedule integration for accurate working-day counts
---

## [0.3.0] - 2026-04-18

### Added
- Employee profile management (personal data, contract details, work schedule)
- Location entity for region-specific holiday rule scoping
- WorkSchedule entity (Mon–Sun hours per day, weekly total) with admin CRUD
- Employee–Location and Employee–WorkSchedule assignment (Phase 2)
---

## [0.2.0] - 2026-04-17

### Added
- Single-tenant `Company` model with Symfony Security form login (Phase 1)
- Password reset flow via `symfonycasts/reset-password-bundle`
- Admin user CRUD with invitation flow (admins never see plaintext passwords)
- Role hierarchy: `ADMIN > MANAGER > EMPLOYEE`
- `UserChecker` for deactivated account blocking
- Bilingual UI (DE/EN) via Symfony Translation
- Fixtures: 1 Company, admin/manager/employee test accounts
- PHPStan Level 8 clean, Deptrac 0 violations baseline established
---

## [0.1.0] - 2026-04-17

### Added
- FrankenPHP-based Docker environment with MariaDB 11.4 and Mailpit (Phase 0)
- PHP 8.3/8.4 matrix CI pipeline on GitHub Actions
- Quality gate suite: PHPUnit, PHPStan Level 8, Deptrac, PHP CS-Fixer
- Makefile with targets: `make test`, `make stan`, `make cs`, `make cs-fix`,
  `make deptrac`, `make ci`
- Base Symfony 7.4 skeleton with Twig, Tailwind CSS, and Stimulus/Turbo
---

[Unreleased]: https://github.com/markus-michalski/leaveflow/compare/v2.0.1...HEAD
[0.18.0]: https://github.com/markus-michalski/leaveflow/compare/v0.17.1...v0.18.0
[0.17.1]: https://github.com/markus-michalski/leaveflow/compare/v0.17.0...v0.17.1
[0.17.0]: https://github.com/markus-michalski/leaveflow/compare/v0.16.0...v0.17.0
[0.16.0]: https://github.com/markus-michalski/leaveflow/compare/v0.15.1...v0.16.0
[0.15.1]: https://github.com/markus-michalski/leaveflow/compare/v0.15.0...v0.15.1
[0.15.0]: https://github.com/markus-michalski/leaveflow/compare/v0.14.0...v0.15.0
[0.14.0]: https://github.com/markus-michalski/leaveflow/compare/v0.13.0...v0.14.0
[0.13.0]: https://github.com/markus-michalski/leaveflow/compare/v0.12.0...v0.13.0
[0.12.0]: https://github.com/markus-michalski/leaveflow/compare/v0.11.0...v0.12.0
[0.11.0]: https://github.com/markus-michalski/leaveflow/compare/v0.10.0...v0.11.0
[0.10.0]: https://github.com/markus-michalski/leaveflow/compare/v0.9.0...v0.10.0
[0.9.0]: https://github.com/markus-michalski/leaveflow/compare/v0.8.0...v0.9.0
[0.8.0]: https://github.com/markus-michalski/leaveflow/compare/v0.7.0...v0.8.0
[0.7.0]: https://github.com/markus-michalski/leaveflow/compare/v0.6.0...v0.7.0
[0.6.0]: https://github.com/markus-michalski/leaveflow/compare/v0.5.1...v0.6.0
[0.5.1]: https://github.com/markus-michalski/leaveflow/compare/v0.5.0...v0.5.1
[0.5.0]: https://github.com/markus-michalski/leaveflow/compare/v0.4.1...v0.5.0
[0.4.1]: https://github.com/markus-michalski/leaveflow/compare/v0.4.0...v0.4.1
[0.4.0]: https://github.com/markus-michalski/leaveflow/compare/v0.3.0...v0.4.0
[0.3.0]: https://github.com/markus-michalski/leaveflow/compare/v0.2.0...v0.3.0
[0.2.0]: https://github.com/markus-michalski/leaveflow/compare/v0.1.0...v0.2.0
[0.1.0]: https://github.com/markus-michalski/leaveflow/releases/tag/v0.1.0
[1.0.0]: https://github.com/markus-michalski/leaveflow/releases/tag/v1.0.0
[1.0.1]: https://github.com/markus-michalski/leaveflow/releases/tag/v1.0.1
[1.0.2]: https://github.com/markus-michalski/leaveflow/releases/tag/v1.0.2
[1.0.3]: https://github.com/markus-michalski/leaveflow/releases/tag/v1.0.3
[1.1.0]: https://github.com/markus-michalski/leaveflow/releases/tag/v1.1.0
[1.1.1]: https://github.com/markus-michalski/leaveflow/releases/tag/v1.1.1
[2.0.0]: https://github.com/markus-michalski/leaveflow/releases/tag/v2.0.0
[2.0.1]: https://github.com/markus-michalski/leaveflow/releases/tag/v2.0.1
