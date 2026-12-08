/**
 * A button of an auto-updated component form must wait for the running
 * auto-update request, otherwise both requests leave with the same form build
 * ID and the form can go on with the response that lacks the button's change.
 *
 * Requires auto-update to be on for the me_test_card paragraph type, which is
 * the default (do not enable mercury_editor_autosave_test).
 */
Cypress.config('defaultCommandTimeout', 10000);

const REMOVE_BUTTON =
  '.layout-paragraphs-component-form [name="field_me_test_media-0-media-library-remove-button"]';

describe('Mercury Editor component form buttons during an auto-update', () => {
  before(() => {
    cy.drush('en mercury_editor_components_test');
    cy.drush('cr');
    cy.viewport(1200, 800);
  });

  beforeEach(() => {
    cy.loginUserByUid(1);
  });

  after(() => {
    cy.drush('pmu -y mercury_editor_components_test');
    cy.drush('cr');
  });

  it('applies Remove after a running auto-update and keeps Add media working', () => {
    cy.visit('/node/add/me_test_ct');
    cy.meStateReady();
    cy.get('input[name="title[0][value]"]').clear();
    cy.get('input[name="title[0][value]"]').type('Button queue');

    cy.meAddComponent('me_test_card');
    cy.get('.js-media-library-open-button').click();
    cy.get('.media-library-widget-modal .js-media-library-item')
      .contains('example-1')
      .parents('.js-media-library-item')
      .find('input[type="checkbox"]')
      .check({ force: true });
    cy.get('.media-library-widget-modal button')
      .contains('Insert selected')
      .should('not.be.disabled')
      .click();
    cy.get('.media-library-widget-modal').should('not.exist');
    cy.get('.media-library-item__name').should('contain', 'example-1');
    cy.meSaveComponent();

    // Saving the page reloads the open form, which is then not in the form
    // cache yet.
    cy.meSavePage();
    cy.get('.layout-paragraphs-component-form')
      .should('have.class', 'me-autosave-initialized')
      .find('[name="uuid"]')
      .invoke('val')
      .then((uuid) => {
        const events = [];
        // Hold the responses back so that the requests overlap.
        cy.intercept(
          {
            method: 'POST',
            pathname: /\/mercury-editor\/[a-f0-9-]+\/[a-f0-9]+\/action\/edit\//,
          },
          (req) => {
            const body = String(req.body);
            const isRemove = body.includes('media-library-remove-button');
            events.push(isRemove ? 'remove sent' : 'update sent');
            req.on('response', (res) => {
              res.setDelay(isRemove ? 1500 : 1000);
            });
            req.on('after:response', () => {
              events.push(isRemove ? 'remove answered' : 'update answered');
            });
          },
        ).as('formRequest');

        // Change the form so that an auto-update starts, then press Remove
        // while it is running.
        cy.get('input[name="field_me_test_title[0][value]"]').type('Changed');
        cy.get('body').should('have.class', 'me-ajaxing');
        cy.get(REMOVE_BUTTON).click({ force: true });

        // Remove leaves only after the auto-update has been answered.
        cy.wait('@formRequest');
        cy.wait('@formRequest').then(() => {
          expect(events.slice(0, 3)).to.deep.equal([
            'update sent',
            'update answered',
            'remove sent',
          ]);
        });
        cy.get('.media-library-item__preview').should('not.exist');

        // The form answers the next button with the right content.
        cy.get('.js-media-library-open-button').click();
        cy.get('.media-library-widget-modal').should('exist');
        cy.get('.media-library-widget-modal .js-media-library-item')
          .contains('example-2')
          .parents('.js-media-library-item')
          .find('input[type="checkbox"]')
          .check({ force: true });
        cy.get('.media-library-widget-modal button')
          .contains('Insert selected')
          .should('not.be.disabled')
          .click();
        cy.get('.media-library-widget-modal').should('not.exist');
        cy.get('.media-library-item__name').should('contain', 'example-2');

        cy.iframe('#me-preview')
          .find(`[data-uuid="${uuid}"]`)
          .find('img')
          .should('have.attr', 'src')
          .and('include', 'example-2');
      });
  });
});
