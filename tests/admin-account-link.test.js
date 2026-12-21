const { test } = require('node:test');
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { runInNewContext } = require('node:vm');

const script = readFileSync(require.resolve('../assets/js/admin-connect.js'), 'utf8');

function fixture(response) {
  const submitted = [];
  const element = () => ({
    length: 1, on(name, fn) { this[name] = fn; }, text() {}, prop() {}, css() {},
  });
  const button = element();
  const resume = { ...element(), dataset: { ticket: 'saved-ticket' } };
  const elements = {
    '#octavawms-connect-btn': button,
    '#octavawms-link-resume': resume,
    '#octavawms-panel-login-btn': { length: 0 },
  };
  const jQuery = arg => typeof arg === 'function' ? arg() : elements[arg] || element();
  jQuery.post = (url, data, success) => ({
    fail() { success(response); return this; },
    always(fn) { fn(); },
  });
  const window = { octavawmsConnect: { strings: {} } };
  const document = {
    createElement(tag) {
      if (tag === 'input') return {};
      assert.equal(tag, 'form');
      return {
        appendChild(field) { this.field = field; },
        submit() {
          assert.equal(this.action, 'https://account.izprati.bg/woocommerce/connect');
          assert.equal(this.method, 'post');
          assert.equal(this.target, '_self');
          assert.equal(this.field.type, 'hidden');
          assert.equal(this.field.name, 'ticket');
          submitted.push(this.field.value);
        },
      };
    },
    body: { appendChild() {} },
  };
  runInNewContext(script, { jQuery, window, document });
  return { button, resume, submitted };
}

test('connected store submits ticket to a fixed origin without URL parameters', () => {
  const { button, submitted } = fixture({
    success: true,
    data: { connected: true, linkTicket: 'qa-ticket', loginUrl: 'https://example.invalid' },
  });
  button.click();
  assert.deepEqual(submitted, ['qa-ticket']);
});

test('resume reuses a saved ticket without connecting again', () => {
  const { resume, submitted } = fixture(null);
  resume.click();
  assert.deepEqual(submitted, ['saved-ticket']);
});

test('failed, legacy, malformed or disconnected responses do not post', () => {
  for (const response of [
    { success: false, data: { linkTicket: 'qa-ticket', connected: true } },
    { success: true, data: { connected: true } },
    { success: true, data: { linkTicket: {}, connected: true } },
    { success: true, data: { linkTicket: 'qa-ticket', connected: false } },
  ]) {
    const { button, submitted } = fixture(response);
    button.click();
    assert.deepEqual(submitted, []);
  }
});
