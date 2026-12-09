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
// Only pairs Switch will price are offered (config.routes: from => [to, ...]); without routes, any pair.
const swapRoutesFor = from => swapConfig?.routes
  ? (swapConfig.routes[from] || [])
  : (swapConfig?.assets || []).map(a => a.code).filter(c => c !== from);
const swapCanSend = code => swapRoutesFor(code).length > 0;

// After any change of coin: keep the pair one that's offered, keeping the coin you get if it can.
function fixSwapPair() {
  const fromEl = document.getElementById('swap-from');
  const toEl = document.getElementById('swap-to');
  if (!fromEl || !toEl) return;
  if (!swapCanSend(fromEl.value)) {
    fromEl.value = swapConfig?.default?.from || (swapConfig?.assets || []).map(a => a.code).find(swapCanSend) || '';
  }
  const tos = swapRoutesFor(fromEl.value);
  if (!tos.includes(toEl.value)) {
    const symbol = swapAsset(toEl.value)?.symbol;
    toEl.value = tos.find(c => swapAsset(c)?.symbol === symbol) || tos[0] || '';
  }
}

async function initSwap() {
  try {
    const res = await fetch(`${API_BASE}/api/swap/config`);
    const p = await res.json().catch(() => ({}));
    swapConfig = p.data || null;
  } catch (e) {
    swapConfig = null;
  }
  const tab = document.getElementById('tab-swap');
  if (!swapConfig || !(swapConfig.enabled || swapConfig.coming_soon) || !tab) return;
  tab.classList.remove('hidden');
  tab.parentElement?.classList.add('has-swap'); // three tabs: phones drop the tab icons so the labels fit
  if (swapConfig.enabled) renderSwapForm();
  else showSwapComingSoon();
  if (typeof positionTabIndicator === 'function') positionTabIndicator();
  try { if (localStorage.getItem('velcro-tab') === 'swap') switchTab('swap'); } catch (e) {}
}

const swapChain = code => String(code || '').split(':')[0];
const SWAP_CHEVRON = '<svg class="swap-pick-chevron" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>';

// The wrapping .custom-select keeps the page's click-anywhere handler from shutting the sheet as it opens.
// The coin's logo with its network as a small badge, like the main form's pickers.
function swapLogoHtml(a, size = 'md') {
  if (!a) return '';
  const coin = typeof getAssetLogo === 'function' ? getAssetLogo(a.symbol) : '';
  const chain = typeof getChainLogo === 'function' ? getChainLogo(swapChain(a.code)) : '';
  return `<span class="swap-logo swap-logo-${size}" aria-hidden="true"><img src="${swapEsc(coin)}" alt="" class="swap-logo-coin"><img src="${swapEsc(chain)}" alt="" class="swap-logo-chain"></span>`;
}

function swapPickHtml(code) {
  const a = swapAsset(code);
  if (!a) return '<span class="swap-pick-text"><b>Choose</b></span>';
  return `${swapLogoHtml(a)}<span class="swap-pick-text"><b>${swapEsc(a.symbol)}</b><small>${swapEsc(a.network)}</small></span>`;
}

// Draws both coin buttons from the hidden inputs that hold the choice.
function paintSwapPicks() {
  ['from', 'to'].forEach(side => {
    const code = document.getElementById(`swap-${side}`)?.value;
    const body = document.getElementById(`swap-${side}-pick`);
    const btn = document.getElementById(`swap-${side}-btn`);
    if (body) body.innerHTML = swapPickHtml(code);
    if (btn) btn.setAttribute('aria-label', `${side === 'from' ? 'Coin you send' : 'Coin you get'}: ${swapLabel(code)}. Change`);
  });
}

// ── Coin picker: one sheet for both sides, grouped by coin, each network with its logo ──

let swapPickerSide = 'from';

function ensureSwapPicker() {
  let modal = document.getElementById('swap-asset-options');
  if (modal) return modal;
  modal = document.createElement('div');
  modal.className = 'asset-picker-modal';
  modal.id = 'swap-asset-options';
  modal.setAttribute('role', 'dialog');
  modal.setAttribute('aria-modal', 'true');
  modal.setAttribute('aria-labelledby', 'swap-picker-title');
  modal.innerHTML = `
    <div class="asset-picker-backdrop" onclick="closeSwapPicker()"></div>
    <div class="asset-picker-sheet">
      <div class="asset-picker-header">
        <button type="button" class="asset-picker-back" onclick="closeSwapPicker()" aria-label="Back">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M15 18l-6-6 6-6"/></svg>
        </button>
        <h3 id="swap-picker-title">Choose a coin</h3>
      </div>
      <div class="asset-picker-search">
        <div class="asset-picker-search-wrap">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#9ca3af" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.35-4.35"/></svg>
          <input type="text" id="swap-asset-search" placeholder="Search coin or network" autocomplete="off" oninput="renderSwapPickerList()" aria-label="Search coin or network">
        </div>
      </div>
      <div class="asset-picker-list" id="swap-asset-list"></div>
    </div>`;
  document.body.appendChild(modal);
  return modal;
}

function renderSwapPickerList() {
  const list = document.getElementById('swap-asset-list');
  if (!list) return;
  const term = (document.getElementById('swap-asset-search')?.value || '').trim().toLowerCase();
  const mine = document.getElementById(`swap-${swapPickerSide}`)?.value;
  const other = document.getElementById(`swap-${swapPickerSide === 'from' ? 'to' : 'from'}`)?.value;
  const otherWord = swapPickerSide === 'from' ? 'You get' : 'You send';
  // You send: coins with at least one pair on offer. You get: what the coin you send can become.
  const offered = swapPickerSide === 'from' ? swapCanSend : (code => code === mine || swapRoutesFor(other).includes(code));
  const assets = (swapConfig?.assets || []).filter(a => offered(a.code) && (!term
    || a.symbol.toLowerCase().includes(term) || a.network.toLowerCase().includes(term) || a.code.includes(term)));
  if (!assets.length) {
    list.innerHTML = '<p class="swap-picker-empty">No coin or network matches that.</p>';
    return;
  }
  const groups = [];
  assets.forEach(a => {
    let g = groups.find(x => x.symbol === a.symbol);
    if (!g) groups.push(g = { symbol: a.symbol, items: [] });
    g.items.push(a);
  });
  list.innerHTML = groups.map(g => `
    <div class="asset-picker-divider">${swapEsc(g.symbol)}</div>
    ${g.items.map(a => {
      const selected = a.code === mine;
      const tag = selected
        ? '<svg class="swap-picker-check" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="20 6 9 17 4 12"/></svg>'
        : (a.code === other ? `<span class="swap-picker-tag">${otherWord}</span>` : '');
      return `
        <button type="button" class="asset-picker-item swap-picker-item${selected ? ' selected' : ''}" onclick="pickSwapAsset('${swapEsc(a.code)}')"${selected ? ' aria-current="true"' : ''}>
          ${swapLogoHtml(a, 'lg')}
          <span class="asset-picker-info">
            <span class="asset-picker-symbol">${swapEsc(a.symbol)}</span>
            <span class="asset-picker-name">${swapEsc(a.network)} network</span>
          </span>
          ${tag}
        </button>`;
    }).join('')}`).join('');
}

function openSwapPicker(side) {
  if (!swapConfig) return;
  swapPickerSide = side === 'to' ? 'to' : 'from';
  if (typeof closeAllDropdowns === 'function') closeAllDropdowns();
  if (typeof pushModalHistory === 'function') pushModalHistory('picker');
  const modal = ensureSwapPicker();
  const title = document.getElementById('swap-picker-title');
  if (title) title.textContent = swapPickerSide === 'from' ? 'Coin you send' : 'Coin you get';
  const search = document.getElementById('swap-asset-search');
  if (search) search.value = '';
  renderSwapPickerList();
  modal.classList.add('open');
  document.body.style.overflow = 'hidden';
  modal.querySelector('.swap-picker-item.selected')?.scrollIntoView({ block: 'center' });
  if (window.innerWidth > 640 && search) setTimeout(() => search.focus(), 50);
}

function closeSwapPicker() {
  if (typeof popModalHistory === 'function') popModalHistory('picker');
  document.getElementById('swap-asset-options')?.classList.remove('open');
  document.body.style.overflow = '';
  document.getElementById(`swap-${swapPickerSide}-btn`)?.focus({ preventScroll: true });
}

// Picking the coin already on the other side swaps them round (onSwapAssetChange).
function pickSwapAsset(code) {
  const input = document.getElementById(`swap-${swapPickerSide}`);
  if (!input || !swapAsset(code)) return;
  const changed = input.value !== code;
  if (changed) {
    const other = document.getElementById(`swap-${swapPickerSide === 'from' ? 'to' : 'from'}`);
    if (other && other.value === code) {
      other.value = input.value;
      input.value = code;
      onSwapAssetChange(null);
    } else {
      input.value = code;
      onSwapAssetChange(swapPickerSide);
    }
  }
  closeSwapPicker();
}

// "9 networks, including TRON, Ethereum, BNB Chain, Solana and Base": the best known, in the order we list them.
function swapNetworksLine(names) {
  if (names.length <= 1) return swapEsc(names[0] ? `On ${names[0]}` : '');
  const shown = names.slice(0, 5);
  const list = shown.length > 1 ? `${shown.slice(0, -1).join(', ')} and ${shown[shown.length - 1]}` : shown[0];
  return swapEsc(names.length > shown.length ? `${names.length} networks, including ${list}` : `On ${list}`);
}

// Swaps aren't open to us yet: the tab stays, with what's coming instead of the form.
function showSwapComingSoon() {
  const box = document.getElementById('form-swap');
  if (!box || !swapConfig) return;
  swapConfig.enabled = false;
  swapConfig.coming_soon = true;
  clearTimeout(swapQuoteTimer);
  const tab = document.getElementById('tab-swap');
  if (tab && !tab.querySelector('.swap-tab-soon')) {
    tab.insertAdjacentHTML('beforeend', '<span class="swap-tab-soon">Soon</span>');
    if (typeof positionTabIndicator === 'function') positionTabIndicator();
  }
  const assets = swapConfig.assets || [];
  const nets = [];
  assets.forEach(a => { if (!nets.some(n => n.network === a.network)) nets.push(a); });
  const coinImg = sym => `<img src="${swapEsc(typeof getAssetLogo === 'function' ? getAssetLogo(sym) : '')}" alt="">`;
  box.innerHTML = `
    <div class="swap-soon">
      <div class="swap-soon-art" aria-hidden="true">
        <span class="swap-soon-coin">${coinImg('USDT')}</span>
        <span class="swap-soon-arrows"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="m16 3 4 4-4 4"/><path d="M20 7H4"/><path d="m8 21-4-4 4-4"/><path d="M4 17h16"/></svg></span>
        <span class="swap-soon-coin">${coinImg('USDC')}</span>
      </div>
      <span class="swap-soon-pill">Coming soon</span>
      <h3 class="swap-soon-title">Swap stablecoins across networks</h3>
      <p class="swap-soon-text">Change USDT for USDC, or move them to another network, sent straight to your own wallet.</p>
      ${nets.length ? `
      <div class="swap-soon-nets">
        <span class="swap-soon-stack">${nets.map(a => `<span class="swap-soon-net" title="${swapEsc(a.network)}"><img src="${swapEsc(typeof getChainLogo === 'function' ? getChainLogo(swapChain(a.code)) : '')}" alt=""></span>`).join('')}</span>
        <p class="swap-soon-nets-text">${swapNetworksLine(nets.map(a => a.network))}</p>
      </div>` : ''}
      <button type="button" class="swap-soon-cta" onclick="switchTab('sell')">Send crypto to your bank instead</button>
    </div>`;
}

function renderSwapForm() {
  const box = document.getElementById('form-swap');
  if (!box || !swapConfig) return;
  const assets = swapConfig.assets || [];
  const from = swapConfig.default?.from || assets.find(a => swapCanSend(a.code))?.code || '';
  const to = swapConfig.default?.to || swapRoutesFor(from)[0] || '';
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
          <input type="hidden" id="swap-from" value="${swapEsc(from)}">
          <div class="custom-select swap-pick-wrap"><button type="button" id="swap-from-btn" class="swap-pick" onclick="openSwapPicker('from')" aria-haspopup="dialog"><span id="swap-from-pick" class="swap-pick-body"></span>${SWAP_CHEVRON}</button></div>
        </div>
      </div>

      <div class="swap-flip-wrap">
        <button type="button" class="swap-flip" onclick="flipSwapAssets()" aria-label="Swap the two coins">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="m7 15 5 5 5-5"/><path d="m7 9 5-5 5 5"/></svg>
        </button>
      </div>

      <div class="input-panel">
        <div class="flex items-center justify-between mb-3">
          <span class="text-sm text-gray-500 font-medium whitespace-nowrap shrink-0">You get about</span>
          <span id="swap-rate" class="swap-rate text-xs text-gray-400 font-medium text-right">${swapConfig.fee_percent}% fee</span>
        </div>
        <div class="swap-row">
          <output id="swap-receive" class="display-input text-2xl sm:text-3xl font-bold text-gray-900 w-full">0.00</output>
          <input type="hidden" id="swap-to" value="${swapEsc(to)}">
          <div class="custom-select swap-pick-wrap"><button type="button" id="swap-to-btn" class="swap-pick" onclick="openSwapPicker('to')" aria-haspopup="dialog"><span id="swap-to-pick" class="swap-pick-body"></span>${SWAP_CHEVRON}</button></div>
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
  paintSwapPicks();
  updateSwapLabels();
}

function onSwapAssetChange(side) {
  const fromEl = document.getElementById('swap-from');
  const toEl = document.getElementById('swap-to');
  // Picking the same coin on both sides swaps them round.
  if (side && fromEl.value === toEl.value) {
    const other = (swapConfig.assets || []).find(a => a.code !== fromEl.value)?.code || '';
    if (side === 'from') toEl.value = other; else fromEl.value = other;
  }
  fixSwapPair();
  paintSwapPicks();
  updateSwapLabels();
  checkSwapWallet();
  scheduleSwapQuote(0);
}

function flipSwapAssets() {
  const fromEl = document.getElementById('swap-from');
  const toEl = document.getElementById('swap-to');
  if (!swapRoutesFor(toEl.value).includes(fromEl.value)) {
    showSwapError(`${swapLabel(toEl.value)} to ${swapLabel(fromEl.value)} isn't available right now.`);
    return;
  }
  const f = fromEl.value;
  fromEl.value = toEl.value;
  toEl.value = f;
  paintSwapPicks();
  updateSwapLabels();
  checkSwapWallet();
  scheduleSwapQuote(0);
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
    if (p.coming_soon) { showSwapComingSoon(); return; }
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
    if (p.coming_soon) { showSwapComingSoon(); return; }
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
      ${swapLogoHtml(swapAsset(s.from.code) || s.from, 'xl')}
      <p class="text-sm text-gray-500 font-medium mt-3">Send exactly</p>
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
        <span>You get about</span><b class="swap-summary-coin">${swapLogoHtml(swapAsset(s.to.code) || s.to, 'sm')}${s.receive_amount != null ? swapFmt(s.receive_amount) : '…'} ${swapEsc(s.to.symbol)} on ${swapEsc(s.to.network)}</b>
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
