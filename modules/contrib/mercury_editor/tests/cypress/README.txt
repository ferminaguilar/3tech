Run Cypress only against a disposable Drupal database. The template fixture
uninstall removes all Mercury Editor templates.

From the Drupal workspace root:

npm --prefix web/modules/contrib/mercury_editor/tests/cypress ci
ddev start
npm --prefix web/modules/contrib/mercury_editor/tests/cypress run cy:run -- --spec cypress/e2e/mercury-editor/mercury-editor-templates.cy.js

For interactive debugging:

npm --prefix web/modules/contrib/mercury_editor/tests/cypress run cy:open

The ignored local cypress.config.js must expose drushCommand. Its command must
change to the Drupal workspace root before invoking DDEV; do not run DDEV from
within web/modules/contrib/mercury_editor.

Inline Entity Form component auto-update regression:
  Install Composer development dependencies, including drupal/inline_entity_form.
  Enable test-module discovery ($settings['extension_discovery_scan_tests'] = TRUE)
  and mercury_editor_setup_test. The spec installs and uninstalls its own
  mercury_editor_ief_test fixture module.

  From the tests/cypress directory:
  npm run cy:run -- --spec cypress/e2e/mercury-editor/mercury-editor-ief-autosave.cy.js
