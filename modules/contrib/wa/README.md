# WebAuthn (Passkey) Module

## AI Development Declaration
This module was written by AI agents. The module maintainer reviews and takes full responsibility for all the work done by AI.

## About the Module
The WebAuthn (passkey) module enables passwordless authentication for Drupal using Passkeys (FIDO2/WebAuthn). It allows users to register authenticators (such as Touch ID, Face ID, YubiKeys, or Windows Hello) and log in securely without entering a password.

The module leverages the robust `web-auth/webauthn-lib` library to handle cryptographic operations, ensuring a secure and standard-compliant implementation.

## Features
-   **Passwordless Login:** Users can log in using only their passkey.
-   **Secure Registration:** Supports registration of multiple authenticators per user.
-   **Configuration Control:**
    -   **Global Toggle:** Administrators can enable or disable passkey login globally.
    -   **Role Restrictions:** Restrict passkey usage to specific user roles.
-   **Management Interface:** Users can view and delete their registered passkeys via a dedicated "Manage Passkeys" tab on their profile.
-   **Email Notifications:** Automatically sends email notifications to users when a new passkey is added to their account, providing an additional security layer by alerting them of any authentication changes.
-   **Service Ticket System:** Generates unique ticket IDs for errors during passkey operations, allowing for easier troubleshooting and support.
-   **Security:**
    -   **Flood Control:** Protects against brute-force attacks on registration, re-authentication, and login endpoints.
    -   **Origin Validation:** Strictly validates the exact expected origin (scheme, host, and port) without permitting arbitrary subdomains.
    -   **CSRF Protection:** Uses Drupal's `_csrf_request_header_token` route check with `/session/token` on authenticated endpoints.
    -   **Step-up Re-authentication:** Requires confirming the current password, an existing passkey, or (for SSO-only accounts without a local password or a usable passkey) a one-time email verification code before registering a new passkey.

## Requirements
-   **Drupal:** ^10.5 || ^11.2
-   **PHP:** >= 8.2
-   **Libraries:** `web-auth/webauthn-lib` ^5.3.15, and `spomky-labs/pki-framework` ^1.6.2, which validates attestation certificates. Earlier releases of the latter have published security advisories, and the module refuses to validate attestation certificates with them.
-   **HTTPS:** WebAuthn **requires** a secure context (HTTPS) to function. It will not work over HTTP (except for `localhost`).

## Installation
Install the module via Composer to ensure all dependencies are downloaded:

```bash
composer require drupal/wa
drush en wa
```

## Configuration

### 1. General Settings
Navigate to **Configuration > People > Passkey Settings** (`/admin/config/people/wa`).

-   **Enable Passkey Login:** Toggle this off to disable the "Sign in with Passkey" button and block all passkey API endpoints.
-   **Allowed Roles:** Select which user roles are permitted to use passkeys. If no roles are selected, no users can use passkeys (deny-all default). Select the **Authenticated user** role to allow all authenticated users.
-   **Allow any authenticator:** Ticked on new installations. Every passkey authenticator is accepted, including password managers and security keys that this module does not list, and the two authenticator lists below are hidden and not applied. Untick it to accept only the authenticators you select; the selections are kept while it is ticked. Sites updated from a version without this setting start with it unticked, so their existing list stays in force. It does not relax **Authenticator attestation**: when attestation is required, an authenticator must still pass that check.
-   **Allowed Authenticators:** Select which authenticator types (by self-reported AAGUID) are permitted. Common options include YubiKey, Touch ID, Windows Hello, and Generic/Software Authenticators. Applies only while **Allow any authenticator** is unticked; if no authenticators are selected then, no types are allowed. **Note:** Because attestation is set to `none`, AAGUID values are self-reported by clients and act as a labelling/UX filter rather than cryptographic hardware enforcement.
-   **Additional AAGUIDs:** To add a specific authenticator not in the default list, enter its AAGUID (one per line) in lowercase UUID format (e.g., `00000000-0000-0000-0000-000000000000`). You can find AAGUIDs in the Drupal logs after a registration attempt or by consulting the [FIDO Alliance Metadata Service](https://fidoalliance.org/metadata/). Optionally add a label after a pipe (`aaguid|My Authenticator`). After saving, each added authenticator is listed with a tick box under **Additional allowed authenticators**: ticked means allowed, and unticking one removes it.
-   **Authenticator attestation:** By default the authenticator list above is only a label: the AAGUID is reported by the client and can be spoofed by a user registering their own passkey. Set this to "Required for new passkeys" or "Required for all passkeys" to make the list enforceable. A passkey can then only be registered if its authenticator presents an attestation whose certificate chain leads to one of the **trusted attestation root certificates** you have added. Synced passkey providers (iCloud Keychain, Google Password Manager and most password managers) do not provide attestation and are refused under this policy; hardware security keys and Windows Hello generally work, provided you trust their vendor's root. "Required for all passkeys" also stops passkeys that were registered without verified attestation from signing in; their owners can still sign in another way and register a compliant authenticator. A passkey that is blocked, by this policy or by the allowed authenticators list, cannot be used to confirm its owner's identity when adding another passkey either; an account with no local password and no usable passkey confirms by email code instead. At least one usable root certificate is needed before attestation can be required.
-   **Trusted attestation root certificates:** Paste, in PEM format, the attestation root certificate published by each vendor whose authenticators you accept (for example Yubico's FIDO root CA, Feitian's FIDO root CA, or Microsoft's TPM root certificate authority for Windows Hello). Only the certificate of a certificate authority is accepted: a vendor's root, or an intermediate certificate where that is what the vendor publishes. Each trusted certificate is listed with its name, expiry date and SHA-256 fingerprint; compare the fingerprint with the one the vendor publishes. A certificate vouches for every allowed authenticator unless you limit it to specific AAGUIDs. **When you trust more than one vendor, limit each certificate to that vendor's AAGUIDs**, otherwise any of them can vouch for the others' authenticators. An expired certificate stops being used. Nothing is downloaded, and the module does not track revocations or compromise reports: if a vendor announces a compromise, remove its certificate or disallow the affected authenticators. Certificates in the old X.509 version 1 format, which cannot be marked as belonging to a certificate authority, are not accepted. Certificate revocation lists are not consulted.
-   **User Verification:** Choose whether user verification (PIN, biometric) is "Required" (default, enforced at both registration and login) or "Preferred" (allows possession-only login, bypassing password-form TFA).
-   **Resident Key Requirement:** Controls whether the authenticator must create a client-side discoverable credential (resident key). Options include:
    -   **Required (default):** Forces resident key creation; recommended for usernameless "Sign in with Passkey" login.
    -   **Preferred:** Attempts to create a resident key when possible.
-   **Enforce User Handle Validation:** When enabled, login will fail if the authenticator doesn't provide a user handle. Disable this if you encounter compatibility issues with older devices.
-   **Revoke Passkeys on Password Change or Reset:** Enabled by default; automatically deletes a user's stored passkeys when a new password is submitted through Drupal's user edit or password-reset forms (including custom user form modes) so unauthorized credentials cannot persist across account recovery. Transparent password rehashing during routine login does not revoke passkeys; out-of-band password changes (such as `drush user:password`, JSON:API/REST, contrib standalone password forms, or programmatic `$user->save()`) are not automatically intercepted.
-   **Send Email Notification on Passkey Addition:** Users receive an email notification whenever a new passkey is added to their account. The email template can be customized in **Passkey Settings** (`/admin/config/people/wa`).

### 2. Permissions
Configure permissions at `/admin/people/permissions`:


-   `administer all user passkey`: Allows administrators to view and delete passkeys for any user account.
-   `administer passkey settings`: Allows administrators to configure site-wide passkey security policies and Email OTP settings.

### 3. Passkey Overview
Administrators can view a list of all registered passkeys on the site by navigating to **Administration > People > Passkeys** (`/admin/people/passkeys`). This view provides details such as:
-   **User:** The owner of the passkey.
-   **Provider:** The authenticator type/provider (e.g., Touch ID, YubiKey).
-   **Created:** The date and time of registration.
-   **Last used:** The last time the passkey was used for authentication.

### 4. User Passkey Management
Users can manage their own passkeys via their user profile:
1.  Go to **My account** (`/user`).
2.  Click on the **Passkeys** tab.
3.  Here, users can:
    -   **Add Passkey:** Register a new device (Touch ID, YubiKey, etc.).
    -   **Delete:** Remove an existing passkey.

## Troubleshooting

### "Sign in with Passkey" button is missing
-   Check if the module is enabled.
-   Check if **Enable Passkey Login** is checked in the configuration.
-   Ensure you are on the default user login form.

### Rate limiting blocks requests unexpectedly
-   Flood control in this module keys on client IP for both options and verify endpoints. If you're behind a load balancer or proxy, ensure Drupal is configured for reverse proxy handling so `getClientIp()` resolves the real client IP: set `reverse_proxy` to `TRUE` and list proxy addresses/ranges in `reverse_proxy_addresses` (and trusted headers) in `settings.php`. See Drupal's guidance for reverse proxies: https://www.drupal.org/docs/getting-started/installing-drupal/using-a-load-balancer-or-reverse-proxy

### Registration/Login fails immediately
-   **HTTPS:** Ensure you are accessing the site over HTTPS. Browsers block WebAuthn API on insecure origins.
-   **Console Errors:** Check the browser's developer console for JavaScript errors.
-   **Drupal Logs:** Check **Reports > Recent log messages** for server-side errors (e.g., "Invalid Origin", "Flood control").

### "The operation either timed out or was not allowed"
-   This is a browser-level error. It often happens if the user cancels the dialog or if the device doesn't support the requested authenticator type.

### "This authenticator is not allowed for passkey login."
-   This error appears when adding a new passkey, and there is an error "Passkey registration blocked for disallowed AAGUID" in the Drupal logs if you have configured **Allowed authenticators** in the settings and the user is trying to use a restricted device.
-   **Solution:** Go to `/admin/config/people/wa` and ensure the authenticator type (AAGUID) is checked, or tick **Allow any authenticator** to accept every type.
-   **Firefox/Chrome/iCloud:** If using a software authenticator (like Touch ID on Mac via Chrome/Firefox), ensure **"Generic / Software Authenticator"** is checked.

### Clock Synchronization
-   WebAuthn relies on time-sensitive challenges. Ensure your server's clock is synchronized (NTP).

### Login fails with "User handle is required by policy"
-   This error occurs if **Enforce User Handle Validation** is enabled in the configuration, but the user's authenticator (or browser) did not send the `userHandle` in the assertion response.
-   **Cause:** Some older authenticators or specific browser/OS combinations (e.g., some Android devices or older Chrome versions) may not return the user handle during login.
-   **Solution:** If your users encounter this, disable **Enforce User Handle Validation** in `/admin/config/people/wa`. This relaxes the check while maintaining standard security.

## Known Issues

### Interaction with other login modules (Redirects)
This module uses an AJAX-based login flow. Modules that inject redirects during `hook_user_login` (e.g., `login_destination`, `user_redirect`, `r4032login`) are fully supported, with one important restriction:

-   **Internal redirects work normally.** If another module sets a redirect to an internal path (e.g., `/admin/dashboard`, `/user/1/edit`), this module captures the redirect URL and navigates the browser to it after login completes.
-   **External redirects are blocked by design.** Redirects to external URLs (e.g., `https://example.com`) are rejected to prevent open redirect attacks. This is a deliberate security measure. If an external redirect is detected, the user is redirected to their profile page instead, and a warning is logged.
-   **How it works:** The module intercepts redirects from three possible sources: the `?destination` query parameter, `Location` headers set directly by modules during `hook_user_login`, and `EnforcedResponseException` responses. All redirect URLs are validated through `Url::fromUserInput()`, which only accepts paths starting with `/`, `?`, or `#`. Additionally, `LocalRedirectResponse` provides a secondary safety check.
-   **If your redirect is not working:** Check the Drupal log for warnings containing "Redirect URL rejected" — this indicates the target URL failed validation. Ensure the redirect target is an internal Drupal path, not an external URL.

## 2.0 New features

### New Hook: `hook_wa_login`

A new hook `hook_wa_login` has been introduced to allow other modules to intervene during the passkey login process. This hook is invoked after the passkey has been successfully verified but before the user is fully logged in.

**Usage:**

Modules can implement this hook to:
-   Perform additional security checks (e.g., check IP allowlists, time of day).
-   Prevent login by setting `allowed_login` to `FALSE`.
-   Redirect the user to a secondary verification page (e.g., OTP, TFA) by providing a `redirect_url`.

**Example:**

```php
function mymodule_wa_login(\Drupal\user\UserInterface $user) {
  // Check strict IP policy.
  if (!in_array(\Drupal::request()->getClientIp(), ['127.0.0.1'])) {
    return [[
      'allowed_login' => FALSE,
      'redirect_url' => Url::fromRoute('system.403')->toString(),
    ]];
  }
}
```

### New Sub-module: WA Email OTP (`wa_email_otp`)

The `wa` module now ships with a submodule called `wa_email_otp`. This module demonstrates the power of the new `hook_wa_login` by implementing an Email One-Time Password (OTP) verification step after passkey authentication.

**Features:**
-   **Step-up Authentication:** Adds a second layer of security by requiring an email OTP after the passkey check.
-   **Session Binding:** securely binds the OTP session to the authenticated user to prevent replay attacks or link sharing.
-   **Configurable Email:** Administrators can customize the OTP email subject and body via the settings form.
-   **Flood Control:** Built-in flood control to prevent brute-force attacks on the OTP entry form.
