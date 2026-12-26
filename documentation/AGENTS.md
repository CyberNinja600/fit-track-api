# FitTrack API: guide for AI agents

Laravel REST API (PHP 8.3, JWT auth, MariaDB). Backend only; the React client is in `../fitTrack-ui`.
The product spec is `../Goal.md`. Read it before changing behaviour.

- [permissions.md](permissions.md): who may do what. Read before touching any controller.
- [api-reference.md](api-reference.md): endpoints and payloads.
- [deployment.md](deployment.md): server setup and the commands to run on each deploy.

## Commands

```bash
php artisan serve                      # http://127.0.0.1:8000
php artisan migrate
php artisan fittrack:create-superadmin # syncs the roles table, then creates the first Super Admin
php artisan fittrack:seed-dummy-data   # demo gym FT-DHK; needs the roles table
php -d extension=pdo_sqlite -d extension=sqlite3 vendor/bin/phpunit
```

Tests use in-memory SQLite. The `-d` flags enable the driver if `php.ini` does not; `php artisan test`
runs a child process that drops them.

After adding or renaming a role, existing databases need the roles table resynced:
`php artisan tinker --execute="App\Models\Role::syncRoleDefinitions();"`

## Layout

| Path | Contents |
|---|---|
| `routes/api.php` | All routes |
| `app/Http/Controllers/Controller.php` | `actor()`, `authorizeProvider()`, `listingProviderId()` |
| `app/Models/Role.php` | Role names (source of truth) |
| `app/Models/User.php` | `canActOnProvider()`, `toPayload()`, inherited member roles |
| `app/Models/ServiceProvider.php` | Invariants of the FitTrack Admin Provider |
| `tests/Feature/` | Behaviour tests |

## Rules

1. Every endpoint that reads or changes another user's or a provider's data must check permission.
   `auth:api` alone only proves the caller is signed in. A gym member is signed in too.
2. Check the provider of the **target record**, not the `service_provider_id` sent by the client.
3. Return users with `$user->toPayload()`, so the shape stays the same everywhere and no hidden column leaks.
4. The `users.roles` JSON column is unused. Roles live in `roles` / `role_user`.
5. Member roles are computed from the provider's services. Never store or assign them.
6. FTRACK-FTK holds only `fittrack_user` accounts and has no programs, members, staff or templates.
   Models throw `DomainException` if this is broken.
7. Add a test for each new permission rule, including the cross-provider case.

## Not built

- Diet and billing submission: members inherit the roles, but there is no endpoint or table.
- Program content: `program_timeline` is free text.
- A way back from master login other than logging out.
- Audit log of master logins.
