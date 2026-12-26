# Permissions

## User types

| `user_type` | Provider | Roles |
|---|---|---|
| `fittrack_user` | FTRACK-FTK only | Assigned FitTrack roles |
| `staff` | A regular provider | Assigned staff roles |
| `member` | A regular provider, or none | Inherited, read-only |

`User::canActOnProvider($providerId, $roles)` is the central check: a FitTrack **Super Admin** passes
for any provider; **staff** pass only for their own provider and only with one of the roles.

Programs are the exception: every FitTrack user, Super Admin included, is refused.

## FitTrack roles

| Role | Allows |
|---|---|
| Super Admin | Everything except programs. Only role that locks or deletes FitTrack users and assigns Super Admin |
| User | Create FitTrack users, assign FitTrack roles other than Super Admin |
| Service Provider Admin | List, create and update providers, enable diet and billing |
| Master Login | Sign in as another user by provider code and username (not as a Super Admin) |

## Staff roles

| Action | Roles (any one) |
|---|---|
| Create staff, edit name or email | Provider Admin, Create Staff |
| Assign staff roles (never your own) | Provider Admin, Assign User Role |
| Reset staff password | Provider Admin, Reset User Password |
| Lock or unlock staff (never yourself) | Provider Admin, Lock Unlock User |
| Delete staff (never yourself) | Provider Admin |
| Manage role templates | Provider Admin, Role Template |
| Edit gym name, location, description | Provider Config |
| Create member | Member Admin, Create Member |
| Add existing member | Member Admin, Add Member |
| Remove member | Member Admin, Remove Member |
| Delete member account | Member Admin |
| Assign primary trainer | Member Admin, Assign Trainer |
| Assign sub-trainer | Trainer, Assign Sub Trainer |
| Assign program to member | Trainer, Assign Program |
| Create, edit, delete program | Program |
| Read programs | Program, Trainer, Assign Program |

A trainer or sub-trainer must be staff of the member's provider with the Trainer role.
Creating staff with roles needs both the create and the assign permission.

Note: Reset User Password can reset any staff password at that gym, including a Provider Admin's.
Grant it accordingly.

## Members

Inherit `Workout Progress Submit`, plus `Diet Progress Submit` and `Billing Submit` when the provider
has that service. A member can read programs they are enrolled in and update only `user_timeline`
and `completion_status` on their own enrollment.

Public registration creates a member with no provider. Staff add them by username or email.
A member of another gym must be removed there first (Super Admin can move them).

## Login

1. `POST /auth/lookup` with username or email.
2. Members send a password. Staff and FitTrack users also send `service_provider_code`.

Master login is available only after a FitTrack user has signed in.

## Where the spec and code differ

`Goal.md` says both that FitTrack users may hold only the `user` role and that four FitTrack roles exist.
The code allows all four. Confirm with the owner before narrowing it.
