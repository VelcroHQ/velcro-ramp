// Velcro Payment links: a permanent address that pays out to the customer's bank, with a shareable
// page at /pay/{name}. Behind an admin switch (GET /api/payment-links/config); while it's off the
// Payments menu shows "Soon". Classic script sharing globals with the other files in /js
// (refToken, renderVerify, escapeHtml, openSheetModal, and the pickers in pickers.js); load order is set in index.html.

let payLinksConfig = { enabled: false, assets: [], max_active: 5 };
let payLinks = null;       // the owner's links, once loaded
let payLinkDraft = null;   // the create form's state; null shows the list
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
      <div class="flex items-center gap-3">
        ${coinLogoHtml(l.symbol, 'solana', 10)}
        <div class="min-w-0 flex-1">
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
      <div class="mt-3 pt-3 border-t border-gray-100 dark:border-slate-800 flex items-center gap-2.5 min-w-0">
        ${bankLogoHtml({ code: l.bank_code, name: l.bank_name }, 'w-6 h-6')}
        <p class="min-w-0 truncate text-xs text-gray-500 dark:text-gray-400">Pays <span class="font-semibold text-gray-700 dark:text-gray-200">${escapeHtml(l.bank_name)} ••••${escapeHtml(l.account_last4)}</span> · ${escapeHtml(l.account_name)}</p>
      </div>
      ${payLinkPaymentsHtml(l.payments)}
      ${l.address ? `<div id="pl-confirm-${escapeHtml(l.slug)}"><button type="button" onclick="askPayLinkConfirm('${escapeHtml(l.slug)}')" class="mt-3 block text-xs font-semibold text-gray-400 hover:text-velcro-navy dark:hover:text-velcro-green">Sent something that isn't showing here?</button></div>` : ''}
      ${l.status === 'RETIRED' ? '' : `<div id="pl-retire-${escapeHtml(l.slug)}"><button type="button" onclick="askRetirePayLink('${escapeHtml(l.slug)}')" class="mt-2 text-xs font-semibold text-gray-400 hover:text-red-500">Retire this link</button></div>`}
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

function startPayLinkDraft() {
  const first = (payLinksConfig.assets || [])[0];
  payLinkDraft = { slug: '', name: '', asset: first ? first.code : '', bank: null, account: '', accountName: '', review: false };
  initBankPicker('pl', bank => {
    if (!payLinkDraft) return;
    payLinkDraft.bank = bank;
    payLinkDraft.accountName = '';
    renderPayLinkDraft();
    checkPayLinkAccount();
    document.getElementById('pl-acct')?.focus();
  });
  renderPayLinkDraft();
  loadPickerBanks(); // so the list opens instantly
}

function payLinkStep(n, title, done) {
  return `
    <div class="flex items-center gap-2 mb-2">
      <span class="w-5 h-5 rounded-full text-[11px] font-bold flex items-center justify-center ${done ? 'bg-velcro-green text-velcro-navy' : 'bg-gray-100 dark:bg-slate-800 text-gray-500'}">${done ? '✓' : n}</span>
      <p class="text-sm font-semibold text-gray-700 dark:text-gray-200">${title}</p>
    </div>`;
}

const PAYLINK_SLUG_RE = /^[a-z0-9](?:[a-z0-9-]{1,28}[a-z0-9])$/;
function payLinkReady(d) {
  return PAYLINK_SLUG_RE.test(d.slug) && !d.slug.includes('--') && d.name.trim().length >= 2 && d.asset && d.bank && d.accountName;
}
function syncPayLinkReview() {
  const btn = document.getElementById('pl-review');
  if (btn && payLinkDraft) btn.disabled = !payLinkReady(payLinkDraft);
}

function renderPayLinkDraft() {
  const body = document.getElementById('paylinks-body');
  const d = payLinkDraft;
  if (!body || !d) return;
  if (d.review) { renderPayLinkReview(); return; }
  const tile = on => `rounded-xl border text-left transition-colors ${on ? 'border-velcro-green bg-velcro-green/10 ring-1 ring-velcro-green' : 'border-gray-200 dark:border-slate-700 hover:border-gray-300 dark:hover:border-slate-600'}`;
  body.innerHTML = `
    <button type="button" onclick="payLinkDraft = null; renderPayLinks();" class="text-sm font-semibold text-gray-500 hover:text-velcro-navy dark:hover:text-white">‹ Back</button>

    <div class="mt-4">${payLinkStep(1, 'Your link', PAYLINK_SLUG_RE.test(d.slug) && d.name.trim().length >= 2)}
      <div class="flex items-center rounded-xl border border-gray-200 dark:border-slate-700 bg-white dark:bg-slate-900 px-3 focus-within:border-velcro-green">
        <span class="text-sm text-gray-400 whitespace-nowrap">ramp.usevelcro.com/pay/</span>
        <input id="pl-slug" maxlength="30" autocomplete="off" autocapitalize="off" spellcheck="false" value="${escapeHtml(d.slug)}" placeholder="yourname" aria-label="Link name"
          class="flex-1 min-w-0 py-3 text-base sm:text-sm bg-transparent outline-none text-gray-900 dark:text-white"
          oninput="this.value = this.value.toLowerCase().replace(/[^a-z0-9-]/g, ''); payLinkDraft.slug = this.value; syncPayLinkReview();">
      </div>
      <input id="pl-name" maxlength="60" class="${plInput} mt-2" value="${escapeHtml(d.name)}" placeholder="Name people see, e.g. Ada's Store" aria-label="Name people see when they pay you" oninput="payLinkDraft.name = this.value; syncPayLinkReview();">
    </div>

    <div class="mt-5">${payLinkStep(2, 'Coin you receive', !!d.asset)}
      <div class="grid grid-cols-2 gap-2">${(payLinksConfig.assets || []).map(a => `
        <button type="button" onclick="payLinkDraft.asset = '${escapeHtml(a.code)}'; renderPayLinkDraft();" class="${tile(d.asset === a.code)} flex items-center gap-3 px-3 py-2.5">
          ${coinLogoHtml(a.symbol, chainOf(a.code), 8)}
          <span class="min-w-0"><span class="block text-sm font-bold text-gray-900 dark:text-white">${escapeHtml(a.symbol)}</span><span class="block text-[11px] text-gray-500 dark:text-gray-400 truncate">on ${escapeHtml(a.network)}</span></span>
        </button>`).join('')}
      </div>
    </div>

    <div class="mt-5">${payLinkStep(3, 'Bank account it pays', !!d.accountName)}
      ${bankPickerHtml('pl', d.bank)}
      <input id="pl-acct" inputmode="numeric" maxlength="10" autocomplete="off" class="${plInput} mt-2" value="${escapeHtml(d.account)}" placeholder="10-digit account number"
        oninput="this.value = this.value.replace(/\\D/g, ''); payLinkDraft.account = this.value; payLinkDraft.accountName = ''; checkPayLinkAccount();">
      <p id="pl-acct-name" class="mt-2 text-xs ${d.accountName ? 'text-velcro-navy dark:text-velcro-green font-semibold' : 'text-gray-400'}">${d.accountName ? `✓ ${escapeHtml(d.accountName)}` : 'We check the name on the account for you.'}</p>
    </div>

    <button type="button" id="pl-review" onclick="reviewPayLink()" class="mt-5 ${plBtn}" ${payLinkReady(d) ? '' : 'disabled'}>Review</button>
    <p class="mt-2 text-center text-[11px] text-gray-400">Every payment to this link is paid only to the account above.</p>`;
}

// Shows the account holder's name once a bank and 10 digits are in, like the sell form.
function checkPayLinkAccount() {
  clearTimeout(payLinkNameTimer);
  const d = payLinkDraft;
  const out = document.getElementById('pl-acct-name');
  if (!d || !out) return;
  syncPayLinkReview();
  if (!d.bank || d.account.length !== 10) {
    out.className = 'mt-2 text-xs text-gray-400';
    out.textContent = d.bank ? 'We check the name on the account for you.' : 'Choose your bank first.';
    return;
  }
  out.className = 'mt-2 text-xs text-gray-400';
  out.textContent = 'Checking the account…';
  payLinkNameTimer = setTimeout(async () => {
    try {
      const res = await fetch(`${API_BASE}/api/resolve`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ country: 'NG', currency: 'NGN', channel: 'BANK', beneficiary: { account_number: d.account, bank_code: d.bank.code } }),
      });
      const payload = await res.json().catch(() => ({}));
      const name = payload && payload.data && (payload.data.account_name || payload.data.accountName);
      if (payLinkDraft !== d) return;
      d.accountName = name || '';
      if (name) { renderPayLinkDraft(); return; }
      out.className = 'mt-2 text-xs text-red-500';
      out.textContent = "We couldn't find this account. Check the bank and number.";
    } catch (e) {
      out.className = 'mt-2 text-xs text-red-500';
      out.textContent = "We couldn't check this account right now. Try again.";
    }
  }, 500);
}

function reviewPayLink() {
  const d = payLinkDraft;
  if (!d) return;
  if (!PAYLINK_SLUG_RE.test(d.slug) || d.slug.includes('--')) { showToast('Link names use 3 to 30 lowercase letters, numbers or single hyphens.', 'warning'); return; }
  if (!payLinkReady(d)) return;
  d.review = true;
  renderPayLinkDraft();
}

// The last step: the link, the coin, and the account it pays.
function renderPayLinkReview() {
  const body = document.getElementById('paylinks-body');
  const d = payLinkDraft;
  const asset = (payLinksConfig.assets || []).find(a => a.code === d.asset) || { symbol: '', network: '' };
  body.innerHTML = `
    <button type="button" onclick="payLinkDraft.review = false; renderPayLinkDraft();" class="text-sm font-semibold text-gray-500 hover:text-velcro-navy dark:hover:text-white">‹ Change something</button>
    <h4 class="mt-4 text-base font-bold text-gray-900 dark:text-white">Check your link</h4>

    <div class="mt-3 rounded-2xl border border-gray-200/80 dark:border-slate-800 overflow-hidden">
      <div class="p-4 bg-gray-50 dark:bg-slate-800/60">
        <p class="text-xs text-gray-500 dark:text-gray-400">People pay you at</p>
        <p class="mt-0.5 text-sm font-bold text-velcro-navy dark:text-velcro-green break-all">ramp.usevelcro.com/pay/${escapeHtml(d.slug)}</p>
        <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">Shown as <span class="font-semibold text-gray-700 dark:text-gray-200">${escapeHtml(d.name.trim())}</span></p>
      </div>
      <div class="flex items-center gap-3 p-4">
        ${coinLogoHtml(asset.symbol, chainOf(d.asset), 10)}
        <div class="min-w-0">
          <p class="text-xs text-gray-500 dark:text-gray-400">They send</p>
          <p class="text-sm font-bold text-gray-900 dark:text-white">${escapeHtml(asset.symbol)} on ${escapeHtml(asset.network)}</p>
        </div>
      </div>
      <div class="flex items-center gap-2 px-4 -my-1">
        <span class="w-10 flex justify-center text-velcro-green"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M12 5v14"/><path d="m19 12-7 7-7-7"/></svg></span>
        <span class="text-[11px] text-gray-400">converted and paid out automatically</span>
      </div>
      <div class="flex items-center gap-3 p-4">
        ${bankLogoHtml(d.bank, 'w-10 h-10')}
        <div class="min-w-0">
          <p class="text-xs text-gray-500 dark:text-gray-400">You receive naira in</p>
          <p class="text-sm font-bold text-gray-900 dark:text-white truncate">${escapeHtml(d.bank.name)} ••••${escapeHtml(d.account.slice(-4))}</p>
          <p class="text-xs text-gray-500 dark:text-gray-400 truncate">${escapeHtml(d.accountName)}</p>
        </div>
      </div>
    </div>

    <p class="mt-3 text-xs text-gray-500 dark:text-gray-400">One link per bank account. To change the bank later, retire this link and create a new one.</p>
    <button type="button" onclick="createPayLink(this)" class="mt-4 ${plBtn}">Create link</button>`;
}

async function createPayLink(btn) {
  const d = payLinkDraft;
  if (!d || !payLinkReady(d)) return;
  btn.disabled = true;
  btn.textContent = 'Creating…';
  try {
    const created = await payLinksFetch('/api/payment-links', {
      method: 'POST',
      body: JSON.stringify({ email: profileEmail(), slug: d.slug, display_name: d.name.trim(), asset: d.asset, bank_code: d.bank.code, bank_name: d.bank.name, account_number: d.account }),
    });
    payLinkDraft = null;
    const ready = created.data && created.data.status === 'ACTIVE';
    showToast(ready ? 'Payment link created' : "Payment link created. We're finishing its address.", 'success');
    loadPayLinks();
  } catch (err) {
    if (!err.handled) showToast(err.message, 'error');
    btn.disabled = false;
    btn.textContent = 'Create link';
    // A taken name or a bank account already linked: back to the form to change it.
    if (/name|bank account/i.test(err.message || '')) { d.review = false; renderPayLinkDraft(); }
  }
}

function askPayLinkConfirm(slug) {
  const box = document.getElementById(`pl-confirm-${slug}`);
  if (!box) return;
  box.innerHTML = confirmBoxHtml(`pl-hash-${slug}`, `confirmPayLinkDeposit('${slug}', this)`, 'renderPayLinks()');
  document.getElementById(`pl-hash-${slug}`)?.focus();
}

async function confirmPayLinkDeposit(slug, btn) {
  const hash = (document.getElementById(`pl-hash-${slug}`)?.value || '').trim();
  if (!hash) { showToast('Paste the transaction hash or link first.', 'warning'); return; }
  btn.disabled = true;
  btn.textContent = 'Checking…';
  try {
    const payload = await payLinksFetch(`/api/payment-links/${encodeURIComponent(slug)}/confirm`, { method: 'POST', body: JSON.stringify({ email: profileEmail(), hash }) });
    showToast((payload.data && payload.data.message) || 'Got it', 'success');
    loadPayLinks();
  } catch (err) {
    if (!err.handled) showToast(err.message, 'error');
    btn.disabled = false;
    btn.textContent = 'Find my payment';
  }
}

// Retiring asks inside the card instead of a browser pop-up.
function askRetirePayLink(slug) {
  const box = document.getElementById(`pl-retire-${slug}`);
  if (!box) return;
  box.innerHTML = `
    <div class="mt-3 rounded-xl border border-red-200 dark:border-red-900/50 bg-red-50 dark:bg-red-900/10 p-3">
      <p class="text-xs text-red-700 dark:text-red-300">Retire this link? Its page stops working. Anything still sent to its address is paid to your bank.</p>
      <div class="mt-2 flex gap-2">
        <button type="button" onclick="retirePayLink('${escapeHtml(slug)}', this)" class="h-9 px-4 rounded-lg bg-red-600 hover:bg-red-700 text-white text-xs font-bold disabled:opacity-50">Retire</button>
        <button type="button" onclick="renderPayLinks()" class="h-9 px-4 rounded-lg border border-gray-200 dark:border-slate-700 text-xs font-semibold text-gray-600 dark:text-gray-300">Keep it</button>
      </div>
    </div>`;
}

async function retirePayLink(slug, btn) {
  btn.disabled = true;
  btn.textContent = 'Retiring…';
  try {
    await payLinksFetch(`/api/payment-links/${encodeURIComponent(slug)}/retire`, { method: 'POST', body: JSON.stringify({ email: profileEmail() }) });
    showToast('Link retired', 'success');
    loadPayLinks();
  } catch (err) {
    if (!err.handled) showToast(err.message, 'error');
    btn.disabled = false;
    btn.textContent = 'Retire';
  }
}

loadPayLinksConfig();
