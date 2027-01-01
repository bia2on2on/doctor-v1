'use strict';
/**
 * CPMS-20261224-219 — refund dialog: one Idempotency-Key per refund intent.
 *
 * Runs the REAL shipped inline script extracted from
 * src/Admin/SecretaryFinancePage.php in a Node vm with hand-written stubs
 * (no jsdom, no npm, no network, no browser):
 *   1. a retry after a rejected fetch or a bad response reuses the key;
 *   2. a confirmed success, a different amount or a different payment mints
 *      a new key;
 *   3. the trigger is disabled before the request settles and released after;
 *   4. a second click during the dialog does not start a second request;
 *   5. plain HTTP (no crypto.randomUUID) uses crypto.getRandomValues;
 *   6. the shipped source carries the wiring, so a stub spec stays red.
 *
 * Run standalone: node clinic-practice-management/tests/js/refund-dialog-idempotency.spec.js
 * Shelled out to from ClinicCore\Tests\Unit\RefundDialogIdempotency219Test (FAIL, not skip).
 */
const fs = require('fs');
const path = require('path');
const vm = require('vm');
const root = path.join(__dirname, '..', '..');
const source = fs.readFileSync(path.join(root, 'src/Admin/SecretaryFinancePage.php'), 'utf8');
const assert = (v, m) => { if (!v) throw new Error(m); };
const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/;

function balanced(src, start) {
  const open = src.indexOf('{', start);
  assert(open >= 0, 'missing body');
  let depth = 0, quote = '', esc = false, line = false, block = false;
  for (let i = open; i < src.length; i++) {
    const c = src[i], n = src[i + 1];
    if (line) { if (c === '\n') line = false; continue; }
    if (block) { if (c === '*' && n === '/') { block = false; i++; } continue; }
    if (quote) { if (esc) esc = false; else if (c === '\\') esc = true; else if (c === quote) quote = ''; continue; }
    if (c === '/' && n === '/') { line = true; i++; continue; }
    if (c === '/' && n === '*') { block = true; i++; continue; }
    if (c === '"' || c === "'" || c === '`') { quote = c; continue; }
    if (c === '{') depth++;
    if (c === '}' && --depth === 0) return src.slice(start, i + 1);
  }
  throw new Error('unbalanced body');
}
function fn(name) {
  const i = source.indexOf('function ' + name + '(');
  assert(i >= 0, 'shipped source is missing function ' + name);
  return balanced(source, i);
}
function clickCallback() {
  const marker = "btn.addEventListener('click', function () {";
  const m = source.indexOf(marker);
  assert(m >= 0, 'shipped source is missing the finance action handler');
  return balanced(source, source.indexOf('function ()', m));
}
function snippet() {
  return [
    'var CFG = {can_void:false, can_void_late:false, can_refund:true, can_correct:false};',
    'var MONEY_LABEL = "ریال";',
    'var refundIntent = null;',
    fn('uidFallback'),
    fn('newIdempotencyKey'),
    fn('refundKeyFor'),
    fn('clearRefundIntent'),
    fn('refundRetryMessage'),
    'var runRefundClick = ' + clickCallback() + ';'
  ].join('\n');
}

function flush() {
  return new Promise(resolve => setTimeout(resolve, 0));
}
async function settle() { for (let i = 0; i < 10; i++) await flush(); }

function harness(options) {
  const opts = options || {};
  let uuidCount = 0;
  const state = {
    calls: [], notices: [], prompts: [], amount: '300000', paymentId: '1',
    mathRandom: 0, getRandomValues: 0, pending: null, refreshed: 0
  };
  const crypto = opts.crypto || {
    randomUUID: () => '00000000-0000-4000-8000-' + String(++uuidCount).padStart(12, '0')
  };
  const btn = {
    disabled: false,
    getAttribute: name => name === 'data-pact' ? 'refund'
      : (name === 'data-id' ? state.paymentId : (name === 'data-day' ? '' : null))
  };
  const sandbox = {
    window: { crypto: crypto }, crypto: crypto, btn: btn,
    Math: Object.assign(Object.create(Math), {
      random: () => { state.mathRandom++; return 0.5; },
      floor: Math.floor
    }),
    askPrompt: message => {
      state.prompts.push(message);
      const supplied = opts.promptValues || ['دلیل ۲۱۹', null];
      const value = supplied[state.prompts.length - 1];
      if (value === null || value === undefined) {
        return Promise.resolve(state.prompts.length === 1 ? 'دلیل ۲۱۹' : state.amount);
      }
      return Promise.resolve(value);
    },
    validateRefundAmount: text => {
      const value = Number(text);
      return value > 0 ? { ok: true, value: value } : { ok: false, error: 'مبلغ نامعتبر است.' };
    },
    api: (method, url, body, headers) => {
      state.calls.push({ method: method, url: url, amount: body.amount, key: headers['Idempotency-Key'] });
      const result = opts.apiImpl ? opts.apiImpl(state.calls.length, state) : { __status: 200, body: { data: {} } };
      if (result && typeof result.then === 'function') return result;
      return Promise.resolve(result);
    },
    notice: (msg, kind) => state.notices.push({ msg: msg, kind: kind }),
    errMessage: r => (r && r.body && (r.body.message || r.body.code)) || 'خطا',
    refreshAll: () => { state.refreshed++; },
    openInvoice: () => {}
  };
  vm.createContext(sandbox);
  vm.runInContext(snippet(), sandbox);
  return { sandbox: sandbox, state: state, btn: btn, click: () => sandbox.runRefundClick() };
}

const checks = [];
function test(name, run) { checks.push({ name: name, run: run }); }

test('plain HTTP key uses getRandomValues and is a v4 UUID', async () => {
  let fills = 0;
  const h = harness({ crypto: {
    getRandomValues: bytes => { fills++; for (let i = 0; i < bytes.length; i++) bytes[i] = i * 7 + 3; return bytes; }
  } });
  h.click();
  await settle();
  assert(h.state.calls.length === 1, 'one request expected');
  assert(UUID.test(h.state.calls[0].key), 'getRandomValues key must be a v4 UUID: ' + h.state.calls[0].key);
  assert(fills === 1, 'getRandomValues must fill one 16-byte block');
  assert(h.state.mathRandom === 0, 'Math.random fallback must not be used on plain HTTP');
});

test('retry after a rejected fetch reuses the key and shows a Persian check-first message', async () => {
  const h = harness({ apiImpl: n => n === 1 ? Promise.reject(new Error('network')) : { __status: 200, body: { data: {} } } });
  h.click();
  await settle();
  assert(h.state.calls.length === 1, 'first request expected');
  assert(h.state.notices.length === 1 && h.state.notices[0].kind === 'error', 'error notice expected');
  assert(h.state.notices[0].msg.includes('وضعیت پرداخت را بررسی کنید'), 'Persian check-first message missing');
  assert(!h.btn.disabled, 'button must be released after a rejection');
  h.click();
  await settle();
  assert(h.state.calls.length === 2, 'retry request expected');
  assert(h.state.calls[0].key === h.state.calls[1].key, 'retry must reuse the Idempotency-Key');
  assert(h.state.refreshed === 1, 'confirmed success must refresh once');
});

test('bad response keeps the key and shows the Persian check-first message', async () => {
  const h = harness({ apiImpl: n => n === 1
    ? { __status: 502, body: { code: 'CLINIC_BAD_GATEWAY', message: 'درگاه پاسخ نداد' } }
    : { __status: 200, body: { data: {} } } });
  h.click();
  await settle();
  assert(h.state.notices[0].msg.includes('وضعیت پرداخت را بررسی کنید'), 'bad response needs the Persian message');
  assert(h.state.notices[0].msg.includes('درگاه پاسخ نداد'), 'server explanation must be kept');
  h.click();
  await settle();
  assert(h.state.calls[0].key === h.state.calls[1].key, 'bad response retry must reuse the key');
});

test('success, amount change and payment change each mint a new key', async () => {
  const h = harness();
  h.click(); await settle();
  const first = h.state.calls[0].key;
  h.click(); await settle();
  assert(h.state.calls[1].key !== first, 'confirmed success must clear the intent');
  const second = h.state.calls[1].key;
  h.state.amount = '400000';
  h.click(); await settle();
  assert(h.state.calls[2].amount === 400000, 'new amount must be sent');
  assert(h.state.calls[2].key !== second, 'amount change must mint a new key');
  const third = h.state.calls[2].key;
  h.state.paymentId = '2';
  h.click(); await settle();
  assert(h.state.calls[3].url.includes('payments/2/refund'), 'different payment path expected');
  assert(h.state.calls[3].key !== third, 'payment change must mint a new key');
});

test('button is disabled while the request runs, released afterwards, double click sends one request', async () => {
  let release = null;
  const h = harness({ apiImpl: () => new Promise(resolve => { release = resolve; }) });
  h.click(); h.click();
  await settle();
  assert(h.state.calls.length === 1, 'double click must start one request');
  assert(h.btn.disabled, 'button must be disabled while the request is in flight');
  release({ __status: 200, body: { data: {} } });
  await settle();
  assert(!h.btn.disabled, 'button must be released when the request settles');
});

test('cancelled dialog does not send a request and releases the button', async () => {
  const h = harness({ promptValues: ['دلیل ۲۱۹', null] });
  h.sandbox.askPrompt = message => {
    h.state.prompts.push(message);
    return Promise.resolve(h.state.prompts.length === 1 ? 'دلیل ۲۱۹' : null);
  };
  h.click(); await settle();
  assert(h.state.calls.length === 0, 'cancelled amount prompt must not send a request');
  assert(!h.btn.disabled, 'button must be released after cancellation');
});

test('shipped source carries the intent-key wiring', () => {
  const start = source.indexOf('دلیل بازپرداخت (الزامی):');
  const end = source.indexOf("document.getElementById('cpms-fin-receipt-btn')", start);
  assert(start >= 0 && end > start, 'refund branch not found');
  const branch = source.slice(start, end);
  for (const token of ['refundKeyFor(', 'clearRefundIntent()', 'btn.disabled', 'refundRetryMessage(', '.catch(', '.finally(']) {
    assert(branch.includes(token), 'refund branch is missing ' + token);
  }
  assert(!branch.includes('crypto.randomUUID'), 'refund branch must not mint a key inline');
  assert(fn('uidFallback').includes('getRandomValues'), 'fallback must use getRandomValues');
  assert(fn('refundRetryMessage').includes('وضعیت پرداخت را بررسی کنید'), 'Persian check-first text missing');
});

(async () => {
  let failures = 0;
  for (const c of checks) {
    try { await c.run(); console.log('ok - ' + c.name); }
    catch (error) { failures++; console.error('FAIL - ' + c.name + ': ' + (error && error.message ? error.message : String(error))); }
  }
  console.log('\n' + (checks.length - failures) + ' checks passed, ' + failures + ' failed');
  if (failures) process.exit(1);
})();
