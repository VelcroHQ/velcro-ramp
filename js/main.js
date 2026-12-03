// Velcro Convert — boot, navigation menu and menu sheets. Loaded last so every feature file is defined first.

(async function init() {
  checkLoginState();
  populateBanks();

  // Back/forward and reload guards are registered before any network call, so a slow or failing
  // request can never leave the page without them.
  window.addEventListener('popstate', onHistoryBack);
  window.addEventListener('beforeunload', (e) => {
    if (typeof hasUnsavedRampChanges === 'function' && hasUnsavedRampChanges()) {
      e.preventDefault();
      e.returnValue = '';
    }
  });
  document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape' && typeof closeTopOpenModal === 'function') closeTopOpenModal();
  });

  initSheetDraggable('country-picker-modal', closeCountryPicker, '#country-picker-list');
  initSheetDraggable('support-modal', closeSupportModal);
  initSheetDraggable('vip-modal', closeVipModal);
  initSheetDraggable('payment-modal', closePaymentModal);

  openFromHash();

  await fetchRequirements();
  fetchInstitutions();
})();

function onHistoryBack() {
  if (typeof _poppingModal !== 'undefined') _poppingModal = false;
  if (_isNavBackTracking) {
    _isNavBackTracking = false;
    return;
  }

  // An open menu or sheet closes first, without leaving the page.
  if (typeof getTopOpenModal === 'function' && getTopOpenModal()) {
    closeTopOpenModal();
    return;
  }

  // On a payment screen, confirm before throwing the order details away.
  const buyGen = document.getElementById('buy-generated-account');
  const sellGen = document.getElementById('sell-generated-address');
  const isBuyActive = buyGen && !buyGen.classList.contains('hidden');
  const isSellActive = sellGen && !sellGen.classList.contains('hidden');
  if (isBuyActive || isSellActive) {
    if (confirm('Leave this order? Your current payment details will be closed.')) {
      if (isBuyActive && typeof resetBuyTransaction === 'function') resetBuyTransaction();
      if (isSellActive && typeof resetSellTransaction === 'function') resetSellTransaction();
    } else if (typeof pushOrderHistory === 'function') {
      pushOrderHistory(isBuyActive ? 'buy' : 'sell');
    }
  }
}

// Deep links: ramp.usevelcro.com/#support, #history, #rewards, #vip, #payment, #merchant
function openFromHash() {
  const hash = (window.location.hash || '').replace('#', '').toLowerCase();
  if (!hash) return;
  if (hash === 'merchant' || hash === 'earn') {
    window.location.href = 'https://merchant.usevelcro.com/';
    return;
  }
  if (['payment', 'vip', 'rewards', 'history', 'support'].includes(hash)) {
    history.replaceState(history.state, '', window.location.pathname + window.location.search);
    handleMenuClick(hash);
  }
}

// --- Menu (drawer on phones/tablets, inline links on desktop) ---

function isNavMenuOpen() {
  const drawer = document.getElementById('nav-menu-dropdown');
  return !!drawer && !drawer.classList.contains('hidden');
}

function toggleNavMenu() {
  if (isNavMenuOpen()) closeNavMenu();
  else openNavMenu();
}

function renderMenuAccount() {
  const card = document.getElementById('menu-user-card');
  const logout = document.getElementById('menu-logout-btn');
  const email = (localStorage.getItem('velcro_user_email') || '').trim();
  if (logout) logout.classList.toggle('hidden', !email);
  if (!card) return;

  if (!email) {
    card.innerHTML = `
      <p class="text-sm font-semibold text-velcro-navy dark:text-white">Add your email</p>
      <p class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">See your orders and rewards, and get receipts.</p>
      <button type="button" onclick="closeNavMenu(); promptLoginOverlay();"
        class="mt-3 w-full h-10 rounded-xl bg-velcro-green hover:bg-velcro-green-dark text-velcro-navy text-sm font-bold transition-colors">Login</button>`;
    return;
  }
  card.innerHTML = `
    <div class="flex items-center gap-3">
      <span class="drawer-avatar"></span>
      <div class="min-w-0 flex-1">
        <p class="text-[11px] text-gray-500 dark:text-gray-400">Signed in as</p>
        <p class="drawer-email text-sm font-semibold text-velcro-navy dark:text-white truncate"></p>
      </div>
      <button type="button" onclick="closeNavMenu(); openProfile();"
        class="shrink-0 h-8 px-3 rounded-lg text-xs font-semibold text-velcro-navy dark:text-velcro-green bg-velcro-green/15 hover:bg-velcro-green/25 transition-colors">Profile</button>
    </div>`;
  card.querySelector('.drawer-avatar').textContent = email.slice(0, 2).toUpperCase();
  card.querySelector('.drawer-email').textContent = email;
}

function openNavMenu() {
  const drawer = document.getElementById('nav-menu-dropdown');
  if (!drawer) return;
  renderMenuAccount();
  if (typeof pushModalHistory === 'function') pushModalHistory('navMenu');
  drawer.classList.remove('hidden');
  document.getElementById('nav-menu-backdrop')?.classList.remove('hidden');
  document.getElementById('nav-menu-toggle')?.setAttribute('aria-expanded', 'true');
  document.body.style.overflow = 'hidden';
}

// keepHistory: the caller is about to open another sheet, which takes over the menu's history entry.
function closeNavMenu(keepHistory) {
  if (!isNavMenuOpen()) return;
  if (!keepHistory && typeof popModalHistory === 'function') popModalHistory('navMenu');
  document.getElementById('nav-menu-dropdown')?.classList.add('hidden');
  document.getElementById('nav-menu-backdrop')?.classList.add('hidden');
  document.getElementById('nav-menu-toggle')?.setAttribute('aria-expanded', 'false');
  document.body.style.overflow = '';
}

function handleMenuClick(action) {
  const email = (localStorage.getItem('velcro_user_email') || '').trim();
  const opensSheet = action !== 'swap';
  closeNavMenu(opensSheet);

  switch (action) {
    case 'swap':
      document.getElementById('convert')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
      break;
    case 'payment':
      openPaymentModal();
      break;
    case 'vip':
      openVipModal();
      break;
    case 'support':
      openSupportModal();
      break;
    case 'history':
      if (!email) promptLoginOverlay(showHistoryModal);
      else showHistoryModal();
      break;
    case 'rewards':
      if (!email) promptLoginOverlay(openProfile);
      else openProfile();
      break;
  }
}

// --- Menu sheets: Payments, VIP desk, Support ---

function openSheetModal(id, historyName) {
  const modal = document.getElementById(id);
  if (!modal) return;
  if (typeof pushModalHistory === 'function') pushModalHistory(historyName);
  const card = modal.querySelector('.asset-picker-sheet');
  if (card) {
    card.style.transform = '';
    card.style.transition = '';
  }
  modal.classList.remove('hidden');
  modal.classList.add('flex');
  document.body.style.overflow = 'hidden';
}

function closeSheetModal(id, historyName) {
  const modal = document.getElementById(id);
  if (!modal || modal.classList.contains('hidden') || !modal.classList.contains('flex')) return;
  if (typeof popModalHistory === 'function') popModalHistory(historyName);
  modal.classList.add('hidden');
  modal.classList.remove('flex');
  document.body.style.overflow = '';
}

function openSupportModal() { openSheetModal('support-modal', 'support'); }
function closeSupportModal() { closeSheetModal('support-modal', 'support'); }
function openPaymentModal() { openSheetModal('payment-modal', 'payment'); }
function closePaymentModal() { closeSheetModal('payment-modal', 'payment'); }
function openVipModal() { openSheetModal('vip-modal', 'vip'); }
function closeVipModal() { closeSheetModal('vip-modal', 'vip'); }

// --- Install app ---

var _deferredInstallPrompt = null;
window.addEventListener('beforeinstallprompt', (e) => {
  e.preventDefault();
  _deferredInstallPrompt = e;
});

async function triggerPwaInstall() {
  closeNavMenu();
  if (_deferredInstallPrompt) {
    try {
      _deferredInstallPrompt.prompt();
      const choice = await _deferredInstallPrompt.userChoice;
      _deferredInstallPrompt = null;
      if (choice && choice.outcome === 'accepted') showToast('Velcro was added to your device', 'success');
    } catch (e) {
      console.warn('Install prompt failed:', e);
    }
    return;
  }
  const isIos = /iphone|ipad|ipod/i.test(navigator.userAgent || '');
  showToast(isIos
    ? 'In Safari, tap Share, then "Add to Home Screen".'
    : 'Open your browser menu and choose "Install app" or "Add to Home Screen".', 'info');
}

// --- Info button (desktop) and tour ---

function toggleInfoMenu() {
  document.getElementById('info-menu')?.classList.toggle('hidden');
}

document.addEventListener('click', (e) => {
  const widget = document.getElementById('info-widget');
  const menu = document.getElementById('info-menu');
  if (widget && menu && !widget.contains(e.target)) menu.classList.add('hidden');
});

const TOUR_STEPS = [
  {
    target: '#convert',
    title: 'Welcome to Velcro',
    text: 'Buy and sell USDT, USDC, BTC, ETH and SOL with naira. Sells are paid straight to your bank account.'
  },
  {
    target: '#form-sell',
    title: 'Sell or buy',
    text: 'Sell crypto to receive naira in your bank, or buy crypto by paying with a bank transfer.'
  },
  {
    target: '#sell-send-panel',
    title: 'Pick a coin and network',
    text: 'Choose the coin and the blockchain network you will send on. Crypto sent on a different network cannot be recovered.'
  },
  {
    target: '#sell-bank-wrap',
    title: 'Add your bank account',
    text: 'Enter your account number. We look up the account name so you can check it before you send anything.'
  },
  {
    target: '#sell-btn',
    title: 'Send and get paid',
    text: 'Tap "Get deposit address" and send your crypto. Your naira is paid out once the deposit is confirmed.'
  }
];

let _currentTourStep = 0;

function startExchangeTour() {
  closeNavMenu();
  if (typeof pushModalHistory === 'function') pushModalHistory('tour');
  showTourStep(0);
}

function showTourStep(index) {
  if (index >= TOUR_STEPS.length) {
    endExchangeTour();
    return;
  }
  _currentTourStep = index;
  const step = TOUR_STEPS[index];
  document.getElementById('tour-title').textContent = step.title;
  document.getElementById('tour-text').textContent = step.text;
  document.getElementById('tour-step-counter').textContent = `${index + 1} of ${TOUR_STEPS.length}`;
  document.getElementById('tour-next-btn').textContent = index === TOUR_STEPS.length - 1 ? 'Done' : 'Next';
  document.querySelector(step.target)?.scrollIntoView({ behavior: 'smooth', block: 'center' });
  const overlay = document.getElementById('tour-overlay');
  overlay.classList.remove('hidden');
  overlay.classList.add('flex');
}

function nextTourStep() { showTourStep(_currentTourStep + 1); }
function prevTourStep() { if (_currentTourStep > 0) showTourStep(_currentTourStep - 1); }

function endExchangeTour() {
  const overlay = document.getElementById('tour-overlay');
  if (!overlay || overlay.classList.contains('hidden')) return;
  if (typeof popModalHistory === 'function') popModalHistory('tour');
  overlay.classList.add('hidden');
  overlay.classList.remove('flex');
}

/**
 * Swipe-down-to-close for bottom sheets on phones. Dragging starts on the sheet header, or on the
 * list when it is already scrolled to the top.
 */
function initSheetDraggable(modalId, closeFn, scrollableSelector) {
  const modal = document.getElementById(modalId);
  const card = modal && modal.querySelector('.asset-picker-sheet');
  if (!card) return;
  const header = card.querySelector('.asset-picker-header') || card.firstElementChild;
  const scrollable = scrollableSelector ? card.querySelector(scrollableSelector) : null;

  let startY = 0;
  let lastY = 0;
  let startTime = 0;
  let dragging = false;

  function begin(y) {
    if (window.innerWidth >= 640) return;
    startY = lastY = y;
    startTime = Date.now();
    dragging = true;
    card.style.transition = 'none';
  }

  function move(y) {
    if (!dragging) return;
    lastY = y;
    const dy = y - startY;
    card.style.transform = `translateY(${dy > 0 ? dy : dy * 0.15}px)`;
  }

  function end() {
    if (!dragging) return;
    dragging = false;
    const dy = lastY - startY;
    const velocity = dy / Math.max(1, Date.now() - startTime);
    card.style.transition = 'transform 0.22s cubic-bezier(0.16, 1, 0.3, 1)';
    if (dy > 70 || (dy > 20 && velocity > 0.35)) {
      card.style.transform = 'translateY(110%)';
      setTimeout(() => {
        card.style.transform = '';
        card.style.transition = '';
        closeFn();
      }, 200);
    } else {
      card.style.transform = 'translateY(0)';
      setTimeout(() => { card.style.transition = ''; }, 220);
    }
  }

  header.addEventListener('touchstart', (e) => {
    if (e.target.closest('button, input, a') || e.touches.length !== 1) return;
    begin(e.touches[0].clientY);
  }, { passive: true });

  if (scrollable) {
    let touchStartY = 0;
    scrollable.addEventListener('touchstart', (e) => {
      if (e.touches.length === 1) touchStartY = e.touches[0].clientY;
    }, { passive: true });
    scrollable.addEventListener('touchmove', (e) => {
      if (e.touches.length !== 1 || dragging) return;
      if (scrollable.scrollTop <= 0 && e.touches[0].clientY - touchStartY > 10) begin(touchStartY);
    }, { passive: true });
  }

  card.addEventListener('touchmove', (e) => {
    if (!dragging || e.touches.length !== 1) return;
    if (e.cancelable) e.preventDefault();
    move(e.touches[0].clientY);
  }, { passive: false });
  card.addEventListener('touchend', end);
  card.addEventListener('touchcancel', end);
}
