// Shared pieces for the payment link and dedicated address forms: a coin logo with its network as a
// small badge, and an inline bank list with logos and a search box, like the main form's. Typing in the
// search only redraws the list, so the keyboard stays open. Classic script; uses getAssetLogo,
// getChainLogo, getBankLogoUrl (core.js) and TOP_BANK_CODES (rates.js). Loaded before paylinks.js.

const CHAIN_NAMES = { tron: 'Tron', solana: 'Solana', bsc: 'BNB Smart Chain', ethereum: 'Ethereum', polygon: 'Polygon', arbitrum: 'Arbitrum', base: 'Base' };
// A word on each network, shown under its name. Plain facts a sender cares about.
const CHAIN_NOTES = { tron: 'Most used for USDT', solana: 'Fast, tiny fees', bsc: 'Low fees', ethereum: 'Higher network fees', polygon: 'Low fees', arbitrum: 'Low fees', base: 'Low fees' };

function chainOf(asset) { return String(asset || '').split(':')[0]; }

function coinLogoHtml(symbol, chain, size = 9) {
  const px = { 7: 'w-7 h-7', 8: 'w-8 h-8', 9: 'w-9 h-9', 10: 'w-10 h-10' }[size] || 'w-9 h-9';
  const badge = size >= 9 ? 'w-4 h-4' : 'w-3.5 h-3.5';
  return `
    <span class="relative inline-flex shrink-0 ${px}">
      <img src="${escapeHtml(getAssetLogo(symbol))}" alt="" class="${px} rounded-full">
      ${chain ? `<img src="${escapeHtml(getChainLogo(chain))}" alt="" class="absolute -bottom-0.5 -right-1 ${badge} rounded-full bg-white ring-2 ring-white dark:ring-slate-900">` : ''}
    </span>`;
}

function bankLogoHtml(bank, size = 'w-8 h-8') {
  const url = typeof getBankLogoUrl === 'function' ? getBankLogoUrl(bank) : '/logos/banks/generic-bank.svg';
  return `
    <span class="${size} shrink-0 rounded-full bg-white border border-gray-100 dark:border-slate-600 flex items-center justify-center overflow-hidden p-0.5">
      <img src="${escapeHtml(url)}" alt="" class="w-full h-full object-contain" onerror="this.src='/logos/banks/generic-bank.svg'">
    </span>`;
}

// ── Bank picker ──

let pickerBanks = null;        // Nigerian banks Switch pays out to, once loaded
let pickerBanksLoading = null;
const bankPickers = {};        // id prefix -> { onPick }

async function loadPickerBanks() {
  if (pickerBanks) return pickerBanks;
  if (!pickerBanksLoading) {
    pickerBanksLoading = fetch(`${API_BASE}/api/institutions?country=NG&currency=NGN&channel=BANK`)
      .then(res => res.json())
      .then(payload => {
        const seen = new Set();
        const top = typeof TOP_BANK_CODES !== 'undefined' ? TOP_BANK_CODES : [];
        pickerBanks = (payload.data || [])
          .filter(b => b && b.code && b.name && !seen.has(b.code) && seen.add(b.code))
          .sort((a, b) => {
            const at = top.indexOf(a.code), bt = top.indexOf(b.code);
            if (at !== -1 || bt !== -1) return (at === -1 ? 99 : at) - (bt === -1 ? 99 : bt);
            return a.name.localeCompare(b.name);
          });
        return pickerBanks;
      })
      .catch(() => { pickerBanksLoading = null; return null; });
  }
  return pickerBanksLoading;
}

// The closed picker shows the chosen bank; tapping it opens the search and the list below it.
function bankPickerHtml(id, selected) {
  const b = selected && selected.code ? selected : null;
  return `
    <div class="rounded-xl border border-gray-200 dark:border-slate-700 bg-white dark:bg-slate-900 overflow-hidden">
      <button type="button" onclick="toggleBankPicker('${id}')" aria-expanded="false" id="${id}-bank-btn"
        class="w-full flex items-center gap-3 px-3 h-14 text-left hover:bg-gray-50 dark:hover:bg-slate-800/60 transition-colors">
        ${b ? `${bankLogoHtml(b)}<span class="flex-1 min-w-0 truncate text-sm font-semibold text-gray-900 dark:text-white">${escapeHtml(b.name)}</span>`
            : `<span class="w-8 h-8 shrink-0 rounded-full bg-gray-100 dark:bg-slate-800 flex items-center justify-center text-gray-400"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 22h18"/><path d="M6 18v-7"/><path d="M10 18v-7"/><path d="M14 18v-7"/><path d="M18 18v-7"/><path d="m12 2 8 5H4z"/></svg></span>
               <span class="flex-1 text-sm text-gray-400">Choose your bank</span>`}
        <svg class="shrink-0 text-gray-400" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.25" stroke-linecap="round" stroke-linejoin="round"><path d="m6 9 6 6 6-6"/></svg>
      </button>
      <div id="${id}-bank-panel" class="hidden border-t border-gray-100 dark:border-slate-800">
        <div class="p-2">
          <input type="search" id="${id}-bank-search" placeholder="Search banks" autocomplete="off" autocorrect="off" autocapitalize="off" spellcheck="false" enterkeyhint="search"
            class="w-full px-3 py-2.5 text-base sm:text-sm rounded-lg border border-gray-200 dark:border-slate-700 bg-gray-50 dark:bg-slate-800 dark:text-white outline-none focus:border-velcro-green"
            oninput="filterBankPicker('${id}', this.value)">
        </div>
        <div id="${id}-bank-list" class="max-h-64 overflow-y-auto overscroll-contain"></div>
      </div>
    </div>`;
}

function initBankPicker(id, onPick) { bankPickers[id] = { onPick }; }

// A payment that was sent but isn't showing: the owner pastes its transaction hash or explorer link, and
// we ask Switch to credit it. The box opens inside the card.
function confirmBoxHtml(idAttr, onFind, onCancel) {
  return `
    <div class="mt-3 rounded-xl border border-gray-200 dark:border-slate-700 p-3">
      <p class="text-xs text-gray-600 dark:text-gray-300">Paste the transaction hash, or the explorer link, from the wallet it was sent from. We'll find the payment and pay it out.</p>
      <input id="${idAttr}" autocomplete="off" autocapitalize="off" autocorrect="off" spellcheck="false" class="login-input mt-2 font-mono" style="font-size: 13px;" placeholder="Transaction hash or link">
      <div class="mt-2 flex gap-2">
        <button type="button" onclick="${onFind}" class="h-9 px-4 rounded-lg bg-velcro-navy dark:bg-velcro-green text-white dark:text-velcro-navy text-xs font-bold disabled:opacity-50">Find my payment</button>
        <button type="button" onclick="${onCancel}" class="h-9 px-4 rounded-lg border border-gray-200 dark:border-slate-700 text-xs font-semibold text-gray-600 dark:text-gray-300">Cancel</button>
      </div>
    </div>`;
}

async function toggleBankPicker(id) {
  const panel = document.getElementById(`${id}-bank-panel`);
  const btn = document.getElementById(`${id}-bank-btn`);
  if (!panel) return;
  const opening = panel.classList.contains('hidden');
  panel.classList.toggle('hidden', !opening);
  if (btn) btn.setAttribute('aria-expanded', opening ? 'true' : 'false');
  if (!opening) return;
  const list = document.getElementById(`${id}-bank-list`);
  const search = document.getElementById(`${id}-bank-search`);
  if (list && !list.dataset.touch) {
    // Dragging the list closes the keyboard so more banks show, as on the main form.
    list.dataset.touch = '1';
    let startY = 0;
    list.addEventListener('touchstart', e => { if (e.touches[0]) startY = e.touches[0].clientY; }, { passive: true });
    list.addEventListener('touchmove', e => {
      if (e.touches[0] && Math.abs(e.touches[0].clientY - startY) > 6 && document.activeElement === search) search.blur();
    }, { passive: true });
  }
  if (list) list.innerHTML = '<p class="px-3 py-4 text-center text-xs text-gray-400">Loading banks…</p>';
  const banks = await loadPickerBanks();
  if (!banks) {
    if (list) list.innerHTML = `<p class="px-3 py-4 text-center text-xs text-red-500">Couldn't load banks. <button type="button" class="underline" onclick="toggleBankPicker('${id}'); toggleBankPicker('${id}')">Try again</button></p>`;
    return;
  }
  filterBankPicker(id, search ? search.value : '');
  if (search && window.matchMedia('(pointer: fine)').matches) search.focus();
}

function filterBankPicker(id, term) {
  const list = document.getElementById(`${id}-bank-list`);
  if (!list || !pickerBanks) return;
  const q = String(term || '').trim().toLowerCase();
  const banks = q ? pickerBanks.filter(b => b.name.toLowerCase().includes(q)) : pickerBanks;
  const top = typeof TOP_BANK_CODES !== 'undefined' ? TOP_BANK_CODES : [];
  const heading = text => `<p class="px-3 pt-2.5 pb-1 text-[10px] font-bold uppercase tracking-wider text-gray-400">${text}</p>`;
  const row = b => `
    <button type="button" onclick="pickBank('${id}', '${escapeHtml(b.code)}')"
      class="w-full flex items-center gap-3 px-3 py-2 text-left hover:bg-gray-50 dark:hover:bg-slate-800 transition-colors">
      ${bankLogoHtml(b, 'w-7 h-7')}
      <span class="flex-1 min-w-0 truncate text-sm text-gray-800 dark:text-gray-200">${escapeHtml(b.name)}</span>
    </button>`;
  if (!banks.length) {
    list.innerHTML = '<p class="px-3 py-4 text-center text-xs text-gray-400">No bank matches that.</p>';
    return;
  }
  if (q) {
    list.innerHTML = banks.map(row).join('');
  } else {
    const popular = banks.filter(b => top.includes(b.code));
    const rest = banks.filter(b => !top.includes(b.code));
    list.innerHTML = (popular.length ? heading('Popular') + popular.map(row).join('') + heading('All banks') : '') + rest.map(row).join('');
  }
  list.scrollTop = 0;
}

function pickBank(id, code) {
  const bank = (pickerBanks || []).find(b => b.code === code);
  const picker = bankPickers[id];
  if (bank && picker) picker.onPick(bank);
}
