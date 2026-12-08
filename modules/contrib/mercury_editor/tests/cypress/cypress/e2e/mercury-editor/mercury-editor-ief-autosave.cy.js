Cypress.config('defaultCommandTimeout', 10000);

const FORM = '.layout-paragraphs-component-form';
const WIDGET = `${FORM} [data-drupal-selector="edit-field-me-test-ief"]`;
const TITLE = `${FORM} [name="field_me_test_title[0][value]"]`;
const ROWS = `${WIDGET} .ief-row-entity`;
const NEW_NAME = `${WIDGET} input[name$="[name][0][value]"]`;
const EXISTING_NAME = `${WIDGET} input.form-autocomplete`;

const preview = () => cy.get('#me-preview').its('0.contentDocument.body');

const openSavedComponent = () => {
  cy.meSaveComponent().then((component) => {
    cy.meSelectComponent(component.attr('data-uuid'));
  });
  cy.get(FORM).should('have.class', 'me-autosave-initialized');
};

const updateTitle = (title) => {
  cy.intercept({ method: 'POST', pathname: /\/mercury-editor\// }, (req) => {
    const values = new URLSearchParams(req.body);
    if (
      values.get('_triggering_element_name') === 'op' &&
      values.get('field_me_test_title[0][value]') === title
    ) {
      req.alias = 'autoUpdate';
    }
  });
  cy.get(TITLE).clear().type(title, { delay: 0 });
  cy.wait('@autoUpdate').its('response.statusCode').should('equal', 200);
  preview().should('contain', title);
};

const clickWidgetButton = (label) => {
  cy.get(WIDGET).contains('input[type="submit"]', label).click();
  cy.wait('@iefAction');
};

const assertTermCount = (name, count) => {
  cy.drush('php:eval', [
    `'echo \\Drupal::entityQuery("taxonomy_term")->accessCheck(FALSE)->condition("vid", "me_test_ief")->condition("name", "${name}")->count()->execute();'`,
  ])
    .its('stdout')
    .invoke('trim')
    .should('equal', String(count));
};

describe('Mercury Editor component auto-update with Inline Entity Form', () => {
  before(() => {
    cy.drush('en mercury_editor_ief_test');
    cy.drush('cr');
  });

  beforeEach(() => {
    cy.viewport(1200, 900);
    cy.loginUserByUid(1);
    cy.visit('/node/add/me_test_ct');
    cy.meStateReady();
    cy.meAddComponent('me_test_card');

    cy.intercept({ method: 'POST', pathname: /\/mercury-editor\// }, (req) => {
      const trigger = new URLSearchParams(req.body).get(
        '_triggering_element_name',
      );
      if (trigger?.startsWith('ief-')) {
        req.alias = 'iefAction';
      }
    });
  });

  after(() => {
    cy.drush('pmu -y mercury_editor_ief_test');
    cy.drush('cr');
  });

  it('leaves Add existing open until the editor adds the selected entity', () => {
    openSavedComponent();
    clickWidgetButton('Add existing test term');
    cy.get(EXISTING_NAME).type('Existing IEF term', { delay: 0 });
    cy.get('.ui-autocomplete').contains('Existing IEF term').click();

    updateTitle('Pending existing reference');
    cy.get(EXISTING_NAME)
      .invoke('val')
      .should('match', /^Existing IEF term \(\d+\)$/);
    cy.get(ROWS).should('not.exist');

    clickWidgetButton('Add test term');
    cy.get(ROWS).should('have.length', 1).and('contain', 'Existing IEF term');
    updateTitle('Added existing reference');
    preview().should('contain', 'Existing IEF term');
    cy.get(FORM).should('not.contain', 'has already been added');
  });

  it('does not submit Add new on auto-update and saves an explicitly added entity once', () => {
    openSavedComponent();
    const name = 'New IEF term';
    clickWidgetButton('Add new test term');
    cy.get(NEW_NAME).type(name, { delay: 0 });

    updateTitle('Pending new reference');
    cy.get(NEW_NAME).should('have.value', name);
    cy.get(ROWS).should('not.exist');
    assertTermCount(name, 0);

    clickWidgetButton('Create test term');
    cy.get(ROWS).should('have.length', 1).and('contain', name);
    updateTitle('Added new reference');
    preview().should('contain', name);
    assertTermCount(name, 1);

    updateTitle('Another auto-update');
    cy.get(ROWS).should('have.length', 1);
    assertTermCount(name, 1);
  });

  it('still submits an open inline form when the editor explicitly saves', () => {
    const name = 'Manually saved IEF term';
    clickWidgetButton('Add new test term');
    cy.get(NEW_NAME).type(name, { delay: 0 });
    cy.get(TITLE).type('Before manual save', { delay: 0 });
    cy.get(NEW_NAME).should('have.value', name);

    cy.meSaveComponent();
    preview().should('contain', name);
    assertTermCount(name, 1);
  });
});
