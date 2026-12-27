# ADR 0022 — How a company starts: `tenant:create`, the Staff screen, and the role ceiling

**Status:** accepted (owner ruling, 2026-12-27). **Owning docs:** 01 (FR-06), 02 (FR-17, BR-02), 03 (BR-01, `admin.users.manage`), 11.

## Context
Doc 02 FR-17 defines the invited account and its link, and Doc 03 §4.1 defines the keys for managing people. No code ever CREATED a staff account: `InvitationIssuer` had no caller outside tests, and Doc 01's provisioning ends with a company that has roles and departments but no people. A real company could not start. No frozen design frame draws a staff list.

## Decision
1. **`php artisan tenant:create`** creates the company through `TenantProvisioner`, its first admin with the seeded owner role ("Super Admin"), and sends the FR-17 invitation. It has no password option and prints neither a password nor the link (the link is a credential, C-13).
   - **Safe to run twice.** The slug is the identity. The same slug and name resumes an unfinished company or changes nothing. A different name, or a different owner address, is refused. `--resend` is the only way to send a second email while the first link still works.
   - **In production** it refuses before writing anything when `APP_URL` is not a public https address, or when mail goes to `log`/`array`.
2. **`StaffInviter`** is the one writer of a staff account, shared by the command and the screen. The account and its audit row (`auth.user.created`, new) commit first; the invitation is sent after. If the mail queue is down the caller is told, and the invitation can be resent.
3. **The Staff screen** (`/admin/staff`, key `admin.users.manage`) lists, adds and resends. Unlock, disable and role change are the endpoints that already existed. It is assembled from the RBAC screens' shell, list, dialog and tokens.
4. **The role ceiling (`RoleCeiling`) is always on.** Nobody gives a person a role holding a permission they lack, or a wider scope on a permission they have. It applies to adding a person and to `PUT …/users/{id}/role`, including changing your own role.
5. **Organization** gains an "add a person" control for a department and for a queue, over the existing endpoints. The queue and team member endpoints now answer 404 for a person outside the tenant (C-10).

## Consequences
- A person holding `admin.users.manage` can no longer promote someone above themselves. Before this ADR the role endpoint had no such check.
- **What the ceiling does not cover:** editing what a role CONTAINS stays under Doc 03 BR-04's `rbac.strict_grant`, whose default is off. A person with `admin.roles.manage` can still widen a role. Turning that setting on closes it.
- There is no way to turn a disabled account back on: no document or endpoint defines it. The confirmation dialog says so.
- Doc 01's retry fix is separate (a `failed` provisioning step now runs again), but `tenant:create`'s "run the same command again" depends on it.
