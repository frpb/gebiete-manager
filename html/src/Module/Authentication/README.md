# Authentication module

The module contains the `User` and `Role` entities, form-based login, a protected account page, and the initial-user command. Users always receive `ROLE_USER`; additional role records can be assigned by application code. Public registration and role management are not enabled.

Database tables in this module use the `ausr_` prefix. User columns use `usr_` (`usr_usrid`, `usr_email`, `usr_password`), and role columns use `rol_` (`rol_rolid`, `rol_name`). The `ausr_user_role` join table uses the corresponding primary-key names as foreign keys.

After configuring a supported database in `DATABASE_URL`, apply the schema and create the first user:

```text
php bin/console doctrine:migrations:migrate
php bin/console app:authentication:create-user user@example.com
```

The command prompts for the password twice without displaying it and stores only its password hash. Sign in at `/login`; after a successful login users are redirected to the dashboard at `/dashboard`. `/account` is available only to authenticated users, and the CSRF-protected logout form is located in the shared navigation bar.

Administrators can switch to another account from the user list (`/users`, action „Reinschalten“). While impersonating, the header dropdown shows „Benutzer verlassen“ instead of „Abmelden“; leaving returns the administrator to `/users`. The switch is provided by Symfony's `switch_user` firewall option and is restricted to `ROLE_ADMIN`.