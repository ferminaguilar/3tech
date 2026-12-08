<?php

namespace Drupal\mercury_editor_templates;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityChangedInterface;
use Drupal\user\EntityOwnerInterface;

/**
 * Provides an interface defining a Mercury Editor template entity type.
 */
interface MeTemplateInterface extends ContentEntityInterface, EntityOwnerInterface, EntityChangedInterface {

  /**
   * Returns the template's categories.
   *
   * @return string[]
   *   An array of category strings.
   */
  public function getCategories(): array;

  /**
   * Returns the template's context strings.
   *
   * @return string[]
   *   An array of context strings in "entity_type:bundle" or
   *   "entity_type:bundle:field_name" format.
   */
  public function getContexts(): array;

}
