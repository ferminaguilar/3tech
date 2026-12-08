<?php

namespace Drupal\Tests\wa\Functional;

use Drupal\Core\Test\AssertMailTrait;
use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\wa\Traits\AttestationTestTrait;
use Drupal\user\RoleInterface;
use Drupal\user\UserInterface;
use ParagonIE\ConstantTime\Base64UrlSafe;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that the attestation policy makes the authenticator list enforceable.
 *
 * Every ceremony runs over HTTP against the real controller with real keys,
 * certificates and signatures; only the certificate authorities are test
 * ones.
 *
 * @group wa
 */
#[Group('wa')]
#[RunTestsInSeparateProcesses]
class PasskeyAttestationTest extends BrowserTestBase {

  use AssertMailTrait;
  use AttestationTestTrait;

  /**
   * An authenticator model that is allowed, and that the vendor may vouch for.
   */
  private const ALLOWED_MODEL = '11111111-aaaa-4aaa-8aaa-aaaaaaaaaaaa';

  /**
   * A model the vendor may vouch for but that is not on the allowed list.
   */
  private const OTHER_MODEL = '22222222-bbbb-4bbb-8bbb-bbbbbbbbbbbb';

  /**
   * An allowed model that no trusted root certificate may vouch for.
   */
  private const UNKNOWN_MODEL = '44444444-dddd-4ddd-8ddd-dddddddddddd';

  /**
   * A TPM-backed platform authenticator, as Windows Hello is.
   */
  private const TPM_MODEL = '55555555-eeee-4eee-8eee-eeeeeeeeeeee';

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['wa'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * The authenticator vendor's certificate authority, trusted by the site.
   *
   * @var array{key: \OpenSSLAsymmetricKey, pem: string, subject: array<string, string>}
   */
  protected array $vendor;

  /**
   * The signature counter of the simulated authenticators.
   */
  protected int $signCounter = 1;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->vendor = $this->createCertificateAuthority('WA Test Vendor Root');
    $this->config('wa.settings')
      ->set('enable_passkey_login', TRUE)
      ->set('allowed_roles', [RoleInterface::AUTHENTICATED_ID])
      ->set('allow_any_authenticator', FALSE)
      ->set('allowed_aaguids', [self::ALLOWED_MODEL, self::UNKNOWN_MODEL])
      ->set('attestation_policy', 'new')
      ->save();
    $this->trustRoots([$this->vendor['pem'] => [self::ALLOWED_MODEL, self::OTHER_MODEL]]);
  }

  /**
   * Sets the root certificates the site trusts for attestation.
   *
   * @param array<string, string[]> $roots
   *   The AAGUIDs each root may vouch for, keyed by PEM certificate. An empty
   *   list lets the root vouch for any authenticator.
   */
  protected function trustRoots(array $roots): void {
    $configured = [];
    foreach ($roots as $pem => $aaguids) {
      $configured[] = ['certificate' => $pem, 'aaguids' => $aaguids];
    }
    $this->config('wa.settings')->set('attestation_roots', $configured)->save();
  }

  /**
   * Tests that only attestations proving an allowed model can register.
   */
  public function testRegistrationRequiresVerifiedAttestation(): void {
    $user = $this->drupalCreateUser([]);
    $this->drupalLogin($user);

    // The bypass this policy closes: any software key can write an allowed
    // AAGUID into its registration data when no attestation is checked.
    $result = $this->register($user, self::ALLOWED_MODEL, fn (string $authData): string => $this->buildNoneAttestationObject($authData));
    $this->assertSame('direct', $result['options']['attestation'], 'The browser is asked to pass the attestation through.');
    $this->assertSame(403, $result['status'], 'A spoofed AAGUID without attestation is refused.');
    $this->assertStringContainsString('cannot prove its make and model', $result['body']['message']);

    // Self attestation is signed with the credential's own key and proves
    // nothing about the model either.
    $result = $this->register($user, self::ALLOWED_MODEL, fn (string $authData, string $clientData, \OpenSSLAsymmetricKey $credentialKey): string => $this->buildPackedAttestationObject($authData, $clientData, $credentialKey));
    $this->assertSame(403, $result['status'], 'Self attestation is refused.');

    // An attestation certificate from a certificate authority the site does
    // not trust.
    $rogueVendor = $this->createCertificateAuthority('WA Test Vendor Root');
    $rogue = $this->createAttestationCertificate($rogueVendor, self::ALLOWED_MODEL);
    $result = $this->register($user, self::ALLOWED_MODEL, fn (string $authData, string $clientData): string => $this->buildPackedAttestationObject($authData, $clientData, $rogue['key'], [$rogue['pem']]));
    $this->assertSame(400, $result['status'], 'An attestation from an untrusted certificate authority is refused.');

    // A genuine attestation certificate for a different model, presented with
    // the allowed AAGUID.
    $other = $this->createAttestationCertificate($this->vendor, self::OTHER_MODEL);
    $result = $this->register($user, self::ALLOWED_MODEL, fn (string $authData, string $clientData): string => $this->buildPackedAttestationObject($authData, $clientData, $other['key'], [$other['pem']]));
    $this->assertSame(400, $result['status'], 'A certificate for another model is refused.');

    // A genuine attestation whose signature covers different data.
    $genuine = $this->createAttestationCertificate($this->vendor, self::ALLOWED_MODEL);
    $result = $this->register($user, self::ALLOWED_MODEL, fn (string $authData, string $clientData): string => $this->buildPackedAttestationObject($authData, $clientData . ' ', $genuine['key'], [$genuine['pem']]));
    $this->assertSame(400, $result['status'], 'An attestation signature over other data is refused.');

    $this->assertSame(0, $this->countPasskeys($user), 'None of the refused registrations stored a passkey.');
    $this->resetFlood();

    // A genuine, verifiable attestation for a model that is not allowed: the
    // allowed list now means something.
    $result = $this->register($user, self::OTHER_MODEL, fn (string $authData, string $clientData): string => $this->buildPackedAttestationObject($authData, $clientData, $other['key'], [$other['pem']]));
    $this->assertSame(403, $result['status'], 'A verified but disallowed model is refused.');
    $this->assertStringContainsString('not allowed', $result['body']['message']);

    // An allowed model the trusted root is not allowed to vouch for.
    $unknown = $this->createAttestationCertificate($this->vendor, self::UNKNOWN_MODEL);
    $result = $this->register($user, self::UNKNOWN_MODEL, fn (string $authData, string $clientData): string => $this->buildPackedAttestationObject($authData, $clientData, $unknown['key'], [$unknown['pem']]));
    $this->assertSame(400, $result['status'], 'A model no trusted root may vouch for is refused.');

    $this->assertSame(0, $this->countPasskeys($user));
    $this->resetFlood();

    // The real thing: an allowed model with a verifiable attestation.
    $result = $this->register($user, self::ALLOWED_MODEL, fn (string $authData, string $clientData): string => $this->buildPackedAttestationObject($authData, $clientData, $genuine['key'], [$genuine['pem']]));
    $this->assertSame(200, $result['status'], 'A verified attestation for an allowed model is accepted.');
    $this->assertSame('ok', $result['body']['status']);
    $stored = \Drupal::database()->select('wa', 'c')
      ->fields('c', ['aaguid', 'attestation_type'])
      ->condition('credential_hash', hash('sha256', $result['credential_id']))
      ->execute()
      ->fetchAssoc();
    $this->assertSame(['aaguid' => self::ALLOWED_MODEL, 'attestation_type' => 'basic'], $stored);

    // And it signs in.
    $this->drupalLogout();
    $this->assertSame('ok', $this->login($user, $result['credential_id'], $result['credential_key']));
  }

  /**
   * Tests how each policy treats passkeys registered without attestation.
   */
  public function testPolicyAppliesToExistingPasskeys(): void {
    $user = $this->drupalCreateUser([]);
    $this->drupalLogin($user);

    // With no policy, registration behaves as it always has.
    $this->config('wa.settings')->set('attestation_policy', 'none')->save();
    $legacy = $this->register($user, self::ALLOWED_MODEL, fn (string $authData): string => $this->buildNoneAttestationObject($authData));
    $this->assertSame('none', $legacy['options']['attestation']);
    $this->assertSame(200, $legacy['status']);
    $this->assertSame('none', \Drupal::database()->select('wa', 'c')->fields('c', ['attestation_type'])->execute()->fetchField());
    $this->drupalLogout();
    $this->assertSame('ok', $this->login($user, $legacy['credential_id'], $legacy['credential_key']));
    $this->drupalLogout();

    // "new" leaves existing passkeys alone.
    $this->config('wa.settings')->set('attestation_policy', 'new')->save();
    $this->assertSame('ok', $this->login($user, $legacy['credential_id'], $legacy['credential_key']));
    $this->drupalGet('user/' . $user->id() . '/passkeys');
    $this->assertSession()->pageTextNotContains('registered without verified attestation');
    $this->drupalLogout();

    // "all" stops them signing in, and tells the owner why.
    $this->config('wa.settings')->set('attestation_policy', 'all')->save();
    $this->assertNotSame('ok', $this->login($user, $legacy['credential_id'], $legacy['credential_key']));
    $this->drupalGet('user/' . $user->id() . '/edit');
    $this->assertSession()->statusCodeEquals(403);

    $this->drupalLogin($user);
    $this->drupalGet('user/' . $user->id() . '/passkeys');
    $this->assertSession()->pageTextContains('(blocked: registered without verified attestation)');

    // The owner can still enrol a compliant authenticator, which signs in.
    $genuine = $this->createAttestationCertificate($this->vendor, self::ALLOWED_MODEL);
    $attested = $this->register($user, self::ALLOWED_MODEL, fn (string $authData, string $clientData): string => $this->buildPackedAttestationObject($authData, $clientData, $genuine['key'], [$genuine['pem']]));
    $this->assertSame(200, $attested['status']);
    $this->drupalLogout();
    $this->assertSame('ok', $this->login($user, $attested['credential_id'], $attested['credential_key']));

    // An unrecognised policy value fails closed.
    $this->drupalLogout();
    $this->config('wa.settings')->set('attestation_policy', 'ALL')->save();
    $this->assertNotSame('ok', $this->login($user, $legacy['credential_id'], $legacy['credential_key']));
  }

  /**
   * Tests that "Allow any authenticator" lifts the allowed list, and only it.
   */
  public function testAllowAnyAuthenticator(): void {
    $user = $this->drupalCreateUser([]);
    $this->drupalLogin($user);
    $settings = $this->config('wa.settings');
    $settings->set('attestation_policy', 'none')->save();
    $none = fn (string $authData): string => $this->buildNoneAttestationObject($authData);

    // While the list is in force, a model that is not on it is refused.
    $result = $this->register($user, self::OTHER_MODEL, $none);
    $this->assertSame(403, $result['status']);
    $this->assertStringContainsString('not allowed', $result['body']['message']);
    $this->assertSame(0, $this->countPasskeys($user));

    // With any authenticator allowed, the same model registers and signs in.
    $settings->set('allow_any_authenticator', TRUE)->save();
    $unlisted = $this->register($user, self::OTHER_MODEL, $none);
    $this->assertSame(200, $unlisted['status'], 'An authenticator that is not on the list is accepted.');
    $this->assertSame(1, $this->countPasskeys($user));
    $this->drupalLogout();
    $this->assertSame('ok', $this->login($user, $unlisted['credential_id'], $unlisted['credential_key']));
    $this->drupalLogout();

    // Switching it off, or losing the setting, puts the list back in force
    // for sign-in as well.
    $settings->set('allow_any_authenticator', FALSE)->save();
    $this->assertNotSame('ok', $this->login($user, $unlisted['credential_id'], $unlisted['credential_key']));
    $settings->clear('allow_any_authenticator')->save();
    $this->assertNotSame('ok', $this->login($user, $unlisted['credential_id'], $unlisted['credential_key']));
    $this->resetFlood();

    // It does not relax the attestation requirement: an unlisted model now
    // needs a verifiable attestation, and gets in with one.
    $settings->set('allow_any_authenticator', TRUE)->set('attestation_policy', 'new')->save();
    $this->drupalLogin($user);
    $result = $this->register($user, self::OTHER_MODEL, $none);
    $this->assertSame(403, $result['status'], 'Attestation is still required.');
    $this->assertStringContainsString('cannot prove its make and model', $result['body']['message']);
    $other = $this->createAttestationCertificate($this->vendor, self::OTHER_MODEL);
    $result = $this->register($user, self::OTHER_MODEL, fn (string $authData, string $clientData): string => $this->buildPackedAttestationObject($authData, $clientData, $other['key'], [$other['pem']]));
    $this->assertSame(200, $result['status'], 'A verified model that is not on the list is accepted.');
    $this->assertSame(2, $this->countPasskeys($user));
  }

  /**
   * Tests that a blocked passkey cannot confirm its owner's identity.
   *
   * Confirming an identity is what permits adding another passkey, so a
   * passkey that may not sign in must not be able to do it either.
   */
  public function testBlockedPasskeyCannotReauthenticate(): void {
    $user = $this->drupalCreateUser([]);
    $this->drupalLogin($user);
    $settings = $this->config('wa.settings');
    $settings->set('attestation_policy', 'none')->save();

    // One passkey registered without attestation and one with.
    $legacy = $this->register($user, self::ALLOWED_MODEL, fn (string $authData): string => $this->buildNoneAttestationObject($authData));
    $this->assertSame(200, $legacy['status']);
    $settings->set('attestation_policy', 'new')->save();
    $genuine = $this->createAttestationCertificate($this->vendor, self::ALLOWED_MODEL);
    $attested = $this->register($user, self::ALLOWED_MODEL, fn (string $authData, string $clientData): string => $this->buildPackedAttestationObject($authData, $clientData, $genuine['key'], [$genuine['pem']]));
    $this->assertSame(200, $attested['status']);
    $legacyId = Base64UrlSafe::encodeUnpadded($legacy['credential_id']);
    $attestedId = Base64UrlSafe::encodeUnpadded($attested['credential_id']);

    // Under "none" and "new" both passkeys are offered and accepted.
    foreach (['none', 'new'] as $policy) {
      $settings->set('attestation_policy', $policy)->save();
      $result = $this->reauthenticate($legacy['credential_id'], $legacy['credential_key']);
      $this->assertEqualsCanonicalizing([$legacyId, $attestedId], $result['offered'], "Both passkeys are offered under \"$policy\".");
      $this->assertSame(200, $result['status'], "An unattested passkey confirms an identity under \"$policy\".");
      $this->assertSame(200, $this->requestRegistrationOptions(), 'Adding a passkey is permitted.');
      $this->logOutAndIn($user);
    }

    // Under "all" the unattested passkey is neither offered nor accepted, and
    // presenting it anyway permits nothing.
    $settings->set('attestation_policy', 'all')->save();
    $result = $this->reauthenticate($legacy['credential_id'], $legacy['credential_key']);
    $this->assertSame([$attestedId], $result['offered'], 'Only the attested passkey is offered.');
    $this->assertSame(403, $result['status'], 'A passkey blocked by the attestation policy is refused.');
    $this->assertSame(403, $this->requestRegistrationOptions(), 'Adding a passkey is not permitted.');

    // The attested passkey still works.
    $result = $this->reauthenticate($attested['credential_id'], $attested['credential_key']);
    $this->assertSame(200, $result['status']);
    $this->assertSame(200, $this->requestRegistrationOptions());
    $this->logOutAndIn($user);
    $this->resetFlood();

    // The allowed authenticators list applies in the same way.
    $settings->set('attestation_policy', 'none')->set('allowed_aaguids', [self::OTHER_MODEL])->save();
    $result = $this->reauthenticate($legacy['credential_id'], $legacy['credential_key']);
    $this->assertSame(400, $result['options_status'], 'No passkey of a disallowed model is offered.');
    $this->assertSame(403, $this->requestRegistrationOptions());
    $this->drupalGet('user/' . $user->id() . '/passkeys');
    $this->assertSession()->pageTextContains('(blocked: this authenticator is not allowed)');
    $this->assertSession()->elementNotExists('css', '#wa-reauth-passkey');
    $this->assertSession()->elementExists('css', '#wa-reauth-password');

    // One allowed passkey is enough for the page to offer it again.
    $settings->set('allow_any_authenticator', TRUE)->save();
    $this->drupalGet('user/' . $user->id() . '/passkeys');
    $this->assertSession()->pageTextNotContains('(blocked:');
    $this->assertSession()->elementExists('css', '#wa-reauth-passkey');
    $result = $this->reauthenticate($legacy['credential_id'], $legacy['credential_key']);
    $this->assertSame(200, $result['status']);
  }

  /**
   * Tests that an account left with only blocked passkeys is not locked out.
   *
   * An account without a local password confirms its identity with a passkey
   * or, failing that, a code sent by email. A blocked passkey must not stand
   * in the way of the email code.
   */
  public function testEmailFallbackWhenOnlyPasskeyIsBlocked(): void {
    $user = $this->drupalCreateUser([]);
    $this->drupalLogin($user);
    $settings = $this->config('wa.settings');
    $settings->set('attestation_policy', 'none')->save();
    $legacy = $this->register($user, self::ALLOWED_MODEL, fn (string $authData): string => $this->buildNoneAttestationObject($authData));
    $this->assertSame(200, $legacy['status']);

    // Clear the local password hash to simulate an SSO-only account.
    \Drupal::database()->update('users_field_data')
      ->fields(['pass' => NULL])
      ->condition('uid', $user->id())
      ->execute();
    \Drupal::entityTypeManager()->getStorage('user')->resetCache([$user->id()]);

    // While the passkey is usable, it is the way to confirm, not email.
    $this->drupalGet('user/' . $user->id() . '/passkeys');
    $this->assertSession()->elementExists('css', '#wa-reauth-passkey');
    $this->assertSession()->elementNotExists('css', '#wa-reauth-email-send');
    $csrfToken = $this->getSessionCsrfToken();
    $this->drupalPostJson('/wa/register/reauth', ['method' => 'email_send'], ['X-CSRF-Token' => $csrfToken]);
    $this->assertSession()->statusCodeEquals(400);
    $this->assertSame([], $this->getMails(['id' => 'wa_passkey_reauth_code']));

    // Once the policy blocks it, the email code takes its place.
    $settings->set('attestation_policy', 'all')->save();
    $this->drupalGet('user/' . $user->id() . '/passkeys');
    $this->assertSession()->pageTextContains('(blocked: registered without verified attestation)');
    $this->assertSession()->elementNotExists('css', '#wa-reauth-passkey');
    $this->assertSession()->elementExists('css', '#wa-reauth-email-send');
    $this->assertSame(400, $this->reauthenticate($legacy['credential_id'], $legacy['credential_key'])['options_status']);

    $csrfToken = $this->getSessionCsrfToken();
    $this->drupalPostJson('/wa/register/reauth', ['method' => 'email_send'], ['X-CSRF-Token' => $csrfToken]);
    $this->assertSession()->statusCodeEquals(200);
    $mails = $this->getMails(['id' => 'wa_passkey_reauth_code']);
    $this->assertCount(1, $mails);
    $this->assertSame(1, preg_match('/\b(\d{6})\b/', (string) $mails[0]['body'], $matches));
    $this->drupalPostJson('/wa/register/reauth', ['method' => 'email_verify', 'code' => $matches[1]], ['X-CSRF-Token' => $csrfToken]);
    $this->assertSession()->statusCodeEquals(200);

    // The owner enrols a compliant authenticator, which signs in.
    $genuine = $this->createAttestationCertificate($this->vendor, self::ALLOWED_MODEL);
    $attested = $this->register($user, self::ALLOWED_MODEL, fn (string $authData, string $clientData): string => $this->buildPackedAttestationObject($authData, $clientData, $genuine['key'], [$genuine['pem']]), FALSE);
    $this->assertSame(200, $attested['status']);
    $this->drupalLogout();
    $this->assertSame('ok', $this->login($user, $attested['credential_id'], $attested['credential_key']));
  }

  /**
   * Tests that a root certificate only vouches for the models it is limited to.
   */
  public function testRootsAreLimitedToTheirModels(): void {
    $user = $this->drupalCreateUser([]);
    $this->drupalLogin($user);
    $this->config('wa.settings')->set('allowed_aaguids', [self::ALLOWED_MODEL, self::OTHER_MODEL])->save();

    // A second vendor, trusted for its own model only. Its attestation
    // certificates do not name a model, as the standard allows.
    $otherVendor = $this->createCertificateAuthority('WA Test Other Vendor Root');
    $certificate = $this->createAttestationCertificate($otherVendor, NULL);
    $packed = fn (string $authData, string $clientData): string => $this->buildPackedAttestationObject($authData, $clientData, $certificate['key'], [$certificate['pem']]);
    $this->trustRoots([
      $this->vendor['pem'] => [self::ALLOWED_MODEL],
      $otherVendor['pem'] => [self::OTHER_MODEL],
    ]);

    // It cannot pass one of its authenticators off as the first vendor's.
    $result = $this->register($user, self::ALLOWED_MODEL, $packed);
    $this->assertSame(400, $result['status'], 'A root does not vouch for a model it is not limited to.');
    $result = $this->register($user, self::OTHER_MODEL, $packed);
    $this->assertSame(200, $result['status'], 'A root vouches for the model it is limited to.');

    // Without the limit it can, which is why the limit exists.
    $this->trustRoots([$this->vendor['pem'] => [self::ALLOWED_MODEL], $otherVendor['pem'] => []]);
    $result = $this->register($user, self::ALLOWED_MODEL, $packed);
    $this->assertSame(200, $result['status'], 'A root without limits vouches for every allowed model.');
    $this->assertSame(2, $this->countPasskeys($user));

    // Removing a root stops new registrations under it. Passkeys it has
    // already vouched for keep signing in.
    $this->trustRoots([$otherVendor['pem'] => [self::OTHER_MODEL]]);
    $genuine = $this->createAttestationCertificate($this->vendor, self::ALLOWED_MODEL);
    $result = $this->register($user, self::ALLOWED_MODEL, fn (string $authData, string $clientData): string => $this->buildPackedAttestationObject($authData, $clientData, $genuine['key'], [$genuine['pem']]));
    $this->assertSame(400, $result['status'], 'A removed root no longer vouches for anything.');

    // With no root left, everything is refused.
    $this->trustRoots([]);
    $result = $this->register($user, self::OTHER_MODEL, $packed);
    $this->assertSame(400, $result['status']);
    $this->assertSame(2, $this->countPasskeys($user));
  }

  /**
   * Tests "tpm" attestation with the certificate Windows Hello presents.
   *
   * Its attestation certificate has no subject and marks both its subject
   * alternative name and its extended key usage critical.
   */
  public function testTpmAttestationWithCriticalKeyUsage(): void {
    $tpmRoot = $this->createCertificateAuthority('WA Test TPM Root');
    $rogueRoot = $this->createCertificateAuthority('WA Test TPM Root');
    $attestation = $this->createTpmAttestationCertificate($tpmRoot);
    $rogue = $this->createTpmAttestationCertificate($rogueRoot);
    $this->trustRoots([$this->vendor['pem'] => [self::ALLOWED_MODEL], $tpmRoot['pem'] => [self::TPM_MODEL]]);
    $this->config('wa.settings')->set('allowed_aaguids', [self::TPM_MODEL])->save();
    // A certificate has to be older than the second it was issued in.
    sleep(1);

    $user = $this->drupalCreateUser([]);
    $this->drupalLogin($user);
    $tpm = fn (\OpenSSLAsymmetricKey $key, string $pem): callable => fn (string $authData, string $clientData, \OpenSSLAsymmetricKey $credentialKey): string => $this->buildTpmAttestationObject($authData, $clientData, $credentialKey, $key, [$pem]);

    // The same statement from a certificate authority the site does not
    // trust, and one signed by a key other than the certified one.
    $result = $this->register($user, self::TPM_MODEL, $tpm($rogue['key'], $rogue['pem']));
    $this->assertSame(400, $result['status'], 'A TPM attestation from an untrusted certificate authority is refused.');
    $result = $this->register($user, self::TPM_MODEL, $tpm($rogue['key'], $attestation['pem']));
    $this->assertSame(400, $result['status'], 'A TPM attestation signed with another key is refused.');
    $this->assertSame(0, $this->countPasskeys($user));
    $this->resetFlood();

    // The genuine one registers, is recorded as certified by an attestation
    // certificate authority, and signs in.
    $result = $this->register($user, self::TPM_MODEL, $tpm($attestation['key'], $attestation['pem']));
    $this->assertSame(200, $result['status'], 'A TPM attestation with a critical extended key usage is accepted.');
    $stored = \Drupal::database()->select('wa', 'c')
      ->fields('c', ['aaguid', 'attestation_type'])
      ->condition('credential_hash', hash('sha256', $result['credential_id']))
      ->execute()
      ->fetchAssoc();
    $this->assertSame(['aaguid' => self::TPM_MODEL, 'attestation_type' => 'attca'], $stored);

    $this->config('wa.settings')->set('attestation_policy', 'all')->save();
    $this->drupalLogout();
    $this->assertSame('ok', $this->login($user, $result['credential_id'], $result['credential_key']));
  }

  /**
   * Tests managing the trusted root certificates on the settings form.
   */
  public function testSettingsForm(): void {
    $this->config('wa.settings')->set('attestation_policy', 'none')->save();
    $this->trustRoots([]);
    $this->drupalLogin($this->drupalCreateUser(['administer passkey settings']));
    $saved = 'The configuration options have been saved.';

    $this->drupalGet('/admin/config/people/wa');
    $this->assertSession()->checkboxChecked('edit-attestation-policy-none');
    $this->assertSession()->pageTextContains('No root certificate is trusted yet.');
    $this->assertSession()->pageTextContains('0 of 0 registered passkeys have no verified attestation.');

    // Attestation cannot be required with nothing to verify it against.
    $this->submitForm(['attestation_policy' => 'new'], 'Save configuration');
    $this->assertSession()->pageTextContains('Attestation cannot be required until at least one trusted root certificate that has not expired is added.');
    $this->assertSame('none', $this->config('wa.settings')->get('attestation_policy'));

    // Only a certificate authority's own certificate becomes a trust anchor.
    $otherVendor = $this->createCertificateAuthority('WA Test Other Vendor Root');
    $leaf = $this->createAttestationCertificate($this->vendor, NULL);
    $intermediate = $this->issueCertificate($this->vendor, ['CN' => 'WA Test Intermediate'], "basicConstraints = critical,CA:TRUE\nkeyUsage = critical,keyCertSign,cRLSign");
    $this->submitForm(['attestation_roots_add' => 'Yubico FIDO Root CA'], 'Save configuration');
    $this->assertSession()->pageTextContains('Enter PEM certificates only');
    $this->submitForm(['attestation_roots_add' => $leaf['pem']], 'Save configuration');
    $this->assertSession()->pageTextContains('Certificate 1 cannot be trusted as a root: it is not the certificate of a certificate authority.');
    $this->submitForm(['attestation_roots_add' => $this->vendor['pem'] . $leaf['pem']], 'Save configuration');
    $this->assertSession()->pageTextContains('Certificate 2 cannot be trusted as a root: it is not the certificate of a certificate authority.');
    $this->assertSession()->pageTextNotContains($saved);
    $this->assertSame([], $this->storedRoots(), 'Nothing is saved when a pasted certificate is refused.');

    // An intermediate certificate is accepted, and shown for what it is. The
    // form still carries the refused choice of policy, so it is set again.
    $this->submitForm(['attestation_roots_add' => $intermediate['pem'], 'attestation_policy' => 'none'], 'Save configuration');
    $this->assertSession()->pageTextContains($saved);
    $this->assertSession()->pageTextContains('Intermediate certificate issued by WA Test Vendor Root');
    $this->submitForm(['attestation_roots[' . openssl_x509_fingerprint($intermediate['pem'], 'sha256') . '][remove]' => TRUE], 'Save configuration');
    $this->assertSame([], $this->storedRoots());

    // Two roots, one of them pasted twice, together with the policy.
    $this->submitForm([
      'attestation_roots_add' => $this->vendor['pem'] . "\n" . $otherVendor['pem'] . "\n\n" . $this->vendor['pem'],
      'attestation_policy' => 'all',
    ], 'Save configuration');
    $this->assertSession()->pageTextContains($saved);
    $this->assertSame('all', $this->config('wa.settings')->get('attestation_policy'));
    $this->assertCount(2, $this->storedRoots());
    $this->assertSame([[], []], array_column($this->storedRoots(), 'aaguids'), 'A new root vouches for every allowed authenticator.');
    $vendor = (string) openssl_x509_fingerprint($this->vendor['pem'], 'sha256');
    $other = (string) openssl_x509_fingerprint($otherVendor['pem'], 'sha256');
    $this->assertSession()->pageTextContains('WA Test Vendor Root');
    $this->assertSession()->pageTextNotContains('Intermediate certificate issued by');
    $this->assertSession()->pageTextContains('SHA-256 ' . $vendor);
    $this->assertSession()->pageTextContains('SHA-256 ' . $other);
    $this->assertSession()->fieldValueEquals('attestation_roots_add', '');

    // Limiting a root to AAGUIDs.
    $limit = "attestation_roots[$vendor][aaguids]";
    $this->submitForm([$limit => 'not-an-aaguid'], 'Save configuration');
    $this->assertSession()->pageTextContains('Invalid AAGUID(s) for WA Test Vendor Root: not-an-aaguid');
    $this->submitForm([$limit => strtoupper(self::ALLOWED_MODEL) . "\n" . self::OTHER_MODEL . "\n"], 'Save configuration');
    $this->assertSession()->pageTextContains($saved);
    $limits = array_column($this->storedRoots(), 'aaguids', 'certificate');
    $this->assertSame([self::ALLOWED_MODEL, self::OTHER_MODEL], $limits[$this->normalizePem($this->vendor['pem'])]);
    $this->assertSame([], $limits[$this->normalizePem($otherVendor['pem'])]);
    $this->assertSession()->fieldValueEquals($limit, self::ALLOWED_MODEL . "\n" . self::OTHER_MODEL);

    // Pasting a root that is already trusted leaves its limits alone.
    $this->submitForm(['attestation_roots_add' => $this->vendor['pem']], 'Save configuration');
    $this->assertCount(2, $this->storedRoots());
    $this->assertSame([self::ALLOWED_MODEL, self::OTHER_MODEL], array_column($this->storedRoots(), 'aaguids', 'certificate')[$this->normalizePem($this->vendor['pem'])]);

    // Removing one.
    $this->submitForm(["attestation_roots[$other][remove]" => TRUE], 'Save configuration');
    $this->assertSession()->pageTextContains($saved);
    $this->assertSame([$this->normalizePem($this->vendor['pem'])], array_column($this->storedRoots(), 'certificate'));
    $this->assertSession()->pageTextNotContains('SHA-256 ' . $other);

    // The last one cannot go while attestation is required.
    $this->submitForm(["attestation_roots[$vendor][remove]" => TRUE], 'Save configuration');
    $this->assertSession()->pageTextContains('Attestation cannot be required until at least one trusted root certificate');
    $this->assertCount(1, $this->storedRoots());
    $this->submitForm(["attestation_roots[$vendor][remove]" => TRUE, 'attestation_policy' => 'none'], 'Save configuration');
    $this->assertSession()->pageTextContains($saved);
    $this->assertSame([], $this->storedRoots());
    $this->assertSession()->pageTextContains('No root certificate is trusted yet.');
  }

  /**
   * Returns a certificate in the PEM form the settings form stores.
   */
  protected function normalizePem(string $pem): string {
    openssl_x509_export($pem, $normalized);
    return $normalized;
  }

  /**
   * Returns the trusted root certificates as they are stored right now.
   *
   * @return array<int, array{certificate: string, aaguids: string[]}>
   *   The "attestation_roots" setting.
   *
   * @phpstan-impure
   */
  protected function storedRoots(): array {
    return $this->config('wa.settings')->get('attestation_roots');
  }

  /**
   * Runs a registration ceremony.
   *
   * @param \Drupal\user\UserInterface $user
   *   The logged-in user.
   * @param string $claimedAaguid
   *   The AAGUID written into the authenticator data.
   * @param callable $attestation
   *   Builds the attestation object from the authenticator data, the client
   *   data JSON and the credential private key.
   * @param bool $confirmWithPassword
   *   FALSE if the session has already confirmed the user's identity.
   *
   * @return array{status: int, body: array<string, mixed>, options: array<string, mixed>, credential_id: string, credential_key: \OpenSSLAsymmetricKey}
   *   The outcome of /wa/register/verify and the credential that was offered.
   */
  protected function register(UserInterface $user, string $claimedAaguid, callable $attestation, bool $confirmWithPassword = TRUE): array {
    $csrfToken = $this->getSessionCsrfToken();
    if ($confirmWithPassword) {
      $this->drupalPostJson('/wa/register/reauth', ['method' => 'password', 'password' => $user->passRaw], ['X-CSRF-Token' => $csrfToken]);
      $this->assertSession()->statusCodeEquals(200);
    }
    $this->drupalPostJson('/wa/register/options', [], ['X-CSRF-Token' => $csrfToken]);
    $this->assertSession()->statusCodeEquals(200);
    $options = json_decode($this->getSession()->getPage()->getContent(), TRUE);

    $credential = $this->createCredentialKey();
    $credentialId = random_bytes(32);
    $authData = $this->buildAuthenticatorData((string) parse_url($this->baseUrl, PHP_URL_HOST), $claimedAaguid, $credentialId, $credential['cose']);
    $clientData = (string) json_encode([
      'type' => 'webauthn.create',
      'challenge' => $options['challenge'],
      'origin' => $this->getExpectedOrigin(),
      'crossOrigin' => FALSE,
    ]);

    $encodedId = Base64UrlSafe::encodeUnpadded($credentialId);
    $this->drupalPostJson('/wa/register/verify', [
      'id' => $encodedId,
      'rawId' => $encodedId,
      'type' => 'public-key',
      'response' => [
        'clientDataJSON' => Base64UrlSafe::encodeUnpadded($clientData),
        'attestationObject' => Base64UrlSafe::encodeUnpadded($attestation($authData, $clientData, $credential['key'])),
        'transports' => ['usb'],
      ],
    ], ['X-CSRF-Token' => $csrfToken]);
    $body = json_decode($this->getSession()->getPage()->getContent(), TRUE);

    return [
      'status' => $this->getSession()->getStatusCode(),
      'body' => is_array($body) ? $body : [],
      'options' => $options,
      'credential_id' => $credentialId,
      'credential_key' => $credential['key'],
    ];
  }

  /**
   * Runs a login ceremony.
   *
   * @param \Drupal\user\UserInterface $user
   *   The account to sign in to.
   * @param string $credentialId
   *   The raw credential ID.
   * @param \OpenSSLAsymmetricKey $credentialKey
   *   The credential private key.
   *
   * @return string
   *   The "status" of the /wa/login/verify response: 'ok' on success.
   */
  protected function login(UserInterface $user, string $credentialId, \OpenSSLAsymmetricKey $credentialKey): string {
    $origin = $this->getExpectedOrigin();
    $headers = ['Origin' => $origin, 'X-Requested-With' => 'XMLHttpRequest'];
    $this->drupalPostJson('/wa/login/options', [], $headers);
    $this->assertSession()->statusCodeEquals(200);
    $options = json_decode($this->getSession()->getPage()->getContent(), TRUE);

    $clientData = (string) json_encode([
      'type' => 'webauthn.get',
      'challenge' => $options['challenge'],
      'origin' => $origin,
      'crossOrigin' => FALSE,
    ]);
    // Flags: UP (0x01) | UV (0x04); the counter only has to increase.
    $authData = hash('sha256', (string) parse_url($this->baseUrl, PHP_URL_HOST), TRUE) . chr(0x05) . pack('N', ++$this->signCounter);
    $signature = '';
    $this->assertTrue(openssl_sign($authData . hash('sha256', $clientData, TRUE), $signature, $credentialKey, OPENSSL_ALGO_SHA256));

    $encodedId = Base64UrlSafe::encodeUnpadded($credentialId);
    $this->drupalPostJson('/wa/login/verify', [
      'id' => $encodedId,
      'rawId' => $encodedId,
      'type' => 'public-key',
      'response' => [
        'clientDataJSON' => Base64UrlSafe::encodeUnpadded($clientData),
        'authenticatorData' => Base64UrlSafe::encodeUnpadded($authData),
        'signature' => Base64UrlSafe::encodeUnpadded($signature),
        'userHandle' => Base64UrlSafe::encodeUnpadded((string) $user->id()),
      ],
    ], $headers);
    $body = json_decode($this->getSession()->getPage()->getContent(), TRUE);
    return is_array($body) && is_string($body['status'] ?? NULL) ? $body['status'] : '';
  }

  /**
   * Confirms the logged-in user's identity with one of their passkeys.
   *
   * The assertion is submitted whether or not the passkey was offered, as a
   * client is free to do.
   *
   * @param string $credentialId
   *   The raw credential ID.
   * @param \OpenSSLAsymmetricKey $credentialKey
   *   The credential private key.
   *
   * @return array{options_status: int, offered: string[], status: int|null}
   *   The status of the options request, the credential IDs it offered, and
   *   the status of the verification (NULL if no options were returned).
   */
  protected function reauthenticate(string $credentialId, \OpenSSLAsymmetricKey $credentialKey): array {
    $csrfToken = $this->getSessionCsrfToken();
    $this->drupalPostJson('/wa/register/reauth', ['method' => 'passkey_options'], ['X-CSRF-Token' => $csrfToken]);
    $optionsStatus = $this->getSession()->getStatusCode();
    $options = json_decode($this->getSession()->getPage()->getContent(), TRUE);
    if ($optionsStatus !== 200 || !is_array($options)) {
      return ['options_status' => $optionsStatus, 'offered' => [], 'status' => NULL];
    }

    $clientData = (string) json_encode([
      'type' => 'webauthn.get',
      'challenge' => $options['challenge'],
      'origin' => $this->getExpectedOrigin(),
      'crossOrigin' => FALSE,
    ]);
    // Flags: UP (0x01) | UV (0x04); the counter only has to increase.
    $authData = hash('sha256', (string) parse_url($this->baseUrl, PHP_URL_HOST), TRUE) . chr(0x05) . pack('N', ++$this->signCounter);
    $signature = '';
    $this->assertTrue(openssl_sign($authData . hash('sha256', $clientData, TRUE), $signature, $credentialKey, OPENSSL_ALGO_SHA256));

    $encodedId = Base64UrlSafe::encodeUnpadded($credentialId);
    $this->drupalPostJson('/wa/register/reauth', [
      'method' => 'passkey',
      'credential' => [
        'id' => $encodedId,
        'rawId' => $encodedId,
        'type' => 'public-key',
        'response' => [
          'clientDataJSON' => Base64UrlSafe::encodeUnpadded($clientData),
          'authenticatorData' => Base64UrlSafe::encodeUnpadded($authData),
          'signature' => Base64UrlSafe::encodeUnpadded($signature),
          'userHandle' => NULL,
        ],
      ],
    ], ['X-CSRF-Token' => $csrfToken]);

    return [
      'options_status' => $optionsStatus,
      'offered' => array_column($options['allowCredentials'] ?? [], 'id'),
      'status' => $this->getSession()->getStatusCode(),
    ];
  }

  /**
   * Asks for registration options, which needs a confirmed identity.
   *
   * @return int
   *   The HTTP status: 200 if adding a passkey is permitted.
   */
  protected function requestRegistrationOptions(): int {
    $this->drupalPostJson('/wa/register/options', [], ['X-CSRF-Token' => $this->getSessionCsrfToken()]);
    return $this->getSession()->getStatusCode();
  }

  /**
   * Starts a new session, dropping any identity confirmation in the old one.
   */
  protected function logOutAndIn(UserInterface $user): void {
    $this->drupalLogout();
    $this->drupalLogin($user);
  }

  /**
   * Counts the passkeys stored for a user.
   */
  protected function countPasskeys(UserInterface $user): int {
    return (int) \Drupal::database()->select('wa', 'c')
      ->condition('uid', $user->id())
      ->countQuery()
      ->execute()
      ->fetchField();
  }

  /**
   * Clears flood control, which throttles repeated failed registrations.
   */
  protected function resetFlood(): void {
    $database = \Drupal::database();
    if ($database->schema()->tableExists('flood')) {
      $database->truncate('flood')->execute();
    }
  }

  /**
   * Computes the expected origin (scheme://host[:port]) from $this->baseUrl.
   */
  protected function getExpectedOrigin(): string {
    $parts = parse_url($this->baseUrl);
    $origin = ($parts['scheme'] ?? 'http') . '://' . ($parts['host'] ?? 'localhost');
    if (isset($parts['port'])) {
      $origin .= ':' . $parts['port'];
    }
    return $origin;
  }

  /**
   * Performs a JSON POST request.
   *
   * @param string $path
   *   The path to post to.
   * @param array<string, mixed> $data
   *   The data to encode as the JSON body.
   * @param array<string, string> $headers
   *   Additional request headers.
   */
  protected function drupalPostJson(string $path, array $data, array $headers = []): void {
    $server = ['CONTENT_TYPE' => 'application/json'];
    foreach ($headers as $name => $value) {
      $server['HTTP_' . strtoupper(str_replace('-', '_', $name))] = $value;
    }
    $this->getSession()->getDriver()->getClient()->request('POST', $this->buildUrl($path), [], [], $server, (string) json_encode($data));
  }

  /**
   * Returns a CSRF token for the current session via /session/token.
   */
  protected function getSessionCsrfToken(): string {
    $this->drupalGet('/session/token');
    return trim($this->getSession()->getPage()->getContent());
  }

}
