# Security Policy

## Reporting a vulnerability

**Do not open a public issue for security problems.**

Report them privately through GitHub: go to the repository's **Security** tab and choose **Report a vulnerability**. Include:

- the affected endpoint or component,
- the steps to reproduce,
- the potential impact.

You should get an acknowledgement within a few days. Please give us reasonable time to release a fix before you disclose the issue publicly.

## Supported versions

Only the latest commit on `main` receives security fixes.

## Security model

You need to understand this model before you deploy the API.

| Aspect | Current behaviour |
|---|---|
| Client authentication | One shared secret (`APP_API_KEY`) in the `X-API-KEY` header, compared in constant time. The middleware fails closed when the key is unset. |
| User authentication | `POST /api/user/login` checks a bcrypt password but **issues no token**. Later requests do not prove which user made them. |
| Authorization | None at the user level. Anyone who has the API key can read, change and delete all data, list all users, register users, and change any user's password. |
| Transport | Not enforced by the application. **Use HTTPS.** |
| Rate limiting | 60 requests per minute per IP on every API route. |
| CORS | Every origin is allowed on `api/*`. |

### Deployment checklist

- [ ] `APP_ENV=production` and `APP_DEBUG=false`, so stack traces are never shown.
- [ ] `APP_API_KEY` is long and random (at least 32 bytes) and is **not committed** to the repository.
- [ ] HTTPS only.
- [ ] The MySQL user has only the privileges the app needs, and the database cannot be reached from the internet.
- [ ] `.env` is outside the web root (the document root is `public/`).
- [ ] Dependencies are kept up to date (`composer audit`).

### Recommended hardening

- Issue per-user Sanctum tokens at login and protect routes with `auth:sanctum`.
- Restrict `register`, `update` and destructive endpoints to administrators.
- Limit CORS `allowed_origins` if any browser client uses the API.
- Upgrade dependencies with known advisories, and move to a supported Laravel version.
