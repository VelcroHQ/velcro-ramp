// Velcro Convert — Settings, live rates (Switch + PAJ), banks and country selection.
// Classic script sharing globals with the other files in /js; load order is set in index.html.

async function fetchSettings() {
  try {
    const res = await fetch(`${API_BASE}/api/settings`);
    const data = await res.json();
    if (data.success) {
      if (typeof data.data.platform_fee === 'number') {
        currentFee = data.data.platform_fee;
      }
      if (typeof data.data.paj_fee === 'number') {
        currentPajFee = data.data.paj_fee;
      }
      if (typeof data.data.paj_rate_margin === 'number') {
        currentPajMargin = data.data.paj_rate_margin;
      }
      if (typeof data.data.referral_fee === 'number') {
        document.getElementById('refer-earn-fee').textContent = data.data.referral_fee;
      }
      // Update fee badges
      const activeFee = currentProvider === 'paj' ? currentPajFee : currentFee;
      const sellBadge = document.getElementById('sell-fee-badge');
      const buyBadge = document.getElementById('buy-fee-badge');
      if (sellBadge) sellBadge.textContent = `${activeFee}% fee`;
      if (buyBadge) buyBadge.textContent = `${activeFee}% fee`;
      // Recalculate displayed amounts with new fee
      calculateSell();
      calculateBuy();
      if (data.data.buy_max_limit !== undefined) {
        // The admin's limit as set (the server keeps it between ₦1,000 and ₦10,000,000). A floor of
        // ₦1,000,000 here used to ignore any lower limit.
        BUY_MAX_LIMIT = parseInt(data.data.buy_max_limit, 10) || 1000000;
        const maxLabel = document.getElementById('buy-max-label');
        const errMsg = document.getElementById('buy-limit-error');
        if (maxLabel && (typeof currentCountry === 'undefined' || currentCountry === 'NG')) maxLabel.textContent = `Max: ₦${BUY_MAX_LIMIT.toLocaleString()}`;
        if (errMsg) errMsg.textContent = `The maximum per order is ₦${BUY_MAX_LIMIT.toLocaleString()}.`;
      }
      if (typeof data.data.sell_min_limit === 'number') {
        SELL_MIN_LIMIT = data.data.sell_min_limit;
        updateSellMinLabel();
      }
      if (typeof data.data.sell_max_limit === 'number') {
        SELL_MAX_LIMIT = data.data.sell_max_limit;
      }
      if (data.data.country_limits && typeof data.data.country_limits === 'object') {
        liveCountryLimits = data.data.country_limits;
      }
      updateSellLimitLabels();
      if (Array.isArray(data.data.routes_off)) {
        routesOff = data.data.routes_off;
        renderSellAssetList();
        renderBuyAssetList();
        if (typeof ensureActiveAssetsSelected === 'function') ensureActiveAssetsSelected();
      }
      if (typeof data.data.hostfi_fee === 'number') hostfiFee = data.data.hostfi_fee;
      if (data.data.sell_timer_minutes) sellTimerMinutes = data.data.sell_timer_minutes;
      if (Array.isArray(data.data.hostfi_assets) && data.data.hostfi_assets.length) loadHostfiAssets();
      if (Array.isArray(data.data.hostfi_buy_assets) && data.data.hostfi_buy_assets.length) loadHostfiBuyAssets();
      if (data.data.enabled_countries && typeof data.data.enabled_countries === 'object') {
        enabledCountriesMap = data.data.enabled_countries;
        renderCountryPicker();
      }
    }
  } catch (err) {
    // Use defaults
  }
}

// Coins bought through HostFi, with the networks it can send them on (and their fees).
async function loadHostfiBuyAssets() {
  try {
    const res = await fetch(`${API_BASE}/api/hostfi/buy-assets`);
    const json = await res.json();
    if (!json.success) return;
    hostfiBuyAssets = {};
    (json.data || []).forEach(a => { hostfiBuyAssets[a.symbol] = a; });
    renderBuyAssetList();
    // A default coin picked before this loaded moves to HostFi if HostFi now sells it.
    if (hostfiBuyAssets[currentBuyAsset] && buyProvider !== 'hostfi' && !currentReference) {
      const onBuy = !document.getElementById('form-buy').classList.contains('hidden');
      await selectBuyAsset(currentBuyAsset, getAssetLogo(currentBuyAsset), currentBuyAsset, 'hostfi');
      if (!onBuy) currentProvider = sellProvider;
    } else if (buyProvider === 'hostfi') {
      updateRateDisplays();
    }
  } catch (e) {
    console.error('Failed to load HostFi buy assets:', e);
  }
}

// Coins sold through HostFi, with their networks and current naira price. A coin that fails to
// load is simply left off the list.
async function loadHostfiAssets() {
  try {
    const res = await fetch(`${API_BASE}/api/hostfi/assets`);
    const json = await res.json();
    if (!json.success) return;
    hostfiAssets = {};
    (json.data || []).forEach(a => { hostfiAssets[a.symbol] = a; });
    renderSellAssetList();
    // A default coin picked before this loaded (e.g. USDT via Switch) moves to HostFi if HostFi now sells it.
    if (hostfiAssets[currentSellAsset] && sellProvider !== 'hostfi' && !currentReference) {
      const onSell = !document.getElementById('form-sell').classList.contains('hidden');
      await selectSellAsset(currentSellAsset, getAssetLogo(currentSellAsset), currentSellAsset, 'hostfi');
      if (!onSell) currentProvider = buyProvider;
    } else if (currentProvider === 'hostfi') {
      updateRateDisplays();
    }
  } catch (e) {
    console.error('Failed to load HostFi assets:', e);
  }
}

async function fetchAllRates() {
  try {
    const qs = `country=${encodeURIComponent(currentCountry)}&currency=${encodeURIComponent(currentCurrency)}`;
    const res = await fetch(`${API_BASE}/api/rates?${qs}`);
    if (!res.ok) throw new Error('Failed to fetch global rates');
    const payload = await res.json();
    const rates = payload.data || [];

    // Store global rates for quick access
    rates.forEach(r => {
      if (r.currency === currentCurrency) {
        const rawRate = Number(r.rate) || 0;
        currentRate.sell = rawRate;
        currentRate.buy = rawRate;
        currentRate.sellDirect = Number(r.direct_rate) || (rawRate / (1 - currentFee / 100));
        currentRate.buyDirect = Number(r.direct_rate) || (rawRate * (1 - currentFee / 100));
      }
    });

    startRateExpiryTimer();
    updateRateDisplays();
    calculateSell();
    calculateBuy();
  } catch (err) {
    // Keep existing rates smoothly without interrupting the user
    console.warn('fetchAllRates failed:', err.message || err);
  }
}

// The sell box's "Min:" shows the minimum that's actually checked: the admin's setting, the
// network's ($5 on TRON/Ethereum) and the country's (e.g. $100 for ZAR), whichever is highest.
function updateSellMinLabel() {
  const el = document.getElementById('sell-min-label');
  if (!el || typeof getEffectiveSellMinLimit !== 'function') return;
  el.textContent = `Min: $${getEffectiveSellMinLimit().toLocaleString()}`;
}

// Min, max and "Typically in your bank within …" for the country picked.
function updateSellLimitLabels() {
  updateSellMinLabel();
  const maxLabel = document.getElementById('sell-max-label');
  if (maxLabel && typeof getEffectiveSellMaxLimit === 'function') maxLabel.textContent = `Max: $${getEffectiveSellMaxLimit().toLocaleString()}`;
  updatePayoutSpeed();
}

// "30-120 seconds" → "2 minutes", "5-10 minutes" → "10 minutes": the slow end, in plain words. Null if it isn't a time.
function payoutTimeText(t) {
  const m = String(t || '').match(/(\d+)(?:\s*(?:-|–|to)\s*(\d+))?\s*(second|sec|minute|min|hour|hr|day)s?\b/i);
  if (!m) return null;
  let n = Number(m[2] || m[1]);
  let unit = { sec: 'second', min: 'minute', hr: 'hour' }[m[3].toLowerCase()] || m[3].toLowerCase();
  if (unit === 'second' && n >= 60) { n = Math.ceil(n / 60); unit = 'minute'; }
  if (unit === 'minute' && n >= 120 && n % 60 === 0) { n = n / 60; unit = 'hour'; }
  return `${n} ${unit}${n === 1 ? '' : 's'}`;
}

// Times Velcro states itself instead of the payout partner's figure (the admin's call): Nigeria, every provider.
const PAYOUT_TIME_OVERRIDE = { NG: '30 seconds' };

// The reassurance line under "Get deposit address": the payout partner's real time for this country.
function updatePayoutSpeed() {
  const line = document.getElementById('sell-btn')?.nextElementSibling?.querySelector(':scope > span:last-child');
  if (!line) return;
  if (!line.dataset.original) line.dataset.original = line.innerHTML;
  const lim = (typeof sellProvider === 'undefined' || sellProvider === 'switch') ? countryLimits() : null;
  const time = PAYOUT_TIME_OVERRIDE[currentCountry] || (lim ? payoutTimeText(lim.time) : null);
  if (!time) {
    line.innerHTML = line.dataset.original;
    return;
  }
  const where = isMobileMoneyCountry(currentCountry) ? 'mobile money account' : 'bank';
  line.innerHTML = `Typically in your ${where} within <span class="font-semibold text-slate-800 dark:text-slate-200">${time}</span>`;
}

async function fetchRate(forcedDirection, isUserAction = false) {
  // Fallback or forced single rate fetch
  const direction = forcedDirection || (document.getElementById('form-sell').classList.contains('hidden') ? 'ONRAMP' : 'OFFRAMP');
  // Sell-only countries (ZAR, ETB …) have no bank-to-crypto price; asking just earns an error.
  if (direction === 'ONRAMP' && typeof getCountryConfig === 'function' && getCountryConfig(currentCountry)?.buy === false) return;
  const asset = direction === 'OFFRAMP' ? currentSellAsset : currentBuyAsset;
  const network = direction === 'OFFRAMP' ? currentSellNetwork : currentBuyNetwork;
  currentSwitchAsset = getSwitchAsset(asset, network);
  if (!currentSwitchAsset) return;

  const countryCfg = typeof getCountryConfig === 'function' ? getCountryConfig(currentCountry) : null;
  const channel = countryCfg?.channel || 'BANK';

  const body = {
    direction,
    asset: currentSwitchAsset,
    country: currentCountry,
    currency: currentCurrency,
    channel
  };

  const attemptFetch = async () => {
    const res = await fetch(`${API_BASE}/api/rate`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(body)
    });
    if (!res.ok) {
      const errJson = await res.json().catch(() => ({}));
      throw new Error(errJson.message || 'Failed to fetch rate');
    }
    return res.json();
  };

  try {
    let payload;
    try {
      payload = await attemptFetch();
    } catch (e1) {
      // Retry once after 1.2s on transient network or rate limit hiccups
      await new Promise(r => setTimeout(r, 1200));
      payload = await attemptFetch();
    }

    const data = payload.data || {};
    const rate = Number(data.rate || data.data?.rate || 0);
    const directRate = Number(data.direct_rate || data.data?.direct_rate || 0);
    if (rate > 0) {
      if (direction === 'OFFRAMP') {
        currentRate.sell = rate;
        currentRate.sellDirect = directRate > 0 ? directRate : (rate / (1 - currentFee / 100));
      } else {
        currentRate.buy = rate;
        currentRate.buyDirect = directRate > 0 ? directRate : (rate * (1 - currentFee / 100));
      }
    }
    updateRateDisplays();
    if (direction === 'OFFRAMP') calculateSell();
    else calculateBuy();
  } catch (err) {
    console.warn('Rate fetch error:', err.message || err);
    // If we have an existing valid rate, keep it seamlessly.
    // Only alert if user explicitly triggered an action with zero rate available.
    const existingRate = direction === 'OFFRAMP' ? currentRate.sell : currentRate.buy;
    if (isUserAction && (!existingRate || existingRate <= 0)) {
      showToast('Live rate temporarily unavailable. Retrying...', 'info');
    }
  }
}

const PAJ_TOKEN_PRICES = {};

async function fetchPajTokenPrices() {
  try {
    const ids = 'solana,jupiter-exchange-solana,bonk,dogwifhat,pyth-network,global-dollar,tether,usd-coin';
    const res = await fetch(`https://api.coingecko.com/api/v3/simple/price?ids=${ids}&vs_currencies=usd`, { cache: 'default' });
    if (!res.ok) throw new Error('CoinGecko response not ok');
    const data = await res.json();
    PAJ_TOKEN_PRICES['SOL'] = data['solana']?.usd || 0;
    PAJ_TOKEN_PRICES['JUP'] = data['jupiter-exchange-solana']?.usd || 0;
    PAJ_TOKEN_PRICES['BONK'] = data['bonk']?.usd || 0;
    PAJ_TOKEN_PRICES['WIF'] = data['dogwifhat']?.usd || 0;
    PAJ_TOKEN_PRICES['PYTH'] = data['pyth-network']?.usd || 0;
    PAJ_TOKEN_PRICES['USDG'] = data['global-dollar']?.usd || 1;
    PAJ_TOKEN_PRICES['USDT'] = data['tether']?.usd || 1;
    PAJ_TOKEN_PRICES['USDC'] = data['usd-coin']?.usd || 1;
  } catch (e) {
    // Token price fetch failed — leave existing prices intact
  }
}

function computePajTokenRate(asset) {
  const pajRate = currentRate.paj || 0;
  const tokenUsd = PAJ_TOKEN_PRICES[asset] || 0;
  if (pajRate > 0 && tokenUsd > 0) {
    return pajRate * tokenUsd;
  }
  return 0;
}

async function fetchPajRate() {
  try {
    const res = await fetch(`${API_BASE}/api/paj/rate`);
    if (!res.ok) throw new Error('Could not get the rate');
    const payload = await res.json();
    const data = payload.data || {};
    
    // Use onramp or offramp rate depending on context
    const direction = document.getElementById('form-sell').classList.contains('hidden') ? 'ONRAMP' : 'OFFRAMP';
    const onrampRate = Number(data.onramp?.rate ?? data.onramp) || 0;
    const offrampRate = Number(data.offramp?.rate ?? data.offramp) || 0;
    currentRate.pajOnramp = onrampRate;
    currentRate.pajOfframp = offrampRate;
    const rawRate = direction === 'ONRAMP' ? onrampRate : offrampRate;
    const activeRate = Number(rawRate);
    if (!Number.isNaN(activeRate) && activeRate > 0) {
      currentRate.paj = activeRate;
    }

    // Fetch token prices and compute approximate token rates
    await fetchPajTokenPrices();
    
    const currentAsset = direction === 'OFFRAMP' ? currentSellAsset : currentBuyAsset;
    if (currentAsset && currentProvider === 'paj') {
      const approxRate = computePajTokenRate(currentAsset);
      if (direction === 'OFFRAMP') {
        currentRate.sell = approxRate > 0 ? approxRate : 0;
        currentRate.sellDirect = approxRate > 0 ? approxRate : 0;
      } else {
        currentRate.buy = approxRate > 0 ? approxRate : 0;
        currentRate.buyDirect = approxRate > 0 ? approxRate : 0;
      }
    }
    if (typeof data.fee_percent === 'number') {
      currentPajFee = data.fee_percent;
    }
    updateRateDisplays();
    if (direction === 'OFFRAMP') calculateSell();
    else calculateBuy();
  } catch (err) {
  }
}

function updateRateDisplays() {
  const sellRateEl = document.getElementById('sell-rate-display');
  const buyRateEl = document.getElementById('buy-rate-display');
  const sellBadge = document.getElementById('sell-fee-badge');
  const buyBadge = document.getElementById('buy-fee-badge');
  const pulse = '<span class="w-2 h-2 rounded-full bg-green-500 live-pulse"></span>';
  // Shown instead of an empty "--" while a rate is loading or before a coin is picked.
  const pending = '<span class="w-2 h-2 rounded-full bg-gray-300 animate-pulse"></span><span class="text-gray-400">Fetching rate…</span>';
  const noAsset = '<span class="text-gray-400">Choose a coin to see the rate</span>';

  const activeFee = currentProvider === 'paj' ? currentPajFee : (currentProvider === 'hostfi' ? hostfiFee : currentFee);
  if (sellBadge) sellBadge.textContent = `${activeFee}% fee`;
  if (buyBadge) buyBadge.textContent = `${buyProvider === 'hostfi' ? hostfiFee : (currentProvider === 'paj' ? currentPajFee : currentFee)}% fee`;

  if (sellRateEl) {
    if (currentProvider === 'hostfi') {
      const a = hostfiAssets[currentSellAsset];
      // HostFi's own rate per dollar of the coin; our fee is shown separately in the fee badge.
      const gross = Number(a && (a.ngn_per_unit_gross || a.ngn_per_unit));
      sellRateEl.innerHTML = gross > 0 && a.usd_per_unit > 0
        ? `${pulse}Rate: $1 = ₦${(gross / Number(a.usd_per_unit)).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`
        : pending;
    } else if (currentProvider === 'paj') {
      const pajDirect = currentRate.pajOfframp || currentRate.paj;
      if (pajDirect) {
        const formatted = Number(pajDirect).toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: 2});
        sellRateEl.innerHTML = `${pulse}Rate: $1 = ₦${formatted}`;
      } else {
        sellRateEl.innerHTML = pending;
      }
    } else if (currentSellAsset) {
      const directRate = currentRate.sellDirect || (currentRate.sell ? (currentRate.sell / (1 - currentFee / 100)) : 0);
      if (directRate > 0) {
        const isUsdStable = currentSellAsset === 'USDT' || currentSellAsset === 'USDC' || currentSellAsset === 'USDG';
        const label = isUsdStable ? '$1' : `1 ${currentSellAsset}`;
        const fiatSymbol = (typeof getCountryConfig === 'function' ? getCountryConfig(currentCountry)?.symbol : null) || '₦';
        const formatted = Number(directRate).toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: 2});
        sellRateEl.innerHTML = `${pulse}Rate: ${label} = ${fiatSymbol}${formatted}`;
      } else {
        sellRateEl.innerHTML = pending;
      }
    } else {
      sellRateEl.innerHTML = noAsset;
    }
  }

  if (buyRateEl) {
    if (buyProvider === 'hostfi') {
      const a = hostfiBuyAssets[currentBuyAsset];
      const gross = Number(a && a.ngn_per_unit_gross);
      buyRateEl.innerHTML = gross > 0 && a.usd_per_unit > 0
        ? `${pulse}Rate: $1 = ₦${(gross / Number(a.usd_per_unit)).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`
        : pending;
    } else if (currentProvider === 'paj') {
      const pajDirect = currentRate.pajOnramp || currentRate.paj;
      if (pajDirect) {
        const formatted = Number(pajDirect).toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: 2});
        buyRateEl.innerHTML = `${pulse}Rate: $1 = ₦${formatted}`;
      } else {
        buyRateEl.innerHTML = pending;
      }
    } else if (currentBuyAsset) {
      const directRate = currentRate.buyDirect || (currentRate.buy ? (currentRate.buy * (1 - currentFee / 100)) : 0);
      if (directRate > 0) {
        const isUsdStable = currentBuyAsset === 'USDT' || currentBuyAsset === 'USDC' || currentBuyAsset === 'USDG';
        const label = isUsdStable ? '$1' : `1 ${currentBuyAsset}`;
        const fiatSymbol = (typeof getCountryConfig === 'function' ? getCountryConfig(currentCountry)?.symbol : null) || '₦';
        const formatted = Number(directRate).toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: 2});
        buyRateEl.innerHTML = `${pulse}Rate: ${label} = ${fiatSymbol}${formatted}`;
      } else {
        buyRateEl.innerHTML = pending;
      }
    } else {
      buyRateEl.innerHTML = noAsset;
    }
  }
}

// Switch's countries (same list as SWITCH_COUNTRIES in php-backend/helpers.php).
// buy: false where Switch only pays out. minUsd: Switch's smallest order there.
const SUPPORTED_COUNTRIES = [
  { code: 'NG', name: 'Nigeria', currency: 'NGN', symbol: '&#8358;', flag: '/flags/ng.svg', channel: 'BANK', buy: true, minUsd: 1, hint: 'Bank account' },
  { code: 'GH', name: 'Ghana', currency: 'GHS', symbol: 'GH&#8373;', flag: '/flags/gh.svg', channel: 'MOBILEMONEY', buy: true, minUsd: 10, hint: 'MTN / Telecel / AirtelTigo' },
  { code: 'KE', name: 'Kenya', currency: 'KES', symbol: 'KSh', flag: '/flags/ke.svg', channel: 'MOBILEMONEY', buy: true, minUsd: 10, hint: 'M-Pesa / Airtel' },
  { code: 'TZ', name: 'Tanzania', currency: 'TZS', symbol: 'TSh', flag: '/flags/tz.svg', channel: 'MOBILEMONEY', buy: true, minUsd: 10, hint: 'Airtel / Tigo / HaloPesa' },
  { code: 'UG', name: 'Uganda', currency: 'UGX', symbol: 'USh', flag: '/flags/ug.svg', channel: 'MOBILEMONEY', buy: true, minUsd: 10, hint: 'MTN / Airtel' },
  { code: 'RW', name: 'Rwanda', currency: 'RWF', symbol: 'FRw', flag: '/flags/rw.svg', channel: 'MOBILEMONEY', buy: true, minUsd: 10, hint: 'MTN / Airtel' },
  { code: 'CI', name: 'Ivory Coast', currency: 'XOF', symbol: 'CFA', flag: '/flags/ci.svg', channel: 'MOBILEMONEY', buy: true, minUsd: 1, hint: 'Orange / MTN / Moov' },
  { code: 'SN', name: 'Senegal', currency: 'XOF', symbol: 'CFA', flag: '/flags/sn.svg', channel: 'MOBILEMONEY', buy: true, minUsd: 10, hint: 'Wave / Orange' },
  { code: 'BJ', name: 'Benin', currency: 'XOF', symbol: 'CFA', flag: '/flags/bj.svg', channel: 'MOBILEMONEY', buy: true, minUsd: 10, hint: 'MTN / Moov' },
  { code: 'ML', name: 'Mali', currency: 'XOF', symbol: 'CFA', flag: '/flags/ml.svg', channel: 'MOBILEMONEY', buy: true, minUsd: 10, hint: 'Sama Money' },
  { code: 'CM', name: 'Cameroon', currency: 'XAF', symbol: 'FCFA', flag: '/flags/cm.svg', channel: 'MOBILEMONEY', buy: true, minUsd: 10, hint: 'MTN / Orange' },
  { code: 'CD', name: 'DR Congo', currency: 'CDF', symbol: 'FC', flag: '/flags/cd.svg', channel: 'MOBILEMONEY', buy: true, minUsd: 10, hint: 'M-Pesa / Airtel / Orange' },
  { code: 'ZM', name: 'Zambia', currency: 'ZMW', symbol: 'ZK', flag: '/flags/zm.svg', channel: 'MOBILEMONEY', buy: true, minUsd: 10, hint: 'MTN / Airtel / Zamtel' },
  { code: 'MW', name: 'Malawi', currency: 'MWK', symbol: 'MK', flag: '/flags/mw.svg', channel: 'MOBILEMONEY', buy: true, minUsd: 10, hint: 'Airtel' },
  { code: 'SL', name: 'Sierra Leone', currency: 'SLE', symbol: 'Le', flag: '/flags/sl.svg', channel: 'MOBILEMONEY', buy: true, minUsd: 10, hint: 'Orange' },
  { code: 'LR', name: 'Liberia', currency: 'LRD', symbol: 'L$', flag: '/flags/lr.svg', channel: 'MOBILEMONEY', buy: true, minUsd: 10, hint: 'MTN' },
  { code: 'GM', name: 'Gambia', currency: 'GMD', symbol: 'D', flag: '/flags/gm.svg', channel: 'MOBILEMONEY', buy: true, minUsd: 10, hint: 'Africell / QCell' },
  { code: 'ZA', name: 'South Africa', currency: 'ZAR', symbol: 'R', flag: '/flags/za.svg', channel: 'BANK', buy: false, minUsd: 100, hint: 'Bank account' },
  { code: 'ET', name: 'Ethiopia', currency: 'ETB', symbol: 'Br', flag: '/flags/et.svg', channel: 'MOBILEMONEY', buy: false, minUsd: 10, hint: 'Ethio Telecom / Safaricom' },
  { code: 'GA', name: 'Gabon', currency: 'XAF', symbol: 'FCFA', flag: '/flags/ga.svg', channel: 'MOBILEMONEY', buy: false, minUsd: 10, hint: 'Airtel / Moov' },
  { code: 'GN', name: 'Guinea', currency: 'GNF', symbol: 'FG', flag: '/flags/gn.svg', channel: 'MOBILEMONEY', buy: false, minUsd: 10, hint: 'MTN / Orange' }
];

let enabledCountriesMap = { 'NG': true };

function getCountryConfig(code) {
  return SUPPORTED_COUNTRIES.find(c => c.code === code) || SUPPORTED_COUNTRIES[0];
}

function isMobileMoneyCountry(code) {
  const cfg = getCountryConfig(code || currentCountry);
  return cfg?.channel === 'MOBILEMONEY';
}

function isCountryEnabled(code) {
  if (code === 'NG') return true;
  return Boolean(enabledCountriesMap && enabledCountriesMap[code]);
}

// Whether Switch lets people buy crypto with this country's money (some countries are payout only).
function canBuyIn(code) {
  return getCountryConfig(code || currentCountry).buy !== false;
}

// The current country's currency symbol as plain text (the config holds HTML entities).
function fiatSymbolText() {
  const t = document.createElement('textarea');
  t.innerHTML = getCountryConfig(currentCountry).symbol || '&#8358;';
  return t.value;
}

// Switch's smallest order in the current country, in USD.
// Switch's live limits per country and channel ({min, max, time}), from /api/settings.
let liveCountryLimits = {};

function countryLimits() {
  const cfg = getCountryConfig(currentCountry);
  const byChannel = liveCountryLimits[cfg.code] || {};
  return byChannel[cfg.channel || 'BANK'] || null;
}

// The smallest payout Switch makes there: its live figure, else the one kept in SUPPORTED_COUNTRIES.
function countryMinUsd() {
  const live = Number(countryLimits()?.min);
  return live > 0 ? live : (Number(getCountryConfig(currentCountry).minUsd) || 1);
}

function countryMaxUsd() {
  const live = Number(countryLimits()?.max);
  return live > 0 ? live : Infinity;
}

function isBuyTabOpen() {
  return !document.getElementById('form-buy')?.classList.contains('hidden');
}

// Mobile money buys charge the buyer's wallet, so the Buy form asks which number and network to bill.
function updateBuyPayerUI() {
  const wrap = document.getElementById('buy-payer-wrap');
  if (!wrap) return;
  const show = (typeof buyProvider === 'undefined' || buyProvider === 'switch') && isMobileMoneyCountry(currentCountry);
  wrap.classList.toggle('hidden', !show);
  const cfg = getCountryConfig(currentCountry);
  const hint = document.getElementById('buy-payer-hint');
  if (hint) hint.textContent = cfg.hint ? `${cfg.hint}. We'll request ${cfg.currency} from this wallet.` : `We'll request ${cfg.currency} from this wallet.`;
}

function populateBuyPayerNetworks() {
  const sel = document.getElementById('buy-payer-network');
  if (!sel) return;
  const prev = sel.value;
  const nets = isMobileMoneyCountry(currentCountry) ? (cachedBanks || []).filter(b => b && b.code && b.name) : [];
  sel.innerHTML = '<option value="">Network</option>' + nets
    .map(b => `<option value="${escapeHtml(b.switchCode || b.code)}">${escapeHtml(b.name)}</option>`)
    .join('');
  if (prev && nets.some(b => (b.switchCode || b.code) === prev)) sel.value = prev;
  else if (nets.length === 1) sel.value = nets[0].switchCode || nets[0].code;
}

// The digits of the buyer's mobile money number, or '' if it isn't a usable number.
function buyPayerNumber() {
  const digits = (document.getElementById('buy-payer-number')?.value || '').replace(/\D+/g, '');
  return digits.length >= 9 && digits.length <= 15 ? digits : '';
}

function validateBuyPayer() {
  const err = document.getElementById('buy-payer-error');
  const raw = (document.getElementById('buy-payer-number')?.value || '').trim();
  const bad = raw !== '' && !buyPayerNumber();
  if (err) {
    err.textContent = bad ? 'Enter a valid mobile money number (9 to 15 digits)' : '';
    err.classList.toggle('hidden', !bad);
  }
  return !bad;
}

function updateCurrencyPillState() {
  const isBuy = !document.getElementById('form-buy')?.classList.contains('hidden');
  const provider = isBuy ? (typeof buyProvider !== 'undefined' ? buyProvider : 'switch') : (typeof sellProvider !== 'undefined' ? sellProvider : 'switch');
  const isSwitch = provider === 'switch';

  const sellPill = document.getElementById('sell-currency-pill');
  const buyPill = document.getElementById('buy-currency-pill');

  [sellPill, buyPill].forEach(pill => {
    if (!pill) return;
    const chevron = pill.querySelector('svg');
    if (isSwitch) {
      pill.classList.add('cursor-pointer', 'hover:scale-102');
      pill.classList.remove('cursor-default', 'opacity-90');
      pill.setAttribute('title', 'Choose country & currency');
      if (chevron) chevron.style.display = '';
    } else {
      pill.classList.remove('cursor-pointer', 'hover:scale-102');
      pill.classList.add('cursor-default', 'opacity-90');
      pill.setAttribute('title', 'Naira (NGN)');
      if (chevron) chevron.style.display = 'none';
    }
  });
  updateBuyPayerUI();
}

function updateCurrencySymbols() {
  const cfg = getCountryConfig(currentCountry);
  const sellReceiveCurrency = document.getElementById('sell-receive-currency');
  const buySendCurrency = document.getElementById('buy-send-currency');
  const buyConfirmSymbol = document.getElementById('buy-confirm-currency-symbol');
  const sellReceiveCode = document.getElementById('sell-receive-currency-code');
  const buySendCode = document.getElementById('buy-send-currency-code');
  const sellReceiveFlag = document.getElementById('sell-receive-flag');
  const buySendFlag = document.getElementById('buy-send-flag');

  if (sellReceiveCurrency) sellReceiveCurrency.innerHTML = cfg.symbol;
  if (buySendCurrency) buySendCurrency.innerHTML = cfg.symbol;
  if (buyConfirmSymbol) buyConfirmSymbol.innerHTML = cfg.symbol;
  if (sellReceiveCode) sellReceiveCode.textContent = cfg.currency;
  if (buySendCode) buySendCode.textContent = cfg.currency;
  if (sellReceiveFlag) {
    sellReceiveFlag.src = cfg.flag;
    sellReceiveFlag.alt = cfg.code;
  }
  if (buySendFlag) {
    buySendFlag.src = cfg.flag;
    buySendFlag.alt = cfg.code;
  }

  const isMoMo = isMobileMoneyCountry(cfg.code);
  const sellBankLabel = document.getElementById('sell-bank-label');
  const sellBankPlaceholder = document.getElementById('sell-bank-placeholder');
  const sellNumberLabel = document.getElementById('sell-number-label');
  const sellBankNumInput = document.getElementById('sell-bank-number') || document.getElementById('sell-account-number');

  if (sellBankLabel) sellBankLabel.textContent = isMoMo ? 'Choose mobile network' : 'Choose bank';
  if (sellBankPlaceholder && !currentBankCode) {
    sellBankPlaceholder.textContent = isMoMo ? 'Select network / provider' : 'Select your bank';
  }
  if (sellNumberLabel) sellNumberLabel.textContent = isMoMo ? 'Mobile money number' : 'Account number';
  if (sellBankNumInput) {
    sellBankNumInput.placeholder = isMoMo ? 'Enter mobile money number' : 'Enter account number';
  }

  if (typeof updateBuyMinLimitUI === 'function') {
    updateBuyMinLimitUI();
  }
  const maxLabel = document.getElementById('buy-max-label');
  if (maxLabel) {
    // Only naira buys have a Velcro maximum (Settings); other currencies use the provider's own
    // limits, so no figure is shown rather than a guessed one.
    maxLabel.textContent = cfg.code === 'NG' ? `Max: ₦${BUY_MAX_LIMIT.toLocaleString()}` : '';
  }

  updateCurrencyPillState();
}

async function fetchRequirements() {
  try {
    const res = await fetch(`${API_BASE}/api/requirements?direction=OFFRAMP&country=${currentCountry}&currency=${currentCurrency}`);
    if (!res.ok) return;
    const payload = await res.json();
    countryRequirements = {};
    const reqs = payload.data || [];
    reqs.forEach(r => {
      countryRequirements[r.path] = r;
    });
  } catch (e) {
    showToast("Couldn't load the bank list. Check your connection and try again.", 'error');
  }
}

const DEFAULT_NIGERIAN_BANKS = [
  { code: '058', switchCode: '058', pajId: '058', name: 'Guaranty Trust Bank (GTBank)' },
  { code: '044', switchCode: '044', pajId: '044', name: 'Access Bank' },
  { code: '057', switchCode: '057', pajId: '057', name: 'Zenith Bank' },
  { code: '011', switchCode: '011', pajId: '011', name: 'First Bank of Nigeria' },
  { code: '033', switchCode: '033', pajId: '033', name: 'United Bank for Africa (UBA)' },
  { code: '100004', switchCode: '100004', pajId: '100004', name: 'Opay (PayCom)' },
  { code: '100033', switchCode: '100033', pajId: '100033', name: 'PalmPay' },
  { code: '090267', switchCode: '090267', pajId: '090267', name: 'Kuda Bank' },
  { code: '090405', switchCode: '090405', pajId: '090405', name: 'Moniepoint MFB' },
  { code: '070', switchCode: '070', pajId: '070', name: 'Fidelity Bank' },
  { code: '214', switchCode: '214', pajId: '214', name: 'First City Monument Bank (FCMB)' },
  { code: '221', switchCode: '221', pajId: '221', name: 'Stanbic IBTC Bank' },
  { code: '232', switchCode: '232', pajId: '232', name: 'Sterling Bank' },
  { code: '032', switchCode: '032', pajId: '032', name: 'Union Bank of Nigeria' },
  { code: '215', switchCode: '215', pajId: '215', name: 'Unity Bank' },
  { code: '035', switchCode: '035', pajId: '035', name: 'Wema Bank' },
  { code: '076', switchCode: '076', pajId: '076', name: 'Polaris Bank' },
  { code: '050', switchCode: '050', pajId: '050', name: 'Ecobank Nigeria' },
  { code: '082', switchCode: '082', pajId: '082', name: 'Keystone Bank' },
  { code: '090110', switchCode: '090110', pajId: '090110', name: 'VFD Microfinance Bank' },
  { code: '090701', switchCode: '090701', pajId: '090701', name: 'Carbon' },
  { code: '090551', switchCode: '090551', pajId: '090551', name: 'FairMoney MFB' },
  { code: '301', switchCode: '301', pajId: '301', name: 'Jaiz Bank' },
  { code: '302', switchCode: '302', pajId: '302', name: 'Taj Bank' },
  { code: '303', switchCode: '303', pajId: '303', name: 'Lotus Bank' },
  { code: '101', switchCode: '101', pajId: '101', name: 'Providus Bank' },
  { code: '102', switchCode: '102', pajId: '102', name: 'Titan Trust Bank' },
  { code: '105', switchCode: '105', pajId: '105', name: 'PremiumTrust Bank' },
  { code: '068', switchCode: '068', pajId: '068', name: 'Standard Chartered Bank' },
  { code: '023', switchCode: '023', pajId: '023', name: 'Citibank Nigeria' }
];

let cachedBanks = [...DEFAULT_NIGERIAN_BANKS];
async function fetchInstitutions() {
  const isMoMo = typeof isMobileMoneyCountry === 'function' && isMobileMoneyCountry(currentCountry);
  const reqKey = isMoMo ? 'mobile_network' : 'bank_code';
  const reqObj = countryRequirements[reqKey] || countryRequirements['bank_code'] || countryRequirements['mobile_network'];
  
  if (reqObj && Array.isArray(reqObj.option) && reqObj.option.length > 0) {
    switchBanks = reqObj.option;
    mergeBanks();
    return;
  }

  // If not yet in countryRequirements, fetch directly from Switch API via backend proxy
  try {
    const channel = isMoMo ? 'MOBILEMONEY' : 'BANK';
    const res = await fetch(`${API_BASE}/api/institutions?country=${encodeURIComponent(currentCountry)}&currency=${encodeURIComponent(currentCurrency)}&channel=${channel}`, { cache: 'default' });
    if (res.ok) {
      const data = await res.json();
      const list = data.data || data || [];
      if (Array.isArray(list) && list.length > 0) {
        switchBanks = list;
        mergeBanks();
        return;
      }
    }
  } catch (err) {
    console.warn('Direct fetchInstitutions failed:', err.message);
  }

  switchBanks = [];
  mergeBanks();
}

function normalizeBankName(name) {
  return name.toLowerCase()
    .replace(/\b(bank|plc|limited|ltd|inc|corp|co\.?|ng)\b/g, '')
    .replace(/[^a-z0-9]/g, '')
    .trim();
}

function mergeBanks() {
  const byNorm = {};

  // Seed with DEFAULT_NIGERIAN_BANKS ONLY when country is Nigeria
  if (currentCountry === 'NG') {
    for (const b of DEFAULT_NIGERIAN_BANKS) {
      if (!b || !b.name) continue;
      const norm = normalizeBankName(b.name);
      if (norm) byNorm[norm] = { ...b, switchCode: b.code || '', pajId: b.id || b.pajId || b.code || '' };
    }
  }

  // Merge Switch institutions / networks
  for (const b of switchBanks) {
    if (!b || !b.name) continue;
    const norm = normalizeBankName(b.name);
    if (!norm) continue;
    if (byNorm[norm]) {
      byNorm[norm].switchCode = b.code;
      if (!byNorm[norm].code) byNorm[norm].code = b.code;
    } else {
      byNorm[norm] = {
        name: b.name,
        code: b.code,
        switchCode: b.code,
        pajId: ''
      };
    }
  }

  // Merge PAJ banks ONLY for Nigeria
  if (currentCountry === 'NG') {
    for (const b of pajBanks) {
      if (!b || !b.name) continue;
      const norm = normalizeBankName(b.name);
      if (!norm) continue;
      const targetPajId = b.id || b.code || '';
      if (byNorm[norm]) {
        byNorm[norm].pajId = targetPajId;
        if (!byNorm[norm].code) byNorm[norm].code = b.code;
      } else {
        // Try fuzzy match
        let matched = false;
        for (const key of Object.keys(byNorm)) {
          if (norm.includes(key) || key.includes(norm)) {
            byNorm[key].pajId = targetPajId;
            matched = true;
            break;
          }
        }
        if (!matched) {
          byNorm[norm] = {
            name: b.name,
            code: b.code,
            switchCode: '',
            pajId: targetPajId
          };
        }
      }
    }
  }

  const merged = Object.values(byNorm).filter(b => b && b.name);
  cachedBanks = (merged.length > 0 ? merged : (currentCountry === 'NG' ? [...DEFAULT_NIGERIAN_BANKS] : [])).sort((a, b) => (a.name || '').localeCompare(b.name || ''));
  populateBanks();
  populateBuyPayerNetworks();
}

const TOP_BANK_CODES = ['100004', '000014', '000013', '000015', '000016', '000004', '000007', '000018', '000017', '000001', '000010', '000008', '000003', '000012', '000002', '000011'];

// The bank/network sheet. The header and search box are built once per mode and kept, and typing
// only redraws the list: rebuilding the box on every keystroke replaced the focused input, which
// closed the phone keyboard after one letter. With no filter given, whatever is typed is kept.
function populateBanks(filter) {
  const container = document.getElementById('sell-bank-options');
  if (!container) return;

  const isMoMo = typeof isMobileMoneyCountry === 'function' && isMobileMoneyCountry(currentCountry);
  const mode = isMoMo ? 'momo' : 'bank';
  const headerTitle = isMoMo ? 'Choose mobile network' : 'Choose bank';
  const searchPlaceholder = isMoMo ? 'Search network / provider...' : 'Search banks...';
  const emptyMessage = isMoMo ? 'No mobile networks available' : 'No banks available';

  let input = document.getElementById('bank-filter');
  let listContainer = document.getElementById('bank-list-items');
  if (!input || !listContainer || !container.contains(input) || container.dataset.mode !== mode) {
    container.dataset.mode = mode;
    container.innerHTML = `
    <div class="dropdown-header shrink-0 p-3 border-b border-gray-100 dark:border-slate-800 bg-white dark:bg-slate-900">
      <div class="flex items-center gap-2 mb-2 md:hidden">
        <span class="text-sm font-bold text-gray-900 dark:text-white flex-1 px-1">${headerTitle}</span>
        <button onclick="closeAllDropdowns()" class="p-1.5 hover:bg-gray-100 dark:hover:bg-slate-800 rounded-full text-gray-500 dark:text-gray-400" aria-label="Close">
          <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg>
        </button>
      </div>
      <div class="relative">
        <input type="search" id="bank-filter" placeholder="${searchPlaceholder}" autocomplete="off" autocorrect="off" autocapitalize="off" spellcheck="false" enterkeyhint="search"
          class="w-full px-3 py-2.5 text-base sm:text-sm border border-gray-200 dark:border-slate-700 rounded-xl outline-none focus:border-velcro-green bg-gray-50 dark:bg-slate-800 dark:text-white transition-all"
          oninput="populateBanks(this.value)" onclick="event.stopPropagation()">
      </div>
    </div>
    <div id="bank-list-items" class="flex-1 overflow-y-auto min-h-0 -webkit-overflow-scrolling-touch overscroll-contain"></div>
  `;
    input = document.getElementById('bank-filter');
    listContainer = document.getElementById('bank-list-items');
    // A finger dragging the list closes the keyboard so more banks are visible. Scroll events
    // alone don't: the list also scrolls when it's redrawn or when the keyboard resizes the sheet.
    let startY = 0;
    listContainer.addEventListener('touchstart', (e) => {
      if (e.touches && e.touches[0]) startY = e.touches[0].clientY;
    }, { passive: true });
    listContainer.addEventListener('touchmove', (e) => {
      if (e.touches && e.touches[0] && Math.abs(e.touches[0].clientY - startY) > 6 && document.activeElement === input) {
        input.blur();
      }
    }, { passive: true });
  }
  if (filter === undefined) filter = input.value || '';
  listContainer.scrollTop = 0;
  let banks = (cachedBanks && cachedBanks.length > 0) ? cachedBanks : (currentCountry === 'NG' ? DEFAULT_NIGERIAN_BANKS : []);
  banks = banks.filter(b => b && b.name);
  if (banks.length === 0) {
    listContainer.innerHTML = `<div class="p-4 text-center text-gray-400 text-xs flex flex-col items-center gap-2">
      <i data-lucide="alert-circle" class="w-5 h-5 opacity-50"></i>
      <span>${emptyMessage}</span>
    </div>`;
    safeLucideInit();
    return;
  }

  banks = [...banks].sort((a, b) => {
    if (currentCountry === 'NG') {
      const aTop = TOP_BANK_CODES.indexOf(a.code);
      const bTop = TOP_BANK_CODES.indexOf(b.code);
      if (aTop !== -1 && bTop !== -1) return aTop - bTop;
      if (aTop !== -1) return -1;
      if (bTop !== -1) return 1;
    }
    return (a.name || '').localeCompare(b.name || '');
  });

  const term = filter.trim().toLowerCase();
  if (term) {
    banks = banks.filter(b => (b.name || '').toLowerCase().includes(term));
  }

  // Deduplicate banks by code
  const uniqueBanks = [];
  const seenCodes = new Set();
  for (const b of banks) {
    if (!seenCodes.has(b.code)) {
      uniqueBanks.push(b);
      seenCodes.add(b.code);
    }
  }
  banks = uniqueBanks;

  let html = '';
  let topCount = 0;
  banks.forEach((b, i) => {
    const isTop = (currentCountry === 'NG') && TOP_BANK_CODES.includes(b.code);
    if (currentCountry === 'NG' && !isTop && topCount > 0 && topCount < 16 && !term) {
      html += `<div class="px-3 py-1.5 text-[10px] font-bold text-gray-400 dark:text-gray-500 uppercase tracking-wider bg-gray-50 dark:bg-slate-800/80 border-y border-gray-100 dark:border-slate-800">More Banks</div>`;
      topCount = 99;
    }
    if (isTop) topCount++;
    const safeName = escapeHtml(b.name || '');
    const sc = escapeHtml(b.switchCode || '');
    const pj = escapeHtml(b.pajId || '');
    const safeCode = escapeHtml(b.code || '');
    const logoUrl = typeof getBankLogoUrl === 'function' ? getBankLogoUrl(b) : '/logos/banks/generic-bank.svg';
    html += `
      <div class="custom-option flex items-center gap-3 px-3 py-2.5 hover:bg-gray-50 dark:hover:bg-slate-800 transition-colors cursor-pointer"
           data-bank-code="${safeCode}" data-bank-name="${safeName}" data-switch-code="${sc}" data-paj-id="${pj}" data-bank-logo="${logoUrl}">
        <div class="w-6 h-6 rounded-full bg-white dark:bg-slate-700 border border-gray-100 dark:border-slate-600 flex items-center justify-center overflow-hidden shrink-0 shadow-2xs p-0.5">
          <img src="${logoUrl}" class="w-full h-full object-contain" alt="" onerror="this.src='/logos/banks/generic-bank.svg'">
        </div>
        <span class="font-medium text-sm text-gray-800 dark:text-gray-200 truncate flex-1 min-w-0">${safeName}</span>
      </div>`;
  });

  if (banks.length === 0) {
    html += `<div class="custom-option text-gray-400 p-3 text-sm">${isMoMo ? 'No networks found' : 'No banks found'}</div>`;
  }
  listContainer.innerHTML = html;
  if (typeof renderSavedAccounts === 'function') renderSavedAccounts(); // this country's saved accounts
}

function openCountryPicker() {
  const isBuy = !document.getElementById('form-buy')?.classList.contains('hidden');
  const provider = isBuy ? (typeof buyProvider !== 'undefined' ? buyProvider : 'switch') : (typeof sellProvider !== 'undefined' ? sellProvider : 'switch');
  if (provider !== 'switch') {
    if (typeof showToast === 'function') {
      showToast('This asset settles in Naira (NGN). Multi-currency is available on select coins.', 'info');
    }
    return;
  }

  if (typeof pushModalHistory === 'function') pushModalHistory('countryPicker');
  const modal = document.getElementById('country-picker-modal');
  if (modal) {
    const card = modal.querySelector('.country-picker-card');
    if (card) {
      card.style.transform = '';
      card.style.transition = '';
    }
    modal.classList.remove('hidden');
    modal.classList.add('flex');
    document.body.style.overflow = 'hidden';
  }
  const search = document.getElementById('country-search-input');
  if (search) {
    search.value = '';
    if (window.innerWidth >= 768) {
      setTimeout(() => search.focus(), 60);
    }
  }
  renderCountryPicker();
}

function closeCountryPicker() {
  if (typeof popModalHistory === 'function') popModalHistory('countryPicker');
  const modal = document.getElementById('country-picker-modal');
  if (modal) {
    const card = modal.querySelector('.country-picker-card');
    if (card) {
      card.style.transform = '';
      card.style.transition = '';
    }
    modal.classList.add('hidden');
    modal.classList.remove('flex');
    document.body.style.overflow = '';
  }
}

function filterCountryList(query) {
  renderCountryPicker(query);
}

function renderCountryPicker(filter = '') {
  const container = document.getElementById('country-picker-list');
  if (!container) return;

  const q = (filter || '').trim().toLowerCase();
  const matched = SUPPORTED_COUNTRIES.filter(c => 
    !q || c.name.toLowerCase().includes(q) || c.currency.toLowerCase().includes(q) || c.code.toLowerCase().includes(q)
  );

  if (!matched.length) {
    container.innerHTML = '<div class="p-8 text-center text-xs text-gray-400">No matching countries found</div>';
    return;
  }

  const onBuy = isBuyTabOpen();

  function renderRow(c) {
    const isSelected = c.code === currentCountry;
    const isEnabled = isCountryEnabled(c.code);
    const sellOnly = isEnabled && onBuy && c.buy === false;
    const status = !isEnabled ? 'Coming soon' : (sellOnly ? 'Crypto to bank only' : 'Available');

    return `
      <div onclick="selectCountry('${c.code}')"
        class="asset-picker-item ${isSelected ? 'selected' : ''} ${isEnabled && !sellOnly ? '' : 'opacity-60 cursor-not-allowed'}"
        title="${c.name} (${status})">
        <img src="${c.flag}" class="asset-picker-logo" alt="${c.code}">
        <div class="asset-picker-info">
          <div class="asset-picker-symbol">${c.name}</div>
          <div class="asset-picker-name">${status}</div>
        </div>
        <div class="flex items-center gap-2">
          <span class="text-xs font-semibold text-gray-500 dark:text-gray-400 font-mono">${c.currency}</span>
          ${isSelected ? '<svg class="w-4 h-4 text-velcro-green-dark dark:text-velcro-green shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg>' : (isEnabled ? '' : '<svg class="w-3.5 h-3.5 text-gray-400 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>')}
        </div>
      </div>
    `;
  }

  // If searching, display search results directly
  if (q) {
    container.innerHTML = matched.map(renderRow).join('');
    return;
  }

  // If no search, categorize cleanly: Available Currencies vs Coming Soon
  const enabled = matched.filter(c => isCountryEnabled(c.code));
  const upcoming = matched.filter(c => !isCountryEnabled(c.code));

  let html = '';
  if (enabled.length) {
    html += '<div class="asset-picker-divider">Supported Currencies</div>';
    html += enabled.map(renderRow).join('');
  }
  if (upcoming.length) {
    html += '<div class="asset-picker-divider">Coming Soon</div>';
    html += upcoming.map(renderRow).join('');
  }
  container.innerHTML = html;
}

async function selectCountry(code) {
  const isBuy = !document.getElementById('form-buy')?.classList.contains('hidden');
  // A naira-only coin (HostFi/PAJ) no longer blocks the switch: it's swapped for one this country offers below.
  const coinBefore = isBuy ? currentBuyAsset : currentSellAsset;

  const cfg = getCountryConfig(code);
  if (!isCountryEnabled(code)) {
    if (typeof showToast === 'function') {
      showToast(`${cfg.name} (${cfg.currency}) is coming soon!`, 'info');
    }
    return;
  }
  if (isBuy && cfg.buy === false) {
    if (typeof showToast === 'function') {
      showToast(`${cfg.currency} isn't available for bank to crypto yet. You can still send crypto and get paid in ${cfg.currency}.`, 'info');
    }
    return;
  }

  currentCountry = cfg.code;
  currentCurrency = cfg.currency;
  const payerNum = document.getElementById('buy-payer-number');
  if (payerNum) payerNum.value = '';
  validateBuyPayer();

  closeCountryPicker();

  // Coins from naira-only providers (HostFi, PAJ) come and go with Nigeria: redraw both lists and,
  // if the chosen coin isn't offered in this country, switch to one that is.
  if (typeof renderSellAssetList === 'function') renderSellAssetList();
  if (typeof renderBuyAssetList === 'function') renderBuyAssetList();
  if (typeof ensureActiveAssetsSelected === 'function') ensureActiveAssetsSelected();
  const coinAfter = isBuy ? currentBuyAsset : currentSellAsset;
  if (coinBefore && coinAfter && coinBefore !== coinAfter && typeof showToast === 'function') {
    showToast(`${coinBefore} is only available with naira, so we switched you to ${coinAfter}.`, 'info');
  }

  updateCurrencySymbols();

  // Reset banks / institutions for new country
  cachedBanks = (currentCountry === 'NG') ? [...DEFAULT_NIGERIAN_BANKS] : [];
  countryRequirements = {};
  currentBankCode = '';
  currentBankSwitchCode = '';
  currentBankPajId = '';
  currentBankName = '';

  const bankDisplay = document.getElementById('sell-bank-display');
  if (bankDisplay) {
    const isMoMo = isMobileMoneyCountry(cfg.code);
    bankDisplay.innerHTML = `<span class="text-gray-400" id="sell-bank-placeholder">${isMoMo ? 'Select network / provider' : 'Select your bank'}</span>`;
  }
  const bankNum = document.getElementById('sell-bank-number');
  if (bankNum) bankNum.value = '';
  const accName = document.getElementById('sell-account-name');
  if (accName) accName.value = '';
  const nameWrap = document.getElementById('sell-name-wrap');
  if (nameWrap) nameWrap.classList.add('hidden');
  const bankError = document.getElementById('sell-bank-error');
  if (bankError) bankError.classList.add('hidden');

  if (typeof fetchRequirements === 'function') {
    await fetchRequirements();
  }
  if (typeof fetchInstitutions === 'function') {
    await fetchInstitutions();
  } else if (typeof populateBanks === 'function') {
    populateBanks();
  }

  // Force rate refresh for both directions
  if (typeof fetchRate === 'function') {
    fetchRate('OFFRAMP');
    fetchRate('ONRAMP');
  }

  if (typeof calculateSell === 'function') calculateSell();
  if (typeof calculateBuy === 'function') calculateBuy();
}

let lastModalClose = 0;

document.addEventListener('click', (e) => {
  // A native <select> (the mobile money Network box) opens its own picker; closing menus here
  // would take its focus, and Android closes the picker the moment it loses focus.
  if (e.target.closest('select')) return;
  const isSelect = e.target.closest('.custom-select');
  const isOption = e.target.closest('.custom-option');
  const isDropdown = e.target.closest('.custom-select-options');
  const isAssetModal = e.target.closest('.asset-picker-modal');
  const isAssetPill = e.target.closest('.asset-pill');

  if (isAssetModal || isAssetPill) {
    return;
  }

  if ((!isSelect && !isDropdown) || isOption) {
    closeAllDropdowns();
  }
});

document.addEventListener('keydown', (e) => {
  if (e.key === 'Escape') closeAllDropdowns();
});

let lastWindowWidth = window.innerWidth;
let resizeTimeout;
window.addEventListener('resize', () => {
  // Only close dropdowns if window WIDTH changes (e.g. screen orientation or desktop window resize).
  // Ignore height changes caused by mobile soft keyboard popups.
  if (Math.abs(window.innerWidth - lastWindowWidth) > 10) {
    lastWindowWidth = window.innerWidth;
    clearTimeout(resizeTimeout);
    resizeTimeout = setTimeout(closeAllDropdowns, 100);
  }
});
