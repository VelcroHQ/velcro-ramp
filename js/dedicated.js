// Velcro dedicated addresses: a permanent USDT or USDC address on the network the customer picks, tied
// for good to one of their bank accounts. Whatever arrives is converted and paid into that account.
// Behind an admin switch (GET /api/dedicated-addresses/config); while it's off the Payments menu shows
// "Soon". Classic script sharing globals with the other files in /js (refToken, renderVerify, escapeHtml,
// openSheetModal, showToast); load order is set in index.html.

let dedConfig = { enabled: false, assets: [] };
let dedList = null;      // the owner's addresses, once loaded
let dedDraft = null;     // the create form's state; null shows the list
let dedBanks = null;     // Nigerian banks Switch pays out to, for the form
let dedNameTimer = null;
const dedQrOpen = new Set();

const DED_VERIFY = { el: 'dedicated-body', why: 'To keep your payouts safe', onDone: () => loadDedicated() };
const dedBtn = 'w-full h-12 rounded-xl bg-velcro-green hover:bg-velcro-green-dark text-velcro-navy text-sm font-bold transition-colors disabled:opacity-50';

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

function renderDedicated() {
  const body = document.getElementById('dedicated-body');
  if (!body) return;
  if (dedDraft) { renderDedicatedDraft(); return; }
  const list = dedList || [];
  const card = a => `
    <div class="rounded-2xl border border-gray-200/80 dark:border-slate-800 p-4">
      <div class="flex items-start justify-between gap-3">
        <div class="min-w-0">
          <p class="text-sm font-bold text-gray-900 dark:text-white truncate">${escapeHtml(a.label || `${a.symbol} on ${a.network}`)}</p>
          ${a.label ? `<p class="text-xs text-gray-500 dark:text-gray-400">${escapeHtml(a.symbol)} on ${escapeHtml(a.network)}</p>` : ''}
        </div>
        <span class="shrink-0 text-[11px] font-bold px-2 py-0.5 rounded-full bg-velcro-green/20 text-velcro-navy dark:text-velcro-green">${escapeHtml(a.symbol)} · ${escapeHtml(a.network)}</span>
      </div>
      <button type="button" onclick="dedCopy('${escapeHtml(a.address)}', 'Address')" class="mt-3 w-full flex items-center justify-between gap-2 rounded-xl bg-gray-50 dark:bg-slate-800 px-3 py-2.5 text-left">
        <span class="text-xs font-mono text-gray-700 dark:text-gray-200 truncate">${escapeHtml(a.address)}</span>
        <span class="shrink-0 text-xs font-bold text-gray-500">Copy</span>
      </button>
      ${typeof QRCode !== 'undefined' ? `<button type="button" onclick="toggleDedicatedQr(${Number(a.id)})" class="mt-2 text-xs font-semibold text-velcro-navy dark:text-velcro-green">Show or hide QR code</button>
      <div id="ded-qr-${Number(a.id)}" class="hidden mt-2 flex justify-center rounded-xl bg-white p-3"></div>` : ''}
      <p class="mt-2 text-[11px] text-gray-500 dark:text-gray-400">Send only ${escapeHtml(a.symbol)} on ${escapeHtml(a.network)}. Other coins or networks sent here can't be recovered.</p>
      <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">Pays ${escapeHtml(a.bank_name)} ••••${escapeHtml(a.account_last4)} · ${escapeHtml(a.account_name)}</p>
      ${dedPaymentsHtml(a.payments)}
    </div>`;
  body.innerHTML = `
    <p class="text-sm text-gray-500 dark:text-gray-400 leading-relaxed">Your own crypto addresses, each tied to one of your bank accounts. Anything sent to an address is converted and paid into its account automatically.</p>
    <div class="mt-4 space-y-3">${list.length ? list.map(card).join('') : '<p class="py-6 text-center text-sm text-gray-400">No addresses yet.</p>'}</div>
    <button type="button" onclick="startDedicatedDraft()" class="mt-4 ${dedBtn}">Create an address</button>`;
  // QR codes that were open before a refresh stay open.
  [...dedQrOpen].forEach(id => { dedQrOpen.delete(id); toggleDedicatedQr(id); });
}

async function startDedicatedDraft() {
  const coins = [...new Set((dedConfig.assets || []).map(a => a.symbol))];
  dedDraft = { coin: coins[0] || 'USDT', asset: '', bank: '', account: '', accountName: '', label: '' };
  renderDedicatedDraft();
  if (!dedBanks) {
    try {
      const res = await fetch(`${API_BASE}/api/institutions?country=NG&currency=NGN&channel=BANK`);
      const payload = await res.json();
      dedBanks = (payload.data || []).filter(b => b && b.code && b.name).sort((a, b) => a.name.localeCompare(b.name));
    } catch (e) {
      dedBanks = [];
    }
    if (dedDraft) renderDedicatedDraft();
  }
}

function pickDedicatedCoin(coin) {
  dedDraft.coin = coin;
  dedDraft.asset = '';
  renderDedicatedDraft();
}

function renderDedicatedDraft() {
  const body = document.getElementById('dedicated-body');
  const d = dedDraft;
  if (!body || !d) return;
  const assets = dedConfig.assets || [];
  const coins = [...new Set(assets.map(a => a.symbol))];
  const networks = assets.filter(a => a.symbol === d.coin);
  const banks = dedBanks || [];
  const choice = on => `h-11 rounded-xl border text-sm font-semibold ${on ? 'border-velcro-green bg-velcro-green/15 text-velcro-navy dark:text-white' : 'border-gray-200 dark:border-slate-700 text-gray-600 dark:text-gray-300'}`;
  body.innerHTML = `
    <button type="button" onclick="dedDraft = null; renderDedicated();" class="text-sm font-semibold text-gray-500 hover:text-velcro-navy dark:hover:text-white">‹ Back</button>
    <p class="mt-4 text-sm font-medium text-gray-500 mb-2">Coin</p>
    <div class="grid grid-cols-2 gap-2">${coins.map(c => `
      <button type="button" onclick="pickDedicatedCoin('${escapeHtml(c)}')" class="${choice(d.coin === c)}">${escapeHtml(c)}</button>`).join('')}
    </div>
    <p class="mt-4 text-sm font-medium text-gray-500 mb-2">Network</p>
    <div class="grid grid-cols-2 gap-2">${networks.map(a => `
      <button type="button" onclick="dedDraft.asset = '${escapeHtml(a.code)}'; renderDedicatedDraft();" class="${choice(d.asset === a.code)}">${escapeHtml(a.network)}</button>`).join('')}
    </div>
    <label for="ded-bank" class="mt-4 block text-sm font-medium text-gray-500 mb-2">Bank to pay</label>
    <select id="ded-bank" class="login-input" onchange="dedDraft.bank = this.value; dedDraft.accountName = ''; checkDedicatedAccount();">
      <option value="">${dedBanks ? 'Choose your bank' : 'Loading banks…'}</option>
      ${banks.map(b => `<option value="${escapeHtml(b.code)}"${b.code === d.bank ? ' selected' : ''}>${escapeHtml(b.name)}</option>`).join('')}
    </select>
    <label for="ded-acct" class="mt-4 block text-sm font-medium text-gray-500 mb-2">Account number</label>
    <input id="ded-acct" inputmode="numeric" maxlength="10" autocomplete="off" class="login-input" value="${escapeHtml(d.account)}" placeholder="10 digits"
      oninput="this.value = this.value.replace(/\\D/g, ''); dedDraft.account = this.value; dedDraft.accountName = ''; checkDedicatedAccount();">
    <p id="ded-acct-name" class="mt-2 text-xs ${d.accountName ? 'text-velcro-navy dark:text-velcro-green font-semibold' : 'text-gray-400'}">${d.accountName ? escapeHtml(d.accountName) : 'We check the name on the account before creating the address.'}</p>
    <label for="ded-label" class="mt-4 block text-sm font-medium text-gray-500 mb-2">Name it (optional)</label>
    <input id="ded-label" maxlength="40" class="login-input" value="${escapeHtml(d.label)}" placeholder="e.g. Binance withdrawals" oninput="dedDraft.label = this.value">
    <div class="mt-4 rounded-xl bg-amber-50 dark:bg-amber-900/20 px-3 py-2.5 text-xs text-amber-800 dark:text-amber-200">This address stays tied to this bank account for good. You can't move it to another account later.</div>
    <button type="button" onclick="createDedicated(this)" class="mt-4 ${dedBtn}">Create address</button>`;
}

// Shows the account holder's name once a bank and 10 digits are in, like the sell form.
function checkDedicatedAccount() {
  clearTimeout(dedNameTimer);
  const d = dedDraft;
  const out = document.getElementById('ded-acct-name');
  if (!d || !out) return;
  if (!d.bank || d.account.length !== 10) {
    out.className = 'mt-2 text-xs text-gray-400';
    out.textContent = 'We check the name on the account before creating the address.';
    return;
  }
  out.className = 'mt-2 text-xs text-gray-400';
  out.textContent = 'Checking the account…';
  dedNameTimer = setTimeout(async () => {
    try {
      const res = await fetch(`${API_BASE}/api/resolve`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ country: 'NG', currency: 'NGN', channel: 'BANK', beneficiary: { account_number: d.account, bank_code: d.bank } }),
      });
      const payload = await res.json().catch(() => ({}));
      const name = payload && payload.data && (payload.data.account_name || payload.data.accountName);
      if (dedDraft !== d) return;
      d.accountName = name || '';
      out.className = name ? 'mt-2 text-xs text-velcro-navy dark:text-velcro-green font-semibold' : 'mt-2 text-xs text-red-500';
      out.textContent = name || "We couldn't find this account. Check the bank and number.";
    } catch (e) {
      out.className = 'mt-2 text-xs text-red-500';
      out.textContent = "We couldn't check this account right now. Try again.";
    }
  }, 500);
}

async function createDedicated(btn) {
  const d = dedDraft;
  if (!d) return;
  const asset = (dedConfig.assets || []).find(a => a.code === d.asset);
  if (!asset) { showToast('Choose a network.', 'warning'); return; }
  if (!d.bank || d.account.length !== 10) { showToast('Choose your bank and enter your 10-digit account number.', 'warning'); return; }
  if (!d.accountName) { showToast('Wait for the account name check to finish.', 'warning'); return; }
  const bank = (dedBanks || []).find(b => b.code === d.bank);
  const bankName = bank ? bank.name : '';
  if (!window.confirm(`Create a ${asset.symbol} on ${asset.network} address for ${bankName} ••••${d.account.slice(-4)} (${d.accountName})?\n\nIt can't be moved to another account later.`)) return;
  btn.disabled = true;
  btn.textContent = 'Creating…';
  try {
    const created = await dedFetch('/api/dedicated-addresses', {
      method: 'POST',
      body: JSON.stringify({ email: profileEmail(), asset: d.asset, bank_code: d.bank, bank_name: bankName, account_number: d.account, label: d.label.trim() }),
    });
    dedDraft = null;
    showToast(created.data && created.data.existing ? 'You already have this address. Here it is.' : 'Address created', 'success');
    loadDedicated();
  } catch (err) {
    if (!err.handled) showToast(err.message, 'error');
    btn.disabled = false;
    btn.textContent = 'Create address';
    // A network that can't keep a fixed address is removed from the choices.
    if (/can't have a dedicated address/.test(err.message || '')) loadDedicatedConfig().then(() => { if (dedDraft) { dedDraft.asset = ''; renderDedicatedDraft(); } });
  }
}

loadDedicatedConfig();
