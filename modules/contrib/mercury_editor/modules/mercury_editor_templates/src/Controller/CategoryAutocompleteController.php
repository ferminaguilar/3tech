<?php

namespace Drupal\mercury_editor_templates\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Provides autocomplete suggestions for Mercury Editor template categories.
 */
class CategoryAutocompleteController extends ControllerBase {

  /**
   * Constructs a CategoryAutocompleteController.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entity_type_manager
   *   The entity type manager.
   */
  public function __construct(
    EntityTypeManagerInterface $entity_type_manager,
  ) {
    $this->entityTypeManager = $entity_type_manager;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('entity_type.manager'),
    );
  }

  /**
   * Returns JSON autocomplete suggestions for template categories.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The current request.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   A JSON response containing matching category suggestions.
   */
  public function autocomplete(Request $request): JsonResponse {
    $input = $request->query->get('q', '');
    $matches = [];

    $query = $this->entityTypeManager->getStorage('me_template')
      ->getQuery()
      ->accessCheck(FALSE)
      ->condition('categories', '%' . $input . '%', 'LIKE')
      ->range(0, 50);
    $ids = $query->execute();

    $seen = [];
    if ($ids) {
      /** @var \Drupal\mercury_editor_templates\Entity\MeTemplate[] $templates */
      $templates = $this->entityTypeManager->getStorage('me_template')->loadMultiple($ids);
      foreach ($templates as $template) {
        foreach ($template->getCategories() as $category) {
          if (!isset($seen[$category]) && ($input === '' || stripos($category, $input) !== FALSE)) {
            $seen[$category] = TRUE;
            $matches[] = ['value' => $category, 'label' => $category];
          }
        }
      }
    }

    usort($matches, fn($a, $b) => strcasecmp($a['label'], $b['label']));

    return new JsonResponse($matches);
  }

}
