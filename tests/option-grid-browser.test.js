/**
 * The grid's browser side: jscript/tack_option_grid.js (cart answers, colors, text) and the
 * quote form's list in jscript/tack_quote_button.js, with a few stand-ins for the page.
 *
 * Mutations, each turns a check here red:
 *   J1 cartOf().add(): treat "no answer" as refused (the shopper would add twice).
 *   J2 tack_quote_button.js: send the grid's lines for the product's own button too.
 *   J3 tack_quote_button.js: keep the lines after they were sent.
 *   J4 tack_option_grid.js: leave out `themeButton` (the shared grid stops, no grid at all).
 *   J5 palette(): keep green, red and amber whatever the page's color is.
 *   J6 dress(): do not pass --tq-good, --tq-bad and --tq-warn on.
 *   J7 border(): answer null always (no lines around the boxes on a mid-gray page).
 *   J8 dress(): write over a theme's own --tq-input-border.
 *   J9 tack_quote_button.js: take the page's quantity over the shopper's own, or never.
 *   J10 tack_quote_button.js: only hide the message before, not remove it.
 *
 * Run: node tests/option-grid-browser.test.js   (exit 0 = all passed)
 */
'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

class El {
  constructor() {
    this.style = {};
    this.attrs = {};
    this.children = [];
    this.on = {};
    this.value = '';
    this.disabled = false;
    this.parentElement = null;
  }
  set textContent(text) {
    this.text = text;
    this.children = [];
  }
  get textContent() {
    return this.text;
  }
  setAttribute(name, value) {
    this.attrs[name] = value;
  }
  getAttribute(name) {
    return this.attrs[name] || null;
  }
  appendChild(child) {
    this.children.push(child);
  }
  addEventListener(name, fn) {
    this.on[name] = fn;
  }
}

const js = (file) => path.join(__dirname, '../includes/templates/template_default/jscript', file);
global.window = {};
global.document = { addEventListener() {}, readyState: 'loading' };
const grid = require(js('tack_option_grid.js'));

test('the cart says what went in, what did not, and when it cannot tell', async () => {
  const cart = (answer) => grid.cartOf('/cart', () => answer);
  const lines = [{ id: '11', quantity: 2 }];

  const added = await cart(Promise.resolve({ added: ['11'], refused: [], reasons: {} })).add(lines);
  assert.deepEqual([added.added, added.unsure], [['11'], false]);

  const refused = await cart(Promise.reject({ code: 'token' })).add(lines);
  assert.deepEqual([refused.refused, refused.unsure], [['11'], false]);

  const lost = await cart(Promise.reject(null)).add(lines);
  assert.deepEqual([lost.refused, lost.unsure], [[], true]);

  assert.equal(await cart(Promise.reject(null)).read(), null);
});

test('a page that is not the store\'s answer is no answer', async () => {
  global.fetch = () => Promise.resolve({ json: () => Promise.reject(new Error('<html>')) });
  await assert.rejects(grid.post('/x', {}), (error) => error === null);
  global.fetch = () => Promise.resolve({ json: () => Promise.resolve({ success: false, code: 'token' }) });
  await assert.rejects(grid.post('/x', {}), (error) => error.code === 'token');
});

test('text and colors', () => {
  const t = grid.translator({ a: 'Use {count} of {other}' });
  assert.equal(t('a', { count: 0 }), 'Use 0 of {other}');
  assert.equal(t('missing'), '');
  const dark = grid.palette({ page: [10, 10, 10, 1], text: [12, 12, 12, 1], fill: null, words: null });
  assert.deepEqual([dark.dark, dark.text, dark.accent], [true, [255, 255, 255, 1], [255, 255, 255, 1]]);
});

test('green, red and amber are used only where they can be read', () => {
  const on = (gray) => {
    const p = grid.palette({ page: [gray, gray, gray, 1], text: null, fill: null, words: null });
    return [p.good, p.bad, p.warn].map((c) => c.slice(0, 3));
  };
  const black = [0, 0, 0];
  assert.deepEqual(on(255), [[27, 110, 60], [179, 38, 30], [138, 75, 0]]);
  assert.deepEqual(on(20), [[143, 216, 168], [255, 180, 171], [255, 204, 128]]);
  assert.deepEqual(on(179), [black, black, black], '#b3b3b3');

  // WCAG 2 contrast, worked out here on its own.
  const light = (c) => {
    const [r, g, b] = c.map((n) => (n / 255 <= 0.04045 ? n / 255 / 12.92 : ((n / 255 + 0.055) / 1.055) ** 2.4));
    return 0.2126 * r + 0.7152 * g + 0.0722 * b + 0.05;
  };
  for (let gray = 0; gray <= 255; gray++) {
    for (const c of on(gray)) {
      const pair = [light(c), light([gray, gray, gray])];
      const ratio = Math.max(...pair) / Math.min(...pair);
      assert.ok(ratio >= 4.5, `${c} on gray ${gray} is ${ratio.toFixed(2)}:1`);
    }
  }

  // The same colors as the shared grid's own.
  const sheet = fs.readFileSync(js('shared/tack_option_grid.js'), 'utf8');
  for (const [name, i] of [['good', 0], ['bad', 1], ['warn', 2]]) {
    const own = [...sheet.matchAll(new RegExp(`var\\(--tq-${name},#(\\w{6})\\)`, 'g'))].map((m) =>
      m[1].match(/../g).map((hex) => parseInt(hex, 16))
    );
    assert.deepEqual(own, [on(255)[i], on(20)[i]], name);
  }
});

test("the boxes' lines can be seen on a mid-gray page and are today's anywhere else", () => {
  Object.assign(document, { querySelector: () => null, getElementById: () => null });
  // WCAG 2 contrast, worked out here on its own.
  const light = (c) => {
    const [r, g, b] = c.map((n) => (n / 255 <= 0.04045 ? n / 255 / 12.92 : ((n / 255 + 0.055) / 1.055) ** 2.4));
    return 0.2126 * r + 0.7152 * g + 0.0722 * b + 0.05;
  };
  const ratio = (a, b) => Math.max(light(a), light(b)) / Math.min(light(a), light(b));
  const rgb = (c) => `rgb(${c.join(', ')})`;
  // What the page's script puts on the grid for the boxes; `own` is a theme's.
  const line = (page, text, own = '') => {
    const set = {};
    window.getComputedStyle = () => ({ backgroundColor: rgb(page), color: rgb(text), getPropertyValue: () => own });
    grid.dress({ parentElement: null, style: { setProperty: (name, value) => (set[name] = value) } });
    assert.ok(set['--tq-bg'], 'the page was read');
    return set['--tq-input-border'];
  };
  // The shared grid's own line on that page: gray at 40%.
  const sheet = fs.readFileSync(js('shared/tack_option_grid.js'), 'utf8');
  assert.ok(sheet.includes("'var(--tq-input-border,rgba(127,127,127,.4))'"), 'the line this test is about');
  const today = (page) => ratio(page.map((n) => Math.round(127 * 0.4 + n * 0.6)), page);
  const check = (page, text) => {
    const now = line(page, text);
    if (today(page) >= 1.3) assert.equal(now, undefined, `${page} keeps today's line`);
    else assert.ok(now && ratio(now.match(/\d+/g).map(Number), page) >= 3, `${now} on ${page}`);
  };
  for (let gray = 0; gray <= 255; gray++) for (const text of [0, 51, 255]) check([gray, gray, gray], [text, text, text]);
  for (let n = 0; n < 216; n++) check([n % 6, Math.floor(n / 6) % 6, Math.floor(n / 36)].map((c) => c * 51), [34, 34, 34]);

  // White, light and dark pages are not touched; mid-gray ones are.
  for (const gray of [0, 17, 34, 51, 68, 204, 221, 238, 245, 255])
    assert.equal(line([gray, gray, gray], [0, 0, 0]), undefined, `gray ${gray}`);
  for (const gray of [96, 112, 128, 136, 153, 170]) assert.ok(line([gray, gray, gray], [0, 0, 0]), `gray ${gray}`);
  // A theme's own line stays.
  assert.equal(line([128, 128, 128], [0, 0, 0], ' #123456'), undefined);
});

test('the quote form lists the grid\'s lines and sends them once', async () => {
  const el = {};
  for (const id of ['OpenBtn', 'Modal', 'Close', 'Submit', 'Error', 'Success', 'Email', 'Quantity', 'Note', 'Lines'])
    el[`tackQuote${id}`] = new El();
  const field = new El();
  el.tackQuoteQuantity.parentElement = field;
  el.tackQuoteQuantity.value = '1';
  el.tackQuoteOpenBtn.attrs = { 'data-product-id': '7', 'data-ajax-url': '/quote', 'data-msg-success': 'Sent' };
  const options = [
    { name: 'id[5]', type: 'radio', value: '21', checked: true },
    { name: 'id[5]', type: 'radio', value: '22', checked: false },
    { name: 'id[3]', type: 'select-one', value: '11' },
    { name: 'id[6][41]', type: 'checkbox', value: '41', checked: true },
    { name: 'id[6][42]', type: 'checkbox', value: '42', checked: false },
    { name: 'id[txt_7]', type: 'text', value: 'Hi' },
    { name: 'id[txt_8]', type: 'file', value: 'C:\\fakepath\\logo.png', files: [{ name: 'logo.png' }] },
    { name: 'id[9]', type: 'select-one', value: '91', disabled: true },
  ];
  let ready;
  global.document = {
    addEventListener: (_, fn) => { ready = fn; },
    getElementById: (id) => el[id] || null,
    createElement: () => new El(),
    querySelectorAll: (what) => (what.includes('id[') ? options
      : what.endsWith('[name="cart_quantity"]') ? [pageForm, pageBox].filter((one) => one.tag.startsWith(what.split('[')[0])) : []),
  };
  // Zen Cart's own product form has the same name as the quantity in it, and comes first.
  const pageForm = { tag: 'form' };
  const pageBox = { tag: 'input', value: '6' };
  let answer = { success: true };
  const sent = [];
  global.fetch = (_, options) => {
    sent.push(new URLSearchParams(options.body));
    return answer ? Promise.resolve({ ok: true, json: () => Promise.resolve(answer) }) : Promise.reject(new Error('offline'));
  };
  require(js('tack_quote_button.js'));
  ready();
  const form = window.TackQuoteForm;
  const submit = el.tackQuoteSubmit;
  const press = async () => {
    submit.on.click();
    await new Promise((resolve) => setImmediate(resolve));
  };

  form.add([{ id: '11', name: 'S / Navy', quantity: 2 }], 'Remove');
  form.add([{ id: '11', name: 'S / Navy', quantity: 1 }, { id: '12', name: 'M / Navy', quantity: 4 }], 'Remove');
  form.open();
  const rows = el.tackQuoteLines.children;
  assert.deepEqual(rows.map((row) => row.children[0].text), ['3 \u00d7 S / Navy', '4 \u00d7 M / Navy']);
  assert.equal(field.style.display, 'none');

  // The product's own button is still about one product.
  el.tackQuoteOpenBtn.on.click();
  assert.equal(field.style.display, '');
  await press();
  assert.equal(sent[0].get('lines'), null);
  assert.deepEqual([...sent[0]].filter(([name]) => name.startsWith('id[')), [
    ['id[5]', '21'],
    ['id[3]', '11'],
    ['id[6][41]', '41'],
    ['id[txt_7]', 'Hi'],
    ['id[txt_8]', 'logo.png'],
  ]);
  assert.equal(submit.disabled, false);

  form.open();
  await press();
  assert.deepEqual(JSON.parse(sent[1].get('lines')), [{ id: '11', quantity: 3 }, { id: '12', quantity: 4 }]);
  assert.equal(submit.disabled, true);

  form.open();
  await press();
  assert.equal(sent[2].get('lines'), null);
  assert.equal(sent[1].get('id[3]'), null);

  // The form follows the page's quantity until the shopper types one in it.
  assert.equal(sent[0].get('quantity'), '6');
  pageBox.value = '9';
  el.tackQuoteOpenBtn.on.click();
  assert.equal(el.tackQuoteQuantity.value, '9');
  el.tackQuoteQuantity.value = '3';
  el.tackQuoteQuantity.on.input();
  el.tackQuoteOpenBtn.on.click();
  assert.equal(el.tackQuoteQuantity.value, '3');

  // Only the newest message is in the page.
  const shown = () => ['Error', 'Success'].map((id) => [el[`tackQuote${id}`].text, el[`tackQuote${id}`].style.display]);
  await press();
  assert.deepEqual(shown(), [['', 'none'], ['Quote request sent. Check your email for a link to the quote.', 'block']]);
  // An error, the limit's too, leaves the form and the grid's lines ready to send again.
  form.add([{ id: '12', name: 'M / Navy', quantity: 4 }], 'Remove');
  form.open();
  el.tackQuoteEmail.value = 'a@example.com';
  el.tackQuoteNote.value = 'Blue please';
  answer = { success: false, message: 'Email missing' };
  await press();
  const lines = sent[sent.length - 1].get('lines');
  assert.ok(lines);
  assert.deepEqual(shown(), [['Email missing', 'block'], ['', 'none']]);
  assert.deepEqual(['Email', 'Note', 'Quantity'].map((id) => el[`tackQuote${id}`].value), ['a@example.com', 'Blue please', '3']);
  assert.equal(el.tackQuoteSubmit.disabled, false);
  await press();
  assert.equal(sent[sent.length - 1].get('lines'), lines);
  answer = null;
  await press();
  assert.deepEqual(shown(), [['Could not reach TackQuote. Please try again.', 'block'], ['', 'none']]);
});

test('the page gives the shared grid everything it calls', async () => {
  const shared = fs.readFileSync(js('shared/tack_option_grid.js'), 'utf8');
  const called = [...new Set([...shared.matchAll(/\bctx\.(\w+)\(/g)].map((m) => m[1]))];
  assert.ok(called.includes('canCart') && called.includes('quote'), 'the names were read');

  let given = null;
  const set = [];
  const attributes = { 'data-tack-quote-grid': '7', 'data-url': 'x.php', 'data-script': 's.js' };
  const host = {
    getAttribute: (name) => attributes[name] || '',
    style: { setProperty: (name) => set.push(name) },
    parentElement: null,
    remove() {
      throw new Error('the grid was taken off the page');
    },
  };
  const look = { backgroundColor: 'rgb(255, 255, 255)', color: 'rgb(0, 0, 0)' };
  const window = {
    TackQuoteForm: { add() {}, open() {} },
    TackQuoteOptionGrid: { moneyLike: () => String, mount: (_, ctx) => (given = ctx) },
    getComputedStyle: () => look,
  };
  const document = {
    readyState: 'complete',
    querySelectorAll: () => [host],
    querySelector: () => null,
    getElementById: () => null,
  };
  const data = { status: 'ok', token: 't', name: 'Tee', text: {}, money: '$1.00', cart: true };
  const fetch = async () => ({ json: async () => ({ success: true, data }) });
  vm.runInNewContext(fs.readFileSync(js('tack_option_grid.js'), 'utf8'), {
    window,
    document,
    fetch,
    URLSearchParams,
    Intl,
  });
  for (let i = 0; i < 20 && !given; i++) await new Promise((done) => setTimeout(done, 5));
  assert.ok(given, 'the grid was drawn');
  const missing = called.filter((name) => typeof given[name] !== 'function');
  assert.deepEqual(missing, []);
  for (const name of ['--tq-good', '--tq-bad', '--tq-warn']) assert.ok(set.includes(name), name);
});
