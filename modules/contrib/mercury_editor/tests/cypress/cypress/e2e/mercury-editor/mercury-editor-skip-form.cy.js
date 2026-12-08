describe('Mercury Editor skip create form tests.', () => {
  before(() => {
    cy.drush('en mercury_editor_skip_form_test');
    cy.drush('cr');
    cy.viewport(1000, 800);
  });

  beforeEach(() => {
    cy.loginUserByUid(1);
  });

  after(() => {
    cy.drush('pmu -y mercury_editor_skip_form_test');
    cy.drush('cr');
  });

  it('inserts a skipped component with a radio buttons field using its default value', () => {
    cy.visit('/node/add/me_test_ct');
    cy.get('#me-preview').its('0.contentDocument');
    cy.get('.me-entity-form').should('have.class', 'me-autosave-initialized');

    cy.intercept({
      method: 'POST',
      pathname: /\/mercury-editor\/[a-f0-9]{32}\/insert\/me_test_skip_options$/,
      times: 1,
    }).as('insertComponent');

    cy.get('#me-preview')
      .its('0.contentDocument')
      .find('.lpb-btn--add')
      .first()
      .click({ force: true });
    cy.get('.type-me_test_skip_options a', { timeout: 10000 }).click({
      force: true,
    });

    // The skipped insert must succeed. Without the element validators running,
    // the radios' scalar value triggers a TypeError and a 500 response.
    cy.wait('@insertComponent', { timeout: 10000 }).then(({ response }) => {
      expect(response.statusCode).to.eq(200);
      expect(response.body).to.be.an('array');
      expect(response.body.map((command) => command.command)).to.not.include(
        'openMercuryDialog',
      );
    });

    // The component is rendered with the field default.
    cy.iframe('#me-preview')
      .find('[data-uuid]', { timeout: 10000 })
      .should('contain', 'Second choice');
    cy.get('body').should(
      'not.contain',
      'The website encountered an unexpected error',
    );
  });
});
