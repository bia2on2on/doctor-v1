/**
 * Package C3 — the doctor and reception day-slot UI of the C2 routes.
 *
 * Runs the REAL shipped functions extracted from
 * `templates/doctor-portal-shell.php` and `templates/staff-reception.php` in a
 * plain Node `vm` with hand-written stubs (no jsdom, no npm dependency, no
 * network, no browser), plus the shipped `assets/js/cpms-ui-text.js` helper.
 *
 * Contract proven here:
 *   1. A day load asks GET /doctor/portal/slots/day (or the reception path)
 *      with the bound scope, and renders PERSIAN labels and PERSIAN digits for
 *      free / closed / booked / held rows.
 *   2. Row actions come from the rendered attributes: a free row carries the
 *      close action and a closed row carries the reopen action; a booked or
 *      held row carries no active action.
 *   3. A close or reopen calls the C2 write route with the row id, then reads
 *      the day again from the server, and the inline Persian answer stays
 *      visible after that read.
 *   4. A lost scope hides the section and clears the rendered rows.
 *   5. Reception repeats 1-3 with the clinician selector in the query and the
 *      body, and refreshes the booking and reschedule slot lists when the
 *      clinician and the date of those lists match the day on screen.
 *   6. Reception row clicks arrive through the shipped document `click`
 *      listener, so the wiring of the template is under test, not only the
 *      handler.
 *   7. An answer that does not carry the requested id is not a success (the
 *      Persian fallback sentence is shown instead), a failed re-read keeps the
 *      action answer and adds the "list not refreshed" warning, the controls of
 *      the scope are held while a write runs and the re-read uses the values at
 *      completion time, and a superseded day read leaves a newer one in place.
 *
 * Run standalone: node clinic-practice-management/tests/js/slot-open-state-c3-ui.spec.js
 */
'use strict';

var fs = require('fs');
var path = require('path');
var vm = require('vm');

var pluginRoot = path.join(__dirname, '..', '..');

function read(rel) {
  return fs.readFileSync(path.join(pluginRoot, rel), 'utf8');
}

var failures = 0;
var checks = 0;

function fail(name, message) {
  failures++;
  console.error('FAIL - ' + name + ': ' + message);
}

function check(name, condition, message) {
  checks++;
  if (condition) {
    console.log('ok - ' + name);
  } else {
    fail(name, message);
  }
}

/** Extract one top-level (column-0) function from a shipped template. */
function topFunction(source, name) {
  var start = source.indexOf('\nfunction ' + name + '(');
  if (start < 0) {
    throw new Error('function exists: ' + name);
  }
  var end = source.indexOf('\nfunction ', start + 1);
  if (end <= start) {
    throw new Error('next function bounds ' + name);
  }
  return source.slice(start + 1, end);
}

/** Extract one 4-space-indented function from a shipped template. */
function indentedFunction(source, name) {
  var start = source.indexOf('\n    function ' + name + '(');
  if (start < 0) {
    throw new Error('function exists: ' + name);
  }
  var end = source.indexOf('\n    function ', start + 1);
  if (end <= start) {
    throw new Error('next function bounds ' + name);
  }
  return source.slice(start + 1, end);
}

var PERSIAN_DIGIT = /[۰-۹]/;
var LATIN_DIGIT = /[0-9]/;

function loadUiText() {
  var window = {};
  var context = { window: window, console: console };
  vm.createContext(context);
  vm.runInContext(read('assets/js/cpms-ui-text.js'), context);
  return window.CpmsText;
}

var CpmsText = loadUiText();

/* ------------------------------ stubs ------------------------------------ */

function fakeNode(extra) {
  var node = {
    hidden: true,
    disabled: false,
    value: '',
    textContent: '',
    innerHTML: '',
    className: '',
    listeners: {},
    addEventListener: function (name, handler) {
      this.listeners[name] = handler;
    }
  };
  Object.keys(extra || {}).forEach(function (key) {
    node[key] = extra[key];
  });
  return node;
}

/** One day response: free, closed, booked, held and past rows. */
var DAY_ROWS = [
  { id: 11, time: '09:00', duration_min: 20, capacity: 1, booked_count: 0, held_count: 0, is_open: true, state: 'free' },
  { id: 12, time: '09:20', duration_min: 20, capacity: 1, booked_count: 0, held_count: 0, is_open: false, state: 'closed' },
  { id: 13, time: '09:40', duration_min: 20, capacity: 1, booked_count: 1, held_count: 0, is_open: true, state: 'booked' },
  { id: 14, time: '10:00', duration_min: 20, capacity: 1, booked_count: 0, held_count: 1, is_open: true, state: 'held' },
  { id: 15, time: '10:20', duration_min: 20, capacity: 1, booked_count: 0, held_count: 0, is_open: true, state: 'past' }
];

function dayBody(rows) {
  return { status: 200, body: { data: { date: '2026-03-20', slots: rows || DAY_ROWS } } };
}

function clickNode(action, slotId) {
  return {
    disabled: false,
    getAttribute: function (name) {
      if (name === 'data-action') { return action; }
      if (name === 'data-slot-id') { return String(slotId); }
      return null;
    }
  };
}

function wait() {
  return new Promise(function (resolve) { setTimeout(resolve, 30); });
}

function rowSlice(html, id) {
  var rows = html.split('data-role="slot-item"').slice(1);
  var found = '';
  rows.forEach(function (row) {
    if (row.indexOf('data-slot-id="' + id + '"') !== -1) { found = row; }
  });
  return found;
}

/** The shipped reception document `click` listener that starts a row action. */
function receptionClickDispatcher(source) {
  var marker = "    document.addEventListener('click', function (event) {";
  var from = 0;
  while (true) {
    var start = source.indexOf(marker, from);
    if (start < 0) {
      throw new Error('reception slot click dispatcher exists');
    }
    var end = source.indexOf('\n    });', start);
    if (end <= start) {
      throw new Error('reception click dispatcher bounds');
    }
    var block = source.slice(start, end + '\n    });'.length);
    if (block.indexOf('slot-close') !== -1 && block.indexOf('slot-reopen') !== -1) {
      return block;
    }
    from = start + marker.length;
  }
}

/* ------------------------------ doctor ----------------------------------- */

var DOCTOR_FUNCTIONS = [
  'slotStateLabel', 'slotTimeLabel', 'slotActionHtml', 'renderSlotDay', 'slotSetNotice',
  'resetSlotDay', 'loadSlotDayFromControls', 'slotDayPath', 'loadSlotDay', 'slotChange', 'slotOnClick'
];

function doctorNodes() {
  return {
    '[data-role="slots-section"]': fakeNode(),
    '[data-role="slots-list"]': fakeNode(),
    '[data-role="slots-empty"]': fakeNode(),
    '[data-role="slots-count"]': fakeNode(),
    '[data-role="slots-success"]': fakeNode(),
    '[data-role="slots-error"]': fakeNode(),
    '[data-role="slots-date"]': fakeNode({ value: '2026-03-20' }),
    '[data-role="slots-load"]': fakeNode()
  };
}

function doctorContext(nodes, apiImpl) {
  var calls = [];
  var context = {
    calls: calls,
    nodes: nodes,
    Promise: Promise,
    console: console,
    window: { CpmsText: CpmsText },
    state: {
      selectedClinicId: 4,
      selectedLocationId: 9,
      slotRows: [],
      slotDate: null,
      slotBusy: false,
      slotDaySeq: 0
    },
    document: {
      querySelector: function (sel) {
        return nodes[sel] || null;
      }
    },
    api: function (method, url, body, headers) {
      calls.push({ method: method, url: url, body: body, headers: headers });
      return apiImpl(method, url, body, headers, calls.length);
    },
    scopeHeaders: function () {
      return { 'X-CPMS-Clinic-Id': '4', 'X-CPMS-Location-Id': '9' };
    }
  };
  var shell = read('templates/doctor-portal-shell.php');
  vm.createContext(context);
  ['esc', 'qs', 'show', 'hide', 'cpmsFaDigits'].forEach(function (name) {
    vm.runInContext(topFunction(shell, name), context);
  });
  DOCTOR_FUNCTIONS.forEach(function (name) {
    vm.runInContext(topFunction(shell, name), context);
  });
  return context;
}

function doctorDay(nodes, writeAnswer) {
  return doctorContext(nodes, function (method) {
    if (method === 'POST') { return Promise.resolve(writeAnswer); }
    return Promise.resolve(dayBody(DAY_ROWS.map(function (row) {
      return row.id === 11 && writeAnswer.closedRow ? { id: 11, time: '09:00', state: 'closed', is_open: false } : row;
    })));
  });
}

/* J1 — the doctor day load renders Persian labels and digits. */
function j1() {
  var nodes = doctorNodes();
  var ctx = doctorDay(nodes, { status: 200, body: { data: { closed: [], refused: [] } } });
  return Promise.resolve(ctx.loadSlotDay('2026-03-20', false)).then(function () {
    var first = ctx.calls[0] || {};
    check('J1 GET day route',
      first.method === 'GET' && String(first.url).indexOf('/doctor/portal/slots/day') === 0,
      'the first call was ' + String(first.method) + ' ' + String(first.url));
    check('J1 GET day carries the date',
      String(first.url).indexOf('date=2026-03-20') !== -1,
      'the date is missing from ' + String(first.url));
    check('J1 GET day carries the bound scope',
      first.headers && first.headers['X-CPMS-Clinic-Id'] === '4' && first.headers['X-CPMS-Location-Id'] === '9',
      'the scope headers are missing');

    var html = nodes['[data-role="slots-list"]'].innerHTML;
    check('J1 section becomes visible', nodes['[data-role="slots-section"]'].hidden === false, 'the section stayed hidden');
    check('J1 free label', html.indexOf('آزاد') !== -1, 'the free label is missing');
    check('J1 closed label', html.indexOf('بسته') !== -1, 'the closed label is missing');
    check('J1 booked label', html.indexOf('دارای نوبت') !== -1, 'the booked label is missing');
    check('J1 held label', html.indexOf('در حال رزرو') !== -1, 'the held label is missing');
    check('J1 time label is Persian', String(ctx.slotTimeLabel('09:00')) === '۰۹:۰۰',
      'the time label is ' + String(ctx.slotTimeLabel('09:00')));
    check('J1 rendered times are Persian',
      html.indexOf('۰۹:۰۰') !== -1 && html.indexOf('>09:00<') === -1,
      'the rendered time is not Persian');
    check('J1 free row carries the close action', rowSlice(html, 11).indexOf('data-action="slot-close"') !== -1,
      'the free row has no close action');
    check('J1 closed row carries the reopen action', rowSlice(html, 12).indexOf('data-action="slot-reopen"') !== -1,
      'the closed row has no reopen action');
    check('J1 booked row carries no action', rowSlice(html, 13).indexOf('data-action="slot-') === -1,
      'the booked row exposes an action');
    check('J1 held row carries no action', rowSlice(html, 14).indexOf('data-action="slot-') === -1,
      'the held row exposes an action');
    check('J1 count is Persian',
      nodes['[data-role="slots-count"]'].textContent.indexOf('۵') !== -1 &&
      LATIN_DIGIT.test(nodes['[data-role="slots-count"]'].textContent) === false,
      'the counter carries a Latin digit: ' + String(nodes['[data-role="slots-count"]'].textContent));
  });
}

/* J2 — the doctor close keeps its answer after the re-read. */
function j2() {
  var nodes = doctorNodes();
  var answer = { status: 200, body: { data: { closed: [11], refused: [] } }, closedRow: true };
  var ctx = doctorDay(nodes, answer);
  return Promise.resolve(ctx.loadSlotDay('2026-03-20', false)).then(function () {
    var clicked = ctx.slotOnClick({ target: clickNode('slot-close', 11) });
    check('J2 close click is handled', clicked === true, 'the click path ignored the close action');
    return wait();
  }).then(function () {
    var post = ctx.calls.filter(function (call) { return call.method === 'POST'; })[0] || {};
    check('J2 close route', String(post.url).indexOf('/doctor/portal/slots/close') !== -1,
      'the close route was not called: ' + String(post.url));
    check('J2 close body carries the row id',
      post.body && Array.isArray(post.body.slot_ids) && post.body.slot_ids.length === 1 && post.body.slot_ids[0] === 11,
      'the close body did not carry the row id');
    check('J2 close carries the bound scope', post.headers && post.headers['X-CPMS-Clinic-Id'] === '4',
      'the write call dropped the scope headers');
    var writeIndex = ctx.calls.map(function (call) { return call.method; }).indexOf('POST');
    var reread = ctx.calls.slice(writeIndex + 1).filter(function (call) {
      return call.method === 'GET' && String(call.url).indexOf('/doctor/portal/slots/day') !== -1;
    });
    check('J2 day is read again after the write', reread.length >= 1, 'the day was not read again after the close');
    check('J2 rows come from the re-read',
      nodes['[data-role="slots-list"]'].innerHTML.split('data-role="slot-item"').slice(1).length === DAY_ROWS.length &&
      rowSlice(nodes['[data-role="slots-list"]'].innerHTML, 11).indexOf('data-slot-state="closed"') !== -1,
      'the rows after the write did not come from the re-read');
    check('J2 success answer stays visible',
      nodes['[data-role="slots-success"]'].hidden === false &&
      String(nodes['[data-role="slots-success"]'].textContent).indexOf('بسته') !== -1,
      'the success answer was lost: ' + String(nodes['[data-role="slots-success"]'].textContent));
  });
}

/* J2b — the doctor refusal stays visible after the re-read. */
function j2b() {
  var nodes = doctorNodes();
  var refused = {
    status: 200,
    body: { data: { closed: [], refused: [{ slot_id: 11, code: 'has_booking', message: 'این ساعت نوبت دارد؛ از منشی بخواهید اول لغو کند' }] } }
  };
  var ctx = doctorDay(nodes, refused);
  return Promise.resolve(ctx.loadSlotDay('2026-03-20', false)).then(function () {
    ctx.slotOnClick({ target: clickNode('slot-close', 11) });
    return wait();
  }).then(function () {
    check('J2b refusal stays visible',
      nodes['[data-role="slots-error"]'].hidden === false &&
      String(nodes['[data-role="slots-error"]'].textContent).indexOf('این ساعت نوبت دارد') !== -1,
      'the refusal answer was lost: ' + String(nodes['[data-role="slots-error"]'].textContent));
  });
}

/* J2c — the doctor reopen keeps its own answer. */
function j2c() {
  var nodes = doctorNodes();
  var ctx = doctorDay(nodes, { status: 200, body: { data: { reopened: [12], refused: [] } } });
  return Promise.resolve(ctx.loadSlotDay('2026-03-20', false)).then(function () {
    ctx.slotOnClick({ target: clickNode('slot-reopen', 12) });
    return wait();
  }).then(function () {
    var post = ctx.calls.filter(function (call) { return call.method === 'POST'; })[0] || {};
    check('J2c reopen route', String(post.url).indexOf('/doctor/portal/slots/reopen') !== -1,
      'the reopen route was not called: ' + String(post.url));
    check('J2c reopen body carries the row id',
      post.body && Array.isArray(post.body.slot_ids) && post.body.slot_ids[0] === 12,
      'the reopen body did not carry the row id');
    var writeIndex = ctx.calls.map(function (call) { return call.method; }).indexOf('POST');
    check('J2c day is read again after the reopen',
      ctx.calls.slice(writeIndex + 1).filter(function (call) {
        return call.method === 'GET' && String(call.url).indexOf('/doctor/portal/slots/day') !== -1;
      }).length >= 1,
      'the day was not read again after the reopen');
    check('J2c reopen answer stays visible',
      nodes['[data-role="slots-success"]'].hidden === false &&
      String(nodes['[data-role="slots-success"]'].textContent).indexOf('باز') !== -1,
      'the reopen answer was lost: ' + String(nodes['[data-role="slots-success"]'].textContent));
  });
}

/* J3 — a lost scope hides the section and clears the rows. */
function j3() {
  var nodes = doctorNodes();
  var ctx = doctorDay(nodes, { status: 200, body: { data: { closed: [], refused: [] } } });
  return Promise.resolve(ctx.loadSlotDay('2026-03-20', false)).then(function () {
    var filled = nodes['[data-role="slots-list"]'].innerHTML.length > 0;
    ctx.state.selectedClinicId = null;
    ctx.resetSlotDay();
    check('J3 rows were rendered before the scope loss', filled, 'no row was rendered before the scope loss');
    check('J3 scope loss hides the section', nodes['[data-role="slots-section"]'].hidden === true, 'the section stayed visible');
    check('J3 scope loss clears the rows', nodes['[data-role="slots-list"]'].innerHTML === '', 'the rows stayed in the list');
    check('J3 scope loss clears the answers',
      nodes['[data-role="slots-success"]'].hidden === true && nodes['[data-role="slots-error"]'].hidden === true,
      'an answer stayed visible');
  });
}

/* J6 — F3: a 200 answer that does not carry the id is not a success. */
function j6() {
  var cases = [
    { name: 'J6 empty applied list', answer: { status: 200, body: { data: { closed: [], refused: [] } } } },
    { name: 'J6 unreadable body', answer: { status: 200, body: 'OK' } },
    {
      name: 'J6 refusal of another row',
      answer: { status: 200, body: { data: { closed: [], refused: [{ slot_id: 99, code: 'has_booking', message: 'ردیف دیگر' }] } } },
      other: 'ردیف دیگر'
    }
  ];
  return cases.reduce(function (chain, entry) {
    return chain.then(function () {
      var nodes = doctorNodes();
      var ctx = doctorDay(nodes, entry.answer);
      return Promise.resolve(ctx.loadSlotDay('2026-03-20', false)).then(function () {
        ctx.slotOnClick({ target: clickNode('slot-close', 11) });
        return wait();
      }).then(function () {
        var errorText = String(nodes['[data-role="slots-error"]'].textContent);
        check(entry.name + ' is not called a success',
          nodes['[data-role="slots-success"]'].textContent.indexOf('بسته شد') === -1 && nodes['[data-role="slots-error"]'].hidden === false,
          'the answer was still reported as a success');
        check(entry.name + ' carries the fallback sentence',
          errorText.indexOf('وضعیت این ساعت تغییر نکرد') !== -1,
          'the fallback sentence is missing: ' + errorText);
        if (entry.other) {
          check(entry.name + ' does not borrow the message of another row',
            errorText.indexOf(entry.other) === -1,
            'the message of another row was used: ' + errorText);
        }
      });
    });
  }, Promise.resolve());
}

/* J7 — F4: a failed re-read keeps the action answer and adds the warning. */
function j7() {
  var nodes = doctorNodes();
  var wrote = false;
  var ctx = doctorContext(nodes, function (method) {
    if (method === 'POST') {
      wrote = true;
      return Promise.resolve({ status: 200, body: { data: { closed: [11], refused: [] } } });
    }
    if (wrote) {
      return Promise.reject(new Error('day read aborted'));
    }
    return Promise.resolve(dayBody(DAY_ROWS));
  });
  return Promise.resolve(ctx.loadSlotDay('2026-03-20', false)).then(function () {
    ctx.slotOnClick({ target: clickNode('slot-close', 11) });
    return wait();
  }).then(function () {
    var text = String(nodes['[data-role="slots-error"]'].textContent);
    check('J7 action answer survives the failed re-read', text.indexOf('ساعت بسته شد') !== -1,
      'the action answer was lost: ' + text);
    check('J7 failed re-read adds the warning',
      text.indexOf('فهرست ساعت‌ها به‌روز نشد؛ صفحه را دوباره باز کنید.') !== -1,
      'the warning is missing: ' + text);
  });
}

/* J8 — F2: the date is held during the write and the re-read uses its value. */
function j8() {
  var nodes = doctorNodes();
  var resolveWrite = null;
  var ctx = doctorContext(nodes, function (method) {
    if (method === 'POST') {
      return new Promise(function (resolve) {
        resolveWrite = function () {
          resolve({ status: 200, body: { data: { closed: [11], refused: [] } } });
        };
      });
    }
    return Promise.resolve(dayBody(DAY_ROWS));
  });
  return Promise.resolve(ctx.loadSlotDay('2026-03-20', false)).then(function () {
    ctx.slotOnClick({ target: clickNode('slot-close', 11) });
    return wait();
  }).then(function () {
    check('J8 date is held during the write', nodes['[data-role="slots-date"]'].disabled === true,
      'the date picker stayed usable during the write');
    check('J8 load control is held during the write', nodes['[data-role="slots-load"]'].disabled === true,
      'the load control stayed usable during the write');
    nodes['[data-role="slots-date"]'].value = '2026-03-21';
    resolveWrite();
    return wait();
  }).then(function () {
    var reads = ctx.calls.filter(function (call) {
      return call.method === 'GET' && String(call.url).indexOf('/doctor/portal/slots/day') !== -1;
    });
    var last = reads[reads.length - 1] || {};
    check('J8 re-read uses the date shown at completion',
      String(last.url).indexOf('date=2026-03-21') !== -1,
      'the re-read used ' + String(last.url));
    check('J8 date is released after the write', nodes['[data-role="slots-date"]'].disabled === false,
      'the date picker stayed disabled');
    check('J8 load control is released after the write', nodes['[data-role="slots-load"]'].disabled === false,
      'the load control stayed disabled');
  });
}

/* J9 — F5: a superseded day read leaves the newer one in place. */
function j9() {
  var nodes = doctorNodes();
  var pending = [];
  var ctx = doctorContext(nodes, function (method, url) {
    return new Promise(function (resolve, reject) {
      pending.push({ resolve: resolve, reject: reject, url: url });
    });
  });
  var first = ctx.loadSlotDay('2026-03-21', false);
  var second = ctx.loadSlotDay('2026-03-22', false);
  pending[1].resolve(dayBody(DAY_ROWS));
  return Promise.resolve(second).then(function () {
    pending[0].reject(new Error('stale day read'));
    return Promise.resolve(first);
  }).then(function () {
    return wait();
  }).then(function () {
    check('J9 stale day failure is dropped', nodes['[data-role="slots-error"]'].hidden === true,
      'the stale failure was announced: ' + String(nodes['[data-role="slots-error"]'].textContent));
    check('J9 newer day stays rendered',
      String(nodes['[data-role="slots-list"]'].innerHTML).indexOf('data-role="slot-item"') !== -1,
      'the newer day was cleared by the stale answer');
  });
}

/* ------------------------------ reception -------------------------------- */

var RECEPTION_FUNCTIONS = [
  'slotsStateLabel', 'slotsActionHtml', 'renderSlotsDay', 'setSlotsState', 'slotsSyncControls',
  'resetSlotsDay', 'slotsCurrent', 'slotsDayPath', 'slotsLoadDay', 'slotsChange', 'slotsOnClick'
];

function receptionNodes() {
  return {
    'sr-slots': fakeNode(),
    'sr-slots-list': fakeNode(),
    'sr-slots-state': fakeNode(),
    'sr-slots-empty': fakeNode(),
    'sr-slots-clinician': fakeNode({ value: '3' }),
    'sr-slots-date': fakeNode({ value: '2026-03-20' })
  };
}

function receptionContext(nodes, apiImpl, book, reschedule, refreshed) {
  var calls = [];
  var clickBox = { handler: null };
  var context = {
    calls: calls,
    nodes: nodes,
    Promise: Promise,
    console: console,
    CONFIG: { restRoot: 'https://example.test/wp-json/clinic/v1', nonce: 'n' },
    state: { clinicId: 4, locationId: 9, locationName: 'مرکز' },
    slotsView: { busy: false, rows: [], seq: 0 },
    book: book,
    reschedule: reschedule,
    bookLoadSlots: function (preserve) { refreshed.push({ list: 'book', preserve: preserve }); },
    rescheduleLoadSlots: function (preserve) { refreshed.push({ list: 'reschedule', preserve: preserve }); },
    document: {
      querySelector: function (sel) {
        if (nodes[sel]) { return nodes[sel]; }
        var byRole = /^\[data-role="(.+)"\]$/.exec(sel);
        return (byRole && nodes[byRole[1]]) ? nodes[byRole[1]] : null;
      },
      querySelectorAll: function () { return []; },
      addEventListener: function (name, handler) {
        if (name === 'click') {
          clickBox.handler = handler;
        }
      }
    },
    api: function (url, options) {
      calls.push({ url: url, options: options || {} });
      return apiImpl(url, options || {}, calls.length);
    }
  };
  var reception = read('templates/staff-reception.php');
  vm.createContext(context);
  ['el', 'escapeHtml', 'faDigits', 'payloadOf', 'errorCodeOf', 'errorMessageOf'].forEach(function (name) {
    vm.runInContext(indentedFunction(reception, name), context);
  });
  RECEPTION_FUNCTIONS.forEach(function (name) {
    vm.runInContext(indentedFunction(reception, name), context);
  });
  // The shipped listener, not the handler, is what the row click goes through.
  vm.runInContext(receptionClickDispatcher(reception), context);
  context.dispatchClick = function (action, slotId) {
    if (typeof clickBox.handler !== 'function') {
      throw new Error('the reception template installed no document click listener');
    }
    clickBox.handler({ target: clickNode(action, slotId) });
  };
  return context;
}

function receptionDay() {
  return { status: 200, ok: true, body: { data: { date: '2026-03-20', slots: DAY_ROWS } } };
}

/* J4 — reception day load, close, refusal and the stale-list refresh. */
function j4() {
  var nodes = receptionNodes();
  var book = { clinicianId: 3, date: '2026-03-20', slots: [] };
  var reschedule = { clinicianId: 5, date: '2026-03-20', slots: [] };
  var refreshed = [];
  var written = [];
  var ctx = receptionContext(nodes, function (url, options) {
    if (String(url).indexOf('/slots/day') !== -1) { return Promise.resolve(receptionDay()); }
    written.push({ url: url, options: options });
    return Promise.resolve({ status: 200, ok: true, body: { data: { closed: [11], reopened: [12], refused: [] } } });
  }, book, reschedule, refreshed);

  return Promise.resolve(ctx.slotsLoadDay(false)).then(function () {
    var first = ctx.calls[0] || {};
    check('J4 GET day route', String(first.url).indexOf('/staff/portal/reception/slots/day') !== -1,
      'the day route was not called: ' + String(first.url));
    check('J4 GET day carries the clinician selector', String(first.url).indexOf('clinician_id=3') !== -1,
      'the clinician selector is missing from ' + String(first.url));
    check('J4 GET day carries the date', String(first.url).indexOf('date=2026-03-20') !== -1,
      'the date is missing from ' + String(first.url));

    var html = nodes['sr-slots-list'].innerHTML;
    check('J4 free label', html.indexOf('آزاد') !== -1, 'the free label is missing');
    check('J4 closed label', html.indexOf('بسته') !== -1, 'the closed label is missing');
    check('J4 booked label', html.indexOf('دارای نوبت') !== -1, 'the booked label is missing');
    check('J4 time label is Persian', String(ctx.faDigits('09:00')) === '۰۹:۰۰',
      'the time label is ' + String(ctx.faDigits('09:00')));
    check('J4 rendered times are Persian', html.indexOf('۰۹:۰۰') !== -1 && html.indexOf('>09:00<') === -1,
      'the rendered time is not Persian');
    check('J4 free row carries the close action', html.indexOf('data-action="slot-close"') !== -1, 'the close action is missing');
    check('J4 closed row carries the reopen action', html.indexOf('data-action="slot-reopen"') !== -1, 'the reopen action is missing');

    ctx.dispatchClick('slot-close', 11);
    return wait();
  }).then(function () {
    var post = written[0] || {};
    check('J4 click arrives through the document listener', written.length >= 1,
      'no write reached the api after a real row click');
    check('J4 close route', String(post.url).indexOf('/staff/portal/reception/slots/close') !== -1,
      'the close route was not called: ' + String(post.url));
    check('J4 close body carries clinician and row',
      post.options && post.options.body && post.options.body.clinician_id === 3 &&
      Array.isArray(post.options.body.slot_ids) && post.options.body.slot_ids[0] === 11,
      'the close body did not carry the clinician and the row id');
    var writeIndex = ctx.calls.map(function (call) { return String(call.url).indexOf('/slots/close') !== -1; }).indexOf(true);
    var reread = ctx.calls.slice(writeIndex + 1).filter(function (call) {
      return String(call.url).indexOf('/slots/day') !== -1;
    });
    check('J4 day is read again after the close', reread.length >= 1, 'the day was not read again after the close');
    check('J4 booking list is refreshed when clinician and date match',
      refreshed.filter(function (entry) { return entry.list === 'book'; }).length >= 1,
      'the booking slot list was not refreshed');
    check('J4 reschedule list is not refreshed for a different clinician',
      refreshed.filter(function (entry) { return entry.list === 'reschedule'; }).length === 0,
      'the reschedule list was refreshed for a different clinician');
    check('J4 success answer stays visible',
      String(nodes['sr-slots-state'].textContent).indexOf('بسته') !== -1,
      'the success answer was lost: ' + String(nodes['sr-slots-state'].textContent));
  });
}

/* J4b — reception refusal stays visible after the re-read. */
function j4b() {
  var nodes = receptionNodes();
  var book = { clinicianId: 3, date: '2026-03-20', slots: [] };
  var refreshed = [];
  var ctx = receptionContext(nodes, function (url) {
    if (String(url).indexOf('/slots/day') !== -1) { return Promise.resolve(receptionDay()); }
    return Promise.resolve({
      status: 200,
      ok: true,
      body: { data: { closed: [], refused: [{ slot_id: 11, code: 'has_booking', message: 'این ساعت نوبت دارد؛ ابتدا نوبت را لغو کنید' }] } }
    });
  }, book, { clinicianId: 5, date: '2026-03-20' }, refreshed);

  return Promise.resolve(ctx.slotsLoadDay(false)).then(function () {
    ctx.dispatchClick('slot-close', 11);
    return wait();
  }).then(function () {
    check('J4b refusal stays visible',
      String(nodes['sr-slots-state'].textContent).indexOf('این ساعت نوبت دارد') !== -1,
      'the refusal answer was lost: ' + String(nodes['sr-slots-state'].textContent));
  });
}

/* J4c — reception reopen repeats the re-read and the stale-list refresh. */
function j4c() {
  var nodes = receptionNodes();
  var refreshed = [];
  var written = [];
  var ctx = receptionContext(nodes, function (url, options) {
    if (String(url).indexOf('/slots/day') !== -1) { return Promise.resolve(receptionDay()); }
    written.push({ url: url, options: options });
    return Promise.resolve({ status: 200, ok: true, body: { data: { reopened: [12], refused: [] } } });
  }, { clinicianId: 3, date: '2026-03-20' }, { clinicianId: 3, date: '2026-03-21' }, refreshed);

  return Promise.resolve(ctx.slotsLoadDay(false)).then(function () {
    ctx.dispatchClick('slot-reopen', 12);
    return wait();
  }).then(function () {
    var post = written[0] || {};
    check('J4c reopen route', String(post.url).indexOf('/staff/portal/reception/slots/reopen') !== -1,
      'the reopen route was not called: ' + String(post.url));
    check('J4c reopen body carries clinician and row',
      post.options && post.options.body && post.options.body.clinician_id === 3 &&
      Array.isArray(post.options.body.slot_ids) && post.options.body.slot_ids[0] === 12,
      'the reopen body did not carry the clinician and the row id');
    check('J4c booking list is refreshed after the reopen',
      refreshed.filter(function (entry) { return entry.list === 'book'; }).length >= 1,
      'the booking slot list was not refreshed after the reopen');
    check('J4c reopen answer stays visible',
      String(nodes['sr-slots-state'].textContent).indexOf('باز') !== -1,
      'the reopen answer was lost: ' + String(nodes['sr-slots-state'].textContent));
    return j5(nodes);
  });
}

/* J5 — reception scope loss clears the rows and the answer. */
function j5(nodes) {
  nodes['sr-slots-list'].innerHTML = '<li>stale</li>';
  nodes['sr-slots-state'].textContent = 'stale';
  var ctx = receptionContext(nodes, function () { return Promise.resolve(receptionDay()); },
    { clinicianId: 3, date: '2026-03-20' }, { clinicianId: 3, date: '2026-03-20' }, []);
  ctx.resetSlotsDay();
  check('J5 scope loss clears the reception rows', nodes['sr-slots-list'].innerHTML === '', 'the rows stayed in the list');
  check('J5 scope loss clears the reception answer', String(nodes['sr-slots-state'].textContent) === '', 'the answer stayed visible');
}

/* J6r — F3: reception does not announce an answer without the requested id. */
function j6r() {
  var cases = [
    { name: 'J6r empty applied list', body: { data: { closed: [], refused: [] } } },
    { name: 'J6r unreadable body', body: 'OK' },
    {
      name: 'J6r refusal of another row',
      body: { data: { closed: [], refused: [{ slot_id: 99, code: 'has_booking', message: 'ردیف دیگر' }] } },
      other: 'ردیف دیگر'
    }
  ];
  return cases.reduce(function (chain, entry) {
    return chain.then(function () {
      var nodes = receptionNodes();
      var ctx = receptionContext(nodes, function (url) {
        if (String(url).indexOf('/slots/day') !== -1) { return Promise.resolve(receptionDay()); }
        return Promise.resolve({ status: 200, ok: true, body: entry.body });
      }, { clinicianId: 3, date: '2026-03-20' }, { clinicianId: 5, date: '2026-03-20' }, []);
      return Promise.resolve(ctx.slotsLoadDay(false)).then(function () {
        ctx.dispatchClick('slot-close', 11);
        return wait();
      }).then(function () {
        var text = String(nodes['sr-slots-state'].textContent);
        check(entry.name + ' carries the fallback sentence',
          text.indexOf('وضعیت این ساعت تغییر نکرد') !== -1,
          'the fallback sentence is missing: ' + text);
        if (entry.other) {
          check(entry.name + ' does not borrow the message of another row',
            text.indexOf(entry.other) === -1,
            'the message of another row was used: ' + text);
        }
      });
    });
  }, Promise.resolve());
}

/* J7r — F4: a failed re-read keeps the reception answer and adds the warning. */
function j7r() {
  var nodes = receptionNodes();
  var wrote = false;
  var ctx = receptionContext(nodes, function (url) {
    if (String(url).indexOf('/slots/day') !== -1) {
      return wrote ? Promise.reject(new Error('day read aborted')) : Promise.resolve(receptionDay());
    }
    wrote = true;
    return Promise.resolve({ status: 200, ok: true, body: { data: { closed: [11], refused: [] } } });
  }, { clinicianId: 3, date: '2026-03-20' }, { clinicianId: 5, date: '2026-03-20' }, []);
  return Promise.resolve(ctx.slotsLoadDay(false)).then(function () {
    ctx.dispatchClick('slot-close', 11);
    return wait();
  }).then(function () {
    var text = String(nodes['sr-slots-state'].textContent);
    check('J7r action answer survives the failed re-read', text.indexOf('ساعت بسته شد') !== -1,
      'the action answer was lost: ' + text);
    check('J7r failed re-read adds the warning',
      text.indexOf('فهرست ساعت‌ها به‌روز نشد؛ صفحه را دوباره باز کنید.') !== -1,
      'the warning is missing: ' + text);
  });
}

/* J8r — F2: the reception scope is held during the write. */
function j8r() {
  var nodes = receptionNodes();
  var resolveWrite = null;
  var ctx = receptionContext(nodes, function (url) {
    if (String(url).indexOf('/slots/day') !== -1) { return Promise.resolve(receptionDay()); }
    return new Promise(function (resolve) {
      resolveWrite = function () {
        resolve({ status: 200, ok: true, body: { data: { closed: [11], refused: [] } } });
      };
    });
  }, { clinicianId: 3, date: '2026-03-20' }, { clinicianId: 5, date: '2026-03-20' }, []);
  return Promise.resolve(ctx.slotsLoadDay(false)).then(function () {
    ctx.dispatchClick('slot-close', 11);
    return wait();
  }).then(function () {
    check('J8r clinician selector is held during the write', nodes['sr-slots-clinician'].disabled === true,
      'the clinician selector stayed usable during the write');
    check('J8r date is held during the write', nodes['sr-slots-date'].disabled === true,
      'the date picker stayed usable during the write');
    nodes['sr-slots-date'].value = '2026-03-21';
    resolveWrite();
    return wait();
  }).then(function () {
    var reads = ctx.calls.filter(function (call) { return String(call.url).indexOf('/slots/day') !== -1; });
    var last = reads[reads.length - 1] || {};
    check('J8r re-read uses the date shown at completion',
      String(last.url).indexOf('date=2026-03-21') !== -1,
      'the re-read used ' + String(last.url));
    check('J8r clinician selector is released after the write', nodes['sr-slots-clinician'].disabled === false,
      'the clinician selector stayed disabled');
    check('J8r date is released after the write', nodes['sr-slots-date'].disabled === false,
      'the date picker stayed disabled');
  });
}

/* J9r — F5: a cleared scope supersedes the day read that is still running. */
function j9r() {
  var nodes = receptionNodes();
  var pending = [];
  var ctx = receptionContext(nodes, function (url) {
    return new Promise(function (resolve, reject) {
      pending.push({ resolve: resolve, reject: reject, url: url });
    });
  }, { clinicianId: 3, date: '2026-03-20' }, { clinicianId: 5, date: '2026-03-20' }, []);
  var first = ctx.slotsLoadDay(false);
  var loadingText = String(nodes['sr-slots-state'].textContent);
  nodes['sr-slots-clinician'].value = '';
  var second = ctx.slotsLoadDay(false);
  return Promise.resolve(second).then(function (scoped) {
    check('J9r cleared scope answers without a read', scoped === false, 'the cleared scope still issued a read');
    pending[0].resolve(receptionDay());
    return Promise.resolve(first);
  }).then(function () {
    return wait();
  }).then(function () {
    check('J9r stale day answer is dropped', nodes['sr-slots-list'].innerHTML === '',
      'a superseded day answer repopulated the list');
    check('J9r stale day answer announces nothing',
      String(nodes['sr-slots-state'].textContent) === loadingText,
      'a superseded day answer wrote the state line: ' + String(nodes['sr-slots-state'].textContent));
  });
}

/* ------------------------------ runner ----------------------------------- */

Promise.resolve()
  .then(j1)
  .then(j2)
  .then(j2b)
  .then(j2c)
  .then(j3)
  .then(j6)
  .then(j7)
  .then(j8)
  .then(j9)
  .then(j4)
  .then(j4b)
  .then(j4c)
  .then(j6r)
  .then(j7r)
  .then(j8r)
  .then(j9r)
  .then(function () {
    console.log('');
    console.log('checks passed: ' + checks);
    if (failures) {
      console.error('checks failed: ' + failures);
      process.exitCode = 1;
      return;
    }
    console.log('C3 UI checks passed');
  })
  .catch(function (error) {
    console.error('FAIL - runner: ' + String(error && error.stack ? error.stack : error));
    process.exitCode = 1;
  });
