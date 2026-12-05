// Velcro Convert — Order lifecycle: create, deposit details, confirm, status polling, reset.
// Classic script sharing globals with the other files in /js; load order is set in index.html.

function renderBuyBankDisplay(bankName) {
  const el = document.getElementById('buy-bank-name');
  if (!el) return;
  const safeName = escapeHtml(bankName || '-');
  if (!bankName || bankName === '-') {
    el.textContent = '-';
    return;
  }
  const logoUrl = typeof getBankLogoUrl === 'function' ? getBankLogoUrl({ name: bankName }) : '/logos/banks/generic-bank.svg';
  el.innerHTML = `
    <span class="inline-flex items-center gap-1.5">
      <span class="w-5 h-5 rounded-full bg-white dark:bg-slate-700 border border-gray-100 dark:border-slate-600 inline-flex items-center justify-center overflow-hidden shrink-0 p-0.5 shadow-2xs">
        <img src="${logoUrl}" class="w-full h-full object-contain" alt="" onerror="this.src='/logos/banks/generic-bank.svg'">
      </span>
      <span>${safeName}</span>
    </span>
  `;
}

function safeRenderQrCode(container, text, size = 160) {
  if (!container) return false;
  container.innerHTML = '';
  const value = String(text || '').trim();
  if (!value || value === '-') return false;
  
  if (typeof QRCode !== 'undefined') {
    try {
      new QRCode(container, {
        text: value,
        width: size,
        height: size,
        colorDark: '#0D0D59',
        colorLight: '#ffffff',
        correctLevel: QRCode.CorrectLevel.M
      });
      const canvas = container.querySelector('canvas');
      const img = container.querySelector('img');
      if (canvas && img) {
        img.onload = () => { if (img.src && img.src.startsWith('data:')) canvas.style.display = 'none'; };
        if (img.src && img.src.startsWith('data:')) canvas.style.display = 'none';
      }
      return true;
    } catch (e) {
      console.warn('QRCode generation fallback:', e);
    }
  }

  // Fallback: render directly via image if library fails or is blocked
  const img = document.createElement('img');
  img.src = `https://api.qrserver.com/v1/create-qr-code/?size=${size}x${size}&data=${encodeURIComponent(value)}&margin=0`;
  img.width = size;
  img.height = size;
  img.alt = 'Scan deposit address';
  img.className = 'rounded-lg mx-auto block shadow-sm';
  container.appendChild(img);
  return true;
}

function renderSellDepositQr(address) {
  const card = document.getElementById('sell-qr-card');
  const container = document.getElementById('sell-qr-code');
  const value = String(address || '').trim();
  if (container) container.innerHTML = '';
  const hasAddress = Boolean(value && value !== '-');
  if (card) card.classList.toggle('hidden', !hasAddress);
  if (hasAddress) safeRenderQrCode(container, value, 160);
}

function showManualConfirm(type) {
  document.getElementById(type + '-manual-confirm').classList.remove('hidden');
  const input = document.getElementById(type + '-tx-hash');
  if (input) input.focus();
  // Ensure button is always re-enabled when reopening
  const btn = type === 'sell'
    ? document.querySelector('#sell-manual-confirm button[onclick]')
    : document.querySelector('#buy-confirm-form button[onclick]');
  if (btn) {
    btn.disabled = false;
    if (type === 'sell') {
      const text = btn.querySelector('.submit-text');
      const spinner = btn.querySelector('.submit-spinner');
      if (text) text.classList.remove('hidden');
      if (spinner) spinner.classList.add('hidden');
    } else {
      btn.textContent = "I've paid";
    }
  }
}

async function confirmProcessing(type) {
  const btn = document.getElementById((type === 'sell' ? '' : 'b') + 'status-3-confirm');
  if (!btn) return;
  const textSpan = btn.querySelector('.confirm-text');
  const loaderSpan = btn.querySelector('.confirm-loader');
  if (textSpan) textSpan.classList.add('hidden');
  if (loaderSpan) loaderSpan.classList.remove('hidden');
  btn.disabled = true;

  try {
    const res = await fetch(`${API_BASE}/api/confirm`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ reference: currentReference })
    });
    const payload = await res.json();
    if (res.ok) {
      showToast('Confirmation sent! Refreshing status...', 'success');
    } else {
      showToast(payload.message || 'Confirmation failed', 'error');
    }
  } catch (err) {
    showToast(err.message || 'Could not check your payment. Please try again.', 'error');
  } finally {
    if (textSpan) textSpan.classList.remove('hidden');
    if (loaderSpan) loaderSpan.classList.add('hidden');
    btn.disabled = false;
  }
}

async function confirmManual(type) {
  let hash = '';
  if (type === 'sell') {
    hash = document.getElementById('sell-tx-hash').value.trim();
    if (!hash) { showToast('Please enter a transaction hash', 'warning'); return; }
  }

  // Show loading state for buy
  if (type === 'buy') {
    document.getElementById('buy-confirm-form').classList.add('hidden');
    document.getElementById('buy-confirm-loading').classList.remove('hidden');
    // Animate progress bar
    const progress = document.getElementById('buy-confirm-progress');
    if (progress) {
      setTimeout(() => progress.style.width = '30%', 100);
      setTimeout(() => progress.style.width = '60%', 2000);
      setTimeout(() => progress.style.width = '90%', 5000);
    }
  }

  const btn = type === 'sell'
    ? document.querySelector('#sell-manual-confirm button[onclick]')
    : document.querySelector('#buy-confirm-form button[onclick]');
  if (btn) {
    btn.disabled = true;
    if (type === 'sell') {
      const text = btn.querySelector('.submit-text');
      const spinner = btn.querySelector('.submit-spinner');
      if (text) text.classList.add('hidden');
      if (spinner) spinner.classList.remove('hidden');
    } else {
      btn.textContent = 'Verifying...';
    }
  }

  let message = '';
  try {
    const body = { reference: currentReference };
    if (hash) body.hash = hash;

    const res = await fetch(`${API_BASE}/api/confirm`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(body)
    });
    const payload = await res.json();
    if (!res.ok) {
      showToast(payload.message || 'Confirmation failed', 'error');
      resetConfirmForm(type, btn);
      return;
    }
    if (currentTxDetails && currentTxDetails.provider === 'hostfi') message = payload.message || ''; // Switch's message is a bare "Success"
  } catch (err) {
    showToast(err.message || 'Could not check your payment. Please try again.', 'error');
    resetConfirmForm(type, btn);
    return;
  }

  // Success — hide manual confirm and let polling handle status updates
  document.getElementById(type + '-manual-confirm').classList.add('hidden');
  showToast(message || 'Payment confirmed! Processing your payout...', 'success');
  // Reset form for next time
  resetConfirmForm(type, btn);
}

function resetConfirmForm(type, btn) {
  if (type === 'buy') {
    document.getElementById('buy-confirm-form').classList.remove('hidden');
    document.getElementById('buy-confirm-loading').classList.add('hidden');
    const progress = document.getElementById('buy-confirm-progress');
    if (progress) progress.style.width = '0%';
  }
  if (btn) {
    btn.disabled = false;
    if (type === 'sell') {
      const text = btn.querySelector('.submit-text');
      const spinner = btn.querySelector('.submit-spinner');
      if (text) text.classList.remove('hidden');
      if (spinner) spinner.classList.add('hidden');
    } else {
      btn.textContent = "I've paid";
    }
  }
}

function swapPanels(type, btn) {
  const icon = btn.querySelector('i, svg');
  if (icon) icon.style.transform = 'rotate(180deg)';
  const isSell = type === 'sell';
  const container = document.getElementById(isSell ? 'form-sell' : 'form-buy');
  const sendPanel = document.getElementById(isSell ? 'sell-send-panel' : 'buy-send-panel');
  const receivePanel = document.getElementById(isSell ? 'sell-receive-panel' : 'buy-receive-panel');
  const btnWrapper = btn.parentElement;
  if (!sendPanel || !receivePanel) return;

  const sendFirst = Array.from(container.children).indexOf(sendPanel) < Array.from(container.children).indexOf(receivePanel);

  sendPanel.style.transition = 'opacity 0.25s ease, transform 0.25s ease';
  receivePanel.style.transition = 'opacity 0.25s ease, transform 0.25s ease';
  sendPanel.style.opacity = '0';
  receivePanel.style.opacity = '0';
  sendPanel.style.transform = sendFirst ? 'translateY(12px)' : 'translateY(-12px)';
  receivePanel.style.transform = sendFirst ? 'translateY(-12px)' : 'translateY(12px)';

  setTimeout(() => {
    if (sendFirst) {
      container.insertBefore(receivePanel, sendPanel);
      container.insertBefore(btnWrapper, sendPanel);
    } else {
      container.insertBefore(sendPanel, receivePanel);
      container.insertBefore(btnWrapper, receivePanel);
    }
    sendPanel.style.transform = sendFirst ? 'translateY(-12px)' : 'translateY(12px)';
    receivePanel.style.transform = sendFirst ? 'translateY(12px)' : 'translateY(-12px)';
    requestAnimationFrame(() => {
      sendPanel.style.opacity = '1';
      receivePanel.style.opacity = '1';
      sendPanel.style.transform = 'translateY(0)';
      receivePanel.style.transform = 'translateY(0)';
    });
    setTimeout(() => {
      sendPanel.style.transition = '';
      receivePanel.style.transition = '';
      if (icon) icon.style.transform = '';
    }, 300);
  }, 280);
}

async function generateWalletAddress() {
  const userEmail = (localStorage.getItem('velcro_user_email') || '').trim();
  if (!userEmail) {
    promptLoginOverlay(generateWalletAddress);
    return;
  }
  if (typeof isCountryEnabled === 'function' ? !isCountryEnabled(currentCountry) : (currentCountry !== 'NG')) {
    showToast('Transactions for this country are currently disabled.', 'warning');
    return;
  }
  if (!currentSellAsset) { showToast('Please select an asset', 'warning'); return; }
  const amount = getNum('sell-amount');
  const receive = getNum('sell-receive');
  const anyAmount = currentProvider === 'hostfi'; // HostFi pays out whatever arrives
  if (!anyAmount && (!amount || amount <= 0)) { showToast('Please enter a valid amount', 'warning'); return; }
  if (!anyAmount && !validateSellLimit(amount)) { showToast(document.getElementById('sell-limit-error')?.textContent || `The maximum per order is $${getEffectiveSellMaxLimit().toLocaleString()}`, 'warning'); return; }
  
  const bankNum = document.getElementById('sell-bank-number').value.trim();
  const accountName = document.getElementById('sell-account-name').value.trim();
  if (!currentBankCode) { showToast('Please select your bank', 'warning'); return; }
  if (!bankNum || bankNum.length < 10) { showToast('Please enter a valid account number', 'warning'); return; }
  if (!accountName) { showToast('Please wait for account name verification', 'warning'); return; }
  if (typeof rememberSellAccount === 'function') rememberSellAccount(bankNum, accountName); // one tap next time

  const btn = document.getElementById('sell-btn');
  document.getElementById('sell-confirm-amount').textContent = Number(amount).toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: 4});
  btn.innerHTML = '<svg class="animate-spin w-5 h-5 mr-2" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path></svg> Generating...';

  // Offramp flow
  if (currentProvider === 'hostfi') {
    const resetBtn = () => { btn.innerHTML = '<i data-lucide="wallet" class="w-5 h-5"></i> Get deposit address'; safeLucideInit(); };
    if (!currentSellNetwork) { showToast('Please choose a coin and network', 'warning'); resetBtn(); return; }
    try {
      const res = await fetch(`${API_BASE}/api/hostfi/sell`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          asset: currentSellAsset,
          network: currentSellNetwork,
          bankCode: currentBankSwitchCode || currentBankCode,
          bankName: currentBankName,
          accountNumber: bankNum,
          email: userEmail,
          ref: localStorage.getItem('velcro_ref') || '',
          pending_ok: true // this page waits for an address HostFi is still generating
        })
      });
      const payload = await res.json().catch(() => ({}));
      if (!res.ok || !payload.success) throw new Error(payload.message || 'Could not create your deposit address. Please try again.');
      const data = payload.data;
      currentReference = data.reference;
      const addressEl = document.getElementById('sell-wallet-address');
      const showAddress = (address, memo) => {
        addressEl.textContent = address;
        delete addressEl.dataset.pending;
        document.getElementById('sell-memo').classList.toggle('hidden', !memo);
        safeSetText('sell-memo-value', memo || '');
        const explorerLink = document.getElementById('sell-status-explorer-link');
        if (explorerLink) explorerLink.href = getWalletExplorerUrl(address, data.chain);
        renderSellDepositQr(address);
      };
      document.getElementById('sell-reference').textContent = data.reference;
      document.getElementById('sell-confirm-amount').textContent = 'Any amount of';
      if (data.pending || !data.address) {
        // HostFi is still generating the address. It appears here on its own, usually within a minute.
        addressEl.textContent = 'Creating your deposit address…';
        addressEl.dataset.pending = '1';
        document.getElementById('sell-memo').classList.add('hidden');
        renderSellDepositQr('');
        waitForHostfiAddress(data.reference, a => showAddress(a.address, a.memo));
      } else {
        showAddress(data.address, data.memo);
      }

      // Bitcoin waits for confirmations, so it gets a longer window and different expectations.
      const seconds = Number(data.expires_in) || 3600;
      const sendWindow = seconds >= 7200 ? `${Math.round(seconds / 3600)} hours` : `${Math.round(seconds / 60)} minutes`;
      safeSetText('sell-expiry-text', `Send within ${sendWindow}. If it arrives later, we still pay you at the rate when it confirms.`);
      safeSetText('sell-status-hint', data.chain === 'bitcoin'
        ? 'Bitcoin needs network confirmations, usually 10–60 minutes after you send. We pay your bank automatically once it confirms and email your receipt.'
        : 'We pay your bank automatically as soon as your deposit confirms, usually within a few minutes, and email your receipt.');
      document.getElementById('sell-generated-address').classList.remove('hidden');
      if (typeof pushOrderHistory === 'function') pushOrderHistory('sell');
      startExpiryCountdown('sell', seconds);
      startOrderHelp('sell', data.chain === 'bitcoin' ? 90 * 60 * 1000 : SUPPORT_HINT_DELAY_MS);
      btn.innerHTML = '<svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="w-5 h-5 mr-2"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg> Address ready';
      btn.disabled = true;
      btn.classList.add('opacity-50', 'cursor-not-allowed');
      lockSellForm();
      safeLucideInit();
      currentTxDetails = {
        type: 'sell',
        reference: data.reference,
        amount: null,
        destinationAmount: null,
        asset: currentSellAsset,
        network: data.chain,
        bankName: data.bank_name || currentBankName,
        accountNumber: bankNum,
        accountName: data.account_name || accountName,
        provider: 'hostfi'
      };
      saveRecentOrder(currentTxDetails);
      // HostFi sometimes misses deposits; a pasted hash goes to our team to forward to HostFi.
      document.getElementById('sell-tx-hash').placeholder = 'Transaction hash or ID';
      startStatusPoll(data.reference, 'sell', `/api/transactions/${encodeURIComponent(data.reference)}`);
    } catch (err) {
      resetBtn();
      showToast(err.message || 'Could not create your deposit address. Please try again.', 'error');
    }
    return;
  }
  if (currentProvider === 'paj') {
    const mint = PAJ_MINTS[currentSellAsset];
    if (!mint) { showToast('Invalid asset selected', 'warning'); btn.innerHTML = '<i data-lucide="wallet" class="w-5 h-5"></i> Get deposit address'; safeLucideInit(); return; }
    try {
      const bankId = currentBankPajId || currentBankCode;
      if (!bankId) { showToast('Selected bank is not supported for this asset', 'warning'); btn.innerHTML = '<i data-lucide="wallet" class="w-5 h-5"></i> Get deposit address'; safeLucideInit(); return; }
      const res = await fetch(`${API_BASE}/api/paj/sell`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ 
          fiatAmount: receive, 
          mint, 
          bank: bankId, 
          accountNumber: bankNum,
          email: localStorage.getItem('velcro_user_email') || '', ref: localStorage.getItem('velcro_ref') || ''
        })
      });
      const responseBody = await res.text();
      if (!res.ok) {
        let errorMsg = 'Could not start your order';
        try { const err = JSON.parse(responseBody); errorMsg = err.message || errorMsg; } catch { }
        throw new Error(errorMsg);
      }
      const payload = JSON.parse(responseBody);
      const data = payload.data || {};
      document.getElementById('sell-wallet-address').textContent = data.address || '-';
      document.getElementById('sell-reference').textContent = data.id || '-';
      currentReference = data.id || '';
      
      // Use exact crypto amount from PAJ response if available
      if (data.amount) {
        document.getElementById('sell-confirm-amount').textContent = Number(data.amount).toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: 6});
      }
      
      // Generate QR Code
      renderSellDepositQr(data.address);

      document.getElementById('sell-generated-address').classList.remove('hidden');
      if (typeof pushOrderHistory === 'function') pushOrderHistory('sell');
      startExpiryCountdown('sell', 3600);
      startOrderHelp('sell');
      btn.innerHTML = '<svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="w-5 h-5 mr-2"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg> Address ready';
      btn.disabled = true;
      btn.classList.add('opacity-50', 'cursor-not-allowed');
      lockSellForm();
      safeLucideInit();
      currentTxDetails = {
        type: 'sell',
        reference: data.id,
        amount: amount,
        destinationAmount: receive,
        asset: currentSellAsset,
        network: 'solana',
        bankName: document.getElementById('sell-bank-display').textContent.trim(),
        accountNumber: bankNum,
        accountName: accountName,
        provider: 'paj'
      };
      saveRecentOrder(currentTxDetails);
      startPajStatusPoll(data.id, 'sell');
    } catch (err) {
      btn.innerHTML = '<i data-lucide="wallet" class="w-5 h-5"></i> Get deposit address';
      safeLucideInit();
      showToast(err.message || 'Could not get a deposit address. Please try again.', 'error');
    }
    return;
  }
  try {
    const isMoMo = (typeof getCountryConfig === 'function' ? getCountryConfig(currentCountry)?.channel : null) === 'MOBILEMONEY' || ((currentCountry === 'GH' || currentCountry === 'KE'));
    const beneficiary = isMoMo ? {
      holder_type: 'INDIVIDUAL',
      holder_name: accountName,
      mobile_number: bankNum,
      mobile_network: currentBankSwitchCode || currentBankCode
    } : {
      holder_type: 'INDIVIDUAL',
      holder_name: accountName,
      account_number: bankNum,
      bank_code: currentBankSwitchCode || currentBankCode
    };

    const res = await fetch(`${API_BASE}/api/initiate`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        direction: 'OFFRAMP',
        amount,
        country: currentCountry,
        currency: currentCurrency,
        asset: currentSwitchAsset,
        channel: isMoMo ? 'MOBILEMONEY' : 'BANK',
        reason: 'PERSONAL_TRANSFER',
        narration: 'Crypto Offramp Settlement',
        beneficiary,
        email: localStorage.getItem('velcro_user_email') || '', ref: localStorage.getItem('velcro_ref') || ''
      })
    });
    if (!res.ok) {
      const errorText = await res.text();
      let errorMsg = 'Could not start your order. Please try again.';
      try { const err = JSON.parse(errorText); errorMsg = err.message || errorMsg; } catch { }
      throw new Error(errorMsg);
    }
    const payload = await res.json();
    const data = payload.data || {};
    const deposit = data.deposit || {};
    const walletAddress = (typeof deposit === 'string' ? deposit : deposit.address) || data.address || data.pubkey || data.deposit_address || data.wallet_address || '-';
    document.getElementById('sell-wallet-address').textContent = walletAddress;
    document.getElementById('sell-reference').textContent = data.reference || '-';
    currentReference = data.reference || '';
    // Update explorer link in status tracker
    const statusExplorerLink = document.getElementById('sell-status-explorer-link');
    const net = (currentProvider === 'paj' ? 'solana' : currentSellNetwork) || 'solana';
    if (statusExplorerLink && walletAddress && walletAddress !== '-') {
      statusExplorerLink.href = getWalletExplorerUrl(walletAddress, net);
    } else if (statusExplorerLink) {
      statusExplorerLink.href = '#';
    }
    // Generate QR code for wallet address (local)
    renderSellDepositQr(walletAddress);
    document.getElementById('sell-generated-address').classList.remove('hidden');
    if (typeof pushOrderHistory === 'function') pushOrderHistory('sell');
    startExpiryCountdown('sell', 3600);
    startOrderHelp('sell');
    btn.innerHTML = '<svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="w-5 h-5 mr-2"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg> Address ready';
    btn.disabled = true;
    btn.classList.add('opacity-50', 'cursor-not-allowed');
    lockSellForm();
    safeLucideInit();
    // Store tx details for success modal
    const bankDisplay = document.getElementById('sell-bank-display').textContent.trim();
    currentTxDetails = {
      type: 'sell',
      reference: data.reference,
      amount: amount,
      destinationAmount: data.destination?.amount || data.destination_amount,
      bankName: bankDisplay !== 'Select your bank' ? bankDisplay : '-',
      accountNumber: bankNum,
      accountName: accountName,
      asset: currentSellAsset,
      network: currentSellNetwork
    };
    saveRecentOrder(currentTxDetails);
    startStatusPoll(data.reference, 'sell');
  } catch (err) {
    btn.innerHTML = '<i data-lucide="wallet" class="w-5 h-5"></i> Get deposit address';
    safeLucideInit();
    showToast(err.message || 'Could not get a deposit address. Please try again.', 'error');
  }
}

function validateWalletInput() {
  const wallet = document.getElementById('buy-wallet').value.trim();
  const errorEl = document.getElementById('buy-wallet-error');
  if (!wallet) { errorEl.classList.add('hidden'); return; }
  if (!validateWalletAddress(wallet, currentBuyNetwork)) {
    errorEl.textContent = `Invalid ${currentBuyNetwork} wallet address format`;
    errorEl.classList.remove('hidden');
  } else {
    errorEl.classList.add('hidden');
  }
}

function validateWalletAddress(address, network) {
  const evmRegex = /^0x[a-fA-F0-9]{40}$/;
  const solanaRegex = /^[1-9A-HJ-NP-Za-km-z]{32,44}$/;
  const tronRegex = /^T[1-9A-HJ-NP-Za-km-z]{33}$/;
  const bitcoinRegex = /^(bc1[02-9ac-hj-np-z]{11,71}|[13][1-9A-HJ-NP-Za-km-z]{25,34})$/;
  if (network === 'bitcoin') return bitcoinRegex.test(address);
  if (network === 'solana') return solanaRegex.test(address);
  if (network === 'tron') return tronRegex.test(address);
  // All other networks (including all EVM chains from Switch) use EVM address format
  return evmRegex.test(address);
}

async function generateBankAccount() {
  const userEmail = (localStorage.getItem('velcro_user_email') || '').trim();
  if (!userEmail) {
    promptLoginOverlay(generateBankAccount);
    return;
  }
  if (typeof isCountryEnabled === 'function' ? !isCountryEnabled(currentCountry) : (currentCountry !== 'NG')) {
    showToast('Transactions for this country are currently disabled.', 'warning');
    return;
  }
  if (!currentBuyAsset) { showToast('Please select an asset', 'warning'); return; }
  const amount = getNum('buy-amount');
  const receive = getNum('buy-receive');
  const minBuyLimit = getEffectiveBuyMinLimit();
  const countryCfg = typeof getCountryConfig === 'function' ? getCountryConfig(currentCountry) : null;
  const fiatSymbol = (countryCfg && countryCfg.symbol) ? countryCfg.symbol : '₦';
  if (!amount || amount < minBuyLimit) {
    const tmp = document.createElement('textarea');
    tmp.innerHTML = fiatSymbol;
    showToast(`The minimum is $${buyMinUsd()} worth (${tmp.value}${minBuyLimit.toLocaleString()})`, 'warning');
    return;
  }
  if (currentCountry === 'NG' && amount > BUY_MAX_LIMIT) { showToast(`The maximum per order is ₦${BUY_MAX_LIMIT.toLocaleString()}`, 'warning'); return; }
  const wallet = document.getElementById('buy-wallet').value.trim();
  if (!wallet) { showToast('Please enter your wallet address', 'warning'); return; }

  const btn = document.getElementById('buy-btn');
  const curSymEl = document.getElementById('buy-confirm-currency-symbol');
  if (curSymEl) curSymEl.innerHTML = fiatSymbol;
  document.getElementById('buy-confirm-ngn').textContent = Number(amount).toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: 2});
  btn.innerHTML = '<svg class="animate-spin w-5 h-5 mr-2" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path></svg> Generating...';

  // Onramp flow
  if (currentProvider === 'hostfi') {
    const resetBtn = () => { btn.innerHTML = '<i data-lucide="landmark" class="w-5 h-5"></i> Get payment details'; safeLucideInit(); };
    if (!currentBuyHostfiNet) { showToast('Please select a network', 'warning'); resetBtn(); return; }
    if (!validateWalletAddress(wallet, currentBuyNetwork)) { showToast(`Invalid ${currentBuyAsset} wallet address for this network`, 'warning'); resetBtn(); return; }
    try {
      const res = await fetch(`${API_BASE}/api/hostfi/buy`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          asset: currentBuyAsset,
          network: currentBuyHostfiNet,
          wallet,
          amount,
          email: userEmail,
          ref: localStorage.getItem('velcro_ref') || ''
        })
      });
      const payload = await res.json().catch(() => ({}));
      if (!res.ok || !payload.success) throw new Error(payload.message || 'Could not get payment details. Please try again.');
      const data = payload.data;
      renderBuyBankDisplay(data.bank_name || '-');
      document.getElementById('buy-account-number').textContent = data.account_number || '-';
      document.getElementById('buy-account-name').textContent = data.account_name || 'Velcro Checkout';
      document.getElementById('buy-reference').textContent = data.reference;
      currentReference = data.reference;
      document.getElementById('buy-generated-account').classList.remove('hidden');
      if (typeof pushOrderHistory === 'function') pushOrderHistory('buy');
      startExpiryCountdown('buy', Number(data.expires_in) || 3600);
      startOrderHelp('buy');
      btn.innerHTML = '<svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="w-5 h-5 mr-2"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg> Payment details ready';
      btn.disabled = true;
      btn.classList.add('opacity-50', 'cursor-not-allowed');
      lockBuyForm();
      safeLucideInit();
      currentTxDetails = {
        type: 'buy',
        reference: data.reference,
        amount,
        destinationAmount: data.estimate,
        asset: currentBuyAsset,
        network: currentBuyNetwork,
        walletAddress: wallet,
        provider: 'hostfi'
      };
      saveRecentOrder(currentTxDetails);
      startStatusPoll(data.reference, 'buy', `/api/transactions/${encodeURIComponent(data.reference)}`);
    } catch (err) {
      resetBtn();
      showToast(err.message || 'Could not get payment details. Please try again.', 'error');
    }
    return;
  }
  if (currentProvider === 'paj') {
    const mint = PAJ_MINTS[currentBuyAsset];
    if (!mint) { showToast('Invalid asset selected', 'warning'); btn.innerHTML = '<i data-lucide="landmark" class="w-5 h-5"></i> Get payment details'; safeLucideInit(); return; }
    try {
      const res = await fetch(`${API_BASE}/api/paj/initiate`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ 
          fiatAmount: amount, 
          recipient: wallet, 
          mint,
          email: localStorage.getItem('velcro_user_email') || '', ref: localStorage.getItem('velcro_ref') || ''
        })
      });
      const responseBody = await res.text();
      if (!res.ok) {
        let errorMsg = 'Could not start your order. Please try again.';
        try { const err = JSON.parse(responseBody); errorMsg = err.message || errorMsg; } catch { }
        throw new Error(errorMsg);
      }
      const payload = JSON.parse(responseBody);
      const data = payload.data || {};
      const exactPayAmount = Number(data.fiatAmount) > 0 ? Number(data.fiatAmount) : amount;
      document.getElementById('buy-confirm-ngn').textContent = Number(exactPayAmount).toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: 2});
      renderBuyBankDisplay(data.bank || 'Partner Bank');
      document.getElementById('buy-account-number').textContent = data.accountNumber || '-';
      document.getElementById('buy-account-name').textContent = data.accountName || 'Velcro Checkout';
      document.getElementById('buy-reference').textContent = data.id || '-';
      currentReference = data.id || '';
      document.getElementById('buy-generated-account').classList.remove('hidden');
      if (typeof pushOrderHistory === 'function') pushOrderHistory('buy');
      startExpiryCountdown('buy', 3600);
      startOrderHelp('buy');
      btn.innerHTML = '<svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="w-5 h-5 mr-2"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg> Payment details ready';
      btn.disabled = true;
      btn.classList.add('opacity-50', 'cursor-not-allowed');
      lockBuyForm();
      safeLucideInit();
      currentTxDetails = {
        type: 'buy',
        reference: data.id,
        amount: exactPayAmount,
        destinationAmount: data.amount || receive,
        asset: currentBuyAsset,
        network: 'solana',
        walletAddress: wallet,
        provider: 'paj'
      };
      saveRecentOrder(currentTxDetails);
      startPajStatusPoll(data.id);
    } catch (err) {
      btn.innerHTML = '<i data-lucide="landmark" class="w-5 h-5"></i> Get payment details';
      safeLucideInit();
      showToast(err.message || 'Could not get payment details. Please try again.', 'error');
    }
    return;
  }

  // Switch Provider flow
  const resetSwitchBtn = () => { btn.innerHTML = '<i data-lucide="landmark" class="w-5 h-5"></i> Get payment details'; safeLucideInit(); };
  if (!currentBuyNetwork || document.getElementById('buy-network-display').textContent.trim() === 'Choose network') { showToast('Please select a network', 'warning'); resetSwitchBtn(); return; }
  if (!canBuyIn(currentCountry)) { showToast(`${currentCurrency} isn't available for bank to crypto yet`, 'warning'); resetSwitchBtn(); return; }
  const minDollars = buyMinUsd();
  if (receive < minDollars) { showToast(`The minimum is $${minDollars} worth`, 'warning'); resetSwitchBtn(); return; }
  if (!validateWalletAddress(wallet, currentBuyNetwork)) {
    showToast(`Invalid ${currentBuyNetwork} wallet address`, 'warning'); resetSwitchBtn(); return;
  }
  if (!currentSwitchAsset) { showToast('Please select a valid asset and network', 'warning'); resetSwitchBtn(); return; }
  const channel = getCountryConfig(currentCountry).channel || 'BANK';
  // Mobile money buys bill the buyer's own wallet, so Switch needs its number and network.
  let payer = null;
  if (channel === 'MOBILEMONEY') {
    const network = document.getElementById('buy-payer-network')?.value || '';
    const number = buyPayerNumber();
    if (!network) { showToast('Choose the mobile money network you will pay from', 'warning'); resetSwitchBtn(); return; }
    if (!number) { validateBuyPayer(); showToast('Enter the mobile money number you will pay from', 'warning'); resetSwitchBtn(); return; }
    payer = { mobile_number: number, mobile_network: network };
  }
  setBuyPaymentMode('bank');
  try {
    const res = await fetch(`${API_BASE}/api/initiate`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        direction: 'ONRAMP',
        amount,
        country: currentCountry,
        currency: currentCurrency,
        asset: currentSwitchAsset,
        channel,
        reason: 'PERSONAL_TRANSFER',
        narration: 'Crypto Onramp Settlement',
        wallet_address: wallet,
        beneficiary: {
          holder_type: 'INDIVIDUAL',
          holder_name: 'Customer',
          wallet_address: wallet
        },
        ...(payer ? { payer } : {}),
        email: localStorage.getItem('velcro_user_email') || '', ref: localStorage.getItem('velcro_ref') || ''
      })
    });
    const responseBody = await res.text();
    if (!res.ok) {
      let errorMsg = 'Could not start your order. Please try again.';
      try { const err = JSON.parse(responseBody); errorMsg = err.message || errorMsg; } catch { }
      throw new Error(errorMsg);
    }
    const payload = JSON.parse(responseBody);
    const data = payload.data || {};
    const deposit = (data.deposit && typeof data.deposit === 'object') ? data.deposit : {};
    const accountNumber = deposit.account_number || data.account_number || '';
    if (payer && !accountNumber) {
      // No bank account to pay into: Switch requests the money from the buyer's mobile money wallet.
      const netName = document.getElementById('buy-payer-network')?.selectedOptions?.[0]?.textContent || payer.mobile_network;
      setBuyPaymentMode('momo', { payer: `${netName} · ${payer.mobile_number}`, deposit, data });
    } else {
      renderBuyBankDisplay(deposit.bank_name || data.bank_name || '-');
      document.getElementById('buy-account-number').textContent = accountNumber || '-';
      document.getElementById('buy-account-name').textContent = deposit.account_name || 'Velcro(switchLabsLtd. checkout)';
    }
    document.getElementById('buy-reference').textContent = data.reference || '-';
    currentReference = data.reference || '';
    document.getElementById('buy-generated-account').classList.remove('hidden');
    if (typeof pushOrderHistory === 'function') pushOrderHistory('buy');
    startExpiryCountdown('buy', 3600);
    startOrderHelp('buy');
    btn.innerHTML = '<svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="w-5 h-5 mr-2"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg> Payment details ready';
    btn.disabled = true;
    btn.classList.add('opacity-50', 'cursor-not-allowed');
    lockBuyForm();
    safeLucideInit();
    // Store tx details for success modal
    currentTxDetails = {
      type: 'buy',
      reference: data.reference,
      amount: amount,
      destinationAmount: data.destination?.amount || data.destination_amount || receive,
      asset: currentBuyAsset,
      network: currentBuyNetwork,
      walletAddress: wallet
    };
    saveRecentOrder(currentTxDetails);
    startStatusPoll(data.reference, 'buy');
  } catch (err) {
    btn.innerHTML = '<i data-lucide="landmark" class="w-5 h-5"></i> Get payment details';
    safeLucideInit();
    showToast(err.message || 'Could not get payment details. Please try again.', 'error');
  }
}


// Order-page help: name the exact coin/network next to the deposit address, and offer
// support if the payment still hasn't landed after 10 minutes.
const SUPPORT_HINT_DELAY_MS = 10 * 60 * 1000;
const supportHintTimers = {};
function startOrderHelp(type, delayMs = SUPPORT_HINT_DELAY_MS) {
  if (type === 'sell') {
    safeSetText('sell-warn-asset', document.getElementById('sell-asset-name')?.textContent || '');
    safeSetText('sell-warn-network', document.getElementById('sell-network-name')?.textContent || '');
  }
  const ref = document.getElementById(type + '-reference')?.textContent?.trim() || '';
  const a = document.getElementById(type + '-support-hint')?.querySelector('a');
  if (a && ref && ref !== '-') {
    const text = `Hello Velcro, I need help with my Order ${ref} (${type.toUpperCase()})`;
    a.href = `https://wa.me/2347035428475?text=${encodeURIComponent(text)}`;
  }
  stopOrderHelp(type);
  supportHintTimers[type] = setTimeout(() => {
    document.getElementById(type + '-support-hint')?.classList.remove('hidden');
  }, delayMs);
}
function stopOrderHelp(type) {
  clearTimeout(supportHintTimers[type]);
  document.getElementById(type + '-support-hint')?.classList.add('hidden');
}

let buyExpiryInterval = null;
let sellExpiryInterval = null;

function startExpiryCountdown(type, totalSeconds = 3600) {
  const isBuy = (type === 'buy');
  const timerEl = document.getElementById(isBuy ? 'buy-timer' : 'sell-timer');
  if (isBuy && buyExpiryInterval) { clearInterval(buyExpiryInterval); buyExpiryInterval = null; }
  if (!isBuy && sellExpiryInterval) { clearInterval(sellExpiryInterval); sellExpiryInterval = null; }

  let remaining = totalSeconds;
  const updateDisplay = () => {
    if (!timerEl) return;
    const hours = Math.floor(remaining / 3600);
    const mins = Math.floor((remaining % 3600) / 60);
    const secs = remaining % 60;
    const mmss = `${mins.toString().padStart(2, '0')}:${secs.toString().padStart(2, '0')}`;
    timerEl.textContent = hours > 0 ? `${hours}:${mmss}` : mmss;
    if (remaining <= 300) {
      timerEl.className = 'text-xs font-mono font-bold bg-red-100 text-red-700 px-2 py-1 rounded-md';
    } else {
      timerEl.className = 'text-xs font-mono font-bold bg-amber-200/80 text-amber-900 px-2 py-1 rounded-md';
    }
  };

  updateDisplay();
  const interval = setInterval(() => {
    remaining--;
    if (remaining <= 0) {
      clearInterval(interval);
      if (timerEl) {
        timerEl.textContent = 'Expired';
        timerEl.className = 'text-xs font-mono font-bold bg-red-200 text-red-900 px-2 py-1 rounded-md';
      }
    } else {
      updateDisplay();
    }
  }, 1000);

  if (isBuy) buyExpiryInterval = interval;
  else sellExpiryInterval = interval;
}

// statusUrl: Switch orders use /api/status; HostFi orders are read from our own order record.
// HostFi order screen: a failed payout turns the "Processing payout" step into a retry. The
// Switch "Confirm" button on that step means nothing for HostFi, so it is hidden otherwise.
function applyHostfiProgress(reference, progress) {
  const btn = document.getElementById('status-3-confirm');
  const title = document.querySelector('#status-3 .text-sm');
  const failed = progress.find(d => d.payout === 'failed');
  if (title && title.firstChild) title.firstChild.textContent = failed ? 'Payout failed' : 'Processing payout';
  if (!btn) return;
  if (failed && failed.can_retry) {
    btn.querySelector('.confirm-text').textContent = 'Retry payout';
    btn.onclick = () => retryHostfiPayout(reference, null);
    btn.classList.remove('hidden');
  } else {
    btn.classList.add('hidden');
  }
}

// HostFi orders: say what's happening under each step, from the webhook-driven progress, so the
// customer sees "₦4,000 received → Converting to SOL… → Sending 0.0249 SOL…" as it happens.
function showHostfiStepDetail(type, progress) {
  const p = progress[progress.length - 1];
  if (!p) return;
  const prefix = type === 'sell' ? '' : 'b';
  const coin = (v, c) => `${Number(v).toLocaleString(undefined, { maximumFractionDigits: 8 })} ${c || ''}`.trim();
  const naira = v => `₦${Number(v).toLocaleString(undefined, { maximumFractionDigits: 2 })}`;
  const isBuy = type === 'buy';
  const sym = isBuy ? (p.payout_currency || '') : (p.currency || '');
  const received = isBuy ? `${naira(p.amount)} received` : `${coin(p.amount, sym)} received`;
  let working = '';
  if (isBuy) {
    // Exchange-style: Processing BTC → BTC sent (explorer link) → BTC confirmed.
    setStepTitle(document.getElementById('bstatus-3'), p.payout === 'sent' || p.payout === 'done' ? `${sym} sent` : `Processing ${sym}`);
    setStepTitle(document.getElementById('bstatus-4'), `${sym} confirmed`);
    const link = document.getElementById('buy-explorer-link');
    if (link && p.explorer_url) {
      link.href = p.explorer_url;
      link.classList.remove('hidden');
    }
    if (p.payout === 'done') setStepDetail(document.getElementById('bstatus-4'), 'Confirmed on the network', p.explorer_url);
  }
  if (p.converted === 'pending') {
    if (isBuy) {
      working = `Converting your naira to ${sym}…`;
    } else {
      working = sym === 'BTC' ? 'Exchanging BTC to Naira (typically 5–10 mins on liquidity desk)…' : (sym === 'ETH' ? 'Exchanging ETH to Naira…' : 'Converting to Naira…');
    }
  }
  else if (isBuy && (p.payout === 'sent' || p.payout === 'done')) working = `${coin(p.payout_amount, sym)} sent to your wallet.` + (p.payout === 'sent' ? ' Waiting for network confirmation.' : '');
  else if (p.payout === 'pending' && p.payout_amount) working = isBuy ? `Sending ${coin(p.payout_amount, sym)} to your wallet…` : `${naira(p.payout_amount)} sent to your bank. Waiting for the bank's final confirmation.`;
  else if (p.payout === 'review') working = "Being checked by our team. We'll email you.";
  else if (p.converted === 'done' && p.payout === 'waiting') working = isBuy ? `Converted to ${sym}` : 'Converted to naira';
  setStepDetail(document.getElementById(prefix + 'status-2'), received);
  if (working) setStepDetail(document.getElementById(prefix + 'status-3'), working, isBuy && p.payout === 'sent' ? p.explorer_url : null);
}

// What the customer sees while the payment partner holds or returns an order (never the partner's name).
const HELD_STATUS_NOTES = {
  SCHEDULED: type => type === 'sell'
    ? 'Your payout is queued and will reach your account shortly. No action needed.'
    : 'Your crypto is queued and will reach your wallet shortly. No action needed.',
  BLOCKED: () => "On hold for a routine security check. We'll email you, or chat with support to speed it up.",
  REVERSED: type => type === 'sell'
    ? "Your bank sent the payout back. Chat with support and we'll pay it again or refund you."
    : "The transfer came back. Chat with support and we'll sort it out.",
};

// Detail line under a step's title, with an optional "View on explorer" link.
function setStepDetail(stepEl, text, link = null) {
  const title = stepEl?.querySelector('.text-sm');
  if (!title) return;
  let el = stepEl.querySelector('.hostfi-step-detail');
  if (!el) {
    el = document.createElement('p');
    el.className = 'hostfi-step-detail text-xs text-gray-500 mt-0.5';
    title.after(el);
  }
  el.textContent = text;
  if (link) {
    const a = document.createElement('a');
    a.href = link;
    a.target = '_blank';
    a.rel = 'noopener noreferrer';
    a.className = 'ml-1 font-semibold text-velcro-navy underline';
    a.textContent = 'View on explorer';
    el.appendChild(a);
  }
}

// Renames a step, keeping its "· 11:34 AM" time. The original text is restored on a new order.
function setStepTitle(stepEl, text) {
  const title = stepEl?.querySelector('.text-sm');
  if (!title || !title.firstChild) return;
  if (!title.dataset.originalTitle) title.dataset.originalTitle = title.firstChild.textContent;
  title.firstChild.textContent = text;
}

function startStatusPoll(reference, type = 'buy', statusUrl = `/api/status?reference=${encodeURIComponent(reference)}`) {
  let reviewNotified = false;
  let inFlight = false; // payment in and being worked on: check often so no step is skipped
  let statusOnHold = false;
  document.querySelectorAll('.hostfi-step-detail').forEach(el => el.remove());
  document.querySelectorAll('[data-original-title]').forEach(t => {
    t.firstChild.textContent = t.dataset.originalTitle;
    delete t.dataset.originalTitle;
  });
  if (statusPollInterval) { clearTimeout(statusPollInterval); clearInterval(statusPollInterval); statusPollInterval = null; }
  activePollReference = reference;
  activePollType = 'standard';
  activePollTxType = type;
  activePollUrl = statusUrl; // HostFi orders poll our own record, not /api/status
  pollCount = 0;
  isPollingPaused = false;

  const doPoll = async () => {
    if (document.hidden) {
      isPollingPaused = true;
      return;
    }
    pollCount++;
    try {
      const res = await fetch(`${API_BASE}${statusUrl}`);
      if (res.ok) {
        const payload = await res.json();
        const data = payload.data || {};
        const status = data.status || payload.status;
        updateStatusUI(status, type);
        if (HELD_STATUS_NOTES[status]) {
          const prefix = type === 'sell' ? '' : 'b';
          setStepDetail(document.getElementById(prefix + (status === 'REVERSED' ? 'status-4' : 'status-3')), HELD_STATUS_NOTES[status](type));
          if (status !== 'SCHEDULED') document.getElementById(type + '-support-hint')?.classList.remove('hidden');
        }
        if (type === 'sell' && Array.isArray(data.hostfi_progress)) applyHostfiProgress(reference, data.hostfi_progress);
        // HostFi buys send by themselves; the Switch "Confirm" button means nothing for them.
        if (type === 'buy' && Array.isArray(data.hostfi_progress)) document.getElementById('bstatus-3-confirm')?.classList.add('hidden');
        if (Array.isArray(data.hostfi_progress)) showHostfiStepDetail(type, data.hostfi_progress);
        inFlight = ['DETECTED', 'CONFIRMED', 'RECEIVED', 'VERIFIED', 'PROCESSING'].includes(status);
        statusOnHold = status === 'SCHEDULED' || status === 'BLOCKED';
        if (status === 'REVIEW' && !reviewNotified) {
          reviewNotified = true;
          showToast("Your deposit needs a quick manual check. We'll email you once it's paid.", 'info');
          document.getElementById(type + '-support-hint')?.classList.remove('hidden');
        }

        if (type === 'sell') {
          const sellExpLink = document.getElementById('sell-status-explorer-link');
          const txHash = data.hash || data.signature || '';
          const txExplorer = data.explorer_url || (txHash ? getExplorerUrl(txHash, currentSellNetwork) : '');
          if (sellExpLink && txExplorer && txExplorer !== '#') {
            sellExpLink.href = txExplorer;
          }
          const actualSent = data.source?.amount || data.source_amount;
          if (actualSent && Number(actualSent) > 0) {
            const confirmAmtEl = document.getElementById('sell-confirm-amount');
            if (confirmAmtEl) {
              confirmAmtEl.textContent = Number(actualSent).toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: 6});
            }
          }
        }

        if (type === 'buy' && status === 'COMPLETED') {
          const explorerUrl = data.explorer_url || currentTxDetails.explorerUrl || '';
          const txHash = data.hash || currentTxDetails.hash || '';
          if (txHash) currentTxDetails.hash = txHash;
          if (explorerUrl) currentTxDetails.explorerUrl = explorerUrl;
          const explorerLink = document.getElementById('buy-explorer-link');
          const statusDetail = document.getElementById('buy-status-detail');
          if (explorerLink) {
            if (explorerUrl) {
              explorerLink.href = explorerUrl;
              explorerLink.classList.remove('hidden');
            } else if (txHash) {
              explorerLink.href = getExplorerUrl(txHash, currentBuyNetwork);
              explorerLink.classList.remove('hidden');
            }
          }
          if (statusDetail && txHash) {
            statusDetail.textContent = `Tx: ${txHash.slice(0, 12)}...${txHash.slice(-8)}`;
          }
        }

        if (status === 'COMPLETED' || status === 'FAILED' || status === 'CANCELLED' || status === 'REVERSED') {
          activePollReference = null;
          activePollType = null;
          if (statusPollInterval) { clearTimeout(statusPollInterval); statusPollInterval = null; }
          if (status === 'REVERSED') showToast('Your payout came back. Please chat with support.', 'error');
          if (status === 'COMPLETED') {
            showToast('Transaction Completed Successfully!', 'success');
            const txHash = data.hash || currentTxDetails.hash || '';
            const txExplorer = data.explorer_url || currentTxDetails.explorerUrl || '';
            const realAmount = data.source?.amount || data.source_amount || (type === 'sell' && data.amount ? data.amount : currentTxDetails.amount);
            const realDestAmount = data.destination?.amount || data.destination_amount || currentTxDetails.destinationAmount;
            const isBuy = (type === 'buy');
            const cryptoVal = isBuy ? realDestAmount : realAmount;
            const fiatVal = isBuy ? realAmount : realDestAmount;
            const modalData = {
              reference: currentTxDetails.reference || data.reference || '',
              amount: realAmount,
              destinationAmount: realDestAmount,
              cryptoAmount: cryptoVal,
              fiatAmount: fiatVal,
              paidAmount: isBuy ? fiatVal : null,
              currency: pickFiatCurrency(data.currency, isBuy ? data.source?.currency : data.destination?.currency, typeof currentCurrency !== 'undefined' ? currentCurrency : 'NGN'),
              bankName: currentTxDetails.bankName,
              accountNumber: currentTxDetails.accountNumber,
              accountName: currentTxDetails.accountName,
              asset: currentTxDetails.asset || currentBuyAsset || currentSellAsset,
              network: currentTxDetails.network || currentBuyNetwork || currentSellNetwork,
              walletAddress: currentTxDetails.walletAddress || data.wallet_address || '',
              explorerUrl: txExplorer,
              hash: txHash
            };
            currentTxDetails.amount = realAmount;
            currentTxDetails.destinationAmount = realDestAmount;
            currentTxDetails.hash = txHash;
            currentTxDetails.explorerUrl = txExplorer;
            setTimeout(() => showSuccessModal(type, modalData), 1500);
          } else if (status === 'FAILED') {
            showToast('Transaction Failed. Please contact support.', 'error');
          }
          return;
        }
      }
    } catch (e) { }

    let delay = 5000;
    if (statusUrl.startsWith('/api/transactions/')) {
      // HostFi: our own record, cheap to read. Every 3s once a payment is in, so no step is skipped.
      if (inFlight) delay = 3000;
      else if (pollCount > 60) delay = 15000; // still waiting for payment after ~5 minutes
    } else if (statusOnHold) delay = 60000; // held or queued: can take hours, no need to ask often
    else if (pollCount > 12) delay = 15000;
    else if (pollCount > 6) delay = 10000;
    statusPollInterval = setTimeout(doPoll, delay);
  };

  doPoll();
}

function startPajStatusPoll(txId, type = 'buy') {
  if (statusPollInterval) { clearTimeout(statusPollInterval); clearInterval(statusPollInterval); statusPollInterval = null; }
  activePollReference = txId;
  activePollType = 'paj';
  activePollTxType = type;
  pollCount = 0;
  isPollingPaused = false;

  const doPoll = async () => {
    if (document.hidden) {
      isPollingPaused = true;
      return;
    }
    pollCount++;
    try {
      const res = await fetch(`${API_BASE}/api/paj/status?id=${encodeURIComponent(txId)}`);
      if (res.ok) {
        const payload = await res.json();
        const data = payload.data || {};
        const status = data.status || 'INIT';
        const statusMap = {
          'INIT': 'AWAITING_DEPOSIT',
          'PAID': 'DETECTED',
          'PROCESSING': 'PROCESSING',
          'COMPLETED': 'COMPLETED',
          'FAILED': 'FAILED',
          'CANCELLED': 'CANCELLED'
        };
        const mappedStatus = statusMap[status] || status;
        updateStatusUI(mappedStatus, type);

        if (type === 'sell') {
          const sellExpLink = document.getElementById('sell-status-explorer-link');
          const txHash = data.signature || data.hash || '';
          const depositAddr = data.address || data.pubkey || data.deposit_address || data.recipient || '';
          if (sellExpLink) {
            if (txHash) {
              sellExpLink.href = `https://solscan.io/tx/${txHash}`;
            } else if (depositAddr) {
              sellExpLink.href = `https://solscan.io/account/${depositAddr}`;
            }
          }
        }

        if (status === 'COMPLETED') {
          const txHash = data.signature || data.hash || '';
          const explorerLink = document.getElementById((type === 'sell' ? '' : 'buy') + '-explorer-link');
          const statusDetail = document.getElementById((type === 'sell' ? '' : 'buy') + '-status-detail');

          if (explorerLink && txHash) {
            explorerLink.href = `https://solscan.io/tx/${txHash}`;
            explorerLink.classList.remove('hidden');
          }
          if (statusDetail && txHash) {
            statusDetail.textContent = `Tx: ${txHash.slice(0, 12)}...${txHash.slice(-8)}`;
          }
        }

        if (status === 'COMPLETED' || status === 'FAILED' || status === 'CANCELLED') {
          activePollReference = null;
          activePollType = null;
          if (statusPollInterval) { clearTimeout(statusPollInterval); statusPollInterval = null; }
          if (status === 'COMPLETED') {
            showToast('Transaction Completed Successfully!', 'success');
            const txHash = data.signature || data.hash || '';
            const isBuy = (type === 'buy');
            const cryptoVal = isBuy ? (data.amount || currentTxDetails.destinationAmount) : (data.amount || currentTxDetails.amount);
            const fiatVal = isBuy ? (data.fiatAmount || currentTxDetails.amount) : (data.fiatAmount || currentTxDetails.destinationAmount);
            const modalData = {
              reference: currentTxDetails.reference || txId,
              amount: fiatVal,
              destinationAmount: isBuy ? cryptoVal : fiatVal,
              cryptoAmount: cryptoVal,
              fiatAmount: fiatVal,
              paidAmount: isBuy ? fiatVal : null,
              currency: data.currency || (typeof currentCurrency !== 'undefined' ? currentCurrency : 'NGN'),
              asset: currentTxDetails.asset || 'SOL',
              network: 'solana',
              bankName: currentTxDetails.bankName,
              accountNumber: currentTxDetails.accountNumber,
              accountName: currentTxDetails.accountName,
              walletAddress: currentTxDetails.walletAddress || data.recipient || '',
              explorerUrl: txHash ? `https://solscan.io/tx/${txHash}` : '',
              hash: txHash
            };
            currentTxDetails.destinationAmount = cryptoVal;
            currentTxDetails.amount = fiatVal;
            currentTxDetails.hash = txHash;
            if (txHash) currentTxDetails.explorerUrl = `https://solscan.io/tx/${txHash}`;
            setTimeout(() => showSuccessModal(type, modalData), 1500);
          } else if (status === 'FAILED') {
            showToast('Transaction Failed. Please contact support.', 'error');
          }
          return;
        }
      }
    } catch (e) { }

    let delay = 5000;
    if (pollCount > 12) delay = 15000;
    else if (pollCount > 6) delay = 10000;
    statusPollInterval = setTimeout(doPoll, delay);
  };

  doPoll();
}

function getExplorerUrl(hash, network) {
  const explorers = {
    'solana': `https://solscan.io/tx/${hash}`,
    'ethereum': `https://etherscan.io/tx/${hash}`,
    'bsc': `https://bscscan.com/tx/${hash}`,
    'polygon': `https://polygonscan.com/tx/${hash}`,
    'arbitrum': `https://arbiscan.io/tx/${hash}`,
    'base': `https://basescan.org/tx/${hash}`,
    'tron': `https://tronscan.org/#/transaction/${hash}`,
    'bitcoin': `https://mempool.space/tx/${hash}`,
    'sui': `https://suivision.xyz/txblock/${hash}`,
    'optimism': `https://optimistic.etherscan.io/tx/${hash}`,
    'avalanche': `https://snowtrace.io/tx/${hash}`,
    'gnosis': `https://gnosisscan.io/tx/${hash}`,
    'celo': `https://celoscan.io/tx/${hash}`,
    'linea': `https://lineascan.build/tx/${hash}`,
    'sonic': `https://sonicscan.org/tx/${hash}`,
    'monad': `https://monadscan.io/tx/${hash}`,
    'plasma': `https://plasmascan.io/tx/${hash}`,
    'mantle': `https://mantlescan.info/tx/${hash}`,
    'hyperevm': `https://hyperevmscan.io/tx/${hash}`,
    'berachain': `https://berascan.io/tx/${hash}`
  };
  return explorers[String(network || '').toLowerCase()] || '#';
}

function getWalletExplorerUrl(address, network) {
  const explorers = {
    'solana': `https://solscan.io/account/${address}`,
    'ethereum': `https://etherscan.io/address/${address}`,
    'bsc': `https://bscscan.com/address/${address}`,
    'polygon': `https://polygonscan.com/address/${address}`,
    'arbitrum': `https://arbiscan.io/address/${address}`,
    'base': `https://basescan.org/address/${address}`,
    'tron': `https://tronscan.org/#/address/${address}`,
    'bitcoin': `https://mempool.space/address/${address}`,
    'sui': `https://suivision.xyz/account/${address}`,
    'optimism': `https://optimistic.etherscan.io/address/${address}`,
    'avalanche': `https://snowtrace.io/address/${address}`,
    'gnosis': `https://gnosisscan.io/address/${address}`,
    'celo': `https://celoscan.io/address/${address}`,
    'linea': `https://lineascan.build/address/${address}`,
    'sonic': `https://sonicscan.org/address/${address}`,
    'monad': `https://monadscan.io/address/${address}`,
    'plasma': `https://plasmascan.io/address/${address}`,
    'mantle': `https://mantlescan.info/address/${address}`,
    'hyperevm': `https://hyperevmscan.io/address/${address}`,
    'berachain': `https://berascan.io/address/${address}`
  };
  return explorers[String(network || '').toLowerCase()] || '#';
}

// Each step shows the time it was first reached. A reset (stamp = false) clears the times.
function stampStep(el, titleEl) {
  if (!titleEl || el.dataset.reachedAt) return;
  el.dataset.reachedAt = new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
  const t = document.createElement('span');
  t.className = 'step-time font-normal text-gray-400';
  t.textContent = ' · ' + el.dataset.reachedAt;
  titleEl.appendChild(t);
}
function clearStepStamp(el) {
  delete el.dataset.reachedAt;
  el.querySelector('.step-time')?.remove();
}

function updateStatusUI(status, type, stamp = true) {
  const prefix = type === 'sell' ? '' : 'b';
  const steps = [
    document.getElementById(prefix + 'status-1'),
    document.getElementById(prefix + 'status-2'),
    document.getElementById(prefix + 'status-3'),
    document.getElementById(prefix + 'status-4')
  ];
  const stepIcons = ['clock', 'search', 'refresh-cw', 'check-circle'];
  const statusMap = {
    'AWAITING_DEPOSIT': 1, 'PENDING': 1, 'INITIATED': 1,
    'DETECTED': 2, 'CONFIRMED': 2, 'RECEIVED': 2, 'VERIFIED': 2,
    'PROCESSING': 3, 'REVIEW': 3, 'SCHEDULED': 3, 'BLOCKED': 3,
    'COMPLETED': 4, 'FAILED': 4, 'EXPIRED': 4, 'CANCELLED': 4, 'REVERSED': 4
  };
  const step = statusMap[status] || 1;
  if (step >= 2) stopOrderHelp(type);

  steps.forEach((el, idx) => {
    if (!el) return;
    const targetStep = idx + 1;
    const iconContainer = el.querySelector('div[class*="rounded-full"]');
    const titleEl = el.querySelector('.text-sm');
    if (!stamp || targetStep > step) clearStepStamp(el);
    else stampStep(el, titleEl);

    if (targetStep === step) {
      // CURRENT step — active styling
      el.classList.remove('opacity-50', 'bg-gray-50');
      el.classList.add('bg-amber-50');
      if (iconContainer) {
        iconContainer.classList.remove('bg-gray-200');
        iconContainer.classList.add('bg-amber-100');
        // Restore original icon
        iconContainer.innerHTML = `<i data-lucide="${stepIcons[idx]}" class="w-4 h-4 text-amber-600"></i>`;
      }
      if (titleEl) {
        titleEl.classList.remove('text-gray-500');
        titleEl.classList.add('text-amber-700');
      }
      // Show confirm button on step 3 when processing
      const confirmBtn = document.getElementById(prefix + 'status-3-confirm');
      if (confirmBtn && targetStep === 3) {
        confirmBtn.classList.remove('hidden');
      }
    } else if (targetStep < step) {
      // COMPLETED steps — green styling + tick icon
      el.classList.remove('opacity-50', 'bg-gray-50', 'bg-amber-50');
      el.classList.add('bg-green-50');
      if (iconContainer) {
        iconContainer.classList.remove('bg-gray-200', 'bg-amber-100');
        iconContainer.classList.add('bg-green-100');
        // Replace with tick icon
        iconContainer.innerHTML = `<svg class="w-4 h-4 text-green-600" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg>`;
      }
      if (titleEl) {
        titleEl.classList.remove('text-gray-500', 'text-amber-700');
        titleEl.classList.add('text-green-700');
      }
      // Hide confirm button on step 3 if passed
      const confirmBtn = document.getElementById(prefix + 'status-3-confirm');
      if (confirmBtn && targetStep === 3) {
        confirmBtn.classList.add('hidden');
      }
    } else {
      // FUTURE steps — inactive styling
      el.classList.remove('bg-amber-50', 'bg-green-50');
      el.classList.add('opacity-50', 'bg-gray-50');
      if (iconContainer) {
        iconContainer.classList.remove('bg-amber-100', 'bg-green-100');
        iconContainer.classList.add('bg-gray-200');
        // Restore original icon
        iconContainer.innerHTML = `<i data-lucide="${stepIcons[idx]}" class="w-4 h-4 text-gray-500"></i>`;
      }
      if (titleEl) {
        titleEl.classList.remove('text-amber-700', 'text-green-700');
        titleEl.classList.add('text-gray-500');
      }
      // Hide confirm button on step 3 if not reached
      const confirmBtn = document.getElementById(prefix + 'status-3-confirm');
      if (confirmBtn && targetStep === 3) {
        confirmBtn.classList.add('hidden');
      }
    }
  });
  safeLucideInit();
}

// Polls for a HostFi deposit address that's still being generated. Stops when it arrives, when the
// customer starts over (currentReference changes), when the order ends, or after 15 minutes.
let hostfiAddressTimer = null;
function waitForHostfiAddress(ref, onReady) {
  clearTimeout(hostfiAddressTimer);
  const started = Date.now();
  const tick = async () => {
    if (currentReference !== ref) return;
    try {
      const res = await fetch(`${API_BASE}/api/hostfi/orders/${encodeURIComponent(ref)}/address`);
      const p = await res.json().catch(() => ({}));
      const d = (p && p.data) || {};
      if (d.address) { if (currentReference === ref) onReady(d); return; }
      if (d.status && d.status !== 'AWAITING_DEPOSIT') return;
    } catch (e) { /* network blip: try again */ }
    if (Date.now() - started > 15 * 60 * 1000) {
      safeSetText('sell-wallet-address', "We couldn't create your address. Tap Start over, or contact support with your reference.");
      return;
    }
    hostfiAddressTimer = setTimeout(tick, 3000);
  };
  hostfiAddressTimer = setTimeout(tick, 2000);
}

function copyAddress(elementId) {
  const el = document.getElementById(elementId);
  if (el.dataset.pending) { showToast('Your deposit address is still being created.', 'info'); return; }
  const text = el.textContent;
  navigator.clipboard.writeText(text).then(() => {
    showToast('Copied to clipboard!', 'success');
    el.parentElement.classList.add('copy-flash');
    setTimeout(() => el.parentElement.classList.remove('copy-flash'), 600);
  });
}

let fullSuccessRecipient = '';
function copySuccessDetail() {
  if (!fullSuccessRecipient) {
    const el = document.getElementById('success-detail');
    if (el) fullSuccessRecipient = el.getAttribute('data-full-val') || el.textContent;
  }
  if (!fullSuccessRecipient || fullSuccessRecipient === '-') return;
  copyText(fullSuccessRecipient, 'Recipient copied to clipboard!');
}

function copySuccessReference() {
  const el = document.getElementById('success-reference');
  if (!el) return;
  const ref = el.getAttribute('data-full-ref') || el.textContent;
  if (!ref || ref === '-') return;
  copyText(ref, 'Reference copied!');
}

function copyText(text, label = 'Copied to clipboard!') {
  if (!text) return;
  if (navigator.clipboard && navigator.clipboard.writeText) {
    navigator.clipboard.writeText(text).then(() => {
      showToast(label, 'success');
    }).catch(() => fallbackCopy(text, label));
  } else {
    fallbackCopy(text, label);
  }
}

function fallbackCopy(text, label) {
  try {
    const t = document.createElement('textarea');
    t.value = text;
    document.body.appendChild(t);
    t.select();
    document.execCommand('copy');
    document.body.removeChild(t);
    showToast(label, 'success');
  } catch (e) {
    showToast("Couldn't copy. Press and hold to copy it instead.", 'error');
  }
}

function updateStepIndicators(direction) {
  const asset = direction === 'OFFRAMP' ? currentSellAsset : currentBuyAsset;
  const network = direction === 'OFFRAMP' ? currentSellNetwork : currentBuyNetwork;
  const amount = direction === 'OFFRAMP' ? getNum('sell-amount') : getNum('buy-amount');
  const details = direction === 'OFFRAMP' ? currentBankCode : document.getElementById('buy-wallet').value.trim();

  const steps = [!!asset, !!network, amount > 0 || (direction === 'OFFRAMP' && currentProvider === 'hostfi'), !!details];

  for (let i = 0; i < 4; i++) {
    const dot = document.getElementById(`step-${i + 1}`);
    const line = document.getElementById(`line-${i + 1}`);
    if (dot) dot.className = 'step-dot ' + (steps[i] ? 'active' : 'inactive');
    if (line) line.className = 'step-line ' + (steps[i] ? 'active' : '');
  }
}

function saveRecentOrder(tx) {
  if (!tx || !tx.reference) return;
  try {
    const list = JSON.parse(localStorage.getItem('velcro_recent_orders') || '[]');
    const filtered = list.filter(item => item.reference !== tx.reference);
    filtered.unshift({
      reference: tx.reference,
      type: (tx.type || 'buy').toUpperCase() === 'BUY' ? 'ONRAMP' : 'OFFRAMP',
      status: 'AWAITING_DEPOSIT',
      asset: tx.asset || 'USDT',
      amount: tx.amount,
      destination_amount: tx.destinationAmount,
      wallet_address: tx.walletAddress,
      created_at: new Date().toISOString().replace('T', ' ').slice(0, 19),
      meta: { network: tx.network }
    });
    localStorage.setItem('velcro_recent_orders', JSON.stringify(filtered.slice(0, 20)));
  } catch (e) {
    console.warn('Failed to save recent order locally', e);
  }
}

function lockSellForm() {
  const inputs = document.querySelectorAll('#form-sell input:not(#sell-tx-hash), #form-sell .asset-pill, #form-sell .network-pill, #form-sell .custom-select-trigger, #form-sell .swap-btn');
  inputs.forEach(el => {
    el.disabled = true;
    el.classList.add('opacity-50', 'pointer-events-none');
  });
}
function unlockSellForm() {
  const inputs = document.querySelectorAll('#form-sell input:not(#sell-tx-hash), #form-sell .asset-pill, #form-sell .network-pill, #form-sell .custom-select-trigger, #form-sell .swap-btn');
  inputs.forEach(el => {
    el.disabled = false;
    el.classList.remove('opacity-50', 'pointer-events-none');
  });
}
async function resetSellTransaction() {
  if (typeof popOrderHistory === 'function') popOrderHistory('sell');
  clearTimeout(hostfiAddressTimer);
  delete document.getElementById('sell-wallet-address').dataset.pending;
  document.getElementById('sell-tx-hash').placeholder = '0x...';
  if (currentReference) {
    try {
      fetch(`${API_BASE}/api/cancel`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ reference: currentReference })
      });
    } catch (e) { console.error('Failed to cancel transaction:', e); }
  }
  document.getElementById('sell-generated-address').classList.add('hidden');
  renderSellDepositQr('');
  const statusExplorerLink = document.getElementById('sell-status-explorer-link');
  if (statusExplorerLink) statusExplorerLink.href = '#';
  document.getElementById('sell-btn').disabled = false;
  document.getElementById('sell-btn').classList.remove('opacity-50', 'cursor-not-allowed');
  document.getElementById('sell-btn').innerHTML = '<i data-lucide="wallet" class="w-5 h-5"></i> Get deposit address';
  safeLucideInit();
  unlockSellForm();
  if (statusPollInterval) clearInterval(statusPollInterval);
  if (sellExpiryInterval) { clearInterval(sellExpiryInterval); sellExpiryInterval = null; }
  stopOrderHelp('sell');
  updateStatusUI('AWAITING_DEPOSIT', 'sell', false);
  // Put back the default copy a HostFi order may have changed.
  safeSetText('sell-expiry-text', 'This address is valid for 60 minutes. Please send before expiry.');
  safeSetText('sell-status-hint', "We usually detect deposits within a minute. You can close this page — we'll email your receipt.");
  document.getElementById('sell-memo')?.classList.add('hidden');
  currentReference = '';
  currentTxDetails = null;
}
// The buy order screen shows either a bank account to transfer to, or, for mobile money buys
// without one, the wallet Switch is billing plus Switch's own instructions.
function setBuyPaymentMode(mode, info = {}) {
  const momo = mode === 'momo';
  document.getElementById('buy-bank-details')?.classList.toggle('hidden', momo);
  document.getElementById('buy-copy-account-btn')?.classList.toggle('hidden', momo);
  document.getElementById('buy-momo-details')?.classList.toggle('hidden', !momo);
  safeSetText('buy-pay-label', momo ? 'Amount to approve' : 'Transfer exactly this amount');
  safeSetText('buy-expiry-text', momo
    ? 'Approve the payment request on your phone before it expires. If no prompt appears, follow the steps below.'
    : 'This account is valid for 60 minutes. Please transfer before expiry.');
  const notesEl = document.getElementById('buy-momo-notes');
  const link = document.getElementById('buy-momo-link');
  if (!momo) {
    if (notesEl) notesEl.innerHTML = '';
    link?.classList.add('hidden');
    return;
  }
  safeSetText('buy-momo-payer', info.payer || '-');
  const dep = info.deposit || {};
  const data = info.data || {};
  const rawNotes = dep.note ?? data.note ?? [];
  const notes = (Array.isArray(rawNotes) ? rawNotes : [rawNotes]).filter(n => typeof n === 'string' && n.trim());
  if (!notes.length) notes.push('Check your phone for a mobile money prompt and approve it with your PIN.');
  if (notesEl) notesEl.innerHTML = notes.map(n => `<li>${escapeHtml(n)}</li>`).join('');
  // Some operators finish the payment on a hosted page instead of a phone prompt.
  const url = [dep.url, dep.link, dep.payment_url, dep.checkout_url, dep.authorization_url, data.payment_url, data.checkout_url]
    .find(u => typeof u === 'string' && /^https:\/\//i.test(u));
  if (link) {
    link.classList.toggle('hidden', !url);
    link.href = url || '#';
  }
}

function lockBuyForm() {
  const inputs = document.querySelectorAll('#form-buy input, #form-buy select, #form-buy .asset-pill, #form-buy .network-pill, #form-buy .custom-select-trigger, #form-buy .swap-btn');
  inputs.forEach(el => {
    el.disabled = true;
    el.classList.add('opacity-50', 'pointer-events-none');
  });
}
function unlockBuyForm() {
  const inputs = document.querySelectorAll('#form-buy input, #form-buy select, #form-buy .asset-pill, #form-buy .network-pill, #form-buy .custom-select-trigger, #form-buy .swap-btn');
  inputs.forEach(el => {
    el.disabled = false;
    el.classList.remove('opacity-50', 'pointer-events-none');
  });
}
async function resetBuyTransaction() {
  if (typeof popOrderHistory === 'function') popOrderHistory('buy');
  if (currentReference) {
    try {
      fetch(`${API_BASE}/api/cancel`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ reference: currentReference })
      });
    } catch (e) { console.error('Failed to cancel transaction:', e); }
  }
  document.getElementById('buy-generated-account').classList.add('hidden');
  setBuyPaymentMode('bank');
  document.getElementById('buy-btn').disabled = false;
  document.getElementById('buy-btn').classList.remove('opacity-50', 'cursor-not-allowed');
  document.getElementById('buy-btn').innerHTML = '<i data-lucide="landmark" class="w-5 h-5"></i> Get payment details';
  safeLucideInit();
  unlockBuyForm();
  if (statusPollInterval) clearInterval(statusPollInterval);
  if (buyExpiryInterval) { clearInterval(buyExpiryInterval); buyExpiryInterval = null; }
  stopOrderHelp('buy');
  updateStatusUI('AWAITING_DEPOSIT', 'buy', false);
  currentReference = '';
  currentTxDetails = null;
}
