const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { test } = require('node:test');
const { runInNewContext } = require('node:vm');

const script = (name) => readFileSync(require.resolve('../assets/js/' + name + '.js'), 'utf8');
const loginUrl = 'https://app.izprati.bg/?sso_ticket=' + 'a'.repeat(43);

async function clickPanelButton(screen, { blocked, denial } = {}) {
  const events = [];
  const cfg = { ajaxUrl: '/ajax', panelLoginNonce: 'test', strings: { panelLoginError: 'Failed', error: 'Error' } };
  class HTMLElement {
    tagName = 'BUTTON';
    length = 1;
    closest() { return this; }
    getAttribute() { return 'panel-login'; }
    on(event, handler) { this[event] = handler; }
    prop(name, value) { this[name] = value; }
  }
  const button = new HTMLElement();
  const box = { addEventListener(event, handler) { this[event] = handler; } };
  const root = { closest: () => box };
  const page = (target) => ({
    getElementById: () => root,
    createElement: () => ({
      click() {
        assert.equal(this.referrerPolicy, 'no-referrer');
        assert.equal(this.rel, 'noopener noreferrer');
        events.push([target, this.href]);
      },
    }),
  });
  const tab = { document: page('new'), close() { events.push('close'); } };
  const window = {
    octavawmsConnect: cfg,
    open(url) {
      events.push(url);
      return blocked ? null : tab;
    },
    document: page('current'),
    alert(text) { events.push(text); },
  };
  const jQuery = (key) => {
    if (typeof key === 'function') return key();
    if (key === '#octavawms-panel-login-btn') return button;
    return { length: 0, text(text) { if (text) events.push(text); } };
  };
  const context = {
    jQuery, window, HTMLElement, URLSearchParams, document: window.document, octavawmsOrderPanel: cfg,
    fetch(url, args) {
      if (args.body.get('action') === 'octavawms_order_status') return new Promise(() => {});
      events.push([url, args.body.get('action'), args.body.get('security'), args.redirect]);
      if (!blocked) assert.equal(tab.opener, null);
      return Promise.resolve({ ok: !denial, json: () => ({ success: !denial, data: { loginUrl } }) });
    },
  };
  runInNewContext(script('admin-panel-login'), context);
  runInNewContext(script(screen), context);
  if (screen === 'admin-connect') button.click();
  else box.click({ target: button, preventDefault() {} });
  assert.equal(button.disabled, true);
  assert.deepEqual(events, ['about:blank', ['/ajax', 'octavawms_panel_login_url', 'test', 'error']]);
  await new Promise(setImmediate);
  assert.equal(button.disabled, false);
  return events.slice(2);
}

for (const screen of ['admin-connect', 'admin-order-panel']) {
  test(screen + ' opens synchronously and navigates to the ticket after AJAX', async () => {
    assert.deepEqual(await clickPanelButton(screen), [['new', loginUrl]]);
  });
  test(screen + ' navigates the current tab if popups are blocked', async () => {
    assert.deepEqual(await clickPanelButton(screen, { blocked: true }), [['current', loginUrl]]);
  });
  test(screen + ' closes the blank tab on denial', async () => {
    assert.deepEqual(await clickPanelButton(screen, { denial: true }), ['close', 'Failed']);
  });
}
