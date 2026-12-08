<?php

declare(strict_types=1);

namespace Drupal\Tests\mercury_editor_templates\Unit;

use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\layout_paragraphs\Event\LayoutParagraphsAllowedTypesEvent;
use Drupal\layout_paragraphs\LayoutParagraphsComponent;
use Drupal\layout_paragraphs\LayoutParagraphsLayout;
use Drupal\mercury_editor_templates\EventSubscriber\LayoutParagraphsAllowedTypesSubscriber;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\MockObject\MockObject;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Tests parent traversal when adding templates to the component chooser.
 *
 * @group mercury_editor_templates
 * @coversDefaultClass \Drupal\mercury_editor_templates\EventSubscriber\LayoutParagraphsAllowedTypesSubscriber
 */
class LayoutParagraphsAllowedTypesSubscriberTest extends UnitTestCase {

  /**
   * Tests that root insertion does not look up an empty parent UUID.
   *
   * @covers ::addTemplates
   */
  public function testRootInsertion(): void {
    foreach (['', NULL] as $parent_uuid) {
      $layout = $this->createMock(LayoutParagraphsLayout::class);
      $layout->expects($this->never())->method('getComponentByUuid');

      $event = $this->event($layout, $parent_uuid);
      $this->subscriber()->addTemplates($event);

      $this->assertSame(['existing' => ['label' => 'Existing']], $event->getTypes());
    }
  }

  /**
   * Tests that nested traversal stops when it reaches the root.
   *
   * @covers ::addTemplates
   */
  public function testNestedInsertion(): void {
    $child = $this->createMock(LayoutParagraphsComponent::class);
    $child->method('getParentUuid')->willReturn('root');
    $root = $this->createMock(LayoutParagraphsComponent::class);
    $root->method('getParentUuid')->willReturn('');

    $layout = $this->createMock(LayoutParagraphsLayout::class);
    $layout->expects($this->exactly(2))
      ->method('getComponentByUuid')
      ->willReturnCallback(function ($uuid) use ($child, $root) {
        return match ($uuid) {
          'child' => $child,
          'root' => $root,
          default => throw new \InvalidArgumentException('Unexpected parent UUID.'),
        };
      });

    $event = $this->event($layout, 'child');
    $this->subscriber()->addTemplates($event);

    $this->assertSame(['existing' => ['label' => 'Existing']], $event->getTypes());
  }

  /**
   * Tests that an invalid nonempty parent UUID still raises an exception.
   *
   * @covers ::addTemplates
   */
  public function testInvalidParent(): void {
    $layout = $this->createMock(LayoutParagraphsLayout::class);
    $layout->expects($this->once())
      ->method('getComponentByUuid')
      ->with('missing')
      ->willThrowException(new \InvalidArgumentException('No component found with UUID missing.'));

    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('No component found with UUID missing.');
    $this->subscriber()->addTemplates($this->event($layout, 'missing'));
  }

  /**
   * Creates a chooser event with no templates or host entity required.
   */
  private function event(LayoutParagraphsLayout&MockObject $layout, ?string $parent_uuid): LayoutParagraphsAllowedTypesEvent {
    $layout->method('getSettings')->willReturn(['nesting_depth' => 1]);

    return new LayoutParagraphsAllowedTypesEvent(
      ['existing' => ['label' => 'Existing']],
      $layout,
      ['parent_uuid' => $parent_uuid, 'region' => ''],
    );
  }

  /**
   * Creates a subscriber with permission to use templates and empty storage.
   */
  private function subscriber(): LayoutParagraphsAllowedTypesSubscriber {
    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method('loadByProperties')->willReturn([]);
    $manager = $this->createMock(EntityTypeManagerInterface::class);
    $manager->method('getStorage')->with('me_template')->willReturn($storage);
    $account = $this->createMock(AccountInterface::class);
    $account->method('hasPermission')->with('use mercury editor templates')->willReturn(TRUE);

    return new LayoutParagraphsAllowedTypesSubscriber(new RequestStack(), $manager, $account);
  }

}
