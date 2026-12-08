<?php

namespace Drupal\Tests\wa\Functional;

use Drupal\Tests\BrowserTestBase;
use Drupal\wa\Service\PasskeyLabeler;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests how the settings form handles additional (custom) AAGUIDs.
 *
 * @group wa
 */
#[Group('wa')]
#[RunTestsInSeparateProcesses]
class PasskeySettingsFormTest extends BrowserTestBase {

  /**
   * An AAGUID that is not in the module's built-in provider list.
   */
  private const CUSTOM_AAGUID = '531126d6-e717-415c-9320-3d9aa6981239';

  /**
   * A second AAGUID that is not in the module's built-in provider list.
   */
  private const OTHER_CUSTOM_AAGUID = '12345678-1234-1234-1234-1234567890ab';

  /**
   * An AAGUID from the module's built-in provider list.
   */
  private const BUILT_IN_AAGUID = 'ea9b8d66-4d01-1d21-3ce4-b6b48cb575d4';

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['wa'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->drupalLogin($this->drupalCreateUser(['administer passkey settings']));
  }

  /**
   * Returns the name of the tick box of a custom authenticator.
   */
  protected function customBox(string $aaguid): string {
    return 'custom_authenticators[' . $aaguid . ']';
  }

  /**
   * Returns a labeler that reads the configuration as it is stored now.
   */
  protected function labeler(): PasskeyLabeler {
    $configFactory = $this->container->get('config.factory');
    $configFactory->reset('wa.settings');
    return new PasskeyLabeler($this->container->get('string_translation'), $configFactory);
  }

  /**
   * Tests that custom AAGUID labels survive saving the form again.
   */
  public function testCustomAaguidLabelsSurviveResave(): void {
    $this->drupalGet('/admin/config/people/wa');
    // Nothing has been added yet, so there is no list of custom authenticators.
    $this->assertSession()->pageTextNotContains('Additional allowed authenticators');

    $this->submitForm([
      'allowed_custom' => self::CUSTOM_AAGUID . "|Dashlane\n" . self::OTHER_CUSTOM_AAGUID,
    ], 'Save configuration');
    $this->assertSession()->pageTextContains('The configuration options have been saved.');
    $this->assertSame([self::CUSTOM_AAGUID => 'Dashlane'], $this->config('wa.settings')->get('custom_aaguid_labels'));

    // Both now show as ticked boxes, so it is visible that they are allowed,
    // and the textarea is free for the next addition.
    $this->assertSession()->checkboxChecked($this->customBox(self::CUSTOM_AAGUID));
    $this->assertSession()->checkboxChecked($this->customBox(self::OTHER_CUSTOM_AAGUID));
    $this->assertSession()->pageTextContains('Dashlane (' . self::CUSTOM_AAGUID . ')');
    $this->assertSession()->pageTextContains(self::OTHER_CUSTOM_AAGUID . ' (no label)');
    $this->assertSession()->fieldValueEquals('allowed_custom', '');
    // Custom authenticators are listed separately from the built-in ones.
    $this->assertSession()->fieldNotExists('allowed_known[' . self::CUSTOM_AAGUID . ']');
    $this->assertSession()->fieldExists('allowed_known[' . self::BUILT_IN_AAGUID . ']');

    // Saving again without touching anything keeps the label, repeatedly.
    foreach ([1, 2] as $attempt) {
      $this->submitForm([], 'Save configuration');
      $this->assertSession()->pageTextContains('The configuration options have been saved.');
      $config = $this->config('wa.settings');
      $this->assertSame([self::CUSTOM_AAGUID => 'Dashlane'], $config->get('custom_aaguid_labels'), "Label kept after re-save $attempt.");
      $this->assertContains(self::CUSTOM_AAGUID, $config->get('allowed_aaguids'));
      $this->assertContains(self::OTHER_CUSTOM_AAGUID, $config->get('allowed_aaguids'));
      $this->assertSession()->checkboxChecked($this->customBox(self::CUSTOM_AAGUID));
      $this->assertSession()->pageTextContains('Dashlane (' . self::CUSTOM_AAGUID . ')');
    }
  }

  /**
   * Tests relabelling and removing custom authenticators.
   */
  public function testCustomAuthenticatorsAreManagedWithTickBoxes(): void {
    $this->drupalGet('/admin/config/people/wa');
    $this->submitForm([
      'allowed_custom' => self::CUSTOM_AAGUID . "|Dashlane\n" . self::OTHER_CUSTOM_AAGUID . '|Other key',
    ], 'Save configuration');

    // Entering an AAGUID again with a new label relabels it.
    $this->submitForm(['allowed_custom' => self::CUSTOM_AAGUID . '|Dashlane (work)'], 'Save configuration');
    $config = $this->config('wa.settings');
    $this->assertSame('Dashlane (work)', $config->get('custom_aaguid_labels')[self::CUSTOM_AAGUID]);
    $this->assertSame('Other key', $config->get('custom_aaguid_labels')[self::OTHER_CUSTOM_AAGUID]);
    $this->assertCount(1, array_keys($config->get('allowed_aaguids'), self::CUSTOM_AAGUID, TRUE), 'Listed once.');
    $this->assertSession()->pageTextContains('Dashlane (work) (' . self::CUSTOM_AAGUID . ')');

    // Entering it again without a label leaves the label alone.
    $this->submitForm(['allowed_custom' => self::CUSTOM_AAGUID], 'Save configuration');
    $this->assertSame('Dashlane (work)', $this->config('wa.settings')->get('custom_aaguid_labels')[self::CUSTOM_AAGUID]);

    // Unticking one removes it and its label, and leaves the other alone.
    $this->submitForm([$this->customBox(self::OTHER_CUSTOM_AAGUID) => FALSE], 'Save configuration');
    $config = $this->config('wa.settings');
    $this->assertNotContains(self::OTHER_CUSTOM_AAGUID, $config->get('allowed_aaguids'));
    $this->assertSame([self::CUSTOM_AAGUID => 'Dashlane (work)'], $config->get('custom_aaguid_labels'));
    $this->assertSession()->fieldNotExists($this->customBox(self::OTHER_CUSTOM_AAGUID));
    $this->assertSession()->checkboxChecked($this->customBox(self::CUSTOM_AAGUID));

    // Unticking it while entering it again without a label keeps it allowed
    // but drops the label.
    $this->submitForm([
      $this->customBox(self::CUSTOM_AAGUID) => FALSE,
      'allowed_custom' => self::CUSTOM_AAGUID,
    ], 'Save configuration');
    $config = $this->config('wa.settings');
    $this->assertSame([], $config->get('custom_aaguid_labels'));
    $this->assertContains(self::CUSTOM_AAGUID, $config->get('allowed_aaguids'));
    $this->assertSession()->pageTextContains(self::CUSTOM_AAGUID . ' (no label)');

    // Built-in authenticators are unaffected by all of this.
    $this->submitForm([
      $this->customBox(self::CUSTOM_AAGUID) => FALSE,
      'allowed_known[' . self::BUILT_IN_AAGUID . ']' => TRUE,
    ], 'Save configuration');
    $this->assertSame([self::BUILT_IN_AAGUID], $this->config('wa.settings')->get('allowed_aaguids'));
    $this->assertSession()->pageTextNotContains('Additional allowed authenticators');
  }

  /**
   * Tests configuration that did not come from this form.
   */
  public function testExistingConfigurationIsShownAsTickBoxes(): void {
    // A label keyed in upper case, and a label for an AAGUID that is not
    // allowed, can only come from config import or drush.
    $this->config('wa.settings')
      ->set('allowed_aaguids', [self::BUILT_IN_AAGUID, self::CUSTOM_AAGUID])
      ->set('custom_aaguid_labels', [
        strtoupper(self::CUSTOM_AAGUID) => 'Dashlane',
        self::OTHER_CUSTOM_AAGUID => 'Not allowed yet',
      ])
      ->save();

    $this->drupalGet('/admin/config/people/wa');
    $this->assertSession()->checkboxChecked($this->customBox(self::CUSTOM_AAGUID));
    $this->assertSession()->pageTextContains('Dashlane (' . self::CUSTOM_AAGUID . ')');
    // Labelled but not allowed: listed, and visibly not ticked.
    $this->assertSession()->checkboxNotChecked($this->customBox(self::OTHER_CUSTOM_AAGUID));
    $this->assertSession()->checkboxChecked('allowed_known[' . self::BUILT_IN_AAGUID . ']');

    // Ticking it allows it; the upper-case key is normalised on save.
    $this->submitForm([$this->customBox(self::OTHER_CUSTOM_AAGUID) => TRUE], 'Save configuration');
    $config = $this->config('wa.settings');
    $this->assertEquals([
      self::CUSTOM_AAGUID => 'Dashlane',
      self::OTHER_CUSTOM_AAGUID => 'Not allowed yet',
    ], $config->get('custom_aaguid_labels'));
    $this->assertEqualsCanonicalizing(
      [self::BUILT_IN_AAGUID, self::CUSTOM_AAGUID, self::OTHER_CUSTOM_AAGUID],
      $config->get('allowed_aaguids')
    );
  }

  /**
   * Tests the "Allow any authenticator" tick box.
   */
  public function testAllowAnyAuthenticator(): void {
    // A new installation accepts every authenticator.
    $this->assertTrue($this->config('wa.settings')->get('allow_any_authenticator'));
    $this->drupalGet('/admin/config/people/wa');
    $this->assertSession()->checkboxChecked('allow_any_authenticator');

    // Unticking it puts the lists in force.
    $this->submitForm([
      'allow_any_authenticator' => FALSE,
      'allowed_known[' . self::BUILT_IN_AAGUID . ']' => TRUE,
      'allowed_custom' => self::CUSTOM_AAGUID . '|Dashlane',
    ], 'Save configuration');
    $this->assertSession()->pageTextContains('The configuration options have been saved.');
    $this->assertFalse($this->config('wa.settings')->get('allow_any_authenticator'));
    $this->assertSession()->checkboxNotChecked('allow_any_authenticator');
    $this->assertTrue($this->labeler()->isAaguidAllowed(self::CUSTOM_AAGUID));
    $this->assertFalse($this->labeler()->isAaguidAllowed(self::OTHER_CUSTOM_AAGUID));

    // Ticking it again keeps the chosen authenticators and their labels, so
    // nothing is lost when it is unticked later.
    $this->submitForm(['allow_any_authenticator' => TRUE], 'Save configuration');
    $config = $this->config('wa.settings');
    $this->assertTrue($config->get('allow_any_authenticator'));
    $this->assertEqualsCanonicalizing([self::BUILT_IN_AAGUID, self::CUSTOM_AAGUID], $config->get('allowed_aaguids'));
    $this->assertSame([self::CUSTOM_AAGUID => 'Dashlane'], $config->get('custom_aaguid_labels'));
    $this->assertSession()->checkboxChecked('allow_any_authenticator');
    $this->assertSession()->checkboxChecked($this->customBox(self::CUSTOM_AAGUID));
    $this->assertTrue($this->labeler()->isAaguidAllowed(self::OTHER_CUSTOM_AAGUID));
  }

  /**
   * Tests that a built-in AAGUID cannot be added through the textarea.
   */
  public function testBuiltInAaguidIsRejectedInTextarea(): void {
    $this->drupalGet('/admin/config/people/wa');
    $this->submitForm(['allowed_custom' => self::BUILT_IN_AAGUID . '|My label'], 'Save configuration');

    $this->assertSession()->pageTextContains('These AAGUIDs are already listed under "Allowed authenticators". Select them there instead: ' . self::BUILT_IN_AAGUID);
    $this->assertSession()->pageTextNotContains('The configuration options have been saved.');
    $config = $this->config('wa.settings');
    $this->assertSame([], $config->get('custom_aaguid_labels'));
    $this->assertNotContains(self::BUILT_IN_AAGUID, $config->get('allowed_aaguids'));
  }

  /**
   * Tests that a label is displayed as text, never as markup.
   */
  public function testLabelIsEscaped(): void {
    $label = '<img src=x onerror=alert(1)><script>alert("xss")</script> & Co';
    $this->drupalGet('/admin/config/people/wa');
    $this->submitForm(['allowed_custom' => self::CUSTOM_AAGUID . '|' . $label], 'Save configuration');
    $this->assertSame($label, $this->config('wa.settings')->get('custom_aaguid_labels')[self::CUSTOM_AAGUID]);

    $page = $this->getSession()->getPage();
    $this->assertSession()->pageTextContains($label . ' (' . self::CUSTOM_AAGUID . ')');
    $this->assertCount(0, $page->findAll('css', 'img[src="x"]'), 'The label did not inject an element.');
    $this->assertCount(0, $page->findAll('xpath', '//script[contains(., \'alert("xss")\')]'));
  }

}
