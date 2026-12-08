<?php

namespace Drupal\mercury_editor_templates\EventSubscriber;

use Drupal\Core\Url;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Drupal\layout_paragraphs\Event\LayoutParagraphsAllowedTypesEvent;

/**
 * Class definition for LayoutParagraphsAllowedTypesSubscriber.
 */
class LayoutParagraphsAllowedTypesSubscriber implements EventSubscriberInterface {


  /**
   * The request stack service.
   *
   * @var \Symfony\Component\HttpFoundation\Request
   */
  protected $request;

  /**
   * Class constructor.
   *
   * @param \Symfony\Component\HttpFoundation\RequestStack $request_stack
   *   The request stack service.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager service.
   * @param \Drupal\Core\Session\AccountInterface $currentUser
   *   The current user.
   */
  public function __construct(
    RequestStack $request_stack,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected AccountInterface $currentUser,
  ) {
    $this->request = $request_stack->getCurrentRequest();
  }

  /**
   * {@inheritDoc}
   */
  public static function getSubscribedEvents(): array {
    return [
      LayoutParagraphsAllowedTypesEvent::EVENT_NAME => 'addTemplates',
    ];
  }

  /**
   * Adds templates to the allowed types.
   *
   * @param \Drupal\layout_paragraphs\Event\LayoutParagraphsAllowedTypesEvent $event
   *   The allowed types event.
   */
  public function addTemplates(LayoutParagraphsAllowedTypesEvent $event) {

    if (!$this->currentUser->hasPermission('use mercury editor templates')) {
      return;
    }

    $parent_uuid = $event->getParentUuid();
    $types = $event->getTypes();
    $layout = $event->getLayout();
    $settings = $layout->getSettings();

    $depth = 0;
    $max_depth_exceeded = FALSE;
    while ($parent_uuid && ($parent = $layout->getComponentByUuid($parent_uuid))) {
      $depth++;
      $parent_uuid = $parent->getParentUuid();
    }
    if ($depth > $settings['nesting_depth']) {
      $max_depth_exceeded = TRUE;
    }

    // Gather contextual information for filtering.
    $entity = $layout->getEntity();
    $context_entity_type = $entity ? $entity->getEntityTypeId() : NULL;
    $context_bundle = $entity ? $entity->bundle() : NULL;
    $context_field = method_exists($layout, 'getFieldName') ? $layout->getFieldName() : NULL;

    /** @var \Drupal\mercury_editor_templates\Entity\MeTemplate[] $templates */
    $templates = $this->entityTypeManager->getStorage('me_template')->loadByProperties(['status' => 1]);
    if (count($templates)) {
      $template_types = [];
      foreach ($templates as $template) {
        $skip_template = FALSE;
        $paragraphs = $template->content->referencedEntities();
        // Check if any of the paragraphs in the template are a layout.
        foreach ($paragraphs as $paragraph) {
          $behaviors = $paragraph->getAllBehaviorSettings();
          $is_layout = isset($behaviors['layout_paragraphs']) &&
            array_key_exists('layout', $behaviors['layout_paragraphs']);
          if ($is_layout && $max_depth_exceeded) {
            // If we are nested past the max depth and any of the paragraphs
            // has a layout_paragraphs behavior, skip this template.
            $skip_template = TRUE;
            break;
          }
        }
        if ($skip_template) {
          continue;
        }

        // Filter by context: if the template has contexts set, only show it
        // when the current entity type/bundle/field matches.
        $contexts = $template->getContexts();
        if (!empty($contexts) && $context_entity_type && $context_bundle) {
          $context_match = FALSE;
          foreach ($contexts as $context_string) {
            $parts = explode(':', $context_string, 3);
            if ($parts[0] !== $context_entity_type || $parts[1] !== $context_bundle) {
              continue;
            }
            // Bundle-only context: matches any field.
            if (count($parts) === 2) {
              $context_match = TRUE;
              break;
            }
            // Field-specific context: only match when field name is provided.
            if (count($parts) === 3 && $context_field !== NULL && $parts[2] === $context_field) {
              $context_match = TRUE;
              break;
            }
          }
          if (!$context_match) {
            continue;
          }
        }

        $url = Url::fromRoute('mercury_editor_templates.insert_template', [
          'layout_paragraphs_layout' => $event->getLayout()->id(),
          'me_template' => $template->id(),
        ], ['query' => $this->request->query->all()]);

        // Build one entry per category (prefixed label), or one unprefixed
        // entry if the template has no categories. Entries are collected and
        // sorted alphabetically so categories cluster naturally.
        $categories = $template->getCategories();
        if (empty($categories)) {
          $template_types['me_template_' . $template->id()] = [
            'id' => 'me_template_' . $template->id(),
            'label' => $template->label(),
            'image' => FALSE,
            'is_section' => FALSE,
            'is_template' => TRUE,
            'url_object' => $url,
          ];
        }
        else {
          foreach ($categories as $category) {
            $key = 'me_template_' . $template->id() . '_cat_' . md5($category);
            $template_types[$key] = [
              'id' => $key,
              'label' => $category . ': ' . $template->label(),
              'image' => FALSE,
              'is_section' => FALSE,
              'is_template' => TRUE,
              'url_object' => $url,
            ];
          }
        }
      }

      // Sort template entries alphabetically so categories cluster together.
      uasort($template_types, fn($a, $b) => strcasecmp($a['label'], $b['label']));

      $event->setTypes($types + $template_types);
    }
  }

}
