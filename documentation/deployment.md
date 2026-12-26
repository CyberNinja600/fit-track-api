# Deploying the FitTrack API

One command, `php artisan fittrack:create-superadmin`, creates everything the app needs to be usable:

1. all roles (it also updates role names and descriptions on an existing database),
2. the FitTrack provider (`FTRACK-FTK`),
3. the Super Admin account.

Migrations only create tables. They do not create roles or users.

## Server requirements

- PHP 8.3+ with `pdo_mysql`, `mbstring`, `openssl`, `tokenizer`, `xml`, `ctype`, `json`, `fileinfo`
- Composer 2
- MariaDB 10.4+ or MySQL 8, with an empty database and a user that can create and alter tables
- A web server whose document root is **`public/`**, never the project root (that would expose `.env`)

## First deployment

Run from the API folder.

### 1. Install and configure

```bash
composer install --no-dev --optimize-autoloader
cp .env.example .env
```

Edit `.env` before going further:

```env
APP_NAME=FitTrack
APP_ENV=production
APP_DEBUG=false
APP_URL=https://api.example.com
LOG_LEVEL=warning

DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=fittrack
DB_USERNAME=fittrack
DB_PASSWORD=your-database-password
```

### 2. Generate the keys (once only)

```bash
php artisan key:generate --force
php artisan jwt:secret --force
```

Do not run these on later deployments: a new `JWT_SECRET` signs everyone out.

### 3. Create the tables, roles and Super Admin

```bash
php artisan migrate --force
php artisan fittrack:create-superadmin \
  --name="Your Name" \
  --username="yourusername" \
  --email="you@example.com" \
  --password="a-long-unique-password"
```

**Always pass all four options.** Without them the command uses built-in defaults, including the
password `password`. A password typed on the command line stays in shell history, so clear it
afterwards.

### 4. Cache and permissions

```bash
php artisan optimize
chmod -R ug+rwX storage bootstrap/cache   # and make the web server user their owner or group
```

After any change to `.env`, run `php artisan optimize` again.

Sign in with your username, your password and the provider code `FTRACK-FTK`.

## Automating it

Save as `deploy.sh` in the API folder. It is safe on the first deployment and every later one, once
steps 1 and 2 above have been done on that server.

```bash
#!/usr/bin/env bash
set -euo pipefail

# Set these in your CI secrets or server environment. Do not commit them.
: "${ADMIN_NAME:?}" "${ADMIN_USERNAME:?}" "${ADMIN_EMAIL:?}" "${ADMIN_PASSWORD:?}"

composer install --no-dev --optimize-autoloader --no-interaction
php artisan down || true
php artisan config:clear
php artisan migrate --force
php artisan fittrack:create-superadmin --if-missing \
  --name="$ADMIN_NAME" --username="$ADMIN_USERNAME" \
  --email="$ADMIN_EMAIL" --password="$ADMIN_PASSWORD"
php artisan optimize
php artisan up
```

If a step fails, the script stops and the API stays in maintenance mode. Fix the problem and run it
again.

`--if-missing` syncs the roles every time and leaves an existing Super Admin untouched, so changing
`ADMIN_PASSWORD` does **not** change the password.

- If the admin's username **or** email has changed, the command fails. Update the variable to match.
- If **both** have changed, it creates a second Super Admin. Update the variables to match.

## Upgrading an existing database

Back up the database first, then run `deploy.sh`. The migrations give each existing program the
provider of its creator. To sync only the roles:

```bash
php artisan tinker --execute="App\Models\Role::syncRoleDefinitions();"
```

## Web server

Apache: point `DocumentRoot` at `public/`, enable `mod_rewrite` and set `AllowOverride All` for that
folder. The included `public/.htaccess` does the rest.

Nginx:

```nginx
server {
    server_name api.example.com;
    root /var/www/fittrack-api/public;
    index index.php;

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    location ~ ^/index\.php(/|$) {
        fastcgi_pass unix:/run/php/php8.3-fpm.sock;
        fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
        include fastcgi_params;
    }
}
```

Serve it over HTTPS. Logins send passwords and tokens.

## After deploying

```bash
curl -i -X POST https://api.example.com/api/auth/lookup \
  -H "Accept: application/json" -d "identifier=yourusername"
```

Expect `200` with JSON.

- **Never run `fittrack:seed-dummy-data` in production.** It creates demo accounts with the password
  `password`.
- The API accepts requests from any origin by default. To restrict it to your UI, run
  `php artisan config:publish cors`, set `allowed_origins`, then `php artisan optimize`.
- Build the UI with `VITE_API_BASE_URL=https://api.example.com/api`.
