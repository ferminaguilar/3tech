const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');

function setup({ fields = [['field', 'a']] } = {}) {
  const handlers = {};
  const $ = () => {
    const chain = {
      off: () => chain,
      on: (name, fn) => {
        handlers[name] = fn;
        return chain;
      },
      one: () => chain,
    };
    return chain;
  };

  $.ajaxPrefilter = () => {};

  const mousedowns = [];
  const saveButton = {
    name: 'op',
    dispatchEvent: (event) => mousedowns.push(event.type),
  };
  const form = {
    fields,
    classList: { add: () => {} },
    attrs: new Map(),
    setAttribute(name, value) {
      this.attrs.set(name, value);
    },
    hasAttribute(name) {
      return this.attrs.has(name);
    },
    querySelector: (selector) => {
      if (selector === 'input[name="form_id"]') return { value: 'para_form' };
      if (selector === '.me-autosave-btn') return saveButton;
      return null;
    },
  };
  const document = {
    addEventListener: () => {},
    body: { classList: { toggle: () => {}, add: () => {}, remove: () => {} } },
    getElementById: () => null,
    contains: () => true,
    querySelectorAll: (selector) =>
      selector.includes('me-entity-form') ? [form] : [],
    querySelector: (selector) =>
      selector === 'mercury-dialog .layout-paragraphs-component-form'
        ? form
        : null,
  };

  const timers = [];
  const Drupal = {
    t: (text) => text,
    detachBehaviors: () => {},
    behaviors: {},
    mercuryEditorBus: { on: () => {} },
    mercuryEditorSaveLock: {
      isLocked: () => false,
      isRedirecting: () => false,
    },
    Ajax: function Ajax() {},
  };
  Drupal.Ajax.prototype.eventResponse = () => {};
  const drupalSettings = { ajaxPreviewPageState: true };

  vm.runInNewContext(
    fs.readFileSync(
      path.join(__dirname, '../../source/js/autosave.js'),
      'utf8',
    ),
    {
      Drupal,
      drupalSettings,
      jQuery: $,
      document,
      window: { addEventListener: () => {} },
      Event,
      URLSearchParams,
      FormData: class {
        constructor(target) {
          this.target = target;
        }

        entries() {
          return this.target.fields[Symbol.iterator]();
        }
      },
      setInterval: (callback) => {
        timers.push(callback);
        return timers.length;
      },
      clearInterval: () => {},
      setTimeout: () => 0,
      clearTimeout: () => {},
    },
  );
  Drupal.behaviors.zzMeAutosave.attach(document);

  return {
    form,
    mousedowns,
    poll: () => timers[timers.length - 1](),
    complete: (data) =>
      handlers['ajaxComplete.meAutosaveDirty']({}, {}, { data }),
  };
}

const request = (trigger, formId = 'para_form') =>
  new URLSearchParams({
    form_id: formId,
    _triggering_element_name: trigger,
  }).toString();

test('a request sent by another button of the form marks it dirty', () => {
  const env = setup();
  env.complete(request('field_ief_remove_button'));
  assert.equal(env.form.meFormDirty, true);
});

test("the auto-update's own request does not mark the form dirty", () => {
  const env = setup();
  env.complete(request('op'));
  assert.notEqual(env.form.meFormDirty, true);
});

test('requests without a triggering element or for another form are ignored', () => {
  const env = setup();
  env.complete('form_id=para_form');
  env.complete(request('field_ief_remove_button', 'other_form'));
  assert.notEqual(env.form.meFormDirty, true);
});

test('a dirty form is submitted although its inputs are unchanged', () => {
  const env = setup();
  // The first poll records the form's initial state.
  env.poll();
  env.poll();
  assert.deepEqual(env.mousedowns, []);

  env.complete(request('field_ief_remove_button'));
  env.poll();
  assert.deepEqual(env.mousedowns, ['mousedown']);
  assert.equal(env.form.meFormDirty, false);

  // Once submitted, the form is not submitted again.
  env.poll();
  assert.deepEqual(env.mousedowns, ['mousedown']);
});
