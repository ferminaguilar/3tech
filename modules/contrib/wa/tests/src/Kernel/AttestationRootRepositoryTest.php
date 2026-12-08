<?php

namespace Drupal\Tests\wa\Kernel;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\wa\Traits\AttestationTestTrait;
use Drupal\wa\Service\AttestationRootRepository;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Webauthn\MetadataService\Statement\MetadataStatement;

/**
 * Tests the root certificates a site trusts for attestation.
 *
 * @group wa
 */
#[Group('wa')]
#[RunTestsInSeparateProcesses]
class AttestationRootRepositoryTest extends KernelTestBase {

  use AttestationTestTrait;

  /**
   * An authenticator model.
   */
  private const MODEL_A = '11111111-aaaa-4aaa-8aaa-aaaaaaaaaaaa';

  /**
   * Another authenticator model.
   */
  private const MODEL_B = '22222222-bbbb-4bbb-8bbb-bbbbbbbbbbbb';

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'views', 'wa'];

  /**
   * The time the repository is asked at.
   */
  protected int $now;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['wa']);
    // The certificates are issued as the test runs. Look at them a few
    // minutes later so that none of them is still in the future.
    $this->now = time() + 300;
  }

  /**
   * Returns a repository that reads the current configuration.
   *
   * @param int|null $now
   *   The time it is asked at; defaults to a few minutes from now.
   */
  protected function repository(?int $now = NULL): AttestationRootRepository {
    $time = $this->createMock(TimeInterface::class);
    $time->method('getCurrentTime')->willReturn($now ?? $this->now);
    return new AttestationRootRepository($this->container->get('config.factory'), $time);
  }

  /**
   * Stores trusted roots.
   *
   * @param array<int, array<string, mixed>> $roots
   *   The "attestation_roots" setting.
   */
  protected function trust(array $roots): void {
    $this->config('wa.settings')->set('attestation_roots', $roots)->save();
  }

  /**
   * Returns the trust anchors the library is given for a model.
   *
   * @return string[]|null
   *   The base64-encoded DER certificates, or NULL if nothing vouches for the
   *   model.
   */
  protected function anchors(string $aaguid, ?int $now = NULL): ?array {
    return $this->repository($now)->findOneByAAGUID($aaguid)?->attestationRootCertificates;
  }

  /**
   * Tests which certificates may become trust anchors.
   */
  public function testOnlyAuthorityCertificatesAreUsable(): void {
    $root = $this->createCertificateAuthority('WA Test Root');
    $intermediate = $this->issueCertificate($root, ['CN' => 'WA Test Intermediate'], "basicConstraints = critical,CA:TRUE\nkeyUsage = critical,keyCertSign,cRLSign");
    $leaf = $this->createAttestationCertificate($root, self::MODEL_A);
    $repository = $this->repository();

    $this->assertNull($repository->unusableReason($root['pem']));
    // Some vendors publish an intermediate certificate as the one to trust.
    $this->assertNull($repository->unusableReason($intermediate['pem']));
    $this->assertSame('unreadable', $repository->unusableReason('-----BEGIN CERTIFICATE-----\nAAAA\n-----END CERTIFICATE-----'));
    $this->assertSame('unreadable', $repository->unusableReason(''));
    $this->assertSame('not_ca', $repository->unusableReason($leaf['pem']));
    // The test certificates are valid for 30 days from now.
    $this->assertSame('expired', $this->repository($this->now + 31 * 86400)->unusableReason($root['pem']));
    $this->assertSame('not_yet_valid', $this->repository($this->now - 86400)->unusableReason($root['pem']));

    $description = $repository->describe($root['pem']);
    $this->assertNotNull($description);
    $this->assertSame('WA Test Root', $description['subject']);
    $this->assertSame(openssl_x509_fingerprint($root['pem'], 'sha256'), $description['fingerprint']);
    $this->assertTrue($description['is_ca']);
    $this->assertTrue($description['self_signed']);

    // An intermediate certificate is told apart for display.
    $this->trust([
      ['certificate' => $root['pem'], 'aaguids' => []],
      ['certificate' => $intermediate['pem'], 'aaguids' => []],
    ]);
    $this->assertEqualsCanonicalizing(['', 'WA Test Root'], array_column($repository->getRoots(), 'issuer'));
  }

  /**
   * Tests splitting pasted text into certificates.
   */
  public function testSplitCertificates(): void {
    $a = $this->createCertificateAuthority('WA Test Root A')['pem'];
    $b = $this->createCertificateAuthority('WA Test Root B')['pem'];

    $this->assertSame([], AttestationRootRepository::splitCertificates(" \n"));
    $this->assertSame([trim($a), trim($b)], AttestationRootRepository::splitCertificates("\n" . $a . "\r\n  " . $b));
    // Anything that is not a certificate refuses the whole text, so that a
    // truncated paste is noticed.
    $this->assertNull(AttestationRootRepository::splitCertificates('Yubico FIDO Root CA'));
    $this->assertNull(AttestationRootRepository::splitCertificates($a . 'Subject: something'));
    $this->assertNull(AttestationRootRepository::splitCertificates(substr($a, 0, -30)));
    $this->assertNull(AttestationRootRepository::splitCertificates("-----BEGIN PRIVATE KEY-----\nAAAA\n-----END PRIVATE KEY-----"));
  }

  /**
   * Tests which roots vouch for which authenticator model.
   */
  public function testTrustAnchorsPerModel(): void {
    $a = $this->createCertificateAuthority('WA Test Root A');
    $b = $this->createCertificateAuthority('WA Test Root B');
    $der = fn (array $authority): string => base64_encode($this->pemToDer($authority['pem']));

    // A new installation trusts nothing.
    $this->assertSame([], $this->config('wa.settings')->get('attestation_roots'));
    $this->assertFalse($this->repository()->hasUsableRoots());
    $this->assertNull($this->anchors(self::MODEL_A));

    // One root limited to a model, one that vouches for anything.
    $this->trust([
      ['certificate' => $a['pem'], 'aaguids' => [strtoupper(self::MODEL_A)]],
      ['certificate' => $b['pem'], 'aaguids' => []],
    ]);
    $this->assertTrue($this->repository()->hasUsableRoots());
    $this->assertEqualsCanonicalizing([$der($a), $der($b)], $this->anchors(strtoupper(self::MODEL_A)));
    $this->assertSame([$der($b)], $this->anchors(self::MODEL_B));

    // Only the limited one: nothing vouches for the other model.
    $this->trust([['certificate' => $a['pem'], 'aaguids' => [self::MODEL_A]]]);
    $this->assertSame([$der($a)], $this->anchors(self::MODEL_A));
    $this->assertNull($this->anchors(self::MODEL_B));
    $this->assertNull($this->anchors('00000000-0000-0000-0000-000000000000'));

    // The library is told that any attestation with a certificate chain may
    // be presented, and gets no status reports.
    $statement = $this->repository()->findOneByAAGUID(self::MODEL_A);
    $this->assertNotNull($statement);
    $this->assertSame([
      MetadataStatement::ATTESTATION_BASIC_FULL,
      MetadataStatement::ATTESTATION_ATTCA,
      MetadataStatement::ATTESTATION_ANONCA,
    ], $statement->attestationTypes);
    $this->assertSame([], $this->repository()->findStatusReportsByAAGUID(self::MODEL_A));

    // A root that has expired stops vouching, and is reported as such.
    $later = $this->now + 31 * 86400;
    $this->assertNull($this->anchors(self::MODEL_A, $later));
    $this->assertFalse($this->repository($later)->hasUsableRoots());
    $this->assertTrue(current($this->repository($later)->getRoots())['expired']);

    // Configuration that did not come from the form is read defensively.
    $this->trust([
      ['certificate' => 'not a certificate', 'aaguids' => []],
      ['certificate' => $a['pem'], 'aaguids' => ['nonsense', self::MODEL_B]],
    ]);
    $roots = $this->repository()->getRoots();
    $this->assertSame([openssl_x509_fingerprint($a['pem'], 'sha256')], array_keys($roots));
    $this->assertSame([self::MODEL_B], current($roots)['aaguids']);
    $this->config('wa.settings')->clear('attestation_roots')->save();
    $this->assertSame([], $this->repository()->getRoots());
  }

  /**
   * Tests the update of a site installed before attestation existed.
   */
  public function testUpdateAddsColumnAndSettings(): void {
    $this->installSchema('wa', ['wa']);
    $schema = $this->container->get('database')->schema();
    $schema->dropField('wa', 'attestation_type');
    $this->config('wa.settings')->clear('attestation_policy')->clear('attestation_roots')->save();
    $this->container->get('database')->insert('wa')->fields([
      'uid' => 1,
      'credential_id' => 'legacy',
      'public_key' => 'x',
      'credential_hash' => hash('sha256', 'legacy'),
      'user_handle' => '1',
      'aaguid' => self::MODEL_A,
    ])->execute();

    $this->container->get('module_handler')->loadInclude('wa', 'install');
    wa_update_10004();

    $this->assertTrue($schema->fieldExists('wa', 'attestation_type'));
    $this->assertSame('none', $this->container->get('database')->select('wa', 'c')->fields('c', ['attestation_type'])->execute()->fetchField());
    $this->assertSame('none', $this->config('wa.settings')->get('attestation_policy'));
    $this->assertSame([], $this->config('wa.settings')->get('attestation_roots'));
    // Running it again changes nothing.
    $this->assertSame('Nothing to update.', wa_update_10004());
  }

}
