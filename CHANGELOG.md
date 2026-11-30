# Changelog

All notable changes to this project are documented in this file.
The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).
No versions have been tagged yet, so the entries below are grouped by date from the Git history.

## [Unreleased]

### Added
- Migrations for the `pointage` and `invontaie` tables. Both skip creation if the table already exists, so they are safe on existing databases.
- `APP_API_KEY` in `.env.example`.
- Project documentation: README, ARCHITECTURE, API reference, CONTRIBUTING, SECURITY, and this changelog.
- GitHub Actions workflow that runs the test suite, plus a pull request template.

### Fixed
- `POST /api/invontaies/{id}` did not update anything: the route parameter (`{id}`) did not match the type-hinted model, so an empty model was "updated" and `200` was returned. It now loads the record and returns `404` when it does not exist.

### Removed
- Zipped copies of the controllers and models, and a phpMyAdmin SQL dump, from version control. The schema is now fully described by migrations.

## 2026-11-29
### Changed
- Controllers use single joined queries for list endpoints, and response handling was tidied up.
### Added
- `GzipResponse` middleware for large JSON responses.
- Performance indexes migration for `invontaie` and `gestqr`.

## 2026-11-28
### Changed
- Updated `.gitignore` and the API routes.

## 2026-11-26
### Added
- `prd_qte` (quantity) column on products, with CSV import support.
### Fixed
- Logout no longer deletes the user.
- Missing `Carbon` import, `GestQr` class name, API-key middleware, validation, and dynamic filtering.
### Changed
- Readability refactor of the `Invontaie` model.

## 2025-11-16 to 2025-12-11
### Added
- Initial version of the API: products, users, locations, counting sessions, QR assignments, inventory counts, and CSV product import.
