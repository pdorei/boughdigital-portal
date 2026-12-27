# Two-factor sign-in

| Role | Two-factor |
|---|---|
| Super Admin | Required |
| Admin in any active workspace | Required |
| Everyone else | Optional, under the user menu |

## What people see

- **New Admins and Super Admins** set it up at their first sign-in. No page or API opens before that, except the set-up page and sign-out.
- **Existing ones** get 7 days, counted from the migration. A notice on each page shows the date. After that they are sent to the set-up page. They can always still set it up, so nobody is locked out.
- **A person who becomes an Admin later** is treated as a new one.

Any authenticator app works. The person gets eight recovery codes, shown once. Each code and each recovery code works once.

Google sign-in does not replace this step.

## Settings

| Key | Default | Meaning |
|---|---|---|
| `PORTAL_REQUIRE_TWO_FACTOR` | `true` | `false` makes it optional for everyone |
| `PORTAL_TWO_FACTOR_GRACE_DAYS` | `7` | Days existing Admins have after the migration |

## Someone lost their phone and their codes

Check who is asking first, by phone or in person. Then either:

- open the person under **Admin → Users** and choose to reset two-factor, or
- run `php artisan portal:two-factor-reset person@example.com` on the server.

The old app and codes stop working, and the reset is recorded in the activity log. An Admin has to set it up again before opening anything else. If the account may be in the wrong hands, change its password too: that signs out every session. Keep at least two Super Admins, so one can help the other.

## How it is stored

The secret and the recovery codes are encrypted with `APP_KEY` and never sent to the browser after set-up. If `APP_KEY` is lost, every person has to set up two-factor again.

## Tests

`TwoFactorTest` (14 tests) and `SignInTest`. In the browser: a new Admin and a new Super Admin could open nothing until they had set it up, a wrong code was refused, and a used recovery code failed the second time.
