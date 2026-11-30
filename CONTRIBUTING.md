# Contributing

Thanks for your interest in improving the Inventaire API.

## Setup

1. Fork the repository and clone your fork.
2. Install dependencies and configure the environment:

   ```bash
   composer install
   cp .env.example .env
   php artisan key:generate
   ```

3. In `.env`, set a local MySQL database and an `APP_API_KEY`. **Never point a development `.env` at a production database.**
4. Create the schema with `php artisan migrate`, then start the server with `php artisan serve`.

## Branches and commits

- Branch from `main` with a descriptive prefix: `feat/…`, `fix/…`, `docs/…`, `chore/…`, `refactor/…`, `test/…`.
- Write commit messages in the [Conventional Commits](https://www.conventionalcommits.org/) format, for example `fix: return 404 when updating a missing inventory row`.
- Keep each commit focused on one change, and don't mix refactoring with behaviour changes.

## Coding conventions

- Follow the Laravel coding style and run `vendor/bin/pint` on the files you change. Avoid reformatting unrelated files in the same PR.
- Keep the existing table and column naming scheme (`prd_`, `lemp_`, `pntg_`, `usr_`, `gqr_`, `inv_`). The mobile client depends on it.
- Treat response shapes and field types as a public contract. If you change them, say so in the PR and update [docs/API.md](docs/API.md).
- Never change a migration that has already run. Add a new migration instead.
- Validate every input with `$request->validate()` or a `Validator`.

## Tests

Run the suite before you open a PR:

```bash
php artisan test
```

Coverage is minimal today. New endpoints and bug fixes should come with feature tests that send the `X-API-KEY` header. The most valuable tests to add are:

- `CheckApiKey`: missing key, wrong key, and valid key.
- `ProductsImport`: leading zeros, quantity normalization, and each row status.
- `GestQrController@store`: numbering and the `409` duplicate response.
- `InvontaieController@store`: upsert behaviour.

## Pull requests

1. Make sure `php artisan test` passes.
2. Update the documentation (README, docs/API.md, CHANGELOG `[Unreleased]`) if behaviour changes.
3. Fill in the pull request template: what changed, why, and how it was tested.

## Reporting bugs

Open an issue with the steps to reproduce, the request you sent (**without** your API key), the expected response and the actual response. For security issues, follow [SECURITY.md](SECURITY.md) instead.
