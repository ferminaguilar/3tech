<?php

namespace Drupal\mercury_editor_templates\Entity;

use Drupal\Core\Entity\ContentEntityForm;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Session\AccountInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Form controller for the Mercury Editor template entity edit forms.
 */
class MeTemplateForm extends ContentEntityForm {

  /**
   * The entity field manager.
   */
  protected EntityFieldManagerInterface $entityFieldManager;

  /**
   * The current user.
   */
  protected AccountInterface $currentUser;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    $instance = parent::create($container);
    $instance->configFactory = $container->get('config.factory');
    $instance->entityTypeManager = $container->get('entity_type.manager');
    $instance->entityFieldManager = $container->get('entity_field.manager');
    $instance->currentUser = $container->get('current_user');
    return $instance;
  }

  /**
   * Returns TRUE if the current user can edit template metadata.
   */
  protected function userCanEditMetadata(): bool {
    return $this->currentUser->hasPermission('edit mercury editor template')
      || $this->currentUser->hasPermission('administer mercury editor template');
  }

  /**
   * {@inheritdoc}
   */
  public function form(array $form, FormStateInterface $form_state) {
    $form = parent::form($form, $form_state);

    if ($this->userCanEditMetadata()) {
      // Add autocomplete to each textfield in the multi-value categories
      // widget.
      if (isset($form['categories']['widget'])) {
        foreach ($form['categories']['widget'] as $key => &$item) {
          if (is_numeric($key) && !empty($item['value']['#type'])
            && $item['value']['#type'] === 'textfield') {
            $item['value']['#autocomplete_route_name'] = 'mercury_editor_templates.category_autocomplete';
          }
        }
      }
      // Add context selection fieldset.
      $form['contexts_wrapper'] = $this->buildContextsWidget();
    }
    else {
      // Create-only users see a select list of existing categories only.
      unset($form['categories']);
      $form['categories_select'] = $this->buildCategoriesSelectWidget();
    }

    return $form;
  }

  /**
   * Builds the context selection widget.
   */
  protected function buildContextsWidget(): array {
    $config = $this->configFactory->get('mercury_editor.settings');
    $bundles = $config->get('bundles') ?: [];

    /** @var \Drupal\mercury_editor_templates\Entity\MeTemplate $me_template */
    $me_template = $this->entity;
    $element = [
      '#type' => 'details',
      '#title' => $this->t('Template Availability'),
      '#description' => $this->t('Limit this template to specific content types and fields. If no contexts are selected, the template will be available everywhere.'),
      '#open' => !empty($me_template->getContexts()),
      '#tree' => TRUE,
      '#weight' => 20,
    ];

    if (empty($bundles)) {
      $element['notice'] = [
        '#markup' => $this->t('<p>No bundles are configured for Mercury Editor. Configure bundles at <a href=":url">Mercury Editor Settings</a>.</p>', [
          ':url' => '/admin/config/content/mercury-editor',
        ]),
      ];
      return $element;
    }

    // Entity types that should never appear in Template Availability.
    $excluded_entity_types = ['me_template'];

    foreach ($bundles as $entity_type_id => $entity_type_bundles) {
      if (empty($entity_type_bundles) || in_array($entity_type_id, $excluded_entity_types, TRUE)) {
        continue;
      }
      try {
        $entity_type_def = $this->entityTypeManager->getDefinition($entity_type_id);
      }
      catch (\Exception $e) {
        continue;
      }
      $bundle_info = $this->entityTypeBundleInfo->getBundleInfo($entity_type_id);
      $element[$entity_type_id] = [
        '#type' => 'fieldset',
        '#title' => $entity_type_def->getLabel(),
      ];
      foreach ($entity_type_bundles as $bundle_id) {
        if (empty($bundle_id)) {
          continue;
        }
        $bundle_label = $bundle_info[$bundle_id]['label'] ?? $bundle_id;
        $element[$entity_type_id][$bundle_id] = [
          '#type' => 'container',
          '#attributes' => ['class' => ['me-template-context-bundle']],
        ];
        $element[$entity_type_id][$bundle_id]['enabled'] = [
          '#type' => 'checkbox',
          '#title' => $bundle_label,
          '#default_value' => $this->isBundleEnabled($entity_type_id, $bundle_id) ? 1 : 0,
        ];
        $lp_fields = $this->getLpFields($entity_type_id, $bundle_id);
        if (count($lp_fields) > 1) {
          $element[$entity_type_id][$bundle_id]['fields'] = [
            '#type' => 'checkboxes',
            '#title' => $this->t('Specific fields'),
            '#description' => $this->t('Leave unchecked to apply to all fields in this bundle.'),
            '#options' => $lp_fields,
            '#default_value' => $this->getSelectedFieldsFromContext($entity_type_id, $bundle_id),
            '#states' => [
              'visible' => [
                ':input[name="contexts_wrapper[' . $entity_type_id . '][' . $bundle_id . '][enabled]"]' => ['checked' => TRUE],
              ],
            ],
          ];
        }
      }
    }

    return $element;
  }

  /**
   * Builds the categories select widget for create-only users.
   */
  protected function buildCategoriesSelectWidget(): array {
    $existing_categories = $this->getExistingCategories();
    $options = array_combine($existing_categories, $existing_categories) ?: [];
    /** @var \Drupal\mercury_editor_templates\Entity\MeTemplate $me_template */
    $me_template = $this->entity;
    return [
      '#type' => 'select',
      '#title' => $this->t('Categories'),
      '#description' => $this->t('Assign categories to group this template in the insert UI.'),
      '#options' => $options,
      '#multiple' => TRUE,
      '#default_value' => $me_template->getCategories(),
      '#weight' => 5,
      '#size' => max(4, min(count($options) + 1, 8)),
    ];
  }

  /**
   * Returns whether a bundle has been enabled as a context for this template.
   */
  protected function isBundleEnabled(string $entity_type_id, string $bundle_id): bool {
    /** @var \Drupal\mercury_editor_templates\Entity\MeTemplate $me_template */
    $me_template = $this->entity;
    foreach ($me_template->getContexts() as $context) {
      $parts = explode(':', $context, 3);
      if (isset($parts[0], $parts[1]) && $parts[0] === $entity_type_id && $parts[1] === $bundle_id) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Returns field names currently selected as contexts for the given bundle.
   */
  protected function getSelectedFieldsFromContext(string $entity_type_id, string $bundle_id): array {
    /** @var \Drupal\mercury_editor_templates\Entity\MeTemplate $me_template */
    $me_template = $this->entity;
    $selected = [];
    foreach ($me_template->getContexts() as $context) {
      $parts = explode(':', $context, 3);
      if (count($parts) === 3 && $parts[0] === $entity_type_id && $parts[1] === $bundle_id) {
        $selected[] = $parts[2];
      }
    }
    return $selected;
  }

  /**
   * Returns entity_reference_revisions-to-paragraph field names for a bundle.
   */
  protected function getLpFields(string $entity_type_id, string $bundle_id): array {
    $fields = [];
    try {
      foreach ($this->entityFieldManager->getFieldDefinitions($entity_type_id, $bundle_id) as $field_name => $definition) {
        if ($definition->getType() === 'entity_reference_revisions'
          && $definition->getSetting('target_type') === 'paragraph') {
          $fields[$field_name] = $definition->getLabel() . ' (' . $field_name . ')';
        }
      }
    }
    catch (\Exception $e) {
      // Ignore errors for unknown entity types or bundles.
    }
    return $fields;
  }

  /**
   * Returns all distinct category values from existing templates.
   */
  protected function getExistingCategories(): array {
    $ids = $this->entityTypeManager->getStorage('me_template')
      ->getQuery()
      ->accessCheck(FALSE)
      ->exists('categories')
      ->execute();
    $categories = [];
    if ($ids) {
      /** @var \Drupal\mercury_editor_templates\Entity\MeTemplate[] $loaded_templates */
      $loaded_templates = $this->entityTypeManager->getStorage('me_template')->loadMultiple($ids);
      foreach ($loaded_templates as $template) {
        foreach ($template->getCategories() as $cat) {
          $categories[$cat] = $cat;
        }
      }
    }
    ksort($categories);
    return array_values($categories);
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state) {
    parent::validateForm($form, $form_state);
    if (!$this->userCanEditMetadata()) {
      $selected = array_filter((array) $form_state->getValue('categories_select', []));
      if (!empty($selected)) {
        $existing = array_flip($this->getExistingCategories());
        foreach ($selected as $value) {
          if (!isset($existing[$value])) {
            $form_state->setError($form['categories_select'], $this->t('Invalid category selected.'));
            break;
          }
        }
      }
    }
  }

  /**
   * {@inheritdoc}
   */
  protected function copyFormValuesToEntity(EntityInterface $entity, array $form, FormStateInterface $form_state) {
    /** @var \Drupal\mercury_editor_templates\Entity\MeTemplate $entity */
    if (!$this->userCanEditMetadata()) {
      // Clear any injected categories POST data before widget extraction.
      $form_state->unsetValue('categories');
    }
    parent::copyFormValuesToEntity($entity, $form, $form_state);

    if (!$this->userCanEditMetadata()) {
      // Set categories from the validated select widget.
      $selected = array_values(array_filter((array) $form_state->getValue('categories_select', [])));
      $entity->set('categories', $selected);
    }
    else {
      // Build context strings from the contexts_wrapper form values.
      $contexts = [];
      foreach ((array) $form_state->getValue('contexts_wrapper', []) as $entity_type_id => $bundles) {
        if (!is_array($bundles)) {
          continue;
        }
        foreach ($bundles as $bundle_id => $bundle_data) {
          if (!is_array($bundle_data) || empty($bundle_data['enabled'])) {
            continue;
          }
          $selected_fields = isset($bundle_data['fields'])
            ? array_keys(array_filter((array) $bundle_data['fields']))
            : [];
          if (empty($selected_fields)) {
            $contexts[] = "$entity_type_id:$bundle_id";
          }
          else {
            foreach ($selected_fields as $field_name) {
              $contexts[] = "$entity_type_id:$bundle_id:$field_name";
            }
          }
        }
      }
      $entity->set('contexts', $contexts);
    }
  }

  /**
   * {@inheritdoc}
   */
  public function save(array $form, FormStateInterface $form_state) {
    $result = parent::save($form, $form_state);

    $entity = $this->getEntity();

    $message_arguments = ['%label' => $entity->toLink()->toString()];
    $logger_arguments = [
      '%label' => $entity->label(),
      'link' => $entity->toLink($this->t('View'))->toString(),
    ];

    switch ($result) {
      case SAVED_NEW:
        $this->messenger()->addStatus($this->t('New Mercury Editor template %label has been created.', $message_arguments));
        $this->logger('layout_paragraphs_templates')->notice('Created new Mercury Editor template %label', $logger_arguments);
        break;

      case SAVED_UPDATED:
        $this->messenger()->addStatus($this->t('The Mercury Editor template %label has been updated.', $message_arguments));
        $this->logger('layout_paragraphs_templates')->notice('Updated Mercury Editor template %label.', $logger_arguments);
        break;
    }

    $form_state->setRedirect('entity.me_template.canonical', ['me_template' => $entity->id()]);

    return $result;
  }

}
