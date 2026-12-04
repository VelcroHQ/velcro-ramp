// Saved payout accounts: "Pay to my OPay ••6789" in one tap on the sell form.
// Accounts are kept on this device after a sell is started (the name was already checked), and once
// the customer has verified their email (order history, referrals), the accounts their past paid
// orders went to are added from the server. "Forget" hides an account on this device.

const SAVED_ACCOUNTS_KEY = 'velcro_saved_accounts';
const SAVED_ACCOUNTS_HIDDEN_KEY = 'velcro_saved_accounts_hidden';
const SAVED_ACCOUNTS_MAX = 6;
let serverSavedAccounts = [];

function savedAccountsRead(key) {
  try {
    const v = JSON.parse(localStorage.getItem(key) || '[]');
    return Array.isArray(v) ? v : [];
  } catch (e) {
    return [];
  }
}

function savedAccountsWrite(key, list) {
  try { localStorage.setItem(key, JSON.stringify(list)); } catch (e) { /* private mode: nothing saved */ }
}

const savedAccountKey = a => [a.country || '', String(a.bank_code || a.bank_name || '').toLowerCase(), a.number || ''].join('|');

// Called by the sell button once the account name is verified.
function rememberSellAccount(number, name) {
  if (!number || typeof currentCountry === 'undefined') return;
  const acc = {
    country: currentCountry,
    bank_name: typeof currentBankName !== 'undefined' ? currentBankName : '',
    bank_code: (typeof currentBankSwitchCode !== 'undefined' && currentBankSwitchCode) || (typeof currentBankCode !== 'undefined' ? currentBankCode : '') || '',
    paj_id: typeof currentBankPajId !== 'undefined' ? currentBankPajId : '',
    number: String(number),
    name: String(name || ''),
    used: Date.now(),
  };
  const key = savedAccountKey(acc);
  const list = savedAccountsRead(SAVED_ACCOUNTS_KEY).filter(a => savedAccountKey(a) !== key);
  list.unshift(acc);
  savedAccountsWrite(SAVED_ACCOUNTS_KEY, list.slice(0, SAVED_ACCOUNTS_MAX));
  savedAccountsWrite(SAVED_ACCOUNTS_HIDDEN_KEY, savedAccountsRead(SAVED_ACCOUNTS_HIDDEN_KEY).filter(k => k !== key));
}

function forgetSavedAccount(key) {
  savedAccountsWrite(SAVED_ACCOUNTS_KEY, savedAccountsRead(SAVED_ACCOUNTS_KEY).filter(a => savedAccountKey(a) !== key));
  const hidden = savedAccountsRead(SAVED_ACCOUNTS_HIDDEN_KEY);
  if (!hidden.includes(key)) hidden.push(key);
  savedAccountsWrite(SAVED_ACCOUNTS_HIDDEN_KEY, hidden.slice(-50));
  renderSavedAccounts();
}

// This country's accounts: this device's first (most recent), then the verified email's past payouts.
function savedAccountsForCountry() {
  if (typeof currentCountry === 'undefined') return [];
  const hidden = new Set(savedAccountsRead(SAVED_ACCOUNTS_HIDDEN_KEY));
  const seen = new Set();
  return [...savedAccountsRead(SAVED_ACCOUNTS_KEY), ...serverSavedAccounts].filter(a => {
    const key = savedAccountKey(a);
    if (!a || a.country !== currentCountry || !a.number || hidden.has(key) || seen.has(key)) return false;
    seen.add(key);
    return true;
  }).slice(0, SAVED_ACCOUNTS_MAX);
}

function findBankForSavedAccount(a) {
  const banks = (typeof cachedBanks !== 'undefined' && Array.isArray(cachedBanks)) ? cachedBanks : [];
  const code = String(a.bank_code || '');
  const name = String(a.bank_name || '').toLowerCase();
  return banks.find(b => code && (b.switchCode === code || b.code === code))
    || banks.find(b => a.paj_id && b.pajId === a.paj_id)
    || banks.find(b => name && String(b.name || '').toLowerCase() === name)
    || null;
}

function useSavedAccount(key) {
  const a = savedAccountsForCountry().find(x => savedAccountKey(x) === key);
  if (!a) return;
  const bank = findBankForSavedAccount(a);
  if (!bank) {
    showToast(`${a.bank_name || 'That bank'} isn't available for this coin right now. Choose another account or bank.`, 'warning');
    return;
  }
  const option = [...document.querySelectorAll('#sell-bank-options .custom-option')]
    .find(o => o.dataset.bankName === bank.name) || null;
  selectSellBank(bank.name, bank.switchCode, bank.pajId, option);
  const input = document.getElementById('sell-bank-number');
  if (input) input.value = a.number;
  validateAccount();
  if (typeof updateStepIndicators === 'function') updateStepIndicators('OFFRAMP');
  document.querySelectorAll('.saved-account-chip').forEach(c => c.classList.toggle('is-selected', c.dataset.key === key));
}

function renderSavedAccounts() {
  const panel = document.getElementById('sell-bank-wrap')?.closest('.input-panel');
  if (!panel) return;
  let box = document.getElementById('saved-accounts');
  const list = savedAccountsForCountry();
  if (!list.length) {
    box?.remove();
    return;
  }
  if (!box) {
    box = document.createElement('div');
    box.id = 'saved-accounts';
    box.className = 'saved-accounts';
    panel.prepend(box);
  }
  const isMoMo = typeof isMobileMoneyCountry === 'function' && isMobileMoneyCountry(currentCountry);
  const esc = typeof escapeHtml === 'function' ? escapeHtml : (s => String(s || ''));
  box.innerHTML = `<p class="saved-accounts-title">${isMoMo ? 'Your saved numbers' : 'Your saved accounts'}</p>
    <div class="saved-accounts-list">${list.map(a => {
      const key = savedAccountKey(a);
      const bankName = a.bank_name || findBankForSavedAccount(a)?.name || (isMoMo ? 'Mobile money' : 'Account');
      const logo = typeof getBankLogoUrl === 'function' ? getBankLogoUrl({ name: bankName, switchCode: a.bank_code, code: a.bank_code }) : '/logos/banks/generic-bank.svg';
      return `<div class="saved-account-chip" data-key="${esc(key)}">
        <button type="button" class="saved-account-use" onclick="useSavedAccount(this.parentElement.dataset.key)" title="Pay to this account">
          <img src="${esc(logo)}" alt="" onerror="this.src='/logos/banks/generic-bank.svg'">
          <span class="saved-account-text">
            <span class="saved-account-bank">${esc(bankName)} ••${esc(String(a.number).slice(-4))}</span>
            ${a.name ? `<span class="saved-account-name">${esc(a.name)}</span>` : ''}
          </span>
        </button>
        <button type="button" class="saved-account-forget" onclick="forgetSavedAccount(this.parentElement.dataset.key)" aria-label="Forget ${esc(bankName)} ending ${esc(String(a.number).slice(-4))}">×</button>
      </div>`;
    }).join('')}</div>`;
}

// Past payout accounts for a verified email (no code is asked for here: only when already verified).
async function loadServerSavedAccounts() {
  if (typeof refToken !== 'function' || typeof profileEmail !== 'function') return;
  const email = profileEmail();
  const token = refToken();
  if (!email || !token) return;
  try {
    const res = await fetch(`${API_BASE}/api/saved-accounts?email=${encodeURIComponent(email)}`, { headers: { 'X-Ref-Token': token } });
    const p = await res.json().catch(() => ({}));
    if (res.ok && p.data && Array.isArray(p.data.accounts)) {
      serverSavedAccounts = p.data.accounts;
      renderSavedAccounts();
    }
  } catch (e) { /* offline: device accounts still show */ }
}

document.addEventListener('DOMContentLoaded', () => {
  renderSavedAccounts();
  loadServerSavedAccounts();
});
