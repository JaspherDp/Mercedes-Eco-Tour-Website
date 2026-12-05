'use strict';
const fs = require('node:fs');
const vm = require('node:vm');
const assert = require('node:assert/strict');
const source = fs.readFileSync('js/property-content-review.js', 'utf8');
const tick = async () => { for (let i = 0; i < 8; i++) await new Promise(setImmediate); };
let checks = 0;
function check(value, message) { assert.ok(value, message); checks++; }
class Element {
  constructor(tag) { this.tagName = tag; this.children = []; this.dataset = {}; this.events = {}; this.value = ''; this.open = false; this.textContent = ''; }
  append(...children) { for (const child of children) { child.parent = this; this.children.push(child); } }
  replaceChildren(...children) { this.children = []; this.append(...children); }
  replaceWith(next) { const i = this.parent.children.indexOf(this); this.parent.children[i] = next; next.parent = this.parent; }
  addEventListener(name, handler) { this.events[name] = handler; }
  setAttribute() {}
  showModal() { this.open = true; }
  close() { this.open = false; this.events.close?.(); }
  focus() { this.focused = true; }
  click() { return this.events.click?.(); }
}
const flatten = element => [element, ...element.children.flatMap(flatten)];
const text = element => flatten(element).map(item => item.textContent).join('\n');
const find = (element, label) => flatten(element).find(item => item.tagName === 'button' && item.textContent === label);
async function fixture(role, {status = 'pending', search = '', fail = false} = {}) {
  const config = new Element('div'); config.dataset.propertyReviewConfig = JSON.stringify({role, base:'/site/', csrf:'test-token'});
  const dialog = new Element('dialog'), body = new Element('div'), subtitle = new Element('p'), close = new Element('button');
  dialog.querySelector = query => ({'[data-review-body]':body, '[data-review-subtitle]':subtitle, '[data-review-close]':close})[query];
  const history = role === 'hotel_admin' ? new Element('div') : null;
  const calls = [], events = {}, dispatched = [];
  const request = {request_id:5, hotel_resort_id:1, property_name:'Test <Resort>', section_key:'save_description', request_status:status, created_at:'2026-11-19 12:00:00', reviewed_at:'2026-11-19 13:00:00', review_note:status === 'rejected' ? 'Please remove <script>bad</script>.' : '', changes:{description_text:{before:'Original', after:'Proposed <b>text</b>'}}};
  const document = {activeElement:close, createElement:tag => new Element(tag),
    querySelector:query => ({'[data-property-review-config]':config, '.property-review-dialog':dialog, '[data-property-request-history]':history})[query],
    addEventListener:(event, handler) => { events[event] = handler; }, dispatchEvent:event => dispatched.push(event)};
  const location = {search, pathname:role === 'admin' ? '/site/adhotelresorts.php' : '/site/Hocontents.php', hash:'#directory'};
  const replacements = [];
  const browserHistory = {state:{test:true}, replaceState(state, unused, path) {
    replacements.push({state,path});
    const url = new URL(path, 'https://example.test');
    location.search = url.search; location.hash = url.hash;
  }};
  const context = {document, window:{location,history:browserHistory}, URLSearchParams, console, CustomEvent:class {constructor(type, data) {this.type=type;this.detail=data.detail;}},
    fetch:async (url, options) => {
      calls.push({url, options});
      if (options.method === 'POST') {
        if (fail) return {ok:false, json:async () => ({success:false,message:'The field changed. Please resubmit.'})};
        const params = options.body;
        request.request_status = params.get('decision'); request.review_note = params.get('note');
        return {ok:true,json:async () => ({success:true})};
      }
      const pendingOnly = new URL(url, 'https://example.test').searchParams.get('status') === 'pending';
      return {ok:true,json:async () => ({success:true,data:pendingOnly && request.request_status !== 'pending' ? [] : [{...request}],fields:{description_text:'Description'}})};
    }};
  vm.runInNewContext(source, context); await tick();
  return {dialog, body, history, calls, events, dispatched, close, location, replacements};
}
(async () => {
  const admin = await fixture('admin', {search:'?review_request=5'});
  check(admin.dialog.open, 'administrator notification opens modal');
  check(admin.calls[0].url.includes('request_id=5'), 'deep link loads exact request');
  check(admin.location.search === '' && admin.replacements.length === 1, 'review link is consumed without adding browser history');
  const refreshed = await fixture('admin', {search:admin.location.search});
  check(!refreshed.dialog.open && refreshed.calls.length === 0, 'refresh does not reopen review modal');
  const filtered = await fixture('admin', {search:'?status=active&review_request=5&type=resort'});
  check(filtered.location.search === '?status=active&type=resort' && filtered.location.hash === '#directory', 'consuming link preserves directory filters and hash');
  check(text(admin.body).includes('Original') && text(admin.body).includes('Proposed <b>text</b>'), 'modal displays before and requested values as text');
  const reject = find(admin.body, 'Reject update');
  await reject.click(); await tick();
  check(admin.calls.every(call => call.options.method !== 'POST'), 'empty rejection note sends no request');
  const note = flatten(admin.body).find(item => item.tagName === 'textarea');
  check(note.focused, 'missing note focuses note field');
  note.value = 'Please correct the details.'; await reject.click(); await tick();
  const posted = admin.calls.find(call => call.options.method === 'POST');
  check(posted.options.body.get('csrf_token') === 'test-token' && posted.options.body.get('decision') === 'rejected', 'review sends authenticated decision and CSRF token');
  check(text(admin.body).includes('Please correct the details.') && !find(admin.body, 'Approve update'), 'decided request displays note without decision buttons');
  check(admin.dispatched[0]?.type === 'property-review-completed', 'decision refreshes pending action counts');
  const approval = await fixture('admin', {search:'?review_request=5'});
  await find(approval.body, 'Approve update').click(); await tick();
  check(text(approval.body).includes('APPROVED'), 'approval updates modal status');
  const failure = await fixture('admin', {search:'?review_request=5', fail:true});
  await find(failure.body, 'Approve update').click(); await tick();
  check(text(failure.body).includes('The field changed.') && find(failure.body, 'Approve update').disabled === false, 'failed approval stays open and allows retry');
  const owner = await fixture('hotel_admin', {status:'rejected', search:'?content_request=5'});
  check(owner.location.search === '', 'owner decision link is also consumed once');
  check(owner.dialog.open && text(owner.body).includes('Please remove <script>bad</script>.'), 'owner notification opens exact rejection note as text');
  check(!find(owner.body, 'Approve update') && !find(owner.body, 'Reject update'), 'owners have no review controls');
  owner.close.click(); check(!owner.dialog.open, 'review modal closes');
  const ownerPending = await fixture('hotel_admin', {search:'?content_request=5'});
  check(text(ownerPending.body).includes('Awaiting administrator review.'), 'owner pending modal explains publication state');
  const ownerApproved = await fixture('hotel_admin', {status:'approved', search:'?content_request=5'});
  check(text(ownerApproved.body).includes('APPROVED'), 'owner approval notification shows saved decision');
  const pendingList = await fixture('hotel_admin');
  check(!pendingList.dialog.open && pendingList.calls.length === 0, 'owner page does not load requests or show modal until clicked');
  const pendingButton = new Element('button');
  pendingButton.closest = selector => selector === '[data-pending-content-updates]' ? pendingButton : null;
  pendingList.events.click({target:pendingButton,preventDefault(){}}); await tick();
  check(pendingList.dialog.open && pendingList.calls[0].url.includes('status=pending'), 'header button opens pending updates modal');
  check(text(pendingList.body).includes('PENDING') && !find(pendingList.body, 'Approve update'), 'pending updates show owner details without administrator controls');
  const empty = await fixture('hotel_admin', {status:'approved'});
  empty.events.click({target:pendingButton,preventDefault(){}}); await tick();
  check(text(empty.body).includes('You have no pending updates.'), 'pending modal excludes reviewed requests and shows empty state');
  console.log(`PASS: ${checks} review modal DOM assertions; no real requests or browser rendering.`);
})().catch(error => {console.error(error); process.exitCode=1;});
