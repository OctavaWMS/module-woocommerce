const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { test } = require('node:test');
const { runInNewContext } = require('node:vm');

const script = readFileSync(require.resolve('../assets/js/admin-connect.js'), 'utf8');

function connect({ response, failure }) {
  const button = {
    length: 1,
    on(event, handler) { this[event] = handler; },
    prop(key, value) { this[key] = value; },
  };
  const message = { text(value) { this.value = value; } };
  const spinner = { css(key, value) { this[key] = value; } };
  const elements = {
    '#octavawms-connect-btn': button,
    '#octavawms-connect-message': message,
    '#octavawms-connect-spinner': spinner,
    '#octavawms-status-badge': { text() {}, css() {} },
  };
  const jQuery = (arg) => typeof arg === 'function' ? arg() : elements[arg] || { length: 0 };
  jQuery.post = (url, data, success) => ({
    fail(handler) {
      if (failure) handler(failure);
      else success(response);
      return this;
    },
    always(handler) { handler(); },
  });
  const window = { octavawmsConnect: { strings: { error: 'Connection failed' } } };
  runInNewContext(script, { jQuery, window });
  button.click();
  assert.equal(button.disabled, false);
  assert.equal(spinner.visibility, 'hidden');
  return message.value;
}

test('HTTP errors show the WordPress message as plain text', () => {
  const data = { message: 'Registration failed for <store>.' };
  const failure = { status: 500, responseJSON: { success: false, data, message: 'Error' } };
  assert.equal(connect({ failure }), data.message);
});

test('a top-level JSON message is used when the WordPress message is absent', () => {
  const failure = { status: 403, responseJSON: { message: 'Permission denied.' } };
  assert.equal(connect({ failure }), 'Permission denied.');
});

test('missing or invalid messages use the localized fallback, never the raw response', () => {
  for (const responseJSON of [undefined, null, { data: { message: '  ' } }, { data: { message: {} } }]) {
    const failure = { responseJSON, responseText: '<html>Bad gateway</html>' };
    assert.equal(connect({ failure }), 'Connection failed');
  }
});

test('HTTP 200 preserves both WordPress errors and successful connections', () => {
  const data = { message: 'Invalid site URL.' };
  assert.equal(connect({ response: { success: false, data } }), data.message);
  const response = { success: true, data: { connected: true, message: 'Connected.' } };
  assert.equal(connect({ response }), 'Connected.');
});
