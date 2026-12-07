# Local build and test guide — backend

## Requirements

PHP >= 8.2 with `pdo_mysql`, `mbstring`, `intl`, `zip`; Composer 2; MySQL 8
for MySQL tests (SQLite in memory is enough for the default suite).

## Install and test

```bash
git clone -b claude/zealous-mendel-y1wava https://github.com/khaledbouhoun/Inventaire-sqlflite-mysql-Backend backend
cd backend
composer install
php artisan test                      # SQLite :memory: (phpunit.xml) — 104 tests
```

Against a local MySQL test database (never the production one):

```bash
mysql -u root -p -e "CREATE DATABASE inv_phpunit"
DB_CONNECTION=mysql DB_DATABASE=inv_phpunit DB_USERNAME=root DB_PASSWORD=... php vendor/bin/phpunit   # 106 tests
```

PowerShell: set `$env:DB_CONNECTION='mysql'` etc. before `php vendor\bin\phpunit`.

## Run a local API for the apps

```bash
cp .env.example .env          # local only, never committed
php artisan key:generate
# edit .env: DB_DATABASE=inv_local, APP_API_KEY=<a local key>, ALLOW_LEGACY_CLIENTS=false
php artisan migrate
php artisan inventory:set-role <admin name> admin
php artisan serve --host 0.0.0.0 --port 8000
```

Point the apps at it with `"API_BASE_URL": "http://<pc-ip>:8000/api"` in the
app's `env.json` (Android) — the Windows app uses the production URL in
`lib/constant/linkapi.dart`.

## Migration rehearsal

See `docs/DATABASE_MIGRATION_GUIDE.md` §3 (`tools/migration-rehearsal/`).
