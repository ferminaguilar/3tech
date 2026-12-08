/**
 * Issue #3625512: an open component form must be reloaded after the page is
 * saved, otherwise it keeps working from its pre-save (cached) state.
 *
 * Requires auto-update to be on for the me_test_text paragraph type, which is
 * the default (do not enable mercury_editor_autosave_test).
 */
describe('Mercury Editor open component form after saving the page', () => {
  before(() => {
    cy.drush('en mercury_editor_setup_test');
    cy.drush('cr');
    cy.viewport(1200, 800);
  });

  beforeEach(() => {
    cy.loginUserByUid(1);
  });

  it('deselects the active component after its form is closed', () => {
    cy.visit('/node/add/me_test_ct');
    cy.meStateReady();
    cy.get('input[name="title[0][value]"]')
      .clear()
      .type('Closed component after save');

    cy.meAddComponent('me_test_text');
    cy.meSetCKEditor5Value('field_me_test_text', 'Closed component text');
    cy.meSaveComponent();
    cy.meSavePage();

    cy.get('.layout-paragraphs-component-form')
      .should('have.class', 'me-autosave-initialized')
      .find('[name="uuid"]')
      .invoke('val')
      .then((uuid) => {
        cy.get('mercury-dialog.lpb-dialog')
          .shadow()
          .contains('button', 'Close')
          .click();

        cy.get('.layout-paragraphs-component-form').should('not.exist');
        cy.iframe('#me-preview')
          .find(`[data-uuid="${uuid}"]`)
          .should('not.have.attr', 'data-active', 'true');
        cy.get('.me-entity-form').should('be.visible');

        cy.meSavePage();
        cy.get('.layout-paragraphs-component-form').should('not.exist');
        cy.iframe('#me-preview')
          .find('[data-active="true"]')
          .should('not.exist');
      });
  });

  it('applies changes made in an open form of a new component after a save', () => {
    cy.visit('/node/add/me_test_ct');
    cy.meStateReady();
    cy.get('input[name="title[0][value]"]')
      .clear()
      .type('Form reload after save');

    cy.meAddComponent('me_test_text');
    cy.meSetCKEditor5Value('field_me_test_text', 'Before save');
    // Inserting the component leaves its (auto-update) edit form open.
    cy.meSaveComponent();
    cy.get('.layout-paragraphs-component-form')
      .should('have.class', 'me-autosave-form')
      .and('have.class', 'me-autosave-initialized');

    cy.get('.layout-paragraphs-component-form [name="uuid"]')
      .invoke('val')
      .then((uuid) => {
        // Saving the page must load the open component form again.
        cy.intercept({
          method: 'POST',
          pathname: /\/mercury-editor\/[a-f0-9-]+\/[a-f0-9]+\/action\/edit\//,
          times: 1,
        }).as('reloadForm');
        cy.meSavePage();
        cy.wait('@reloadForm');
        cy.get('.layout-paragraphs-component-form')
          .should('have.class', 'me-autosave-initialized')
          .find('[name="uuid"]')
          .should('have.value', uuid);

        // A change in the reloaded form reaches the preview and is not lost.
        cy.meSetCKEditor5Value('field_me_test_text', 'After save');
        cy.iframe('#me-preview')
          .find(`[data-uuid="${uuid}"]`)
          .should('contain', 'After save')
          .and('not.contain', 'Before save');

        // The next save stores the new value instead of the old one.
        cy.meSavePage();
      });

    // The stored content has the new value.
    cy.meExitEditor();
    cy.get('body')
      .should('contain', 'After save')
      .and('not.contain', 'Before save');
  });
});
