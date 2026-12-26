# API reference

Base URL `/api`. Send `Authorization: Bearer <token>` except on the public auth routes.
Success: `{ "data": ..., "message"?: "..." }`. Errors: `{ "message": "...", "errors"?: {...} }`.
401 not signed in, 403 not permitted or account locked, 422 invalid input or broken rule.
Who may call each route: [permissions.md](permissions.md).

## Auth
| Route | Body |
|---|---|
| `POST auth/register` (public) | name, username, email, password |
| `POST auth/lookup` (public) | identifier |
| `POST auth/login` (public) | identifier, password, service_provider_code? |
| `POST auth/refresh` (public) | refreshToken |
| `GET auth/user`, `POST auth/logout` | |
| `POST master-login` | service_provider_code, username |

Login, register, refresh and master login return `accessToken`, `refreshToken` (the same JWT),
`expiresIn` and `user`. The user object has `id` (string), `name`, `username`, `email`, `user_type`,
`service_provider_id`, `service_provider`, `is_locked`, `roles` (names), `created_at`.

## FitTrack users
`GET|POST fittrack-users`, `GET|PUT|DELETE fittrack-users/{id}`, `POST fittrack-users/{id}/lock|unlock`

## Providers
`GET|POST service-providers`, `GET|PUT|DELETE service-providers/{id}` (FitTrack users),
`GET|PUT provider-config/{id}` (name, location, description)

## Staff
`GET|POST staff`, `PUT|DELETE staff/{id}`, `POST staff/{id}/lock|unlock`,
`POST staff/{id}/reset-password` (password)

## Members and trainers
| Route | Body |
|---|---|
| `GET members` | each member includes `trainers: [{id, name, is_primary}]` |
| `POST members` | name, username, email, password, service_provider_id |
| `DELETE members/{id}` | |
| `POST members/add-to-provider` | identifier or user_id, service_provider_id |
| `POST members/remove-from-provider` | user_id |
| `POST members/assign-trainer` | member_id, trainer_id |
| `GET trainers` | staff with the Trainer role |
| `POST trainer/assign-program` | member_id, program_id, start_date?, weeks? |
| `POST trainer/assign-sub-trainer` | member_id, sub_trainer_id |

List routes for staff, members, trainers and role templates accept `?service_provider_id=`.
Staff default to their own provider; a Super Admin who omits it gets all providers.

## Role templates
`GET|POST role-templates` (service_provider_id, name, roles[]), `PUT|DELETE role-templates/{id}`

## Programs
The id is sent in the query or body, not the path.

| Route | Purpose |
|---|---|
| `GET programs` | Own provider's programs; members get their enrolled ones |
| `GET program?id=` / `POST program` | Read / create (name, description?) |
| `POST program/update` / `DELETE program` | id |
| `GET program-details/list?program_id=` | Enrollments; members see only their own |
| `GET program-details?id=` / `POST program-details` | Read / create enrollment |
| `POST program-details/update` / `DELETE program-details` | id |
