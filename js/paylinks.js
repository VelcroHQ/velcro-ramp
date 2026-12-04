// Velcro Payment links: a permanent address that pays out to the customer's bank, with a shareable
// page at /pay/{name}. Behind an admin switch (GET /api/payment-links/config); while it's off the
// Payments menu shows "Soon". Classic script sharing globals with the other files in /js
// (refToken, renderVerify, scrub, escapeHtml, openSheetModal); load order is set in index.html.

let payLinksConfig = { enabled: false, assets: [], max_active: 5 };
let payLinks = null;       // the owner's links, once loaded
let payLinkDraft = null;   // the create form's state; null shows the list
let payLinkBanks = null;   // Nigerian banks Switch pays out to, for the form
let payLinkNameTimer = null;

const PAYLINKS_VERIFY = { el: 'paylinks-body', why: 'To keep your payouts safe', onDone: () => loadPayLinks() };
const plBtn = 'w-full h-12 rounded-xl bg-velcro-green hover:bg-velcro-green-dark text-velcro-navy text-sm font-bold transition-colors disabled:opacity-50';
const plInput = 'login-input';

async function loadPayLinksConfig() {
  try {
    const res = await fetch(`${API_BASE}/api/payment-links/config`);
    const payload = await res.json();
    if (payload && payload.data) payLinksConfig = payload.data;
  } catch (e) { /* stays "Soon" */ }
  updatePayLinksEntry();
}

// The Payments menu entry: "Soon" until the admin switches payment links on.
function updatePayLinksEntry() {
  const item = document.getElementById('paylinks-entry');
  if (!item) return;
  const on = !!payLinksConfig.enabled;
  item.classList.toggle('is-disabled', !on);
  item.setAttribute('aria-disabled', on ? 'false' : 'true');
  item.querySelector('.sheet-badge')?.classList.toggle('hidden', on);
  item.querySelector('.sheet-chevron')?.classList.toggle('hidden', !on);
  if (on) {
    item.setAttribute('role', 'button');
    item.tabIndex = 0;
    item.onclick = openPayLinks;
    item.onkeydown = e => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); openPayLinks(); } };
  } else {
    item.removeAttribute('role');
    item.removeAttribute('tabindex');
    item.onclick = null;
    item.onkeydown = null;
  }
}

function openPayLinks() {
  if (!payLinksConfig.enabled) return;
  if (!profileEmail()) { promptLoginOverlay(openPayLinks); return; }
  if (typeof closePaymentModal === 'function') closePaymentModal();
  openSheetModal('paylinks-modal', 'paylinks');
  payLinkDraft = null;
  loadPayLinks();
}

function closePayLinks() { closeSheetModal('paylinks-modal', 'paylinks'); }

// Fetch with the verified-email token; a 401 sends the customer back to the email code.
async function payLinksFetch(path, options = {}) {
  const res = await fetch(`${API_BASE}${path}`, {
    ...options,
    headers: { 'Content-Type': 'application/json', 'X-Ref-Token': refToken(), ...(options.headers || {}) },
  });
  if (res.status === 401) {
    clearRefToken();
    verifyStep = 'send';
    renderVerify(PAYLINKS_VERIFY);
    const err = new Error('Please verify your email again');
    err.handled = true;
    throw err;
  }
  const payload = await res.json().catch(() => ({}));
  if (!res.ok || !payload.success) throw new Error(payload.message || 'Something went wrong. Try again.');
  return payload;
}

async function loadPayLinks() {
  const body = document.getElementById('paylinks-body');
  if (!body) return;
  if (!refToken()) { renderVerify(PAYLINKS_VERIFY); return; }
  body.innerHTML = '<p class="py-10 text-center text-sm text-gray-400">Loading…</p>';
  try {
    const payload = await payLinksFetch(`/api/payment-links?email=${encodeURIComponent(profileEmail())}`);
    payLinks = payload.data || []; // every value is escaped when shown, so names keep their apostrophes
    renderPayLinks();
  } catch (err) {
    if (!err.handled) body.innerHTML = `<p class="py-10 text-center text-sm text-red-500">${escapeHtml(err.message)}</p>`;
  }
}

function payLinkCopy(text, what) {
  if (!navigator.clipboard) { showToast("Couldn't copy. Press and hold to copy it instead.", 'error'); return; }
  navigator.clipboard.writeText(text).then(() => showToast(`${what} copied`, 'success')).catch(() => showToast("Couldn't copy. Press and hold to copy it instead.", 'error'));
}

function renderPayLinks() {
  const body = document.getElementById('paylinks-body');
  if (!body) return;
  if (payLinkDraft) { renderPayLinkDraft(); return; }
  const links = payLinks || [];
  const active = links.filter(l => l.status !== 'RETIRED').length;
  const coins = (payLinksConfig.assets || []).map(a => `${a.symbol} on ${a.network}`).join(' or ');
  const statusChip = s => s === 'ACTIVE'
    ? '<span class="shrink-0 text-[11px] font-bold px-2 py-0.5 rounded-full bg-velcro-green/20 text-velcro-navy dark:text-velcro-green">Active</span>'
    : s === 'SETTING_UP'
      ? '<span class="shrink-0 text-[11px] font-bold px-2 py-0.5 rounded-full bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-300">Setting up</span>'
      : '<span class="shrink-0 text-[11px] font-bold px-2 py-0.5 rounded-full bg-gray-100 text-gray-500 dark:bg-slate-800 dark:text-gray-400">Retired</span>';
  const card = l => `
    <div class="rounded-2xl border border-gray-200/80 dark:border-slate-800 p-4 ${l.status === 'RETIRED' ? 'opacity-60' : ''}">
      <div class="flex items-start justify-between gap-3">
        <div class="min-w-0">
          <p class="text-sm font-bold text-gray-900 dark:text-white truncate">${escapeHtml(l.display_name)}</p>
          <p class="text-xs text-gray-500 dark:text-gray-400">${escapeHtml(l.symbol)} on ${escapeHtml(l.network)}</p>
        </div>
        ${statusChip(l.status)}
      </div>
      ${l.status === 'RETIRED' ? '' : `
      <button type="button" onclick="payLinkCopy('${escapeHtml(l.url)}', 'Link')" class="mt-3 w-full flex items-center justify-between gap-2 rounded-xl bg-gray-50 dark:bg-slate-800 px-3 py-2.5 text-left">
        <span class="text-xs font-semibold text-velcro-navy dark:text-velcro-green truncate">${escapeHtml(l.url.replace('https://', ''))}</span>
        <span class="shrink-0 text-xs font-bold text-gray-500">Copy link</span>
      </button>
      ${l.address ? `
      <button type="button" onclick="payLinkCopy('${escapeHtml(l.address)}', 'Address')" class="mt-2 w-full flex items-center justify-between gap-2 rounded-xl bg-gray-50 dark:bg-slate-800 px-3 py-2.5 text-left">
        <span class="text-xs font-mono text-gray-700 dark:text-gray-200 truncate">${escapeHtml(l.address)}</span>
        <span class="shrink-0 text-xs font-bold text-gray-500">Copy address</span>
      </button>` : `
      <p class="mt-2 text-xs text-amber-700 dark:text-amber-300">We're setting up your ${escapeHtml(l.symbol)} address. It usually takes a few minutes, and your link starts working as soon as it's ready.</p>`}`}
      <p class="mt-3 text-xs text-gray-500 dark:text-gray-400">Pays ${escapeHtml(l.bank_name)} ••••${escapeHtml(l.account_last4)} · ${escapeHtml(l.account_name)}</p>
      ${payLinkPaymentsHtml(l.payments)}
      ${l.status === 'RETIRED' ? '' : `<button type="button" onclick="retirePayLink('${escapeHtml(l.slug)}', this)" class="mt-2 text-xs font-semibold text-gray-400 hover:text-red-500">Retire this link</button>`}
    </div>`;
  body.innerHTML = `
    <p class="text-sm text-gray-500 dark:text-gray-400 leading-relaxed">A permanent address that pays out to your bank. Share your link, and when someone sends you ${escapeHtml(coins || 'crypto')}, we convert it and pay your account.</p>
    <div class="mt-4 space-y-3">${links.length ? links.map(card).join('') : '<p class="py-6 text-center text-sm text-gray-400">No payment links yet.</p>'}</div>
    ${active < (payLinksConfig.max_active || 5)
      ? `<button type="button" onclick="startPayLinkDraft()" class="mt-4 ${plBtn}">Create a payment link</button>`
      : `<p class="mt-4 text-center text-xs text-gray-400">You have ${active} active links. Retire one to create another.</p>`}
    <p class="mt-3 text-center text-[11px] text-gray-400">One link per bank account. To change the bank, retire the link and create a new one.</p>`;
}

function payLinkMoney(amount, currency) {
  const n = Number(amount || 0).toLocaleString('en-NG', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  return (currency || 'NGN') === 'NGN' ? `₦${n}` : `${n} ${currency}`;
}

// What the link has received: the total paid to the bank, then the latest payments.
function payLinkPaymentsHtml(p) {
  if (!p || !(p.recent || []).length) return '';
  const label = { paid: ['Paid', 'text-velcro-navy dark:text-velcro-green'], on_the_way: ['On the way', 'text-amber-700 dark:text-amber-300'], failed: ["Didn't go through", 'text-red-500'] };
  const when = s => {
    const d = new Date(String(s || '').replace(' ', 'T'));
    return isNaN(d) ? '' : d.toLocaleDateString('en-GB', { day: 'numeric', month: 'short' });
  };
  const rows = p.recent.map(r => {
    const [text, cls] = label[r.status] || label.on_the_way;
    return `
      <li class="flex items-center justify-between gap-3 py-1.5">
        <span class="min-w-0 truncate text-xs text-gray-700 dark:text-gray-200">${escapeHtml(r.amount)}${r.fiat_amount !== null ? ` · ${escapeHtml(payLinkMoney(r.fiat_amount, r.fiat_currency))}` : ''}</span>
        <span class="shrink-0 text-[11px] font-semibold ${cls}">${text}<span class="font-normal text-gray-400"> · ${escapeHtml(when(r.created_at))}</span></span>
      </li>`;
  }).join('');
  const failed = p.recent.some(r => r.status === 'failed');
  return `
    <div class="mt-3 rounded-xl bg-gray-50 dark:bg-slate-800/60 px-3 py-2">
      <p class="text-xs font-semibold text-gray-500 dark:text-gray-400">${p.paid_count ? `${escapeHtml(payLinkMoney(p.paid_total, p.currency))} paid to your bank from ${p.paid_count} payment${p.paid_count === 1 ? '' : 's'}` : 'Payments'}</p>
      <ul class="mt-1 divide-y divide-gray-200/70 dark:divide-slate-700/70">${rows}</ul>
      ${failed ? '<p class="mt-1 text-[11px] text-gray-500 dark:text-gray-400">Our team is looking into the payment that didn\'t go through. Questions? <a href="/contact" class="underline">Contact us</a>.</p>' : ''}
    </div>`;
}

async function startPayLinkDraft() {
  const first = (payLinksConfig.assets || [])[0];
  payLinkDraft = { slug: '', name: '', asset: first ? first.code : '', bank: '', account: '', accountName: '' };
  renderPayLinkDraft();
  if (!payLinkBanks) {
    try {
      const res = await fetch(`${API_BASE}/api/institutions?country=NG&currency=NGN&channel=BANK`);
      const payload = await res.json();
      payLinkBanks = (payload.data || []).filter(b => b && b.code && b.name).sort((a, b) => a.name.localeCompare(b.name));
    } catch (e) {
      payLinkBanks = [];
    }
    if (payLinkDraft) renderPayLinkDraft();
  }
}

function renderPayLinkDraft() {
  const body = document.getElementById('paylinks-body');
  const d = payLinkDraft;
  if (!body || !d) return;
  const banks = payLinkBanks || [];
  body.innerHTML = `
    <button type="button" onclick="payLinkDraft = null; renderPayLinks();" class="text-sm font-semibold text-gray-500 hover:text-velcro-navy dark:hover:text-white">‹ Back</button>
    <label for="pl-slug" class="mt-4 block text-sm font-medium text-gray-500 mb-2">Link name</label>
    <div class="flex items-center rounded-xl border border-gray-200 dark:border-slate-700 bg-white dark:bg-slate-900 px-3">
      <span class="text-sm text-gray-400 whitespace-nowrap">ramp.usevelcro.com/pay/</span>
      <input id="pl-slug" maxlength="30" autocomplete="off" autocapitalize="off" spellcheck="false" value="${escapeHtml(d.slug)}" placeholder="yourname"
        class="flex-1 min-w-0 py-3 text-base sm:text-sm bg-transparent outline-none text-gray-900 dark:text-white"
        oninput="this.value = this.value.toLowerCase().replace(/[^a-z0-9-]/g, ''); payLinkDraft.slug = this.value;">
    </div>
    <label for="pl-name" class="mt-4 block text-sm font-medium text-gray-500 mb-2">Name people see when they pay you</label>
    <input id="pl-name" maxlength="60" class="${plInput}" value="${escapeHtml(d.name)}" placeholder="e.g. Ada's Store" oninput="payLinkDraft.name = this.value">
    <p class="mt-4 text-sm font-medium text-gray-500 mb-2">Coin you'll receive</p>
    <div class="grid grid-cols-2 gap-2">${(payLinksConfig.assets || []).map(a => `
      <button type="button" onclick="payLinkDraft.asset = '${escapeHtml(a.code)}'; renderPayLinkDraft();"
        class="h-11 rounded-xl border text-sm font-semibold ${d.asset === a.code ? 'border-velcro-green bg-velcro-green/15 text-velcro-navy dark:text-white' : 'border-gray-200 dark:border-slate-700 text-gray-600 dark:text-gray-300'}">${escapeHtml(a.symbol)} on ${escapeHtml(a.network)}</button>`).join('')}
    </div>
    <label for="pl-bank" class="mt-4 block text-sm font-medium text-gray-500 mb-2">Bank to pay</label>
    <select id="pl-bank" class="${plInput}" onchange="payLinkDraft.bank = this.value; payLinkDraft.accountName = ''; checkPayLinkAccount();">
      <option value="">${payLinkBanks ? 'Choose your bank' : 'Loading banks…'}</option>
      ${banks.map(b => `<option value="${escapeHtml(b.code)}"${b.code === d.bank ? ' selected' : ''}>${escapeHtml(b.name)}</option>`).join('')}
    </select>
    <label for="pl-acct" class="mt-4 block text-sm font-medium text-gray-500 mb-2">Account number</label>
    <input id="pl-acct" inputmode="numeric" maxlength="10" autocomplete="off" class="${plInput}" value="${escapeHtml(d.account)}" placeholder="10 digits"
      oninput="this.value = this.value.replace(/\\D/g, ''); payLinkDraft.account = this.value; payLinkDraft.accountName = ''; checkPayLinkAccount();">
    <p id="pl-acct-name" class="mt-2 text-xs ${d.accountName ? 'text-velcro-navy dark:text-velcro-green font-semibold' : 'text-gray-400'}">${d.accountName ? escapeHtml(d.accountName) : 'We check the name on the account before saving.'}</p>
    <button type="button" id="pl-create" onclick="createPayLink(this)" class="mt-5 ${plBtn}">Create link</button>
    <p class="mt-3 text-center text-[11px] text-gray-400">Every payment to this link is paid only to the account above.</p>`;
}

// Shows the account holder's name once a bank and 10 digits are in, like the sell form.
function checkPayLinkAccount() {
  clearTimeout(payLinkNameTimer);
  const d = payLinkDraft;
  const out = document.getElementById('pl-acct-name');
  if (!d || !out) return;
  if (!d.bank || d.account.length !== 10) {
    out.className = 'mt-2 text-xs text-gray-400';
    out.textContent = 'We check the name on the account before saving.';
    return;
  }
  out.className = 'mt-2 text-xs text-gray-400';
  out.textContent = 'Checking the account…';
  payLinkNameTimer = setTimeout(async () => {
    try {
      const res = await fetch(`${API_BASE}/api/resolve`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ country: 'NG', currency: 'NGN', channel: 'BANK', beneficiary: { account_number: d.account, bank_code: d.bank } }),
      });
      const payload = await res.json().catch(() => ({}));
      const name = payload && payload.data && (payload.data.account_name || payload.data.accountName);
      if (payLinkDraft !== d) return;
      d.accountName = name || '';
      out.className = name ? 'mt-2 text-xs text-velcro-navy dark:text-velcro-green font-semibold' : 'mt-2 text-xs text-red-500';
      out.textContent = name || "We couldn't find this account. Check the bank and number.";
    } catch (e) {
      out.className = 'mt-2 text-xs text-red-500';
      out.textContent = "We couldn't check this account right now. Try again.";
    }
  }, 500);
}

async function createPayLink(btn) {
  const d = payLinkDraft;
  if (!d) return;
  if (!/^[a-z0-9](?:[a-z0-9-]{1,28}[a-z0-9])$/.test(d.slug) || d.slug.includes('--')) { showToast('Link names use 3 to 30 lowercase letters, numbers or single hyphens.', 'warning'); return; }
  if (d.name.trim().length < 2) { showToast('Enter the name people will see.', 'warning'); return; }
  if (!d.bank || d.account.length !== 10) { showToast('Choose your bank and enter your 10-digit account number.', 'warning'); return; }
  if (!d.accountName) { showToast('Wait for the account name check to finish.', 'warning'); return; }
  const bank = (payLinkBanks || []).find(b => b.code === d.bank);
  btn.disabled = true;
  btn.textContent = 'Creating…';
  try {
    const created = await payLinksFetch('/api/payment-links', {
      method: 'POST',
      body: JSON.stringify({ email: profileEmail(), slug: d.slug, display_name: d.name.trim(), asset: d.asset, bank_code: d.bank, bank_name: bank ? bank.name : '', account_number: d.account }),
    });
    payLinkDraft = null;
    const ready = created.data && created.data.status === 'ACTIVE';
    showToast(ready ? 'Payment link created' : "Payment link created. We're finishing its address.", 'success');
    loadPayLinks();
  } catch (err) {
    if (!err.handled) showToast(err.message, 'error');
    btn.disabled = false;
    btn.textContent = 'Create link';
  }
}

async function retirePayLink(slug, btn) {
  if (!window.confirm(`Retire ${slug}? Its page stops working. Anything still sent to its address is paid to your bank.`)) return;
  btn.disabled = true;
  try {
    await payLinksFetch(`/api/payment-links/${encodeURIComponent(slug)}/retire`, { method: 'POST', body: JSON.stringify({ email: profileEmail() }) });
    showToast('Link retired', 'success');
    loadPayLinks();
  } catch (err) {
    if (!err.handled) showToast(err.message, 'error');
    btn.disabled = false;
  }
}

loadPayLinksConfig();
