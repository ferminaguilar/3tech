/**
 * A button of an auto-updated component form can change the form's state
 * without changing any input value, which the autosave polling cannot see
 * (an inline entity form's Remove button is an example). The
 * mercury_editor_autosave_test module adds such a button to the me_test_card
 * form, for which auto-update is on by default.
 */
Cypress.config('defaultCommandTimeout', 10000);

const FORM_REQUEST = /\/mercury-editor\//;
const STATE_BUTTON =
  '.layout-paragraphs-component-form [name="me_test_state_button"]';

// A new component is not auto-updated until it has been saved once.
const openSavedComponent = () => {
  cy.visit('/node/add/me_test_ct');
  cy.meStateReady();
  cy.meAddComponent('me_test_card');
  cy.meSaveComponent().then((component) => {
    cy.meSelectComponent(component.attr('data-uuid'));
  });
  cy.get('.layout-paragraphs-component-form')
    .should('have.class', 'me-autosave-initialized')
    .find('.me-autosave-btn')
    .should('exist');
};

describe('Mercury Editor auto-update after button-only changes', () => {
  before(() => {
    cy.drush('en mercury_editor_autosave_test');
    cy.drush('cr');
  });

  beforeEach(() => {
    cy.viewport(1200, 800);
    cy.loginUserByUid(1);
  });

  after(() => {
    cy.drush('pmu -y mercury_editor_autosave_test');
    cy.drush('cr');
  });

  it('submits the form after a button that changes no input value', () => {
    openSavedComponent();

    cy.intercept({ method: 'POST', pathname: FORM_REQUEST }, (req) => {
      const body = String(req.body);
      if (body.includes('me_test_state_button')) {
        req.alias = 'stateButton';
      } else if (body.includes('_triggering_element_name=op')) {
        req.alias = 'autoUpdate';
      }
    });

    cy.get(STATE_BUTTON).click();
    cy.wait('@stateButton');

    // Without any further change, the form is submitted by the auto-update.
    cy.wait('@autoUpdate');
  });

  it('does not submit the form when nothing changed', () => {
    openSavedComponent();

    let autoUpdates = 0;
    cy.intercept({ method: 'POST', pathname: FORM_REQUEST }, (req) => {
      if (String(req.body).includes('_triggering_element_name=op')) {
        autoUpdates += 1;
      }
    });

    // Several polls (every 500ms) pass without a change.
    // eslint-disable-next-line cypress/no-unnecessary-waiting
    cy.wait(2000).then(() => {
      expect(autoUpdates).to.equal(0);
    });
  });
});
