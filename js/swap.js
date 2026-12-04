// Swap tab: one stablecoin for another (e.g. USDT on TRON → USDC on Base).
// Hidden until the admin switches swaps on. The form is drawn here into #form-swap.

let swapConfig = null;
let swapQuoteTimer = null;
let swapQuoteSeq = 0;
let swapLastQuote = null;
let swapPollTimer = null;
let swapCountdownTimer = null;
let swapActiveRef = null;

const SWAP_STEP_STATUSES = {
  AWAITING_DEPOSIT: 1, STARTING: 1,
  PROCESSING: 2, SCHEDULED: 2, BLOCKED: 2,
  COMPLETED: 3,
};
const SWAP_STATUS_TEXT = {
  AWAITING_DEPOSIT: "Send the exact amount above. You can close this page: we'll email you when it's done",
  PROCESSING: 'Deposit received. Swapping now',
  SCHEDULED: 'Swap queued. It will arrive shortly, no action needed',
  BLOCKED: "On hold for a routine security check. We'll email you, or chat with support to speed it up",
  COMPLETED: 'Sent to your wallet',
  FAILED: "This swap didn't go through. If you sent coins, chat with support and we'll refund you",
  EXPIRED: 'This deposit address has expired. If you sent coins, chat with support and we\'ll sort it out',
  REVERSED: "The swap was sent back. Chat with support and we'll sort it out",
  CANCELLED: 'Cancelled',
};

const swapEsc = s => (typeof escapeHtml === 'function' ? escapeHtml(String(s ?? '')) : String(s ?? ''));
const swapFmt = (n, max = 6) => Number(n || 0).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: max });
const swapAsset = code => (swapConfig?.assets || []).find(a => a.code === code) || null;
const swapLabel = code => { const a = swapAsset(code); return a ? `${a.symbol} on ${a.network}` : code; };

async function initSwap() {
  try {
    const res = await fetch(`${API_BASE}/api/swap/config`);
    const p = await res.json().catch(() => ({}));
    swapConfig = p.data || null;
  } catch (e) {
    swapConfig = null;
  }
  const tab = document.getElementById('tab-swap');
  if (!swapConfig || !swapConfig.enabled || !tab) return;
  tab.classList.remove('hidden');
  tab.parentElement?.classList.add('has-swap'); // three tabs: phones drop the tab icons so the labels fit
  renderSwapForm();
  if (typeof positionTabIndicator === 'function') positionTabIndicator();
  try { if (localStorage.getItem('velcro-tab') === 'swap') switchTab('swap'); } catch (e) {}
}

function swapOptions(selected, exclude) {
  return (swapConfig?.assets || []).map(a =>
    `<option value="${swapEsc(a.code)}" ${a.code === selected ? 'selected' : ''} ${a.code === exclude ? 'disabled' : ''}>${swapEsc(a.symbol)} · ${swapEsc(a.network)}</option>`
  ).join('');
}

function renderSwapForm() {
  const box = document.getElementById('form-swap');
  if (!box || !swapConfig) return;
  const assets = swapConfig.assets || [];
  const from = assets.find(a => a.code === 'tron:usdt')?.code || assets[0]?.code || '';
  const to = assets.find(a => a.code === 'base:usdc')?.code || assets.find(a => a.code !== from)?.code || '';
  box.innerHTML = `
    <div id="swap-entry" class="space-y-5">
      <div class="input-panel">
        <div class="flex items-center justify-between mb-3">
          <label for="swap-amount" class="text-sm text-gray-500 font-medium">You send</label>
          <span id="swap-limits" class="text-xs text-gray-400 font-medium">Min ${swapFmt(swapConfig.min, 2)} · Max ${Number(swapConfig.max).toLocaleString()}</span>
        </div>
        <div class="swap-row">
          <input type="text" inputmode="decimal" id="swap-amount" placeholder="0.00" autocomplete="off"
            class="display-input text-2xl sm:text-3xl font-bold text-gray-900 bg-transparent outline-none w-full p-0 border-none focus:ring-0 amount-input placeholder-gray-300"
            oninput="handleAmountInput(this, 6); scheduleSwapQuote();">
          <select id="swap-from" class="swap-select" aria-label="Coin you send" onchange="onSwapAssetChange('from')">${swapOptions(from, to)}</select>
        </div>
      </div>

      <div class="swap-flip-wrap">
        <button type="button" class="swap-flip" onclick="flipSwapAssets()" aria-label="Swap the two coins">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="m7 15 5 5 5-5"/><path d="m7 9 5-5 5 5"/></svg>
        </button>
      </div>

      <div class="input-panel">
        <div class="flex items-center justify-between mb-3">
          <span class="text-sm text-gray-500 font-medium">You get about</span>
          <span id="swap-rate" class="text-xs text-gray-400 font-medium">${swapConfig.fee_percent}% fee</span>
        </div>
        <div class="swap-row">
          <output id="swap-receive" class="display-input text-2xl sm:text-3xl font-bold text-gray-900 w-full">0.00</output>
          <select id="swap-to" class="swap-select" aria-label="Coin you get" onchange="onSwapAssetChange('to')">${swapOptions(to, from)}</select>
        </div>
      </div>
      <p id="swap-error" class="hidden text-xs text-red-500 -mt-2 font-medium"></p>

      <div class="input-panel">
        <label for="swap-wallet" id="swap-wallet-label" class="block text-sm font-medium text-gray-500 mb-2">Your wallet address</label>
        <input type="text" id="swap-wallet" autocomplete="off" autocapitalize="off" spellcheck="false" placeholder="Paste your wallet address"
          class="w-full px-3 py-2.5 border border-gray-200 rounded-xl bg-white text-sm text-gray-900 outline-none transition-all focus:border-velcro-green amount-input wallet-input"
          oninput="checkSwapWallet()">
        <p id="swap-wallet-error" class="hidden text-xs text-red-500 mt-1.5 font-medium"></p>
      </div>

      <div class="network-note" id="swap-note">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="flex-shrink-0 mt-px"><path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3"/><path d="M12 9v4"/><path d="M12 17h.01"/></svg>
        <span id="swap-note-text"></span>
      </div>

      <button type="button" id="swap-btn" onclick="startSwap()"
        class="w-full py-3.5 sm:py-4 bg-velcro-green text-velcro-navy rounded-xl font-bold text-base hover:brightness-95 transition-all flex items-center justify-center gap-2">
        Get deposit address
      </button>
    </div>

    <div id="swap-deposit" class="hidden space-y-5"></div>`;
  updateSwapLabels();
}

function onSwapAssetChange(side) {
  const fromEl = document.getElementById('swap-from');
  const toEl = document.getElementById('swap-to');
  // Picking the same coin on both sides swaps them round.
  if (fromEl.value === toEl.value) {
    const other = (swapConfig.assets || []).find(a => a.code !== fromEl.value)?.code || '';
    if (side === 'from') toEl.value = other; else fromEl.value = other;
  }
  refreshSwapOptions();
  updateSwapLabels();
  checkSwapWallet();
  scheduleSwapQuote(0);
}

function flipSwapAssets() {
  const fromEl = document.getElementById('swap-from');
  const toEl = document.getElementById('swap-to');
  const f = fromEl.value;
  fromEl.value = toEl.value;
  toEl.value = f;
  refreshSwapOptions();
  updateSwapLabels();
  checkSwapWallet();
  scheduleSwapQuote(0);
}

function refreshSwapOptions() {
  const fromEl = document.getElementById('swap-from');
  const toEl = document.getElementById('swap-to');
  const f = fromEl.value;
  const t = toEl.value;
  fromEl.innerHTML = swapOptions(f, t);
  toEl.innerHTML = swapOptions(t, f);
}

function updateSwapLabels() {
  const from = swapAsset(document.getElementById('swap-from')?.value);
  const to = swapAsset(document.getElementById('swap-to')?.value);
  if (!from || !to) return;
  const lbl = document.getElementById('swap-wallet-label');
  if (lbl) lbl.textContent = `Your ${to.network} wallet address (to receive ${to.symbol})`;
  const note = document.getElementById('swap-note-text');
  if (note) note.textContent = `You'll send ${from.symbol} on the ${from.network} network only. Sending another coin or network can lose your money.`;
}

// The wallet must suit the receiving chain: 0x… for EVM chains, T… for TRON, base58 for Solana.
function swapWalletProblem() {
  const to = document.getElementById('swap-to')?.value || '';
  const wallet = (document.getElementById('swap-wallet')?.value || '').trim();
  if (!wallet) return null;
  const chain = to.split(':')[0];
  const ok = chain === 'tron' ? /^T[1-9A-HJ-NP-Za-km-z]{33}$/.test(wallet)
    : chain === 'solana' ? /^[1-9A-HJ-NP-Za-km-z]{32,44}$/.test(wallet)
    : /^0x[0-9a-fA-F]{40}$/.test(wallet);
  return ok ? null : `That doesn't look like a ${swapAsset(to)?.network || ''} address.`;
}

function checkSwapWallet() {
  const err = document.getElementById('swap-wallet-error');
  const problem = swapWalletProblem();
  if (!err) return;
  err.textContent = problem || '';
  err.classList.toggle('hidden', !problem);
}

function swapAmount() {
  return parseFloat(String(document.getElementById('swap-amount')?.value || '').replace(/,/g, '')) || 0;
}

function showSwapError(msg) {
  const el = document.getElementById('swap-error');
  if (!el) return;
  el.textContent = msg || '';
  el.classList.toggle('hidden', !msg);
}

function scheduleSwapQuote(delay = 500) {
  clearTimeout(swapQuoteTimer);
  swapLastQuote = null;
  swapQuoteTimer = setTimeout(fetchSwapQuote, delay);
}

async function fetchSwapQuote() {
  const amount = swapAmount();
  const from = document.getElementById('swap-from')?.value;
  const to = document.getElementById('swap-to')?.value;
  const out = document.getElementById('swap-receive');
  const rate = document.getElementById('swap-rate');
  showSwapError('');
  if (!amount || !from || !to) {
    if (out) out.textContent = '0.00';
    if (rate) rate.textContent = `${swapConfig.fee_percent}% fee`;
    return;
  }
  if (amount < swapConfig.min || amount > swapConfig.max) {
    if (out) out.textContent = '0.00';
    showSwapError(amount < swapConfig.min ? `The minimum swap is ${swapFmt(swapConfig.min, 2)} ${swapAsset(from)?.symbol || ''}.` : `The maximum swap is ${Number(swapConfig.max).toLocaleString()} ${swapAsset(from)?.symbol || ''}.`);
    return;
  }
  const seq = ++swapQuoteSeq;
  if (out) out.classList.add('opacity-50');
  try {
    const res = await fetch(`${API_BASE}/api/swap/quote`, {
      method: 'POST', headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ from_asset: from, to_asset: to, amount }),
    });
    const p = await res.json().catch(() => ({}));
    if (seq !== swapQuoteSeq) return; // a newer quote is on its way
    if (!res.ok || !p.data) throw new Error(p.message || "We couldn't price this swap right now.");
    swapLastQuote = p.data;
    if (out) out.textContent = swapFmt(p.data.receive);
    if (rate) rate.textContent = `1 ${swapAsset(from)?.symbol} ≈ ${Number(p.data.rate).toFixed(4)} ${swapAsset(to)?.symbol} · ${p.data.fee_percent}% fee`;
  } catch (e) {
    if (seq !== swapQuoteSeq) return;
    if (out) out.textContent = '0.00';
    showSwapError(e.message);
  } finally {
    if (seq === swapQuoteSeq && out) out.classList.remove('opacity-50');
  }
}

async function startSwap() {
  const email = (localStorage.getItem('velcro_user_email') || '').trim();
  if (!email) {
    if (typeof promptLoginOverlay === 'function') promptLoginOverlay(startSwap);
    return;
  }
  const from = document.getElementById('swap-from').value;
  const to = document.getElementById('swap-to').value;
  const amount = swapAmount();
  const wallet = document.getElementById('swap-wallet').value.trim();
  if (!amount) { showToast('Enter how much you want to swap', 'warning'); return; }
  if (amount < swapConfig.min || amount > swapConfig.max) { fetchSwapQuote(); return; }
  if (!wallet) { showToast(`Enter your ${swapAsset(to)?.network} wallet address`, 'warning'); document.getElementById('swap-wallet').focus(); return; }
  if (swapWalletProblem()) { checkSwapWallet(); return; }

  const btn = document.getElementById('swap-btn');
  btn.disabled = true;
  btn.textContent = 'Creating your address…';
  try {
    const res = await fetch(`${API_BASE}/api/swap/initiate`, {
      method: 'POST', headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ from_asset: from, to_asset: to, amount, wallet_address: wallet, email }),
    });
    const p = await res.json().catch(() => ({}));
    if (!res.ok || !p.data) throw new Error(p.message || "We couldn't start this swap. Try again shortly.");
    try { localStorage.setItem('velcro_active_swap', p.data.reference); } catch (e) {}
    showSwapDeposit(p.data);
  } catch (e) {
    showToast(e.message, 'error');
  } finally {
    btn.disabled = false;
    btn.textContent = 'Get deposit address';
  }
}

function showSwapDeposit(s) {
  swapActiveRef = s.reference;
  document.getElementById('swap-entry')?.classList.add('hidden');
  const box = document.getElementById('swap-deposit');
  if (!box) return;
  box.classList.remove('hidden');
  box.innerHTML = `
    <div class="input-panel text-center">
      <p class="text-sm text-gray-500 font-medium">Send exactly</p>
      <p class="text-2xl sm:text-3xl font-bold text-gray-900 mt-1"><span id="swap-dep-amount">${swapFmt(s.amount)}</span> ${swapEsc(s.from.symbol)}</p>
      <p class="text-xs text-gray-500 mt-1">on the <b>${swapEsc(s.from.network)}</b> network only</p>
      <div id="swap-qr" class="swap-qr"></div>
      <div class="swap-address">
        <code id="swap-dep-address" class="text-sm font-mono text-gray-900 break-all flex-1">${swapEsc(s.deposit_address)}</code>
        <button type="button" onclick="copyText(document.getElementById('swap-dep-address').textContent, 'Address copied!')" class="swap-copy" aria-label="Copy deposit address">Copy</button>
      </div>
      <p id="swap-countdown" class="text-xs text-amber-600 font-medium mt-2"></p>
    </div>
    <div class="input-panel">
      <div class="swap-summary">
        <span>You get about</span><b>${s.receive_amount != null ? swapFmt(s.receive_amount) : '…'} ${swapEsc(s.to.symbol)} on ${swapEsc(s.to.network)}</b>
        <span>To wallet</span><b class="font-mono break-all">${swapEsc(s.wallet_address)}</b>
        <span>Reference</span><b class="font-mono break-all">${swapEsc(s.reference)}</b>
      </div>
    </div>
    <div class="input-panel">
      <ol class="swap-steps" id="swap-steps">
        <li data-step="1">Waiting for your deposit</li>
        <li data-step="2">Swapping</li>
        <li data-step="3">Sent to your wallet</li>
      </ol>
      <p id="swap-status-text" class="text-sm text-gray-600 mt-3"></p>
      <a id="swap-explorer" class="hidden text-sm font-semibold text-velcro-navy underline mt-2 inline-block" target="_blank" rel="noopener noreferrer">View on explorer</a>
      <p id="swap-support" class="hidden text-xs text-gray-500 mt-2">Need help? <a href="https://wa.me/2347035428475" target="_blank" rel="noopener noreferrer" class="font-semibold text-velcro-navy underline">Chat with support</a></p>
    </div>
    <button type="button" onclick="resetSwap()" class="w-full py-3 border border-gray-200 rounded-xl font-semibold text-sm text-gray-700 hover:border-velcro-green transition-all">Start a new swap</button>`;
  try {
    const qr = document.getElementById('swap-qr');
    if (qr && typeof QRCode !== 'undefined' && s.deposit_address) {
      new QRCode(qr, { text: s.deposit_address, width: 160, height: 160, colorDark: '#0d0d59', colorLight: '#ffffff' });
    }
  } catch (e) { /* the address is still shown */ }
  applySwapStatus(s);
  startSwapCountdown(s.expires_at);
  pollSwap(s.reference);
}

function startSwapCountdown(expiresAt) {
  clearInterval(swapCountdownTimer);
  const el = document.getElementById('swap-countdown');
  const end = expiresAt ? Date.parse(expiresAt) : NaN;
  if (!el || isNaN(end)) return;
  const tick = () => {
    const left = Math.max(0, Math.floor((end - Date.now()) / 1000));
    el.textContent = left > 0 ? `Send within ${Math.floor(left / 60)}:${String(left % 60).padStart(2, '0')}` : 'This address has expired. Start a new swap.';
    if (!left) clearInterval(swapCountdownTimer);
  };
  tick();
  swapCountdownTimer = setInterval(tick, 1000);
}

function applySwapStatus(s) {
  const status = String(s.status || '').toUpperCase();
  const step = SWAP_STEP_STATUSES[status] || 0;
  const failed = ['FAILED', 'EXPIRED', 'REVERSED', 'CANCELLED'].includes(status);
  document.querySelectorAll('#swap-steps li').forEach(li => {
    const n = Number(li.dataset.step);
    li.className = failed ? (n === 1 ? 'is-failed' : '') : (n < step || status === 'COMPLETED' ? 'is-done' : (n === step ? 'is-active' : ''));
  });
  const text = document.getElementById('swap-status-text');
  if (text) text.textContent = SWAP_STATUS_TEXT[status] || '';
  document.getElementById('swap-support')?.classList.toggle('hidden', !(failed || status === 'BLOCKED'));
  if (status !== 'AWAITING_DEPOSIT') {
    clearInterval(swapCountdownTimer);
    const cd = document.getElementById('swap-countdown');
    if (cd) cd.textContent = '';
  }
  const ex = document.getElementById('swap-explorer');
  if (ex && s.explorer_url) {
    ex.href = s.explorer_url;
    ex.classList.remove('hidden');
  }
  if (status === 'COMPLETED' || failed) {
    try { localStorage.removeItem('velcro_active_swap'); } catch (e) {}
  }
}

function pollSwap(reference) {
  clearTimeout(swapPollTimer);
  const tick = async () => {
    if (swapActiveRef !== reference) return;
    let delay = 6000;
    try {
      const res = await fetch(`${API_BASE}/api/swap/status?reference=${encodeURIComponent(reference)}`);
      const p = await res.json().catch(() => ({}));
      if (res.ok && p.data) {
        applySwapStatus(p.data);
        const st = String(p.data.status || '').toUpperCase();
        if (['COMPLETED', 'FAILED', 'EXPIRED', 'REVERSED', 'CANCELLED'].includes(st)) {
          if (st === 'COMPLETED') showToast('Swap complete! Your coins are on their way.', 'success');
          return;
        }
        if (st === 'SCHEDULED' || st === 'BLOCKED') delay = 60000;
      }
    } catch (e) { /* network blip: try again */ }
    if (!document.hidden) swapPollTimer = setTimeout(tick, delay);
    else swapPollTimer = setTimeout(tick, 30000);
  };
  swapPollTimer = setTimeout(tick, 4000);
}

function resetSwap() {
  swapActiveRef = null;
  clearTimeout(swapPollTimer);
  clearInterval(swapCountdownTimer);
  try { localStorage.removeItem('velcro_active_swap'); } catch (e) {}
  document.getElementById('swap-deposit')?.classList.add('hidden');
  document.getElementById('swap-entry')?.classList.remove('hidden');
}

// Back to an unfinished swap after a reload.
async function resumeSwap() {
  let ref = null;
  try { ref = localStorage.getItem('velcro_active_swap'); } catch (e) {}
  if (!ref) return;
  try {
    const res = await fetch(`${API_BASE}/api/swap/status?reference=${encodeURIComponent(ref)}`);
    const p = await res.json().catch(() => ({}));
    if (res.ok && p.data && !['FAILED', 'EXPIRED', 'CANCELLED'].includes(p.data.status)) showSwapDeposit(p.data);
    else localStorage.removeItem('velcro_active_swap');
  } catch (e) { /* keep it for next time */ }
}

document.addEventListener('DOMContentLoaded', () => {
  initSwap().then(() => { if (swapConfig?.enabled) resumeSwap(); });
});
