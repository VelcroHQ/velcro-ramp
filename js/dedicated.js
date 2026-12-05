// Velcro dedicated addresses: a permanent USDT or USDC address on the network the customer picks, tied
// for good to one of their bank accounts. Whatever arrives is converted and paid into that account.
// Behind an admin switch (GET /api/dedicated-addresses/config); while it's off the Payments menu shows
// "Soon". Classic script sharing globals with the other files in /js (refToken, renderVerify, escapeHtml,
// openSheetModal, showToast, and the coin, network and bank pickers in pickers.js).

let dedConfig = { enabled: false, assets: [] };
let dedList = null;      // the owner's addresses, once loaded
let dedDraft = null;     // the create form's state; null shows the list
let dedNameTimer = null;
const dedQrOpen = new Set();

const DED_VERIFY = { el: 'dedicated-body', why: 'To keep your payouts safe', onDone: () => loadDedicated() };
const dedBtn = 'w-full h-12 rounded-xl bg-velcro-green hover:bg-velcro-green-dark text-velcro-navy text-sm font-bold transition-colors disabled:opacity-50';
const DED_COIN_NAMES = { USDT: 'Tether USD', USDC: 'USD Coin' };

async function loadDedicatedConfig() {
  try {
    const res = await fetch(`${API_BASE}/api/dedicated-addresses/config`);
    const payload = await res.json();
    if (payload && payload.data) dedConfig = payload.data;
  } catch (e) { /* stays "Soon" */ }
  updateDedicatedEntry();
}

// The Payments menu entry: "Soon" until the admin switches dedicated addresses on.
function updateDedicatedEntry() {
  const item = document.getElementById('dedicated-entry');
  if (!item) return;
  const on = !!dedConfig.enabled;
  item.classList.toggle('is-disabled', !on);
  item.setAttribute('aria-disabled', on ? 'false' : 'true');
  item.querySelector('.sheet-badge')?.classList.toggle('hidden', on);
  item.querySelector('.sheet-chevron')?.classList.toggle('hidden', !on);
  if (on) {
    item.setAttribute('role', 'button');
    item.tabIndex = 0;
    item.onclick = openDedicated;
    item.onkeydown = e => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); openDedicated(); } };
  } else {
    item.removeAttribute('role');
    item.removeAttribute('tabindex');
    item.onclick = null;
    item.onkeydown = null;
  }
}

function openDedicated() {
  if (!dedConfig.enabled) return;
  if (!profileEmail()) { promptLoginOverlay(openDedicated); return; }
  if (typeof closePaymentModal === 'function') closePaymentModal();
  openSheetModal('dedicated-modal', 'dedicated');
  dedDraft = null;
  loadDedicated();
}

function closeDedicated() { closeSheetModal('dedicated-modal', 'dedicated'); }

// Fetch with the verified-email token; a 401 sends the customer back to the email code.
async function dedFetch(path, options = {}) {
  const res = await fetch(`${API_BASE}${path}`, {
    ...options,
    headers: { 'Content-Type': 'application/json', 'X-Ref-Token': refToken(), ...(options.headers || {}) },
  });
  if (res.status === 401) {
    clearRefToken();
    verifyStep = 'send';
    renderVerify(DED_VERIFY);
    const err = new Error('Please verify your email again');
    err.handled = true;
    throw err;
  }
  const payload = await res.json().catch(() => ({}));
  if (!res.ok || !payload.success) throw new Error(payload.message || 'Something went wrong. Try again.');
  return payload;
}

async function loadDedicated() {
  const body = document.getElementById('dedicated-body');
  if (!body) return;
  if (!refToken()) { renderVerify(DED_VERIFY); return; }
  body.innerHTML = '<p class="py-10 text-center text-sm text-gray-400">Loading…</p>';
  try {
    const payload = await dedFetch(`/api/dedicated-addresses?email=${encodeURIComponent(profileEmail())}`);
    dedList = payload.data || []; // every value is escaped when shown
    renderDedicated();
  } catch (err) {
    if (!err.handled) body.innerHTML = `<p class="py-10 text-center text-sm text-red-500">${escapeHtml(err.message)}</p>`;
  }
}

function dedCopy(text, what) {
  if (!navigator.clipboard) { showToast("Couldn't copy. Press and hold to copy it instead.", 'error'); return; }
  navigator.clipboard.writeText(text).then(() => showToast(`${what} copied`, 'success')).catch(() => showToast("Couldn't copy. Press and hold to copy it instead.", 'error'));
}

function dedMoney(amount, currency) {
  const n = Number(amount || 0).toLocaleString('en-NG', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  return (currency || 'NGN') === 'NGN' ? `₦${n}` : `${n} ${currency}`;
}

function toggleDedicatedQr(id) {
  const a = (dedList || []).find(x => x.id === id);
  const box = document.getElementById(`ded-qr-${id}`);
  if (!a || !box) return;
  if (dedQrOpen.has(id)) {
    dedQrOpen.delete(id);
    box.innerHTML = '';
    box.classList.add('hidden');
    return;
  }
  dedQrOpen.add(id);
  box.classList.remove('hidden');
  box.innerHTML = '';
  try {
    new QRCode(box, { text: a.address, width: 168, height: 168, colorDark: '#0d0d59', colorLight: '#ffffff' });
  } catch (e) {
    box.innerHTML = '<p class="text-xs text-gray-400">QR code unavailable. Copy the address instead.</p>';
  }
}

// What an address has received: the total paid to the bank, then the latest payments.
function dedPaymentsHtml(p) {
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
        <span class="min-w-0 truncate text-xs text-gray-700 dark:text-gray-200">${escapeHtml(r.amount)}${r.fiat_amount !== null ? ` · ${escapeHtml(dedMoney(r.fiat_amount, r.fiat_currency))}` : ''}</span>
        <span class="shrink-0 text-[11px] font-semibold ${cls}">${text}<span class="font-normal text-gray-400"> · ${escapeHtml(when(r.created_at))}</span></span>
      </li>`;
  }).join('');
  const failed = p.recent.some(r => r.status === 'failed');
  return `
    <div class="mt-3 rounded-xl bg-gray-50 dark:bg-slate-800/60 px-3 py-2">
      <p class="text-xs font-semibold text-gray-500 dark:text-gray-400">${p.paid_count ? `${escapeHtml(dedMoney(p.paid_total, p.currency))} paid to your bank from ${p.paid_count} payment${p.paid_count === 1 ? '' : 's'}` : 'Payments'}</p>
      <ul class="mt-1 divide-y divide-gray-200/70 dark:divide-slate-700/70">${rows}</ul>
      ${failed ? '<p class="mt-1 text-[11px] text-gray-500 dark:text-gray-400">Our team is looking into the payment that didn\'t go through. Questions? <a href="/contact" class="underline">Contact us</a>.</p>' : ''}
    </div>`;
}

function dedPaysToHtml(bank, last4, name) {
  return `
    <div class="flex items-center gap-2.5 min-w-0">
      ${bankLogoHtml(bank, 'w-6 h-6')}
      <p class="min-w-0 truncate text-xs text-gray-500 dark:text-gray-400">Pays <span class="font-semibold text-gray-700 dark:text-gray-200">${escapeHtml(bank.name)} ••••${escapeHtml(last4)}</span> · ${escapeHtml(name)}</p>
    </div>`;
}

function renderDedicated() {
  const body = document.getElementById('dedicated-body');
  if (!body) return;
  if (dedDraft) { renderDedicatedDraft(); return; }
  const list = dedList || [];
  const card = a => {
    const chain = chainOf(a.asset);
    return `
    <div class="rounded-2xl border border-gray-200/80 dark:border-slate-800 p-4">
      <div class="flex items-center gap-3">
        ${coinLogoHtml(a.symbol, chain, 10)}
        <div class="min-w-0 flex-1">
          <p class="text-sm font-bold text-gray-900 dark:text-white truncate">${escapeHtml(a.label || `${a.symbol} on ${a.network}`)}</p>
          <p class="text-xs text-gray-500 dark:text-gray-400">${escapeHtml(a.symbol)} · ${escapeHtml(a.network)}</p>
        </div>
      </div>
      <div class="mt-3 flex items-stretch gap-2">
        <button type="button" onclick="dedCopy('${escapeHtml(a.address)}', 'Address')" class="flex-1 min-w-0 flex items-center justify-between gap-2 rounded-xl bg-gray-50 dark:bg-slate-800 px-3 py-2.5 text-left" title="Copy address">
          <span class="text-xs font-mono text-gray-700 dark:text-gray-200 truncate">${escapeHtml(a.address)}</span>
          <span class="shrink-0 text-xs font-bold text-velcro-navy dark:text-velcro-green">Copy</span>
        </button>
        ${typeof QRCode !== 'undefined' ? `<button type="button" onclick="toggleDedicatedQr(${Number(a.id)})" class="shrink-0 w-11 rounded-xl bg-gray-50 dark:bg-slate-800 flex items-center justify-center text-velcro-navy dark:text-velcro-green" title="Show QR code" aria-label="Show QR code">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect width="5" height="5" x="3" y="3" rx="1"/><rect width="5" height="5" x="16" y="3" rx="1"/><rect width="5" height="5" x="3" y="16" rx="1"/><path d="M21 16h-3a2 2 0 0 0-2 2v3"/><path d="M21 21v.01"/><path d="M12 7v3a2 2 0 0 1-2 2H7"/><path d="M3 12h.01"/><path d="M12 3h.01"/><path d="M12 16v.01"/><path d="M16 12h1"/><path d="M21 12v.01"/><path d="M12 21v-1"/></svg>
        </button>` : ''}
      </div>
      <div id="ded-qr-${Number(a.id)}" class="hidden mt-2 flex justify-center rounded-xl bg-white p-3"></div>
      <p class="mt-2 text-[11px] text-gray-500 dark:text-gray-400">Send only ${escapeHtml(a.symbol)} on ${escapeHtml(a.network)}. Other coins or networks sent here can't be recovered.</p>
      <div class="mt-3 pt-3 border-t border-gray-100 dark:border-slate-800">${dedPaysToHtml({ code: a.bank_code, name: a.bank_name }, a.account_last4, a.account_name)}</div>
      ${dedPaymentsHtml(a.payments)}
      <div id="ded-confirm-${Number(a.id)}"><button type="button" onclick="askDedicatedConfirm(${Number(a.id)})" class="mt-3 text-xs font-semibold text-gray-400 hover:text-velcro-navy dark:hover:text-velcro-green">Sent something that isn't showing here?</button></div>
    </div>`;
  };
  const empty = `
    <div class="py-6 text-center">
      <div class="mx-auto flex -space-x-2 justify-center">${coinLogoHtml('USDT', 'tron', 10)}${coinLogoHtml('USDC', 'solana', 10)}</div>
      <p class="mt-3 text-sm font-semibold text-gray-900 dark:text-white">No addresses yet</p>
      <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">Create one for each coin and network you get paid in.</p>
    </div>`;
  body.innerHTML = `
    <p class="text-sm text-gray-500 dark:text-gray-400 leading-relaxed">Your own crypto addresses, each tied to one of your bank accounts. Anything sent to an address is converted and paid into its account automatically.</p>
    <div class="mt-4 space-y-3">${list.length ? list.map(card).join('') : empty}</div>
    <button type="button" onclick="startDedicatedDraft()" class="mt-4 ${dedBtn}">Create an address</button>`;
  // QR codes that were open before a refresh stay open.
  [...dedQrOpen].forEach(id => { dedQrOpen.delete(id); toggleDedicatedQr(id); });
}

function askDedicatedConfirm(id) {
  const box = document.getElementById(`ded-confirm-${id}`);
  if (!box) return;
  box.innerHTML = confirmBoxHtml(`ded-hash-${id}`, `confirmDedicatedDeposit(${id}, this)`, 'renderDedicated()');
  document.getElementById(`ded-hash-${id}`)?.focus();
}

async function confirmDedicatedDeposit(id, btn) {
  const hash = (document.getElementById(`ded-hash-${id}`)?.value || '').trim();
  if (!hash) { showToast('Paste the transaction hash or link first.', 'warning'); return; }
  btn.disabled = true;
  btn.textContent = 'Checking…';
  try {
    const payload = await dedFetch(`/api/dedicated-addresses/${id}/confirm`, { method: 'POST', body: JSON.stringify({ email: profileEmail(), hash }) });
    showToast((payload.data && payload.data.message) || 'Got it', 'success');
    loadDedicated();
  } catch (err) {
    if (!err.handled) showToast(err.message, 'error');
    btn.disabled = false;
    btn.textContent = 'Find my payment';
  }
}

function startDedicatedDraft() {
  const coins = [...new Set((dedConfig.assets || []).map(a => a.symbol))];
  dedDraft = { coin: coins[0] || 'USDT', asset: '', bank: null, account: '', accountName: '', label: '', review: false };
  initBankPicker('ded', bank => {
    if (!dedDraft) return;
    dedDraft.bank = bank;
    dedDraft.accountName = '';
    renderDedicatedDraft();
    checkDedicatedAccount();
    document.getElementById('ded-acct')?.focus();
  });
  renderDedicatedDraft();
  loadPickerBanks(); // so the list opens instantly
}

function pickDedicatedCoin(coin) {
  dedDraft.coin = coin;
  dedDraft.asset = '';
  renderDedicatedDraft();
}

function dedStep(n, title, done) {
  return `
    <div class="flex items-center gap-2 mb-2">
      <span class="w-5 h-5 rounded-full text-[11px] font-bold flex items-center justify-center ${done ? 'bg-velcro-green text-velcro-navy' : 'bg-gray-100 dark:bg-slate-800 text-gray-500'}">${done ? '✓' : n}</span>
      <p class="text-sm font-semibold text-gray-700 dark:text-gray-200">${title}</p>
    </div>`;
}

function renderDedicatedDraft() {
  const body = document.getElementById('dedicated-body');
  const d = dedDraft;
  if (!body || !d) return;
  if (d.review) { renderDedicatedReview(); return; }
  const assets = dedConfig.assets || [];
  const coins = [...new Set(assets.map(a => a.symbol))];
  const networks = assets.filter(a => a.symbol === d.coin);
  const ready = d.asset && d.bank && d.accountName;
  const tile = on => `rounded-xl border text-left transition-colors ${on ? 'border-velcro-green bg-velcro-green/10 ring-1 ring-velcro-green' : 'border-gray-200 dark:border-slate-700 hover:border-gray-300 dark:hover:border-slate-600'}`;
  body.innerHTML = `
    <button type="button" onclick="dedDraft = null; renderDedicated();" class="text-sm font-semibold text-gray-500 hover:text-velcro-navy dark:hover:text-white">‹ Back</button>

    <div class="mt-4">${dedStep(1, 'Coin', true)}
      <div class="grid grid-cols-2 gap-2">${coins.map(c => `
        <button type="button" onclick="pickDedicatedCoin('${escapeHtml(c)}')" class="${tile(d.coin === c)} flex items-center gap-3 px-3 py-2.5">
          ${coinLogoHtml(c, '', 8)}
          <span class="min-w-0"><span class="block text-sm font-bold text-gray-900 dark:text-white">${escapeHtml(c)}</span><span class="block text-[11px] text-gray-500 dark:text-gray-400 truncate">${escapeHtml(DED_COIN_NAMES[c] || c)}</span></span>
        </button>`).join('')}
      </div>
    </div>

    <div class="mt-5">${dedStep(2, 'Network', !!d.asset)}
      <div class="grid grid-cols-2 gap-2">${networks.map(a => {
        const chain = chainOf(a.code);
        return `
        <button type="button" onclick="dedDraft.asset = '${escapeHtml(a.code)}'; renderDedicatedDraft();" class="${tile(d.asset === a.code)} flex items-center gap-2.5 px-3 py-2.5">
          <img src="${escapeHtml(getChainLogo(chain))}" alt="" class="w-7 h-7 rounded-full shrink-0 dark:bg-white dark:p-0.5">
          <span class="min-w-0"><span class="block text-sm font-semibold text-gray-900 dark:text-white truncate">${escapeHtml(a.network)}</span><span class="block text-[11px] text-gray-500 dark:text-gray-400 truncate">${escapeHtml(CHAIN_NOTES[chain] || '')}</span></span>
        </button>`;
      }).join('')}
      </div>
    </div>

    <div class="mt-5">${dedStep(3, 'Bank account it pays', !!d.accountName)}
      ${bankPickerHtml('ded', d.bank)}
      <input id="ded-acct" inputmode="numeric" maxlength="10" autocomplete="off" class="login-input mt-2" value="${escapeHtml(d.account)}" placeholder="10-digit account number"
        oninput="this.value = this.value.replace(/\\D/g, ''); dedDraft.account = this.value; dedDraft.accountName = ''; checkDedicatedAccount();">
      <p id="ded-acct-name" class="mt-2 text-xs ${d.accountName ? 'text-velcro-navy dark:text-velcro-green font-semibold' : 'text-gray-400'}">${d.accountName ? `✓ ${escapeHtml(d.accountName)}` : 'We check the name on the account for you.'}</p>
    </div>

    <div class="mt-5">
      <label for="ded-label" class="block text-sm font-semibold text-gray-700 dark:text-gray-200 mb-2">Name it <span class="font-normal text-gray-400">(optional)</span></label>
      <input id="ded-label" maxlength="40" class="login-input" value="${escapeHtml(d.label)}" placeholder="e.g. Binance withdrawals" oninput="dedDraft.label = this.value">
    </div>

    <button type="button" id="ded-review" onclick="reviewDedicated()" class="mt-5 ${dedBtn}" ${ready ? '' : 'disabled'}>Review</button>
    <p class="mt-2 text-center text-[11px] text-gray-400">${ready ? 'You can still change anything before it\'s created.' : 'Pick a network and your bank account to continue.'}</p>`;
}

// Shows the account holder's name once a bank and 10 digits are in, like the sell form.
function checkDedicatedAccount() {
  clearTimeout(dedNameTimer);
  const d = dedDraft;
  const out = document.getElementById('ded-acct-name');
  if (!d || !out) return;
  const review = document.getElementById('ded-review');
  if (review) review.disabled = true;
  if (!d.bank || d.account.length !== 10) {
    out.className = 'mt-2 text-xs text-gray-400';
    out.textContent = d.bank ? 'We check the name on the account for you.' : 'Choose your bank first.';
    return;
  }
  out.className = 'mt-2 text-xs text-gray-400';
  out.textContent = 'Checking the account…';
  dedNameTimer = setTimeout(async () => {
    try {
      const res = await fetch(`${API_BASE}/api/resolve`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ country: 'NG', currency: 'NGN', channel: 'BANK', beneficiary: { account_number: d.account, bank_code: d.bank.code } }),
      });
      const payload = await res.json().catch(() => ({}));
      const name = payload && payload.data && (payload.data.account_name || payload.data.accountName);
      if (dedDraft !== d) return;
      d.accountName = name || '';
      if (name) { renderDedicatedDraft(); return; } // the Review button comes alive
      out.className = 'mt-2 text-xs text-red-500';
      out.textContent = "We couldn't find this account. Check the bank and number.";
    } catch (e) {
      out.className = 'mt-2 text-xs text-red-500';
      out.textContent = "We couldn't check this account right now. Try again.";
    }
  }, 500);
}

function reviewDedicated() {
  const d = dedDraft;
  if (!d || !d.asset || !d.bank || !d.accountName) return;
  d.review = true;
  renderDedicatedDraft();
}

// The last step: what will be created, where it pays, and that it's for good.
function renderDedicatedReview() {
  const body = document.getElementById('dedicated-body');
  const d = dedDraft;
  const asset = (dedConfig.assets || []).find(a => a.code === d.asset) || { symbol: d.coin, network: '' };
  body.innerHTML = `
    <button type="button" onclick="dedDraft.review = false; renderDedicatedDraft();" class="text-sm font-semibold text-gray-500 hover:text-velcro-navy dark:hover:text-white">‹ Change something</button>
    <h4 class="mt-4 text-base font-bold text-gray-900 dark:text-white">Check before you create it</h4>

    <div class="mt-3 rounded-2xl border border-gray-200/80 dark:border-slate-800 overflow-hidden">
      <div class="flex items-center gap-3 p-4">
        ${coinLogoHtml(asset.symbol, chainOf(d.asset), 10)}
        <div class="min-w-0">
          <p class="text-xs text-gray-500 dark:text-gray-400">People send</p>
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
      ${d.label.trim() ? `<div class="px-4 py-2.5 border-t border-gray-100 dark:border-slate-800 text-xs text-gray-500 dark:text-gray-400">Named <span class="font-semibold text-gray-700 dark:text-gray-200">${escapeHtml(d.label.trim())}</span></div>` : ''}
    </div>

    <div class="mt-3 flex gap-2.5 rounded-xl bg-amber-50 dark:bg-amber-900/20 px-3 py-2.5 text-xs text-amber-800 dark:text-amber-200">
      <svg class="shrink-0 mt-0.5" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.25" stroke-linecap="round" stroke-linejoin="round"><rect width="18" height="11" x="3" y="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
      <span>This address stays tied to this account for good. It can't be moved to another bank account later.</span>
    </div>

    <button type="button" onclick="createDedicated(this)" class="mt-4 ${dedBtn}">Create address</button>`;
}

async function createDedicated(btn) {
  const d = dedDraft;
  if (!d || !d.asset || !d.bank || !d.accountName) return;
  btn.disabled = true;
  btn.textContent = 'Creating…';
  try {
    const created = await dedFetch('/api/dedicated-addresses', {
      method: 'POST',
      body: JSON.stringify({ email: profileEmail(), asset: d.asset, bank_code: d.bank.code, bank_name: d.bank.name, account_number: d.account, label: d.label.trim() }),
    });
    dedDraft = null;
    showToast(created.data && created.data.existing ? 'You already have this address. Here it is.' : 'Address created', 'success');
    loadDedicated();
  } catch (err) {
    if (!err.handled) showToast(err.message, 'error');
    btn.disabled = false;
    btn.textContent = 'Create address';
    // A network that can't keep a fixed address is removed from the choices.
    if (/can't have a dedicated address/.test(err.message || '')) {
      loadDedicatedConfig().then(() => { if (dedDraft) { dedDraft.asset = ''; dedDraft.review = false; renderDedicatedDraft(); } });
    }
  }
}

loadDedicatedConfig();
