// Velcro Convert — Shared state, theme, number formatting, asset/chain logos and asset lists.
// Classic script sharing globals with the other files in /js; load order is set in index.html.

// Dark mode toggle
function toggleDarkMode() {
  const html = document.documentElement;
  const isDark = html.classList.toggle('dark');
  localStorage.setItem('velcro-theme', isDark ? 'dark' : 'light');
  updateDarkModeIcon();
}
function updateDarkModeIcon() {
  const btn = document.getElementById('dark-mode-toggle');
  if (!btn) return;
  const isDark = document.documentElement.classList.contains('dark');
  btn.title = isDark ? 'Switch to light mode' : 'Switch to dark mode';
  document.getElementById('menu-dark-switch')?.setAttribute('aria-checked', String(isDark));
  btn.innerHTML = isDark
    ? '<svg class="w-5 h-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="5"/><path d="M12 1v2M12 21v2M4.22 4.22l1.42 1.42M18.36 18.36l1.42 1.42M1 12h2M21 12h2M4.22 19.78l1.42-1.42M18.36 5.64l1.42-1.42"/></svg>'
    : '<svg class="w-5 h-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3a6 6 0 0 0 9 9 9 9 0 1 1-9-9Z"/></svg>';
}
document.addEventListener('DOMContentLoaded', updateDarkModeIcon);

var API_BASE = '';
var currentCountry = 'NG';
var currentCurrency = 'NGN';
var currentRate = { sell: 0, buy: 0, sellDirect: 0, buyDirect: 0, paj: 0, pajOfframp: 0, pajOnramp: 0 };
var currentSwitchAsset = '';
var currentSellAsset = '';
var currentBuyAsset = '';
var currentProvider = 'switch'; // provider of the visible tab: 'switch', 'paj' or 'hostfi'
// Buy and sell each remember their own provider, so loading or using one tab never changes the other.
var sellProvider = 'switch';
var buyProvider = 'switch';
var currentSellNetwork = '';
var currentBuyNetwork = '';
var currentBankCode = '';
var currentBankSwitchCode = '';
var currentBankPajId = '';
var countryRequirements = {};
var currentReference = '';
var statusPollInterval = null;
var activePollReference = null;
var activePollType = null; // 'standard' or 'paj'
var activePollTxType = 'buy'; // 'buy' or 'sell'
var activePollUrl = null; // status URL of the running poll, reused when the tab comes back
var pollCount = 0;
var isPollingPaused = false;
var currentTxDetails = {}; // Stores details for success modal
let BUY_MAX_LIMIT = 1000000; // Maximum buy amount per transaction (fetched from /api/settings)
let SELL_MIN_LIMIT = 1; // Minimum sell amount per transaction (fetched from /api/settings)
let SELL_MAX_LIMIT = 10000; // Maximum sell amount per transaction (fetched from /api/settings)
let currentFee = 0.5; // Platform fee percentage (fetched from /api/settings)
let currentPajFee = 0.5; // PAJ fee percentage (fetched from /api/settings or /api/paj/rate)
let currentPajMargin = 0.0; // PAJ rate margin
// Switch/PAJ coins switched off in admin ("side:provider:SYM"), from /api/settings.
let routesOff = [];
let switchBanks = [];
let pajBanks = [];
var rateFetchedAt = null;
var rateExpiryInterval = null;
const RATE_EXPIRY_SECONDS = 300; // 5 minutes
var currentSellInputMode = 'USD'; // 'USD' or 'ASSET'
let switchAssetsData = null; // Dynamically fetched from Switch API
// HostFi sells: coins switched on in admin, keyed by symbol (networks, naira and USD price per coin).
let hostfiAssets = {};
// HostFi buys: coins switched on in admin, keyed by symbol (send networks with fees, coins per naira).
let hostfiBuyAssets = {};
let currentBuyHostfiNet = ''; // HostFi network code of the selected buy network (SOL, ERC20, BASE…)
let hostfiFee = 0.5;
let sellTimerMinutes = { default: 60 };
let currentSellChain = ''; // chain slug of the selected HostFi network (bitcoin, ethereum, tron…)
let currentBankName = '';

function safeLucideInit() {
  if (typeof lucide !== 'undefined' && lucide.createIcons) {
    lucide.createIcons();
  }
}

function getChainLogo(chain) {
  const known = {
    solana: '/logos/solana.png', ethereum: '/logos/ethereum.png', bsc: '/logos/bsc.png',
    polygon: '/logos/polygon.png', arbitrum: '/logos/arbitrum.png', base: '/logos/base.png',
    tron: '/logos/tron.png', optimism: '/logos/optimism.png', avalanche: '/logos/avalanche.png',
    gnosis: '/logos/gnosis.png', monad: '/logos/monad.png', plasma: '/logos/plasma.png',
    celo: '/logos/celo.png', sonic: '/logos/sonic.png', linea: '/logos/linea.png',
    mantle: '/logos/mantle.png', hyperevm: '/logos/hyperevm.png', berachain: '/logos/berachain.png',
    bitcoin: '/logos/bitcoin.png', sui: '/logos/sui.png'
  };
  if (known[chain]) return known[chain];
  const initial = chain.charAt(0).toUpperCase();
  return `data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='24' height='24' viewBox='0 0 24 24'%3E%3Ccircle cx='12' cy='12' r='12' fill='%23A8CF45'/%3E%3Ctext x='12' y='16' text-anchor='middle' fill='white' font-size='12' font-weight='bold' font-family='sans-serif'%3E${initial}%3C/text%3E%3C/svg%3E`;
}

function getAssetLogo(symbol) {
  const known = {
    USDT: '/logos/usdt.png', USDC: '/logos/usdc.png', CNGN: '/logos/cngn.png?v=2',
    BTC: '/logos/bitcoin.png', ETH: '/logos/ethereum.png',
    SOL: '/logos/solana.png', JUP: '/logos/jup.png',
    BONK: 'https://assets.coingecko.com/coins/images/28600/small/bonk.jpg',
    WIF: 'https://assets.coingecko.com/coins/images/33566/small/dogwifhat.jpg',
    PYTH: 'https://assets.coingecko.com/coins/images/31924/small/pyth.png',
    USDG: '/logos/usdg.png'
  };
  if (known[symbol]) return known[symbol];
  const initial = symbol.charAt(0).toUpperCase();
  return `data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='24' height='24' viewBox='0 0 24 24'%3E%3Ccircle cx='12' cy='12' r='12' fill='%23007BFF'/%3E%3Ctext x='12' y='16' text-anchor='middle' fill='white' font-size='11' font-weight='bold' font-family='sans-serif'%3E${initial}%3C/text%3E%3C/svg%3E`;
}

const BANK_LOGO_MAP = {
  // 3-digit NIP codes
  '058': '/logos/banks/guaranty-trust-bank.png',
  '044': '/logos/banks/access-bank.png',
  '063': '/logos/banks/access-bank-diamond.png',
  '057': '/logos/banks/zenith-bank.png',
  '011': '/logos/banks/first-bank-of-nigeria.png',
  '033': '/logos/banks/united-bank-for-africa.png',
  '070': '/logos/banks/fidelity-bank.png',
  '214': '/logos/banks/first-city-monument-bank.png',
  '221': '/logos/banks/stanbic-ibtc-bank.png',
  '232': '/logos/banks/sterling-bank.png',
  '032': '/logos/banks/union-bank-of-nigeria.png',
  '215': '/logos/banks/unity-bank.png',
  '035': '/logos/banks/wema-bank.png',
  '035A': '/logos/banks/alat-by-wema.png',
  '076': '/logos/banks/polaris-bank.png',
  '050': '/logos/banks/ecobank-nigeria.png',
  '082': '/logos/banks/keystone-bank.png',
  '030': '/logos/banks/generic-bank.svg',
  '101': '/logos/banks/providus-bank.png',
  '102': '/logos/banks/titan-trust-bank.png',
  '103': '/logos/banks/globus-bank.png',
  '104': '/logos/banks/parallex-bank.png',
  '105': '/logos/banks/premiumtrust-bank.png',
  '100': '/logos/banks/suntrust-bank.png',
  '068': '/logos/banks/standard-chartered-bank.png',
  '023': '/logos/banks/citibank-nigeria.png',
  '301': '/logos/banks/jaiz-bank.png',
  '302': '/logos/banks/taj-bank.png',
  '303': '/logos/banks/lotus-bank.png',
  // 6-digit NIP & fintech codes
  '000013': '/logos/banks/guaranty-trust-bank.png',
  '000014': '/logos/banks/access-bank.png',
  '000015': '/logos/banks/zenith-bank.png',
  '000016': '/logos/banks/first-bank-of-nigeria.png',
  '000004': '/logos/banks/united-bank-for-africa.png',
  '000007': '/logos/banks/fidelity-bank.png',
  '000003': '/logos/banks/first-city-monument-bank.png',
  '000012': '/logos/banks/stanbic-ibtc-bank.png',
  '000001': '/logos/banks/sterling-bank.png',
  '000018': '/logos/banks/union-bank-of-nigeria.png',
  '000011': '/logos/banks/unity-bank.png',
  '000017': '/logos/banks/wema-bank.png',
  '000008': '/logos/banks/polaris-bank.png',
  '000010': '/logos/banks/ecobank-nigeria.png',
  '000023': '/logos/banks/providus-bank.png',
  '000026': '/logos/banks/taj-bank.png',
  '000027': '/logos/banks/globus-bank.png',
  '000029': '/logos/banks/lotus-bank.png',
  '000031': '/logos/banks/premiumtrust-bank.png',
  '000006': '/logos/banks/jaiz-bank.png',
  '000021': '/logos/banks/standard-chartered-bank.png',
  '100004': '/logos/banks/paycom.png',
  '999992': '/logos/banks/paycom.png',
  '100033': '/logos/banks/palmpay.png',
  '999991': '/logos/banks/palmpay.png',
  '090267': '/logos/banks/kuda-bank.png',
  '50211': '/logos/banks/kuda-bank.png',
  '090405': '/logos/banks/moniepoint-mfb-ng.png',
  '50515': '/logos/banks/moniepoint-mfb-ng.png',
  '090110': '/logos/banks/vfd.png',
  '090701': '/logos/banks/carbon.png',
  '090551': '/logos/banks/fairmoney-microfinance-bank.png',
};

function getBankLogoUrl(bank) {
  if (!bank) return '/logos/banks/generic-bank.svg';
  let code = '';
  let name = '';
  if (typeof bank === 'string') {
    if (/^\d+$/.test(bank.trim())) code = bank.trim();
    else name = bank.toLowerCase();
  } else if (typeof bank === 'object') {
    code = String(bank.code || bank.switchCode || bank.pajId || bank.id || '').trim();
    name = String(bank.name || '').toLowerCase();
  }

  if (code && BANK_LOGO_MAP[code]) return BANK_LOGO_MAP[code];

  if (name || code) {
    // Mobile Money & Regional Africa Networks
    if (name.includes('mtn') || code === 'MTN') return '/logos/banks/mtn.svg';
    if (name.includes('vodafone') || name.includes('telecel') || code === 'VODAFONE') return '/logos/banks/vodafone.svg';
    if (name.includes('airtel') || code === 'AIRTEL') return '/logos/banks/airtel.svg';
    if (name.includes('mpesa') || name.includes('m-pesa') || name.includes('safaricom') || code === 'MPESA') return '/logos/banks/mpesa.svg';
    if (name.includes('orange') || code === 'ORANGE') return '/logos/banks/orange-money.svg';
    if (name.includes('wave') || code === 'WAVE') return '/logos/banks/wave.svg';
    if (name.includes('moov') || code === 'MOOV') return '/logos/banks/moov.svg';
    if (name.includes('capitec') || code === '2766') return '/logos/banks/capitec.svg';
    if (name.includes('fnb') || name.includes('first national') || code === '2762') return '/logos/banks/fnb.svg';
    if (name.includes('standard bank') || code === '2763') return '/logos/banks/standard-bank.svg';
    if (name.includes('nedbank') || code === '2764') return '/logos/banks/nedbank.svg';
    if (name.includes('absa') || code === '2761' || code === '03') return '/logos/banks/absa.svg';
    if (name.includes('equity') || code === '68') return '/logos/banks/equity-bank.svg';
    if (name.includes('kcb') || name.includes('kenya commercial') || code === '01') return '/logos/banks/kcb.svg';
    if (name.includes('co-op') || name.includes('cooperative') || code === '11') return '/logos/banks/coop-bank.svg';

    // Nigerian Banks
    if (name.includes('guaranty') || name.includes('gtbank') || name.includes('gtb')) return '/logos/banks/guaranty-trust-bank.png';
    if (name.includes('access')) return name.includes('diamond') ? '/logos/banks/access-bank-diamond.png' : '/logos/banks/access-bank.png';
    if (name.includes('zenith')) return '/logos/banks/zenith-bank.png';
    if (name.includes('first bank') || name.includes('firstbank') || name.includes('fbn')) return '/logos/banks/first-bank-of-nigeria.png';
    if (name.includes('united bank') || name.includes('uba')) return '/logos/banks/united-bank-for-africa.png';
    if (name.includes('opay') || name.includes('paycom')) return '/logos/banks/paycom.png';
    if (name.includes('palmpay')) return '/logos/banks/palmpay.png';
    if (name.includes('kuda')) return '/logos/banks/kuda-bank.png';
    if (name.includes('moniepoint')) return '/logos/banks/moniepoint-mfb-ng.png';
    if (name.includes('fidelity')) return '/logos/banks/fidelity-bank.png';
    if (name.includes('first city') || name.includes('fcmb')) return '/logos/banks/first-city-monument-bank.png';
    if (name.includes('stanbic')) return '/logos/banks/stanbic-ibtc-bank.png';
    if (name.includes('sterling')) return '/logos/banks/sterling-bank.png';
    if (name.includes('union bank') || name.includes('union')) return '/logos/banks/union-bank-of-nigeria.png';
    if (name.includes('unity')) return '/logos/banks/unity-bank.png';
    if (name.includes('alat')) return '/logos/banks/alat-by-wema.png';
    if (name.includes('wema')) return '/logos/banks/wema-bank.png';
    if (name.includes('polaris')) return '/logos/banks/polaris-bank.png';
    if (name.includes('ecobank')) return '/logos/banks/ecobank-nigeria.png';
    if (name.includes('keystone')) return '/logos/banks/keystone-bank.png';
    if (name.includes('vfd')) return '/logos/banks/vfd.png';
    if (name.includes('carbon')) return '/logos/banks/carbon.png';
    if (name.includes('fairmoney')) return '/logos/banks/fairmoney-microfinance-bank.png';
    if (name.includes('jaiz')) return '/logos/banks/jaiz-bank.png';
    if (name.includes('taj')) return '/logos/banks/taj-bank.png';
    if (name.includes('lotus')) return '/logos/banks/lotus-bank.png';
    if (name.includes('providus')) return '/logos/banks/providus-bank.png';
    if (name.includes('titan')) return '/logos/banks/titan-trust-bank.png';
    if (name.includes('premium')) return '/logos/banks/premiumtrust-bank.png';
    if (name.includes('standard chartered')) return '/logos/banks/standard-chartered-bank.png';
    if (name.includes('citibank') || name.includes('citi')) return '/logos/banks/citibank-nigeria.png';
    if (name.includes('globus')) return '/logos/banks/globus-bank.png';
    if (name.includes('parallex')) return '/logos/banks/parallex-bank.png';
    if (name.includes('suntrust')) return '/logos/banks/suntrust-bank.png';
    if (name.includes('heritage')) return '/logos/banks/generic-bank.svg';
  }

  return '/logos/banks/generic-bank.svg';
}

const ASSET_PRIORITY = ['USDT', 'USDC'];
const CHAIN_PRIORITY = ['solana', 'ethereum', 'bsc', 'base', 'arbitrum', 'tron', 'polygon'];

function sortAssets(symbols) {
  return symbols.slice().sort((a, b) => {
    const aIdx = ASSET_PRIORITY.indexOf(a);
    const bIdx = ASSET_PRIORITY.indexOf(b);
    if (aIdx !== -1 && bIdx !== -1) return aIdx - bIdx;
    if (aIdx !== -1) return -1;
    if (bIdx !== -1) return 1;
    return a.localeCompare(b);
  });
}

function sortChains(chains) {
  return chains.slice().sort((a, b) => {
    const aIdx = CHAIN_PRIORITY.indexOf(a);
    const bIdx = CHAIN_PRIORITY.indexOf(b);
    if (aIdx !== -1 && bIdx !== -1) return aIdx - bIdx;
    if (aIdx !== -1) return -1;
    if (bIdx !== -1) return 1;
    return a.localeCompare(b);
  });
}

function fmtNum(str, decimals) {
  if (!str && str !== 0) return '';
  let clean = String(str).replace(/[^0-9.]/g, '');
  if (clean === '' || clean === '.') return '';
  const parts = clean.split('.');
  if (parts.length > 2) clean = parts[0] + '.' + parts.slice(1).join('');
  const [intPart, decPart] = clean.split('.');
  let result = intPart.replace(/\B(?=(\d{3})+(?!\d))/g, ',');
  if (decPart !== undefined && decimals > 0) {
    result += '.' + decPart.slice(0, decimals);
  }
  return result;
}

function handleAmountInput(el, decimals) {
  const oldVal = el.value;
  const cursor = el.selectionStart;
  const beforeCursor = oldVal.slice(0, cursor);
  const digitsBeforeCursor = beforeCursor.replace(/[^0-9]/g, '').length;
  const newVal = fmtNum(oldVal, decimals);
  if (newVal !== oldVal) {
    el.value = newVal;
    let newCursor = 0;
    let digitCount = 0;
    for (let i = 0; i < newVal.length; i++) {
      if (/\d/.test(newVal[i])) digitCount++;
      if (digitCount >= digitsBeforeCursor) {
        newCursor = i + 1;
        break;
      }
    }
    el.setSelectionRange(newCursor, newCursor);
  }
}

function getNum(id) {
  const val = document.getElementById(id)?.value || '';
  return parseFloat(val.replace(/,/g, '')) || 0;
}

function setFmt(id, num, decimals) {
  const el = document.getElementById(id);
  if (!el) return;
  // Zero shows the placeholder, so an empty form never looks like a real quote.
  if (num === '' || num === null || num === undefined || Number.isNaN(num) || Number(num) === 0) {
    el.value = '';
    return;
  }
  el.value = fmtNum(num.toFixed(decimals), decimals);
}

// First argument that is a fiat currency code, else NGN. Order data can carry the coin (USDT)
// in a "currency" field, which must never be used to label a naira amount.
const FIAT_CODES = ['NGN', 'GHS', 'KES', 'ZAR', 'XOF', 'XAF', 'EGP', 'MAD', 'UGX', 'TZS', 'RWF', 'CDF', 'ETB', 'GMD', 'GNF', 'LRD', 'MWK', 'SLE', 'ZMW', 'USD', 'EUR', 'GBP'];
function pickFiatCurrency(...candidates) {
  for (const c of candidates) {
    const code = String(c || '').toUpperCase().trim();
    if (FIAT_CODES.includes(code)) return code;
  }
  return 'NGN';
}

// Switch sends chain names in capitals ("SOLANA"); show them the way people write them.
const CHAIN_LABELS = { bsc: 'BNB Smart Chain', hyperevm: 'HyperEVM' };
function prettyChainName(key, name) {
  if (CHAIN_LABELS[key]) return CHAIN_LABELS[key];
  const label = String(name || key || '');
  if (label !== label.toUpperCase()) return label;
  return label.toLowerCase().split(' ').map(w => w.charAt(0).toUpperCase() + w.slice(1)).join(' ');
}

async function loadSwitchAssets() {
  try {
    const res = await fetch(`${API_BASE}/api/assets`);
    if (res.ok) {
      const json = await res.json();
      if (json.success) {
        switchAssetsData = json.data;
        Object.entries(switchAssetsData.blockchains || {}).forEach(([key, chain]) => {
          if (chain) chain.name = prettyChainName(key, chain.name);
        });
      }
    }
  } catch (e) {
    console.error('Failed to load Switch assets:', e);
  } finally {
    // Always render lists, even if Switch data is missing (Paj assets are static/internal)
    renderSellAssetList();
    renderBuyAssetList();
    setDefaults();
  }
}

// History rows are rendered via innerHTML and inline onclick='...'. Anyone can create an order
// under any email, so strip characters that could break out of HTML/JS before rendering.
function scrub(v) {
  if (typeof v === 'string') return v.replace(/[<>"'`\\]/g, '');
  if (Array.isArray(v)) return v.map(scrub);
  if (v && typeof v === 'object') {
    const out = {};
    for (const k in v) out[k] = scrub(v[k]);
    return out;
  }
  return v;
}

function escapeHtml(str) {
  if (!str) return '';
  return String(str)
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#039;');
}

// PAJ's Solana tokens, in list order.
const PAJ_TOKENS = [
  ['SOL', 'Solana', '/logos/solana.png'],
  ['USDG', 'Global Dollar', '/logos/usdg.png'],
  ['USDT', 'Tether USD', '/logos/usdt.png'],
  ['USDC', 'USD Coin', '/logos/usdc.png'],
  ['JUP', 'Jupiter', '/logos/jup.png'],
  ['BONK', 'Bonk', 'https://assets.coingecko.com/coins/images/28600/small/bonk.jpg'],
  ['WIF', 'dogwifhat', 'https://assets.coingecko.com/coins/images/33566/small/dogwifhat.jpg'],
  ['PYTH', 'Pyth Network', 'https://assets.coingecko.com/coins/images/31924/small/pyth.png'],
];
const COIN_NAMES = { BTC: 'Bitcoin', ETH: 'Ethereum', SOL: 'Solana', USDT: 'Tether USD', USDC: 'USD Coin' };

// HostFi and PAJ only take and pay out naira, so outside Nigeria only Switch's coins are offered.
const NAIRA_ONLY_PROVIDERS = ['hostfi', 'paj'];

// Admin switches: a Switch or PAJ coin listed in routesOff (e.g. "buy:paj:USDT") is hidden.
function routeOn(side, provider, symbol) {
  if (NAIRA_ONLY_PROVIDERS.includes(provider) && typeof currentCountry !== 'undefined' && currentCountry && currentCountry !== 'NG') {
    return false;
  }
  return !routesOff.includes(`${side}:${provider}:${String(symbol).toUpperCase()}`);
}

function assetPickerItem(side, symbol, name, logo, provider) {
  const fn = side === 'sell' ? 'selectSellAsset' : 'selectBuyAsset';
  const sym = escapeHtml(symbol);
  const safeName = escapeHtml(name);
  return `<div class="asset-picker-item" data-symbol="${sym}" data-name="${safeName}" onclick="${fn}('${sym}', '${logo}', '${safeName}', '${provider}')">
          <img src="${logo}" class="asset-picker-logo" alt="${sym}">
          <div class="asset-picker-info">
            <div class="asset-picker-symbol">${sym}</div>
            <div class="asset-picker-name">${safeName}</div>
          </div>
        </div>`;
}

// One coin list per side. A coin HostFi handles is shown once, as a HostFi item, and dropped
// from Switch/PAJ; anything switched off in admin is left out.
function renderAssetList(side) {
  const container = document.getElementById(`${side}-asset-list`);
  if (!container) return;
  const hostfi = side === 'sell' ? hostfiAssets : hostfiBuyAssets;
  const viaHostfi = sym => Object.prototype.hasOwnProperty.call(hostfi, sym) && routeOn(side, 'hostfi', sym);
  const hostfiItems = ['USDT', 'USDC', 'BTC', 'ETH', 'SOL'].filter(viaHostfi).map(sym => {
    const a = hostfi[sym];
    return assetPickerItem(side, sym, a.name && a.name !== sym ? a.name : (COIN_NAMES[sym] || sym), getAssetLogo(sym), 'hostfi');
  }).join('');
  const switchList = switchAssetsData ? (switchAssetsData[side === 'sell' ? 'offramp' : 'onramp'] || {}) : {};
  const switchItems = sortAssets(Object.keys(switchList))
    .filter(sym => !viaHostfi(sym) && routeOn(side, 'switch', sym))
    .map(sym => assetPickerItem(side, sym, switchList[sym].name || sym, getAssetLogo(sym), 'switch')).join('');
  const pajItems = PAJ_TOKENS.filter(([sym]) => !viaHostfi(sym) && routeOn(side, 'paj', sym))
    .map(([sym, name, logo]) => assetPickerItem(side, sym, name, logo, 'paj')).join('');
  container.innerHTML = hostfiItems + switchItems + (pajItems ? `<div class="asset-picker-divider">SOLANA</div>${pajItems}` : '');
}

function isAssetAvailable(side, symbol) {
  if (!symbol) return false;
  const sym = String(symbol).toUpperCase();
  const hostfi = side === 'sell' ? hostfiAssets : hostfiBuyAssets;
  if (Object.prototype.hasOwnProperty.call(hostfi, sym) && routeOn(side, 'hostfi', sym)) return true;
  const switchList = switchAssetsData ? (switchAssetsData[side === 'sell' ? 'offramp' : 'onramp'] || {}) : {};
  if (Object.prototype.hasOwnProperty.call(switchList, sym) && routeOn(side, 'switch', sym)) return true;
  if (PAJ_TOKENS.some(([s]) => s === sym) && routeOn(side, 'paj', sym)) return true;
  return false;
}

function ensureActiveAssetsSelected() {
  if (currentSellAsset && !isAssetAvailable('sell', currentSellAsset)) {
    const fallback = ['USDT', 'USDC', 'SOL'].find(s => isAssetAvailable('sell', s));
    if (fallback && typeof selectSellAsset === 'function') {
      const prov = (hostfiAssets && hostfiAssets[fallback] && routeOn('sell', 'hostfi', fallback)) ? 'hostfi' : 'switch';
      selectSellAsset(fallback, getAssetLogo(fallback), COIN_NAMES[fallback] || fallback, prov);
    }
  }
  if (currentBuyAsset && !isAssetAvailable('buy', currentBuyAsset)) {
    const fallback = ['USDT', 'USDC', 'SOL'].find(s => isAssetAvailable('buy', s));
    if (fallback && typeof selectBuyAsset === 'function') {
      const prov = (hostfiBuyAssets && hostfiBuyAssets[fallback] && routeOn('buy', 'hostfi', fallback)) ? 'hostfi' : 'switch';
      selectBuyAsset(fallback, getAssetLogo(fallback), COIN_NAMES[fallback] || fallback, prov);
    }
  }
}

function renderSellAssetList() { renderAssetList('sell'); }
function renderBuyAssetList() { renderAssetList('buy'); }

function renderSellNetworks(symbol) {
  if (!symbol) return;
  const container = document.getElementById('sell-network-options');
  if (!container) return;
  const asset = (switchAssetsData && switchAssetsData.offramp) ? switchAssetsData.offramp[symbol] : null;
  const headerHtml = `
    <div class="dropdown-header flex items-center justify-between p-3 border-b border-gray-100 dark:border-slate-800 sm:hidden shrink-0 bg-white dark:bg-slate-900">
      <span class="text-sm font-bold text-gray-900 dark:text-white px-1">Select Blockchain Network</span>
      <button onclick="closeAllDropdowns()" class="p-1.5 hover:bg-gray-100 dark:hover:bg-slate-800 rounded-full text-gray-500 dark:text-gray-400">
        <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg>
      </button>
    </div>
  `;
  let optionsHtml = '';
  if (!asset) {
    optionsHtml = '<div class="custom-option selected" data-network="solana" data-logo="/logos/solana.png" data-name="Solana"><img src="/logos/solana.png" class="w-6 h-6" alt="Solana"><span class="font-medium">Solana (Native)</span></div>';
  } else {
    optionsHtml = sortChains(asset.chains).map(chain => {
      const bc = (switchAssetsData && switchAssetsData.blockchains) ? switchAssetsData.blockchains[chain] : null;
      const logo = getChainLogo(chain);
      const name = bc ? bc.name : chain.charAt(0).toUpperCase() + chain.slice(1);
      return `<div class="custom-option" data-network="${chain}" data-logo="${logo}" data-name="${name}"><img src="${logo}" class="w-6 h-6" alt="${name}"><span class="font-medium">${name}</span></div>`;
    }).join('');
  }
  container.innerHTML = headerHtml + `<div class="flex-1 overflow-y-auto min-h-0 -webkit-overflow-scrolling-touch">${optionsHtml}</div>`;
}

function renderBuyNetworks(symbol) {
  if (!symbol) return;
  const container = document.getElementById('buy-network-options');
  if (!container) return;
  const asset = (switchAssetsData && switchAssetsData.onramp) ? switchAssetsData.onramp[symbol] : null;
  const headerHtml = `
    <div class="dropdown-header flex items-center justify-between p-3 border-b border-gray-100 dark:border-slate-800 sm:hidden shrink-0 bg-white dark:bg-slate-900">
      <span class="text-sm font-bold text-gray-900 dark:text-white px-1">Select Blockchain Network</span>
      <button onclick="closeAllDropdowns()" class="p-1.5 hover:bg-gray-100 dark:hover:bg-slate-800 rounded-full text-gray-500 dark:text-gray-400">
        <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg>
      </button>
    </div>
  `;
  let optionsHtml = '';
  if (!asset) {
    optionsHtml = '<div class="custom-option selected" data-network="solana" data-logo="/logos/solana.png" data-name="Solana"><img src="/logos/solana.png" class="w-6 h-6" alt="Solana"><span class="font-medium">Solana (Native)</span></div>';
  } else {
    optionsHtml = sortChains(asset.chains).map(chain => {
      const bc = (switchAssetsData && switchAssetsData.blockchains) ? switchAssetsData.blockchains[chain] : null;
      const logo = getChainLogo(chain);
      const name = bc ? bc.name : chain.charAt(0).toUpperCase() + chain.slice(1);
      return `<div class="custom-option" data-network="${chain}" data-logo="${logo}" data-name="${name}"><img src="${logo}" class="w-6 h-6" alt="${name}"><span class="font-medium">${name}</span></div>`;
    }).join('');
  }
  container.innerHTML = headerHtml + `<div class="flex-1 overflow-y-auto min-h-0 -webkit-overflow-scrolling-touch">${optionsHtml}</div>`;
}

async function setDefaults() {
  // Force everything closed on startup
  closeAllDropdowns();
  try {
    const offramp = switchAssetsData ? switchAssetsData.offramp : null;
    const onramp = switchAssetsData ? switchAssetsData.onramp : null;

    // Sell defaults: prefer USDT on Solana, fallback to first available
    if (offramp && Object.keys(offramp).length > 0 && !currentSellAsset) {
      const sellSym = offramp['USDT'] ? 'USDT' : Object.keys(offramp)[0];
      const sellAsset = offramp[sellSym];
      const sellChain = sellAsset.chains.includes('solana') ? 'solana' : sellAsset.chains[0];
      const sellLogo = getAssetLogo(sellSym);
      const chainLogo = getChainLogo(sellChain);
      const chainName = switchAssetsData.blockchains[sellChain]?.name || sellChain.charAt(0).toUpperCase() + sellChain.slice(1);

      currentSellAsset = sellSym;
      currentSellNetwork = sellChain;
      document.getElementById('sell-asset-display').innerHTML = `<img src="${sellLogo}" class="w-6 h-6 shrink-0" alt="${sellSym}"><span class="font-bold text-sm sm:text-base whitespace-nowrap">${sellSym}</span><span class="text-gray-400 text-xs hidden sm:inline ml-1 whitespace-nowrap">${sellAsset.name}</span>`;
      document.getElementById('sell-currency-prefix').innerHTML = sellSym === 'CNGN' ? '₦' : '$';
      document.getElementById('sell-asset-name').textContent = sellSym;
      document.getElementById('sell-confirm-asset').textContent = sellSym;
      document.getElementById('sell-confirm-asset-img').src = sellLogo;
      document.getElementById('sell-network-wrap').classList.remove('opacity-50', 'pointer-events-none');
      document.getElementById('sell-network-display').innerHTML = `<img src="${chainLogo}" class="w-6 h-6 shrink-0" alt="${chainName}"><span class="font-semibold whitespace-nowrap">${chainName}</span>`;
      document.getElementById('sell-network-name').textContent = chainName;
      document.getElementById('sell-confirm-network-img').src = chainLogo;
      document.getElementById('sell-amount-step').classList.remove('opacity-50', 'pointer-events-none');
      renderSellNetworks(sellSym);

      document.querySelectorAll('#sell-asset-list .asset-picker-item').forEach(o => {
        if (o.dataset.symbol === sellSym) o.classList.add('selected');
      });
      document.querySelectorAll('#sell-network-options .custom-option').forEach(o => {
        if (o.textContent.includes(chainName)) o.classList.add('selected');
      });
    }

    // Buy defaults: prefer USDT on Solana via Switch, fallback to PAJ SOL if Switch is down
    if (currentBuyAsset) {
      // The user already picked a coin while the asset list was loading; keep it.
    } else if (onramp && Object.keys(onramp).length > 0) {
      const buySym = onramp['USDT'] ? 'USDT' : Object.keys(onramp)[0];
      const buyAsset = onramp[buySym];
      const buyChain = buyAsset.chains.includes('solana') ? 'solana' : buyAsset.chains[0];
      const buyLogo = getAssetLogo(buySym);
      const chainLogo = getChainLogo(buyChain);
      const chainName = switchAssetsData.blockchains[buyChain]?.name || buyChain.charAt(0).toUpperCase() + buyChain.slice(1);

      currentBuyAsset = buySym;
      currentBuyNetwork = buyChain;
      buyProvider = 'switch';
      document.getElementById('buy-asset-display').innerHTML = `<img src="${buyLogo}" class="w-6 h-6 shrink-0" alt="${buySym}"><span class="font-bold text-sm sm:text-base whitespace-nowrap">${buySym}</span><span class="text-gray-400 text-xs hidden sm:inline ml-1 whitespace-nowrap">${buyAsset.name}</span>`;
      document.getElementById('buy-amount-label').textContent = buySym;
      document.getElementById('buy-confirm-asset').textContent = buySym;
      document.getElementById('buy-confirm-asset-img').src = buyLogo;
      document.getElementById('buy-network-wrap').classList.remove('opacity-50', 'pointer-events-none');
      const netCol = document.getElementById('buy-network-col');
      if (netCol) netCol.style.display = '';
      document.getElementById('buy-network-display').innerHTML = `<img src="${chainLogo}" class="w-6 h-6 shrink-0" alt="${chainName}"><span class="font-semibold whitespace-nowrap">${chainName}</span>`;
      document.getElementById('buy-confirm-network').textContent = chainName;
      document.getElementById('buy-confirm-network-img').src = chainLogo;
      document.getElementById('buy-amount-step').classList.remove('opacity-50', 'pointer-events-none');
      renderBuyNetworks(buySym);

      document.querySelectorAll('#buy-asset-list .asset-picker-item').forEach(o => {
        if (o.dataset.symbol === buySym) o.classList.add('selected');
      });
      document.querySelectorAll('#buy-network-options .custom-option').forEach(o => {
        if (o.textContent.includes(chainName)) o.classList.add('selected');
      });
    } else {
      // Fallback to PAJ SOL if Switch is down
      const buySym = 'SOL';
      const buyLogo = '/logos/solana.png';
      currentBuyAsset = buySym;
      currentBuyNetwork = 'solana';
      buyProvider = 'paj';
      document.getElementById('buy-asset-display').innerHTML = `<img src="${buyLogo}" class="w-6 h-6 shrink-0" alt="${buySym}"><span class="font-bold text-sm sm:text-base whitespace-nowrap">${buySym}</span><span class="text-gray-400 text-xs hidden sm:inline ml-1 whitespace-nowrap">Solana</span>`;
      document.getElementById('buy-amount-label').textContent = buySym;
      safeSetText('buy-confirm-asset', buySym);
      safeSetSrc('buy-confirm-asset-img', buyLogo);
      document.getElementById('buy-network-display').innerHTML = '<img src="/logos/solana.png" class="w-5 h-5 rounded-full shrink-0"><span class="font-medium text-sm whitespace-nowrap">Solana</span>';
      safeSetText('buy-confirm-network', 'Solana');
      safeSetSrc('buy-confirm-network-img', '/logos/solana.png');
      const netCol = document.getElementById('buy-network-col');
      if (netCol) netCol.style.display = '';
      const netOptions = document.getElementById('buy-network-options');
      if (netOptions) {
        netOptions.innerHTML = '<div class="custom-option selected" data-network="solana" data-logo="/logos/solana.png" data-name="Solana"><img src="/logos/solana.png" class="w-6 h-6" alt="Solana"><span class="font-medium">Solana (Native)</span></div>';
      }
      document.getElementById('buy-network-wrap').classList.remove('opacity-50', 'pointer-events-none');
      document.getElementById('buy-amount-step').classList.remove('opacity-50', 'pointer-events-none');
      fetchPajRate();
    }

    currentProvider = document.getElementById('form-sell').classList.contains('hidden') ? buyProvider : sellProvider;
    currentSwitchAsset = getSwitchAsset(currentSellAsset, currentSellNetwork);
    if (currentSwitchAsset) {
      await fetchRate('OFFRAMP');
      await fetchRate('ONRAMP');
      updateRateDisplays();
    }
  } catch (e) {
    console.error('setDefaults error:', e);
  }
}

function pruneLocalStorageCache() {
  try {
    const now = Date.now();
    const MAX_AGE_MS = 90 * 24 * 60 * 60 * 1000; // 90 days
    for (let i = localStorage.length - 1; i >= 0; i--) {
      const key = localStorage.key(i);
      if (key && (key.startsWith('velcro_tx_') || key.startsWith('velcro_cache_'))) {
        try {
          const item = JSON.parse(localStorage.getItem(key));
          if (item && item.timestamp && (now - item.timestamp > MAX_AGE_MS)) {
            localStorage.removeItem(key);
          }
        } catch (e) { }
      }
    }
  } catch (e) { }
}

document.addEventListener('DOMContentLoaded', () => {
  safeLucideInit();
  pruneLocalStorageCache();
  fetchSettings();
  switchTab(initialTab());
  loadSwitchAssets();
});

document.addEventListener('keydown', (e) => {
  if (e.key === 'Escape') {
    closeBuyAssetPicker();
    closeSellAssetPicker();
    closeAllDropdowns();
    hideHistoryModal();
    hideSuccessModal();
    closeLoginOverlay();
    hideProfile();
  }
});

document.addEventListener('visibilitychange', () => {
  if (document.hidden) {
    if (statusPollInterval) {
      clearTimeout(statusPollInterval);
      clearInterval(statusPollInterval);
      statusPollInterval = null;
      isPollingPaused = true;
    }
  } else {
    if (isPollingPaused && activePollReference) {
      isPollingPaused = false;
      if (activePollType === 'paj') {
        startPajStatusPoll(activePollReference, activePollTxType);
      } else if (activePollType === 'standard') {
        startStatusPoll(activePollReference, activePollTxType, activePollUrl || undefined);
      }
    }
  }
});

function getSwitchAsset(symbol, network) {
  if (!symbol || !network) return '';
  return `${network}:${symbol.toLowerCase()}`;
}

function formatCurrency(value) {
  const symbol = '₦';
  return symbol + Number(value).toLocaleString();
}

function copyAmountToPay() {
  const el = document.getElementById('buy-confirm-ngn');
  if (!el) return;
  const clean = el.textContent.replace(/,/g, '').trim();
  if (!clean || clean === '0.00') return;
  if (navigator.clipboard && navigator.clipboard.writeText) {
    navigator.clipboard.writeText(clean).then(() => {
      showToast(`Copied exact amount: ${typeof fiatSymbolText === 'function' ? fiatSymbolText() : '₦'}${el.textContent}`, 'success');
    }).catch(() => fallbackCopy(clean));
  } else {
    fallbackCopy(clean);
  }
  function fallbackCopy(text) {
    const ta = document.createElement('textarea');
    ta.value = text;
    ta.style.position = 'fixed';
    ta.style.opacity = '0';
    document.body.appendChild(ta);
    ta.select();
    document.execCommand('copy');
    document.body.removeChild(ta);
    showToast(`Copied exact amount: ${typeof fiatSymbolText === 'function' ? fiatSymbolText() : '₦'}${el.textContent}`, 'success');
  }
}

function startRateExpiryTimer() {
  rateFetchedAt = Date.now();
  if (rateExpiryInterval) clearInterval(rateExpiryInterval);
  rateExpiryInterval = setInterval(() => {
    const elapsed = Math.floor((Date.now() - rateFetchedAt) / 1000);
    const remaining = RATE_EXPIRY_SECONDS - elapsed;
    const sellTimer = document.getElementById('sell-rate-timer');
    const buyTimer = document.getElementById('buy-rate-timer');
    if (remaining > 0) {
      const mins = Math.floor(remaining / 60);
      const secs = remaining % 60;
      const text = `Rates live • Refreshes in ${mins > 0 ? mins + 'm ' : ''}${secs}s`;
      if (sellTimer) { 
        sellTimer.textContent = text; 
        sellTimer.classList.remove('hidden', 'text-red-500', 'text-velcro-green'); 
      }
      if (buyTimer) { 
        buyTimer.textContent = text; 
        buyTimer.classList.remove('hidden', 'text-red-500', 'text-velcro-green'); 
      }
    } else {
      if (sellTimer) { 
        sellTimer.textContent = 'Refreshing live rates...'; 
        sellTimer.classList.add('text-velcro-green'); 
      }
      if (buyTimer) { 
        buyTimer.textContent = 'Refreshing live rates...'; 
        buyTimer.classList.add('text-velcro-green'); 
      }
      fetchAllRates();
    }
  }, 1000);
}

// --- Navigation & Unsaved Changes Guard ---
var _isNavBackTracking = false;
var _poppingModal = false;

function pushModalHistory(name) {
  try {
    const current = history.state && history.state.velcroModal;
    if (current === name) return;
    // A sheet opened from the menu takes over the menu's history entry, so one Back closes it.
    const menuJustClosed = current === 'navMenu' && !(typeof isNavMenuOpen === 'function' && isNavMenuOpen());
    if (menuJustClosed) history.replaceState({ velcroModal: name, ts: Date.now() }, '');
    else history.pushState({ velcroModal: name, ts: Date.now() }, '');
  } catch (e) { /* ignore */ }
}

function popModalHistory(name) {
  try {
    if (!_poppingModal && history.state && history.state.velcroModal === name) {
      _poppingModal = true;
      _isNavBackTracking = true;
      history.back();
      setTimeout(() => { _poppingModal = false; }, 300);
    }
  } catch (e) { /* ignore */ }
}

function pushOrderHistory(type) {
  try {
    if (!history.state || history.state.velcroOrder !== type) {
      history.pushState({ velcroOrder: type, ts: Date.now() }, '');
    }
  } catch (e) { /* ignore */ }
}

function popOrderHistory(type) {
  try {
    if (history.state && history.state.velcroOrder) {
      _isNavBackTracking = true;
      history.back();
    }
  } catch (e) { /* ignore */ }
}

function closePickers() {
  document.querySelectorAll('#sell-asset-options.open, #buy-asset-options.open').forEach(el => el.classList.remove('open'));
  document.body.style.overflow = '';
  if (typeof closeAllDropdowns === 'function') closeAllDropdowns();
}

// Every overlay the Back button / Escape can close, topmost first.
const OPEN_LAYERS = [
  ['login', 'login-overlay', () => closeLoginOverlay()],
  ['countryPicker', 'country-picker-modal', () => closeCountryPicker()],
  ['support', 'support-modal', () => closeSupportModal()],
  ['payment', 'payment-modal', () => closePaymentModal()],
  ['vip', 'vip-modal', () => closeVipModal()],
  ['profile', 'profile-modal', () => hideProfile()],
  ['paylinks', 'paylinks-modal', () => closePayLinks()],
  ['dedicated', 'dedicated-modal', () => closeDedicated()],
  ['history', 'history-modal', () => hideHistoryModal()],
  ['success', 'success-modal', () => hideSuccessModal()],
  ['navMenu', 'nav-menu-dropdown', () => closeNavMenu()],
];

function isLayerOpen(el) {
  return !!el && getComputedStyle(el).display !== 'none';
}

function getTopOpenModal() {
  for (const [name, id] of OPEN_LAYERS) {
    if (isLayerOpen(document.getElementById(id))) return name;
  }
  if (document.querySelector('.asset-picker-modal.open, .custom-select-options.open')) return 'picker';
  return null;
}

function closeTopOpenModal() {
  const top = getTopOpenModal();
  if (!top) return false;
  if (top === 'picker') {
    closePickers();
    return true;
  }
  const layer = OPEN_LAYERS.find(([name]) => name === top);
  try { layer[2](); } catch (e) { console.warn('Could not close ' + top, e); }
  return true;
}

// Only a live order (payment details on screen) is worth a "leave this page?" prompt.
function hasUnsavedRampChanges() {
  const buyGen = document.getElementById('buy-generated-account');
  const sellGen = document.getElementById('sell-generated-address');
  return !!((buyGen && !buyGen.classList.contains('hidden')) || (sellGen && !sellGen.classList.contains('hidden')));
}
