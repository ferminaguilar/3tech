<?php

namespace Drupal\Tests\wa\Unit\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\Tests\wa\Traits\AttestationTestTrait;
use Drupal\wa\Service\AttestationChainValidator;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the validation of attestation certificate chains.
 *
 * The certificates are real ones, issued for each test.
 *
 * @group wa
 * @coversDefaultClass \Drupal\wa\Service\AttestationChainValidator
 */
#[Group('wa')]
class AttestationChainValidatorTest extends UnitTestCase {

  use AttestationTestTrait;

  /**
   * The validator under test.
   */
  protected AttestationChainValidator $validator;

  /**
   * The certificate authority the chains are issued under.
   *
   * @var array{key: \OpenSSLAsymmetricKey, pem: string, subject: array<string, string>}
   */
  protected array $authority;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // The certificates are issued as the test runs. Validate them a few
    // minutes later so that none of them is still in the future.
    $time = $this->createMock(TimeInterface::class);
    $time->method('getCurrentTime')->willReturn(time() + 300);
    $this->validator = new AttestationChainValidator($time);
    $this->authority = $this->createCertificateAuthority('WA Test TPM Root');
  }

  /**
   * Checks a chain and reports why it was refused.
   *
   * @param string[] $chain
   *   PEM certificates, end-entity certificate first.
   *
   * @return string|null
   *   The reason, or NULL if the chain was accepted.
   */
  protected function refusal(array $chain): ?string {
    try {
      $this->validator->check($chain, [$this->authority['pem']]);
      return NULL;
    }
    catch (\RuntimeException $e) {
      return $e->getMessage();
    }
  }

  /**
   * Tests a certificate shaped like the ones issued for Windows Hello.
   *
   * @covers ::check
   */
  public function testTpmAttestationCertificateIsAccepted(): void {
    $certificate = $this->createTpmAttestationCertificate($this->authority);

    // The fixture is what it claims to be: no subject, and both the subject
    // alternative name and the extended key usage marked critical.
    $parsed = openssl_x509_parse($certificate['pem']);
    $this->assertIsArray($parsed);
    $this->assertSame([], $parsed['subject']);
    openssl_x509_export($certificate['pem'], $text, FALSE);
    $this->assertMatchesRegularExpression('/Extended Key Usage: critical\s+(Attestation Identity Key Certificate|2\.23\.133\.8\.3)/', $text);
    $this->assertStringContainsString('Subject Alternative Name: critical', $text);

    $this->assertNull($this->refusal([$certificate['pem']]));
  }

  /**
   * Tests which critical key purposes are accepted.
   *
   * @covers ::check
   */
  public function testCriticalKeyPurposesMustCoverAttestation(): void {
    $refused = 'A certificate in the chain is restricted to key purposes that do not cover attestation.';

    // Restricted to purposes that have nothing to do with attestation.
    $certificate = $this->createTpmAttestationCertificate($this->authority, 'critical,serverAuth,clientAuth');
    $this->assertSame($refused, $this->refusal([$certificate['pem']]));

    // The attestation purpose among others, and "any purpose".
    $certificate = $this->createTpmAttestationCertificate($this->authority, 'critical,serverAuth,2.23.133.8.3');
    $this->assertNull($this->refusal([$certificate['pem']]));
    $certificate = $this->createTpmAttestationCertificate($this->authority, 'critical,anyExtendedKeyUsage');
    $this->assertNull($this->refusal([$certificate['pem']]));

    // A key usage that is not critical is advisory, as it was before.
    $certificate = $this->createTpmAttestationCertificate($this->authority, 'serverAuth');
    $this->assertNull($this->refusal([$certificate['pem']]));

    // The restriction is honoured on an intermediate certificate as well.
    $constraints = "basicConstraints = critical,CA:TRUE\nkeyUsage = critical,keyCertSign,cRLSign\nextendedKeyUsage = critical,";
    $subject = ['C' => 'XX', 'O' => 'WA Test', 'CN' => 'WA Test TPM Intermediate'];
    $intermediate = $this->issueCertificate($this->authority, $subject, $constraints . '2.23.133.8.3');
    $certificate = $this->createTpmAttestationCertificate($intermediate);
    $this->assertNull($this->refusal([$certificate['pem'], $intermediate['pem']]));

    $intermediate = $this->issueCertificate($this->authority, $subject, $constraints . 'serverAuth');
    $certificate = $this->createTpmAttestationCertificate($intermediate);
    $this->assertSame($refused, $this->refusal([$certificate['pem'], $intermediate['pem']]));
  }

  /**
   * Tests an intermediate certificate as the trust anchor.
   *
   * Some vendors publish one because their authenticators present only the
   * attestation certificate, or nothing above the intermediate.
   *
   * @covers ::check
   */
  public function testIntermediateCertificateAsTrustAnchor(): void {
    $intermediate = $this->issueCertificate($this->authority, ['CN' => 'WA Test Intermediate'], "basicConstraints = critical,CA:TRUE\nkeyUsage = critical,keyCertSign,cRLSign");
    $certificate = $this->createAttestationCertificate($intermediate, NULL);
    $other = $this->createAttestationCertificate($this->authority, NULL);
    $check = function (array $chain) use ($intermediate): ?string {
      try {
        $this->validator->check($chain, [$intermediate['pem']]);
        return NULL;
      }
      catch (\RuntimeException $e) {
        return $e->getMessage();
      }
    };

    $this->assertNull($check([$certificate['pem']]));
    $this->assertNull($check([$certificate['pem'], $intermediate['pem']]));
    // A certificate issued elsewhere under the same root is not covered.
    $this->assertSame('The certificate chain does not lead to a trusted root certificate.', $check([$other['pem']]));
  }

  /**
   * Tests that only the validated path has its key purposes checked.
   *
   * An authenticator may present certificates above the one the site trusts.
   * They are not part of the path that is validated, so what they restrict
   * themselves to is irrelevant.
   *
   * @covers ::check
   */
  public function testCertificatesAboveTheTrustAnchorAreIgnored(): void {
    $authority = "basicConstraints = critical,CA:TRUE\nkeyUsage = critical,keyCertSign,cRLSign";
    // A root restricted to purposes that do not cover attestation, an
    // intermediate under it that the site trusts, and a certificate under
    // that.
    $root = $this->issueCertificate(NULL, ['CN' => 'WA Test Restricted Root'], $authority . "\nextendedKeyUsage = critical,serverAuth");
    $intermediate = $this->issueCertificate($root, ['CN' => 'WA Test Intermediate'], $authority);
    $certificate = $this->createTpmAttestationCertificate($intermediate);
    $check = function (array $chain, array $anchor): ?string {
      try {
        $this->validator->check($chain, [$anchor['pem']]);
        return NULL;
      }
      catch (\RuntimeException $e) {
        return $e->getMessage();
      }
    };

    $this->assertNull($check([$certificate['pem'], $intermediate['pem'], $root['pem']], $intermediate));
    $this->assertNull($check([$certificate['pem'], $intermediate['pem']], $intermediate));

    // A restricted certificate inside the validated path is still refused,
    // here the intermediate when the site trusts an authority above it.
    $restricted = $this->issueCertificate($this->authority, ['CN' => 'WA Test Restricted Intermediate'], $authority . "\nextendedKeyUsage = critical,serverAuth");
    $certificate = $this->createTpmAttestationCertificate($restricted);
    $this->assertSame(
      'A certificate in the chain is restricted to key purposes that do not cover attestation.',
      $check([$certificate['pem'], $restricted['pem']], $this->authority)
    );
    // Trusting that intermediate itself takes it out of the path.
    $this->assertNull($check([$certificate['pem'], $restricted['pem']], $restricted));
  }

  /**
   * Tests that accepting key usage did not open the door to anything else.
   *
   * @covers ::check
   */
  public function testOtherChecksStayInForce(): void {
    $untrusted = 'The certificate chain does not lead to a trusted root certificate.';

    // The same certificate under an authority that is not trusted.
    $rogue = $this->createCertificateAuthority('WA Test TPM Root');
    $certificate = $this->createTpmAttestationCertificate($rogue);
    $this->assertSame($untrusted, $this->refusal([$certificate['pem']]));

    // An expired certificate.
    $expired = $this->issueCertificate($this->authority, ['CN' => 'expired'], 'basicConstraints = critical,CA:FALSE', NULL, OPENSSL_KEYTYPE_EC, 0);
    $this->assertSame($untrusted, $this->refusal([$expired['pem']]));

    // A critical extension nobody processes.
    $this->assertTrue(AttestationChainValidator::isLibrarySupported());
    $unknown = $this->issueCertificate($this->authority, ['CN' => 'unknown'], "basicConstraints = critical,CA:FALSE\n1.2.3.4.5 = critical,DER:04:01:00");
    $this->assertSame($untrusted, $this->refusal([$unknown['pem']]));
  }

}
