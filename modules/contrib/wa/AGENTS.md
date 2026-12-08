# AGENTS.md

Guidance for AI coding agents working in this repository. For end-user
documentation see [README.md](README.md).

## Project

`drupal/wa` — "Web Authentication". A Drupal contrib module that adds
passwordless WebAuthn / FIDO2 passkey authentication (Touch ID, Face ID,
YubiKey, Windows Hello, password managers, etc.) to Drupal's user login.

- Module machine name: `wa`
- Composer package: `drupal/wa`
- Active branch: `2.1.x` (`1.0.x` is the legacy branch and only takes
  security backports)
- License: GPL-2.0-or-later

Ships with one submodule:

- `wa_email_otp` — step-up email OTP after passkey verification, built on
  the `hook_wa_login` hook exposed by the parent module.

## Stack & requirements

- PHP `>= 8.2` (CI targets `8.3`; PHPStan runs on 8.3).
- Drupal core `^10.5 || ^11.2`. Keep code compatible with Drupal 10.5+
  (do not use Drupal 11.2-only APIs such as `FetchAs` or
  `EntityInterface::getOriginal()`).
- Library `web-auth/webauthn-lib ^5.3.15` (pinned minimum — do not
  downgrade).
- Hard runtime requirement: HTTPS (WebAuthn refuses to run on insecure
  origins, except `localhost`).
- CI runs through the standard Drupal GitLab CI templates
  ([.gitlab-ci.yml](.gitlab-ci.yml)) with `OPT_IN_TEST_NEXT_MINOR=1` and
  `OPT_IN_TEST_PREVIOUS_MAJOR=1`. Frontend ESLint is disabled
  (`SKIP_ESLINT=1`).

## Layout

```
wa.info.yml / wa.module / wa.install / wa.routing.yml / wa.services.yml
wa.libraries.yml / wa.links.{menu,task}.yml / wa.permissions.yml
wa.api.php                              # documents hook_wa_login
config/install/                         # default config + bundled view
config/schema/                          # config + views schema
js/passkey.js                           # WebAuthn client (uses jQuery)
src/
  Access/PasskeyManageAccessCheck.php   # _wa_passkey_manage_access check
  Controller/PasskeyController.php      # all /wa/* JSON endpoints + UI
  Form/PasskeySettingsForm.php          # /admin/config/people/wa
  Plugin/views/{field,filter}/          # PasskeyProvider plugins
  Routing/RouteSubscriber.php           # enforces Views route permissions
  Service/
    WebAuthnService.php                 # webauthn-lib wrapper
    LoginPolicyEvaluator.php            # hook_wa_login veto/step-up engine
    SafeLoginFinalizer.php              # hardened user_login_finalize()
    PasskeyLabeler.php                  # AAGUID -> human label, allow-list
    PasskeyTicketService.php            # logAndReturnError + ticket IDs
  WaPermissions.php                     # permission constants
tests/src/{Functional,Kernel,Unit}/     # BrowserTestBase, Kernel, Unit
modules/wa_email_otp/                   # submodule (config/services/db)
local_test/                             # adversarial scripts; gitignored
                                        # and excluded from phpstan
```

## Integration with web-auth/webauthn-lib

The module wraps `web-auth/webauthn-lib` inside
[WebAuthnService.php](src/Service/WebAuthnService.php). It uses the
library's spec-compliant objects and validators for WebAuthn ceremonies:

- **Exact Origin Validation:** Builds a per-request
  `CeremonyStepManagerFactory` configured with
  `setAllowedOrigins([$expectedOrigin])` so only exact scheme + host +
  port matches are accepted (never the library's deprecated suffix-matching
  default). Uses `NoneAttestationStatementSupport` and
  `AttestationObjectLoader`.
- **Registration Options:** Generates a secure random challenge stored in
  the session, sets `requireResidentKey = ($residentKey === 'required')`,
  populates `excludeCredentials` for the user's existing credentials, and
  enforces `userVerification` (`required` by default).
- **Registration Verification:** Validates `CollectedClientData`,
  `AttestationObject`, origin, challenge, and `AuthenticatorAttestationResponse`
  via `AuthenticatorAttestationResponseValidator::check()`. Also enforces
  the `UV` flag during registration when `user_verification === 'required'`.
- **Login Verification:** Reconstructs a `CredentialRecord` from database
  details, validates the assertion via
  `AuthenticatorAssertionResponseValidator::check()` (including signature,
  exact origin, user verification, and sign counter), and returns the
  updated record.

## Routes (the API surface — learn these first)

All under [wa.routing.yml](wa.routing.yml):

| Route | Path | Method | Notes |
| --- | --- | --- | --- |
| `wa.settings` | `/user/{user}/passkeys` | GET | UI; `_wa_passkey_manage_access` |
| `wa.passkey_delete` | `/wa/passkey/delete` | POST | Logged in + core CSRF header |
| `wa.register_reauth` | `/wa/register/reauth` | POST | Logged in + core CSRF header |
| `wa.register_options` | `/wa/register/options` | POST | Logged in + CSRF + re-auth; flood |
| `wa.register_verify` | `/wa/register/verify` | POST | Logged in + CSRF + re-auth; flood |
| `wa.login_options` | `/wa/login/options` | POST | XHR + Origin/Referer; flood |
| `wa.login_verify` | `/wa/login/verify` | POST | XHR + Origin/Referer; flood |
| `wa.admin_settings` | `/admin/config/people/wa` | GET | `administer passkey settings` |

All JSON endpoints return `JsonResponse` (never HTTP 302 redirects). Errors
go through `PasskeyTicketService::logAndReturnError()` so the user sees a
generic message + ticket ID while the real cause goes to the `wa` log
channel.

Submodule `wa_email_otp` adds `/wa_otp/{uid}/{hash}` and
`/admin/config/people/wa/email-otp` (`administer passkey settings`).

## Database

- `wa` table — created in [wa.install](wa.install) `wa_schema()`. Stores
  one row per credential: `credential_id` (raw binary), `public_key`
  (base64), `credential_hash` (SHA-256 hex of raw `credential_id`, unique),
  `user_handle`, `aaguid`, `sign_counter`, `transports`, timestamps.
- **Portable lookups:** Always look up credentials by `credential_hash`
  (`hash('sha256', $rawCredentialId)`), never by comparing the raw binary
  `credential_id` blob (which breaks on PostgreSQL).
- Update hooks:
  - `wa_update_10001`: normalized legacy base64/base64url credential IDs to
    raw binary.
  - `wa_update_10002`: removed `credential_id` handlers from views.
  - `wa_update_10003`: dropped redundant `credential_id` blob-prefix unique
    key, granted `administer passkey settings` to roles holding
    `administer all user passkey`, and migrated `resident_key: discouraged`
    to `preferred`.
- **Cleanup:** `wa_user_delete()` and `wa_email_otp_user_delete()` remove
  rows when a user is deleted; `wa_email_otp_cron()` purges expired OTP
  rows from `wa_email_otp`.
- Submodule owns `wa_email_otp` (PK = `hash`, OTP stored via
  `password_hash()`).

## Security model — read before changing controllers

These invariants are load-bearing. Do not relax them without a very good
reason and a corresponding test.

- **Kill switch fails closed:** `enable_passkey_login` must always be
  checked strictly (`=== TRUE`, never `=== FALSE`) so missing config or a
  falsy settings override disables passkey endpoints.
- **Permissions split:**
  - `administer all user passkey`: view and delete passkeys for any user
    (and access Views over the `wa` table).
  - `administer passkey settings`: configure module policies,
    notifications, and the Email OTP toggle.
- **CSRF:** All four authenticated POST routes (`wa.passkey_delete`,
  `wa.register_reauth`, `wa.register_options`, `wa.register_verify`) use
  Drupal core's `_csrf_request_header_token: 'TRUE'` requirement. Frontend
  JS fetches the token from `/session/token` and sends `X-CSRF-Token`.
  Never emit CSRF tokens in `drupalSettings` or write tokens to logs.
- **Re-authentication before registration:** Adding a passkey requires a
  fresh, single-use `wa_reauth` session marker (5-minute TTL, consumed
  immediately on `registerVerify()`). `/wa/register/reauth` accepts:
  - Current local password (`method: 'password'`);
  - Assertion from an existing passkey (`method: 'passkey_options'` /
    `'passkey'`). Only a passkey that could also sign in is offered or
    accepted (`isCredentialUsable()`: AAGUID allowed, and verified
    attestation under the `all` policy);
  - Flood-protected 6-digit email verification code (`method: 'email_send'`
    / `'email_verify'`) for SSO-only accounts that have no local password
    and no usable passkey. Blocked passkeys do not count, so such an
    account is not locked out of enrolling a compliant one.
- **Password-change / reset revocation:** `wa_form_user_form_alter()`
  (`hook_form_BASE_FORM_ID_alter`) revokes a user's passkeys when
  `revoke_on_password_change` is enabled and a new password is saved via
  any `user_form` mode or reset-link flow. Revocation is intentionally NOT
  run in `hook_user_update()` so transparent core `needsRehash()` on
  routine password login never deletes passkeys. Out-of-band password
  changes (`drush user:password`, JSON:API/REST, contrib standalone forms,
  programmatic saves) are not covered.
- **Origin/Referer & XHR:** `loginOptions` and `loginVerify` enforce
  `X-Requested-With: XMLHttpRequest` and exact host match on `Origin`
  (falling back to `Referer`). Missing-header and bad-origin rejections are
  rate-limited before logging to prevent dblog flooding.
- **Flood control:** Uses Drupal's flood service keyed on client IP, user,
  and credential hash (`cred:` via `wa_login_verify_cred`). Both
  `loginOptions` and `loginVerify` check and register flood events (and
  `loginOptions` avoids creating anonymous sessions when rate-limited).
  The module relies on `getClientIp()` honouring `reverse_proxy` settings.
- **Challenge TTL:** 120 seconds, stored in the session under
  `wa_challenge` and removed in a `finally` block (one-time use).
- **Session fixation:** `loginVerify` and `OtpEntryForm` migrate the
  session (`$session->migrate(TRUE)`) before login finalization.
- **AAGUID allow-list:** Applied only while `allow_any_authenticator` is
  not exactly `TRUE` (new installs start with `TRUE`; updated sites and a
  missing key mean the list applies). When applied, empty list = deny
  all. With `attestation_policy: none` (the default) AAGUIDs are
  self-reported by the client (UX/labelling guidance rather than
  cryptographic hardware attestation). Custom labels are stored raw and
  escaped only on output.
- **Attestation (`attestation_policy`: `new` / `all`):** Registration
  must present an attestation whose chain leads to a certificate in
  `attestation_roots` that may vouch for the claimed AAGUID
  (`AttestationRootRepository`, `AttestationChainValidator`). The roots
  are pasted by the administrator; nothing is downloaded and no
  revocation or compromise data is consulted. No usable root for an
  AAGUID = refuse. `all` also blocks sign-in with passkeys stored
  without a verified `attestation_type`.
- **Role allow-list:** Default-deny (`[]` allows nobody; the
  `authenticated` role allows all authenticated users). Users whose role
  leaves `allowed_roles` can still view and delete their own existing
  passkeys on `/user/{user}/passkeys` while registration and login remain
  blocked. `PasskeyManageAccessCheck` attaches full cacheability
  (`user.permissions`, `user`, `config:wa.settings`, target user entity).
- **Open-redirect & output-buffer safety:** `SafeLoginFinalizer` is the
  single entry point that calls `user_login_finalize()`. It strips
  `?destination`, installs an `ob_start` callback that intercepts rogue
  `Location:` headers from `hook_user_login` implementations, validates
  redirect URLs via `Url::fromUserInput()` without doubling subdirectory
  base paths, and only cleans output buffers opened inside the call (down
  to `$initialObLevel`). `loginVerify` returns JSON with `redirect_url` so
  JS navigates once and preserves one-shot messages and `?destination=`. Do
  not call `user_login_finalize()` directly.
- **Pending Email OTP session (`wa_email_otp`):** Bound to
  `wa_email_otp_uid` and `wa_email_otp_started`, bounded by
  `OtpService::RESEND_WINDOW` (15 minutes). The "Resend OTP" button uses
  `#validate => ['::validateResend']` (non-empty, because core falls back
  to `validateForm()` on `[]`) so clicking Resend after 60-second expiry
  never burns verification attempts. `OtpEntryForm::submitForm()` re-checks
  the kill switch, active account status, allowed roles, and
  `LoginPolicyEvaluator` before finalizing login.
- **User-handle hardening:** When the client sends a `userHandle`, it must
  decode to a positive integer Drupal UID; non-numeric values are rejected.
- **Views access:** Three code-level layers enforce
  `administer all user passkey`: `Drupal\wa\Routing\RouteSubscriber` forces
  the permission onto every Views route over the `wa` base table; every
  Views query on `wa` is tagged `wa_access` (`wa_views_data()`) and
  `wa_query_wa_access_alter()` returns zero rows without the permission;
  and `wa_views_pre_view()` strips exposed filters on displays without a
  route. Covered by `PasskeyViewsAccessTest`.
- **Logging:** Credential IDs are masked to `****` + last 6 chars when
  logged. Keep it that way.

## hook_wa_login

Documented in [wa.api.php](wa.api.php) and evaluated by
[LoginPolicyEvaluator.php](src/Service/LoginPolicyEvaluator.php).

- Implementers return a list of associative arrays (`array[]`), each with
  `allowed_login` (bool), optional `redirect_url` (`Url|string|null`), and
  optional `step_up` (bool) + `step_up_callback` (`callable`).
- Evaluation fails closed: flat or malformed returns are handled safely
  rather than silently allowing login.
- Hard vetoes (`allowed_login === FALSE` without `step_up => TRUE`) always
  take precedence over `step_up` hooks; deferred `step_up_callback` ensures
  no OTP email is sent when another module vetoes login.
- Multiple `step_up => TRUE` modules chain sequentially via
  `wa_completed_step_ups` in the session (`evaluate($user, TRUE, $completed)`).
- `redirect_url` is always validated as a safe local URL without doubling
  subdirectory base paths. `wa_email_otp` is the canonical example.

## Coding standards

Follow Drupal core conventions (`Drupal` PHPCS standard, 80-char comment
and docblock line limit, file headers, `{@inheritdoc}`). Notable rules:

- PHPStan **level 6** ([phpstan.neon](phpstan.neon)). Do not silence
  errors with new ignore rules without justification.
- Services are wired in YAML (`*.services.yml`) using explicit arguments,
  not autowiring.
- Controllers and forms extend `ControllerBase` / `FormBase` with explicit
  `__construct` + `create(ContainerInterface)` (no `AutowireTrait`).
- Use `$this->ticketService->logAndReturnError(...)` for client-facing
  errors. Never echo raw exception messages to users.
- Translatable strings via `t()` / `$this->t()` (verified by
  [PasskeyMultilingualTest.php](tests/src/Functional/PasskeyMultilingualTest.php)).
- `cspell` project dictionary lives at
  [.cspell-project-words.txt](.cspell-project-words.txt); keep new words
  clean or add legitimate domain terms there.

## Tests

- Locations:
  - [tests/src/Functional](tests/src/Functional) (`BrowserTestBase`),
    including [PasskeyEndToEndTest.php](tests/src/Functional/PasskeyEndToEndTest.php)
    which exercises full HTTP ES256 P-256 WebAuthn registration and signed
    login ceremonies (no `WebAuthnService` mocks), real HTTP Email OTP
    Resend after expiry + login, and SSO-only email code re-authentication.
  - [tests/src/Kernel](tests/src/Kernel) (`KernelTestBase`), including
    [WaHardeningTest.php](tests/src/Kernel/WaHardeningTest.php) and
    [PasskeyRegistrationNotificationTest.php](tests/src/Kernel/PasskeyRegistrationNotificationTest.php).
  - [tests/src/Unit](tests/src/Unit) (PHPUnit), including
    [WebAuthnServiceTest.php](tests/src/Unit/Service/WebAuthnServiceTest.php).
- Group: preserve `@group wa` and `#[Group('wa')]` on new tests so
  `phpunit --group=wa` runs them.
- Default theme in functional tests is `stark`.
- Functional tests typically enable the module, set
  `enable_passkey_login=TRUE`, and add `RoleInterface::AUTHENTICATED_ID` to
  `allowed_roles` in `setUp()`.
- The `local_test/` PHP scripts are manual harnesses and not run by CI.

Run locally (from a Drupal site that has this module installed):

```bash
# Functional, kernel, and unit tests
vendor/bin/phpunit -c core --group wa modules/contrib/wa

# Static analysis
vendor/bin/phpstan analyse -c modules/contrib/wa/phpstan.neon

# Coding standards
vendor/bin/phpcs --standard=Drupal modules/contrib/wa
```

## Configuration

Defaults live in [config/install/wa.settings.yml](config/install/wa.settings.yml)
and [modules/wa_email_otp/config/install/wa_email_otp.settings.yml](modules/wa_email_otp/config/install/wa_email_otp.settings.yml).
Schema lives in [config/schema/wa.schema.yml](config/schema/wa.schema.yml).
When adding a new setting:

1. Add it to the schema file.
2. Add a fail-closed default to the install YAML (see
   `enable_passkey_login: false`, `allowed_roles: []`,
   `user_verification: required`, `resident_key: required`,
   `revoke_on_password_change: true`).
3. Expose it in `PasskeySettingsForm` and persist it in `submitForm()`.
4. Add cache-tag invalidation if a render cache depends on it
   (`config:wa.settings` is attached to the user login form and manage
   access check).

## Things to leave alone unless asked

- `local_test/` and `local_test.zip` — adversarial probes / manual
  reproductions; not part of the module distribution.
- Composer `minimum-stability: dev` — required because of the upstream
  webauthn-lib release cadence.

## When in doubt

- Endpoint behavior → [src/Controller/PasskeyController.php](src/Controller/PasskeyController.php).
- Cryptographic boundary → [src/Service/WebAuthnService.php](src/Service/WebAuthnService.php).
- Login policy / `hook_wa_login` → [src/Service/LoginPolicyEvaluator.php](src/Service/LoginPolicyEvaluator.php) and [wa.api.php](wa.api.php).
- Login finalization / redirect safety → [src/Service/SafeLoginFinalizer.php](src/Service/SafeLoginFinalizer.php).
- AAGUID allow-list and labels → [src/Service/PasskeyLabeler.php](src/Service/PasskeyLabeler.php).
- Manage-page access policy → [src/Access/PasskeyManageAccessCheck.php](src/Access/PasskeyManageAccessCheck.php).
- Step-up Email OTP → [modules/wa_email_otp](modules/wa_email_otp).
