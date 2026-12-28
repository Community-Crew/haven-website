# Haven website: API and admin

Laravel API and Filament admin panel. The website and app are in a separate
repository (`haven-frontend`).

## Local development

You need Docker, PHP 8.4 with Composer, and Node for the frontend.

1. Add the local host names to `/etc/hosts`:

       127.0.0.1 havencommunity.test admin.havencommunity.nl.test minio.havencommunity.test

2. Run `composer install`, copy `.env.example` to `.env` and set:

       APP_PORT=8080
       APP_URL=http://localhost:8080
       ADMIN_DOMAIN=admin.havencommunity.nl.test
       ADMIN_APP_URL=http://admin.havencommunity.nl.test:8080
       FRONTEND_URL=https://havencommunity.test:5173
       CORS_ALLOWED_ORIGINS=https://havencommunity.test:5173,https://localhost

       DB_CONNECTION=pgsql
       DB_HOST=pgsql
       DB_PORT=5432
       DB_DATABASE=haven
       DB_USERNAME=haven
       DB_PASSWORD=secret

       HETZNER_S3_ACCESS_KEY_ID=haven-dev
       HETZNER_S3_SECRET_ACCESS_KEY=haven-dev-secret
       HETZNER_S3_BUCKET=haven-dev
       HETZNER_S3_ENDPOINT=http://minio.havencommunity.test:9000

   With rootless Docker, also set `SUPERVISOR_PHP_USER=root` and
   `APP_USER=root`: root in the container is your own user outside it.

3. Start everything and fill the database:

       vendor/bin/sail up -d
       vendor/bin/sail artisan key:generate
       vendor/bin/sail artisan migrate --seed
       vendor/bin/sail artisan shield:generate --all --panel=admin --option=permissions
       vendor/bin/sail artisan db:seed --class=PublicPageDemoSeeder

   Create the image bucket `haven-dev` first, at http://localhost:9001 (log in
   with the access key and secret above).

4. The admin panel logs in through Keycloak only. Set `KEYCLOAK_BASE_URL`,
   `KEYCLOAK_REALM`, `KEYCLOAK_CLIENT_ID` and `KEYCLOAK_CLIENT_SECRET` for a
   test realm, and allow this callback address on its client:
   `http://admin.havencommunity.nl.test:8080/oauth/keycloak/callback`

5. In `haven-frontend`: put `VITE_API_URL=http://localhost:8080/api/v1` in
   `.env.development.local`, then run `npm ci` and `npm run dev`.

| What | Where |
| --- | --- |
| Website | https://havencommunity.test:5173 |
| Admin | http://admin.havencommunity.nl.test:8080 |
| API | http://localhost:8080/api/v1 |
| Outgoing mail (`MAIL_MAILER=smtp`, `MAIL_HOST=mailpit`, `MAIL_PORT=1025`) | http://localhost:8025 |
| Image storage | http://localhost:9001 |

## Tests

Tests use a separate database. Create it once, then run them:

    vendor/bin/sail exec pgsql createdb -U haven testing
    vendor/bin/sail test --parallel
