<?php

namespace Drupal\wa\Form;

use Drupal\user\RoleInterface;
use Drupal\user\Entity\Role;
use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\wa\Service\AttestationRootRepository;
use Drupal\wa\Service\WebAuthnService;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Settings form for WA module.
 */
class PasskeySettingsForm extends ConfigFormBase {

  /**
   * The canonical lower-case form of an AAGUID.
   */
  protected const AAGUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';

  /**
   * The labeler service.
   *
   * @var \Drupal\wa\Service\PasskeyLabeler
   */
  protected $passkeyLabeler;

  /**
   * The module handler.
   *
   * @var \Drupal\Core\Extension\ModuleHandlerInterface
   */
  protected $moduleHandler;

  /**
   * The trusted attestation root certificates.
   *
   * @var \Drupal\wa\Service\AttestationRootRepository
   */
  protected $attestationRoots;

  /**
   * The database connection.
   *
   * @var \Drupal\Core\Database\Connection
   */
  protected $database;

  /**
   * The date formatter.
   *
   * @var \Drupal\Core\Datetime\DateFormatterInterface
   */
  protected $dateFormatter;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    /** @var static $instance */
    $instance = parent::create($container);
    $instance->passkeyLabeler = $container->get('wa.passkey_labeler');
    $instance->moduleHandler = $container->get('module_handler');
    $instance->attestationRoots = $container->get('wa.attestation_roots');
    $instance->database = $container->get('database');
    $instance->dateFormatter = $container->get('date.formatter');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'wa_settings_form';
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string>
   *   An array of configuration object names.
   */
  protected function getEditableConfigNames(): array {
    return ['wa.settings'];
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   An associative array containing the structure of the form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The current state of the form.
   *
   * @return array<string, mixed>
   *   The form structure.
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $config = $this->config('wa.settings');
    $allowed = $config->get('allowed_aaguids') ?? [];
    $customLabels = array_change_key_case($config->get('custom_aaguid_labels') ?? [], CASE_LOWER);
    $enablePasskeyLogin = (bool) ($config->get('enable_passkey_login') ?? FALSE);
    $allowedRoles = $config->get('allowed_roles') ?? [];
    $notificationSubject = $config->get('passkey_add_notification_subject') ?? 'Security Alert: A new passkey was added to your account';
    $notificationBody = $config->get('passkey_add_notification_body') ?? "Dear [user:name],\n\nA new passkey has been added to your account. The authenticator used was [wa:key:authenticator].\n\nIf you did not perform this action, please contact the site administrator immediately.";
    $loginFieldsetTitle = $config->get('login_fieldset_title') ?? $this->t('Other sign in options');
    $loginFieldsetDescription = $config->get('login_fieldset_description') ?? '';

    $allowed = array_map('strtolower', array_filter(is_array($allowed) ? $allowed : [], 'is_string'));

    // Built-in provider options keyed by AAGUID.
    $providerOptions = $this->passkeyLabeler->getBuiltInProviderOptions();
    $knownAaguids = array_keys($providerOptions);
    $allowedKnown = array_values(array_intersect($allowed, $knownAaguids));

    // Authenticators the site added itself: every allowed AAGUID that is not
    // built in, plus any that only has a label (for example after a config
    // import). Each is offered as a tick box so its state is visible.
    $customAaguids = array_unique(array_merge(
      array_diff($allowed, $knownAaguids),
      array_diff(array_map('strval', array_keys($customLabels)), $knownAaguids)
    ));
    sort($customAaguids);
    $customOptions = [];
    foreach ($customAaguids as $aaguid) {
      if (preg_match(self::AAGUID_PATTERN, $aaguid) !== 1) {
        continue;
      }
      $label = is_string($customLabels[$aaguid] ?? NULL) ? $customLabels[$aaguid] : '';
      // The label is site-entered text: t() escapes it for display.
      $customOptions[$aaguid] = $label !== ''
        ? $this->t('@label (@aaguid)', ['@label' => $label, '@aaguid' => $aaguid])
        : $this->t('@aaguid (no label)', ['@aaguid' => $aaguid]);
    }

    $form['enable_passkey_login'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Enable Passkey Login'),
      '#default_value' => $enablePasskeyLogin,
      '#description' => $this->t('If unchecked, the "Sign in with Passkey" button will be hidden and login/registration endpoints will be disabled.'),
    ];

    $roles = Role::loadMultiple();
    $roleOptions = [];
    foreach ($roles as $role) {
      // Filter out anonymous.
      if ($role->id() !== RoleInterface::ANONYMOUS_ID) {
        $roleOptions[$role->id()] = $role->label();
      }
    }

    $form['allowed_roles'] = [
      '#type' => 'checkboxes',
      '#title' => $this->t('Allowed Roles'),
      '#options' => $roleOptions,
      '#default_value' => $allowedRoles,
      '#description' => $this->t('Select which user roles are allowed to use passkeys. If no roles are selected, no one can use passkeys.'),
    ];

    $form['allow_any_authenticator'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Allow any authenticator'),
      '#default_value' => $this->passkeyLabeler->isAnyAuthenticatorAllowed(),
      '#description' => $this->t('Accept every passkey authenticator, including password managers and security keys that this module does not list. Untick to choose which authenticators are allowed; your choices are kept while this is ticked. If authenticator attestation is required under Security Options, an authenticator must still pass that check.'),
    ];

    // The lists only apply while not every authenticator is accepted. They
    // stay in the form, so their stored values survive a save.
    $restricted = [
      'visible' => [
        ':input[name="allow_any_authenticator"]' => ['checked' => FALSE],
      ],
    ];

    $form['allowed_known'] = [
      '#type' => 'checkboxes',
      '#title' => $this->t('Allowed authenticators'),
      '#options' => $providerOptions,
      '#default_value' => $allowedKnown,
      '#description' => $this->t('Select which known authenticators (by self-reported AAGUID) you allow for registration and login. Note: because attestation is set to "none", AAGUID values are self-reported by clients and act as a labelling/UX filter rather than cryptographic hardware enforcement.'),
      '#states' => $restricted,
    ];

    if ($customOptions) {
      $form['custom_authenticators'] = [
        '#type' => 'checkboxes',
        '#title' => $this->t('Additional allowed authenticators'),
        '#options' => $customOptions,
        '#default_value' => array_values(array_intersect($allowed, array_keys($customOptions))),
        '#description' => $this->t('Authenticators added to this site. A ticked authenticator is allowed. Untick one and save to remove it from this list.'),
        '#states' => $restricted,
      ];
    }

    $form['allowed_custom'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Additional AAGUIDs'),
      '#default_value' => '',
      '#description' => $this->t('To allow an authenticator that is not listed above, enter its AAGUID, one per line (lowercase, hex with dashes). Optionally add a label after a pipe, e.g. 12345678-1234-1234-1234-1234567890ab|My Authenticator. After saving, it appears above as a ticked box. To change a label, enter the AAGUID again with the new label.'),
      '#states' => $restricted,
    ];

    $form['login_display'] = [
      '#type' => 'details',
      '#title' => $this->t('Login Form Display'),
      '#open' => TRUE,
    ];

    $form['login_display']['login_fieldset_title'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Login Fieldset Title'),
      '#default_value' => $loginFieldsetTitle,
      '#description' => $this->t('The title of the fieldset containing the login button.'),
    ];

    $form['login_display']['login_fieldset_description'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Login Fieldset Description'),
      '#default_value' => $loginFieldsetDescription,
      '#description' => $this->t('The description displayed within the fieldset.'),
    ];

    $form['security_options'] = [
      '#type' => 'details',
      '#title' => $this->t('Security Options'),
      '#description' => $this->t('Configure advanced security settings for passkey authentication.'),
      '#open' => FALSE,
    ];

    $form['security_options']['user_verification'] = [
      '#type' => 'radios',
      '#title' => $this->t('User Verification Requirement'),
      '#default_value' => $config->get('user_verification') ?? 'required',
      '#options' => [
        'required' => $this->t('Required (Enforces PIN/Biometrics for registration and login)'),
        'preferred' => $this->t('Preferred (Allows user presence only — possession-only login)'),
      ],
      '#description' => $this->t('Choose "Required" (recommended) so passkey login provides multi-factor verification (possession + PIN/biometric) at both registration and login. "Preferred" allows possession-only login and bypasses any TFA attached only to the password login form.'),
      '#required' => TRUE,
    ];

    $residentKeyDefault = $config->get('resident_key') ?? 'required';
    if ($residentKeyDefault === 'discouraged') {
      $residentKeyDefault = 'preferred';
    }
    $form['security_options']['resident_key'] = [
      '#type' => 'radios',
      '#title' => $this->t('Resident Key Requirement'),
      '#default_value' => $residentKeyDefault,
      '#options' => [
        'required' => $this->t('Required (Force discoverable passkey — recommended for usernameless login)'),
        'preferred' => $this->t('Preferred (Attempt to create a discoverable passkey)'),
      ],
      '#description' => $this->t('Controls whether the authenticator must create a client-side discoverable credential (resident key). Usernameless passkey login requires a discoverable credential.'),
      '#required' => TRUE,
    ];

    $form['security_options']['enforce_user_handle'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Enforce User Handle Validation'),
      '#default_value' => (bool) ($config->get('enforce_user_handle') ?? FALSE),
      '#description' => $this->t('If checked, login requests must include the User Handle (User ID) from the authenticator. This hardens security but may block older keys or non-resident credentials.'),
    ];

    $form['security_options']['revoke_on_password_change'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Revoke passkeys on password change or reset'),
      '#default_value' => (bool) ($config->get('revoke_on_password_change') ?? TRUE),
      '#description' => $this->t('When checked, submitting a new password on the user edit or password-reset forms (including custom user form modes) automatically removes stored passkeys. Out-of-band password changes via Drush, REST/JSON:API, standalone contrib password forms, or programmatic entity saves are not affected.'),
    ];

    $form['security_options']['attestation_policy'] = [
      '#type' => 'radios',
      '#title' => $this->t('Authenticator attestation'),
      '#default_value' => WebAuthnService::normalizeAttestationPolicy($config->get('attestation_policy')),
      '#options' => [
        WebAuthnService::ATTESTATION_POLICY_NONE => $this->t('Not required (the allowed authenticators list is a self-reported label that a user can spoof)'),
        WebAuthnService::ATTESTATION_POLICY_NEW => $this->t('Required for new passkeys (existing passkeys keep working)'),
        WebAuthnService::ATTESTATION_POLICY_ALL => $this->t('Required for all passkeys (passkeys registered without verified attestation can no longer sign in)'),
      ],
      '#description' => $this->t('When required, a passkey can only be registered if its authenticator proves its make and model with an attestation that chains to one of the trusted root certificates below. This makes the allowed authenticators list enforceable for the vendors whose root certificates you trust. Synced passkey providers such as iCloud Keychain, Google Password Manager and most password managers do not provide attestation and will be refused. Nothing is downloaded and revocations are not tracked: if a vendor reports a compromise, remove its root certificate or disallow the affected authenticators.'),
      '#required' => TRUE,
    ];
    $form['security_options']['attestation_status'] = [
      '#type' => 'item',
      '#title' => $this->t('Attestation status'),
      '#markup' => $this->buildAttestationStatus(),
    ];

    // Each trusted root is listed with what identifies it, so that a wrong
    // certificate is noticed, and can be limited to the authenticators it
    // may vouch for.
    $form['security_options']['attestation_roots'] = [
      '#type' => 'table',
      '#caption' => $this->t('Trusted attestation root certificates'),
      '#header' => [
        $this->t('Certificate'),
        $this->t('Expires'),
        $this->t('May vouch for'),
        $this->t('Remove'),
      ],
      '#empty' => $this->t('No root certificate is trusted yet.'),
    ];
    foreach ($this->attestationRoots->getRoots() as $fingerprint => $root) {
      $expires = $this->dateFormatter->format($root['expires'], 'custom', 'Y-m-d');
      $form['security_options']['attestation_roots'][$fingerprint] = [
        'certificate' => [
          '#type' => 'inline_template',
          '#template' => '{{ subject }}{% if issued %}<br><small>{{ issued }}</small>{% endif %}<br><small>SHA-256 {{ fingerprint }}</small>',
          '#context' => [
            'subject' => $root['subject'],
            'issued' => $root['issuer'] === '' ? '' : $this->t('Intermediate certificate issued by @issuer', ['@issuer' => $root['issuer']]),
            'fingerprint' => $fingerprint,
          ],
        ],
        'expires' => [
          '#plain_text' => $root['expired'] ? $this->t('@date (expired, no longer used)', ['@date' => $expires]) : $expires,
        ],
        'aaguids' => [
          '#type' => 'textarea',
          '#title' => $this->t('AAGUIDs that @subject may vouch for', ['@subject' => $root['subject']]),
          '#title_display' => 'invisible',
          '#rows' => 2,
          '#default_value' => implode("\n", $root['aaguids']),
          '#description' => $this->t('One AAGUID per line. Leave empty for every allowed authenticator.'),
        ],
        'remove' => [
          '#type' => 'checkbox',
          '#title' => $this->t('Remove @subject', ['@subject' => $root['subject']]),
          '#title_display' => 'invisible',
        ],
      ];
    }
    $form['security_options']['attestation_roots_add'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Add trusted root certificates'),
      '#default_value' => '',
      '#description' => $this->t("Paste the attestation root certificate(s) published by the vendors whose authenticators you accept, in PEM format (for example Yubico's FIDO root CA). Only the certificate of a certificate authority is accepted: a vendor's root certificate, or an intermediate certificate where that is what the vendor publishes. After saving, each certificate is listed above, where you can limit it to the AAGUIDs of that vendor: when you trust more than one vendor, do so, or any of them can vouch for the others' authenticators."),
    ];

    $form['notification_options'] = [
      '#type' => 'details',
      '#title' => $this->t('Notification Options'),
      '#description' => $this->t('Configure email notifications sent to users.'),
      '#open' => FALSE,
    ];

    $form['notification_options']['passkey_add_notification_subject'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Passkey Added Notification Subject'),
      '#default_value' => $notificationSubject,
      '#description' => $this->t('Subject of the email sent when a new passkey is added.'),
    ];

    $form['notification_options']['passkey_add_notification_body'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Passkey Added Notification Body'),
      '#default_value' => $notificationBody,
      '#description' => $this->t('Body of the email sent when a new passkey is added. Supports tokens like [user:name] and [wa:key:authenticator].'),
    ];

    if ($this->moduleHandler->moduleExists('token')) {
      $form['notification_options']['token_tree'] = [
        '#theme' => 'token_tree_link',
        '#token_types' => ['user', 'wa'],
        '#global_types' => TRUE,
        '#click_insert' => TRUE,
      ];
    }

    return parent::buildForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   *
   * @param array<mixed> $form
   *   An associative array containing the structure of the form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The current state of the form.
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    parent::validateForm($form, $form_state);

    $this->validateAttestationRoots($form_state);

    $customRaw = $form_state->getValue('allowed_custom') ?? '';
    $customLines = array_map('trim', preg_split('/\r\n|\r|\n/', $customRaw));
    $customLines = array_filter($customLines, static function ($value) {
      return $value !== '';
    });

    $invalid = [];
    $builtIn = [];
    $parsedCustom = [];
    $builtInOptions = $this->passkeyLabeler->getBuiltInProviderOptions();
    foreach ($customLines as $line) {
      [$aaguid, $label] = array_pad(explode('|', $line, 2), 2, '');
      $aaguid = strtolower(trim($aaguid));
      $label = trim($label);

      if (!preg_match(self::AAGUID_PATTERN, $aaguid)) {
        $invalid[] = $line;
        continue;
      }
      // Built-in authenticators already have a tick box and a fixed label.
      // Accepting them here would store a second, conflicting label.
      if (isset($builtInOptions[$aaguid])) {
        $builtIn[] = $aaguid;
        continue;
      }

      $parsedCustom[] = ['aaguid' => $aaguid, 'label' => $label];
    }

    if (!empty($invalid)) {
      $form_state->setErrorByName('allowed_custom', $this->t('Invalid AAGUID(s): @list', ['@list' => implode(', ', $invalid)]));
    }
    elseif (!empty($builtIn)) {
      $form_state->setErrorByName('allowed_custom', $this->t('These AAGUIDs are already listed under "Allowed authenticators". Select them there instead: @list', ['@list' => implode(', ', $builtIn)]));
    }
    else {
      $form_state->setValue('parsed_custom', $parsedCustom);
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $allowedKnown = array_filter($form_state->getValue('allowed_known') ?? []);
    $allowedRoles = array_filter($form_state->getValue('allowed_roles') ?? []);
    $enablePasskeyLogin = (bool) $form_state->getValue('enable_passkey_login');
    $allowAnyAuthenticator = (bool) $form_state->getValue('allow_any_authenticator');
    $enforceUserHandle = (bool) $form_state->getValue('enforce_user_handle');
    $revokeOnPasswordChange = (bool) $form_state->getValue('revoke_on_password_change');
    $userVerification = $form_state->getValue('user_verification');
    $residentKey = $form_state->getValue('resident_key');
    $attestationPolicy = $form_state->getValue('attestation_policy');
    $notificationSubject = $form_state->getValue('passkey_add_notification_subject');
    $notificationBody = $form_state->getValue('passkey_add_notification_body');
    $loginFieldsetTitle = $form_state->getValue('login_fieldset_title');
    $loginFieldsetDescription = $form_state->getValue('login_fieldset_description');

    $parsedCustom = $form_state->getValue('parsed_custom') ?? [];
    // Ticked custom authenticators, keyed and valued by AAGUID.
    $tickedCustom = array_filter($form_state->getValue('custom_authenticators') ?? []);

    $customAaguids = array_map(static function ($item) {
      return $item['aaguid'];
    }, $parsedCustom);

    $merged = array_merge($allowedKnown, $tickedCustom, $customAaguids);
    $merged = array_map(static function ($value) {
      return strtolower($value);
    }, $merged);
    $merged = array_values(array_unique(array_filter($merged, static function ($value) {
      return $value !== '';
    })));

    // Custom authenticators are shown as tick boxes, which cannot carry their
    // labels back, so the label of each one that is still ticked is kept from
    // the stored configuration. A label entered in the textarea replaces it.
    $storedLabels = $this->config('wa.settings')->get('custom_aaguid_labels');
    $storedLabels = array_change_key_case(is_array($storedLabels) ? $storedLabels : [], CASE_LOWER);
    $customLabels = array_filter(
      array_intersect_key($storedLabels, array_change_key_case($tickedCustom, CASE_LOWER)),
      static fn ($label): bool => is_string($label) && $label !== ''
    );
    foreach ($parsedCustom as $pair) {
      if ($pair['label'] !== '') {
        $customLabels[$pair['aaguid']] = $pair['label'];
      }
    }

    $this->configFactory->getEditable('wa.settings')
      ->set('allow_any_authenticator', $allowAnyAuthenticator)
      ->set('allowed_aaguids', $merged)
      ->set('custom_aaguid_labels', $customLabels)
      ->set('enable_passkey_login', $enablePasskeyLogin)
      ->set('enforce_user_handle', $enforceUserHandle)
      ->set('revoke_on_password_change', $revokeOnPasswordChange)
      ->set('user_verification', $userVerification)
      ->set('resident_key', $residentKey)
      ->set('attestation_policy', $attestationPolicy)
      ->set('attestation_roots', $form_state->getValue('parsed_attestation_roots') ?? [])
      ->set('allowed_roles', $allowedRoles)
      ->set('passkey_add_notification_subject', $notificationSubject)
      ->set('passkey_add_notification_body', $notificationBody)
      ->set('login_fieldset_title', $loginFieldsetTitle)
      ->set('login_fieldset_description', $loginFieldsetDescription)
      ->save();

    parent::submitForm($form, $form_state);
  }

  /**
   * Validates the trusted attestation root certificates.
   *
   * Stores the resulting list in the "parsed_attestation_roots" form value.
   *
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The current state of the form.
   */
  protected function validateAttestationRoots(FormStateInterface $form_state): void {
    $roots = [];

    // The certificates already trusted, with their limits as edited.
    $rows = $form_state->getValue('attestation_roots');
    foreach ($this->attestationRoots->getRoots() as $fingerprint => $root) {
      $row = is_array($rows) && is_array($rows[$fingerprint] ?? NULL) ? $rows[$fingerprint] : [];
      if (!empty($row['remove'])) {
        continue;
      }
      $lines = preg_split('/\s+/', strtolower(trim((string) ($row['aaguids'] ?? ''))), -1, PREG_SPLIT_NO_EMPTY) ?: [];
      $invalid = array_filter($lines, static fn (string $line): bool => preg_match(self::AAGUID_PATTERN, $line) !== 1);
      if ($invalid) {
        $form_state->setErrorByName('attestation_roots][' . $fingerprint . '][aaguids', $this->t('Invalid AAGUID(s) for @subject: @list', [
          '@subject' => $root['subject'],
          '@list' => implode(', ', $invalid),
        ]));
      }
      $roots[$fingerprint] = ['certificate' => $root['certificate'], 'aaguids' => array_values(array_unique($lines))];
    }

    // The certificates being added.
    $pasted = AttestationRootRepository::splitCertificates((string) $form_state->getValue('attestation_roots_add'));
    if ($pasted === NULL) {
      $form_state->setErrorByName('attestation_roots_add', $this->t('Enter PEM certificates only: each starts with "-----BEGIN CERTIFICATE-----" and ends with "-----END CERTIFICATE-----".'));
      $pasted = [];
    }
    $reasons = [
      'unreadable' => $this->t('it cannot be read as a certificate'),
      'not_ca' => $this->t('it is not the certificate of a certificate authority'),
      'not_yet_valid' => $this->t('it is not valid yet'),
      'expired' => $this->t('it has expired'),
    ];
    foreach ($pasted as $position => $pem) {
      $reason = $this->attestationRoots->unusableReason($pem);
      $description = $reason === NULL ? $this->attestationRoots->describe($pem) : NULL;
      if ($description === NULL) {
        $form_state->setErrorByName('attestation_roots_add', $this->t('Certificate @position cannot be trusted as a root: @reason.', [
          '@position' => $position + 1,
          '@reason' => $reasons[$reason ?? 'unreadable'],
        ]));
        continue;
      }
      // A certificate that is already trusted keeps its limits.
      $roots[$description['fingerprint']] ??= ['certificate' => $description['certificate'], 'aaguids' => []];
    }

    if (count($roots) > AttestationRootRepository::MAX_ROOTS) {
      $form_state->setErrorByName('attestation_roots_add', $this->t('No more than @max root certificates can be trusted.', ['@max' => AttestationRootRepository::MAX_ROOTS]));
    }

    // Requiring attestation with nothing to verify it against would refuse
    // every registration.
    $usable = array_filter($roots, fn (array $root): bool => $this->attestationRoots->unusableReason($root['certificate']) === NULL);
    if ($form_state->getValue('attestation_policy') !== WebAuthnService::ATTESTATION_POLICY_NONE && !$usable) {
      $form_state->setErrorByName('attestation_policy', $this->t('Attestation cannot be required until at least one trusted root certificate that has not expired is added.'));
    }

    ksort($roots);
    $form_state->setValue('parsed_attestation_roots', array_values($roots));
  }

  /**
   * Counts the registered passkeys that have no verified attestation.
   *
   * @return \Drupal\Core\StringTranslation\TranslatableMarkup
   *   The status sentence.
   */
  protected function buildAttestationStatus(): TranslatableMarkup {
    $total = (int) $this->database->select('wa', 'c')->countQuery()->execute()->fetchField();
    $verified = (int) $this->database->select('wa', 'c')
      ->condition('attestation_type', ['basic', 'attca', 'anonca'], 'IN')
      ->countQuery()
      ->execute()
      ->fetchField();
    return $this->formatPlural(
      $total - $verified,
      '1 of @total registered passkeys has no verified attestation.',
      '@count of @total registered passkeys have no verified attestation.',
      ['@total' => $total]
    );
  }

}
