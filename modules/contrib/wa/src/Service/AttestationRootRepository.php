<?php

namespace Drupal\wa\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use SpomkyLabs\Pki\CryptoEncoding\PEM;
use SpomkyLabs\Pki\X509\Certificate\Certificate;
use Webauthn\MetadataService\MetadataStatementRepository;
use Webauthn\MetadataService\Statement\MetadataStatement;
use Webauthn\MetadataService\StatusReportRepository;

/**
 * Provides the root certificates an attestation must chain to.
 *
 * The roots are the ones the site administrator has chosen to trust, stored
 * in configuration: typically the attestation root certificate that an
 * authenticator vendor publishes, or the intermediate certificate where that
 * is what the vendor publishes because its authenticators present nothing
 * above it. Nothing is downloaded. Each root may be limited to the
 * authenticator models (AAGUIDs) it is allowed to vouch for.
 *
 * The WebAuthn library asks for its trust anchors through the repository
 * interfaces of the FIDO Metadata Service, which is why this class implements
 * them. There are no status reports: removing a root, or disallowing an
 * authenticator, is how a site reacts to a vendor's compromise notice.
 */
class AttestationRootRepository implements MetadataStatementRepository, StatusReportRepository {

  /**
   * The largest number of root certificates that can be configured.
   */
  public const MAX_ROOTS = 50;

  /**
   * The pattern of an AAGUID.
   */
  public const AAGUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';

  /**
   * Constructs the repository.
   *
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   The time service.
   */
  public function __construct(
    protected ConfigFactoryInterface $configFactory,
    protected TimeInterface $time,
  ) {}

  /**
   * Returns the configured root certificates.
   *
   * @return array<string, array{certificate: string, aaguids: string[], fingerprint: string, subject: string, issuer: string, expires: int, expired: bool}>
   *   The roots keyed by SHA-256 fingerprint. Entries that are not readable
   *   certificates are left out. "aaguids" is empty for a root that may vouch
   *   for any authenticator. "issuer" is empty for a self-signed certificate.
   */
  public function getRoots(): array {
    $configured = $this->configFactory->get('wa.settings')->get('attestation_roots');
    $roots = [];
    foreach (is_array($configured) ? $configured : [] as $item) {
      $description = is_array($item) && is_string($item['certificate'] ?? NULL) ? $this->describe($item['certificate']) : NULL;
      if ($description === NULL) {
        continue;
      }
      $aaguids = array_map('strtolower', array_filter((array) ($item['aaguids'] ?? []), 'is_string'));
      $roots[$description['fingerprint']] = [
        'certificate' => $description['certificate'],
        'aaguids' => array_values(array_unique(array_filter($aaguids, static fn (string $aaguid): bool => preg_match(self::AAGUID_PATTERN, $aaguid) === 1))),
        'fingerprint' => $description['fingerprint'],
        'subject' => $description['subject'],
        'issuer' => $description['self_signed'] ? '' : $description['issuer'],
        'expires' => $description['expires'],
        'expired' => $description['expires'] <= $this->time->getCurrentTime(),
      ];
    }
    ksort($roots);
    return $roots;
  }

  /**
   * Whether at least one configured root certificate can still be used.
   */
  public function hasUsableRoots(): bool {
    foreach ($this->getRoots() as $root) {
      if (!$root['expired']) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Reads a certificate.
   *
   * @param string $pem
   *   A PEM certificate.
   *
   * @return array{certificate: string, fingerprint: string, subject: string, issuer: string, expires: int, valid_from: int, is_ca: bool, self_signed: bool}|null
   *   The certificate in canonical PEM form with what the settings form and
   *   the checks need to know about it, or NULL if it cannot be read.
   */
  public function describe(string $pem): ?array {
    // OpenSSL raises a warning for text that is not a certificate, so only
    // hand it what the PKI library used for validation can read as well.
    try {
      Certificate::fromPEM(PEM::fromString($pem));
    }
    catch (\Throwable $e) {
      return NULL;
    }
    try {
      $certificate = openssl_x509_read($pem);
      $parsed = $certificate === FALSE ? FALSE : openssl_x509_parse($certificate);
      $fingerprint = $certificate === FALSE ? FALSE : openssl_x509_fingerprint($certificate, 'sha256');
      if ($certificate === FALSE || !is_array($parsed) || !is_string($fingerprint) || !openssl_x509_export($certificate, $canonical)) {
        return NULL;
      }
      $publicKey = openssl_pkey_get_public($certificate);
      $name = static function (mixed $fields): string {
        $commonName = is_array($fields) ? ($fields['CN'] ?? NULL) : NULL;
        if (is_string($commonName) && $commonName !== '') {
          return $commonName;
        }
        return implode(', ', array_filter(is_array($fields) ? $fields : [], 'is_string'));
      };
      return [
        'certificate' => $canonical,
        'fingerprint' => $fingerprint,
        'subject' => $name($parsed['subject'] ?? NULL),
        'issuer' => $name($parsed['issuer'] ?? NULL),
        'expires' => (int) ($parsed['validTo_time_t'] ?? 0),
        'valid_from' => (int) ($parsed['validFrom_time_t'] ?? 0),
        'is_ca' => str_contains((string) ($parsed['extensions']['basicConstraints'] ?? ''), 'CA:TRUE'),
        'self_signed' => ($parsed['subject'] ?? NULL) === ($parsed['issuer'] ?? [])
        && $publicKey !== FALSE
        && openssl_x509_verify($certificate, $publicKey) === 1,
      ];
    }
    finally {
      // Keep OpenSSL's error queue from leaking into unrelated calls.
      do {
        $error = openssl_error_string();
      } while ($error !== FALSE);
    }
  }

  /**
   * Says why a certificate cannot be trusted as an attestation root.
   *
   * Only the certificate of a certificate authority is accepted, so that an
   * end-entity certificate pasted by mistake does not become a trust anchor.
   * It does not have to be self-signed: some vendors publish an intermediate
   * certificate as the one to trust.
   *
   * @param string $pem
   *   A PEM certificate.
   *
   * @return string|null
   *   NULL if the certificate can be used; otherwise one of 'unreadable',
   *   'not_ca', 'not_yet_valid' or 'expired'.
   */
  public function unusableReason(string $pem): ?string {
    $description = $this->describe($pem);
    $now = $this->time->getCurrentTime();
    return match (TRUE) {
      $description === NULL => 'unreadable',
      !$description['is_ca'] => 'not_ca',
      $description['valid_from'] > $now => 'not_yet_valid',
      $description['expires'] <= $now => 'expired',
      default => NULL,
    };
  }

  /**
   * Splits pasted text into PEM certificates.
   *
   * @param string $text
   *   Text holding any number of PEM certificates.
   *
   * @return string[]|null
   *   The PEM blocks in the order given, or NULL if the text holds anything
   *   other than certificates and white space.
   */
  public static function splitCertificates(string $text): ?array {
    $pattern = '/-----BEGIN CERTIFICATE-----[A-Za-z0-9+\/=\s]+?-----END CERTIFICATE-----/';
    preg_match_all($pattern, $text, $matches);
    if (trim((string) preg_replace($pattern, '', $text)) !== '') {
      return NULL;
    }
    return $matches[0];
  }

  /**
   * {@inheritdoc}
   *
   * @return \Webauthn\MetadataService\Statement\MetadataStatement|null
   *   The trust anchors for the authenticator model, or NULL if no usable
   *   root certificate may vouch for it, in which case the library refuses
   *   the attestation.
   */
  // phpcs:ignore Drupal.NamingConventions.ValidFunctionName.ScopeNotCamelCaps -- Name set by the library interface.
  public function findOneByAAGUID(string $aaguid): ?MetadataStatement {
    $aaguid = strtolower($aaguid);
    $anchors = [];
    foreach ($this->getRoots() as $root) {
      if ($root['expired'] || ($root['aaguids'] !== [] && !in_array($aaguid, $root['aaguids'], TRUE))) {
        continue;
      }
      // The library takes the certificates as base64-encoded DER.
      $anchors[] = (string) preg_replace('/-----(BEGIN|END) CERTIFICATE-----|\s+/', '', $root['certificate']);
    }
    if ($anchors === []) {
      return NULL;
    }
    // Only the trust anchors matter here; the remaining mandatory constructor
    // arguments are placeholders. Every attestation type that comes with a
    // certificate chain is accepted, since the chain is what is verified.
    return MetadataStatement::create(
      description: 'Trusted attestation root certificates',
      authenticatorVersion: 0,
      protocolFamily: 'fido2',
      schema: 3,
      upv: [],
      authenticationAlgorithms: [],
      publicKeyAlgAndEncodings: [],
      attestationTypes: [
        MetadataStatement::ATTESTATION_BASIC_FULL,
        MetadataStatement::ATTESTATION_ATTCA,
        MetadataStatement::ATTESTATION_ANONCA,
      ],
      userVerificationDetails: NULL,
      matcherProtection: [],
      tcDisplay: [],
      attestationRootCertificates: $anchors,
      aaguid: $aaguid,
    );
  }

  /**
   * {@inheritdoc}
   *
   * @return \Webauthn\MetadataService\Statement\StatusReport[]
   *   Always empty: the site does not track status reports.
   */
  // phpcs:ignore Drupal.NamingConventions.ValidFunctionName.ScopeNotCamelCaps -- Name set by the library interface.
  public function findStatusReportsByAAGUID(string $aaguid): array {
    return [];
  }

}
