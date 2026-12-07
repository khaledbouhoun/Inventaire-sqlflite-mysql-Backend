# Release checklist (December 2026)

Tick each line; stop at the first unexpected result. Nothing here deploys
automatically.

## A. Before production (Windows PC / test environments)

- [ ] Three clones on `claude/zealous-mendel-y1wava` (backend `13d8dbc`+, app `ac89bfc`+, Windows `37b272c`+, plus the 2026-12-07 documentation commits).
- [ ] Backend: `composer install`, `php artisan test` → all pass.
- [ ] **Migration rehearsal on the real backup**: `tools/migration-rehearsal/rehearse.ps1` → "Existing data identical", `lines_ = distinct_seq`, `counter = max_seq` (`docs/DATABASE_MIGRATION_GUIDE.md` §3).
- [ ] Android: `flutter analyze` (no error), `flutter test` (all pass).
- [ ] Android: `scripts\build_debug.ps1` (or `flutter build apk --debug --dart-define-from-file=env.json`) → `build\app\outputs\flutter-apk\app-debug.apk`.
- [ ] Android: signing check against one 1.0.0 phone (`EMPLOYEE_APP_UPGRADE_GUIDE.md` in the app repository, step 2). Write down: match / no match.
- [ ] Windows: `flutter analyze`, `flutter test`, `flutter build windows --release --dart-define-from-file=config/env.json` → keep the whole `build\windows\x64\runner\Release\` folder.
- [ ] `env.json` / `config\env.json` contain the same key as `APP_API_KEY` on the server, and are **not** committed (`git status` clean of them).
- [ ] Optional: live integration test on an isolated server (app repository, `docs/LOCAL_BUILD_GUIDE.md`, "Live integration test").

## B. Production backend (`docs/DEPLOYMENT_RUNBOOK.md`)

- [ ] Step 0 read-only checks recorded (commit, branch, `migrate:status`, local edits saved).
- [ ] Step 1 backup made, ends with "-- Dump completed", copied off the server.
- [ ] `.env`: `ALLOW_LEGACY_CLIENTS=true`, `SANCTUM_EXPIRATION`, cache driver.
- [ ] `php artisan migrate --force`; counts identical; `COUNT(DISTINCT inv_seq) = COUNT(*)`.
- [ ] `php artisan inventory:set-role <name> admin` for each back-office user.
- [ ] Step 6 checks: `/api/test` 200, no key 401, log clean.

## C. Apps

- [ ] Windows back-office: administrator sign-in, lists, CSV import, a correction, a refused deletion shows the French reason.
- [ ] One pilot phone upgraded with the debug APK, following the upgrade guide (no uninstall while it has unsent data). Login, count, sync, a QR.
- [ ] Remaining phones upgraded one by one; for each, server shows its counts.
- [ ] When no phone runs 1.0.0: `ALLOW_LEGACY_CLIENTS=false`, `php artisan config:cache`.
- [ ] Duplicates report and identity index (`docs/AUTH.md`, steps 8–11).

## D. Never

- Commit SQL dumps, `.env`, `env.json`, keystores or passwords.
- Run `migrate:fresh/reset/rollback`, `db:wipe`, or restore a dump over live data.
- Delete inventory lines with SQL (no tombstone → phones never learn it).
- Uninstall the app on a phone that has unsent counts.
- Create a new signing key for the employee app without a decision (it would
  force every phone to uninstall).
