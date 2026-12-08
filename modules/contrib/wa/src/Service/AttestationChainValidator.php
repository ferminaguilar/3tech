<?php

namespace Drupal\wa\Service;

use Drupal\Component\Datetime\TimeInterface;
use SpomkyLabs\Pki\CryptoEncoding\PEM;
use SpomkyLabs\Pki\X509\Certificate\Certificate;
use SpomkyLabs\Pki\X509\CertificationPath\CertificationPath;
use SpomkyLabs\Pki\X509\CertificationPath\PathValidation\PathValidationConfig;
use Webauthn\MetadataService\CertificateChain\CertificateChainValidator;

/**
 * Validates that a certificate chain leads to a trusted root certificate.
 *
 * This performs RFC 5280 path validation (signatures, names, validity period,
 * basic constraints) with the PKI library that web-auth/webauthn-lib already
 * depends on. It deliberately makes no outbound requests, so certificate
 * revocation lists are not consulted: a site reacts to a vendor's compromise
 * notice by removing the root certificate or disallowing the authenticators.
 *
 * Extended key usage is not part of path validation, and the library refuses
 * a critical extension it does not process. TPM attestation certificates, as
 * issued for Windows Hello, carry a critical extended key usage, so that
 * extension is processed here: a certificate of the validated path that
 * critically restricts its key purposes must include one that covers
 * attestation. Certificates presented above the trust anchor are not part of
 * that path and are not looked at.
 */
class AttestationChainValidator implements CertificateChainValidator {

  /**
   * The longest chain, in certificates, that is accepted for validation.
   */
  protected const MAX_CHAIN_LENGTH = 6;

  /**
   * The maximum certification path length.
   */
  protected const MAX_PATH_LENGTH = 5;

  /**
   * The extended key usage certificate extension.
   */
  protected const OID_EXTENDED_KEY_USAGE = '2.5.29.37';

  /**
   * Key purposes that cover attesting an authenticator.
   *
   * These are tcg-kp-AIKCertificate, which the "tpm" attestation format
   * requires of its attestation certificate, and anyExtendedKeyUsage. The
   * other attestation formats define no key purpose of their own.
   */
  protected const ATTESTATION_KEY_PURPOSES = ['2.23.133.8.3', '2.5.29.37.0'];

  /**
   * The time service.
   *
   * @var \Drupal\Component\Datetime\TimeInterface
   */
  protected $time;

  /**
   * Constructs the validator.
   *
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   The time service.
   */
  public function __construct(TimeInterface $time) {
    $this->time = $time;
  }

  /**
   * {@inheritdoc}
   *
   * @param string[] $untrustedCertificates
   *   PEM certificates, end-entity certificate first, each followed by its
   *   issuer.
   * @param string[] $trustedCertificates
   *   PEM trust anchors. The chain must validate against at least one.
   *
   * @throws \RuntimeException
   *   If the chain does not lead to any of the trusted certificates.
   */
  public function check(array $untrustedCertificates, array $trustedCertificates): void {
    $count = count($untrustedCertificates);
    if ($count === 0 || $count > self::MAX_CHAIN_LENGTH) {
      throw new \RuntimeException('The certificate chain is empty or too long.');
    }
    if (!static::isLibrarySupported()) {
      throw new \RuntimeException('Attestation certificates cannot be validated: spomky-labs/pki-framework 1.6.2 or later is required.');
    }
    try {
      // Topmost certificate first, end-entity certificate last.
      $chain = array_map(
        static fn (string $pem): Certificate => Certificate::fromPEM(PEM::fromString($pem)),
        array_reverse(array_values($untrustedCertificates))
      );
    }
    catch (\Throwable $e) {
      throw new \RuntimeException('The certificate chain cannot be read.');
    }

    $restricted = FALSE;
    foreach ($trustedCertificates as $trustedCertificate) {
      $path = $this->findPathTo($chain, $trustedCertificate);
      if ($path === NULL) {
        continue;
      }
      // Only the certificates of the validated path count. An authenticator
      // may present others above the trust anchor, and what those restrict
      // themselves to has no bearing on the path.
      if ($this->keyPurposesCoverAttestation($path)) {
        return;
      }
      $restricted = TRUE;
    }
    if ($restricted) {
      throw new \RuntimeException('A certificate in the chain is restricted to key purposes that do not cover attestation.');
    }
    throw new \RuntimeException('The certificate chain does not lead to a trusted root certificate.');
  }

  /**
   * Checks that the installed PKI library can be trusted with validation.
   *
   * Releases before 1.6.2 have published flaws in certification path
   * validation: among others they ignore critical extensions and name
   * constraints. composer.json requires a later release, but code can reach a
   * site without Composer resolving it, so the validator refuses to run on
   * one rather than accept chains it cannot check.
   *
   * @return bool
   *   TRUE if the library is recent enough.
   */
  public static function isLibrarySupported(): bool {
    // The method arrived with the release that fixed path validation.
    return (new \ReflectionClass(PathValidationConfig::class))->hasMethod('withAdditionalCriticalExtensions');
  }

  /**
   * Finds the certification path from a trust anchor to the end entity.
   *
   * @param \SpomkyLabs\Pki\X509\Certificate\Certificate[] $chain
   *   The presented certificates, topmost first, end-entity certificate last.
   * @param string $trustedCertificate
   *   The PEM trust anchor.
   *
   * @return \SpomkyLabs\Pki\X509\Certificate\Certificate[]|null
   *   The certificates of the valid path, which the anchor is not part of,
   *   or NULL if no valid path from the anchor to the end-entity certificate
   *   exists.
   */
  protected function findPathTo(array $chain, string $trustedCertificate): ?array {
    try {
      $anchor = Certificate::fromPEM(PEM::fromString($trustedCertificate));
    }
    catch (\Throwable $e) {
      return NULL;
    }

    $now = (new \DateTimeImmutable('@' . $this->time->getCurrentTime()));
    $config = PathValidationConfig::create($now, self::MAX_PATH_LENGTH)->withTrustAnchor($anchor);
    // The library refuses a critical extension it does not process unless the
    // caller declares that it processes it itself, which check() does for
    // extended key usage with keyPurposesCoverAttestation().
    $config = $config->withAdditionalCriticalExtensions(self::OID_EXTENDED_KEY_USAGE);

    // The trust anchor is an input of the validation, not part of the path,
    // and a chain may carry certificates above the one the anchor issued (for
    // example a cross-signed root). Try each tail of the chain, shortest
    // first, in the order the chain was presented.
    for ($length = 1; $length <= count($chain); $length++) {
      $path = array_slice($chain, -$length);
      try {
        CertificationPath::create(...$path)->validate($config);
        return $path;
      }
      catch (\Throwable $e) {
        // Not a valid path at this length; try the next one.
      }
    }
    return NULL;
  }

  /**
   * Checks the key purposes of the certificates that restrict them critically.
   *
   * @param \SpomkyLabs\Pki\X509\Certificate\Certificate[] $certificates
   *   The certificates of a validated path.
   *
   * @return bool
   *   FALSE if a certificate marks its extended key usage critical without
   *   listing a purpose that covers attestation.
   */
  protected function keyPurposesCoverAttestation(array $certificates): bool {
    foreach ($certificates as $certificate) {
      $extensions = $certificate->tbsCertificate()->extensions();
      if (!$extensions->hasExtendedKeyUsage()) {
        continue;
      }
      $keyUsage = $extensions->extendedKeyUsage();
      if ($keyUsage->isCritical() && array_intersect($keyUsage->purposes(), self::ATTESTATION_KEY_PURPOSES) === []) {
        return FALSE;
      }
    }
    return TRUE;
  }

}
