<?php

namespace Drupal\Tests\wa\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\wa\Service\PasskeyLabeler;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the "Allow any authenticator" setting.
 *
 * @group wa
 */
#[Group('wa')]
#[RunTestsInSeparateProcesses]
class AllowAnyAuthenticatorTest extends KernelTestBase {

  /**
   * An AAGUID on the allowed list.
   */
  private const LISTED = '11111111-aaaa-4aaa-8aaa-aaaaaaaaaaaa';

  /**
   * An AAGUID that is not on the allowed list.
   */
  private const UNLISTED = '22222222-bbbb-4bbb-8bbb-bbbbbbbbbbbb';

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'views', 'wa'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['wa']);
  }

  /**
   * Returns a labeler that reads the current configuration.
   */
  protected function labeler(): PasskeyLabeler {
    return new PasskeyLabeler($this->container->get('string_translation'), $this->container->get('config.factory'));
  }

  /**
   * Tests that a new installation accepts every authenticator.
   */
  public function testNewInstallationAllowsAnyAuthenticator(): void {
    $this->assertSame([], $this->config('wa.settings')->get('allowed_aaguids'));
    $this->assertTrue($this->labeler()->isAnyAuthenticatorAllowed());
    $this->assertTrue($this->labeler()->isAaguidAllowed(self::UNLISTED));
    $this->assertTrue($this->labeler()->isAaguidAllowed('00000000-0000-0000-0000-000000000000'));
  }

  /**
   * Tests that the allowed list applies unless the setting is exactly TRUE.
   */
  public function testListAppliesUnlessSettingIsTrue(): void {
    $settings = $this->config('wa.settings');
    $settings->set('allowed_aaguids', [self::LISTED])->set('allow_any_authenticator', FALSE)->save();
    $this->assertFalse($this->labeler()->isAnyAuthenticatorAllowed());
    $this->assertTrue($this->labeler()->isAaguidAllowed(strtoupper(self::LISTED)));
    $this->assertFalse($this->labeler()->isAaguidAllowed(self::UNLISTED));

    // An empty list still allows nothing.
    $settings->set('allowed_aaguids', [])->save();
    $this->assertFalse($this->labeler()->isAaguidAllowed(self::LISTED));

    // A setting that is missing, as after importing configuration exported
    // before it existed, keeps the list in force.
    $settings->set('allowed_aaguids', [self::LISTED])->clear('allow_any_authenticator')->save();
    $this->assertFalse($this->labeler()->isAnyAuthenticatorAllowed());
    $this->assertFalse($this->labeler()->isAaguidAllowed(self::UNLISTED));

    // The list itself is reported unchanged either way.
    $settings->set('allow_any_authenticator', TRUE)->save();
    $this->assertTrue($this->labeler()->isAaguidAllowed(self::UNLISTED));
    $this->assertSame([self::LISTED], $this->labeler()->getAllowedAaguids());
  }

  /**
   * Tests that updating an existing site leaves its allowed list in force.
   */
  public function testUpdateKeepsExistingSitesRestricted(): void {
    $this->container->get('module_handler')->loadInclude('wa', 'install');
    $settings = $this->config('wa.settings');

    // A site installed before the setting existed.
    $settings->set('allowed_aaguids', [self::LISTED])->clear('allow_any_authenticator')->save();
    $this->assertStringContainsString('is off', wa_update_10005());
    $this->assertFalse($this->config('wa.settings')->get('allow_any_authenticator'));
    $this->assertFalse($this->labeler()->isAaguidAllowed(self::UNLISTED));
    $this->assertSame([self::LISTED], $this->config('wa.settings')->get('allowed_aaguids'));

    // Running it where the setting already exists changes nothing.
    $this->config('wa.settings')->set('allow_any_authenticator', TRUE)->save();
    $this->assertSame('Nothing to update.', wa_update_10005());
    $this->assertTrue($this->config('wa.settings')->get('allow_any_authenticator'));
  }

}
