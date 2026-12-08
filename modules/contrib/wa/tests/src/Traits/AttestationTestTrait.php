<?php

namespace Drupal\Tests\wa\Traits;

/**
 * Builds throwaway certificates and attestations for tests.
 *
 * Everything is generated with real cryptography so the code under test runs
 * exactly the verification it runs in production; only the trust anchors are
 * test ones.
 */
trait AttestationTestTrait {

  /**
   * Creates a self-signed certificate authority.
   *
   * @param string $commonName
   *   The subject common name.
   *
   * @return array{key: \OpenSSLAsymmetricKey, pem: string, subject: array<string, string>}
   *   The private key, the PEM certificate and the subject.
   */
  protected function createCertificateAuthority(string $commonName = 'WA Test Root'): array {
    $subject = ['C' => 'XX', 'O' => 'WA Test', 'CN' => $commonName];
    return $this->issueCertificate(NULL, $subject, "basicConstraints = critical,CA:TRUE\nkeyUsage = critical,keyCertSign,cRLSign");
  }

  /**
   * Creates an attestation certificate as "packed" attestation requires it.
   *
   * @param array{key: \OpenSSLAsymmetricKey, pem: string} $issuer
   *   The issuing certificate authority.
   * @param string|null $aaguid
   *   The AAGUID to place in the id-fido-gen-ce-aaguid extension, or NULL to
   *   leave the extension out.
   *
   * @return array{key: \OpenSSLAsymmetricKey, pem: string, subject: array<string, string>}
   *   The private key, the PEM certificate and the subject.
   */
  protected function createAttestationCertificate(array $issuer, ?string $aaguid): array {
    $extensions = 'basicConstraints = critical,CA:FALSE';
    if ($aaguid !== NULL) {
      // The extension value is an OCTET STRING holding the 16 AAGUID bytes.
      $extensions .= "\n1.3.6.1.4.1.45724.1.1.4 = DER:04:10:" . implode(':', str_split(str_replace('-', '', $aaguid), 2));
    }
    $subject = ['C' => 'XX', 'O' => 'WA Test', 'OU' => 'Authenticator Attestation', 'CN' => 'WA Test Authenticator'];
    return $this->issueCertificate($issuer, $subject, $extensions);
  }

  /**
   * Creates an attestation certificate as "tpm" attestation requires it.
   *
   * This is the shape of the attestation identity key certificates issued
   * for Windows Hello: an empty subject, the TPM named in a critical subject
   * alternative name, and a critical extended key usage of
   * tcg-kp-AIKCertificate.
   *
   * @param array{key: \OpenSSLAsymmetricKey, pem: string} $issuer
   *   The issuing certificate authority.
   * @param string $keyPurposes
   *   The extended key usage as an OpenSSL configuration value.
   *
   * @return array{key: \OpenSSLAsymmetricKey, pem: string, subject: array<string, string>}
   *   The RSA private key, the PEM certificate and the (empty) subject.
   */
  protected function createTpmAttestationCertificate(array $issuer, string $keyPurposes = 'critical,2.23.133.8.3'): array {
    $extensions = "basicConstraints = critical,CA:FALSE\nextendedKeyUsage = " . $keyPurposes . "\nsubjectAltName = critical,dirName:tpm_name";
    return $this->issueCertificate($issuer, [], $extensions, NULL, OPENSSL_KEYTYPE_RSA);
  }

  /**
   * Issues a certificate.
   *
   * @param array{key: \OpenSSLAsymmetricKey, pem: string}|null $issuer
   *   The issuer, or NULL for a self-signed certificate.
   * @param array<string, string> $subject
   *   The subject distinguished name.
   * @param string $extensions
   *   OpenSSL configuration lines for the X.509v3 extensions.
   * @param \OpenSSLAsymmetricKey|null $key
   *   The subject key, or NULL to generate one.
   * @param int $keyType
   *   OPENSSL_KEYTYPE_EC (P-256) or OPENSSL_KEYTYPE_RSA (2048 bits), used when
   *   a key is generated.
   * @param int $days
   *   Validity in days from now.
   *
   * @return array{key: \OpenSSLAsymmetricKey, pem: string, subject: array<string, string>}
   *   The private key, the PEM certificate and the subject.
   */
  protected function issueCertificate(?array $issuer, array $subject, string $extensions, ?\OpenSSLAsymmetricKey $key = NULL, int $keyType = OPENSSL_KEYTYPE_EC, int $days = 30): array {
    $configFile = (string) tempnam(sys_get_temp_dir(), 'wa-pki');
    // The TPM manufacturer, model and version attributes. OpenSSL drops a
    // leading "<n>." from an attribute name, which lets them be given as OIDs.
    $tpmName = "[ tpm_name ]\n1.2.23.133.2.1 = id:57415445\n2.2.23.133.2.2 = WA-TEST-TPM\n3.2.23.133.2.3 = id:00010002\n";
    file_put_contents($configFile, "[ req ]\ndefault_bits = 2048\ndistinguished_name = dn\nprompt = no\n[ dn ]\n" . $tpmName . "[ v3_ext ]\n" . $extensions . "\n");
    $options = ['config' => $configFile, 'digest_alg' => 'sha256'];
    try {
      if ($key === NULL) {
        $key = openssl_pkey_new($options + ($keyType === OPENSSL_KEYTYPE_RSA
          ? ['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]
          : ['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']));
        $this->assertNotFalse($key, 'Test key generated.');
      }
      $request = openssl_csr_new($subject, $key, $options);
      $this->assertNotFalse($request, 'Test certificate request created.');
      $certificate = openssl_csr_sign(
        $request,
        $issuer['pem'] ?? NULL,
        $issuer['key'] ?? $key,
        $days,
        $options + ['x509_extensions' => 'v3_ext'],
        random_int(1, PHP_INT_MAX)
      );
      $this->assertNotFalse($certificate, 'Test certificate issued.');
      openssl_x509_export($certificate, $pem);
    }
    finally {
      @unlink($configFile);
      // Drain OpenSSL's error queue so unrelated noise (for example a missing
      // RANDFILE) does not surface in later assertions.
      do {
        $error = openssl_error_string();
      } while ($error !== FALSE);
    }
    return ['key' => $key, 'pem' => $pem, 'subject' => $subject];
  }

  /**
   * Returns the DER bytes of a PEM certificate.
   */
  protected function pemToDer(string $pem): string {
    preg_match('/-----BEGIN CERTIFICATE-----(.+?)-----END CERTIFICATE-----/s', $pem, $matches);
    return (string) base64_decode(preg_replace('/\s+/', '', $matches[1] ?? ''), TRUE);
  }

  /**
   * Creates a P-256 credential key pair as a software authenticator would.
   *
   * @return array{key: \OpenSSLAsymmetricKey, cose: string}
   *   The private key and the COSE-encoded public key.
   */
  protected function createCredentialKey(): array {
    $key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
    $this->assertNotFalse($key);
    $details = openssl_pkey_get_details($key);
    $this->assertIsArray($details);
    $x = str_pad($details['ec']['x'], 32, "\x00", STR_PAD_LEFT);
    $y = str_pad($details['ec']['y'], 32, "\x00", STR_PAD_LEFT);
    // COSE EC2 P-256 key: {1: 2, 3: -7, -1: 1, -2: x, -3: y}.
    return ['key' => $key, 'cose' => "\xa5\x01\x02\x03\x26\x20\x01\x21\x58\x20" . $x . "\x22\x58\x20" . $y];
  }

  /**
   * Builds registration authenticator data.
   *
   * @param string $rpId
   *   The relying party ID.
   * @param string $aaguid
   *   The AAGUID the authenticator claims.
   * @param string $credentialId
   *   The raw credential ID.
   * @param string $cosePublicKey
   *   The COSE-encoded credential public key.
   *
   * @return string
   *   The authenticator data, with user presence and verification asserted.
   */
  protected function buildAuthenticatorData(string $rpId, string $aaguid, string $credentialId, string $cosePublicKey): string {
    // Flags: UP (0x01) | UV (0x04) | AT (0x40).
    return hash('sha256', $rpId, TRUE) . chr(0x45) . pack('N', 1)
      . hex2bin(str_replace('-', '', $aaguid))
      . pack('n', strlen($credentialId)) . $credentialId . $cosePublicKey;
  }

  /**
   * Builds an attestation object carrying no attestation.
   */
  protected function buildNoneAttestationObject(string $authData): string {
    return "\xa3\x63fmt\x64none\x67attStmt\xa0\x68authData" . $this->cborBytes($authData);
  }

  /**
   * Builds a "packed" attestation object.
   *
   * @param string $authData
   *   The authenticator data.
   * @param string $clientDataJson
   *   The client data JSON the browser will submit.
   * @param \OpenSSLAsymmetricKey $signingKey
   *   The attestation private key, or the credential private key for self
   *   attestation.
   * @param string[] $certificates
   *   PEM attestation certificate chain, attestation certificate first. Leave
   *   empty for self attestation.
   *
   * @return string
   *   The CBOR-encoded attestation object.
   */
  protected function buildPackedAttestationObject(string $authData, string $clientDataJson, \OpenSSLAsymmetricKey $signingKey, array $certificates = []): string {
    $signature = '';
    $this->assertTrue(openssl_sign($authData . hash('sha256', $clientDataJson, TRUE), $signature, $signingKey, OPENSSL_ALGO_SHA256));

    // attStmt: {"alg": -7, "sig": bytes[, "x5c": [bytes, ...]]}.
    $statement = ($certificates ? "\xa3" : "\xa2") . "\x63alg\x26\x63sig" . $this->cborBytes($signature);
    if ($certificates) {
      $statement .= "\x63x5c" . chr(0x80 + count($certificates));
      foreach ($certificates as $certificate) {
        $statement .= $this->cborBytes($this->pemToDer($certificate));
      }
    }
    return "\xa3\x63fmt\x66packed\x67attStmt" . $statement . "\x68authData" . $this->cborBytes($authData);
  }

  /**
   * Builds a "tpm" attestation object for a P-256 credential key.
   *
   * @param string $authData
   *   The authenticator data.
   * @param string $clientDataJson
   *   The client data JSON the browser will submit.
   * @param \OpenSSLAsymmetricKey $credentialKey
   *   The credential private key, whose public part the TPM certifies.
   * @param \OpenSSLAsymmetricKey $attestationKey
   *   The RSA attestation identity key.
   * @param string[] $certificates
   *   PEM certificate chain, attestation identity key certificate first.
   *
   * @return string
   *   The CBOR-encoded attestation object.
   */
  protected function buildTpmAttestationObject(string $authData, string $clientDataJson, \OpenSSLAsymmetricKey $credentialKey, \OpenSSLAsymmetricKey $attestationKey, array $certificates): string {
    $details = openssl_pkey_get_details($credentialKey);
    $this->assertIsArray($details);
    $x = str_pad($details['ec']['x'], 32, "\x00", STR_PAD_LEFT);
    $y = str_pad($details['ec']['y'], 32, "\x00", STR_PAD_LEFT);

    // The public area: an ECC (0x0023) key named with SHA-256 (0x000b), its
    // attributes, no auth policy, no symmetric algorithm, scheme or KDF
    // (0x0010), curve NIST P-256 (0x0003), then the point.
    $pubArea = "\x00\x23\x00\x0b\x00\x06\x04\x72" . pack('n', 0)
      . "\x00\x10\x00\x10\x00\x03\x00\x10"
      . pack('n', 32) . $x . pack('n', 32) . $y;

    // The attestation structure, of type TPM_ST_ATTEST_CERTIFY (0x8017). Its
    // extra data binds it to this ceremony and its attested name to the key
    // above.
    $signer = "\x00\x0b" . random_bytes(32);
    $extraData = hash('sha256', $authData . hash('sha256', $clientDataJson, TRUE), TRUE);
    $attestedName = "\x00\x0b" . hash('sha256', $pubArea, TRUE);
    $certInfo = "\xff\x54\x43\x47\x80\x17"
      . pack('n', strlen($signer)) . $signer
      . pack('n', strlen($extraData)) . $extraData
      . str_repeat("\x00", 17) . str_repeat("\x00", 8)
      . pack('n', strlen($attestedName)) . $attestedName
      . pack('n', strlen($signer)) . $signer;

    $signature = '';
    $this->assertTrue(openssl_sign($certInfo, $signature, $attestationKey, OPENSSL_ALGO_SHA256));

    // attStmt: {"ver": "2.0", "alg": -257, "x5c": [...], "sig", "certInfo",
    // "pubArea"}.
    $statement = "\xa6\x63ver\x632.0\x63alg\x39\x01\x00\x63x5c" . chr(0x80 + count($certificates));
    foreach ($certificates as $certificate) {
      $statement .= $this->cborBytes($this->pemToDer($certificate));
    }
    $statement .= "\x63sig" . $this->cborBytes($signature)
      . "\x68certInfo" . $this->cborBytes($certInfo)
      . "\x67pubArea" . $this->cborBytes($pubArea);
    return "\xa3\x63fmt\x63tpm\x67attStmt" . $statement . "\x68authData" . $this->cborBytes($authData);
  }

  /**
   * Encodes a CBOR byte string.
   */
  protected function cborBytes(string $bytes): string {
    $length = strlen($bytes);
    if ($length < 24) {
      return chr(0x40 + $length) . $bytes;
    }
    return ($length < 256 ? "\x58" . chr($length) : "\x59" . pack('n', $length)) . $bytes;
  }

}
