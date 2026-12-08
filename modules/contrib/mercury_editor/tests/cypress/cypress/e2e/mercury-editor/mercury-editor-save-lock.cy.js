/**
 * Checks the real Drupal form AJAX lifecycle without persisting test content.
 * Requires the Mercury Editor test content type used by the other editor specs.
 */
describe('Mercury Editor save lock', () => {
  beforeEach(() => {
    cy.loginUserByUid(1);
    cy.visit('/node/add/me_test_ct');
    cy.meStateReady();
    cy.get('#me-save-btn').should('exist');
    cy.window().should((win) => {
      expect(win.jQuery.active).to.equal(0);
    });
  });

  it('blocks repeat saves, editing, and history until response commands finish', () => {
    let saveRequests = 0;
    let historyRequests = 0;
    cy.intercept('**/mercury-editor/*/undo*', () => {
      historyRequests += 1;
    });
    cy.intercept('**/mercury-editor/*/redo*', () => {
      historyRequests += 1;
    });
    cy.intercept('POST', '**/mercury-editor/*', (req) => {
      if (!String(req.body).includes('mercury_editor_save')) return;
      saveRequests += 1;
      req.reply({
        delay: 700,
        statusCode: 200,
        headers: { 'X-Drupal-Ajax-Token': '1' },
        body: [{ command: 'holdSaveTest' }],
      });
    }).as('save');
    cy.window().then((win) => {
      win.Drupal.AjaxCommands.prototype.holdSaveTest = () => {
        win.saveCommandsRunning = true;
        return new win.Promise((resolve) => {
          win.setTimeout(() => {
            win.saveCommandsRunning = false;
            resolve();
          }, 1000);
        });
      };
    });
    cy.get('#me-save-btn').click();
    cy.get('body')
      .should('have.class', 'me-saving')
      .and('have.prop', 'inert', true);
    cy.get('#me-save-btn').should('be.disabled');
    cy.get('#me-undo').should('be.disabled');
    cy.get('#me-redo').should('be.disabled');
    cy.window().then((win) => {
      // Bypass browser hit testing to exercise the event and request guards.
      win.document
        .querySelector('#me-save-btn')
        .dispatchEvent(new win.MouseEvent('click', { bubbles: true }));
      win.Drupal.ajax({ url: `${win.location.pathname}/undo` })
        .execute()
        .catch(() => {});
      win.Drupal.ajax({ url: `${win.location.pathname}/redo` })
        .execute()
        .catch(() => {});
    });
    cy.wait('@save');
    cy.window().should((win) => {
      expect(win.saveCommandsRunning).to.equal(true);
      expect(win.Drupal.mercuryEditorSaveLock.isLocked()).to.equal(true);
    });
    cy.get('body')
      .should('not.have.class', 'me-saving')
      .and('have.prop', 'inert', false);
    cy.get('#me-save-btn').should('not.be.disabled');
    cy.get('#me-preview').should('have.css', 'pointer-events', 'auto');
    cy.then(() => {
      expect(saveRequests).to.equal(1);
      expect(historyRequests).to.equal(0);
    });
  });

  it('saves after a running auto-update instead of ignoring the click', () => {
    const events = [];
    cy.get('.me-entity-form').should('have.class', 'me-autosave-initialized');
    cy.intercept('POST', '**/mercury-editor/*', (req) => {
      const body = String(req.body);
      const isSave = body.includes('mercury_editor_save');
      if (!isSave && !body.includes('form_build_id')) return;
      const name = isSave ? 'save' : 'update';
      events.push(`${name} sent`);
      if (!isSave) {
        req.on('response', (res) => res.setDelay(1500));
      }
      req.on('after:response', () => events.push(`${name} answered`));
    });

    // Change the form so that an auto-update starts, then click Save while it
    // is running.
    cy.get('input[name="title[0][value]"]').type('Deferred save');
    cy.get('body').should('have.class', 'me-ajaxing');
    cy.get('#me-save-btn').click();

    cy.get('#me-save-btn').should('have.class', 'me-button--saved');
    cy.then(() => {
      expect(events.slice(0, 3)).to.deep.equal([
        'update sent',
        'update answered',
        'save sent',
      ]);
    });
    cy.meExitEditor();
    cy.get('body').should('contain', 'Deferred save');
    cy.meDeletePage();
  });

  it('waits for a running auto-update before exiting', () => {
    const events = [];
    let releaseUpdate;
    cy.meSavePage();
    cy.get('.me-entity-form').should('have.class', 'me-autosave-initialized');
    cy.intercept('POST', '**/mercury-editor/*', (req) => {
      if (!String(req.body).includes('unsaved')) return;
      req.alias = 'exitUpdate';
      req.on(
        'response',
        () =>
          new Promise((resolve) => {
            releaseUpdate = resolve;
            events.push('update held');
          }),
      );
      req.on('after:response', () => events.push('update answered'));
    });
    cy.intercept('GET', '**/mercury-editor/*/exit*', () => {
      events.push('exit sent');
    });

    cy.get('input[name="title[0][value]"]').type(' unsaved');
    cy.wrap(events, { timeout: 10000 }).should('include', 'update held');
    cy.window().then((win) => {
      const active = win.jQuery.active;
      const click = new win.MouseEvent('click', {
        bubbles: true,
        cancelable: true,
      });
      const notPrevented = win.document
        .querySelector('#me-done-btn')
        .dispatchEvent(click);
      releaseUpdate();
      expect(active).to.be.greaterThan(0);
      expect(notPrevented).to.equal(false);
    });
    cy.wait('@exitUpdate').its('response.statusCode').should('eq', 200);
    cy.url().should('match', /\/node\/\d+(?:[/?#]|$)/);
    cy.get('body').should('not.contain', 'unsaved');
    cy.then(() => {
      expect(events).to.deep.equal([
        'update held',
        'update answered',
        'exit sent',
      ]);
    });
    cy.meDeletePage();
  });

  it('resumes auto-updates after a canceled exit', () => {
    cy.get('.me-entity-form').should('have.class', 'me-autosave-initialized');
    cy.window().then((win) => {
      expect(win.jQuery.active).to.equal(0);
      win.addEventListener('click', (event) => event.preventDefault(), {
        once: true,
      });
      win.document
        .querySelector('#me-done-btn')
        .dispatchEvent(
          new win.MouseEvent('click', { bubbles: true, cancelable: true }),
        );
      win.dispatchEvent(new win.Event('beforeunload', { cancelable: true }));
    });
    cy.intercept('POST', '**/mercury-editor/*', (req) => {
      if (String(req.body).includes('resumed')) {
        req.alias = 'resumedUpdate';
      }
    });
    cy.get('input[name="title[0][value]"]').type(' resumed');
    cy.wait('@resumedUpdate').its('response.statusCode').should('eq', 200);
  });

  it('routes an implicit keyboard submission through the same save lock', () => {
    cy.intercept('POST', '**/mercury-editor/*', {
      delay: 500,
      statusCode: 200,
      headers: { 'X-Drupal-Ajax-Token': '1' },
      body: [],
    }).as('keyboardSave');
    cy.window().then((win) => {
      win.document.querySelector('.me-entity-form').requestSubmit();
    });
    cy.get('body').should('have.class', 'me-saving');
    cy.wait('@keyboardSave')
      .its('request.body')
      .should('include', 'mercury_editor_save');
    cy.get('body').should('not.have.class', 'me-saving');
    cy.get('#me-preview').should('have.css', 'pointer-events', 'auto');
  });
});
