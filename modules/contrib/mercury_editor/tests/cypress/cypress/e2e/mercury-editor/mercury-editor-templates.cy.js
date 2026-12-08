function openTemplateChooser(section) {
  const uuid = section.attr('data-uuid');
  cy.iframe('#me-preview')
    .find(`[data-uuid="${uuid}"] .layout__region--first .lpb-btn--add`)
    .click();
  cy.get('mercury-dialog[id^=lpb-dialog-][open] .lpb-component-list').should(
    'be.visible',
  );
}

function insertTemplate(label) {
  cy.contains(
    'mercury-dialog[id^=lpb-dialog-][open] .lpb-component-list a',
    label,
  ).click();
}

describe('Mercury Editor Templates e2e tests.', () => {
  before(() => {
    // Install the Mercury Editor Templates test module.
    cy.drush('en -y mercury_editor_templates_test');
    // Clear the cache.
    cy.drush('cr');
  });

  after(() => {
    // Uninstall the Mercury Editor Templates test module.
    cy.drush('pmu -y mercury_editor_templates_test');
    // Clear the cache.
    cy.drush('cr');
  });

  beforeEach(() => {
    // Login as admin.
    cy.loginUserByUid(1);
    // Give us a taller viewport to work with.
    cy.viewport(1000, 800);
  });

  it('deletes a component captured before the preview replaced its markup', () => {
    cy.visit('/node/add/me_test_ct');
    cy.meStateReady();
    cy.meAddComponent('me_test_section');
    cy.meSaveComponent().then((component) => {
      const selector = `[data-uuid="${component.attr('data-uuid')}"]`;
      cy.get('#me-preview')
        .its('0.contentWindow')
        .then((win) => {
          // Simulate fresh server markup, including Drupal behavior attachment.
          const replacement = component[0].cloneNode(true);
          replacement.removeAttribute('data-once');
          replacement.querySelectorAll('[data-once]').forEach((element) => {
            element.removeAttribute('data-once');
          });
          win.Drupal.detachBehaviors(component[0], win.drupalSettings);
          component[0].replaceWith(replacement);
          win.Drupal.attachBehaviors(replacement, win.drupalSettings);
          expect(component[0].isConnected).to.equal(false);
        });
      cy.get('#me-preview')
        .its('0.contentDocument.body')
        .find(selector)
        .should(($current) => {
          expect($current[0]).not.to.equal(component[0]);
        });
      cy.meDeleteComponent(component);
    });
  });

  it('deletes a section after an in-flight entity auto-update', () => {
    const events = [];
    let releaseUpdate;
    cy.visit('/node/add/me_test_ct');
    cy.meStateReady();
    cy.meAddComponent('me_test_section');
    cy.meSaveComponent().then((section) => {
      const uuid = section.attr('data-uuid');
      cy.get('.layout-paragraphs-component-form')
        .closest('mercury-dialog')
        .then(($dialog) => $dialog[0].close());
      cy.get('.me-entity-form').should('have.class', 'me-autosave-initialized');
      cy.intercept('POST', '**/mercury-editor/*', (req) => {
        const body = String(req.body);
        if (body.includes('queue-test') && !releaseUpdate) {
          req.on(
            'response',
            () =>
              new Promise((resolve) => {
                releaseUpdate = resolve;
                events.push('update held');
              }),
          );
          req.on('after:response', () => events.push('update answered'));
        }
      });
      cy.intercept('POST', `**/action/delete/${uuid}*`, (req) => {
        if (String(req.body).includes('form_build_id')) {
          events.push('delete sent');
          req.alias = 'deleteSection';
        }
      });

      cy.get('input[name="title[0][value]"]').type(' queue-test');
      cy.wrap(events, { timeout: 10000 }).should('include', 'update held');
      cy.iframe('#me-preview')
        .find(`[data-uuid="${uuid}"] .lpb-delete`)
        .first()
        .click({ force: true });
      cy.get(
        'mercury-dialog[id^=lpb-dialog-] [slot="footer"] .lpb-btn--confirm-delete',
      ).click();
      cy.then(() => releaseUpdate());
      cy.wait('@deleteSection').its('response.statusCode').should('eq', 200);
      cy.then(() => {
        expect(events).to.deep.equal([
          'update held',
          'update answered',
          'delete sent',
        ]);
      });
      cy.iframe('#me-preview')
        .find(`[data-uuid="${uuid}"]`)
        .should('not.exist');
      cy.get('body')
        .should('not.have.class', 'me-ajaxing')
        .and('not.have.class', 'me-preview-busy');
      cy.iframe('#me-preview')
        .find(`[data-uuid="${uuid}"]`)
        .should('not.exist');
      cy.meSavePage();
      cy.iframe('#me-preview')
        .find(`[data-uuid="${uuid}"]`)
        .should('not.exist');
    });
  });

  it('creates and inserts templates in several contexts', () => {
    // Create a new page.
    cy.visit('/node/add/me_test_ct');
    cy.meStateReady();
    // Add a two-column section with a text component in each column and save
    // it as a new templates.
    cy.meAddComponent('me_test_section');
    cy.meChooseLayout('layout_twocol');
    /* eslint-disable max-nested-callbacks */
    cy.meSaveComponent().then((section) => {
      cy.meAddComponent('me_test_text', {
        region: 'first',
        section,
      });
      cy.meSetCKEditor5Value('field_me_test_text', 'Left');
      cy.meSaveComponent().then((component) => {
        cy.iframe('#me-preview')
          .find(`[data-uuid="${component.attr('data-uuid')}"]`)
          .should('contain', 'Left');
      });

      cy.meSelectComponent(section.attr('data-uuid')).then(
        (selectedSection) => {
          cy.meAddComponent('me_test_text', {
            region: 'second',
            section: selectedSection,
          });
          cy.meSetCKEditor5Value('field_me_test_text', 'Right');
          cy.meSaveComponent().then((component) => {
            cy.iframe('#me-preview')
              .find(`[data-uuid="${component.attr('data-uuid')}"]`)
              .should('contain', 'Right');
          });
        },
      );
    });

    cy.meFindComponent(1).then((component) => {
      cy.get(component).find('.lpb-save-as-template').click({ force: true });

      cy.intercept({
        method: 'POST',
        pathname: /^(\/[a-z-]*)?\/mercury-editor\/save-as-template\/(.*)/,
        times: 1,
      }).as('saveTemplate');

      // Name and save the new template in the dialog.
      cy.get(
        'mercury-dialog[id^=lpb-dialog-] .me-template-dialog-form input[name="label[0][value]"]',
      )
        .first()
        .type('-- Mercury Editor Templates Test --');
      // Clear the auto-populated context so the template is universally available
      // (i.e. it appears in all LP pickers, including nested sections).
      cy.get(
        'mercury-dialog[id^=lpb-dialog-] input[name="contexts_wrapper[node][me_test_ct][enabled]"]',
      ).uncheck();
      cy.get(
        'mercury-dialog[id^=lpb-dialog-] [slot=footer] .lpb-btn--save',
      ).click();
      // Wait for the template dialog to fully close before proceeding.
      cy.get('.me-template-dialog-form').should('not.exist');

      cy.wait('@saveTemplate').its('response.statusCode').should('eq', 200);

      // Delete the section using the new click-based approach
      cy.meDeleteComponent(component);
    });

    // Add a new 3-column section.
    cy.meAddComponent('me_test_section');
    cy.meChooseLayout('layout_threecol_25_50_25');
    cy.meSaveComponent().then((section) => {
      // Insert the template AFTER the first section.
      cy.get(section).find('> .lpb-btn--add.after').click();
      insertTemplate('-- Mercury Editor Templates Test --');
      cy.iframe('#me-preview')
        .find('[data-layout]')
        .eq(0)
        .should('have.attr', 'data-layout', 'layout_threecol_25_50_25');
      cy.iframe('#me-preview')
        .find('[data-layout]')
        .eq(1)
        .should('have.attr', 'data-layout', 'layout_twocol');
      cy.get('body')
        .should('not.have.class', 'me-ajax-busy')
        .and('not.have.class', 'me-ajaxing');

      // Insert the template into the first region of the 3-column section.
      cy.iframe('#me-preview')
        .find(
          '[data-layout="layout_threecol_25_50_25"] .layout__region--first .lpb-btn--add',
        )
        .click({ force: true });
      insertTemplate('-- Mercury Editor Templates Test --');
      cy.iframe('#me-preview')
        .find('[data-layout="layout_threecol_25_50_25"]')
        .find('.layout__region--first')
        .find('[data-layout="layout_twocol"]')
        .should('exist');

      // Insert the template BEFORE the first section.
      cy.get('#me-preview')
        .its('0.contentWindow')
        .should('exist')
        .then((win) => {
          win.scrollTo(0, 0);
        });
      // Close the edit tray so the "before" button is visible.
      cy.get('#me-sidebar-toggle-btn').click();
      cy.meFindComponent(1)
        .find('> .lpb-btn--add.before')
        .click({ force: true });
      insertTemplate('-- Mercury Editor Templates Test --');
      cy.iframe('#me-preview')
        .find('[data-layout]')
        .eq(0)
        .should('have.attr', 'data-layout', 'layout_twocol');
      cy.iframe('#me-preview')
        .find('[data-layout]')
        .eq(1)
        .should('have.attr', 'data-layout', 'layout_threecol_25_50_25');

      cy.get('#me-sidebar-toggle-btn').click();

      // Tests the following use case:
      // 1. Save a page.
      // 2. Delete all sections from the page.
      // 3. Add a new section.
      // 4. Add a template into the first region of the new section.
      // 5. Save the page.
      // @see https://www.drupal.org/project/mercury_editor/issues/3398498#comment-15340845
      let reloadCompleted = false;
      // A delayed post-save reload must finish before another dialog opens.
      cy.intercept(
        {
          method: 'POST',
          pathname: /\/action\/edit\/[^/]+$/,
          times: 1,
        },
        (request) => {
          request.on('response', (response) => response.setDelay(1500));
          request.on('after:response', () => {
            reloadCompleted = true;
          });
        },
      );
      cy.meSavePage();
      cy.then(() => {
        expect(reloadCompleted, 'post-save component reload').to.equal(true);
      });
      cy.meFindComponent(1).then((component) => {
        cy.meDeleteComponent(component);
      });
      cy.meFindComponent(1).then((component) => {
        cy.meDeleteComponent(component);
      });
      cy.meFindComponent(1).then((component) => {
        cy.meDeleteComponent(component);
      });

      cy.meAddComponent('me_test_section');
      cy.meChooseLayout('layout_twocol');
      cy.meSaveComponent().then((newSection) => {
        openTemplateChooser(newSection);
        insertTemplate('-- Mercury Editor Templates Test --');
        cy.iframe('#me-preview')
          .find(`[data-uuid="${newSection.attr('data-uuid')}"]`)
          .find('.layout__region--first')
          .first()
          .should('contain', 'Left')
          .and('contain', 'Right');
        cy.meSavePage();
        cy.meFindComponent(1)
          .find('.layout__region--first')
          .first()
          .should('contain', 'Left')
          .and('contain', 'Right');
      });
    });
  });

  it('creates, edits, and deletes a template with Mercury Editor', () => {
    // Create a new term.
    cy.visit('me-template/add');
    cy.meStateReady();
    // Tests that syncing the title field works.
    cy.get('input[name="label[0][value]"]').clear();
    cy.get('input[name="label[0][value]"]').type(
      '-- Mercury Editor Templates Test --',
    );
    cy.iframe('#me-preview')
      .find('.page-title')
      .contains('-- Mercury Editor Templates Test --');

    cy.basicMercuryEditorInteractions();
    cy.meDeletePage();
  });
});

describe('Mercury Editor Template Categories e2e tests.', () => {
  const CATEGORY_LABEL = '-- Category Template Test --';
  const UNCATEGORIZED_LABEL = '-- Uncategorized Template Test --';
  const CATEGORY = 'TestCategory';

  function deleteCategoryTemplates() {
    cy.drushPhpEval(
      `$s = \\Drupal::entityTypeManager()->getStorage('me_template'); $ids = $s->getQuery()->accessCheck(FALSE)->condition('label', ['${CATEGORY_LABEL}', '${UNCATEGORIZED_LABEL}'], 'IN')->execute(); $s->delete($s->loadMultiple($ids));`,
    );
  }

  function createTemplate(label, categories = []) {
    const values = {
      label,
      status: 1,
    };
    if (categories.length) {
      values.categories = categories.map((value) => ({ value }));
    }
    cy.drushPhpEval(
      `$values = json_decode('${JSON.stringify(values)}', TRUE); $t = \\Drupal::entityTypeManager()->getStorage('me_template')->create($values); $t->save();`,
    );
  }

  before(() => {
    cy.drush('en -y mercury_editor_templates_test');
    cy.drush('cr');
  });

  beforeEach(() => {
    deleteCategoryTemplates();
    cy.loginUserByUid(1);
    cy.viewport(1000, 800);
  });

  it('creates a categorized template that appears under its category', () => {
    // Create a template with a category via the admin form.
    cy.visit('/me-template/add');
    cy.meStateReady();
    cy.get('input[name="label[0][value]"]').type(CATEGORY_LABEL);

    // Fill the first categories textfield (the multi-value widget).
    cy.get('input[name="categories[0][value]"]').type(CATEGORY);

    cy.meSavePage();

    // Verify the template is listed on the admin page.
    cy.visit('/admin/content/me-template');
    cy.get('table').should('contain', CATEGORY_LABEL);
    cy.get('table').should('contain', CATEGORY);

    // Verify the template appears prefixed with the category in the insert UI.
    cy.visit('/node/add/me_test_ct');
    cy.meStateReady();
    cy.meAddComponent('me_test_section');
    cy.meChooseLayout('layout_twocol');
    cy.meSaveComponent().then((section) => {
      // Open the add component menu in a region.
      openTemplateChooser(section);
      // The category becomes an <h4> subgroup heading; the link shows the
      // bare template name without the "Category: " prefix.
      cy.get('.lpb-component-list__subgroup-label')
        .contains(CATEGORY)
        .should('exist');
      cy.get('a').contains(CATEGORY_LABEL).should('exist');
      cy.get('a')
        .contains(`${CATEGORY}: ${CATEGORY_LABEL}`)
        .should('not.exist');
    });
  });

  it('verifies uncategorized templates appear without prefix', () => {
    // Create a fresh uncategorized template — prior describe blocks may have
    // cleaned up any templates from earlier in the suite.
    cy.visit('/me-template/add');
    cy.meStateReady();
    cy.get('input[name="label[0][value]"]').type(UNCATEGORIZED_LABEL);
    cy.meSavePage();

    // Verify it appears in the picker without any category prefix.
    cy.visit('/node/add/me_test_ct');
    cy.meStateReady();
    cy.meAddComponent('me_test_section');
    cy.meChooseLayout('layout_twocol');
    cy.meSaveComponent().then((section) => {
      openTemplateChooser(section);
      // The uncategorized template should appear without any colon prefix.
      cy.get('a').contains(UNCATEGORIZED_LABEL).should('exist');
      cy.get('a').contains(`: ${UNCATEGORIZED_LABEL}`).should('not.exist');
    });
  });

  it('renders categorized and uncategorized templates in the correct order', () => {
    createTemplate(CATEGORY_LABEL, [CATEGORY]);
    createTemplate(UNCATEGORIZED_LABEL);
    cy.visit('/node/add/me_test_ct');
    cy.meStateReady();
    cy.meAddComponent('me_test_section');
    cy.meChooseLayout('layout_twocol');
    cy.meSaveComponent().then((section) => {
      openTemplateChooser(section);
      // Named category produces an <h4> subgroup heading.
      cy.get('.lpb-component-list__subgroup-label')
        .contains(CATEGORY)
        .should('exist');
      // Categorized template appears with its bare label inside the subgroup.
      cy.get('a').contains(CATEGORY_LABEL).should('exist');
      // Uncategorized template appears without any subgroup heading of its own.
      cy.get('a').contains(UNCATEGORIZED_LABEL).should('exist');
      // Uncategorized items come before named-category items in the list.
      cy.get('.lpb-component-list__item').should(($items) => {
        const labels = [...$items].map((el) => el.textContent.trim());
        const uncatIdx = labels.findIndex((l) =>
          l.includes(UNCATEGORIZED_LABEL),
        );
        const catIdx = labels.findIndex((l) => l.includes(CATEGORY_LABEL));
        expect(uncatIdx).to.be.greaterThan(-1);
        expect(catIdx).to.be.greaterThan(-1);
        expect(uncatIdx).to.be.lessThan(catIdx);
      });
    });
  });

  it('filters the admin listing by category', () => {
    createTemplate(CATEGORY_LABEL, [CATEGORY]);
    createTemplate(UNCATEGORIZED_LABEL);
    cy.visit(`/admin/content/me-template?filter_category=${CATEGORY}`);
    cy.get('table').should('contain', CATEGORY_LABEL);
    // An uncategorized template should not appear in this filtered view.
    cy.get('table').should('not.contain', UNCATEGORIZED_LABEL);
  });

  after(() => {
    cy.drush('pmu -y mercury_editor_templates_test');
    cy.drush('cr');
  });
});

describe('Mercury Editor Template Contextual Availability e2e tests.', () => {
  const SCOPED_LABEL = '-- Context Scoped Template --';
  const UNIVERSAL_LABEL = '-- Universal Template Test --';

  function deleteContextTemplates() {
    cy.drushPhpEval(
      `$s = \\Drupal::entityTypeManager()->getStorage('me_template'); $ids = $s->getQuery()->accessCheck(FALSE)->condition('label', ['${SCOPED_LABEL}', '${UNIVERSAL_LABEL}'], 'IN')->execute(); $s->delete($s->loadMultiple($ids));`,
    );
  }

  function createContextTemplate(label, context = null) {
    const values = {
      label,
      status: 1,
    };
    if (context) {
      values.contexts = [{ value: context }];
    }
    cy.drushPhpEval(
      `$values = json_decode('${JSON.stringify(values)}', TRUE); $t = \\Drupal::entityTypeManager()->getStorage('me_template')->create($values); $t->save();`,
    );
  }

  before(() => {
    cy.drush('en -y mercury_editor_templates_test');
    cy.drush('cr');
  });

  beforeEach(() => {
    deleteContextTemplates();
    cy.loginUserByUid(1);
    cy.viewport(1000, 800);
  });

  it('creates a context-scoped template and verifies visibility', () => {
    // Create a template scoped to the me_test_ct bundle via the admin form.
    cy.visit('/me-template/add');
    cy.meStateReady();
    cy.get('input[name="label[0][value]"]').type(SCOPED_LABEL);

    // Expand the "Template Availability" details and enable me_test_ct bundle.
    cy.get('details').find('summary').contains('Template Availability').click();
    // The bundle checkbox for me_test_ct is inside the contexts_wrapper fieldset.
    cy.get('input[name="contexts_wrapper[node][me_test_ct][enabled]"]').check();

    cy.meSavePage();

    // Verify: template appears when editing a me_test_ct node.
    cy.visit('/node/add/me_test_ct');
    cy.meStateReady();
    cy.meAddComponent('me_test_section');
    cy.meChooseLayout('layout_twocol');
    cy.meSaveComponent().then((section) => {
      openTemplateChooser(section);
      cy.get('a').contains(SCOPED_LABEL).should('exist');
    });
  });

  it('verifies a context-scoped template does not appear on other bundles', () => {
    createContextTemplate(SCOPED_LABEL, 'node:me_test_ct');
    // Visit a node of a different content type (me_test_ct_2) — the template
    // is scoped to node:me_test_ct so it must not appear here.
    cy.visit('/node/add/me_test_ct_2');
    cy.meStateReady();
    cy.meAddComponent('me_test_section');
    cy.meChooseLayout('layout_twocol');
    cy.meSaveComponent().then((section) => {
      openTemplateChooser(section);
      cy.get('a').contains(SCOPED_LABEL).should('not.exist');
      cy.meCloseDialog();
    });
  });

  it('verifies a template with no context appears everywhere', () => {
    // Create a universal (no-context) template for this test.
    cy.visit('/me-template/add');
    cy.meStateReady();
    cy.get('input[name="label[0][value]"]').type(UNIVERSAL_LABEL);
    cy.meSavePage();

    // A universal template must appear on a different node content type
    // (me_test_ct_2) — proving it is not limited by bundle context.
    cy.visit('/node/add/me_test_ct_2');
    cy.meStateReady();
    cy.meAddComponent('me_test_section');
    cy.meChooseLayout('layout_twocol');
    cy.meSaveComponent().then((section) => {
      openTemplateChooser(section);
      cy.get('a').contains(UNIVERSAL_LABEL).should('exist');
      cy.meCloseDialog();
    });
  });

  it('pre-populates context when saving a template from the editor', () => {
    // Create a node, add a section, save it as a template. The "Save as template"
    // dialog should open a form with the context pre-populated for node:me_test_ct.
    cy.visit('/node/add/me_test_ct');
    cy.meStateReady();
    cy.meAddComponent('me_test_section');
    cy.meChooseLayout('layout_twocol');
    cy.meSaveComponent().then((section) => {
      cy.meSelectComponent(section.attr('data-uuid')).then(
        (selectedSection) => {
          cy.get(selectedSection)
            .find('.lpb-save-as-template')
            .click({ force: true });
        },
      );

      // In the dialog, the context checkbox for node:me_test_ct should be
      // pre-checked (pre-populated from the current layout context).
      cy.get('mercury-dialog[id^=lpb-dialog-]')
        .find('input[name="contexts_wrapper[node][me_test_ct][enabled]"]')
        .should('be.checked');
    });
  });

  it('filters the admin listing by context', () => {
    createContextTemplate(SCOPED_LABEL, 'node:me_test_ct');
    createContextTemplate(UNIVERSAL_LABEL);
    cy.visit('/admin/content/me-template?filter_context=node%3Ame_test_ct');
    cy.get('table').should('contain', SCOPED_LABEL);
    // A universal template (no context) should not appear in this filtered view.
    cy.get('table').should('not.contain', UNIVERSAL_LABEL);
  });

  after(() => {
    cy.drush('pmu -y mercury_editor_templates_test');
    cy.drush('cr');
  });
});

describe('Mercury Editor Template Context Scenarios.', () => {
  const TEMPLATE_LABEL = '-- Context Scenario Test --';

  function deleteTemplatesByLabel(label) {
    cy.drushPhpEval(
      `$s = \\Drupal::entityTypeManager()->getStorage('me_template'); $ids = $s->getQuery()->accessCheck(FALSE)->condition('label', '${label}')->execute(); $s->delete($s->loadMultiple($ids));`,
    );
  }

  before(() => {
    cy.drush('en -y mercury_editor_templates_test');
    cy.drush('cr');
  });

  after(() => {
    cy.drush('pmu -y mercury_editor_templates_test');
    cy.drush('cr');
  });

  beforeEach(() => {
    deleteTemplatesByLabel(TEMPLATE_LABEL);
    cy.loginUserByUid(1);
    cy.viewport(1000, 800);
  });

  it('Scenario 2: context scoped to node:me_test_ct — not available on other bundles', () => {
    // Create a template scoped to node:me_test_ct.
    cy.drushPhpEval(
      `$t = \\Drupal::entityTypeManager()->getStorage('me_template')->create(['label' => '${TEMPLATE_LABEL}', 'status' => 1, 'contexts' => [['value' => 'node:me_test_ct']]]); $t->save();`,
    );

    // Verify it appears on node:me_test_ct.
    cy.visit('/node/add/me_test_ct');
    cy.meStateReady();
    cy.meAddComponent('me_test_section');
    cy.meChooseLayout('layout_twocol');
    cy.meSaveComponent().then((section) => {
      openTemplateChooser(section);
      cy.get('a').contains(TEMPLATE_LABEL).should('exist');
      cy.meCloseDialog();
    });

    // Verify it does NOT appear on node:me_test_ct_2 (different node bundle).
    cy.visit('/node/add/me_test_ct_2');
    cy.meStateReady();
    cy.meAddComponent('me_test_section');
    cy.meChooseLayout('layout_twocol');
    cy.meSaveComponent().then((section) => {
      openTemplateChooser(section);
      cy.get('a').contains(TEMPLATE_LABEL).should('not.exist');
      cy.meCloseDialog();
    });
  });

  it('Scenario 3: context scoped to field_me_test_content — not available on field_me_test_content_2', () => {
    // Create a template scoped to the specific field.
    cy.drushPhpEval(
      `$t = \\Drupal::entityTypeManager()->getStorage('me_template')->create(['label' => '${TEMPLATE_LABEL}', 'status' => 1, 'contexts' => [['value' => 'node:me_test_ct:field_me_test_content']]]); $t->save();`,
    );

    cy.visit('/node/add/me_test_ct');
    cy.meStateReady();

    cy.iframe('#me-preview').find('.lp-builder').should('have.length', 2);

    // Re-query each builder because preview updates can regenerate its ID.
    cy.iframe('#me-preview')
      .find('.lp-builder')
      .eq(0)
      .find('.lpb-btn--add')
      .first()
      .click({ force: true });
    cy.get('mercury-dialog[id^=lpb-dialog-][open] .lpb-component-list')
      .should('be.visible')
      .contains('a', TEMPLATE_LABEL)
      .should('exist');
    cy.meCloseDialog();

    cy.iframe('#me-preview')
      .find('.lp-builder')
      .eq(1)
      .find('.lpb-btn--add')
      .first()
      .click({ force: true });
    cy.get('mercury-dialog[id^=lpb-dialog-][open] .lpb-component-list')
      .should('be.visible')
      .contains('a', TEMPLATE_LABEL)
      .should('not.exist');
    cy.meCloseDialog();
  });
});
