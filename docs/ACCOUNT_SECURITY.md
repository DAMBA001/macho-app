# Account security

Settings live in `config/security.php`.

## Email verification

`User` implements `MustVerifyEmail`, so routes behind the `verified` middleware send unverified users to `/verify-email`. Registration and email changes send a verification link. Users created before this change verify on their next sign-in.

## Registration throttling

`POST /register` allows 5 attempts per minute and 20 per hour from one IP address (`REGISTRATION_PER_MINUTE`, `REGISTRATION_PER_HOUR`).

## Two-factor authentication

Users set up an authenticator app from `/profile`. After the password is accepted, they enter a 6-digit TOTP code or a single-use recovery code. Five wrong codes lock that user's second step for 15 minutes. A password reset does not remove two-factor authentication.

## Password re-confirmation

Sensitive actions need the password again if it was not confirmed in the last 15 minutes (`RECONFIRM_TIMEOUT`). After confirming, the user returns to the previous page and repeats the action.

Protect a new route with the `reconfirm` middleware, or add its name to `security.reconfirm.routes`:

```php
Route::post('/api-tokens', …)->middleware('reconfirm');
```

For a file download, pass the name of a landing page route, as in `reconfirm:exports.subscribers.ready`. After confirming, the user opens that page with the original query string, and the page starts the download.

In tests, `actingAs()` starts with a confirmed password. Call `withoutPasswordConfirmation()` to test the prompt.

## Demo account

The public site no longer shows demo credentials. `DemoDataSeeder` refuses to run and the demo user cannot sign in when `APP_ENV=production`.

## Platform email

All email goes through the platform mailer in `config/mail.php`. Use SMTP in staging and production (see `PRODUCTION_ENV_CHECKLIST.md`), set up SPF and DKIM for the sending domain, and check delivery:

```bash
php artisan macho:mail-check --to=you@your-domain
```

Other modules can send platform email with `App\Services\Security\PlatformMail`:

```php
$mail->send($address, $mail->message('Subject')->line('Body'));
```
