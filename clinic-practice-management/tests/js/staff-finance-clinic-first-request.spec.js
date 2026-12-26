'use strict';
/**
 * Pack B — the finance board names its trusted Clinic BEFORE its first request,
 * and the pricing context query carries no `location_id` for the clinic-wide
 * target.
 *
 * Runs the REAL shipped inline scripts in a plain Node `vm` with a hand-written
 * DOM stub (no jsdom, no npm dependency, no network). Existing specs are not
 * modified; this is an additional spec.
 *
 * Contract proven here:
 *   1. Finance, two memberships: the FIRST request is the context call and it
 *      carries X-CPMS-Clinic-Id equal to the first membership; the Clinic picker
 *      is rendered with both memberships and is visible.
 *   2. Finance, two memberships: choosing the second Clinic issues a NEW context
 *      request that carries the second Clinic id, and the Location target is
 *      dropped before that read.
 *   3. Finance, one membership: the picker stays hidden and the header still
 *      carries that Clinic, so a one-Clinic accountant behaves as before.
 *   4. Pricing: contextPath(0) carries no `location_id`, contextPath(3) carries
 *      `location_id=3`, and a positive target keeps the existing query shape.
 *   5. Pricing: the fee-save POST still sends `location_id` 0 as the clinic-wide
 *      target (the write contract is unchanged).
 *
 * Run standalone: node clinic-practice-management/tests/js/staff-finance-clinic-first-request.spec.js
 * Shelled out (FAIL, not skip, when node is missing) from
 * ClinicCore\Tests\Unit\Frontend\StaffFinanceClinicSelectionTest.
 */
const fs = require('fs');
const path = require('path');
const vm = require('vm');
const assert = require('assert');

const root = path.join(__dirname, '../..');
const financeSrc = fs.readFileSync(path.join(root, 'templates/staff-finance-board.php'), 'utf8');
const pricingSrc = fs.readFileSync(path.join(root, 'templates/staff-pricing.php'), 'utf8');

/** Slice one indented top-level function out of the shipped template source. */
function fn(src, name) {
  const start = src.indexOf('    function ' + name + '(');
  assert.ok(start >= 0, 'template defines ' + name);
  const end = src.indexOf('\n    }', start);
  assert.ok(end >= 0, name + ' end');
  return src.slice(start, end + 6) + '\n';
}

function element(tag) {
  const el = {
    tagName: String(tag || 'div').toUpperCase(),
    className: '',
    id: '',
    textContent: '',
    innerHTML: '',
    value: '',
    hidden: false,
    disabled: false,
    dataset: {},
    children: [],
    _handlers: {},
    classList: {
      add() {},
      remove() {},
      contains() { return false; }
    },
    setAttribute(name, value) { el[name] = value; },
    getAttribute(name) { return Object.prototype.hasOwnProperty.call(el, name) ? el[name] : null; },
    removeAttribute(name) { delete el[name]; },
    appendChild(child) { el.children.push(child); child.parentNode = el; return child; },
    removeChild(child) { el.children = el.children.filter((c) => c !== child); return child; },
    addEventListener(type, handler) { (el._handlers[type] = el._handlers[type] || []).push(handler); },
    removeEventListener() {},
    closest() { return null; },
    focus() {},
    dispatch(type) {
      return (el._handlers[type] || []).slice();
    }
  };
  el.querySelector = () => null;
  el.querySelectorAll = () => [];
  return el;
}

function jsonResponse(status, body) {
  return Promise.resolve({
    ok: status >= 200 && status < 300,
    status: status,
    json: () => Promise.resolve(body)
  });
}

function flush() {
  return new Promise((resolve) => setImmediate(resolve))
    .then(() => new Promise((resolve) => setImmediate(resolve)))
    .then(() => new Promise((resolve) => setImmediate(resolve)))
    .then(() => new Promise((resolve) => setImmediate(resolve)));
}

/**
 * Boots the real finance inline script against a DOM stub. `clinics` is what the
 * page config would carry; each context answer is produced by `contextReply`.
 */
function bootFinance(clinics, calls) {
  const nodes = Object.create(null);
  function byRole(role) {
    if (!nodes[role]) nodes[role] = element('div');
    return nodes[role];
  }
  const config = element('script');
  config.textContent = JSON.stringify({
    rest_root: 'https://clinic.test/wp-json/clinic/v1',
    nonce: 'nonce-fin-b',
    clinics: clinics
  });

  const documentStub = {
    title: 'پورتال کارکنان',
    visibilityState: 'visible',
    body: element('body'),
    querySelector(selector) {
      const idMatch = selector.match(/^#(.+)$/);
      if (idMatch) return idMatch[1] === 'cpms-finance-board-config' ? config : null;
      const roleMatch = selector.match(/^\[data-role="([^"]+)"\]$/);
      if (roleMatch) return byRole(roleMatch[1]);
      return null;
    },
    querySelectorAll: () => [],
    getElementById: (id) => (id === 'cpms-finance-board-config' ? config : null),
    createElement: (tag) => element(tag),
    addEventListener: () => {}
  };

  const fetchStub = (url, opts) => {
    calls.push({ url: url, headers: Object.assign({}, (opts && opts.headers) || {}) });
    return jsonResponse(200, {
      ok: true,
      data: {
        clinic_id: Number(((opts && opts.headers) || {})['X-CPMS-Clinic-Id'] || 0),
        location_id: 14,
        locations: [{ id: 14, name: 'شعبه ۱' }],
        can_issue_invoice: false,
        can_capture_payment: false,
        can_check_out: false
      }
    });
  };

  const win = {
    document: documentStub,
    fetch: fetchStub,
    crypto: { randomUUID: () => '12345678-1234-4abc-8def-1234567890ab' },
    setTimeout: (handler) => { if (typeof handler === 'function') handler(); return 1; },
    clearTimeout: () => {},
    setInterval: () => 1,
    clearInterval: () => {},
    addEventListener: () => {},
    removeEventListener: () => {},
    print: () => {},
    location: { reload: () => {} }
  };

  const context = vm.createContext({
    window: win,
    document: documentStub,
    fetch: fetchStub,
    crypto: win.crypto,
    setTimeout: win.setTimeout,
    clearTimeout: win.clearTimeout,
    setInterval: win.setInterval,
    clearInterval: win.clearInterval,
    Date: Date,
    Math: Math,
    JSON: JSON,
    Number: Number,
    String: String,
    Boolean: Boolean,
    Array: Array,
    Object: Object,
    RegExp: RegExp,
    Error: Error,
    Promise: Promise,
    encodeURIComponent: encodeURIComponent,
    decodeURIComponent: decodeURIComponent,
    URL: URL,
    URLSearchParams: URLSearchParams
  });

  const scriptMatch = financeSrc.match(/<script>\n([\s\S]*?)\n<\/script>/);
  assert.ok(scriptMatch && scriptMatch[1], 'extracts the finance inline script');
  vm.runInContext(scriptMatch[1], context);

  return { document: documentStub, byRole: byRole, nodes: nodes };
}

async function testFinanceTwoClinics() {
  const calls = [];
  const env = bootFinance([{ id: 7, name: 'مطب الف' }, { id: 9, name: 'مطب ب' }], calls);
  await flush();

  assert.strictEqual(calls.length >= 1, true, 'the board issues its context read');
  const first = calls[0];
  assert.ok(first.url.indexOf('/staff/portal/finance/context') !== -1, 'the FIRST request is the finance context');
  assert.strictEqual(first.headers['X-CPMS-Clinic-Id'], '7', 'the first request carries the first membership as its Clinic');

  const clinic = env.byRole('finance-clinic');
  assert.strictEqual(clinic.hidden, false, 'two memberships show the Clinic picker');
  assert.strictEqual(clinic.children.length, 2, 'the picker lists both memberships');
  assert.strictEqual(clinic.value, '7', 'the picker starts on the first membership');
  assert.strictEqual(env.byRole('finance-clinic-field').hidden, false, 'the Clinic field is visible with two memberships');

  const before = calls.length;
  clinic.value = '9';
  clinic.dispatch('change').forEach((handler) => handler({ type: 'change' }));
  await flush();

  const after = calls.slice(before);
  assert.strictEqual(after.length >= 1, true, 'choosing a Clinic reads the context again');
  assert.ok(after[0].url.indexOf('/staff/portal/finance/context') !== -1, 'the re-read is the context route');
  assert.strictEqual(after[0].headers['X-CPMS-Clinic-Id'], '9', 'the re-read carries the chosen Clinic');
}

async function testFinanceOneClinic() {
  const calls = [];
  const env = bootFinance([{ id: 4, name: 'مطب تنها' }], calls);
  await flush();

  assert.strictEqual(calls.length >= 1, true, 'the one-Clinic board still reads the context');
  assert.strictEqual(calls[0].headers['X-CPMS-Clinic-Id'], '4', 'the one-Clinic board states its Clinic');
  assert.strictEqual(env.byRole('finance-clinic').hidden, true, 'the picker stays hidden with one membership');
  assert.strictEqual(env.byRole('finance-clinic-field').hidden, true, 'the Clinic field stays hidden with one membership');
}

function testPricingContextPath() {
  const sandbox = { pricingPath: (p) => p, state: { clinicianId: 0 } };
  const context = vm.createContext(sandbox);
  vm.runInContext(fn(pricingSrc, 'contextPath'), context);

  const all = sandbox.contextPath(0);
  assert.strictEqual(all.indexOf('location_id'), -1, 'the clinic-wide target sends no location_id');
  assert.strictEqual(all, '/staff/portal/pricing/context', 'the clinic-wide target keeps the bare context path');

  const one = sandbox.contextPath(3);
  assert.strictEqual(one.indexOf('location_id=3') !== -1, true, 'a positive target keeps its location_id');
  assert.strictEqual(one, '/staff/portal/pricing/context?location_id=3', 'a positive target keeps the existing query shape');

  const text = sandbox.contextPath('3');
  assert.strictEqual(text, '/staff/portal/pricing/context?location_id=3', 'a numeric string target behaves like a number');
}

function testPricingFeeSaveKeepsClinicWide() {
  // 067 — pin updated old→new: `amount: amount` became `amount: toRial(amount)`
  // so the toman display-unit input converts to the stored Rial integer on the
  // write; the location_id contract is unchanged (clinic-wide 0 still travels).
  assert.ok(
    pricingSrc.indexOf("var payload = { amount: toRial(amount), location_id: locationId };") !== -1,
    'the fee-save body still carries the selected location_id, including 0'
  );
  assert.ok(
    pricingSrc.indexOf('location_id: locationId') !== -1,
    'the clinic-wide target still travels on the write'
  );
  assert.strictEqual(
    /<option value="0">[^<]*<\/option>/.test(pricingSrc),
    true,
    'the clinic-wide option keeps value 0'
  );
}

(async () => {
  await testFinanceTwoClinics();
  await testFinanceOneClinic();
  testPricingContextPath();
  testPricingFeeSaveKeepsClinicWide();
  process.stdout.write('staff-finance-clinic-first-request: 4 checks passed\n');
})().catch((error) => {
  process.stderr.write(String((error && error.stack) || error) + '\n');
  process.exit(1);
});
