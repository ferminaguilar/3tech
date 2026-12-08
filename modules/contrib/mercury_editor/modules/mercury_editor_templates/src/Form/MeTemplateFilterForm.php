<?php

namespace Drupal\mercury_editor_templates\Form;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\EntityTypeBundleInfoInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Provides a GET filter form for the Mercury Editor template listing page.
 */
class MeTemplateFilterForm extends FormBase {

  /**
   * The entity type manager.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected EntityTypeManagerInterface $entityTypeManager;

  /**
   * The entity type bundle info service.
   *
   * @var \Drupal\Core\Entity\EntityTypeBundleInfoInterface
   */
  protected EntityTypeBundleInfoInterface $entityTypeBundleInfo;

  /**
   * The current request.
   *
   * @var \Symfony\Component\HttpFoundation\Request
   */
  protected Request $request;

  /**
   * Constructs a new MeTemplateFilterForm.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entity_type_manager
   *   The entity type manager.
   * @param \Drupal\Core\Entity\EntityTypeBundleInfoInterface $entity_type_bundle_info
   *   The entity type bundle info service.
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The current request.
   */
  public function __construct(EntityTypeManagerInterface $entity_type_manager, EntityTypeBundleInfoInterface $entity_type_bundle_info, Request $request) {
    $this->entityTypeManager = $entity_type_manager;
    $this->entityTypeBundleInfo = $entity_type_bundle_info;
    $this->request = $request;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('entity_type.manager'),
      $container->get('entity_type.bundle.info'),
      $container->get('request_stack')->getCurrentRequest(),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    return 'me_template_filter_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state) {
    $filter_category = $this->request->query->get('filter_category', '');
    $filter_context = $this->request->query->get('filter_context', '');

    // Use GET so filters appear in the URL as plain query parameters.
    $form['#method'] = 'get';
    // Disable CSRF token — not needed for a read-only GET form.
    $form['#token'] = FALSE;
    // Remove form metadata from the URL after submit.
    $form['#after_build'][] = [static::class, 'removeFormMetadata'];
    $form['#attributes']['class'][] = 'me-template-filters';

    $category_options = ['' => $this->t('- All categories -')];
    foreach ($this->getDistinctCategories() as $cat) {
      $category_options[$cat] = $cat;
    }

    $context_options = ['' => $this->t('- All contexts -')];
    foreach ($this->getDistinctContextBundles() as $key => $label) {
      $context_options[$key] = $label;
    }

    $form['filter_category'] = [
      '#type' => 'select',
      '#title' => $this->t('Category'),
      '#options' => $category_options,
      '#default_value' => $filter_category,
    ];

    $form['filter_context'] = [
      '#type' => 'select',
      '#title' => $this->t('Context'),
      '#options' => $context_options,
      '#default_value' => $filter_context,
    ];

    $form['actions'] = [
      '#type' => 'actions',
    ];

    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Filter'),
      // Omit a name so the button value never appears in the query string.
      '#name' => '',
    ];

    if ($filter_category !== '' || $filter_context !== '') {
      $form['actions']['reset'] = [
        '#type' => 'link',
        '#title' => $this->t('Reset'),
        '#url' => Url::fromUserInput($this->request->getPathInfo()),
      ];
    }

    return $form;
  }

  /**
   * After-build callback: hides form metadata elements from the GET query.
   *
   * Drupal adds hidden fields (form_id, form_build_id, form_token) that would
   * otherwise be serialized into the URL on submit. Setting #access to FALSE
   * prevents them from being rendered.
   *
   * @param array $form
   *   The form render array.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The current form state.
   *
   * @return array
   *   The modified form render array.
   */
  public static function removeFormMetadata(array $form, FormStateInterface $form_state): array {
    foreach (['form_id', 'form_build_id', 'form_token'] as $key) {
      if (isset($form[$key])) {
        $form[$key]['#access'] = FALSE;
      }
    }
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    // Intentionally empty — the GET method handles navigation.
  }

  /**
   * Returns distinct category values from all templates.
   *
   * @return string[]
   *   An array of category strings.
   */
  protected function getDistinctCategories(): array {
    $storage = $this->entityTypeManager->getStorage('me_template');
    $ids = $storage
      ->getQuery()
      ->accessCheck(FALSE)
      ->exists('categories')
      ->execute();
    $categories = [];
    if ($ids) {
      /** @var \Drupal\mercury_editor_templates\Entity\MeTemplate[] $templates */
      $templates = $storage->loadMultiple($ids);
      foreach ($templates as $template) {
        foreach ($template->getCategories() as $cat) {
          $categories[$cat] = $cat;
        }
      }
    }
    ksort($categories);
    return array_values($categories);
  }

  /**
   * Returns distinct entity_type:bundle context combos present on templates.
   *
   * @return string[]
   *   Array keyed by "entity_type:bundle" with human-readable label values.
   */
  protected function getDistinctContextBundles(): array {
    $storage = $this->entityTypeManager->getStorage('me_template');
    $ids = $storage
      ->getQuery()
      ->accessCheck(FALSE)
      ->exists('contexts')
      ->execute();
    $bundles = [];
    if ($ids) {
      /** @var \Drupal\mercury_editor_templates\Entity\MeTemplate[] $templates */
      $templates = $storage->loadMultiple($ids);
      foreach ($templates as $template) {
        foreach ($template->getContexts() as $context) {
          $parts = explode(':', $context, 3);
          if (isset($parts[0], $parts[1])) {
            $key = $parts[0] . ':' . $parts[1];
            if (!isset($bundles[$key])) {
              try {
                $def = $this->entityTypeManager->getDefinition($parts[0]);
                $bundle_info = $this->entityTypeBundleInfo->getBundleInfo($parts[0]);
                $bundle_label = $bundle_info[$parts[1]]['label'] ?? $parts[1];
                $bundles[$key] = $def->getLabel() . ': ' . $bundle_label;
              }
              catch (\Exception) {
                $bundles[$key] = $key;
              }
            }
          }
        }
      }
    }
    asort($bundles);
    return $bundles;
  }

}
