describe('Mercury Editor save after a refused save', () => {
  // The error messages of the entity form are collapsed behind this button.
  const entityErrors = '.me-entity-form .me-form-error-messages__button';

  // Adds a text component holding placeholder text, which the entity
  // validation of the test module refuses. Yields the component uuid.
  const addPlaceholderComponent = () => {
    cy.visit('/node/add/me_test_ct');
    cy.get('.me-entity-form').should('have.class', 'me-autosave-initialized');
    cy.meAddComponent('me_test_text');
    cy.meSetCKEditor5Value('field_me_test_text', 'Placeholder text');
    cy.meSaveComponent();
    return cy
      .iframe('#me-preview')
      .find('.js-lpb-component[data-uuid]')
      .first()
      .invoke('attr', 'data-uuid');
  };

  before(() => {
    cy.drush('en mercury_editor_entity_validation_test');
    cy.drush('cr');
    cy.viewport(1000, 800);
  });

  beforeEach(() => {
    cy.loginUserByUid(1);
  });

  after(() => {
    cy.drush('pmu -y mercury_editor_entity_validation_test');
    cy.drush('cr');
  });

  it('saves the page when the entity form error was fixed in a component', () => {
    addPlaceholderComponent().then((uuid) => {
      // The entity is refused because of the placeholder text.
      cy.get('#me-save-btn').click();
      cy.get(entityErrors, { timeout: 10000 }).should('exist');
      cy.get('#me-save-btn').should('not.have.class', 'me-button--saved');

      // Fix the component. This does not validate the entity form again, so the
      // message of the earlier validation is still shown.
      cy.meSelectComponent(uuid);
      cy.meSetCKEditor5Value('field_me_test_text', 'Final text');
      cy.get(entityErrors).should('exist');

      // The entity is valid now, so the save must be sent and succeed.
      cy.meSavePage();
      cy.get(entityErrors).should('not.exist');
    });
  });

  it('closes the component form when a save is refused again', () => {
    addPlaceholderComponent().then((uuid) => {
      cy.get('#me-save-btn').click();
      cy.get(entityErrors, { timeout: 10000 }).should('exist');

      // Keep the placeholder text. The save is sent although messages are
      // showing, and refused again.
      cy.meSelectComponent(uuid);
      cy.intercept({ method: 'POST', pathname: /\/mercury-editor\// }).as(
        'entityFormSubmit',
      );
      cy.get('#me-save-btn').click();
      cy.wait('@entityFormSubmit');

      // The component form is closed so the messages of the entity form can be
      // seen.
      cy.get('.layout-paragraphs-component-form').should('not.exist');
      cy.get(entityErrors).should('exist');
      cy.get('#me-save-btn').should('not.have.class', 'me-button--saved');
    });
  });
});
