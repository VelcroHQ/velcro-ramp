// Velcro Convert admin dashboard.

// Dark mode toggle
function toggleDarkMode() {
    const html = document.documentElement;
    const isDark = html.classList.toggle('dark');
    localStorage.setItem('velcro-admin-theme', isDark ? 'dark' : 'light');
    updateDarkModeIcon();
}
function updateDarkModeIcon() {
    const btn = document.getElementById('dark-mode-toggle');
    if (!btn) return;
    const isDark = document.documentElement.classList.contains('dark');
    btn.title = isDark ? 'Switch to light mode' : 'Switch to dark mode';
    btn.innerHTML = (isDark
        ? '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="5"/><path d="M12 1v2M12 21v2M4.22 4.22l1.42 1.42M18.36 18.36l1.42 1.42M1 12h2M21 12h2M4.22 19.78l1.42-1.42M18.36 5.64l1.42-1.42"/></svg>'
        : '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3a6 6 0 0 0 9 9 9 9 0 1 1-9-9Z"/></svg>')
        + `<span>${isDark ? 'Light mode' : 'Dark mode'}</span>`;
}
document.addEventListener('DOMContentLoaded', updateDarkModeIcon);

// Sidebar links are list items; let Enter and Space open them like buttons.
document.addEventListener('keydown', (e) => {
    const item = e.target.closest && e.target.closest('nav li[role="button"]');
    if (item && (e.key === 'Enter' || e.key === ' ')) {
        e.preventDefault();
        item.click();
    }
});

// Dates the way people read them here: "3 Dec 2026, 14:05" (and "3 Dec 2026" without the time).
// Database times carry no zone. /api/admin/stats reports the database clock next to UTC, so the
// offset is known and every time shows in this browser's zone. Until then they show as stored.
let dbOffsetMs = null;
function setDbClock(clock) {
    if (!clock || !clock.db || !clock.utc) return;
    const diff = Date.parse(clock.db.replace(' ', 'T') + 'Z') - Date.parse(clock.utc.replace(' ', 'T') + 'Z');
    if (!isNaN(diff)) dbOffsetMs = Math.round(diff / 900000) * 900000; // zones move in 15-minute steps
}
function parseAdminDate(v) {
    if (!v) return null;
    if (v instanceof Date) return v;
    if (typeof v === 'string' && /^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}(:\d{2})?$/.test(v)) {
        const iso = v.replace(' ', 'T');
        const d = dbOffsetMs === null ? new Date(iso) : new Date(Date.parse(iso + 'Z') - dbOffsetMs);
        return isNaN(d) ? null : d;
    }
    const d = new Date(v);
    return isNaN(d) ? null : d;
}
function fmtDate(v) {
    const d = parseAdminDate(v);
    return d ? d.toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' }) : '—';
}
function fmtDateTime(v) {
    const d = parseAdminDate(v);
    if (!d) return '—';
    return `${fmtDate(d)}, ${d.toLocaleTimeString('en-GB', { hour: '2-digit', minute: '2-digit' })}`;
}
// Recent things read better as "5 min ago"; anything older than a day gets the date.
function fmtAgo(v) {
    const d = parseAdminDate(v);
    if (!d) return '—';
    const s = Math.round((Date.now() - d.getTime()) / 1000);
    if (s < 0 || s >= 86400) return fmtDateTime(d);
    if (s < 60) return 'Just now';
    if (s < 3600) return `${Math.floor(s / 60)} min ago`;
    return `${Math.floor(s / 3600)} h ago`;
}

// "Buy" / "Sell" instead of the provider words ONRAMP / OFFRAMP.
function sideLabel(type) {
    return String(type).toUpperCase() === 'ONRAMP' ? 'Buy' : 'Sell';
}

// Red counters on the sidebar (and phone tabs) for things waiting on an admin.
function renderAttention(a) {
    a = a || {};
    const merchants = (a.merchants || 0) + (a.domains || 0) + (a.merchant_withdrawals || 0);
    const hostfi = (a.hostfi_deposits || 0) + (a.hostfi_buys || 0);
    const referrals = a.referral_withdrawals || 0;
    const orders = a.receipt_mismatch || 0;
    const held = a.held_orders || 0;
    const swaps = a.held_swaps || 0;
    const refunds = a.refunds || 0;
    const setBadge = (id, n) => {
        const el = document.getElementById(id);
        if (!el) return;
        el.hidden = !n;
        el.textContent = n > 99 ? '99+' : String(n);
    };
    setBadge('nav-badge-merchants', merchants);
    setBadge('tab-badge-merchants', merchants);
    setBadge('nav-badge-hostfi', hostfi);
    setBadge('nav-badge-referrals', referrals);
    setBadge('nav-badge-switch', swaps);
    setBadge('nav-badge-refunds', refunds);
    setBadge('tab-badge-more', hostfi + referrals + swaps + refunds);
    setBadge('nav-badge-transactions', orders + held);

    const box = document.getElementById('attention-list');
    if (!box) return;
    const items = [
        [orders, 'customer was emailed a receipt for an order', 'customers were emailed receipts for orders', "that isn't completed|that aren't completed", "showReceiptMismatches()", 'mail-warning'],
        [held, 'order is', 'orders are', 'on hold or had the payout sent back', "showHeldOrders()", 'shield-alert'],
        [refunds, 'customer is', 'customers are', 'owed money back', "switchSection('refunds')", 'undo-2'],
        [swaps, 'swap is', 'swaps are', 'on hold or sent back', "switchSection('switch')", 'repeat'],
        [a.merchants, 'merchant application', 'merchant applications', 'to review', "switchSection('merchants'); setMerchantFilter('PENDING')", 'store'],
        [a.domains, 'domain payment', 'domain payments', 'to confirm', "switchSection('merchants'); setMerchantFilter('DOMAINS')", 'globe'],
        [a.merchant_withdrawals, 'merchant payout', 'merchant payouts', 'to send', "switchSection('merchants'); document.getElementById('merchant-withdrawals-card')?.scrollIntoView({ behavior: 'smooth' })", 'banknote'],
        [a.referral_withdrawals, 'referral payout', 'referral payouts', 'to send', "switchSection('referrals')", 'gift'],
        [a.hostfi_deposits, 'HostFi sell', 'HostFi sells', 'need a decision', "switchSection('hostfi')", 'bitcoin'],
        [a.hostfi_buys, 'HostFi buy', 'HostFi buys', 'need a decision', "switchSection('hostfi'); document.getElementById('hostfi-buys-card')?.scrollIntoView({ behavior: 'smooth' })", 'bitcoin'],
    ].filter(([n]) => n > 0);
    box.innerHTML = items.length
        ? items.map(([n, one, many, verb, go, icon]) => `
            <button type="button" class="attention-item" onclick="${go}">
                <span class="attention-icon"><i data-lucide="${icon}"></i></span>
                <span class="attention-text"><b>${n}</b> ${n === 1 ? one : many} ${verb.includes('|') ? verb.split('|')[n === 1 ? 0 : 1] : (n === 1 ? verb.replace(/^need /, 'needs ') : verb)}</span>
                <i data-lucide="chevron-right" class="attention-go"></i>
            </button>`).join('')
        : '<p class="attention-clear"><i data-lucide="check-circle-2"></i> Nothing is waiting on you.</p>';
    if (window.lucide) lucide.createIcons();
}

// API Base URL config. All API requests are relative paths so that the panel
// remains origin-agnostic (e.g. ramp.usevelcro.com/goat).
const API_BASE = '';

// Only a signed session token is stored, never the password. Older builds saved the raw
// password under this key; anything that is not a token is discarded and forces a fresh login.
let savedKey = localStorage.getItem('velcro_admin_key') || '';
if (!/^Bearer adm1\./.test(savedKey)) {
    localStorage.removeItem('velcro_admin_key');
    savedKey = '';
}
let adminKey = savedKey;
let currentTxs = [];
let currentUsers = [];

function authenticate() {
    const pass = document.getElementById('admin-pass').value.trim().replace(/^Bearer\s+/i, '');
    const errEl = document.getElementById('auth-error');
    errEl.style.display = 'none';

    fetch(`${API_BASE}/api/admin/login`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ password: pass })
    })
        .then(async res => {
            const data = await res.json().catch(() => ({}));
            if (!res.ok) {
                const msg = res.status === 401 ? 'Wrong password. Try again.' : (data.error || `server returned ${res.status}`);
                return Promise.reject(new Error(msg));
            }
            return data;
        })
        .then(data => {
            adminKey = `Bearer ${data.token}`;
            localStorage.setItem('velcro_admin_key', adminKey);
            document.getElementById('admin-pass').value = '';
            document.getElementById('auth-overlay').style.display = 'none';
            fetchData();
        })
        .catch(err => {
            errEl.innerText = err.message.startsWith('Too many') || err.message.startsWith('Wrong') ? err.message : "Couldn't reach the server: " + err.message;
            errEl.style.display = 'block';
        });
}

let currentConfig = {};
let currentSettings = null;
let currentStats = null;

const usd0 = v => '$' + safeNum(v).toLocaleString('en-US', { maximumFractionDigits: 0 });
const ngn0 = v => '₦' + safeNum(v).toLocaleString('en-US', { maximumFractionDigits: 0 });

function renderDashboardStats(st) {
    const vol = st.volume || { buy: {}, sell: {} };
    const set = (id, text) => { const el = document.getElementById(id); if (el) el.innerText = text; };
    set('stat-total-volume', usd0(st.totalVolumeUSD));
    set('stat-total-volume-ngn', `≈ ${ngn0(st.totalVolumeNGN)}`);
    set('stat-completed', safeNum(st.completedTransactions).toLocaleString('en-US'));
    const rate = st.allTransactions ? Math.round(st.completedTransactions / st.allTransactions * 100) : 0;
    set('stat-success-rate', `of ${safeNum(st.allTransactions).toLocaleString('en-US')} placed · ${rate}%`);
    set('stat-pending', safeNum(st.openTransactions).toLocaleString('en-US'));
    set('stat-total-users', safeNum(st.totalUsers).toLocaleString('en-US'));
    set('stat-onramp-vol', usd0(vol.buy.usd));
    set('stat-onramp-sub', `≈ ${ngn0(vol.buy.ngn)} · ${safeNum(vol.buy.count).toLocaleString('en-US')} completed`);
    set('stat-offramp-vol', usd0(vol.sell.usd));
    set('stat-offramp-sub', `≈ ${ngn0(vol.sell.ngn)} · ${safeNum(vol.sell.count).toLocaleString('en-US')} completed`);
    const fees = st.developerFees || {};
    set('stat-total-earned', `${safeNum(fees.paj ?? fees.amount).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })} ${fees.currency || 'USDC'}`);
    set('dash-updated', `Updated ${new Date().toLocaleTimeString('en-GB', { hour: '2-digit', minute: '2-digit' })}`);
    renderAttention(st.attention);
}

function showToast(message, type = 'info') {
    let container = document.getElementById('toast-container');
    if (!container) {
        container = document.createElement('div');
        container.id = 'toast-container';
        container.style.cssText = 'position:fixed;bottom:24px;right:24px;z-index:99999;display:flex;flex-direction:column;gap:10px;pointer-events:none;';
        document.body.appendChild(container);
    }
    const toast = document.createElement('div');
    toast.style.cssText = 'pointer-events:auto;min-width:240px;max-width:380px;padding:12px 18px;border-radius:10px;font-size:13px;font-weight:600;box-shadow:0 10px 25px rgba(0,0,0,0.15);transition:all 0.3s ease;display:flex;align-items:center;gap:10px;color:white;opacity:0;transform:translateY(10px);';
    if (type === 'success') {
        toast.style.background = '#10B981';
    } else if (type === 'error') {
        toast.style.background = '#EF4444';
    } else {
        toast.style.background = '#0D0D59';
    }
    toast.innerText = message;
    container.appendChild(toast);
    requestAnimationFrame(() => {
        toast.style.opacity = '1';
        toast.style.transform = 'translateY(0)';
    });
    setTimeout(() => {
        toast.style.opacity = '0';
        toast.style.transform = 'translateY(10px)';
        setTimeout(() => toast.remove(), 300);
    }, 3500);
}

async function fetchData() {
    const btn = document.querySelector('.refresh-btn');
    if (btn) btn.classList.add('spinning');
    const headers = { 'Authorization': adminKey };

    try {
        // Fetch stats, config, transactions, users, settings in parallel for maximum speed
        const [statsRes, configRes, txRes, userRes, settingsRes] = await Promise.all([
            fetch(`${API_BASE}/api/admin/stats`, { headers }),
            fetch(`${API_BASE}/api/admin/config`, { headers }),
            fetch(`${API_BASE}/api/admin/transactions`, { headers }),
            fetch(`${API_BASE}/api/admin/users`, { headers }),
            fetch(`${API_BASE}/api/admin/settings`, { headers })
        ]);

        if ([statsRes, configRes, txRes, userRes, settingsRes].some(r => r.status === 401)) {
            throw new Error('Status: 401');
        }

        // 1. Stats (every order, counted on the server)
        if (statsRes.ok) {
            currentStats = await statsRes.json();
            setDbClock(currentStats.clock);
            renderDashboardStats(currentStats);
        }

        // 2. Config (recipient address, etc.)
        if (configRes.ok) {
            currentConfig = await configRes.json();
            const recipientEl = document.getElementById('withdraw-recipient-display');
            if (recipientEl && currentConfig.developer_recipient) {
                recipientEl.innerText = currentConfig.developer_recipient.slice(0, 6) + '...' + currentConfig.developer_recipient.slice(-6);
                recipientEl.title = currentConfig.developer_recipient;
            }
            const banner = document.getElementById('withdraw-security-banner');
            const withdrawBtn = document.getElementById('btn-withdraw-otp');
            if (banner && currentConfig.withdrawal_allowed === false) {
                banner.classList.remove('hidden');
                if (withdrawBtn) {
                    withdrawBtn.style.opacity = '0.5';
                    withdrawBtn.style.cursor = 'not-allowed';
                    withdrawBtn.title = 'Withdrawal blocked — address not whitelisted';
                }
            } else if (banner) {
                banner.classList.add('hidden');
                if (withdrawBtn) {
                    withdrawBtn.style.opacity = '1';
                    withdrawBtn.style.cursor = 'pointer';
                    withdrawBtn.title = 'Withdraw any remaining Switch API fees to Solana wallet';
                }
            }
        }

        // 3. Transactions
        if (txRes.ok) {
            currentTxs = scrub(await txRes.json());
            fillOriginFilter(currentTxs);
            applyFilters(true); // keeps whatever the Orders page is filtered to
        }

        // 4. Users (Wallets)
        if (userRes.ok) {
            const users = scrub(await userRes.json());
            currentUsers = users || [];
            renderUsers(currentUsers);
        }

        // 5. Settings
        if (settingsRes.ok) {
            const settings = await settingsRes.json();
            currentSettings = settings;
            fillBlocklist(settings);
            document.getElementById('fee-input').value = settings.platform_fee;
            if (document.getElementById('paj-fee-input')) {
                document.getElementById('paj-fee-input').value = settings.paj_fee !== undefined ? settings.paj_fee : 0.5;
            }
            if (document.getElementById('paj-margin-input')) {
                document.getElementById('paj-margin-input').value = settings.paj_rate_margin !== undefined ? settings.paj_rate_margin : 0.0;
            }
            document.getElementById('buy-max-input').value = settings.buy_max_limit;
            document.getElementById('sell-min-input').value = settings.sell_min_limit;
            document.getElementById('sell-max-input').value = settings.sell_max_limit;
            document.getElementById('paj-email-input').value = settings.paj_email || '';
            if (document.getElementById('telegram-bot-token')) {
                document.getElementById('telegram-bot-token').value = settings.telegram_bot_token || '';
                document.getElementById('telegram-chat-id').value = settings.telegram_chat_id || '';
                document.getElementById('telegram-alerts-toggle').checked = !!settings.telegram_alerts_enabled;
            }
            if (document.getElementById('smtp-host')) {
                document.getElementById('smtp-host').value = settings.smtp_host || '';
                document.getElementById('smtp-port').value = settings.smtp_port || 587;
                document.getElementById('smtp-user').value = settings.smtp_user || '';
                document.getElementById('smtp-pass').value = settings.smtp_pass_masked || (settings.smtp_pass ? '••••••••' : '');
                document.getElementById('smtp-from').value = settings.smtp_from || '';
                document.getElementById('mailhive-api-key').value = settings.mailhive_api_key_set ? '••••••••' : '';
                const mailhiveNote = document.getElementById('mailhive-key-note');
                if (mailhiveNote) mailhiveNote.style.display = settings.mailhive_key_from_env ? '' : 'none';
                const testTarget = document.getElementById('test-email-target');
                if (testTarget && !testTarget.value) {
                    testTarget.value = settings.paj_email || 'shehukamal6@gmail.com';
                }
            }
        }

        // Analytics needs both the orders and the fee settings.
        computeStats(currentTxs);

        // 6. PAJ Session
        await fetchPajSession();

        // 7. Background pre-fetch merchants & domain upgrades for instant tab rendering
        fetchMerchants();

        lucide.createIcons();
    } catch (e) {
        console.error(e);
        if (e.message.includes('401')) { logout(); return; }
        const isRateLimit = e.message.includes('429');
        const errMsg = isRateLimit ? 'Rate limit exceeded. Please wait a minute before retrying.' : 'Unable to connect to server.';
        
        // Show connection error in stats area
        ['stat-total-users', 'stat-total-earned', 'stat-completed', 'stat-pending', 'stat-onramp-vol', 'stat-offramp-vol'].forEach(id => {
            const el = document.getElementById(id);
            if (el) el.innerText = '—';
        });
        document.getElementById('stat-total-volume').innerText = isRateLimit ? 'Rate limit exceeded' : 'Server unreachable';
        document.getElementById('dash-updated').innerText = errMsg;
        const retryBtn = `<button onclick="fetchData()" class="btn-primary" style="margin-top: 10px; width: auto; padding: 10px 22px;">Try again</button>`;
        document.getElementById('tx-summary-body').innerHTML = `<tr><td colspan="6" style="text-align:center;color:var(--failed);padding:20px;">${errMsg}<br>${retryBtn}</td></tr>`;
        document.getElementById('all-tx-body').innerHTML = `<tr><td colspan="8" style="text-align:center;color:var(--failed);padding:20px;">${errMsg}<br>${retryBtn}</td></tr>`;
    } finally {
        if (btn) btn.classList.remove('spinning');
    }
}

function setPajMessage(text, type) {
    const el = document.getElementById('paj-message');
    el.innerText = text;
    el.classList.remove('hidden');
    if (type === 'error') {
        el.style.background = '#fef2f2';
        el.style.color = '#dc2626';
        el.style.borderColor = '#fecaca';
    } else if (type === 'success') {
        el.style.background = '#f0fdf4';
        el.style.color = '#166534';
        el.style.borderColor = '#bbf7d0';
    } else {
        el.style.background = '#f8f9fc';
        el.style.color = 'var(--text-main)';
        el.style.borderColor = 'var(--border)';
    }
    setTimeout(() => el.classList.add('hidden'), 6000);
}

function formatDate(d) {
    if (!d) return '';
    const date = new Date(d);
    if (isNaN(date.getTime())) return '';
    return date.toLocaleString('en-US', { month: 'short', day: 'numeric', year: 'numeric', hour: '2-digit', minute: '2-digit' });
}

function setPajStatus(state, title, sub, iconName, expiresAt) {
    const statusEl = document.getElementById('paj-session-status');
    const iconWrap = document.getElementById('paj-status-icon');
    const titleEl = document.getElementById('paj-status-title');
    const subEl = document.getElementById('paj-status-sub');

    titleEl.innerText = title;
    let subtitle = sub || '';
    if (state === 'active' && expiresAt) {
        subtitle += (subtitle ? ' · ' : '') + 'Expires ' + formatDate(expiresAt);
    }
    subEl.innerText = subtitle;
    iconWrap.innerHTML = `<i data-lucide="${iconName}" style="width: 20px; height: 20px; color: white;"></i>`;

    if (state === 'active') {
        statusEl.style.background = '#f0fdf4';
        statusEl.style.borderColor = '#bbf7d0';
        iconWrap.style.background = 'var(--success)';
    } else if (state === 'expired') {
        statusEl.style.background = '#fffbeb';
        statusEl.style.borderColor = '#fde68a';
        iconWrap.style.background = '#f59e0b';
    } else if (state === 'error') {
        statusEl.style.background = '#fef2f2';
        statusEl.style.borderColor = '#fecaca';
        iconWrap.style.background = 'var(--failed)';
    } else {
        statusEl.style.background = '#f8f9fc';
        statusEl.style.borderColor = 'var(--border)';
        iconWrap.style.background = '#cbd5e1';
    }
    if (window.lucide) lucide.createIcons();
}

async function fetchPajSession() {
    try {
        const res = await fetch(`${API_BASE}/api/paj/session`, { headers: { 'Authorization': adminKey } });
        const data = await res.json();
        const status = data.data || {};
        const otpSection = document.getElementById('paj-otp-section');
        const initiateBtn = document.getElementById('paj-initiate-btn');

        if (status.isValid) {
            setPajStatus('active', 'Session Active', `Email: ${status.email || '-'}`, 'check', status.expiresAt);
            if (otpSection) otpSection.classList.add('hidden');
            if (initiateBtn) initiateBtn.innerHTML = '<i data-lucide="refresh-cw" style="width: 16px; height: 16px;"></i><span>Re-initiate</span>';
        } else if (status.hasSession) {
            setPajStatus('expired', 'Session Expired', `Email: ${status.email || '-'} — Re-verify to continue`, 'clock', status.expiresAt);
            if (otpSection) otpSection.classList.remove('hidden');
            if (initiateBtn) initiateBtn.innerHTML = '<i data-lucide="send" style="width: 16px; height: 16px;"></i><span>Initiate Session</span>';
        } else {
            setPajStatus('inactive', 'No Active Session', 'Launch session manager to activate', 'shield-alert');
            if (otpSection) otpSection.classList.add('hidden');
            if (initiateBtn) initiateBtn.innerHTML = '<i data-lucide="send" style="width: 16px; height: 16px;"></i><span>Initiate Session</span>';
        }
        if (window.lucide) lucide.createIcons();
    } catch (e) {
        setPajStatus('error', 'Connection Error', 'Could not reach PAJ service', 'wifi-off');
        console.error('PAJ session fetch failed:', e);
    }
}

async function initiatePajSession() {
    const btn = document.getElementById('paj-initiate-btn');
    const originalHTML = btn.innerHTML;
    btn.innerHTML = '<i data-lucide="loader-2" style="width: 16px; height: 16px;" class="spinning"></i><span>Sending...</span>';
    btn.disabled = true;
    try {
        const res = await fetch(`${API_BASE}/api/admin/paj/initiate`, {
            method: 'POST',
            headers: { 'Authorization': adminKey, 'Content-Type': 'application/json' }
        });
        const data = await res.json();
        if (data.success) {
            setPajMessage('OTP sent! Check your email inbox.', 'success');
            document.getElementById('paj-otp-section').classList.remove('hidden');
            document.getElementById('paj-otp-input').focus();
        } else {
            setPajMessage(data.error || 'Failed to initiate PAJ session', 'error');
        }
    } catch (e) {
        setPajMessage('Error: ' + e.message, 'error');
    } finally {
        btn.innerHTML = originalHTML;
        btn.disabled = false;
        if (window.lucide) lucide.createIcons();
    }
}

async function verifyPajOtp() {
    const otp = document.getElementById('paj-otp-input').value.trim();
    if (!otp) { setPajMessage('Please enter the OTP', 'error'); return; }
    const btn = document.getElementById('paj-verify-btn');
    const originalText = btn.innerText;
    btn.innerText = 'Verifying...';
    btn.disabled = true;
    try {
        const res = await fetch(`${API_BASE}/api/admin/paj/verify`, {
            method: 'POST',
            headers: { 'Authorization': adminKey, 'Content-Type': 'application/json' },
            body: JSON.stringify({ otp })
        });
        const data = await res.json();
        if (data.success) {
            setPajMessage('PAJ session verified successfully!', 'success');
            document.getElementById('paj-otp-input').value = '';
            await fetchPajSession();
        } else {
            setPajMessage(data.error || 'Verification failed', 'error');
        }
    } catch (e) {
        setPajMessage('Error: ' + e.message, 'error');
    } finally {
        btn.innerText = originalText;
        btn.disabled = false;
    }
}

function setSettingsMessage(text, type) {
    const el = document.getElementById('settings-message');
    if (!el) return;
    el.textContent = text;
    el.classList.remove('hidden');
    if (type === 'error') {
        el.style.background = '#fef2f2';
        el.style.color = '#dc2626';
        el.style.border = '1px solid #fecaca';
    } else if (type === 'success') {
        el.style.background = '#f0fdf4';
        el.style.color = '#166534';
        el.style.border = '1px solid #bbf7d0';
    } else {
        el.style.background = '#f8f9fc';
        el.style.color = 'var(--text-main)';
        el.style.border = '1px solid var(--border)';
    }
    setTimeout(() => { el.classList.add('hidden'); }, 5000);
}

async function saveSettings() {
    const feeInput = document.getElementById('fee-input');
    const fee = parseFloat(feeInput.value);
    if (Number.isNaN(fee) || fee < 0 || fee > 10) {
        setSettingsMessage('Switch Fee must be between 0 and 10%', 'error');
        return;
    }
    const pajFeeInput = document.getElementById('paj-fee-input');
    const pajFee = pajFeeInput ? parseFloat(pajFeeInput.value) : 0.5;
    if (Number.isNaN(pajFee) || pajFee < 0 || pajFee > 10) {
        setSettingsMessage('PAJ Fee must be between 0 and 10%', 'error');
        return;
    }
    const pajMarginInput = document.getElementById('paj-margin-input');
    const pajMargin = pajMarginInput ? (parseFloat(pajMarginInput.value) || 0.0) : 0.0;

    const buyMax = parseFloat(document.getElementById('buy-max-input').value);
    const sellMin = parseFloat(document.getElementById('sell-min-input').value);
    const sellMax = parseFloat(document.getElementById('sell-max-input').value);
    if (Number.isNaN(buyMax) || buyMax < 1000 || buyMax > 10000000) {
        setSettingsMessage('Buy maximum must be between 1,000 and 10,000,000', 'error');
        return;
    }
    if (Number.isNaN(sellMin) || sellMin < 1 || sellMin > 100000) {
        setSettingsMessage('Sell minimum must be between 1 and 100,000', 'error');
        return;
    }
    if (Number.isNaN(sellMax) || sellMax < 10 || sellMax > 1000000) {
        setSettingsMessage('Sell maximum must be between 10 and 1,000,000', 'error');
        return;
    }
    if (sellMax <= sellMin) {
        setSettingsMessage('Sell maximum must be greater than sell minimum', 'error');
        return;
    }
    const btn = document.querySelector('#section-settings .btn-primary');
    const originalText = btn.innerText;
    btn.innerText = 'Saving...';
    btn.disabled = true;
    try {
        const res = await fetch(`${API_BASE}/api/admin/settings`, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Authorization': adminKey },
            body: JSON.stringify({
                platform_fee: fee,
                paj_fee: pajFee,
                paj_rate_margin: pajMargin,
                buy_max_limit: buyMax,
                sell_min_limit: sellMin,
                sell_max_limit: sellMax
            })
        });
        const data = await res.json();
        if (data.success) {
            setSettingsMessage(`Saved successfully. Switch Fee: ${fee}%, PAJ Fee: ${pajFee}%, PAJ Margin: ₦${pajMargin}`, 'success');
        } else {
            setSettingsMessage(data.error || 'Failed to save settings', 'error');
        }
    } catch (e) {
        setSettingsMessage('Error saving settings: ' + e.message, 'error');
    } finally {
        btn.innerText = originalText;
        btn.disabled = false;
    }
}

async function savePajEmail() {
    const emailInput = document.getElementById('paj-email-input');
    const email = emailInput.value.trim();
    if (!email || !email.includes('@')) { setPajMessage('Please enter a valid email', 'error'); return; }
    const btn = document.getElementById('paj-save-email-btn');
    const originalText = btn.innerText;
    btn.innerText = 'Saving...';
    btn.disabled = true;
    try {
        const res = await fetch(`${API_BASE}/api/admin/settings`, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Authorization': adminKey },
            body: JSON.stringify({ paj_email: email })
        });
        const data = await res.json();
        if (data.success) {
            setPajMessage('PAJ email updated to ' + email, 'success');
            await fetchPajSession();
        } else {
            setPajMessage(data.error || 'Failed to save email', 'error');
        }
    } catch (e) {
        setPajMessage('Error saving email: ' + e.message, 'error');
    } finally {
        btn.innerText = originalText;
        btn.disabled = false;
    }
}

async function syncAllLiveStatuses() {
    const btn = document.getElementById('sync-all-btn');
    const statusEl = document.getElementById('sync-all-status');
    if (btn) { btn.disabled = true; btn.innerText = 'Syncing Live...'; }
    if (statusEl) statusEl.style.display = 'none';
    try {
        const res = await fetch(`${API_BASE}/api/admin/sync-all-statuses`, {
            method: 'POST',
            headers: { 'Authorization': adminKey }
        });
        const data = await res.json();
        if (data.success) {
            if (statusEl) {
                statusEl.style.display = 'block';
                statusEl.style.color = 'var(--success)';
                statusEl.innerText = `Synced ${data.synced_count} pending transaction(s) directly from Switch/PAJ APIs.`;
            }
            if (btn) btn.innerText = 'Synced ✓';
            await fetchDashboardData();
        } else {
            if (statusEl) {
                statusEl.style.display = 'block';
                statusEl.style.color = 'var(--failed)';
                statusEl.innerText = data.error || 'Sync failed';
            }
            if (btn) { btn.disabled = false; btn.innerText = 'Sync All Pending'; }
        }
    } catch (e) {
        if (statusEl) {
            statusEl.style.display = 'block';
            statusEl.style.color = 'var(--failed)';
            statusEl.innerText = e.message || 'Network error';
        }
        if (btn) { btn.disabled = false; btn.innerText = 'Sync All Pending'; }
    }
}

async function fixPajStatuses() {
    const btn = document.getElementById('fix-paj-status-btn');
    const statusEl = document.getElementById('fix-paj-status-result');
    btn.disabled = true;
    btn.innerText = 'Fixing...';
    statusEl.style.display = 'none';
    try {
        const res = await fetch(`${API_BASE}/api/admin/fix-paj-statuses`, {
            method: 'POST',
            headers: { 'Authorization': adminKey }
        });
        const data = await res.json();
        if (data.success) {
            statusEl.style.display = 'block';
            statusEl.style.color = 'var(--success)';
            statusEl.innerText = `Fixed ${data.fixed} PAJ transactions. Refresh to see changes.`;
            btn.innerText = 'Fixed ✓';
        } else {
            statusEl.style.display = 'block';
            statusEl.style.color = 'var(--failed)';
            statusEl.innerText = data.error || 'Fix failed';
            btn.disabled = false;
            btn.innerText = 'Fix PAJ Statuses';
        }
    } catch (e) {
        statusEl.style.display = 'block';
        statusEl.style.color = 'var(--failed)';
        statusEl.innerText = e.message || 'Network error';
        btn.disabled = false;
        btn.innerText = 'Fix PAJ Statuses';
    }
}

async function fixPajChannels() {
    const btn = document.getElementById('fix-paj-btn');
    const statusEl = document.getElementById('fix-paj-status');
    btn.disabled = true;
    btn.innerText = 'Fixing...';
    statusEl.style.display = 'none';
    try {
        const res = await fetch(`${API_BASE}/api/admin/fix-paj-channels`, {
            method: 'POST',
            headers: { 'Authorization': adminKey }
        });
        const data = await res.json();
        if (data.success) {
            statusEl.style.display = 'block';
            statusEl.style.color = 'var(--success)';
            statusEl.innerText = `Fixed ${data.fixed} PAJ transactions. Refresh to see changes.`;
            btn.innerText = 'Fixed ✓';
        } else {
            statusEl.style.display = 'block';
            statusEl.style.color = 'var(--failed)';
            statusEl.innerText = data.error || 'Fix failed';
            btn.disabled = false;
            btn.innerText = 'Fix PAJ Channels';
        }
    } catch (e) {
        statusEl.style.display = 'block';
        statusEl.style.color = 'var(--failed)';
        statusEl.innerText = e.message || 'Network error';
        btn.disabled = false;
        btn.innerText = 'Fix PAJ Channels';
    }
}

async function cleanSpamAccounts() {
    const btn = document.getElementById('clean-spam-btn');
    const statusEl = document.getElementById('clean-spam-status');
    const domain = (prompt('Spam email domain to remove (for example fldubai.com):') || '').trim().replace(/^@/, '');
    if (!domain) return;
    if (!confirm(`Permanently delete every merchant, store customer and referrer with an @${domain} email, plus their unpaid orders?\n\nCompleted orders are kept. This can't be undone.`)) return;
    
    btn.disabled = true;
    btn.innerText = 'Purging...';
    if (statusEl) statusEl.style.display = 'none';
    try {
        const res = await fetch(`${API_BASE}/api/admin/clean-spam`, {
            method: 'POST',
            headers: { 'Authorization': adminKey, 'Content-Type': 'application/json' },
            body: JSON.stringify({ domain: domain })
        });
        const data = await res.json();
        if (data.success) {
            const p = data.data?.purged || {};
            const total = (p.store_customers || 0) + (p.merchant_accounts || 0) + (p.merchants || 0) + (p.referrers || 0) + (p.transactions || 0);
            showToast(`Removed ${total} records under @${domain}`, 'success');
            if (statusEl) {
                statusEl.style.display = 'block';
                statusEl.style.color = 'var(--success)';
                statusEl.innerText = `Cleaned: ${p.store_customers || 0} customers, ${p.merchant_accounts || 0} merchants, ${p.referrers || 0} referrers, ${p.transactions || 0} fake orders.`;
            }
            await fetchData();
        } else {
            showToast(data.error || data.message || 'Spam cleanup failed', 'error');
        }
    } catch (e) {
        showToast('Spam cleanup failed: ' + e.message, 'error');
    } finally {
        btn.disabled = false;
        btn.innerText = 'Remove…';
    }
}

function getWalletExplorerUrl(address, network) {
    const map = {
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
    return map[network?.toLowerCase()] || '#';
}

// Switch assets are "chain:symbol"; PAJ assets are bare symbols and always on Solana.
function txChain(tx) {
    const asset = String(tx.asset || '');
    return asset.includes(':') ? asset.split(':')[0].toLowerCase() : 'solana';
}

function assetSymbol(asset) {
    const a = String(asset || '');
    return (a.includes(':') ? a.split(':')[1] : a).toUpperCase();
}

// "bsc" -> "BNB Smart Chain", "solana" -> "Solana".
function prettyChain(chain) {
    const c = String(chain || '').toLowerCase();
    return { bsc: 'BNB Smart Chain', hyperevm: 'HyperEVM', tron: 'TRON', ethereum: 'Ethereum', bitcoin: 'Bitcoin' }[c]
        || c.charAt(0).toUpperCase() + c.slice(1);
}

function getTxExplorerUrl(hash, network) {
    const map = {
        'solana': `https://solscan.io/tx/${hash}`,
        'ethereum': `https://etherscan.io/tx/${hash}`,
        'bsc': `https://bscscan.com/tx/${hash}`,
        'polygon': `https://polygonscan.com/tx/${hash}`,
        'arbitrum': `https://arbiscan.io/tx/${hash}`,
        'base': `https://basescan.org/tx/${hash}`,
        'tron': `https://tronscan.org/#/transaction/${hash}`,
        'optimism': `https://optimistic.etherscan.io/tx/${hash}`,
        'avalanche': `https://snowtrace.io/tx/${hash}`,
    };
    return map[String(network || '').toLowerCase()] || '#';
}

function isPajTx(tx) {
    if (!tx) return false;
    if (tx.channel === 'PAJ') return true;
    if (tx.reference?.startsWith('paj_')) return true;
    if (tx.deposit_bank_name?.toLowerCase().includes('paj')) return true;
    try {
        const meta = typeof tx.meta === 'string' ? JSON.parse(tx.meta || '{}') : (tx.meta || {});
        if (meta.mint || meta.provider === 'PAJ' || meta.id?.startsWith('paj')) return true;
    } catch (e) {}
    return false;
}

function isHostfiTx(tx) {
    if (!tx) return false;
    if (String(tx.channel || '').toUpperCase() === 'HOSTFI') return true;
    if (String(tx.reference || '').startsWith('hfb_')) return true;
    try {
        const meta = typeof tx.meta === 'string' ? JSON.parse(tx.meta || '{}') : (tx.meta || {});
        if (meta.hostfi) return true;
    } catch (e) {}
    return false;
}

function getTxCoinSymbol(tx) {
    if (!tx) return '';
    if (tx.destination_currency && tx.destination_currency !== 'NGN') return tx.destination_currency.toUpperCase();
    if (tx.source_currency && tx.source_currency !== 'NGN') return tx.source_currency.toUpperCase();
    if (tx.asset) {
        const parts = String(tx.asset).split(':');
        const c = parts[1] || parts[0];
        if (c && c.toUpperCase() !== 'NGN') return c.toUpperCase();
    }
    return '';
}

function getHostfiNgnPerUsd(tx) {
    try {
        const m = typeof tx.meta === 'string' ? JSON.parse(tx.meta || '{}') : (tx.meta || {});
        if (m?.hostfi?.quote?.ngn_per_usd > 0) return Number(m.hostfi.quote.ngn_per_usd);
    } catch (e) {}
    return 0;
}

const ADMIN_CURRENCY_SYMBOLS = {
    'NGN': '₦',
    'GHS': 'GH₵',
    'KES': 'KSh ',
    'ZAR': 'R ',
    'XOF': 'CFA ',
    'XAF': 'CFA ',
    'EGP': 'E£ ',
    'MAD': 'MAD ',
    'UGX': 'USh ',
    'TZS': 'TSh ',
    'RWF': 'RF ',
    'CDF': 'FC ',
    'ETB': 'Br ',
    'GMD': 'D ',
    'GNF': 'FG ',
    'LRD': 'L$',
    'MWK': 'MK ',
    'SLE': 'Le ',
    'ZMW': 'ZK ',
    'USD': '$',
    'EUR': '€',
    'GBP': '£'
};

function getCurrencySym(curr) {
    const c = String(curr || 'NGN').toUpperCase().trim();
    return ADMIN_CURRENCY_SYMBOLS[c] || (c ? `${c} ` : '₦');
}

const ADMIN_FIAT_CODES = ['NGN', 'GHS', 'KES', 'ZAR', 'XOF', 'XAF', 'EGP', 'MAD', 'UGX', 'TZS', 'RWF', 'CDF', 'ETB', 'GMD', 'GNF', 'LRD', 'MWK', 'SLE', 'ZMW', 'USD', 'EUR', 'GBP'];

// The fiat side of an order (what a buyer pays in / a seller is paid in). Some older buys had
// `currency` overwritten with the coin (USDT), so never trust a non-fiat value there.
function txFiatCurrency(tx) {
    const pick = (v) => {
        const c = String(v || '').toUpperCase().trim();
        return ADMIN_FIAT_CODES.includes(c) ? c : '';
    };
    if (!tx) return 'NGN';
    return pick(tx.currency) || pick(tx.type === 'ONRAMP' ? tx.source_currency : tx.destination_currency) || 'NGN';
}

function formatAdminFiat(val, curr = 'NGN') {
    const sym = getCurrencySym(curr);
    return `${sym}${safeNum(val).toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: 2})}`;
}

function getTxCurrencySymbol(tx) {
    if (!tx) return '$';
    if (tx.type === 'ONRAMP') return getCurrencySym(txFiatCurrency(tx));
    if (isPajTx(tx)) return '\u20A6'; // PAJ OFFRAMP amounts are in NGN
    return '$'; // Switch OFFRAMP amounts are in crypto (USD)
}

function getTxVolumes(tx) {
    if (!tx) return { usd: 0, ngn: 0 };
    const rawRate = safeNum(tx.rate, 0);
    const isPaj = isPajTx(tx);
    const isHostfi = isHostfiTx(tx);
    const amt = safeNum(tx.amount || tx.fiat_amount);
    const dest = safeNum(tx.destination_amount);
    const coin = getTxCoinSymbol(tx);
    const isDollarAsset = ['USDT', 'USDC', 'USD'].includes(coin);
    const hostfiNgnPerUsd = isHostfi ? getHostfiNgnPerUsd(tx) : 0;
    const usdNgnRate = hostfiNgnPerUsd > 0 ? hostfiNgnPerUsd : (rawRate > 500 && rawRate < 5000 ? rawRate : 1500);

    let usd = 0;
    let ngn = 0;

    if (tx.type === 'ONRAMP') {
        // User pays NGN (amt), receives crypto (dest)
        ngn = amt;
        if (isDollarAsset && dest > 0) {
            usd = dest;
        } else {
            usd = ngn / usdNgnRate;
        }
    } else {
        // OFFRAMP: User sends crypto, receives NGN
        if (isPaj) {
            ngn = amt > 0 ? amt : dest;
            usd = ngn / usdNgnRate;
        } else if (isHostfi) {
            // In HostFi OFFRAMP: dest is NGN payout; amt is crypto amount
            if (dest > 0) {
                ngn = dest;
                usd = dest / usdNgnRate;
            } else if (amt > 0) {
                if (isDollarAsset) {
                    usd = amt;
                    ngn = amt * usdNgnRate;
                } else if (rawRate > 0) {
                    ngn = amt * rawRate;
                    usd = ngn / usdNgnRate;
                }
            }
        } else {
            // Switch OFFRAMP: amt is crypto/USD, dest is NGN
            if (dest > 0) {
                ngn = dest;
                usd = (isDollarAsset && amt > 0) ? amt : (dest / usdNgnRate);
            } else if (isDollarAsset && amt > 0) {
                usd = amt;
                ngn = amt * usdNgnRate;
            } else {
                usd = amt;
                ngn = usd * usdNgnRate;
            }
        }
    }
    return { usd, ngn };
}

function formatTxTableAmount(tx) {
    // A permanent-address payment confirmed by hand has no amount until the provider reports it.
    if (isPermanentPayment(tx) && tx.amount === null && tx.destination_amount === null) {
        return '<span style="color: var(--text-secondary); font-size: 13px;">Amount pending</span>';
    }
    const vols = getTxVolumes(tx);
    const isPaj = isPajTx(tx);
    const coin = getTxCoinSymbol(tx);
    const isDollarAsset = ['USDT', 'USDC', 'USD'].includes(coin);
    const curr = txFiatCurrency(tx);

    // 1. ONRAMP (User pays fiat)
    if (tx.type === 'ONRAMP') {
        const fiatVal = safeNum(tx.amount || tx.source_amount);
        const primary = formatAdminFiat(fiatVal, curr);
        const dest = safeNum(tx.destination_amount);
        let approx = '';
        if (dest > 0 && coin && !isDollarAsset) {
            const digits = dest < 0.01 ? 6 : (dest < 1 ? 4 : 2);
            approx = `~${dest.toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: digits})} ${coin} ($${vols.usd.toFixed(2)})`;
        } else if (dest > 0 && coin) {
            approx = `~${dest.toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: 2})} ${coin}`;
        } else {
            approx = `~$${vols.usd.toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: 2})} USD`;
        }
        return `<div><b>${primary}</b><div style="font-size: 11px; color: var(--text-secondary); font-weight: 500; margin-top: 1px;">${approx}</div></div>`;
    }

    // 2. PAJ OFFRAMP (amounts stored in NGN)
    if (isPaj) {
        const ngnVal = safeNum(tx.amount || tx.destination_amount);
        const primary = formatAdminFiat(ngnVal, 'NGN');
        const approx = `~$${vols.usd.toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: 2})} USD`;
        return `<div><b>${primary}</b><div style="font-size: 11px; color: var(--text-secondary); font-weight: 500; margin-top: 1px;">${approx}</div></div>`;
    }

    // 3. HostFi & Switch OFFRAMP (User sells crypto, gets fiat)
    const cryptoAmt = safeNum(tx.amount || tx.source_amount);
    const fiatAmt = safeNum(tx.destination_amount);

    let primary = '';
    if (cryptoAmt > 0) {
        if (isDollarAsset || !coin) {
            primary = `$${cryptoAmt.toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: 4})}`;
        } else {
            const digits = cryptoAmt < 0.01 ? 6 : (cryptoAmt < 1 ? 4 : 2);
            primary = `${cryptoAmt.toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: digits})} ${coin}`;
        }
    } else if (vols.usd > 0) {
        primary = `~$${vols.usd.toFixed(2)} USD`;
    } else if (fiatAmt > 0) {
        primary = formatAdminFiat(fiatAmt, curr);
    } else {
        primary = '$0.00';
    }

    const approxFiat = fiatAmt > 0 ? fiatAmt : (curr === 'NGN' ? vols.ngn : (vols.usd * (safeNum(tx.rate) || 1)));
    const approx = `~${formatAdminFiat(approxFiat, curr)} ${curr}`;
    return `<div><b>${primary}</b><div style="font-size: 11px; color: var(--text-secondary); font-weight: 500; margin-top: 1px;">${approx}</div></div>`;
}

function getDisplayUser(tx) {
    let email = tx.email;
    let wallet = tx.wallet_address || tx.deposit_address || '';
    if (!wallet && tx.beneficiary) {
        try {
            const ben = typeof tx.beneficiary === 'string' ? JSON.parse(tx.beneficiary) : tx.beneficiary;
            if (ben && ben.wallet_address) {
                wallet = ben.wallet_address;
            }
        } catch (e) {}
    }

    // Cross-reference: if email is missing, find matching email from other transactions with same wallet
    if (!email && wallet && typeof currentTxs !== 'undefined' && Array.isArray(currentTxs)) {
        const match = currentTxs.find(t => t.email && (
            (t.wallet_address && t.wallet_address.toLowerCase() === wallet.toLowerCase()) ||
            (t.deposit_address && t.deposit_address.toLowerCase() === wallet.toLowerCase())
        ));
        if (match) {
            email = match.email;
        }
    }

    if (email) {
        const avatarVal = email.slice(0, 2).toUpperCase();
        return {
            avatar: avatarVal,
            display: email,
            wallet: wallet
        };
    }
    if (wallet) {
        return {
            avatar: wallet.slice(0, 2).toUpperCase(),
            display: wallet.length > 14 ? (wallet.slice(0, 6) + '...' + wallet.slice(-4)) : wallet,
            wallet: wallet
        };
    }
    return {
        avatar: 'GU',
        display: 'Guest User',
        wallet: ''
    };
}

// Which provider moved the money.
function txProviderLabel(tx) {
    if (isPajTx(tx)) return 'PAJ';
    if (String(tx.channel || '').toUpperCase() === 'HOSTFI') return 'HostFi';
    return 'Switch';
}

// Orders placed on a merchant store carry the store's name everywhere they're listed.
function storeBadge(tx) {
    if (!tx.store) return '';
    return `<div title="Placed on ${escapeAttr(tx.store.name)}'s store (/m/${escapeAttr(tx.store.slug)}), ${tx.store.markup_percent}% markup" style="margin-top: 4px;"><span style="display: inline-flex; align-items: center; gap: 4px; background: rgba(168, 207, 69, 0.18); color: #4d6a12; padding: 2px 7px; border-radius: 6px; font-size: 10.5px; font-weight: 700; white-space: nowrap;">🏪 ${escapeHtml(tx.store.name)}</span></div>`;
}

// Payments to a permanent (dedicated) address or a payment link: kept apart from ordinary orders, listed here too.
function isPermanentPayment(tx) {
    return tx.source === 'dedicated' || tx.source === 'payment_link';
}

function permanentLabel(tx) {
    if (tx.source === 'dedicated') return 'Permanent address' + (tx.source_label ? ` · ${tx.source_label}` : '');
    if (tx.source === 'payment_link') return 'Payment link' + (tx.source_label ? ` · ${tx.source_label}` : '');
    return '';
}

function sourceBadge(tx) {
    if (!isPermanentPayment(tx)) return '';
    const icon = tx.source === 'dedicated' ? '📌' : '🔗';
    const kind = tx.source === 'dedicated' ? 'Permanent address' : 'Payment link';
    // The kind always shows in full; a long address or link name gets its own line and is shortened with "…".
    const name = tx.source_label ? `<div style="margin-top: 2px; max-width: 180px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; font-size: 11px; font-weight: 600; color: var(--text-secondary);">${escapeHtml(tx.source_label)}</div>` : '';
    return `<div title="${escapeAttr(permanentLabel(tx))}" style="margin-top: 4px;"><span style="display: inline-flex; align-items: center; gap: 4px; background: rgba(13, 13, 89, 0.07); color: var(--text-main); padding: 2px 7px; border-radius: 6px; font-size: 10.5px; font-weight: 700; white-space: nowrap;">${icon} ${kind}</span>${name}</div>`;
}

// Fills the "Placed on" filter with every store that has orders in the list.
function fillOriginFilter(txs) {
    const sel = document.getElementById('filter-origin');
    if (!sel) return;
    const current = sel.value;
    const stores = new Map();
    txs.forEach(tx => { if (tx.store) stores.set(String(tx.store.id), tx.store.name); });
    sel.innerHTML = '<option value="">Everywhere</option><option value="main">Velcro (main site)</option><option value="stores">All merchant stores</option>'
        + [...stores.entries()].sort((a, b) => a[1].localeCompare(b[1])).map(([id, name]) => `<option value="${escapeAttr(id)}">🏪 ${escapeHtml(name)}</option>`).join('');
    sel.value = [...sel.options].some(o => o.value === current) ? current : '';
}

// The Orders table draws this many rows at a time; "Show more" adds another page.
const TX_PAGE_SIZE = 50;
let txShown = TX_PAGE_SIZE;
let txListed = [];

// Long references keep their start and end, so two payments under one Switch reference still look different.
function shortRef(ref) {
    ref = String(ref || '');
    return ref.length > 14 ? ref.slice(0, 8) + '…' + ref.slice(-5) : ref;
}

function providerBadge(tx) {
    const label = txProviderLabel(tx);
    return `<span class="provider-badge provider-${label.toLowerCase()}">${label}</span>`;
}

function sideBadge(tx) {
    const buy = String(tx.type).toUpperCase() === 'ONRAMP';
    return `<span class="side-badge ${buy ? 'side-buy' : 'side-sell'}">${buy ? 'Buy' : 'Sell'}</span>`;
}

function customerCell(tx) {
    const user = getDisplayUser(tx);
    const userVal = tx.email || tx.wallet_address || tx.deposit_address || '';
    return `<td data-label="Customer"${userVal ? ` onclick="event.stopPropagation(); viewWalletDetails('${userVal}')" title="Open this customer"` : ''}><div class="user-cell"><div class="avatar">${user.avatar}</div><b class="customer-link">${user.display}</b></div></td>`;
}

function renderTransactions(txs, keepPage = false) {
    const summaryBody = document.getElementById('tx-summary-body');
    const allBody = document.getElementById('all-tx-body');
    if (!keepPage) txShown = TX_PAGE_SIZE;
    txListed = txs;

    if (summaryBody) {
        // The dashboard always shows the newest orders, whatever the Orders page is filtered to.
        const latest = (currentTxs || []).slice(0, 8);
        summaryBody.innerHTML = latest.length ? latest.map(tx => `
        <tr onclick="viewTransaction('${tx.reference}')" title="Open order">
            ${customerCell(tx)}
            <td data-label="Side">${sideBadge(tx)}${storeBadge(tx)}${sourceBadge(tx)}</td>
            <td data-label="Provider">${providerBadge(tx)}</td>
            <td data-label="Amount">${formatTxTableAmount(tx)}</td>
            <td data-label="Status"><span class="status-pill ${tx.status.toLowerCase()}">${statusLabel(tx.status)}</span></td>
            <td data-label="Placed" class="nowrap-cell">${fmtAgo(tx.created_at)}</td>
        </tr>`).join('') : '<tr><td colspan="6" class="empty-cell">No orders yet</td></tr>';
    }

    if (!allBody) return;
    if (!txs.length) {
        allBody.innerHTML = '<tr><td colspan="8" class="empty-cell">No orders match these filters</td></tr>';
    } else {
        allBody.innerHTML = txs.slice(0, txShown).map(tx => `
        <tr onclick="viewTransaction('${tx.reference}')" title="Open order">
            ${customerCell(tx)}
            <td data-label="Reference" class="hide-mobile"><code class="ref-code" title="${tx.reference}">${shortRef(tx.reference)}</code></td>
            <td data-label="Side" class="hide-mobile">${sideBadge(tx)}${storeBadge(tx)}${sourceBadge(tx)}</td>
            <td data-label="Provider">${providerBadge(tx)}</td>
            <td data-label="Amount">${formatTxTableAmount(tx)}</td>
            <td data-label="Status"><span class="status-pill ${tx.status.toLowerCase()}">${statusLabel(tx.status)}</span></td>
            <td data-label="Placed" class="hide-mobile nowrap-cell">${fmtDateTime(tx.created_at)}</td>
            <td data-label="Action"><button class="btn-view">Open</button></td>
        </tr>`).join('');
    }
    const more = document.getElementById('tx-more');
    if (more) {
        const left = txs.length - Math.min(txShown, txs.length);
        more.hidden = left <= 0;
        more.innerText = `Show ${Math.min(left, TX_PAGE_SIZE)} more (${left.toLocaleString('en-US')} left)`;
    }
    updateTxCount(txs.length);
}

function showMoreTransactions() {
    txShown += TX_PAGE_SIZE;
    renderTransactions(txListed, true);
}

// "Showing 50 of 90 orders", plus a note when the newest-1,000 cap hides older ones.
function updateTxCount(matching) {
    const el = document.getElementById('filter-count');
    if (!el) return;
    const total = currentTxs.length;
    const all = currentStats ? safeNum(currentStats.allTransactions) : total;
    const shown = Math.min(txShown, matching);
    let text = matching === total
        ? `Showing ${shown.toLocaleString('en-US')} of ${total.toLocaleString('en-US')} orders`
        : `Showing ${shown.toLocaleString('en-US')} of ${matching.toLocaleString('en-US')} matching orders`;
    if (all > total) text += ` · only the newest ${total.toLocaleString('en-US')} of ${all.toLocaleString('en-US')} are loaded; export the CSV for older ones`;
    el.innerText = text;
}

function filterUsers() {
    const query = (document.getElementById('user-search-input')?.value || '').trim().toLowerCase();
    if (!query) {
        renderUsers(currentUsers);
        return;
    }
    const filtered = currentUsers.filter(u => 
        (u.id && u.id.toLowerCase().includes(query)) ||
        (u.email && u.email.toLowerCase().includes(query)) ||
        (u.wallet_address && u.wallet_address.toLowerCase().includes(query)) ||
        (Array.isArray(u.wallets) && u.wallets.some(w => w && w.toLowerCase().includes(query)))
    );
    renderUsers(filtered);
}

function renderUsers(users) {
    const countLabel = document.getElementById('user-count-label');
    if (countLabel) countLabel.innerText = `${users.length.toLocaleString('en-US')} ${users.length === 1 ? 'customer' : 'customers'}, by completed volume`;
    const body = document.getElementById('user-body');
    if (!body) return;

    if (!users || users.length === 0) {
        body.innerHTML = '<tr><td colspan="6" style="text-align:center;padding:24px;color:var(--text-secondary);font-size:13px;">No users found</td></tr>';
        return;
    }

    body.innerHTML = users.map(u => {
        const volUSD = safeNum(u.total_volume_usd !== undefined ? u.total_volume_usd : u.total_volume);
        const volNGN = safeNum(u.total_volume_ngn) || (volUSD * 1500);
        const email = u.email || (u.id && u.id.includes('@') ? u.id : '');
        const wallets = (Array.isArray(u.wallets) && u.wallets.length) ? u.wallets : (u.wallet_address ? [u.wallet_address] : []);
        const primaryWallet = wallets[0] || u.wallet_address || '';
        const targetKey = email || primaryWallet || u.id;

        const emailHtml = email 
            ? `<div style="display:flex;align-items:center;gap:6px;">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="color:var(--primary-link);flex-shrink:0;"><path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"></path><polyline points="22,6 12,13 2,6"></polyline></svg>
                <b style="font-size: 12px; color: var(--primary-link); word-break: break-all;">${email}</b>
               </div>`
            : `<span style="font-size: 11px; color: var(--text-secondary); font-style: italic;">No email</span>`;

        let walletHtml = '';
        if (!wallets.length) {
            walletHtml = `<span style="font-size: 11px; color: var(--text-secondary); font-style: italic;">—</span>`;
        } else if (wallets.length === 1) {
            const w = wallets[0];
            walletHtml = `<div style="font-family: monospace; font-size: 11px; color: var(--text-secondary); display:flex; align-items:center; gap:4px;" title="${w}">
                <span>${w.length > 16 ? w.slice(0, 8) + '...' + w.slice(-6) : w}</span>
                <button onclick="event.stopPropagation(); navigator.clipboard.writeText('${w}'); showToast('Wallet copied', 'success');" style="background:none;border:none;cursor:pointer;padding:2px;color:var(--text-secondary);font-size:11px;" title="Copy wallet">📋</button>
               </div>`;
        } else {
            const w = wallets[0];
            const tooltipList = wallets.map((addr, idx) => `${idx + 1}. ${addr}`).join('\n');
            walletHtml = `<div style="display:flex; flex-direction:column; gap:4px;">
                <div style="font-family: monospace; font-size: 11px; color: var(--text-secondary); display:flex; align-items:center; gap:4px;" title="${w}">
                    <span>${w.length > 14 ? w.slice(0, 6) + '...' + w.slice(-4) : w}</span>
                    <button onclick="event.stopPropagation(); navigator.clipboard.writeText('${w}'); showToast('Wallet copied', 'success');" style="background:none;border:none;cursor:pointer;padding:2px;color:var(--text-secondary);font-size:11px;" title="Copy latest address">📋</button>
                </div>
                <div>
                    <span onclick="event.stopPropagation(); viewWalletDetails('${targetKey}')" style="background: rgba(13, 13, 89, 0.08); color: var(--velcro-navy); padding: 2px 7px; border-radius: 10px; font-size: 10px; font-weight: 600; cursor: pointer; display: inline-flex; align-items: center; gap: 3px;" title="User has used ${wallets.length} addresses:\n${tooltipList}">
                        +${wallets.length - 1} more (${wallets.length} addrs)
                    </span>
                </div>
            </div>`;
        }

        return `
        <tr>
            <td data-label="User Email">${emailHtml}</td>
            <td data-label="Addresses Used">${walletHtml}</td>
            <td data-label="First seen">${fmtDate(u.created_at)}</td>
            <td data-label="Total Volume">
                <div><b>$${volUSD.toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: 2})}</b></div>
                <div style="font-size: 11px; color: var(--text-secondary); font-weight: 500;">~₦${volNGN.toLocaleString(undefined, {maximumFractionDigits: 0})}</div>
            </td>
            <td data-label="TXs">${u.tx_count}</td>
            <td data-label="Action"><button class="btn-view" onclick="viewWalletDetails('${targetKey}')">View</button></td>
        </tr>
        `;
    }).join('');
}

function safeNum(val, fallback = 0) {
    if (val === null || val === undefined || val === '') return fallback;
    const n = Number(val);
    return isNaN(n) ? fallback : n;
}

// The dashboard cards come from the server (every order); this only feeds the Analytics page.
function computeStats(txs) {
    renderAnalytics(txs || []);
}

const usd2 = v => '$' + safeNum(v).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
let analyticsRevenue = 0;
let analyticsDays = 30;

// The fee Velcro keeps on an order: store orders recorded theirs; the rest use today's provider fee.
function txFeePercent(tx) {
    if (tx.store && tx.velcro_fee_percent !== null && tx.velcro_fee_percent !== undefined) return safeNum(tx.velcro_fee_percent);
    const s = currentSettings || {};
    if (tx.source === 'dedicated') return safeNum(s.dedicated_fee, 0.9);
    const provider = txProviderLabel(tx);
    if (provider === 'PAJ') return safeNum(s.paj_fee, 0.5);
    if (provider === 'HostFi') return safeNum(s.hostfi_fee, 0.5);
    return safeNum(s.platform_fee, 0.5);
}

function renderAnalytics(txs) {
    if (!txs) txs = currentTxs || [];
    const period = document.getElementById('analytics-period')?.value || '30';
    const since = period === 'all' ? 0 : Date.now() - Number(period) * 86400000;
    const inPeriod = txs.filter(t => t.status === 'COMPLETED' && (!since || (parseAdminDate(t.created_at)?.getTime() || 0) >= since));

    const by = { Switch: { fee: 0, vol: 0, n: 0 }, PAJ: { fee: 0, vol: 0, n: 0 }, HostFi: { fee: 0, vol: 0, n: 0 } };
    inPeriod.forEach(t => {
        const usd = getTxVolumes(t).usd;
        const b = by[txProviderLabel(t)];
        b.vol += usd;
        b.fee += usd * txFeePercent(t) / 100;
        b.n++;
    });
    const total = by.Switch.fee + by.PAJ.fee + by.HostFi.fee;
    const totalVol = by.Switch.vol + by.PAJ.vol + by.HostFi.vol;
    const set = (id, text) => { const el = document.getElementById(id); if (el) el.innerText = text; };
    set('analytic-total-revenue', usd2(total));
    set('analytic-total-sub', inPeriod.length
        ? `${inPeriod.length.toLocaleString('en-US')} orders · ${usd0(totalVol)} volume · avg ${usd0(totalVol / inPeriod.length)}`
        : 'No completed orders in this period');
    for (const [name, b] of Object.entries(by)) {
        set(`analytic-${name.toLowerCase()}-revenue`, usd2(b.fee));
        set(`analytic-${name.toLowerCase()}-sub`, b.n ? `${b.n.toLocaleString('en-US')} orders · ${usd0(b.vol)} volume` : 'No orders');
    }

    analyticsRevenue = total;
    analyticsDays = period === 'all' ? null : Number(period);
    renderBreakdowns();
    calculateProfit();
}

const STATUS_COLORS = {
    COMPLETED: '#a8cf45', PENDING: '#f59e0b', AWAITING_DEPOSIT: '#fbbf24', DETECTED: '#0ea5e9', PROCESSING: '#0369a1',
    FAILED: '#ee5d50', CANCELLED: '#94a3b8', EXPIRED: '#cbd5e1', INITIATED: '#38bdf8',
    SCHEDULED: '#6366f1', BLOCKED: '#7c3aed', REVERSED: '#b91c1c',
};
// Finished orders: nothing more will happen unless someone acts.
const FINISHED_STATUSES = ['COMPLETED', 'FAILED', 'CANCELLED', 'EXPIRED', 'REVERSED'];
// Held for a compliance check, or the payout came back: the admin has to step in.
const HELD_STATUSES = ['BLOCKED', 'REVERSED'];
const PROVIDER_COLORS = { Switch: '#0d0d59', PAJ: '#a8cf45', HostFi: '#0ea5e9' };

// Counts over every order, from the server, so they match the dashboard.
function renderBreakdowns() {
    const st = currentStats || {};
    const bar = (label, count, total, color) => {
        const pct = total ? Math.round(count / total * 100) : 0;
        return `
            <div class="breakdown-row">
                <div class="label"><span class="dot" style="background:${color}"></span>${label}</div>
                <div class="value">${count.toLocaleString('en-US')} <span>(${pct}%)</span></div>
            </div>
            <div class="progress-bar-bg"><div class="progress-bar-fill" style="width:${pct}%;background:${color}"></div></div>`;
    };
    const statuses = Object.entries(st.byStatus || {});
    const statusTotal = statuses.reduce((s, [, n]) => s + n, 0);
    document.getElementById('status-breakdown').innerHTML = statuses.length
        ? statuses.map(([status, n]) => bar(statusLabel(status), n, statusTotal, STATUS_COLORS[status] || '#64748b')).join('')
        : '<p class="muted-note">No orders yet</p>';
    const providers = Object.entries(st.byChannel || {});
    const providerTotal = providers.reduce((s, [, n]) => s + n, 0);
    document.getElementById('channel-breakdown').innerHTML = providerTotal
        ? providers.map(([name, n]) => bar(name, n, providerTotal, PROVIDER_COLORS[name] || '#64748b')).join('')
        : '<p class="muted-note">No orders yet</p>';
}

function calculateProfit() {
    const monthly = ['cost-switch', 'cost-paj', 'cost-infra', 'cost-marketing', 'cost-other']
        .reduce((sum, id) => sum + (parseFloat(document.getElementById(id)?.value) || 0), 0);
    // Monthly costs scaled to the chosen period; "all loaded orders" compares against one month.
    const costs = analyticsDays ? monthly * analyticsDays / 30 : monthly;
    const net = analyticsRevenue - costs;
    const margin = analyticsRevenue > 0 ? (net / analyticsRevenue) * 100 : 0;
    const period = analyticsDays ? `last ${analyticsDays} days` : 'all loaded orders vs one month of costs';

    document.getElementById('profit-title').innerText = `Net profit (${period})`;
    const netEl = document.getElementById('profit-net');
    netEl.innerText = `${net >= 0 ? '' : '-'}${usd2(Math.abs(net))}`;
    netEl.style.color = net >= 0 ? '#A8CF45' : '#ee5d50';
    document.getElementById('profit-margin').innerText = `${margin >= 0 ? '+' : ''}${margin.toFixed(1)}% margin · ${usd2(costs)} costs`;
}

// Load saved costs
['cost-switch', 'cost-paj', 'cost-infra', 'cost-marketing', 'cost-other'].forEach(id => {
    const saved = localStorage.getItem('velcro_cost_' + id);
    if (saved !== null) {
        const el = document.getElementById(id);
        if (el) el.value = saved;
    }
    const el = document.getElementById(id);
    if (el) el.addEventListener('change', () => {
        localStorage.setItem('velcro_cost_' + id, el.value);
    });
});

let currentModalTx = null;

function viewTransaction(ref) {
    const tx = currentTxs.find(t => t.reference === ref);
    if (!tx) return;
    currentModalTx = tx;
    document.getElementById('modal-ref').innerText = tx.reference;
    
    updateReceiptDisplay(tx);

    document.getElementById('modal-status').innerText = statusLabel(tx.status);
    document.getElementById('modal-status').className = `status-pill ${tx.status.toLowerCase()}`;
    const modalVols = getTxVolumes(tx);
    const modalCoin = getTxCoinSymbol(tx);
    const modalIsDollar = ['USDT', 'USDC', 'USD'].includes(modalCoin);
    const curr = txFiatCurrency(tx);
    const sym = getCurrencySym(curr);
    let modalPrimary = '';
    let modalApprox = '';
    if (tx.type === 'ONRAMP') {
        const fiatAmt = safeNum(tx.amount || tx.source_amount);
        modalPrimary = formatAdminFiat(fiatAmt, curr);
        const dest = safeNum(tx.destination_amount);
        if (dest > 0 && modalCoin && !modalIsDollar) {
            const digits = dest < 0.01 ? 6 : (dest < 1 ? 4 : 2);
            modalApprox = `~${dest.toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: digits})} ${modalCoin} ($${modalVols.usd.toFixed(2)})`;
        } else if (dest > 0 && modalCoin) {
            modalApprox = `~${dest.toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: 2})} ${modalCoin}`;
        } else {
            modalApprox = `~$${modalVols.usd.toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: 2})} USD`;
        }
    } else if (isPajTx(tx)) {
        const ngn = safeNum(tx.amount || tx.destination_amount);
        modalPrimary = formatAdminFiat(ngn, 'NGN');
        modalApprox = `~$${modalVols.usd.toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: 2})} USD`;
    } else {
        const cryptoAmt = safeNum(tx.amount || tx.source_amount);
        const fiatDest = safeNum(tx.destination_amount);
        if (cryptoAmt > 0) {
            if (modalIsDollar || !modalCoin) {
                modalPrimary = `$${cryptoAmt.toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: 4})}`;
            } else {
                const digits = cryptoAmt < 0.01 ? 6 : (cryptoAmt < 1 ? 4 : 2);
                modalPrimary = `${cryptoAmt.toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: digits})} ${modalCoin}`;
            }
        } else if (modalVols.usd > 0) {
            modalPrimary = `~$${modalVols.usd.toFixed(2)} USD`;
        } else {
            modalPrimary = formatAdminFiat(fiatDest, curr);
        }
        const approxVal = fiatDest > 0 ? fiatDest : (curr === 'NGN' ? modalVols.ngn : (modalVols.usd * (safeNum(tx.rate) || 1)));
        modalApprox = `~${formatAdminFiat(approxVal, curr)} ${curr}`;
    }
    document.getElementById('modal-amount').innerHTML = `${modalPrimary} <span style="font-size: 13px; font-weight: normal; color: var(--text-secondary); margin-left: 6px;">(${modalApprox})</span>`;
    document.getElementById('modal-type').innerText = `${sideLabel(tx.type)} ${assetSymbol(tx.asset)}${tx.asset && tx.asset.includes(':') ? ' on ' + prettyChain(txChain(tx)) : ''}`;
    document.getElementById('modal-channel').innerText = txProviderLabel(tx);
    document.getElementById('modal-origin').innerHTML = tx.store
        ? `🏪 ${escapeHtml(tx.store.name)} <span style="font-weight: 500; color: var(--text-secondary); font-size: 12px;">/m/${escapeHtml(tx.store.slug)} · ${tx.store.markup_percent}% markup</span>`
        : isPermanentPayment(tx) ? `${tx.source === 'dedicated' ? '📌' : '🔗'} ${escapeHtml(permanentLabel(tx))}` : 'Velcro (main site)';
    const hashLink = document.getElementById('modal-hash-link');
    const walletExplorerLink = document.getElementById('modal-wallet-explorer-link');
    hashLink.classList.toggle('no-link', !tx.hash);
    if (tx.hash) {
        hashLink.innerText = tx.hash;
        hashLink.href = tx.explorer_url || getTxExplorerUrl(tx.hash, txChain(tx));
        walletExplorerLink.style.display = 'none';
    } else {
        hashLink.innerText = 'No transaction hash yet';
        hashLink.removeAttribute('href');
        walletExplorerLink.style.display = tx.wallet_address ? 'block' : 'none';
        if (tx.wallet_address) walletExplorerLink.href = getWalletExplorerUrl(tx.wallet_address, txChain(tx));
    }
    document.getElementById('modal-copy-hash-btn').style.visibility = tx.hash ? 'visible' : 'hidden';
    document.getElementById('modal-date').innerText = fmtDateTime(tx.created_at);

    // Amount Breakdown
    const sentEl = document.getElementById('modal-sent');
    const receivedEl = document.getElementById('modal-received');
    if (tx.type === 'ONRAMP') {
        sentEl.innerText = formatAdminFiat(tx.amount, curr);
        const dest = safeNum(tx.destination_amount);
        receivedEl.innerText = dest > 0 ? `${dest.toLocaleString(undefined, {minimumFractionDigits: 4, maximumFractionDigits: 6})} ${assetSymbol(tx.asset)}` : '-';
    } else {
        // OFFRAMP
        if (isPajTx(tx)) {
            sentEl.innerText = `${assetSymbol(tx.asset) || 'Crypto'} worth ${formatAdminFiat(tx.amount, 'NGN')}`;
            const dest = safeNum(tx.destination_amount || tx.amount);
            receivedEl.innerText = formatAdminFiat(dest, 'NGN');
        } else {
            sentEl.innerText = `$${safeNum(tx.amount).toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: 2})} ${assetSymbol(tx.asset)}`;
            const dest = safeNum(tx.destination_amount);
            receivedEl.innerText = dest > 0 ? formatAdminFiat(dest, curr) : '-';
        }
    }

    // Rate & Fees
    const rateEl = document.getElementById('modal-rate');
    const feesEl = document.getElementById('modal-fees');
    if (tx.rate) {
        rateEl.innerText = `1 ${assetSymbol(tx.asset) || 'USD'} = ${sym}${Number(tx.rate).toLocaleString('en-US')}`;
    } else {
        rateEl.innerText = '-';
    }
    const feeParts = [];
    if (tx.fee_total) feeParts.push(`Total: ${formatAdminFiat(tx.fee_total, curr)}`);
    if (tx.fee_platform) feeParts.push(`Platform: ${formatAdminFiat(tx.fee_platform, curr)}`);
    if (tx.fee_developer) {
        if (tx.channel === 'PAJ') {
            feeParts.push(`Dev: $${Number(tx.fee_developer).toFixed(2)}`);
        } else {
            feeParts.push(`Dev: ${formatAdminFiat(tx.fee_developer, curr)}`);
        }
    }
    feesEl.innerText = feeParts.length ? feeParts.join(' | ') : '-';

    // Type-specific details
    const onrampSection = document.getElementById('modal-onramp-details');
    const offrampSection = document.getElementById('modal-offramp-details');
    let benObj = {};
    try { if (tx.beneficiary) benObj = typeof tx.beneficiary === 'string' ? JSON.parse(tx.beneficiary) : tx.beneficiary; } catch (e) {}
    let metaObj = {};
    try { if (tx.meta) metaObj = typeof tx.meta === 'string' ? JSON.parse(tx.meta) : tx.meta; } catch (e) {}
    const resolvedWallet = tx.wallet_address
        || benObj.wallet_address
        || (metaObj.beneficiary && metaObj.beneficiary.wallet_address)
        || metaObj.recipient
        || (metaObj.destination && metaObj.destination.address)
        || '';

    if (tx.type === 'ONRAMP') {
        onrampSection.style.display = 'block';
        offrampSection.style.display = 'none';
        // Crypto received
        const destAmount = tx.destination_amount || 0;
        document.getElementById('modal-crypto-amount').innerText = destAmount > 0 ? Number(destAmount).toLocaleString(undefined, {minimumFractionDigits: 4, maximumFractionDigits: 4}) : '-';
        document.getElementById('modal-crypto-asset').innerText = assetSymbol(tx.asset) || '-';
        document.getElementById('modal-rate-display').innerText = tx.rate ? `1 ${assetSymbol(tx.asset)} = ${sym}${Number(tx.rate).toLocaleString('en-US')}` : '-';
        // Wallet
        document.getElementById('modal-wallet-address').innerText = resolvedWallet || 'Not provided';
        // Deposit bank
        document.getElementById('modal-deposit-bank').innerText = tx.deposit_bank_name || '-';
        document.getElementById('modal-deposit-number').innerText = tx.deposit_account_number || '-';
        document.getElementById('modal-deposit-name').innerText = tx.deposit_account_name || '-';
    } else {
        onrampSection.style.display = 'none';
        offrampSection.style.display = 'block';
        // Deposit address
        const depAddr = tx.deposit_address || '';
        document.getElementById('modal-deposit-address').innerText = depAddr || 'Not generated';
        // Deposit address explorer link
        const depExplorer = document.getElementById('modal-deposit-explorer');
        const depNetwork = tx.asset?.includes(':') ? tx.asset.split(':')[0] : (tx.meta ? (() => { try { const m = JSON.parse(tx.meta); return m.network || m.chain; } catch(e) { return null; } })() : null) || 'solana';
        if (depAddr && depExplorer) {
            depExplorer.href = getWalletExplorerUrl(depAddr, depNetwork);
            depExplorer.style.display = 'inline-flex';
        } else if (depExplorer) {
            depExplorer.style.display = 'none';
        }
        // Beneficiary
        let ben = {};
        try {
            if (typeof tx.beneficiary === 'object' && tx.beneficiary !== null) {
                ben = tx.beneficiary;
            } else if (typeof tx.beneficiary === 'string') {
                ben = JSON.parse(tx.beneficiary);
            }
        } catch (e) {}
        if (!ben || Object.keys(ben).length === 0) {
            try {
                const meta = typeof tx.meta === 'string' ? JSON.parse(tx.meta) : (tx.meta || {});
                if (meta.beneficiary && typeof meta.beneficiary === 'object') {
                    ben = meta.beneficiary;
                }
            } catch (e) {}
        }
        const BANK_NAMES = {
            '100004': 'OPay (PayCom)',
            '000014': 'Access Bank',
            '000013': 'GTBank',
            '000015': 'Zenith Bank',
            '000016': 'First Bank of Nigeria',
            '000004': 'United Bank For Africa (UBA)',
            '000007': 'Fidelity Bank',
            '000018': 'Union Bank',
            '000017': 'Wema Bank',
            '000001': 'Sterling Bank',
            '000010': 'Ecobank',
            '000008': 'Polaris Bank',
            '000003': 'FCMB',
            '000012': 'Stanbic IBTC',
            '000002': 'First City Monument Bank',
            '000011': 'Unity Bank',
            '090286': 'Safehaven Microfinance Bank',
            '100033': 'PalmPay',
            '100026': 'Kuda Bank',
            '100007': 'Carbon'
        };
        const bankName = ben.institution || ben.bankName || ben.bank_name || ben.bank || (ben.bank_code && BANK_NAMES[ben.bank_code] ? BANK_NAMES[ben.bank_code] : ben.bank_code) || '-';
        const accountNum = ben.accountNumber || ben.account_number || '-';
        const accountName = ben.holder_name || ben.accountName || ben.account_name || ben.name || '-';

        document.getElementById('modal-beneficiary-bank').innerText = bankName;
        document.getElementById('modal-beneficiary-number').innerText = accountNum;
        document.getElementById('modal-beneficiary-name').innerText = accountName;
    }

    // Admin confirm section
    const confirmSection = document.getElementById('modal-confirm-section');
    const hashInputWrap = document.getElementById('modal-hash-input-wrap');
    const hashInput = document.getElementById('modal-hash-input');
    const confirmStatus = document.getElementById('modal-confirm-status');

    confirmStatus.style.display = 'none';
    confirmStatus.textContent = '';
    hashInput.value = tx.hash || '';

    // Anything not completed can be fixed; asking the provider only makes sense before it has paid out.
    const st = (tx.status || '').toUpperCase();
    const permanent = isPermanentPayment(tx);
    confirmSection.style.display = st === 'COMPLETED' || permanent ? 'none' : 'block';
    const refreshBtn = document.getElementById('modal-refresh-btn');
    if (refreshBtn) refreshBtn.style.display = permanent ? 'none' : '';
    const receiptBtn = document.getElementById('modal-send-receipt-btn');
    if (receiptBtn) receiptBtn.style.display = permanent ? 'none' : '';
    const receiptBadge = document.getElementById('modal-receipt-badge');
    if (receiptBadge) receiptBadge.style.display = permanent ? 'none' : '';
    document.getElementById('modal-provider-check').style.display =
        ['AWAITING_DEPOSIT', 'PENDING', 'INITIATED', 'DETECTED', 'EXPIRED'].includes(st) ? 'block' : 'none';
    hashInputWrap.style.display = 'block';
    document.getElementById('modal-hash-hint').innerText = tx.type === 'OFFRAMP' ? "(the customer's deposit, needed to ask the provider)" : '(optional)';
    document.querySelector('#modal-confirm-section .manual-status').open = false;

    // "Block this customer": say exactly what it blocks, or that it's already blocked.
    const target = blockTargets(tx);
    const blockBtn = document.getElementById('modal-block-btn');
    const named = t => [t.email, t.wallet && `wallet ${shortAddr(t.wallet)}`, t.account && `account ${t.account}`].filter(Boolean).join(', ');
    const { blocked, open } = splitBlockTargets(target);
    const isBlocked = !!named(blocked);
    const fresh = !!named(open);
    document.getElementById('modal-block-title').innerText = isBlocked ? 'Blocked customer' : 'Suspicious?';
    document.getElementById('modal-block-what').innerText = isBlocked
        ? `Blocked: ${named(blocked)}.${fresh ? ` Not blocked: ${named(open)}.` : ''}`
        : (fresh ? `Blocks ${named(open)} from placing orders.` : 'This order has no email, wallet or bank account to block.');
    blockBtn.disabled = !fresh;
    blockBtn.style.display = isBlocked && !fresh ? 'none' : '';
    document.getElementById('modal-unblock-btn').style.display = isBlocked ? '' : 'none';

    // Say plainly when something about this order needs a person.
    const warnings = [];
    if (permanent) {
        warnings.push(tx.source === 'dedicated'
            ? "A payment to the customer's permanent address. It's kept with their address, so confirming a missed deposit is done from the dedicated addresses list in Settings, and the customer gets Velcro's paid email instead of an order receipt."
            : "A payment to the customer's payment link. It's kept with the link, so the customer gets the link's paid email instead of an order receipt.");
    }
    if (tx.receipt_sent_at && st !== 'COMPLETED') {
        warnings.push(`The customer was emailed a receipt saying this ${sideLabel(tx.type).toLowerCase()} went through, but it's ${statusLabel(st).toLowerCase()}. Check with ${txProviderLabel(tx)}, then tell the customer what happened.`);
    }
    if (st === 'BLOCKED') {
        warnings.push(`${txProviderLabel(tx)} is holding this order for a compliance or risk check. Contact them to clear it. The customer sees "On hold".`);
    }
    if (st === 'REVERSED') {
        warnings.push(`The payout was sent back (reversed). Check the customer's account details with them, then ask ${txProviderLabel(tx)} to pay out again or refund. The customer sees "Returned".`);
    }
    if (st === 'SCHEDULED') {
        warnings.push(`${txProviderLabel(tx)} has delayed the payout (not enough liquidity right now). It should pay on its own; follow up only if it takes hours.`);
    }
    if (tx.type === 'OFFRAMP' && tx.hash && ['FAILED', 'CANCELLED', 'EXPIRED', 'REVERSED'].includes(st)) {
        warnings.push(`A deposit hash is on file, so the customer may have sent crypto. ${txProviderLabel(tx)} still has it if it wasn't paid out: ask them to pay out or refund it (for example when the wrong coin was sent).`);
    }
    const warnEl = document.getElementById('modal-warnings');
    warnEl.innerHTML = warnings.map(w => `<p class="modal-warning"><i data-lucide="alert-triangle"></i><span>${escapeHtml(w)}</span></p>`).join('');
    warnEl.style.display = warnings.length ? 'block' : 'none';

    document.getElementById('tx-modal').style.display = 'flex';
    lucide.createIcons();

    // If the transaction is pending, automatically check live provider
    if (!permanent && !FINISHED_STATUSES.includes((tx.status || '').toUpperCase())) {
        refreshTransactionStatus();
    }
}

async function confirmTransactionFromModal() {
    if (!currentModalTx) return;
    const btn = document.getElementById('modal-confirm-btn');
    const statusEl = document.getElementById('modal-confirm-status');
    const hashInput = document.getElementById('modal-hash-input');

    let hash = '';
    if (currentModalTx.type === 'OFFRAMP') {
        hash = hashInput.value.trim();
        if (!hash) {
            statusEl.style.display = 'block';
            statusEl.style.color = 'var(--failed)';
            statusEl.textContent = "Paste the customer's deposit transaction hash first.";
            return;
        }
    } else {
        hash = (hashInput?.value || '').trim();
    }

    btn.innerText = 'Checking…';
    btn.disabled = true;

    try {
        const body = { reference: currentModalTx.reference };
        if (hash) body.hash = hash;

        const res = await fetch(`${API_BASE}/api/confirm`, {
            method: 'POST',
            headers: { 'Authorization': adminKey, 'Content-Type': 'application/json' },
            body: JSON.stringify(body)
        });
        const data = await res.json();

        if (res.ok && data.success) {
            const txStatus = (data.data?.status || data.status || '').toUpperCase();
            if (txStatus === 'COMPLETED') {
                statusEl.style.display = 'block';
                statusEl.style.color = 'var(--success)';
                statusEl.textContent = 'Transaction confirmed and completed!';
                btn.innerText = 'Completed ✓';
                showToast('Transaction confirmed and completed!', 'success');
                setTimeout(() => { closeTxModal(); fetchData(); }, 1500);
            } else if (txStatus === 'PROCESSING') {
                statusEl.style.display = 'block';
                statusEl.style.color = '#3b82f6';
                statusEl.textContent = 'Hash submitted. Provider is processing payout...';
                btn.innerText = 'Processing...';
                showToast('Provider is processing payout', 'info');
                setTimeout(() => { closeTxModal(); fetchData(); }, 1500);
            } else if (txStatus === 'AWAITING_DEPOSIT') {
                statusEl.style.display = 'block';
                statusEl.style.color = '#f59e0b';
                statusEl.textContent = '⚠️ Hash submitted to provider, but status is still Awaiting Deposit. Payout has not been completed by provider.';
                btn.innerText = 'Ask provider to check payment';
                btn.disabled = false;
                showToast('Provider status still Awaiting Deposit', 'warning');
                fetchData();
            } else {
                statusEl.style.display = 'block';
                statusEl.style.color = 'var(--text-secondary)';
                statusEl.textContent = `Provider status: ${txStatus || 'Submitted'}`;
                btn.innerText = 'Ask provider to check payment';
                btn.disabled = false;
                showToast(`Provider status: ${txStatus || 'Submitted'}`, 'info');
                fetchData();
            }
        } else {
            statusEl.style.display = 'block';
            statusEl.style.color = 'var(--failed)';
            statusEl.textContent = data.message || 'Confirmation failed.';
            btn.innerText = 'Ask provider to check payment';
            btn.disabled = false;
        }
    } catch (err) {
        statusEl.style.display = 'block';
        statusEl.style.color = 'var(--failed)';
        statusEl.textContent = err.message || 'Network error. Try again.';
        btn.innerText = 'Ask provider to check payment';
        btn.disabled = false;
    }
}

// Sets the order's status in Velcro's records (audit-logged); Completed also emails the receipt.
async function setStatusManually() {
    const tx = currentModalTx;
    if (!tx) return;
    const status = document.getElementById('modal-manual-status').value;
    const hash = document.getElementById('modal-hash-input').value.trim();
    const receipt = status === 'COMPLETED' ? '\n\nThe customer gets a receipt email.' : '';
    if (!confirm(`Mark this ${sideLabel(tx.type).toLowerCase()} as ${statusLabel(status)}?${receipt}\n\nOnly Velcro's record changes. No money moves.`)) return;
    const btn = document.getElementById('modal-manual-btn');
    btn.disabled = true;
    try {
        await adminPost('/api/admin/transactions/resolve', { reference: tx.reference, status, hash });
        showToast(`Order marked ${statusLabel(status).toLowerCase()}`, 'success');
        await fetchData();
        viewTransaction(tx.reference);
    } catch (e) {
        showToast(e.message, 'error');
    } finally {
        btn.disabled = false;
    }
}

function updateReceiptDisplay(tx) {
    const emailInput = document.getElementById('modal-email-input');
    const badge = document.getElementById('modal-receipt-badge');
    const btn = document.getElementById('modal-send-receipt-btn');
    const statusMsg = document.getElementById('modal-receipt-status');

    if (emailInput) {
        emailInput.value = tx.email || '';
    }
    if (statusMsg) {
        statusMsg.style.display = 'none';
        statusMsg.textContent = '';
    }
    if (badge) {
        if (tx.receipt_sent_at) {
            badge.textContent = `Receipt sent ${fmtDateTime(tx.receipt_sent_at)}`;
            badge.style.background = 'rgba(16, 185, 129, 0.15)';
            badge.style.color = 'var(--success)';
        } else {
            badge.textContent = 'Receipt: Not sent';
            badge.style.background = 'rgba(245, 158, 11, 0.15)';
            badge.style.color = '#f59e0b';
        }
    }
    if (btn) {
        // A receipt says the money or crypto was sent, so only completed orders can send one.
        const done = String(tx.status).toUpperCase() === 'COMPLETED';
        btn.disabled = !done;
        btn.title = done ? '' : 'Receipts can only be sent for completed orders';
        btn.innerHTML = `<i data-lucide="mail" style="width: 14px; height: 14px;"></i> ${tx.receipt_sent_at ? 'Resend receipt' : 'Send receipt'}`;
        if (window.lucide) lucide.createIcons();
    }
}

// ─── Blocked customers ───
// Four lists in settings; the server refuses orders, merchant sign-ups and codes that match them.
const BLOCKLIST_FIELDS = { blocked_emails: 'block-emails', blocked_email_domains: 'block-domains', blocked_wallets: 'block-wallets', blocked_accounts: 'block-accounts' };

function fillBlocklist(s) {
    for (const [key, id] of Object.entries(BLOCKLIST_FIELDS)) {
        const el = document.getElementById(id);
        if (el) el.value = (s[key] || []).join('\n');
    }
}

async function saveBlocklistValues(lists) {
    return applyBlocklistReply(await adminPost('/api/admin/settings', lists));
}

// Takes in the saved lists. Returns what else the server unblocked, if anything.
function applyBlocklistReply({ success, unblocked, ...settings }) {
    currentSettings = { ...currentSettings, ...settings };
    fillBlocklist(currentSettings);
    return unblocked || null;
}

// "2 wallets and 1 bank account"
function unblockedText(u) {
    const count = (n, word) => n ? `${n} ${word}${n === 1 ? '' : 's'}` : '';
    return [count((u?.wallets || []).length, 'wallet'), count((u?.accounts || []).length, 'bank account')].filter(Boolean).join(' and ');
}

// What is still in the customer's way after unblocking them.
function stillBlockedText(u) {
    const kept = (u?.kept || []).map(k => `${k.value} is still blocked: ${k.email}, who is blocked, used it too.`);
    if (u?.blocked_domain) kept.push(`Every email at @${u.blocked_domain} is still blocked.`);
    return kept.length ? `${kept.join('\n')}\n\nYou can remove it in Settings → Blocked customers.` : '';
}

async function saveBlocklist() {
    const lists = {};
    for (const [key, id] of Object.entries(BLOCKLIST_FIELDS)) {
        lists[key] = document.getElementById(id).value.split(/[\n,]+/).map(v => v.trim()).filter(Boolean);
    }
    const btn = document.getElementById('btn-save-blocklist');
    btn.disabled = true;
    try {
        const unblocked = await saveBlocklistValues(lists);
        const also = unblockedText(unblocked);
        showToast(also ? `Blocked list saved. Also unblocked ${also} from their orders` : 'Blocked list saved', 'success');
        if (stillBlockedText(unblocked)) alert(stillBlockedText(unblocked));
    } catch (e) {
        showToast(e.message, 'error');
    } finally {
        btn.disabled = false;
    }
}

// What "Block this customer" blocks on an order: the email, plus the wallet crypto goes to (buys)
// or the bank account naira goes to (sells). Our own deposit address/account is never included.
function blockTargets(tx) {
    let ben = {};
    try { ben = typeof tx.beneficiary === 'string' ? JSON.parse(tx.beneficiary || '{}') : (tx.beneficiary || {}); } catch (e) {}
    const buy = String(tx.type).toUpperCase() === 'ONRAMP';
    const wallet = buy ? (tx.wallet_address || ben.wallet_address || '') : '';
    const account = buy ? '' : String(ben.account_number || ben.accountNumber || '').replace(/\D/g, '');
    return { email: (tx.email || '').toLowerCase(), wallet: /^0x/i.test(wallet) ? wallet.toLowerCase() : wallet, account };
}

// Which of them are on the blocked lists, and which aren't.
function splitBlockTargets(t) {
    const blocked = {}, open = {};
    for (const [key, list] of [['email', 'blocked_emails'], ['wallet', 'blocked_wallets'], ['account', 'blocked_accounts']]) {
        if (!t[key]) continue;
        // Account numbers saved before December 2026 can be numbers rather than text.
        ((currentSettings?.[list] || []).map(String).includes(t[key]) ? blocked : open)[key] = t[key];
    }
    return { blocked, open };
}

async function blockCustomerFromModal() {
    const tx = currentModalTx;
    if (!tx) return;
    const t = blockTargets(tx);
    const list = [t.email, t.wallet && `wallet ${t.wallet}`, t.account && `bank account ${t.account}`].filter(Boolean);
    if (!list.length || !confirm(`Block ${list.join(', ')}?\n\nThey won't be able to place orders or sign up. You can undo this here with "Unblock this customer".`)) return;
    const s = currentSettings || {};
    const add = (key, v) => v ? [...new Set([...(s[key] || []), v])] : (s[key] || []);
    try {
        await saveBlocklistValues({
            blocked_emails: add('blocked_emails', t.email),
            blocked_wallets: add('blocked_wallets', t.wallet),
            blocked_accounts: add('blocked_accounts', t.account),
        });
        showToast('Customer blocked', 'success');
        viewTransaction(tx.reference);
    } catch (e) {
        showToast(e.message, 'error');
    }
}

// Unblocks the customer's email and every wallet and bank account on their orders (the server looks those up).
async function unblockCustomerFromModal() {
    const tx = currentModalTx;
    if (!tx) return;
    const who = (tx.email || '').toLowerCase() || 'this customer';
    if (!confirm(`Unblock ${who}?\n\nThis also unblocks every wallet and bank account on their orders.`)) return;
    const btn = document.getElementById('modal-unblock-btn');
    btn.disabled = true;
    try {
        const u = applyBlocklistReply(await adminPost('/api/admin/customers/unblock', { reference: tx.reference }));
        const also = unblockedText(u);
        showToast(`Customer unblocked${also ? `, with ${also}` : ''}`, 'success');
        viewTransaction(tx.reference);
        if (stillBlockedText(u)) alert(stillBlockedText(u));
    } catch (e) {
        showToast(e.message, 'error');
    } finally {
        btn.disabled = false;
    }
}

// Merchant sign-ups from throwaway inboxes: block the whole domain (never Gmail and the like).
async function blockMerchantDomain(id) {
    const m = (allMerchants || []).find(x => Number(x.id) === Number(id));
    const domain = String(m?.email || '').split('@')[1]?.toLowerCase();
    if (!domain) return;
    if (!confirm(`Block every email at @${domain}?\n\nNobody with an @${domain} address will be able to sign up, get a code or place an order. Reject this merchant separately if they're waiting for review.`)) return;
    try {
        await saveBlocklistValues({ blocked_email_domains: [...new Set([...(currentSettings?.blocked_email_domains || []), domain])] });
        showToast(`@${domain} blocked`, 'success');
    } catch (e) {
        showToast(e.message, 'error');
    }
}

// Dashboard link: the orders whose customers got a receipt although the order isn't completed.
function showHeldOrders() {
    switchSection('transactions');
    clearFilters();
    document.getElementById('filter-status').value = 'HELD';
    document.getElementById('tx-filters')?.classList.add('is-open');
    applyFilters();
}

function showReceiptMismatches() {
    switchSection('transactions');
    clearFilters();
    document.getElementById('filter-status').value = 'RECEIPT_MISMATCH';
    document.getElementById('tx-filters')?.classList.add('is-open');
    applyFilters();
}

async function sendReceiptFromModal() {
    if (!currentModalTx) return;
    const btn = document.getElementById('modal-send-receipt-btn');
    const statusEl = document.getElementById('modal-receipt-status');
    const emailInput = document.getElementById('modal-email-input');
    const email = (emailInput ? emailInput.value.trim() : '') || currentModalTx.email || '';

    if (!email) {
        statusEl.style.display = 'block';
        statusEl.style.color = 'var(--failed)';
        statusEl.textContent = 'Please enter a valid recipient email address.';
        return;
    }

    const prevHtml = btn.innerHTML;
    btn.innerHTML = 'Sending...';
    btn.disabled = true;
    statusEl.style.display = 'none';

    try {
        const res = await fetch(`${API_BASE}/api/admin/transactions/send-receipt`, {
            method: 'POST',
            headers: { 'Authorization': adminKey, 'Content-Type': 'application/json' },
            body: JSON.stringify({ reference: currentModalTx.reference, email: email })
        });
        const data = await res.json();
        if (res.ok && data.success) {
            statusEl.style.display = 'block';
            statusEl.style.color = 'var(--success)';
            statusEl.textContent = data.message || 'Receipt sent successfully!';
            showToast('Receipt sent successfully!', 'success');
            currentModalTx.receipt_sent_at = new Date().toISOString();
            currentModalTx.email = email;
            updateReceiptDisplay(currentModalTx);
            // Also update in currentTxs cache so table/refresh has it
            const cached = currentTxs.find(t => t.reference === currentModalTx.reference);
            if (cached) {
                cached.receipt_sent_at = currentModalTx.receipt_sent_at;
                cached.email = email;
            }
        } else {
            statusEl.style.display = 'block';
            statusEl.style.color = 'var(--failed)';
            statusEl.textContent = data.error || data.message || 'Failed to send receipt.';
            showToast(statusEl.textContent, 'error');
        }
    } catch (e) {
        statusEl.style.display = 'block';
        statusEl.style.color = 'var(--failed)';
        statusEl.textContent = 'Error: ' + e.message;
    } finally {
        btn.innerHTML = prevHtml;
        btn.disabled = false;
        if (window.lucide) lucide.createIcons();
    }
}

// keepPage: a background refresh keeps the filters and how far the list was expanded.
function applyFilters(keepPage = false) {
    const search = document.getElementById('filter-search').value.trim().toLowerCase();
    const type = document.getElementById('filter-type').value;
    const status = document.getElementById('filter-status').value;
    const channel = document.getElementById('filter-channel').value;
    const origin = document.getElementById('filter-origin')?.value || '';
    const dateFrom = document.getElementById('filter-date-from').value;
    const dateTo = document.getElementById('filter-date-to').value;

    let filtered = currentTxs.filter(tx => {
        // Search: reference, amount, wallet address, email
        const matchesSearch = !search ||
            tx.reference.toLowerCase().includes(search) ||
            String(tx.switch_reference || '').toLowerCase().includes(search) ||
            tx.wallet_address?.toLowerCase().includes(search) ||
            String(tx.deposit_address || '').toLowerCase().includes(search) ||
            String(tx.hash || '').toLowerCase().includes(search) ||
            tx.email?.toLowerCase().includes(search) ||
            tx.store?.name?.toLowerCase().includes(search) ||
            String(tx.amount).includes(search) ||
            String(tx.destination_amount || '').includes(search);

        // Type filter
        const matchesType = !type || tx.type === type;

        // Status filter ("open" = anything not finished yet)
        const matchesStatus = !status || (status === 'OPEN'
            ? !FINISHED_STATUSES.includes(tx.status)
            : status === 'RECEIPT_MISMATCH'
                ? !!tx.receipt_sent_at && tx.status !== 'COMPLETED'
                : status === 'HELD'
                    ? HELD_STATUSES.includes(tx.status)
                    : tx.status === status);

        // Provider filter, by the same rule the badge uses (a Switch order's channel can be BANK or MOBILEMONEY)
        const matchesChannel = !channel || txProviderLabel(tx) === channel;

        // Where it was placed: main site, any store, or one store
        const matchesOrigin = !origin || (origin === 'main' ? !tx.store : origin === 'stores' ? !!tx.store : (tx.store && String(tx.store.id) === origin));

        // Date filter
        let matchesDate = true;
        const txDate = parseAdminDate(tx.created_at) || new Date(0);
        if (dateFrom) {
            const from = new Date(dateFrom);
            from.setHours(0, 0, 0, 0);
            if (txDate < from) matchesDate = false;
        }
        if (dateTo) {
            const to = new Date(dateTo);
            to.setHours(23, 59, 59, 999);
            if (txDate > to) matchesDate = false;
        }

        return matchesSearch && matchesType && matchesStatus && matchesChannel && matchesOrigin && matchesDate;
    });

    renderTransactions(filtered, keepPage === true);
    updateFiltersToggle(document.getElementById('tx-filters')?.classList.contains('is-open') || false);
}

function clearFilters() {
    document.getElementById('filter-search').value = '';
    document.getElementById('filter-type').value = '';
    document.getElementById('filter-status').value = '';
    document.getElementById('filter-channel').value = '';
    if (document.getElementById('filter-origin')) document.getElementById('filter-origin').value = '';
    document.getElementById('filter-date-from').value = '';
    document.getElementById('filter-date-to').value = '';
    renderTransactions(currentTxs);
    updateFiltersToggle(document.getElementById('tx-filters')?.classList.contains('is-open') || false);
}

async function viewWalletDetails(wallet) {
    if (!wallet) return;
    const target = wallet.toLowerCase();

    // Find aggregate user record from currentUsers
    const matchedUser = (currentUsers || []).find(u => 
        (u.id && u.id.toLowerCase() === target) ||
        (u.email && u.email.toLowerCase() === target) ||
        (u.wallet_address && u.wallet_address.toLowerCase() === target) ||
        (Array.isArray(u.wallets) && u.wallets.some(w => w && w.toLowerCase() === target))
    );

    const displayEmail = matchedUser?.email || (wallet.includes('@') ? wallet : '');
    const knownWallets = (matchedUser && Array.isArray(matchedUser.wallets)) ? [...matchedUser.wallets] : [];
    if (matchedUser?.wallet_address && !knownWallets.includes(matchedUser.wallet_address)) {
        knownWallets.push(matchedUser.wallet_address);
    }
    if (!wallet.includes('@') && !knownWallets.includes(wallet)) {
        knownWallets.push(wallet);
    }
    const lowerKnown = knownWallets.map(w => w.toLowerCase());

    const userTxs = currentTxs.filter(t => {
        const tEmail = (t.email || '').toLowerCase();
        const tWallet = (t.wallet_address || '').toLowerCase();
        return (tEmail && (tEmail === target || (displayEmail && tEmail === displayEmail.toLowerCase()))) ||
               (tWallet && (tWallet === target || lowerKnown.includes(tWallet)));
    });

    // Gather all distinct destination addresses from transactions as well
    userTxs.forEach(t => {
        if (t.wallet_address && !knownWallets.some(w => w.toLowerCase() === t.wallet_address.toLowerCase())) {
            knownWallets.push(t.wallet_address);
        }
    });
    
    let userUSD = 0;
    let userNGN = 0;
    let completedCount = 0;
    userTxs.forEach(t => {
        if (t.status === 'COMPLETED') {
            completedCount++;
            const vols = getTxVolumes(t);
            userUSD += vols.usd;
            userNGN += vols.ngn;
        }
    });

    if (matchedUser) {
        const apiUSD = safeNum(matchedUser.total_volume_usd !== undefined ? matchedUser.total_volume_usd : matchedUser.total_volume);
        const apiNGN = safeNum(matchedUser.total_volume_ngn);
        if (apiUSD > userUSD) userUSD = apiUSD;
        if (apiNGN > userNGN) userNGN = apiNGN;
    }
    if (userNGN === 0 && userUSD > 0) {
        userNGN = userUSD * 1500;
    }

    const isEmail = Boolean(displayEmail);
    const headerTitle = document.getElementById('detail-header-title');
    const activityTitle = document.getElementById('detail-activity-title');
    if (headerTitle) headerTitle.innerText = isEmail ? 'Customer' : 'Wallet';
    if (activityTitle) activityTitle.innerText = 'Orders';
    
    const profileIconEl = document.querySelector('.user-profile-lg');
    if (profileIconEl) {
        profileIconEl.innerHTML = isEmail 
            ? '<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M19 21v-2a4 4 0 0 0-4-4H9a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>' 
            : '<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="4" width="20" height="16" rx="2" ry="2"/><line x1="12" y1="4" x2="12" y2="20"/></svg>';
    }

    const usernameEl = document.getElementById('detail-username');
    const subTitleEl = document.getElementById('detail-user-subtitle');
    if (displayEmail) {
        if (usernameEl) usernameEl.innerText = displayEmail;
        if (subTitleEl) {
            const count = knownWallets.length;
            subTitleEl.innerText = `${count} wallet${count === 1 ? '' : 's'} used`;
        }
    } else {
        if (usernameEl) usernameEl.innerText = knownWallets[0] || wallet;
        if (subTitleEl) subTitleEl.innerText = 'Active Wallet';
    }

    document.getElementById('detail-vol').innerText = `$${userUSD.toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: 2})}`;
    const approxEl = document.getElementById('detail-vol-approx');
    if (approxEl) {
        approxEl.innerText = `~₦${userNGN.toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: 2})} NGN`;
    }
    document.getElementById('detail-success').innerText = completedCount || userTxs.filter(t => t.status === 'COMPLETED').length;
    document.getElementById('detail-tx-count').innerText = (matchedUser && matchedUser.tx_count > userTxs.length) ? matchedUser.tx_count : userTxs.length;

    // Render Destination Addresses Card
    const addrsCountEl = document.getElementById('detail-addresses-count');
    const addrsListEl = document.getElementById('detail-addresses-list');
    if (addrsCountEl) addrsCountEl.innerText = `${knownWallets.length} address${knownWallets.length === 1 ? '' : 'es'}`;
    
    if (addrsListEl) {
        if (knownWallets.length === 0) {
            addrsListEl.innerHTML = `<div style="font-size: 12px; color: var(--text-secondary); font-style: italic; padding: 12px 0;">No destination blockchain addresses recorded for this user.</div>`;
        } else {
            addrsListEl.innerHTML = knownWallets.map((addr, idx) => {
                const addrTxs = userTxs.filter(t => t.wallet_address && t.wallet_address.toLowerCase() === addr.toLowerCase());
                const assets = [...new Set(addrTxs.map(t => t.asset).filter(Boolean).map(a => a.includes(':') ? `${assetSymbol(a)} · ${prettyChain(a.split(':')[0])}` : assetSymbol(a)))];
                let addrVolUSD = 0;
                addrTxs.forEach(t => {
                    if (t.status === 'COMPLETED') {
                        const vols = getTxVolumes(t);
                        addrVolUSD += vols.usd;
                    }
                });

                return `
                <div style="display: flex; justify-content: space-between; align-items: center; padding: 10px 14px; background: var(--bg-hover, rgba(0,0,0,0.02)); border: 1px solid var(--border); border-radius: 10px; flex-wrap: wrap; gap: 8px;">
                    <div style="display: flex; align-items: center; gap: 8px; flex: 1; min-width: 250px;">
                        <span style="font-size: 11px; font-weight: 700; color: var(--text-secondary); width: 22px;">#${idx + 1}</span>
                        <code style="font-size: 12px; font-weight: 600; color: var(--text-main); word-break: break-all;">${addr}</code>
                        <button onclick="event.stopPropagation(); navigator.clipboard.writeText('${addr}'); showToast('Address copied', 'success');" style="background: none; border: none; cursor: pointer; padding: 2px 4px; color: var(--primary-link);" title="Copy address">📋</button>
                    </div>
                    <div style="display: flex; align-items: center; gap: 12px; font-size: 11px;">
                        ${assets.length ? `<span style="display: flex; gap: 4px;">${assets.map(a => `<span style="background: var(--input-bg); border: 1px solid var(--border); padding: 1px 6px; border-radius: 6px; font-weight: 600; font-size: 10px;">${a}</span>`).join('')}</span>` : ''}
                        <span style="color: var(--text-secondary);">${addrTxs.length} order${addrTxs.length === 1 ? '' : 's'}</span>
                        ${addrVolUSD > 0 ? `<b style="color: var(--velcro-green);">$${addrVolUSD.toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: 2})}</b>` : ''}
                    </div>
                </div>
                `;
            }).join('');
        }
    }

    // Render Activity Rows with Destination Address Column
    document.getElementById('detail-tx-body').innerHTML = userTxs.map(tx => {
        const txAddr = tx.wallet_address || '';
        const addrDisplay = txAddr 
            ? `<div style="font-family: monospace; font-size: 11px; display: flex; align-items: center; gap: 4px;" title="${txAddr}">
                <span>${txAddr.length > 14 ? txAddr.slice(0, 6) + '...' + txAddr.slice(-4) : txAddr}</span>
                <button onclick="event.stopPropagation(); navigator.clipboard.writeText('${txAddr}'); showToast('Address copied', 'success');" style="background:none;border:none;cursor:pointer;padding:2px;color:var(--text-secondary);font-size:11px;" title="Copy address">📋</button>
               </div>`
            : '<span style="font-size: 11px; color: var(--text-secondary); font-style: italic;">—</span>';

        return `
        <tr onclick="viewTransaction('${tx.reference}')" style="cursor: pointer;" title="Click to view details">
            <td data-label="Reference"><code>${tx.reference.slice(0, 8)}...</code></td>
            <td data-label="Type"><b>${tx.type}</b></td>
            <td data-label="Amount">${formatTxTableAmount(tx)}</td>
            <td data-label="Destination / Wallet">${addrDisplay}</td>
            <td data-label="Status"><span class="status-pill ${tx.status.toLowerCase()}">${statusLabel(tx.status)}</span></td>
            <td data-label="Date">${fmtDateTime(tx.created_at)}</td>
        </tr>
        `;
    }).join('');

    switchSection('user-detail');
}

async function requestWithdrawOTP() {
    const recipient = currentConfig.developer_recipient || 'unknown';
    if (!confirm(`Withdraw all accumulated fees to:\n${recipient}\n\nAn OTP will be sent to your admin email. Proceed?`)) return;

    const btn = document.getElementById('btn-withdraw-otp');
    const otpSection = document.getElementById('withdraw-otp-section');
    const statusEl = document.getElementById('withdraw-otp-status');
    const originalText = btn.innerText;

    btn.innerText = '⌛ Sending OTP...';
    btn.disabled = true;

    try {
        const res = await fetch(`${API_BASE}/api/admin/withdraw/otp`, {
            method: 'POST',
            headers: { 'Authorization': adminKey, 'Content-Type': 'application/json' }
        });
        const data = await res.json();

        if (data.success) {
            otpSection.classList.remove('hidden');
            statusEl.style.display = 'block';
            statusEl.style.color = '#166534';
            statusEl.innerText = data.message;
            document.getElementById('withdraw-otp-input').focus();
            btn.innerText = '⏳ Waiting for OTP...';
        } else {
            alert(`Error: ${data.error}`);
            btn.innerText = originalText;
            btn.disabled = false;
        }
    } catch (e) {
        alert('Network error: ' + e.message);
        btn.innerText = originalText;
        btn.disabled = false;
    }
}

function cancelWithdrawal() {
    document.getElementById('withdraw-otp-section').classList.add('hidden');
    document.getElementById('withdraw-otp-input').value = '';
    const btn = document.getElementById('btn-withdraw-otp');
    btn.innerText = 'Withdraw Switch Fees to Solana';
    btn.disabled = false;
}

async function confirmWithdrawal() {
    const otp = document.getElementById('withdraw-otp-input').value.trim();
    if (!otp) { alert('Please enter the OTP'); return; }

    const btn = document.getElementById('btn-withdraw-confirm');
    const statusEl = document.getElementById('withdraw-otp-status');
    const originalText = btn.innerText;

    btn.innerText = 'Processing...';
    btn.disabled = true;

    try {
        const res = await fetch(`${API_BASE}/api/admin/withdraw`, {
            method: 'POST',
            headers: { 'Authorization': adminKey, 'Content-Type': 'application/json' },
            body: JSON.stringify({ asset: 'solana:usdc', otp })
        });
        const data = await res.json();

        if (data.success) {
            alert(`Success! Withdrawal initiated.\nHash: ${data.data.hash}\nRecipient: ${currentConfig.developer_recipient || 'unknown'}`);
            cancelWithdrawal();
            fetchData();
        } else {
            statusEl.style.display = 'block';
            statusEl.style.color = '#dc2626';
            const errMsg = data.error || data.message || 'Withdrawal failed';
            statusEl.innerText = errMsg.includes('OTP') || errMsg.includes('otp') || errMsg.includes('code')
                ? '❌ ' + errMsg
                : '❌ Withdrawal failed: ' + errMsg;
            btn.innerText = originalText;
            btn.disabled = false;
        }
    } catch (e) {
        statusEl.style.display = 'block';
        statusEl.style.color = '#dc2626';
        statusEl.innerText = 'Network error: ' + e.message;
        btn.innerText = originalText;
        btn.disabled = false;
    }
}

let currentAuditLogs = [];
// ─── Email campaigns ───
let campTickTimer = null;

function campaignFields() {
    const v = id => (document.getElementById(id)?.value || '').trim();
    return {
        subject: v('camp-subject'),
        preheader: v('camp-preheader'),
        title: v('camp-title'),
        image_url: v('camp-image-url'),
        body: document.getElementById('camp-body')?.value || '',
        cta_label: v('camp-cta-label'),
        cta_url: v('camp-cta-url'),
        audience_source: v('camp-target-audience') || 'all'
    };
}

let campDebounceTimer = null;
function previewCampaignDebounced() {
    clearTimeout(campDebounceTimer);
    campDebounceTimer = setTimeout(previewCampaign, 400);
}

function onCampaignImageChanged() {
    const url = document.getElementById('camp-image-url').value.trim();
    const previewWrap = document.getElementById('camp-image-preview-wrap');
    const previewImg = document.getElementById('camp-image-preview');
    if (url) {
        previewImg.src = url;
        previewWrap.style.display = 'inline-block';
    } else {
        previewWrap.style.display = 'none';
    }
    previewCampaignDebounced();
}

function removeCampaignHeroImage() {
    document.getElementById('camp-image-url').value = '';
    document.getElementById('camp-image-preview-wrap').style.display = 'none';
    previewCampaign();
}

async function uploadCampaignHeroImage(input) {
    const file = input.files?.[0];
    if (!file) return;
    const formData = new FormData();
    formData.append('image', file);
    showToast('Uploading picture…', 'info');
    try {
        const res = await fetch(`${API_BASE}/api/admin/campaigns/upload-image`, {
            method: 'POST',
            headers: { 'Authorization': adminKey },
            body: formData
        });
        const data = await res.json();
        if (!res.ok || !data.success) throw new Error(data.error || 'Upload failed');
        document.getElementById('camp-image-url').value = data.url;
        onCampaignImageChanged();
        previewCampaign();
        showToast('Picture uploaded!', 'success');
    } catch (e) {
        showToast(e.message, 'error');
    } finally {
        input.value = '';
    }
}

async function uploadCampaignInlineImage(input) {
    const file = input.files?.[0];
    if (!file) return;
    const formData = new FormData();
    formData.append('image', file);
    showToast('Uploading picture…', 'info');
    try {
        const res = await fetch(`${API_BASE}/api/admin/campaigns/upload-image`, {
            method: 'POST',
            headers: { 'Authorization': adminKey },
            body: formData
        });
        const data = await res.json();
        if (!res.ok || !data.success) throw new Error(data.error || 'Upload failed');
        const textarea = document.getElementById('camp-body');
        const tag = `\n\n![Picture](${data.url})\n\n`;
        const start = textarea.selectionStart || textarea.value.length;
        textarea.value = textarea.value.substring(0, start) + tag + textarea.value.substring(start);
        previewCampaign();
        showToast('Picture inserted into message!', 'success');
    } catch (e) {
        showToast(e.message, 'error');
    } finally {
        input.value = '';
    }
}

function toggleUploadListModal() {
    const panel = document.getElementById('camp-import-panel');
    panel.style.display = panel.style.display === 'none' ? 'block' : 'none';
    if (window.lucide) lucide.createIcons();
}

async function importEmailsToList() {
    const fileInput = document.getElementById('camp-import-file');
    const textInput = document.getElementById('camp-import-text');
    const statusEl = document.getElementById('camp-import-status');
    const btn = document.getElementById('btn-import-emails');

    const file = fileInput.files?.[0];
    const text = textInput.value.trim();

    if (!file && !text) {
        showToast('Please select a file or paste email addresses', 'error');
        return;
    }

    btn.disabled = true;
    btn.innerText = 'Importing…';
    statusEl.innerText = '';

    try {
        let res;
        if (file) {
            const formData = new FormData();
            formData.append('file', file);
            res = await fetch(`${API_BASE}/api/admin/campaigns/import-emails`, {
                method: 'POST',
                headers: { 'Authorization': adminKey },
                body: formData
            });
        } else {
            res = await fetch(`${API_BASE}/api/admin/campaigns/import-emails`, {
                method: 'POST',
                headers: { 'Authorization': adminKey, 'Content-Type': 'application/json' },
                body: JSON.stringify({ emails: text })
            });
        }
        const data = await res.json();
        if (!res.ok || !data.success) throw new Error(data.error || 'Import failed');

        statusEl.style.color = 'var(--success)';
        statusEl.innerText = `✓ Added ${data.newly_added} new (${data.already_present} already in list). Total: ${data.total_subscribers}`;
        showToast(`Successfully imported ${data.newly_added} emails!`, 'success');
        fileInput.value = '';
        textInput.value = '';
        if (data.overview) {
            renderCampaigns(data.overview);
        } else {
            fetchCampaigns();
        }
    } catch (e) {
        statusEl.style.color = 'var(--failed)';
        statusEl.innerText = e.message;
        showToast(e.message, 'error');
    } finally {
        btn.disabled = false;
        btn.innerText = 'Import to Email List';
    }
}

// Shows whether the server can send email; when it can't, the raw diagnostic (no secrets) is shown.
async function fetchMailStatus() {
    const line = document.getElementById('camp-mail-status');
    const detail = document.getElementById('camp-mail-detail');
    try {
        const res = await fetch(`${API_BASE}/api/admin/mail-status`, { headers: { 'Authorization': adminKey } });
        if (!res.ok) { line.innerText = ''; return; }
        const d = scrub(await res.json());
        const ok = d.mailhive_key_loaded || d.smtp_configured;
        const via = d.mailhive_key_loaded
            ? `Mailhive, key ${escapeHtml(d.mailhive_key_hint)} from ${d.mailhive_key_source === 'env' ? "the server's .env" : 'Settings'}`
            : 'SMTP';
        line.innerHTML = ok
            ? `<span class="mail-dot ok"></span> Sending with ${via}`
            : '<span class="mail-dot bad"></span> Email is not sending. See below.';
        detail.style.display = ok ? 'none' : 'block';
        if (!ok) {
            const yes = v => v ? 'Yes' : 'No';
            const keyLines = (d.mailhive_lines_in_env || []).map(l => `<li>Line ${l.line}: <code>${escapeHtml(l.shape)}</code>${l.has_invisible_chars ? ' (has hidden characters, retype it)' : ''}</li>`).join('');
            detail.innerHTML = `
                <h3 style="font-size: 15px; margin-bottom: 8px;">Why email isn't sending</h3>
                <p class="muted-note" style="margin-bottom: 12px;">Add <code>MAILHIVE_API_KEY=mhs_…</code> to <code>php-backend/.env</code> on Hostinger, or save a key under <a href="#" onclick="openSettingsTab('alerts'); return false;">Settings → Alerts &amp; email</a>.</p>
                <dl class="kv-list">
                    <dt>.env file found</dt><dd>${yes(d.env_exists)}${d.env_modified ? ` · changed ${escapeHtml(d.env_modified)}` : ''}</dd>
                    <dt>Mailhive key</dt><dd>${keyLines ? `Found in .env but not loaded:<ul>${keyLines}</ul>` : 'Not set'}</dd>
                    <dt>SMTP set up</dt><dd>${yes(d.smtp_configured)}</dd>
                    <dt>Sends from</dt><dd>${escapeHtml(d.mail_from || '—')}</dd>
                    <dt>Admin email</dt><dd>${escapeHtml(d.admin_email || '—')}</dd>
                </dl>`;
        }
    } catch (e) { line.innerText = ''; }
}

async function fetchCampaigns() {
    fetchMailStatus();
    try {
        const res = await fetch(`${API_BASE}/api/admin/campaigns`, { headers: { 'Authorization': adminKey } });
        const data = scrub(await res.json());
        if (!res.ok) throw new Error(data.error || 'Failed to load campaigns');
        renderCampaigns(data);
    } catch (e) { showToast(e.message, 'error'); }
}

function renderCampaigns(data) {
    document.getElementById('camp-audience').innerText = `${(data.audience || 0).toLocaleString()} subscribers · ${(data.unsubscribed || 0).toLocaleString()} unsubscribed`;
    if (document.getElementById('camp-stat-all')) {
        document.getElementById('camp-stat-all').innerText = (data.audience || 0).toLocaleString();
        document.getElementById('camp-stat-tx').innerText = (data.audience_transactions || 0).toLocaleString();
        document.getElementById('camp-stat-uploaded').innerText = (data.audience_uploaded || 0).toLocaleString();
        document.getElementById('camp-stat-unsub').innerText = (data.unsubscribed || 0).toLocaleString();
    }

    document.getElementById('camp-body-rows').innerHTML = data.campaigns.length ? data.campaigns.map(c => {
        const total = Number(c.total) || 0, sent = Number(c.sent) || 0, failed = Number(c.failed) || 0;
        const pct = total ? Math.round(((sent + failed) / total) * 100) : 0;
        return `<tr>
            <td data-label="Started">${fmtDateTime(c.created_at)}</td>
            <td data-label="Subject">${escapeHtml(c.subject)}</td>
            <td data-label="Status"><span class="status-pill ${c.status.toLowerCase()}">${statusLabel(c.status)}</span></td>
            <td data-label="Progress"><span>${sent.toLocaleString()} / ${total.toLocaleString()} sent${failed ? ` · <span style="color: var(--failed);">${failed} failed</span>` : ''}${c.status === 'SENDING' ? ` · ${pct}%` : ''}</span></td>
            <td data-label="Action">${c.status === 'SENDING' ? `<button class="btn-secondary" style="width: auto; padding: 6px 12px; font-size: 12px;" onclick="cancelCampaign(${c.id})">Cancel</button>` : '<span style="color: var(--text-secondary);">—</span>'}</td>
        </tr>`;
    }).join('') : '<tr><td colspan="5" style="text-align: center; padding: 24px; color: var(--text-secondary);">No campaigns yet.</td></tr>';

    // While a campaign is sending and this page is open, keep pushing batches out.
    clearTimeout(campTickTimer);
    if (data.campaigns.some(c => c.status === 'SENDING') && document.getElementById('section-email').classList.contains('active')) {
        campTickTimer = setTimeout(async () => {
            try {
                const res = await fetch(`${API_BASE}/api/admin/campaigns/tick`, { method: 'POST', headers: { 'Authorization': adminKey } });
                renderCampaigns(scrub(await res.json()));
            } catch (e) { /* next refresh retries */ }
        }, 2500);
    }
}

async function previewCampaign() {
    try {
        const data = await adminPost('/api/admin/campaigns/preview', campaignFields());
        const frame = document.getElementById('camp-preview-frame');
        frame.srcdoc = data.html;
        frame.style.display = 'block';
        document.getElementById('camp-preview-empty').style.display = 'none';
    } catch (e) { showToast(e.message, 'error'); }
}

async function sendTestCampaign(btn) {
    const to = document.getElementById('camp-test-to').value.trim();
    if (!to) { showToast('Enter a test email address', 'error'); return; }
    btn.disabled = true;
    btn.innerText = 'Sending…';
    try {
        await adminPost('/api/admin/campaigns/test', { ...campaignFields(), to });
        showToast(`Test sent to ${to}`, 'success');
    } catch (e) { showToast(e.message, 'error'); }
    btn.disabled = false;
    btn.innerText = 'Send test';
}

async function startCampaign(btn) {
    const fields = campaignFields();
    let countLabel = document.getElementById('camp-stat-all')?.innerText || 'all';
    let targetLabel = 'everyone';
    if (fields.audience_source === 'uploaded') {
        targetLabel = 'your uploaded list only';
        countLabel = document.getElementById('camp-stat-uploaded')?.innerText || countLabel;
    } else if (fields.audience_source === 'transactions') {
        targetLabel = 'customers who ordered only';
        countLabel = document.getElementById('camp-stat-tx')?.innerText || countLabel;
    }

    if (!confirm(`Send "${fields.subject || '(no subject)'}" to ${targetLabel} (${countLabel} recipients)?\n\nOnce it's sent it can't be taken back. Send yourself a test first if you haven't.`)) return;
    btn.disabled = true;
    try {
        const data = await adminPost('/api/admin/campaigns', fields);
        showToast(`Sending to ${data.recipients.toLocaleString()} recipients`, 'success');
        fetchCampaigns();
    } catch (e) { showToast(e.message, 'error'); }
    btn.disabled = false;
}

async function cancelCampaign(id) {
    if (!confirm('Stop this campaign? Emails already sent stay sent.')) return;
    try {
        await adminPost(`/api/admin/campaigns/${id}/cancel`, {});
        showToast('Campaign cancelled', 'success');
        fetchCampaigns();
    } catch (e) { showToast(e.message, 'error'); }
}

// ─── Referrals ───
const usdFmt = v => '$' + Number(v || 0).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const shortAddr = a => a && a.length > 14 ? a.slice(0, 6) + '…' + a.slice(-6) : (a || '');

async function adminPost(path, body) {
    const res = await fetch(`${API_BASE}${path}`, { method: 'POST', headers: { 'Authorization': adminKey, 'Content-Type': 'application/json' }, body: JSON.stringify(body) });
    const data = await res.json().catch(() => ({}));
    if (res.status === 401) { logout(); throw new Error('Your session ended. Sign in again.'); }
    if (!res.ok || data.success === false) throw new Error(data.error || data.message || `Request failed (${res.status})`);
    return data;
}

// ─── HostFi ───

// ─── Merchants ───

let merchantLookups = { business_types: {}, volumes: {} };
let allMerchants = [];
let allDomainRequests = [];

async function fetchMerchants() {
    try {
        const res = await fetch(`${API_BASE}/api/admin/merchants`, { headers: { 'Authorization': adminKey } });
        const data = scrub(await res.json());
        if (!res.ok) throw new Error(data.error || 'Failed to load merchants');
        merchantLookups = { business_types: data.business_types || {}, volumes: data.volumes || {} };
        allMerchants = data.merchants || [];
        allDomainRequests = data.domain_requests || [];
        renderMerchants(allMerchants);
        renderDomainUpgrades(allMerchants, allDomainRequests);
    } catch (e) {
        showToast(e.message, 'error');
    }
    fetchMerchantWithdrawals();
}

async function fetchMerchantWithdrawals() {
    const body = document.getElementById('mwd-body');
    try {
        const res = await fetch(`${API_BASE}/api/admin/merchant-withdrawals`, { headers: { 'Authorization': adminKey } });
        const data = scrub(await res.json());
        if (!res.ok) throw new Error(data.error || 'Failed to load withdrawals');
        const rows = data.withdrawals || [];
        const pending = rows.filter(w => w.status === 'PENDING').length;
        const pill = document.getElementById('mwd-pending');
        pill.style.display = pending ? '' : 'none';
        pill.textContent = `${pending} to pay`;
        const ngn = v => '₦' + Number(v).toLocaleString('en-NG', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        body.innerHTML = rows.length ? rows.map(w => {
            const amount = w.currency === 'NGN' ? ngn(w.amount_ngn) : `$${Number(w.amount_usd).toFixed(2)} USDC`;
            const to = w.currency === 'NGN'
                ? `${escapeHtml(w.account_name)}<br><span style="color: var(--text-secondary);">${escapeHtml(w.bank_name)} · <code>${escapeHtml(w.account_number)}</code></span>`
                : `${escapeHtml(w.chain)}<br><code style="font-size: 11px; word-break: break-all;">${escapeHtml(w.address)}</code>`;
            const status = { PENDING: ['pending', 'To pay'], APPROVED: ['completed', 'Paid'], REJECTED: ['failed', 'Rejected'] }[w.status] || ['pending', w.status];
            const actions = w.status === 'PENDING'
                ? `<button class="btn-primary" style="width: auto; padding: 8px 14px; font-size: 12px;" onclick="processMerchantWithdrawal(${w.id}, 'approve', '${escapeAttr(amount)}')">Mark paid</button>
                   <button class="btn-secondary" style="width: auto; padding: 7px 14px; font-size: 12px;" onclick="processMerchantWithdrawal(${w.id}, 'reject', '${escapeAttr(amount)}')">Reject</button>`
                : `<span style="color: var(--text-secondary); font-size: 12px;">${escapeHtml(w.payout_ref || w.note || '')}</span>`;
            return `<tr><td><b>${escapeHtml(w.store)}</b><br><span style="color: var(--text-secondary); font-size: 12px;">${escapeHtml(w.merchant_email)}</span></td>
                <td><b>${amount}</b>${w.currency === 'USDC' ? `<br><span style="color: var(--text-secondary); font-size: 12px;">${ngn(w.amount_ngn)} earned</span>` : ''}</td>
                <td style="font-size: 13px;">${to}</td><td style="font-size: 12px; white-space: nowrap;">${fmtDateTime(w.created_at)}</td>
                <td><span class="status-pill ${status[0]}">${status[1]}</span></td><td style="white-space: nowrap;">${actions}</td></tr>`;
        }).join('') : '<tr><td colspan="6" style="text-align: center; padding: 24px; color: var(--text-secondary);">No withdrawal requests yet.</td></tr>';
    } catch (e) {
        body.innerHTML = `<tr><td colspan="6" style="text-align: center; padding: 24px; color: var(--text-secondary);">${escapeHtml(e.message)}</td></tr>`;
    }
}

async function processMerchantWithdrawal(id, action, amount) {
    const body = { action };
    if (action === 'approve') {
        const ref = prompt(`Mark ${amount} as paid?\n\nSend the money first, then paste the bank reference or transaction hash (optional, the merchant sees it):`);
        if (ref === null) return;
        body.payout_ref = ref.trim();
    } else {
        const note = prompt(`Reject this ${amount} withdrawal? The amount goes back to the merchant's earnings.\n\nReason (the merchant sees it):`);
        if (note === null) return;
        body.note = note.trim();
    }
    try {
        const res = await adminPost(`/api/admin/merchant-withdrawals/${id}`, body);
        showToast((action === 'approve' ? 'Marked paid' : 'Rejected') + (res && res.email_sent === false ? ' (email to merchant failed)' : ''), 'success');
        fetchMerchantWithdrawals();
    } catch (e) { showToast(e.message, 'error'); }
}

let currentMerchantFilter = 'ALL';
let selectedMerchantForDetail = null;

function setMerchantFilter(filter) {
    currentMerchantFilter = filter;
    ['ALL', 'PENDING', 'APPROVED', 'DOMAINS', 'DRAFT', 'REJECTED'].forEach(f => {
        const btn = document.getElementById('mf-btn-' + f);
        if (btn) {
            btn.classList.toggle('active', f === filter);
        }
    });
    filterMerchantsList();
}

function filterMerchantsList() {
    const q = (document.getElementById('merchants-search')?.value || '').toLowerCase().trim();
    let filtered = allMerchants.slice();

    // Filter by tab
    if (currentMerchantFilter === 'PENDING') {
        filtered = filtered.filter(m => m.status === 'PENDING');
    } else if (currentMerchantFilter === 'APPROVED') {
        filtered = filtered.filter(m => m.status === 'APPROVED');
    } else if (currentMerchantFilter === 'DOMAINS') {
        filtered = filtered.filter(m => (m.domain_status && m.domain_status !== 'NONE') || m.domain_subdomain);
    } else if (currentMerchantFilter === 'DRAFT') {
        filtered = filtered.filter(m => m.status === 'DRAFT');
    } else if (currentMerchantFilter === 'REJECTED') {
        filtered = filtered.filter(m => m.status === 'REJECTED' || m.status === 'SUSPENDED');
    }

    // Filter by search query
    if (q) {
        filtered = filtered.filter(m => {
            let brand = {};
            try { brand = JSON.parse(m.brand || '{}') || {}; } catch (e) { brand = {}; }
            const storeName = (brand.name || m.business_name || '').toLowerCase();
            const biz = (m.business_name || '').toLowerCase();
            const email = (m.email || '').toLowerCase();
            const slug = (m.slug || '').toLowerCase();
            const sub = (m.domain_subdomain || '').toLowerCase();
            const contact = (m.contact_name || '').toLowerCase();
            return storeName.includes(q) || biz.includes(q) || email.includes(q) || slug.includes(q) || sub.includes(q) || contact.includes(q);
        });
    }

    renderMerchantsTable(filtered);
}

function updateMerchantStats() {
    const total = allMerchants.length;
    const approved = allMerchants.filter(m => m.status === 'APPROVED').length;
    const drafts = allMerchants.filter(m => m.status === 'DRAFT').length;
    const pending = allMerchants.filter(m => m.status === 'PENDING').length;
    const rejected = allMerchants.filter(m => m.status === 'REJECTED' || m.status === 'SUSPENDED').length;
    const domains = allMerchants.filter(m => m.domain_status === 'ACTIVE').length;
    const domainPending = allMerchants.filter(m => m.domain_status === 'PENDING').length;
    const totalShoppers = allMerchants.reduce((sum, m) => sum + (Number(m.customers) || 0), 0);
    const totalOrders = allMerchants.reduce((sum, m) => sum + (Number(m.orders_count) || 0), 0);
    const totalVolume = allMerchants.reduce((sum, m) => sum + (Number(m.completed_volume) || 0), 0);

    const ngn = v => '₦' + Number(v || 0).toLocaleString('en-NG');

    const totalEl = document.getElementById('m-stat-total');
    if (totalEl) totalEl.textContent = total;
    const bkEl = document.getElementById('m-stat-breakdown');
    if (bkEl) bkEl.textContent = `${approved} live · ${drafts} drafts`;

    const pendingEl = document.getElementById('m-stat-pending');
    if (pendingEl) pendingEl.textContent = pending;

    const domainsEl = document.getElementById('m-stat-domains');
    if (domainsEl) domainsEl.textContent = domains;
    const domSubEl = document.getElementById('m-stat-domains-sub');
    if (domSubEl) domSubEl.textContent = domainPending > 0 ? `${domainPending} pending setup` : `${domains} active subdomains`;

    const custEl = document.getElementById('m-stat-customers');
    if (custEl) custEl.textContent = totalShoppers;
    const ordSubEl = document.getElementById('m-stat-orders-sub');
    if (ordSubEl) ordSubEl.textContent = `${totalOrders} orders (${ngn(totalVolume)})`;

    // Filter pill counts
    const cAll = document.getElementById('mf-count-ALL');
    if (cAll) cAll.textContent = total;
    const cPend = document.getElementById('mf-count-PENDING');
    if (cPend) cPend.textContent = pending;
    const cApp = document.getElementById('mf-count-APPROVED');
    if (cApp) cApp.textContent = approved;
    const cDom = document.getElementById('mf-count-DOMAINS');
    if (cDom) cDom.textContent = allMerchants.filter(m => (m.domain_status && m.domain_status !== 'NONE') || m.domain_subdomain).length;
    const cDraft = document.getElementById('mf-count-DRAFT');
    if (cDraft) cDraft.textContent = drafts;
    const cRej = document.getElementById('mf-count-REJECTED');
    if (cRej) cRej.textContent = rejected;

    const badge = document.getElementById('merchants-pending');
    if (badge) {
        badge.style.display = pending ? 'inline-block' : 'none';
        badge.innerText = `${pending} to review`;
    }
}

// Signed up before fake emails were blocked, or blocked since: worth rejecting.
function emailFlagBadge(flag) {
    if (flag === 'temporary') return '<span class="email-flag" title="This address is from a throwaway-inbox service">Temporary email</span>';
    if (flag === 'blocked') return '<span class="email-flag" title="This email or its domain is on your blocked list">Blocked email</span>';
    return '';
}

function renderMerchants(rows) {
    updateMerchantStats();
    filterMerchantsList();
}

function renderMerchantsTable(rows) {
    const muted = s => `<div style="font-size: 11px; color: var(--text-secondary); margin-top: 2px;">${s}</div>`;
    const dash = '<span style="color: var(--text-secondary);">—</span>';
    const ngn = v => '₦' + Number(v || 0).toLocaleString('en-NG');

    const tbody = document.getElementById('merchants-body');
    if (!tbody) return;

    tbody.innerHTML = rows.length ? rows.map(m => {
        let brand = {};
        try { brand = JSON.parse(m.brand || '{}') || {}; } catch (e) { brand = {}; }
        const storeName = escapeHtml(brand.name || m.business_name || '(Unnamed Store)');
        const brandColor = brand.color || '#0d0d59';
        const initial = (storeName.charAt(0) || 'M').toUpperCase();

        const hasDedicated = m.domain_status === 'ACTIVE' && (m.domain_subdomain || m.slug);
        const sub = m.domain_subdomain || (m.slug ? m.slug + '.usevelcro.com' : '');
        const liveStoreUrl = hasDedicated ? `https://${sub}` : (m.slug ? `https://ramp.usevelcro.com/m/${m.slug}` : null);

        // Store avatar + name + link
        const avatarHtml = `<div style="width: 34px; height: 34px; border-radius: 8px; background: ${brandColor}; color: #fff; display: flex; align-items: center; justify-content: center; font-weight: bold; font-size: 14px; flex-shrink: 0;">${initial}</div>`;
        const linkHtml = liveStoreUrl
            ? `<a href="${liveStoreUrl}" target="_blank" rel="noopener" style="color: var(--primary-link); text-decoration: none; font-size: 11px; font-weight: 600; display: inline-flex; align-items: center; gap: 3px; margin-top: 2px;">${hasDedicated ? escapeHtml(sub) : '/m/' + escapeHtml(m.slug)} ↗</a>`
            : muted('No address set');

        // Domain pill
        let domHtml = '<span style="color: var(--text-secondary); font-size: 11px;">Standard (/m/)</span>';
        if (m.domain_status === 'ACTIVE') {
            domHtml = `<span class="status-pill completed" style="font-size: 10px; padding: 2px 6px;">Active</span><div style="font-size: 11px; font-family: monospace; color: var(--primary-link); margin-top: 2px;">${escapeHtml(sub)}</div>`;
        } else if (m.domain_status === 'PENDING') {
            domHtml = `<span class="status-pill pending" style="font-size: 10px; padding: 2px 6px;">Pending Setup</span><div style="font-size: 11px; color: var(--amber); margin-top: 2px;">${m.domain_plan === 'LIFETIME' ? '₦200,000' : '₦10,000'}</div>`;
        }

        // Activity
        const shopperCount = Number(m.customers || 0);
        const activityHtml = `
            <div><b>👥 ${shopperCount}</b> <span style="color: var(--text-secondary); font-size: 11px;">${shopperCount === 1 ? 'shopper' : 'shoppers'}</span></div>
            ${Number(m.orders_count) > 0 ? `<div style="font-size: 11px; color: var(--success); margin-top: 2px;">⚡ ${m.orders_count} orders (${ngn(m.completed_volume)})</div>` : muted('No trades yet')}
        `;

        // The row keeps the one decision that's usually needed; everything else is in "Open".
        const actions = {
            PENDING: [['APPROVED', 'Approve', 'm-btn-approve'], ['REJECTED', 'Reject', 'm-btn-reject']],
            SUSPENDED: [['APPROVED', 'Reinstate', 'm-btn-approve']],
        }[m.status] || [];

        const statusPill = `<span class="status-pill ${String(m.status).toLowerCase()}">${statusLabel(m.status === 'DRAFT' ? 'Not submitted' : m.status)}</span>${m.review_note ? `<div class="hostfi-note" style="margin-top: 4px;">${escapeHtml(m.review_note)}</div>` : ''}`;

        return `
        <tr>
            <td data-label="Store & Branding">
                <div style="display: flex; align-items: center; gap: 10px;">
                    ${avatarHtml}
                    <div style="min-width: 0;">
                        <b style="font-size: 13px; display: block; word-break: break-word;">${storeName}</b>
                        ${linkHtml}
                        <div style="font-size: 11px; color: var(--text-secondary); margin-top: 2px;">${escapeHtml(m.email)}</div>
                        ${emailFlagBadge(m.email_flag)}
                    </div>
                </div>
            </td>
            <td data-label="Business">
                <b style="display: block; white-space: normal;">${escapeHtml(m.business_name || storeName)}</b>
                ${m.business_type ? `<span style="font-size: 10px; padding: 1px 6px; border-radius: 4px; background: rgba(0,0,0,0.05); color: var(--text-secondary);">${escapeHtml(merchantLookups.business_types[m.business_type] || m.business_type)}</span>` : ''}
                ${m.registration_number ? muted('Reg: ' + escapeHtml(m.registration_number)) : ''}
                ${m.website ? `<div style="margin-top: 2px;"><a href="${escapeHtml(m.website)}" target="_blank" rel="noopener" style="font-size: 11px; color: var(--primary-link);">${escapeHtml(m.website)}</a></div>` : ''}
            </td>
            <td data-label="Address">${domHtml}</td>
            <td data-label="Shoppers">${activityHtml}</td>
            <td data-label="Status">${statusPill}</td>
            <td data-label="Actions" class="m-actions-cell">
                <div class="m-action-group">
                    <button class="m-btn-action m-btn-inspect" onclick="openMerchantDetailModal(${m.id})" title="Details, pricing, domain, rename, delete">Open</button>
                    ${actions.map(([s, l, c]) => `<button class="m-btn-action ${c}" onclick="setMerchantStatus(${Number(m.id)}, '${s}', '${l}')">${l}</button>`).join('')}
                    ${liveStoreUrl && m.status === 'APPROVED' ? `<a href="${liveStoreUrl}" target="_blank" rel="noopener" class="m-btn-action m-btn-visit" title="Open the live store">Visit ↗</a>` : ''}
                </div>
            </td>
        </tr>`;
    }).join('') : '<tr><td colspan="6" style="text-align: center; padding: 32px; color: var(--text-secondary);">No merchants match your filter or search.</td></tr>';
}

function openMerchantDetailModal(id) {
    const m = (allMerchants || []).find(x => Number(x.id) === Number(id));
    if (!m) {
        showToast('Merchant not found', 'error');
        return;
    }
    selectedMerchantForDetail = m;

    let brand = {};
    try { brand = JSON.parse(m.brand || '{}') || {}; } catch (e) { brand = {}; }
    let pricing = {};
    try { pricing = JSON.parse(m.pricing || '{}') || {}; } catch (e) { pricing = {}; }

    const storeName = brand.name || m.business_name || '(Unnamed Store)';
    const brandColor = brand.color || '#0d0d59';
    const initial = (storeName.charAt(0) || 'M').toUpperCase();

    const hasDedicated = m.domain_status === 'ACTIVE' && (m.domain_subdomain || m.slug);
    const sub = m.domain_subdomain || (m.slug ? m.slug + '.usevelcro.com' : '');
    const liveStoreUrl = hasDedicated ? `https://${sub}` : (m.slug ? `https://ramp.usevelcro.com/m/${m.slug}` : '#');

    // Header elements
    const avatar = document.getElementById('md-avatar');
    if (avatar) {
        avatar.style.background = brandColor;
        avatar.textContent = initial;
    }
    document.getElementById('md-store-name').textContent = storeName;
    document.getElementById('md-email').innerHTML = `${escapeHtml(m.email || '—')} ${emailFlagBadge(m.email_flag)}`;
    const statusPill = document.getElementById('md-status-pill');
    if (statusPill) {
        statusPill.className = `status-pill ${String(m.status).toLowerCase()}`;
        statusPill.textContent = statusLabel(m.status === 'DRAFT' ? 'Not submitted' : (m.status === 'REJECTED' ? 'Disapproved' : m.status));
    }
    const domPill = document.getElementById('md-domain-pill');
    if (domPill) {
        domPill.style.display = hasDedicated ? 'inline-block' : 'none';
        domPill.className = 'status-pill completed';
        domPill.textContent = 'Dedicated Subdomain';
    }
    const liveLink = document.getElementById('md-live-link');
    if (liveLink) {
        liveLink.href = liveStoreUrl;
        liveLink.style.display = liveStoreUrl !== '#' ? 'inline' : 'none';
    }

    // Tab 1: KYB
    document.getElementById('md-biz-name').textContent = m.business_name || storeName;
    document.getElementById('md-biz-type').textContent = merchantLookups.business_types[m.business_type] || m.business_type || '—';
    document.getElementById('md-biz-reg').textContent = m.registration_number || 'Not provided';
    document.getElementById('md-biz-contact').textContent = m.contact_name || '—';
    document.getElementById('md-biz-phone').textContent = m.phone || '—';
    const webEl = document.getElementById('md-biz-web');
    if (webEl) {
        webEl.textContent = m.website || '—';
        webEl.href = m.website || '#';
        webEl.style.pointerEvents = m.website ? 'auto' : 'none';
    }
    document.getElementById('md-biz-volume').textContent = merchantLookups.volumes[m.monthly_volume] || m.monthly_volume || '—';
    document.getElementById('md-biz-desc').textContent = m.description || 'No description provided by merchant.';

    const noteBox = document.getElementById('md-review-note-box');
    if (noteBox) {
        if (m.review_note) {
            noteBox.style.display = 'block';
            document.getElementById('md-review-note-text').textContent = m.review_note;
        } else {
            noteBox.style.display = 'none';
        }
    }

    // Tab 2: Brand
    const swatch = document.getElementById('md-brand-swatch');
    if (swatch) swatch.style.background = brandColor;
    document.getElementById('md-brand-color').textContent = brandColor;
    document.getElementById('md-brand-layout').textContent = brand.layout || 'Card';
    document.getElementById('md-brand-btn-color').textContent = brand.button_text_color || 'Automatic';
    document.getElementById('md-brand-welcome').textContent = brand.welcome ? `"${brand.welcome}"` : 'Default welcome copy';

    // Tab 3: Pricing
    document.getElementById('md-pricing-display').textContent = m.rate_display === 'breakdown' ? 'Velcro rate + markup' : 'Final price only';
    const coins = ['BTC', 'ETH', 'SOL', 'USDT', 'USDC'];
    const pBody = document.getElementById('md-pricing-body');
    if (pBody) {
        pBody.innerHTML = coins.map(sym => {
            const c = pricing[sym] || {};
            const buyActive = c.buy_on !== false ? '<span style="color: var(--success);">● Active</span>' : '<span style="color: var(--text-secondary);">○ Off</span>';
            const sellActive = c.sell_on !== false ? '<span style="color: var(--success);">● Active</span>' : '<span style="color: var(--text-secondary);">○ Off</span>';
            const buyMarkup = c.buy_markup !== undefined ? `${c.buy_markup}%` : '0%';
            const sellMarkup = c.sell_markup !== undefined ? `${c.sell_markup}%` : '0%';
            return `
            <tr style="border-bottom: 1px solid var(--border);">
                <td style="padding: 6px 8px;"><b>${sym}</b></td>
                <td style="padding: 6px 8px;">${buyActive}</td>
                <td style="padding: 6px 8px; font-weight: 600;">+${buyMarkup}</td>
                <td style="padding: 6px 8px;">${sellActive}</td>
                <td style="padding: 6px 8px; font-weight: 600;">+${sellMarkup}</td>
            </tr>`;
        }).join('');
    }

    // Tab 4: Domain
    const domStatusBadge = document.getElementById('md-dom-status-badge');
    if (domStatusBadge) {
        domStatusBadge.className = `status-pill ${m.domain_status === 'ACTIVE' ? 'completed' : (m.domain_status === 'PENDING' ? 'pending' : 'draft')}`;
        domStatusBadge.textContent = m.domain_status || 'NONE';
    }
    document.getElementById('md-dom-subdomain').textContent = m.domain_subdomain || (m.slug ? `${m.slug}.usevelcro.com` : 'Not configured');
    document.getElementById('md-dom-plan').textContent = m.domain_plan === 'LIFETIME' ? 'Lifetime VIP' : (m.domain_plan === 'PASSED' ? 'VIP Pass (Waived)' : (m.domain_plan === 'MONTHLY' ? 'Monthly (₦10,000)' : 'None'));
    document.getElementById('md-dom-ref').textContent = m.domain_payment_ref || '—';
    document.getElementById('md-dom-amt').textContent = m.domain_paid_amount ? '₦' + Number(m.domain_paid_amount).toLocaleString('en-NG') : '—';
    document.getElementById('md-dom-expires').textContent = m.domain_expires_at ? fmtDate(m.domain_expires_at) : (m.domain_plan === 'LIFETIME' || m.domain_plan === 'PASSED' ? 'Permanent' : '—');

    // Actions Footer
    const actionsBar = document.getElementById('md-actions-bar');
    if (actionsBar) {
        const btn = (cls, label, call, tone = '') => `<button type="button" class="${cls} md-act${tone ? ' md-act-' + tone : ''}" onclick="closeMerchantDetailModal(); ${call}">${label}</button>`;
        const status = (to, label, cls = 'btn-secondary', tone = '') => btn(cls, label, `setMerchantStatus(${m.id}, '${to}', '${label}')`, tone);
        const byStatus = {
            PENDING: [status('APPROVED', 'Approve', 'btn-primary'), status('REJECTED', 'Reject', 'btn-secondary', 'danger')],
            APPROVED: [status('SUSPENDED', 'Suspend', 'btn-secondary', 'warn'), status('REJECTED', 'Reject', 'btn-secondary', 'danger')],
            SUSPENDED: [status('APPROVED', 'Reinstate', 'btn-primary'), status('REJECTED', 'Reject', 'btn-secondary', 'danger')],
            REJECTED: [status('APPROVED', 'Approve', 'btn-primary')],
            DRAFT: [status('APPROVED', 'Approve without application', 'btn-primary')],
        }[m.status] || [];
        actionsBar.innerHTML = [
            btn('btn-secondary', 'Delete', `deleteMerchant(${m.id}, '${escapeAttr(m.email)}')`, 'danger delete'),
            btn('btn-secondary', 'Subdomain', `openDomainModal(${m.id})`),
            btn('btn-secondary', 'Block email domain', `blockMerchantDomain(${m.id})`, 'danger'),
            ...byStatus,
        ].join('');
    }

    switchMerchantDetailTab('kyb');
    const modal = document.getElementById('modal-merchant-detail');
    if (modal) modal.style.display = 'flex';
}

function closeMerchantDetailModal() {
    const modal = document.getElementById('modal-merchant-detail');
    if (modal) modal.style.display = 'none';
    selectedMerchantForDetail = null;
}

function switchMerchantDetailTab(tab) {
    ['kyb', 'brand', 'pricing', 'domain'].forEach(t => {
        const btn = document.getElementById('md-tab-btn-' + t);
        const pane = document.getElementById('md-tab-' + t);
        if (btn) btn.classList.toggle('active', t === tab);
        if (pane) pane.style.display = t === tab ? 'block' : 'none';
    });
}

function renderDomainUpgrades(merchants, requests) {
    const tbody = document.getElementById('mdom-body');
    const badge = document.getElementById('mdom-pending');
    if (!tbody) return;

    try {
        const pendingMerchants = (merchants || []).filter(m => m.domain_status === 'PENDING');
        const totalPending = pendingMerchants.length;

        if (badge) {
            badge.style.display = totalPending ? 'inline-block' : 'none';
            badge.innerText = `${totalPending} to confirm`;
        }

        // Display merchants that have requested/active domains or general merchants
        const withDomain = (merchants || []).filter(m => (m.domain_status && m.domain_status !== 'NONE') || m.domain_requested_at || m.domain_subdomain);
        const displayList = withDomain.length ? withDomain : (merchants || []).slice(0, 10);

        const ngn = v => '₦' + Number(v || 0).toLocaleString('en-NG');
        const muted = s => `<div style="font-size: 11px; color: var(--text-secondary); margin-top: 2px;">${s}</div>`;
        const dash = '<span style="color: var(--text-secondary);">—</span>';

        tbody.innerHTML = displayList.length ? displayList.map(m => {
            let brand = {};
            try { brand = JSON.parse(m.brand || '{}') || {}; } catch (e) { brand = {}; }
            const store = escapeHtml(brand.name || m.business_name || '(no name)');
            const sub = escapeHtml(m.domain_subdomain || (m.slug ? m.slug + '.usevelcro.com' : 'none'));
            const planName = m.domain_plan === 'LIFETIME' ? 'Lifetime (₦200,000)' : (m.domain_plan === 'PASSED' ? 'VIP Pass (Waived)' : (m.domain_plan === 'MONTHLY' ? 'Monthly (₦10,000)' : 'Standard'));
            const ref = m.domain_payment_ref ? escapeHtml(m.domain_payment_ref) : dash;

            const isPending = m.domain_status === 'PENDING';
            const isActive = m.domain_status === 'ACTIVE';

            const statusPill = isPending
                ? `<span class="status-pill pending">Pending Payment</span>`
                : (isActive
                    ? `<span class="status-pill completed">Active</span>${m.domain_expires_at ? muted('Renews ' + fmtDate(m.domain_expires_at)) : muted('Lifetime')}`
                    : `<span class="status-pill draft">Standard (/m/)</span>`);

            let actions = '';
            if (isPending) {
                actions = `
                    <button class="m-btn-action m-btn-approve" onclick="openDomainModal(${m.id})">Confirm Paid &amp; Setup</button>
                    <button class="m-btn-action m-btn-reject" onclick="rejectDomainPayment(${m.id})">Reject</button>
                    <button class="m-btn-action m-btn-domain" onclick="passMerchantDomain(${m.id})">Pass (VIP)</button>
                `;
            } else if (isActive) {
                actions = `
                    <a class="m-btn-action m-btn-visit" href="https://${sub}" target="_blank" rel="noopener">Visit ↗</a>
                    <button class="m-btn-action m-btn-inspect" onclick="openDomainModal(${m.id})">Edit Slug</button>
                    <button class="m-btn-action m-btn-domain" onclick="passMerchantDomain(${m.id})">Extend</button>
                    <button class="m-btn-action m-btn-suspend" onclick="revokeDomain(${m.id})">Revoke</button>
                `;
            } else {
                actions = `
                    <button class="m-btn-action m-btn-approve" onclick="openDomainModal(${m.id})">Setup Subdomain (VIP)</button>
                `;
            }

            return `
            <tr>
                <td data-label="Store"><b>${store}</b>${muted(escapeHtml(m.email))}</td>
                <td data-label="Domain Address"><code>https://${sub}</code></td>
                <td data-label="Plan & Amount"><b>${planName}</b>${m.domain_paid_amount ? muted(ngn(m.domain_paid_amount)) : ''}</td>
                <td data-label="Sender / Reference">${ref}${m.domain_requested_at ? muted(fmtDateTime(m.domain_requested_at)) : ''}</td>
                <td data-label="Status">${statusPill}</td>
                <td data-label="Action" class="m-actions-cell"><div class="m-action-group">${actions}</div></td>
            </tr>`;
        }).join('') : '<tr><td colspan="6" style="text-align: center; padding: 24px; color: var(--text-secondary);">No dedicated domain upgrades yet. Use "Pass Merchant (VIP)" on any merchant to grant one.</td></tr>';
    } catch (err) {
        console.error('renderDomainUpgrades error:', err);
        tbody.innerHTML = `<tr><td colspan="6" style="text-align: center; padding: 24px; color: var(--text-secondary);">${escapeHtml(err.message)}</td></tr>`;
    }
}

let currentDomainModalMerchant = null;

function copyHostingerField(elementId) {
    const el = document.getElementById(elementId);
    if (!el) return;
    const text = el.innerText || el.textContent;
    navigator.clipboard.writeText(text.trim()).then(() => {
        showToast(`Copied "${text.trim()}" to clipboard!`, 'success');
    });
}

function updateModalSlugPreview(val) {
    const clean = (val || '').toLowerCase().replace(/[^a-z0-9-]/g, '');
    const slugEl = document.getElementById('mdom-hostinger-slug-txt');
    if (slugEl) slugEl.textContent = clean || 'slug';
}

function openDomainModal(id) {
    const m = (allMerchants || []).find(x => Number(x.id) === Number(id));
    if (!m) {
        showToast('Merchant not found', 'error');
        return;
    }
    currentDomainModalMerchant = m;

    let brand = {};
    try { brand = JSON.parse(m.brand || '{}') || {}; } catch (e) { brand = {}; }
    const storeName = brand.name || m.business_name || '(Unnamed Store)';

    const isLifetime = m.domain_plan === 'LIFETIME';
    const planName = isLifetime ? 'Lifetime VIP (₦200,000)' : 'Monthly (₦10,000)';
    const planPill = isLifetime ? '₦200,000 Lifetime' : '₦10,000 / mo';
    const initialSlug = (m.domain_subdomain ? m.domain_subdomain.replace('.usevelcro.com', '') : (m.slug || '')).toLowerCase().replace(/[^a-z0-9-]/g, '');

    const nameEl = document.getElementById('mdom-modal-merchant-name');
    if (nameEl) nameEl.textContent = storeName;
    const emailEl = document.getElementById('mdom-modal-merchant-email');
    if (emailEl) emailEl.textContent = m.email || '—';
    const planEl = document.getElementById('mdom-modal-plan');
    if (planEl) planEl.textContent = planName;
    const pillEl = document.getElementById('mdom-modal-plan-pill');
    if (pillEl) pillEl.textContent = planPill;
    const refEl = document.getElementById('mdom-modal-ref');
    if (refEl) refEl.textContent = m.domain_payment_ref || 'Reference submitted by merchant';
    const slugInput = document.getElementById('mdom-modal-slug-input');
    if (slugInput) slugInput.value = initialSlug;
    const slugTxt = document.getElementById('mdom-hostinger-slug-txt');
    if (slugTxt) slugTxt.textContent = initialSlug || 'slug';
    const noteInput = document.getElementById('mdom-modal-note-input');
    if (noteInput) noteInput.value = 'Payment verified in Kuda Bank';

    const modal = document.getElementById('modal-domain-confirm');
    if (modal) modal.style.display = 'flex';
}

function closeDomainModal() {
    const modal = document.getElementById('modal-domain-confirm');
    if (modal) modal.style.display = 'none';
    currentDomainModalMerchant = null;
}

async function submitDomainActivation() {
    if (!currentDomainModalMerchant) return;
    const id = currentDomainModalMerchant.id;
    const slugInput = document.getElementById('mdom-modal-slug-input');
    const slug = (slugInput ? slugInput.value : '').trim().toLowerCase().replace(/[^a-z0-9-]/g, '');
    const note = (document.getElementById('mdom-modal-note-input').value || '').trim();
    const btn = document.getElementById('mdom-modal-submit-btn');

    if (!slug || slug.length < 3) {
        showToast('Please enter a valid subdomain slug (min 3 characters).', 'error');
        return;
    }

    btn.disabled = true;
    btn.innerHTML = 'Activating…';

    try {
        const res = await adminPost(`/api/admin/merchants/${id}/domain/confirm`, {
            plan: currentDomainModalMerchant.domain_plan || 'MONTHLY',
            slug: slug,
            subdomain: slug + '.usevelcro.com',
            note: note || 'Payment verified in Kuda Bank',
        });
        showToast(`Activated! https://${slug}.usevelcro.com is live.` + (res.email_sent ? ' Confirmation email sent.' : ''), 'success');
        closeDomainModal();
        fetchMerchants();
    } catch (e) {
        showToast(e.message, 'error');
    } finally {
        btn.disabled = false;
        btn.innerHTML = '<span>✓</span> Confirm &amp; Activate Subdomain';
    }
}

async function confirmDomainPayment(id, plan) {
    openDomainModal(id);
}

async function passMerchantDomain(id) {
    const choice = prompt(`Pass this merchant for dedicated domain upgrade (Free/VIP waver)?\n\nEnter duration in days (0 for Permanent / Lifetime):`, '0');
    if (choice === null) return;
    const days = parseInt(choice.trim(), 10) || 0;
    const note = prompt(`Note / Reason for passing (the merchant sees this in email):`, 'Complimentary VIP Pass');
    if (note === null) return;

    try {
        const res = await adminPost(`/api/admin/merchants/${id}/domain/pass`, {
            plan: days > 0 ? 'MONTHLY' : 'LIFETIME',
            days: days,
            note: note.trim(),
        });
        showToast('Merchant passed! Dedicated domain granted' + (res.email_sent ? ' and email sent.' : '.'), 'success');
        fetchMerchants();
    } catch (e) {
        showToast(e.message, 'error');
    }
}

async function rejectDomainPayment(id) {
    const note = prompt('Reason for rejecting domain upgrade payment (the merchant sees this):', 'Transfer not received in Kuda Bank account 3000911925');
    if (!note || !note.trim()) return;

    try {
        const res = await adminPost(`/api/admin/merchants/${id}/domain/reject`, {
            note: note.trim(),
        });
        showToast('Domain upgrade rejected.', 'success');
        fetchMerchants();
    } catch (e) {
        showToast(e.message, 'error');
    }
}

async function revokeDomain(id) {
    if (!confirm('Revoke dedicated domain for this merchant? Their exchange will return to standard /m/ address.')) return;
    try {
        await adminPost(`/api/admin/merchants/${id}/domain/revoke`, { note: 'Revoked by admin' });
        showToast('Dedicated domain revoked.', 'success');
        fetchMerchants();
    } catch (e) {
        showToast(e.message, 'error');
    }
}

async function setMerchantStatus(id, status, label) {
    let note = '';
    if (status !== 'APPROVED') {
        note = prompt(`${label}: reason the merchant will see`) || '';
        if (!note.trim()) return;
    } else if (!confirm(`${label} this merchant? Their store can go live.`)) {
        return;
    }
    try {
        const res = await adminPost(`/api/admin/merchants/${id}/status`, { status, note });
        const labelText = statusLabel(status).toLowerCase();
        const done = `Merchant ${labelText}`;
        res.email_sent
            ? showToast(`${done} · email sent`, 'success')
            : showToast(`${done}, but the email to them failed. Check the audit log, or contact them directly.`, 'error');
    } catch (e) {
        showToast(e.message, 'error');
    }
    fetchMerchants();
}

async function editMerchantTradingName(id) {
    if (!id) return;
    const m = (allMerchants || []).find(x => Number(x.id) === Number(id));
    if (!m) return showToast('Merchant not found', 'error');
    let brand = {};
    try { brand = JSON.parse(m.brand || '{}') || {}; } catch (e) {}
    const currentName = m.business_name || brand.name || '';
    const newName = prompt(`Edit Trading / Business Name for ${m.email}:`, currentName);
    if (newName === null) return;
    const trimmed = newName.trim();
    if (!trimmed) return showToast('Trading name cannot be empty', 'error');
    if (trimmed === currentName) return;

    try {
        const res = await adminPost(`/api/admin/merchants/${id}/trading-name`, { business_name: trimmed });
        if (res && res.merchant) {
            showToast('Trading name updated successfully', 'success');
            const idx = allMerchants.findIndex(x => Number(x.id) === Number(id));
            if (idx !== -1) {
                allMerchants[idx] = { ...allMerchants[idx], ...res.merchant };
            }
            if (selectedMerchantForDetail && Number(selectedMerchantForDetail.id) === Number(id)) {
                selectedMerchantForDetail = { ...selectedMerchantForDetail, ...res.merchant };
                openMerchantDetailModal(id);
            }
            filterMerchantsList();
        }
    } catch (e) {
        showToast(e.message || 'Failed to update trading name', 'error');
    }
}

async function deleteMerchant(id, identifier) {
    if (!confirm(`Are you sure you want to permanently delete merchant "${identifier}"?\n\nThis will permanently delete their exchange store, custom subdomain, shoppers, withdrawals, and merchant login account. This cannot be undone.`)) {
        return;
    }
    try {
        const res = await adminPost(`/api/admin/merchants/${id}/delete`, {});
        if (res.success) {
            showToast('Merchant deleted successfully', 'success');
            allMerchants = allMerchants.filter(x => Number(x.id) !== Number(id));
            if (selectedMerchantForDetail && Number(selectedMerchantForDetail.id) === Number(id)) {
                closeMerchantDetailModal();
            }
            filterMerchantsList();
        } else {
            showToast(res.error || 'Failed to delete merchant', 'error');
        }
    } catch (e) {
        showToast(e.message || 'Failed to delete merchant', 'error');
    }
}

// ─── Coins & providers ───

let routeRows = [];          // [{side, provider, symbol, enabled}] from the server
const routeEdits = {};       // "side:provider:SYM" → bool, unsaved changes

async function fetchRoutes() {
    fetchCountrySettings();
    try {
        const res = await fetch(`${API_BASE}/api/admin/routes`, { headers: { 'Authorization': adminKey } });
        const data = scrub(await res.json());
        if (!res.ok) throw new Error(data.error || 'Failed to load coins');
        routeRows = data.routes || [];
        Object.keys(routeEdits).forEach(k => delete routeEdits[k]);
        const warn = [];
        if (data.switch_list_missing) warn.push("Switch's coin list hasn't loaded on the server yet. Open the site once, then refresh this page.");
        if (!data.hostfi_configured) warn.push("HostFi isn't connected, so its switches have no effect until it is.");
        const w = document.getElementById('coins-warning');
        w.style.display = warn.length ? 'block' : 'none';
        w.innerText = warn.join(' ');
        renderRoutes();
    } catch (e) {
        showToast(e.message, 'error');
    }
}

function renderRoutes() {
    const q = (document.getElementById('coins-search').value || '').trim().toUpperCase();
    const byCoin = {};
    routeRows.forEach(r => { (byCoin[r.symbol] = byCoin[r.symbol] || {})[`${r.side}:${r.provider}`] = r.enabled; });
    // Coins HostFi handles first, then alphabetical.
    const hostfiFirst = ['BTC', 'ETH', 'SOL', 'USDT', 'USDC'];
    const coins = Object.keys(byCoin).filter(c => !q || c.includes(q)).sort((a, b) => {
        const ia = hostfiFirst.indexOf(a), ib = hostfiFirst.indexOf(b);
        return (ia === -1 ? 99 : ia) - (ib === -1 ? 99 : ib) || a.localeCompare(b);
    });
    const cols = ['buy:switch', 'buy:paj', 'buy:hostfi', 'sell:switch', 'sell:paj', 'sell:hostfi'];
    const labels = { 'buy:switch': 'Buy · Switch', 'buy:paj': 'Buy · PAJ', 'buy:hostfi': 'Buy · HostFi', 'sell:switch': 'Sell · Switch', 'sell:paj': 'Sell · PAJ', 'sell:hostfi': 'Sell · HostFi' };
    document.getElementById('coins-body').innerHTML = coins.length ? coins.map(coin => {
        const activeCols = cols.filter(col => col in byCoin[coin]);
        const allOn = activeCols.length > 0 && activeCols.every(col => {
            const key = `${col}:${coin}`;
            return key in routeEdits ? routeEdits[key] : byCoin[coin][col];
        });
        const anyOn = activeCols.some(col => {
            const key = `${col}:${coin}`;
            return key in routeEdits ? routeEdits[key] : byCoin[coin][col];
        });
        const masterStatusColor = allOn ? '#10b981' : (anyOn ? '#eab308' : '#ef4444');
        const masterStatusText = allOn ? 'All On' : (anyOn ? 'Partial' : 'All Off');

        return `
        <tr>
            <td data-label="Coin" class="coin-cell"><b>${coin}</b></td>
            <td data-label="Master">
                <span class="route-cell" style="display: inline-flex; align-items: center; gap: 6px;">
                    <input type="checkbox" class="route-toggle" aria-label="Master toggle for ${coin}" ${allOn ? 'checked' : ''} onchange="toggleMasterCoin('${coin}', this.checked)" title="Toggle all routes on/off for ${coin}">
                    <span style="font-size: 11px; font-weight: 700; color: ${masterStatusColor}">${masterStatusText}</span>
                </span>
            </td>
            ${cols.map(col => {
                if (!(col in byCoin[coin])) return `<td data-label="${labels[col]}"><span class="route-none">—</span></td>`;
                const key = `${col}:${coin}`;
                const on = key in routeEdits ? routeEdits[key] : byCoin[coin][col];
                return `<td data-label="${labels[col]}"><span class="route-cell${key in routeEdits ? ' changed' : ''}"><input type="checkbox" class="route-toggle" aria-label="${labels[col]} ${coin}" ${on ? 'checked' : ''} onchange="editRoute('${key}', this.checked)"></span></td>`;
            }).join('')}
        </tr>`;
    }).join('') : '<tr><td colspan="8" style="text-align: center; padding: 24px; color: var(--text-secondary);">No coins match.</td></tr>';
    const btn = document.getElementById('coins-save-btn');
    const n = Object.keys(routeEdits).length;
    btn.innerText = n ? `Save ${n} change${n === 1 ? '' : 's'}` : 'Save changes';
    btn.disabled = !n;
}

function editRoute(key, on) {
    const [side, provider, symbol] = key.split(':');
    const row = routeRows.find(r => r.side === side && r.provider === provider && r.symbol === symbol);
    if (row && row.enabled === on) delete routeEdits[key];
    else routeEdits[key] = on;
    renderRoutes();
}

function toggleMasterCoin(coin, enable) {
    const cols = ['buy:switch', 'buy:paj', 'buy:hostfi', 'sell:switch', 'sell:paj', 'sell:hostfi'];
    cols.forEach(col => {
        const key = `${col}:${coin}`;
        const [side, provider] = col.split(':');
        const row = routeRows.find(r => r.side === side && r.provider === provider && r.symbol === coin);
        if (row) {
            if (row.enabled === enable) delete routeEdits[key];
            else routeEdits[key] = enable;
        }
    });
    renderRoutes();
}

async function saveRoutes() {
    const n = Object.keys(routeEdits).length;
    if (!n) return;
    const btn = document.getElementById('coins-save-btn');
    btn.disabled = true;
    try {
        await adminPost('/api/admin/settings', { routes: { ...routeEdits } });
        showToast(`Saved ${n} change${n === 1 ? '' : 's'}. The site picks them up on its next load.`, 'success');
        await fetchRoutes();
    } catch (e) {
        showToast(e.message, 'error');
        btn.disabled = false;
    }
}

// ─── Fiat Currencies & Countries (Switch API) ───
let countrySettings = { 'NG': true };
const countryEdits = {};

// Switch's countries (SWITCH_COUNTRIES in php-backend/helpers.php). "Sell only" ones have no buying.
const ADMIN_SUPPORTED_COUNTRIES = [
    { code: 'NG', name: 'Nigeria', currency: 'NGN', flag: 'flags/ng.svg', channel: 'Bank transfer' },
    { code: 'GH', name: 'Ghana', currency: 'GHS', flag: 'flags/gh.svg', channel: 'Mobile money' },
    { code: 'KE', name: 'Kenya', currency: 'KES', flag: 'flags/ke.svg', channel: 'M-Pesa / mobile money' },
    { code: 'TZ', name: 'Tanzania', currency: 'TZS', flag: 'flags/tz.svg', channel: 'Mobile money' },
    { code: 'UG', name: 'Uganda', currency: 'UGX', flag: 'flags/ug.svg', channel: 'Mobile money' },
    { code: 'RW', name: 'Rwanda', currency: 'RWF', flag: 'flags/rw.svg', channel: 'Mobile money' },
    { code: 'CI', name: 'Ivory Coast', currency: 'XOF', flag: 'flags/ci.svg', channel: 'Mobile money' },
    { code: 'SN', name: 'Senegal', currency: 'XOF', flag: 'flags/sn.svg', channel: 'Mobile money' },
    { code: 'BJ', name: 'Benin', currency: 'XOF', flag: 'flags/bj.svg', channel: 'Mobile money' },
    { code: 'ML', name: 'Mali', currency: 'XOF', flag: 'flags/ml.svg', channel: 'Mobile money' },
    { code: 'CM', name: 'Cameroon', currency: 'XAF', flag: 'flags/cm.svg', channel: 'Mobile money' },
    { code: 'CD', name: 'DR Congo', currency: 'CDF', flag: 'flags/cd.svg', channel: 'Mobile money' },
    { code: 'ZM', name: 'Zambia', currency: 'ZMW', flag: 'flags/zm.svg', channel: 'Mobile money' },
    { code: 'MW', name: 'Malawi', currency: 'MWK', flag: 'flags/mw.svg', channel: 'Mobile money' },
    { code: 'SL', name: 'Sierra Leone', currency: 'SLE', flag: 'flags/sl.svg', channel: 'Mobile money' },
    { code: 'LR', name: 'Liberia', currency: 'LRD', flag: 'flags/lr.svg', channel: 'Mobile money' },
    { code: 'GM', name: 'Gambia', currency: 'GMD', flag: 'flags/gm.svg', channel: 'Mobile money' },
    { code: 'ZA', name: 'South Africa', currency: 'ZAR', flag: 'flags/za.svg', channel: 'Bank transfer (crypto to bank only)' },
    { code: 'ET', name: 'Ethiopia', currency: 'ETB', flag: 'flags/et.svg', channel: 'Mobile money (crypto to bank only)' },
    { code: 'GA', name: 'Gabon', currency: 'XAF', flag: 'flags/ga.svg', channel: 'Mobile money (crypto to bank only)' },
    { code: 'GN', name: 'Guinea', currency: 'GNF', flag: 'flags/gn.svg', channel: 'Mobile money (crypto to bank only)' }
];

async function fetchCountrySettings() {
    try {
        const res = await fetch(`${API_BASE}/api/admin/settings`, { headers: { 'Authorization': adminKey } });
        if (!res.ok) return;
        const s = await res.json();
        if (s && s.enabled_countries) {
            countrySettings = { ...countrySettings, ...s.enabled_countries };
        }
        Object.keys(countryEdits).forEach(k => delete countryEdits[k]);
        renderCountrySettings();
    } catch (e) {
        console.warn('Failed to load country settings:', e);
    }
}

function renderCountrySettings() {
    const tbody = document.getElementById('countries-body');
    if (!tbody) return;
    const filter = (document.getElementById('countries-search')?.value || '').toLowerCase();
    const matched = ADMIN_SUPPORTED_COUNTRIES.filter(c => !filter || c.name.toLowerCase().includes(filter) || c.currency.toLowerCase().includes(filter) || c.code.toLowerCase().includes(filter));

    tbody.innerHTML = matched.map(c => {
        const isDefault = c.code === 'NG';
        const isEnabled = isDefault ? true : (c.code in countryEdits ? countryEdits[c.code] : !!countrySettings[c.code]);
        return `
        <tr>
            <td data-label="Country">
                <span style="display: inline-flex; align-items: center; gap: 8px;">
                    <img src="${c.flag}" onerror="if(this.src.indexOf('https://ramp.usevelcro.com')===-1)this.src='https://ramp.usevelcro.com/flags/' + '${c.code}'.toLowerCase() + '.svg';" style="width: 22px; height: 22px; border-radius: 50%; object-fit: cover;" alt="${c.code}">
                    <b>${c.name}</b>
                </span>
            </td>
            <td data-label="Currency"><code>${c.currency}</code></td>
            <td data-label="Channel">${c.channel}</td>
            <td data-label="Status">
                <span class="status-pill ${isEnabled ? 'completed' : 'cancelled'}">${isEnabled ? 'On' : 'Off'}</span>
            </td>
            <td data-label="Action">
                ${isDefault ? '<span style="font-size: 11px; font-weight: 700; color: var(--text-secondary);">Always on</span>' : `
                <input type="checkbox" class="route-toggle" aria-label="Toggle ${c.name}" ${isEnabled ? 'checked' : ''} onchange="editCountry('${c.code}', this.checked)">
                `}
            </td>
        </tr>`;
    }).join('');

    const btn = document.getElementById('countries-save-btn');
    if (btn) {
        const n = Object.keys(countryEdits).length;
        btn.innerText = n ? `Save ${n} country change${n === 1 ? '' : 's'}` : 'Save changes';
        btn.disabled = !n;
    }
}

function editCountry(code, on) {
    if (code === 'NG') return;
    if (!!countrySettings[code] === on) {
        delete countryEdits[code];
    } else {
        countryEdits[code] = on;
    }
    renderCountrySettings();
}

async function saveCountrySettings() {
    const n = Object.keys(countryEdits).length;
    if (!n) return;
    const btn = document.getElementById('countries-save-btn');
    if (btn) btn.disabled = true;
    try {
        await adminPost('/api/admin/settings', { enabled_countries: { ...countryEdits } });
        showToast(`Saved ${n} country change${n === 1 ? '' : 's'}.`, 'success');
        Object.assign(countrySettings, countryEdits);
        Object.keys(countryEdits).forEach(k => delete countryEdits[k]);
        renderCountrySettings();
    } catch (e) {
        showToast(e.message, 'error');
        if (btn) btn.disabled = false;
    }
}

async function fetchHostfi() {
    try {
        const [hRes, sRes] = await Promise.all([
            fetch(`${API_BASE}/api/admin/hostfi`, { headers: { 'Authorization': adminKey } }),
            fetch(`${API_BASE}/api/admin/settings`, { headers: { 'Authorization': adminKey } })
        ]);
        const data = scrub(await hRes.json());
        const settings = await sRes.json();
        if (!hRes.ok) throw new Error(data.error || 'Failed to load HostFi');
        renderHostfi(data, settings);
    } catch (e) {
        showToast(e.message, 'error');
    }
}

function renderHostfi(data, settings) {
    const env = document.getElementById('hostfi-env');
    env.className = 'status-pill ' + (!data.configured ? 'cancelled' : data.environment === 'live' ? 'completed' : 'pending');
    env.innerText = !data.configured ? 'Not connected' : data.environment === 'live' ? 'Live' : 'Sandbox';
    document.getElementById('hostfi-not-configured').style.display = data.configured ? 'none' : 'block';

    const timers = settings.sell_timer_minutes || {};
    document.getElementById('hostfi-fee-input').value = settings.hostfi_fee ?? 0.5;
    document.getElementById('hostfi-timer-btc').value = timers.BTC ?? 120;
    document.getElementById('hostfi-timer-default').value = timers.default ?? 60;

    const fmt = (v, d = 8) => Number(v || 0).toLocaleString(undefined, { maximumFractionDigits: d });
    const balances = document.getElementById('hostfi-balances');
    balances.innerHTML = data.balances && data.balances.length
        ? data.balances.map(b => {
            const money = v => b.currency === 'NGN' ? '₦' + fmt(v, 2) : fmt(v);
            const held = Number(b.on_hold) > 0 ? `<div class="hostfi-balance-held">${money(b.on_hold)} on hold</div>` : '';
            return `<div class="hostfi-balance"><div class="hostfi-balance-code">${b.currency}</div><div class="hostfi-balance-value">${money(b.balance)}</div>${held}</div>`;
        }).join('')
        : `<p style="color: var(--text-secondary); font-size: 13px;">${data.error || (data.configured ? 'No wallets yet.' : 'Connect HostFi to see balances.')}</p>`;

    renderHostfiStock(data.address_stock);

    const deposits = data.deposits || [];
    const needsAction = ['REVIEW', 'PAYOUT_FAILED', 'PAYOUT_UNCERTAIN', 'SWAP_PENDING', 'RECEIVED'];
    const attention = deposits.filter(d => needsAction.includes(d.status)).length;
    const badge = document.getElementById('hostfi-review-count');
    badge.style.display = attention ? 'inline-block' : 'none';
    badge.innerText = `${attention} need attention`;

    document.getElementById('hostfi-deposits-body').innerHTML = deposits.length ? deposits.map(d => {
        const actionable = needsAction.includes(d.status);
        // The swap already happened when ngn_amount is set, so only the payout is retried.
        const primary = d.status === 'SWAP_PENDING' ? 'Check swap'
            : (d.status === 'PAYOUT_FAILED' || d.status === 'PAYOUT_UNCERTAIN' || d.ngn_amount) ? 'Retry payout' : 'Approve &amp; pay';
        const label = `${fmt(d.amount)} ${d.currency}`;
        return `
        <tr>
            <td data-label="Received">${fmtDateTime(d.created_at)}</td>
            <td data-label="Customer">${d.email || '<span style="color: var(--text-secondary);">—</span>'}<div style="font-size: 11px; color: var(--text-secondary); margin-top: 2px;">${d.order_ref || 'No order'}</div></td>
            <td data-label="Deposit"><span><b>${fmt(d.amount)}</b> ${d.currency}</span>${d.tx_hash ? `<div style="font-size: 11px; color: var(--text-secondary); margin-top: 2px;" title="${d.tx_hash}">tx ${shortAddr(d.tx_hash)}</div>` : ''}</td>
            <td data-label="Payout">${d.payout_amount ? '₦' + fmt(d.payout_amount, 2) : '<span style="color: var(--text-secondary);">—</span>'}</td>
            <td data-label="Status" class="hostfi-status-cell"><span class="status-pill ${String(d.status).toLowerCase()}">${statusLabel(d.status)}</span>${hostfiNoteHtml(d.note)}</td>
            <td data-label="Action" class="hostfi-action-cell">${actionable ? `
                <div class="hostfi-actions">
                    ${d.order_ref ? `<button class="btn-primary" onclick="hostfiDepositAction(${d.id}, 'retry', '${label}', '${primary}')">${primary}</button>` : ''}
                    <button class="btn-secondary" onclick="hostfiDepositAction(${d.id}, 'resolve', '${label}')">Mark resolved</button>
                </div>` : '<span style="color: var(--text-secondary);">—</span>'}</td>
        </tr>`;
    }).join('') : '<tr><td colspan="6" style="text-align: center; padding: 24px; color: var(--text-secondary);">No HostFi deposits yet.</td></tr>';
    renderHostfiBuys(data.buys || [], fmt);
    if (window.lucide) lucide.createIcons();
}

// Ready-made deposit addresses per coin and network, from /api/admin/hostfi `address_stock`.
function renderHostfiStock(stock) {
    const body = document.getElementById('hostfi-stock-body');
    if (!body) return;
    const target = Number(stock && stock.target_per_network) || 0;
    const rows = {};
    ((stock && stock.counts) || []).forEach(c => {
        const key = `${c.currency}|${c.network}`;
        rows[key] = rows[key] || { currency: c.currency, network: c.network, READY: 0, GENERATING: 0, ASSIGNED: 0 };
        rows[key][c.status] = Number(c.n) || 0;
    });
    const list = Object.values(rows);
    const empty = target > 0 ? list.filter(r => !r.READY).length : 0;
    const badge = document.getElementById('hostfi-stock-low');
    if (badge) {
        badge.style.display = empty ? 'inline-block' : 'none';
        badge.innerText = `${empty} empty`;
    }
    const note = document.getElementById('hostfi-stock-target');
    if (note) note.innerText = target > 0 ? `Target: ${target} ready per coin and network.` : 'Switched off: every sell asks HostFi for a new address.';
    body.innerHTML = list.length ? list.map(r => `
        <tr>
            <td data-label="Coin"><b>${r.currency}</b></td>
            <td data-label="Network">${r.network}</td>
            <td data-label="Ready"><span class="status-pill ${r.READY ? 'completed' : 'failed'}">${r.READY}</span></td>
            <td data-label="Being made">${r.GENERATING}</td>
            <td data-label="Handed out">${r.ASSIGNED}</td>
        </tr>`).join('')
        : `<tr><td colspan="5" style="text-align: center; padding: 24px; color: var(--text-secondary);">${target > 0 ? 'Filling up: the first addresses appear within a few minutes.' : 'No ready addresses.'}</td></tr>`;
}

// HostFi's raw error notes, said plainly. The full text stays in the tooltip.
function hostfiNoteText(note) {
    const n = String(note || '');
    if (/insufficient funds/i.test(n)) return "HostFi was still holding the coin from the swap, so the send was refused. Nothing went out. Retry once it's released.";
    if (/no record of the send/i.test(n)) return 'HostFi never received the send. Safe to retry.';
    return n;
}

function hostfiNoteHtml(note) {
    if (!note) return '';
    const safe = s => String(s).replace(/[&<>"]/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
    return `<div class="hostfi-note" title="${safe(note)}">${safe(hostfiNoteText(note))}</div>`;
}

function renderHostfiBuys(buys, fmt) {
    const needsAction = ['REVIEW', 'SEND_FAILED', 'SEND_UNCERTAIN', 'SWAP_PENDING', 'RECEIVED'];
    const canAct = [...needsAction, 'SEND_WAITING']; // waiting sends itself, but can be pushed by hand
    const attention = buys.filter(b => needsAction.includes(b.status)).length;
    const badge = document.getElementById('hostfi-buy-review-count');
    badge.style.display = attention ? 'inline-block' : 'none';
    badge.innerText = `${attention} need attention`;
    document.getElementById('hostfi-buys-body').innerHTML = buys.length ? buys.map(b => {
        const actionable = canAct.includes(b.status);
        // Once the swap produced a send amount, only the send is retried.
        const primary = b.status === 'SWAP_PENDING' ? 'Check swap'
            : (['SEND_FAILED', 'SEND_UNCERTAIN', 'SEND_WAITING'].includes(b.status) || Number(b.send_amount) > 0) ? 'Retry send' : 'Approve &amp; send';
        const sent = b.status === 'SENT' || b.status === 'SEND_PENDING';
        const paid = b.paid_ngn != null && b.paid_ngn !== '' ? b.paid_ngn : b.ngn_amount;
        const label = `₦${fmt(paid, 2)}`;
        const hostfiFee = Number(paid) - Number(b.ngn_amount);
        return `
        <tr>
            <td data-label="Paid">${fmtDateTime(b.created_at)}</td>
            <td data-label="Customer">${b.email || '<span style="color: var(--text-secondary);">—</span>'}<div style="font-size: 11px; color: var(--text-secondary); margin-top: 2px;">${b.order_ref || 'No order'}</div></td>
            <td data-label="Payment"><span><b>${label}</b></span>${hostfiFee > 0.004 ? `<div style="font-size: 11px; color: var(--text-secondary); margin-top: 2px;">₦${fmt(b.ngn_amount, 2)} after HostFi's ₦${fmt(hostfiFee, 2)}</div>` : ''}${b.currency ? `<div style="font-size: 11px; color: var(--text-secondary); margin-top: 2px;">for ${b.currency} on ${b.network || '?'}</div>` : ''}</td>
            <td data-label="Sent">${Number(b.send_amount) > 0 ? `<span><b>${fmt(b.send_amount)}</b> ${b.currency}</span>${sent ? '' : '<div style="font-size: 11px; color: var(--text-secondary); margin-top: 2px;">not sent yet</div>'}` : '<span style="color: var(--text-secondary);">—</span>'}${b.wallet ? `<div style="font-size: 11px; color: var(--text-secondary); margin-top: 2px;" title="${b.wallet}">to ${shortAddr(b.wallet)}</div>` : ''}${b.tx_hash ? `<div style="font-size: 11px; color: var(--text-secondary);" title="${b.tx_hash}">tx ${shortAddr(b.tx_hash)}</div>` : ''}</td>
            <td data-label="Status" class="hostfi-status-cell"><span class="status-pill ${String(b.status).toLowerCase()}">${statusLabel(b.status)}</span>${hostfiNoteHtml(b.note)}</td>
            <td data-label="Action" class="hostfi-action-cell">${actionable ? `
                <div class="hostfi-actions">
                    ${b.order_ref ? `<button class="btn-primary" onclick="hostfiBuyAction(${b.id}, 'retry', '${label}', '${primary}')">${primary}</button>` : ''}
                    <button class="btn-secondary" onclick="hostfiBuyAction(${b.id}, 'resolve', '${label}')">Mark resolved</button>
                </div>` : '<span style="color: var(--text-secondary);">—</span>'}</td>
        </tr>`;
    }).join('') : '<tr><td colspan="6" style="text-align: center; padding: 24px; color: var(--text-secondary);">No HostFi buys yet.</td></tr>';
}

async function hostfiBuyAction(id, action, label, kind = '') {
    const question = action !== 'retry' ? null
        : kind === 'Check swap' ? `Ask HostFi whether the swap for the ${label} payment has finished? If it has, the coin is sent.`
        : kind === 'Retry send' ? `Retry sending the coin for the ${label} payment? HostFi is checked first; nothing is sent if the last send went through or is still processing.`
        : `Convert the ${label} payment and send the coin to the customer's wallet now? This skips the automatic checks.`;
    if (!confirm(question || `Mark the ${label} payment as resolved? Use this once you've handled it outside Velcro (refund or manual send).`)) return;
    try {
        const body = action === 'resolve' ? { note: prompt('Note for the audit log (optional):') || 'Resolved manually' } : {};
        const data = await adminPost(`/api/admin/hostfi/buys/${id}/${action}`, body);
        const st = data.buy ? data.buy.status : 'RESOLVED';
        const bad = ['REVIEW', 'SEND_FAILED', 'SEND_UNCERTAIN'].includes(st);
        const msg = data.outcome === 'already_paid' ? 'HostFi shows this send already succeeded. Marked sent, nothing re-sent.'
            : data.outcome === 'still_pending' ? 'HostFi is still processing the last send. Nothing re-sent.'
            : st === 'SEND_PENDING' ? 'Coin sent'
            : st === 'SEND_WAITING' ? "HostFi is still holding the coin. It's sent automatically once released." : `Payment is now ${statusLabel(st)}`;
        showToast(msg, bad ? 'error' : 'success');
    } catch (e) {
        showToast(e.message, 'error');
    }
    fetchHostfi();
}

async function saveHostfiSettings() {
    const fee = parseFloat(document.getElementById('hostfi-fee-input').value);
    const btcTimer = parseInt(document.getElementById('hostfi-timer-btc').value, 10);
    const otherTimer = parseInt(document.getElementById('hostfi-timer-default').value, 10);
    if (Number.isNaN(fee) || fee < 0 || fee > 10) { showToast('Fee must be between 0 and 10%', 'error'); return; }
    if ([btcTimer, otherTimer].some(t => Number.isNaN(t) || t < 15 || t > 360)) { showToast('Timers must be between 15 and 360 minutes', 'error'); return; }
    const btn = document.getElementById('hostfi-save-btn');
    btn.disabled = true;
    try {
        await adminPost('/api/admin/settings', { hostfi_fee: fee, sell_timer_minutes: { BTC: btcTimer, default: otherTimer } });
        showToast('HostFi fee and timers saved', 'success');
    } catch (e) {
        showToast(e.message, 'error');
    } finally {
        btn.disabled = false;
    }
}

async function hostfiDepositAction(id, action, label, kind = '') {
    const question = action !== 'retry' ? null
        : kind === 'Check swap' ? `Ask HostFi whether the swap for the ${label} deposit has finished? If it has, the payout is sent.`
        : kind === 'Retry payout' ? `Retry the payout for the ${label} deposit? HostFi is checked first; nothing is sent if the last payout went through or is still processing.`
        : `Pay out the ${label} deposit to the customer's bank now? This skips the automatic checks.`;
    if (!confirm(question || `Mark the ${label} deposit as resolved? Use this once you've handled it outside Velcro (refund or manual payout).`)) return;
    try {
        const body = action === 'resolve' ? { note: prompt('Note for the audit log (optional):') || 'Resolved manually' } : {};
        const data = await adminPost(`/api/admin/hostfi/deposits/${id}/${action}`, body);
        const st = data.deposit ? data.deposit.status : 'RESOLVED';
        const bad = ['REVIEW', 'PAYOUT_FAILED', 'PAYOUT_UNCERTAIN'].includes(st);
        const msg = data.outcome === 'already_paid' ? 'HostFi shows this payout already succeeded. Marked paid, nothing re-sent.'
            : data.outcome === 'still_pending' ? 'HostFi is still processing the last payout. Nothing re-sent.'
            : st === 'PAYOUT_PENDING' ? 'Payout sent' : `Deposit is now ${statusLabel(st)}`;
        showToast(msg, bad ? 'error' : 'success');
    } catch (e) {
        showToast(e.message, 'error');
    }
    fetchHostfi();
}

async function fetchReferrals() {
    try {
        const res = await fetch(`${API_BASE}/api/admin/referrals`, { headers: { 'Authorization': adminKey } });
        const data = scrub(await res.json());
        if (!res.ok) throw new Error(data.error || 'Failed to load referrals');
        renderReferrals(data);
    } catch (e) {
        showToast(e.message, 'error');
    }
}

function renderReferrals(data) {
    document.getElementById('ref-default-fee').value = data.default_fee_percent;
    document.getElementById('ref-min-withdrawal').innerText = usdFmt(data.min_withdrawal_usd);

    const pending = data.withdrawals.filter(w => w.status === 'PENDING').length;
    const badge = document.getElementById('ref-pending-count');
    badge.style.display = pending ? 'inline-block' : 'none';
    badge.innerText = `${pending} pending`;

    const wBody = document.getElementById('ref-withdrawals-body');
    wBody.innerHTML = data.withdrawals.length ? data.withdrawals.map(w => `
        <tr>
            <td data-label="Requested">${fmtDateTime(w.created_at)}</td>
            <td data-label="Referrer">${w.email}</td>
            <td data-label="Amount"><span><b>${usdFmt(w.amount_usd)}</b> USDC</span></td>
            <td data-label="Network">${data.chains[w.chain] || w.chain}</td>
            <td data-label="Address"><code title="${w.address}">${shortAddr(w.address)}</code> <button class="btn-view" style="padding: 2px 8px;" onclick="navigator.clipboard.writeText('${w.address}'); showToast('Address copied', 'success');">Copy</button></td>
            <td data-label="Status"><span class="status-pill ${w.status.toLowerCase()}">${statusLabel(w.status === 'APPROVED' ? 'PAID' : w.status)}</span>${w.payout_hash ? `<div style="font-size: 11px; color: var(--text-secondary); margin-top: 4px;" title="${w.payout_hash}">tx ${shortAddr(w.payout_hash)}</div>` : ''}${w.note ? `<div style="font-size: 11px; color: var(--text-secondary); margin-top: 4px;">${escapeHtml(w.note)}</div>` : ''}</td>
            <td data-label="Action">${w.status === 'PENDING' ? `
                <div style="display: flex; gap: 6px; flex-wrap: wrap; justify-content: flex-end;">
                    <button class="btn-primary" style="width: auto; padding: 8px 14px; font-size: 12px;" onclick="processReferralWithdrawal(${w.id}, 'approve', '${usdFmt(w.amount_usd)}')">Approve</button>
                    <button class="btn-secondary" style="width: auto; padding: 7px 14px; font-size: 12px;" onclick="processReferralWithdrawal(${w.id}, 'reject', '${usdFmt(w.amount_usd)}')">Reject</button>
                </div>` : '<span style="color: var(--text-secondary);">—</span>'}</td>
        </tr>`).join('') : '<tr><td colspan="7" style="text-align: center; padding: 24px; color: var(--text-secondary);">No withdrawal requests yet.</td></tr>';

    const rBody = document.getElementById('ref-referrers-body');
    rBody.innerHTML = data.referrers.length ? data.referrers.map(r => `
        <tr>
            <td data-label="Referrer">${r.email}</td>
            <td data-label="Code"><code>${r.code}</code></td>
            <td data-label="Fee">
                <div style="display: flex; align-items: center; gap: 6px; flex-wrap: wrap;">
                    <input type="number" class="ref-fee-input" id="ref-fee-${r.code}" value="${r.fee_percent}" step="0.01" min="0" max="10" aria-label="Fee for ${r.email}">%
                    <button class="btn-view" style="padding: 4px 10px;" onclick="saveReferrerFee('${r.code}')">Save</button>
                    ${r.fee_is_custom ? `<button class="btn-view" style="padding: 4px 10px;" title="Use the default fee" onclick="saveReferrerFee('${r.code}', true)">Reset</button>` : '<span style="font-size: 11px; color: var(--text-secondary);">default</span>'}
                </div>
            </td>
            <td data-label="Orders"><span>${r.completed_orders} <span style="color: var(--text-secondary);">/ ${r.referred_orders}</span></span></td>
            <td data-label="Volume">${usdFmt(r.volume_usd)}</td>
            <td data-label="Earned">${usdFmt(r.earned_usd)}</td>
            <td data-label="Balance"><b>${usdFmt(r.available_usd)}</b>${r.pending_usd > 0 ? `<div style="font-size: 11px; color: var(--text-secondary);">${usdFmt(r.pending_usd)} pending</div>` : ''}</td>
        </tr>`).join('') : '<tr><td colspan="7" style="text-align: center; padding: 24px; color: var(--text-secondary);">No referrers yet.</td></tr>';
}

async function saveDefaultReferralFee() {
    const fee = parseFloat(document.getElementById('ref-default-fee').value);
    if (Number.isNaN(fee) || fee < 0 || fee > 10) { showToast('Fee must be between 0 and 10%', 'error'); return; }
    try {
        await adminPost('/api/admin/settings', { referral_fee: fee });
        showToast('Default referral fee saved', 'success');
        fetchReferrals();
    } catch (e) { showToast(e.message, 'error'); }
}

async function saveReferrerFee(code, reset = false) {
    const fee = reset ? null : parseFloat(document.getElementById('ref-fee-' + code).value);
    if (!reset && (Number.isNaN(fee) || fee < 0 || fee > 10)) { showToast('Fee must be between 0 and 10%', 'error'); return; }
    try {
        await adminPost('/api/admin/referrals/fee', { code, fee_percent: fee });
        showToast(reset ? 'Fee reset to default' : 'Fee updated for new orders', 'success');
        fetchReferrals();
    } catch (e) { showToast(e.message, 'error'); }
}

// Approving records the payout; send the USDC yourself first, then paste its tx hash.
async function processReferralWithdrawal(id, action, amount) {
    let body = { action };
    if (action === 'approve') {
        const hash = prompt(`Approve ${amount} USDC payout?\n\nSend the USDC first, then paste the payout transaction hash (optional):`);
        if (hash === null) return;
        body.payout_hash = hash.trim();
    } else {
        const note = prompt(`Reject this ${amount} withdrawal? The amount returns to the referrer's balance.\n\nReason (optional, visible to admins):`);
        if (note === null) return;
        body.note = note.trim();
    }
    try {
        await adminPost(`/api/admin/referral-withdrawals/${id}`, body);
        showToast(action === 'approve' ? 'Withdrawal approved' : 'Withdrawal rejected', 'success');
        fetchReferrals();
    } catch (e) { showToast(e.message, 'error'); }
}

async function fetchAuditLog() {
    const body = document.getElementById('audit-log-body');
    if (body) body.innerHTML = '<tr><td colspan="4" style="text-align: center; padding: 24px; color: var(--text-secondary);">Loading audit logs...</td></tr>';
    try {
        const res = await fetch(`${API_BASE}/api/admin/audit`, { headers: { 'Authorization': adminKey } });
        const data = scrub(await res.json());
        const logs = Array.isArray(data) ? data : (data.logs || data.data || []);
        currentAuditLogs = logs;
        renderAuditLogs(currentAuditLogs);
    } catch (e) {
        if (body) body.innerHTML = '<tr><td colspan="4" style="text-align: center; padding: 24px; color: #dc2626;">Failed to load audit log.</td></tr>';
    }
}

function renderAuditLogs(logs) {
    const body = document.getElementById('audit-log-body');
    const label = document.getElementById('audit-count-label');
    if (label) label.innerText = `Showing ${logs.length} security events`;
    if (!body) return;

    if (!logs || !logs.length) {
        body.innerHTML = '<tr><td colspan="4" style="text-align: center; padding: 24px; color: var(--text-secondary);">No audit events found.</td></tr>';
        return;
    }

    body.innerHTML = logs.map(log => {
        const action = log.action || 'EVENT';
        const tone = /BLOCK|FAIL|LOCKOUT|REJECT|DELETE|SPAM/.test(action) ? 'audit-bad' : /LOGIN|SETTINGS|UPDATED|MAIN_VELCRO/.test(action) ? 'audit-info' : 'audit-ok';
        const raw = typeof log.details === 'object' && log.details ? log.details : null;
        const detailsStr = raw ? JSON.stringify(raw) : String(log.details || '');
        // "key: value" pairs, leaving out empties and the IP (it has its own column).
        const pairs = raw ? Object.entries(raw)
            .filter(([k, v]) => k !== 'ip' && v !== null && v !== '' && !(typeof v === 'object' && !Object.keys(v).length))
            .map(([k, v]) => `<span class="kv"><b>${escapeHtml(k.replace(/_/g, ' '))}</b> ${escapeHtml(typeof v === 'object' ? JSON.stringify(v) : String(v))}</span>`)
            .join('') : escapeHtml(detailsStr);

        return `
            <tr>
                <td data-label="When" class="nowrap-cell">${fmtDateTime(log.created_at || log.timestamp)}</td>
                <td data-label="Event"><span class="audit-badge ${tone}">${escapeHtml(auditActionLabel(action, log))}</span></td>
                <td data-label="IP" style="font-family: monospace; font-size: 12px;">${escapeHtml(log.ip || '—')}</td>
                <td data-label="Details" class="audit-details" title="${escapeAttr(detailsStr)}">${pairs || '<span class="muted-note">—</span>'}</td>
            </tr>
        `;
    }).join('');
}

function filterAuditLogs() {
    const query = (document.getElementById('audit-search-input')?.value || '').trim().toLowerCase();
    if (!query) {
        renderAuditLogs(currentAuditLogs);
        return;
    }
    const filtered = currentAuditLogs.filter(l => {
        const action = (l.action || '').toLowerCase();
        const ip = (l.ip || '').toLowerCase();
        const details = (typeof l.details === 'object' ? JSON.stringify(l.details) : String(l.details || '')).toLowerCase();
        return action.includes(query) || ip.includes(query) || details.includes(query);
    });
    renderAuditLogs(filtered);
}

function exportTransactionsCSV() {
    try {
        const status = (document.getElementById('filter-status')?.value || '').trim();
        const type = (document.getElementById('filter-type')?.value || '').trim();
        const url = `${API_BASE}/api/admin/transactions/export?status=${encodeURIComponent(status)}&type=${encodeURIComponent(type)}`;
        showToast('Exporting transactions to CSV...', 'info');
        // The login goes in the Authorization header, never the URL (URLs end up in server logs).
        fetch(url, { headers: { 'Authorization': adminKey } }).then(async res => {
            if (!res.ok) throw new Error('Export failed (' + res.status + ')');
            const a = document.createElement('a');
            a.href = URL.createObjectURL(await res.blob());
            a.download = 'velcro-orders-' + new Date().toISOString().slice(0, 10) + '.csv';
            document.body.appendChild(a); a.click(); a.remove();
            setTimeout(() => URL.revokeObjectURL(a.href), 10000);
        }).catch(err => showToast(err.message, 'error'));
    } catch (e) {
        if (!currentTxs || !currentTxs.length) {
            showToast('No transactions to export', 'warning');
            return;
        }
        const headers = ['Reference', 'User Email/Wallet', 'Type', 'Channel', 'Amount', 'Currency', 'Destination Amount', 'Rate', 'Status', 'Created At'];
        const rows = currentTxs.map(t => [
            `"${t.reference || ''}"`,
            `"${t.email || t.wallet_address || ''}"`,
            `"${t.type || ''}"`,
            `"${isPajTx(t) ? 'PAJ' : 'Switch'}"`,
            safeNum(t.amount),
            `"${txFiatCurrency(t)}"`,
            safeNum(t.destination_amount),
            safeNum(t.rate),
            `"${t.status || ''}"`,
            `"${t.created_at || ''}"`
        ]);
        const csvContent = 'data:text/csv;charset=utf-8,' + [headers.join(','), ...rows.map(e => e.join(','))].join('\n');
        const encodedUri = encodeURI(csvContent);
        const link = document.createElement('a');
        link.setAttribute('href', encodedUri);
        link.setAttribute('download', `velcro_transactions_${new Date().toISOString().slice(0, 10)}.csv`);
        document.body.appendChild(link);
        link.click();
        document.body.removeChild(link);
        showToast('Transactions exported to CSV', 'success');
    }
}

async function saveTelegramSettings() {
    const token = (document.getElementById('telegram-bot-token')?.value || '').trim();
    const chatId = (document.getElementById('telegram-chat-id')?.value || '').trim();
    const enabled = document.getElementById('telegram-alerts-toggle')?.checked || false;
    const msgEl = document.getElementById('telegram-message');
    try {
        const res = await fetch(`${API_BASE}/api/admin/settings`, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Authorization': adminKey },
            body: JSON.stringify({
                telegram_bot_token: token,
                telegram_chat_id: chatId,
                telegram_alerts_enabled: enabled
            })
        });
        const data = await res.json();
        if (data.success) {
            if (msgEl) {
                msgEl.innerText = 'Telegram settings saved successfully!';
                msgEl.style.background = '#ecfdf5'; msgEl.style.color = '#065f46';
                msgEl.classList.remove('hidden');
            }
            showToast('Telegram settings saved', 'success');
        } else {
            if (msgEl) {
                msgEl.innerText = data.error || 'Failed to save';
                msgEl.style.background = '#fef2f2'; msgEl.style.color = '#991b1b';
                msgEl.classList.remove('hidden');
            }
        }
    } catch (e) {
        if (msgEl) {
            msgEl.innerText = 'Error: ' + e.message;
            msgEl.style.background = '#fef2f2'; msgEl.style.color = '#991b1b';
            msgEl.classList.remove('hidden');
        }
    }
}

async function testTelegramAlert() {
    const token = (document.getElementById('telegram-bot-token')?.value || '').trim();
    const chatId = (document.getElementById('telegram-chat-id')?.value || '').trim();
    const msgEl = document.getElementById('telegram-message');
    if (msgEl) {
        msgEl.innerText = 'Sending test alert...';
        msgEl.style.background = '#eff6ff'; msgEl.style.color = '#1e40af';
        msgEl.classList.remove('hidden');
    }
    try {
        const res = await fetch(`${API_BASE}/api/admin/telegram/test`, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Authorization': adminKey },
            body: JSON.stringify({ telegram_bot_token: token, telegram_chat_id: chatId })
        });
        const data = await res.json();
        if (data.success) {
            if (msgEl) {
                msgEl.innerText = '✅ Test alert delivered! Check your Telegram.';
                msgEl.style.background = '#ecfdf5'; msgEl.style.color = '#065f46';
            }
            showToast('Test alert sent to Telegram!', 'success');
        } else {
            if (msgEl) {
                msgEl.innerText = '❌ Failed: ' + (data.error || 'Check Bot Token and Chat ID');
                msgEl.style.background = '#fef2f2'; msgEl.style.color = '#991b1b';
            }
        }
    } catch (e) {
        if (msgEl) {
            msgEl.innerText = '❌ Error: ' + e.message;
            msgEl.style.background = '#fef2f2'; msgEl.style.color = '#991b1b';
        }
    }
}

function exportUsersCSV() {
    if (!currentUsers || !currentUsers.length) {
        showToast('No users to export', 'warning');
        return;
    }
    const headers = ['User Email', 'Primary Address', 'All Addresses Used', 'Address Count', 'First Seen', 'Total Volume (USD)', 'Total Volume (NGN)', 'Total TX Count'];
    const rows = currentUsers.map(u => {
        const volUSD = safeNum(u.total_volume_usd !== undefined ? u.total_volume_usd : u.total_volume);
        const volNGN = safeNum(u.total_volume_ngn) || (volUSD * 1500);
        const email = u.email || (u.id && u.id.includes('@') ? u.id : '');
        const wallets = (Array.isArray(u.wallets) && u.wallets.length) ? u.wallets : (u.wallet_address ? [u.wallet_address] : []);
        const primaryWallet = wallets[0] || u.wallet_address || '';
        const allWallets = wallets.join('; ');
        return [
            `"${(email || '').replace(/"/g, '""')}"`,
            `"${(primaryWallet || '').replace(/"/g, '""')}"`,
            `"${allWallets.replace(/"/g, '""')}"`,
            wallets.length,
            `"${u.created_at || ''}"`,
            volUSD.toFixed(2),
            volNGN.toFixed(2),
            safeNum(u.tx_count)
        ];
    });

    const csvContent = 'data:text/csv;charset=utf-8,' + [headers.join(','), ...rows.map(e => e.join(','))].join('\n');
    const encodedUri = encodeURI(csvContent);
    const link = document.createElement('a');
    link.setAttribute('href', encodedUri);
    link.setAttribute('download', `velcro_users_${new Date().toISOString().slice(0, 10)}.csv`);
    document.body.appendChild(link);
    link.click();
    document.body.removeChild(link);
    showToast('Users exported to CSV', 'success');
}

function setFilterPreset(preset) {
    const fromEl = document.getElementById('filter-date-from');
    const toEl = document.getElementById('filter-date-to');
    const today = new Date();
    toEl.value = today.toISOString().slice(0, 10);

    if (preset === 'today') {
        fromEl.value = today.toISOString().slice(0, 10);
    } else if (preset === '7days') {
        const past = new Date(today);
        past.setDate(past.getDate() - 7);
        fromEl.value = past.toISOString().slice(0, 10);
    } else if (preset === '30days') {
        const past = new Date(today);
        past.setDate(past.getDate() - 30);
        fromEl.value = past.toISOString().slice(0, 10);
    }
    applyFilters();
}

function escapeAttr(str) {
    if (!str) return '';
    return String(str).replace(/"/g, '&quot;').replace(/'/g, '&#039;');
}

// Audit rows whose plain name needs a little help. HostFi notices say whose they are (one HostFi account, two products).
function auditActionLabel(action, log) {
    if (action === 'HOSTFI_WEBHOOK_MAIN_VELCRO') return 'HostFi webhook · Main Velcro';
    if (action === 'HOSTFI_WEBHOOK') {
        let product = '';
        try { product = (typeof log.details === 'string' ? JSON.parse(log.details) : (log.details || {})).product || ''; } catch (e) {}
        return product ? `HostFi webhook · ${product}` : 'HostFi webhook';
    }
    return statusLabel(action);
}

function statusLabel(status) {
    const s = String(status || '').replace(/_/g, ' ').toLowerCase();
    return s.charAt(0).toUpperCase() + s.slice(1);
}

function escapeHtml(str) {
    if (!str) return '';
    return String(str).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
}

// Customer data (emails, wallets, names, references, user agents) is rendered through
// innerHTML and inline onclick='...' all over this page. Entity-escaping doesn't protect
// the onclick JS strings, so strip the characters that can break out, once, at load time.
// ponytail: also mangles legit values like O'Brien; per-sink escaping if that matters.
function scrub(v) {
    if (typeof v === 'string') {
        // Some endpoints return beneficiary/meta as JSON text; scrub inside it, keep it valid JSON.
        if (/^\s*[\[{]/.test(v)) {
            try { return JSON.stringify(scrub(JSON.parse(v))); } catch (e) {}
        }
        return v.replace(/[<>"'`\\]/g, '');
    }
    if (Array.isArray(v)) return v.map(scrub);
    if (v && typeof v === 'object') {
        const out = {};
        for (const k in v) out[k] = scrub(v[k]);
        return out;
    }
    return v;
}

// Phones: everything but search folds away, so the orders are on the first screen.
function toggleTxFilters() {
    const box = document.getElementById('tx-filters');
    const open = box.classList.toggle('is-open');
    updateFiltersToggle(open);
}

function updateFiltersToggle(open) {
    const btn = document.getElementById('filters-toggle');
    if (!btn) return;
    const active = ['filter-type', 'filter-status', 'filter-channel', 'filter-origin', 'filter-date-from', 'filter-date-to']
        .filter(id => document.getElementById(id)?.value).length;
    btn.setAttribute('aria-expanded', String(open));
    btn.textContent = (open ? 'Fewer filters' : 'More filters') + (active ? ` (${active} on)` : '');
}

function switchSection(id) {
    window.scrollTo(0, 0);
    document.querySelectorAll('#phone-tabs button[data-tab]').forEach(b => b.classList.toggle('is-on', b.dataset.tab === (id === 'user-detail' ? 'users' : id)));
    document.querySelectorAll('.view-content').forEach(v => v.classList.remove('active'));
    const targetSection = document.getElementById(`section-${id}`);
    if (targetSection) targetSection.classList.add('active');
    document.querySelectorAll('nav li').forEach(l => l.classList.remove('active'));
    const navId = id === 'user-detail' ? 'users' : id;
    if (document.getElementById(`nav-${navId}`)) {
        document.getElementById(`nav-${navId}`).classList.add('active');
    }
    if (id === 'audit') {
        fetchAuditLog();
    }
    if (id === 'referrals') {
        fetchReferrals();
    }
    if (id === 'hostfi') {
        fetchHostfi();
    }
    if (id === 'coins') {
        fetchRoutes();
        fetchCountrySettings();
    }
    if (id === 'merchants') {
        fetchMerchants();
    }
    if (id === 'email') {
        fetchCampaigns();
        if (typeof fetchEmailSeries === 'function') fetchEmailSeries();
    }
    if (id === 'settings') {
        showSettingsTab(savedSettingsTab());
        fetchPayLinksAdmin();
        fetchDedicatedAdmin();
    }
    if (id === 'refunds' && typeof fetchRefunds === 'function') {
        fetchRefunds();
    }
    if (id === 'switch' && typeof fetchSwitchTools === 'function') {
        fetchSwitchTools();
    }
    if (window.lucide) lucide.createIcons();
    closeSidebar();
}

// ─── Settings tabs ───
// One group at a time; the last tab opened is remembered in this browser.

const SETTINGS_TABS = ['fees', 'products', 'alerts', 'providers', 'security', 'repairs'];

function savedSettingsTab() {
    try {
        return localStorage.getItem('velcro_admin_settings_tab') || 'fees';
    } catch (e) {
        return 'fees';
    }
}

function showSettingsTab(name) {
    if (!SETTINGS_TABS.includes(name)) name = 'fees';
    document.querySelectorAll('.set-tab').forEach(b => {
        const on = b.dataset.setTab === name;
        b.classList.toggle('is-active', on);
        b.setAttribute('aria-selected', on ? 'true' : 'false');
    });
    document.querySelectorAll('.set-panel').forEach(p => p.classList.toggle('is-active', p.dataset.setPanel === name));
    try { localStorage.setItem('velcro_admin_settings_tab', name); } catch (e) { /* private mode */ }
    if (window.lucide) lucide.createIcons();
}

// Opens Settings on a given tab, e.g. from a link on another page.
function openSettingsTab(name) {
    try { localStorage.setItem('velcro_admin_settings_tab', name); } catch (e) { /* private mode */ }
    switchSection('settings');
}

// ─── Payment links (Settings) ───
// A Switch static address per link (Solana) that pays out to the owner's bank. Off: customers see "Coming soon".

async function fetchPayLinksAdmin() {
    const list = document.getElementById('paylinks-admin-list');
    try {
        const res = await fetch(`${API_BASE}/api/admin/payment-links`, { headers: { 'Authorization': adminKey } });
        const data = scrub(await res.json());
        if (!res.ok) throw new Error(data.error || 'Could not load payment links');
        renderPayLinksAdmin(data);
    } catch (e) {
        if (list) list.innerHTML = `<p style="color: var(--text-secondary);">${e.message}</p>`;
    }
}

function renderPayLinksAdmin(data) {
    const toggle = document.getElementById('paylinks-admin-toggle');
    if (toggle) toggle.checked = !!data.enabled;
    const sub = document.getElementById('paylinks-admin-sub');
    if (sub) sub.innerText = data.enabled ? 'On: customers can create payment links.' : 'Off: customers see "Coming soon". Links already made keep paying out.';
    const list = document.getElementById('paylinks-admin-list');
    if (!list) return;
    const links = data.links || [];
    const pill = s => `<span class="status-pill ${s === 'ACTIVE' ? 'completed' : s === 'RETIRED' ? 'cancelled' : 'pending'}">${s === 'SETTING_UP' ? 'Setting up' : s === 'ACTIVE' ? 'Active' : 'Retired'}</span>`;
    list.innerHTML = links.length ? `
        <table>
            <thead><tr><th>Link</th><th>Owner</th><th>Coin</th><th>Pays to</th><th>Received</th><th>Status</th><th>Created</th></tr></thead>
            <tbody>${links.map(l => `
                <tr>
                    <td data-label="Link"><b>${escapeHtml(l.slug)}</b><div style="font-size: 11px; color: var(--text-secondary);">${escapeHtml(l.display_name)}</div></td>
                    <td data-label="Owner">${escapeHtml(l.email)}</td>
                    <td data-label="Coin">${l.symbol} on ${l.network}${l.address_any ? `<div style="font-size: 11px; color: var(--text-secondary); font-family: monospace; word-break: break-all;">${l.address_any}</div><button type="button" class="set-mini-btn" style="margin-top: 6px;" onclick="adminConfirmDeposit('payment-links', '${l.slug}', this)">Confirm a deposit</button>` : ''}</td>
                    <td data-label="Pays to">${escapeHtml(l.bank_name)} ••••${escapeHtml(l.account_last4)}<div style="font-size: 11px; color: var(--text-secondary);">${escapeHtml(l.account_name)}</div></td>
                    <td data-label="Received">${l.paid_count ? `₦${Number(l.paid_total || 0).toLocaleString('en-NG', { maximumFractionDigits: 2 })}<div style="font-size: 11px; color: var(--text-secondary);">${l.paid_count} payment${l.paid_count === 1 ? '' : 's'}</div>` : '—'}</td>
                    <td data-label="Status">${pill(l.status)}</td>
                    <td data-label="Created">${fmtDateTime(l.created_at)}</td>
                </tr>`).join('')}
            </tbody>
        </table>` : '<p style="color: var(--text-secondary);">No payment links yet.</p>';
}

async function setPayLinksEnabled(input) {
    const on = input.checked;
    if (on && !confirm('Turn payment links on for customers?\n\nCustomers with a verified email can then create links that pay out to their bank.')) {
        input.checked = false;
        return;
    }
    input.disabled = true;
    try {
        await adminPost('/api/admin/payment-links/settings', { enabled: on });
        showToast(on ? 'Payment links are on' : 'Payment links are off', 'success');
        fetchPayLinksAdmin();
    } catch (e) {
        input.checked = !on;
        showToast(e.message, 'error');
    } finally {
        input.disabled = false;
    }
}

// ─── Dedicated addresses (Settings) ───
// Permanent USDT/USDC addresses, each tied for good to a customer's bank account. Off: customers see "Soon".

async function fetchDedicatedAdmin() {
    const list = document.getElementById('dedicated-admin-list');
    try {
        const res = await fetch(`${API_BASE}/api/admin/dedicated-addresses`, { headers: { 'Authorization': adminKey } });
        const data = scrub(await res.json());
        if (!res.ok) throw new Error(data.error || 'Could not load dedicated addresses');
        renderDedicatedAdmin(data);
    } catch (e) {
        if (list) list.innerHTML = `<p style="color: var(--text-secondary);">${e.message}</p>`;
    }
}

function renderDedicatedAdmin(data) {
    const toggle = document.getElementById('dedicated-admin-toggle');
    if (toggle) toggle.checked = !!data.enabled;
    const sub = document.getElementById('dedicated-admin-sub');
    if (sub) sub.innerText = data.enabled ? 'On: customers can create dedicated addresses.' : 'Off: customers see "Soon". Addresses already made keep paying out.';
    const hidden = document.getElementById('dedicated-admin-hidden');
    if (hidden) {
        const nets = data.hidden_networks || [];
        hidden.innerHTML = nets.length
            ? `<span>Hidden because Switch gave a new address each time: <b>${nets.join(', ')}</b>.</span><button type="button" class="set-mini-btn" onclick="retryDedicatedNetworks(this)">Offer them again</button>`
            : '';
        hidden.style.display = nets.length ? '' : 'none';
    }
    const list = document.getElementById('dedicated-admin-list');
    if (!list) return;
    const rows = data.addresses || [];
    list.innerHTML = rows.length ? `
        <table>
            <thead><tr><th>Address</th><th>Owner</th><th>Pays to</th><th>Received</th><th>Created</th></tr></thead>
            <tbody>${rows.map(a => `
                <tr>
                    <td data-label="Address"><b>${a.symbol} on ${a.network}</b>${a.label ? ` · ${escapeHtml(a.label)}` : ''}<div style="font-size: 11px; color: var(--text-secondary); font-family: monospace; word-break: break-all;">${a.address}</div><button type="button" class="set-mini-btn" style="margin-top: 6px;" onclick="adminConfirmDeposit('dedicated-addresses', '${a.id}', this)">Confirm a deposit</button></td>
                    <td data-label="Owner">${escapeHtml(a.email)}</td>
                    <td data-label="Pays to">${escapeHtml(a.bank_name)} ••••${escapeHtml(a.account_last4)}<div style="font-size: 11px; color: var(--text-secondary);">${escapeHtml(a.account_name)}</div></td>
                    <td data-label="Received">${a.paid_count ? `₦${Number(a.paid_total || 0).toLocaleString('en-NG', { maximumFractionDigits: 2 })}<div style="font-size: 11px; color: var(--text-secondary);">${a.paid_count} payment${a.paid_count === 1 ? '' : 's'}</div>` : '—'}</td>
                    <td data-label="Created">${fmtDateTime(a.created_at)}</td>
                </tr>`).join('')}
            </tbody>
        </table>` : '<p style="color: var(--text-secondary);">No dedicated addresses yet.</p>';
}

async function setDedicatedEnabled(input) {
    const on = input.checked;
    if (on && !confirm('Turn dedicated addresses on for customers?\n\nCustomers with a verified email can then create permanent addresses that pay out to their bank.')) {
        input.checked = false;
        return;
    }
    input.disabled = true;
    try {
        await adminPost('/api/admin/dedicated-addresses/settings', { enabled: on });
        showToast(on ? 'Dedicated addresses are on' : 'Dedicated addresses are off', 'success');
        fetchDedicatedAdmin();
    } catch (e) {
        input.checked = !on;
        showToast(e.message, 'error');
    } finally {
        input.disabled = false;
    }
}

// A deposit Switch didn't credit on its own (a permanent address with no open payment): paste its hash.
async function adminConfirmDeposit(kind, key, btn) {
    const hash = (prompt('Transaction hash or explorer link of the deposit:') || '').trim();
    if (!hash) return;
    btn.disabled = true;
    try {
        const res = await adminPost(`/api/admin/${kind}/${encodeURIComponent(key)}/confirm`, { hash });
        showToast(res.message || 'Sent to Switch', 'success');
        if (kind === 'dedicated-addresses') fetchDedicatedAdmin(); else fetchPayLinksAdmin();
    } catch (e) {
        showToast(e.message, 'error');
    } finally {
        btn.disabled = false;
    }
}

async function retryDedicatedNetworks(btn) {
    btn.disabled = true;
    try {
        await adminPost('/api/admin/dedicated-addresses/settings', { retry_networks: true });
        showToast('Hidden networks are offered again. Each is checked on its next new address.', 'success');
        fetchDedicatedAdmin();
    } catch (e) {
        showToast(e.message, 'error');
        btn.disabled = false;
    }
}

async function refreshTransactionStatus() {
    if (!currentModalTx) return;
    const btn = document.getElementById('modal-refresh-btn');
    const originalText = btn.innerText;
    btn.innerText = 'Refreshing...';
    btn.disabled = true;
    try {
        const res = await fetch(`${API_BASE}/api/admin/refresh-status/${currentModalTx.reference}`, {
            method: 'POST',
            headers: { 'Authorization': adminKey }
        });
        const data = await res.json();
        if (data.success) {
            if (data.transaction) {
                data.transaction = scrub(data.transaction);
                const idx = currentTxs.findIndex(t => t.reference === currentModalTx.reference);
                if (idx !== -1) currentTxs[idx] = data.transaction;
                currentModalTx = data.transaction;
            }
            document.getElementById('modal-status').innerText = statusLabel(data.status);
            document.getElementById('modal-status').className = `status-pill ${data.status.toLowerCase()}`;
            if (data.previousStatus && data.status !== data.previousStatus) {
                showToast(`Status changed: ${statusLabel(data.previousStatus)} → ${statusLabel(data.status)}`, 'success');
                await fetchData();
                if (currentModalTx) viewTransaction(currentModalTx.reference);
            } else {
                showToast(`Checked the provider: still ${statusLabel(data.status).toLowerCase()}`, 'info');
            }
        } else {
            showToast(data.error || 'Refresh failed', 'error');
        }
    } catch (e) {
        showToast('Error: ' + e.message, 'error');
    } finally {
        btn.innerText = originalText;
        btn.disabled = false;
    }
}

// ─── API Tools & Compliance Hub Logic ───

function copyElementText(elId) {
    const el = document.getElementById(elId);
    if (!el) return;
    const text = (el.innerText || el.textContent || '').trim();
    if (!text || text === '-' || text === 'Not provided') return;
    if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(text).then(() => showToast('Copied to clipboard!', 'success'));
    } else {
        const t = document.createElement('textarea');
        t.value = text;
        document.body.appendChild(t);
        t.select();
        document.execCommand('copy');
        document.body.removeChild(t);
        showToast('Copied to clipboard!', 'success');
    }
}

function openAmlForWallet() {
    const wallet = document.getElementById('modal-wallet-address').innerText.trim();
    if (!wallet || wallet === '-' || wallet === 'Not provided') {
        showToast('No wallet address recorded for this transaction', 'warning');
        return;
    }
    closeTxModal();
    switchSection('api-tools');
    switchApiTool('aml');
    const rad = document.querySelector('input[name="aml_type"][value="CRYPTO_WALLET"]');
    if (rad) rad.checked = true;
    toggleAmlFields();
    document.getElementById('aml-wallet-input').value = wallet;
    runAmlLookup();
}

function switchApiTool(toolId) {
    document.querySelectorAll('.api-tab').forEach(b => {
        b.classList.remove('active');
        b.style.background = 'var(--card-bg)';
        b.style.color = 'var(--text-main)';
    });
    document.querySelectorAll('.api-tool-panel').forEach(p => p.style.display = 'none');

    const activeTab = document.getElementById(`tab-tool-${toolId}`);
    if (activeTab) {
        activeTab.classList.add('active');
        activeTab.style.background = 'var(--velcro-navy)';
        activeTab.style.color = '#fff';
    }
    const activePanel = document.getElementById(`tool-view-${toolId}`);
    if (activePanel) {
        activePanel.style.display = 'block';
    }
    if (window.lucide) lucide.createIcons();
}

function toggleAmlFields() {
    const checkedRad = document.querySelector('input[name="aml_type"]:checked');
    const type = checkedRad ? checkedRad.value : 'CRYPTO_WALLET';
    const walletWrap = document.getElementById('aml-field-wallet');
    const nameWrap = document.getElementById('aml-field-name');
    const countryWrap = document.getElementById('aml-field-country');
    const extraWrap = document.getElementById('aml-field-extra');
    const extraLabel = document.getElementById('aml-extra-label');
    const extraInput = document.getElementById('aml-extra-input');

    if (type === 'CRYPTO_WALLET') {
        walletWrap.style.display = 'block';
        nameWrap.style.display = 'none';
        countryWrap.style.display = 'none';
        extraWrap.style.display = 'none';
    } else if (type === 'INDIVIDUAL') {
        walletWrap.style.display = 'none';
        nameWrap.style.display = 'block';
        countryWrap.style.display = 'block';
        extraWrap.style.display = 'block';
        extraLabel.innerText = 'DATE OF BIRTH (YYYY-MM-DD)';
        extraInput.placeholder = '1990-01-15';
    } else if (type === 'BUSINESS') {
        walletWrap.style.display = 'none';
        nameWrap.style.display = 'block';
        countryWrap.style.display = 'block';
        extraWrap.style.display = 'block';
        extraLabel.innerText = 'REGISTRATION NUMBER (RC/BN)';
        extraInput.placeholder = '12345678';
    }
}

async function runAmlLookup() {
    const btn = document.getElementById('btn-run-aml');
    const originalText = btn.innerHTML;
    const checkedRad = document.querySelector('input[name="aml_type"]:checked');
    const type = checkedRad ? checkedRad.value : 'CRYPTO_WALLET';

    const payload = { type };
    if (type === 'CRYPTO_WALLET') {
        const w = document.getElementById('aml-wallet-input').value.trim();
        if (!w) { showToast('Please enter a wallet address', 'warning'); return; }
        payload.wallet_address = w;
    } else if (type === 'INDIVIDUAL') {
        const name = document.getElementById('aml-name-input').value.trim();
        if (!name) { showToast('Please enter individual name', 'warning'); return; }
        payload.name = name;
        payload.country = document.getElementById('aml-country-input').value;
        const dob = document.getElementById('aml-extra-input').value.trim();
        if (dob) payload.date_of_birth = dob;
    } else if (type === 'BUSINESS') {
        const name = document.getElementById('aml-name-input').value.trim();
        if (!name) { showToast('Please enter business name', 'warning'); return; }
        payload.name = name;
        payload.country = document.getElementById('aml-country-input').value;
        const reg = document.getElementById('aml-extra-input').value.trim();
        if (reg) payload.registration_number = reg;
    }

    btn.innerHTML = 'Screening...';
    btn.disabled = true;

    try {
        const res = await fetch(`${API_BASE}/api/admin/tools/aml-lookup`, {
            method: 'POST',
            headers: { 'Authorization': adminKey, 'Content-Type': 'application/json' },
            body: JSON.stringify(payload)
        });
        const data = await res.json();

        if (!res.ok || (data.success === false && !data.data)) {
            showToast(data.error || 'AML Lookup failed', 'error');
            return;
        }

        document.getElementById('aml-result-empty').style.display = 'none';
        document.getElementById('aml-result-content').style.display = 'block';
        document.getElementById('aml-raw-json').textContent = JSON.stringify(data, null, 2);

        const d = data.data || data;
        const status = (d.status || 'REVIEW').toUpperCase();
        const badge = document.getElementById('aml-badge-status');
        badge.innerText = status;
        if (status === 'APPROVED') {
            badge.style.color = '#16a34a';
        } else if (status === 'REJECTED') {
            badge.style.color = '#dc2626';
        } else {
            badge.style.color = '#d97706';
        }

        const matches = (d.details && d.details.matches) ? d.details.matches : [];
        document.getElementById('aml-matches-count').innerText = `${matches.length} Match Flag(s)`;

        const listEl = document.getElementById('aml-matches-list');
        if (matches.length === 0) {
            listEl.innerHTML = '<div style="padding:10px; background:rgba(22,163,74,0.1); color:#16a34a; border-radius:8px; font-size:12px; font-weight:600;">✅ Clean: No sanctions or PEP matches found.</div>';
        } else {
            listEl.innerHTML = matches.map(m => `
                <div style="padding:10px; background:rgba(220,38,38,0.08); border:1px solid rgba(220,38,38,0.2); border-radius:8px; margin-bottom:8px; font-size:12px;">
                    <div style="display:flex; justify-content:space-between; font-weight:700; color:#dc2626;">
                        <span>${m.name || 'Identified Subject'}</span>
                        <span>${m.certainty || 0}% Certainty</span>
                    </div>
                    <div style="margin-top:4px; font-size:11px; color:var(--text-secondary);">
                        Flags: <b>${(m.flags || []).join(', ') || 'N/A'}</b>
                    </div>
                </div>
            `).join('');
        }
        showToast(`Screening complete: ${status}`, 'success');
    } catch (e) {
        showToast('Network error: ' + e.message, 'error');
    } finally {
        btn.innerHTML = originalText;
        btn.disabled = false;
        if (window.lucide) lucide.createIcons();
    }
}

function updateResolverProvider() {
    const provider = document.getElementById('resolve-provider').value;
    const countryWrap = document.getElementById('resolve-country-wrap');
    const bankLabel = document.getElementById('resolve-bank-label');
    const bankInput = document.getElementById('resolve-bank-code');

    if (provider === 'paj') {
        countryWrap.style.display = 'none';
        bankLabel.innerText = 'PAJ BANK ID';
        bankInput.placeholder = 'e.g. 044 or PAJ bank UUID';
    } else {
        countryWrap.style.display = 'block';
        bankLabel.innerText = 'BANK CODE / CBN CODE';
        bankInput.placeholder = 'e.g. 044 (Access), 058 (GTB), 057 (Zenith)';
    }
}

async function runAccountResolve() {
    const btn = document.getElementById('btn-run-resolve');
    const originalText = btn.innerHTML;
    const provider = document.getElementById('resolve-provider').value;
    const country = document.getElementById('resolve-country').value;
    const bankCode = document.getElementById('resolve-bank-code').value.trim();
    const accountNumber = document.getElementById('resolve-account-number').value.trim();

    if (!bankCode || !accountNumber) {
        showToast('Please enter both bank code and account number', 'warning');
        return;
    }

    btn.innerHTML = 'Resolving...';
    btn.disabled = true;

    try {
        const res = await fetch(`${API_BASE}/api/admin/tools/resolve-bank`, {
            method: 'POST',
            headers: { 'Authorization': adminKey, 'Content-Type': 'application/json' },
            body: JSON.stringify({ provider, country, bank_code: bankCode, account_number: accountNumber })
        });
        const data = await res.json();

        if (!res.ok || data.success === false) {
            showToast(data.error || data.message || 'Account resolution failed', 'error');
            return;
        }

        document.getElementById('resolve-result-empty').style.display = 'none';
        document.getElementById('resolve-result-content').style.display = 'block';
        document.getElementById('resolve-raw-json').textContent = JSON.stringify(data, null, 2);

        const d = data.data || data;
        const name = d.account_name || d.accountName || d.name || d.holder_name || (d.beneficiary && d.beneficiary.account_name) || 'Resolved';
        document.getElementById('resolve-res-name').innerText = name;
        document.getElementById('resolve-res-account').innerText = accountNumber;
        document.getElementById('resolve-res-bank').innerText = d.bank_name || d.bankName || bankCode;
        showToast('Account name resolved successfully!', 'success');
    } catch (e) {
        showToast('Network error: ' + e.message, 'error');
    } finally {
        btn.innerHTML = originalText;
        btn.disabled = false;
    }
}

async function runLiveStatusCheck() {
    const btn = document.getElementById('btn-run-status');
    const originalText = btn.innerHTML;
    const reference = document.getElementById('lookup-reference').value.trim();
    const provider = document.getElementById('lookup-provider').value;

    if (!reference) {
        showToast('Please enter a transaction reference', 'warning');
        return;
    }

    btn.innerHTML = 'Querying...';
    btn.disabled = true;

    try {
        const res = await fetch(`${API_BASE}/api/admin/tools/check-status`, {
            method: 'POST',
            headers: { 'Authorization': adminKey, 'Content-Type': 'application/json' },
            body: JSON.stringify({ reference, provider })
        });
        const data = await res.json();

        if (!res.ok || data.success === false) {
            showToast(data.error || data.message || 'Status check failed', 'error');
            return;
        }

        document.getElementById('status-result-empty').style.display = 'none';
        document.getElementById('status-result-content').style.display = 'block';
        document.getElementById('lookup-raw-json').textContent = JSON.stringify(data, null, 2);

        const d = data.data || data;
        const status = (d.status || d.state || 'UNKNOWN').toUpperCase();
        const badge = document.getElementById('lookup-res-badge');
        badge.innerText = status;
        badge.className = `status-pill ${status.toLowerCase()}`;
        document.getElementById('lookup-res-provider').innerText = data.provider ? data.provider.toUpperCase() : (reference.startsWith('paj_') ? 'PAJ' : 'SWITCH');
        document.getElementById('lookup-res-type').innerText = (d.type || d.transactionType || '-').toUpperCase();
        document.getElementById('lookup-res-hash').innerText = d.signature || d.hash || (d.meta && d.meta.hash) || 'None';
        showToast(`Live status: ${status}`, 'success');
    } catch (e) {
        showToast('Network error: ' + e.message, 'error');
    } finally {
        btn.innerHTML = originalText;
        btn.disabled = false;
    }
}

async function runQuoteFetch() {
    const btn = document.getElementById('btn-run-quote');
    const originalText = btn.innerHTML;
    const provider = document.getElementById('quote-provider').value;
    const direction = document.getElementById('quote-direction').value;
    const amount = parseFloat(document.getElementById('quote-amount').value) || 100;
    const asset = document.getElementById('quote-asset').value;
    const currency = document.getElementById('quote-currency').value;

    btn.innerHTML = 'Fetching...';
    btn.disabled = true;

    try {
        const res = await fetch(`${API_BASE}/api/admin/tools/quote`, {
            method: 'POST',
            headers: { 'Authorization': adminKey, 'Content-Type': 'application/json' },
            body: JSON.stringify({ provider, direction, amount, asset, currency })
        });
        const data = await res.json();

        if (!res.ok || data.success === false) {
            showToast(data.error || data.message || 'Quote query failed', 'error');
            return;
        }

        document.getElementById('quote-result-empty').style.display = 'none';
        document.getElementById('quote-result-content').style.display = 'block';
        document.getElementById('quote-raw-json').textContent = JSON.stringify(data, null, 2);

        const d = data.data || data;
        const rate = d.rate?.rate || d.rate || (d.onRampRate && d.onRampRate.rate) || (d.offRampRate && d.offRampRate.rate) || 0;
        document.getElementById('quote-res-rate').innerText = rate ? `1 USD / Token = ${Number(rate).toLocaleString()} ${currency}` : 'Calculated';
        document.getElementById('quote-res-src').innerText = `${amount} ${direction === 'ONRAMP' ? currency : asset}`;
        document.getElementById('quote-res-dst').innerText = d.destination?.amount ? `${Number(d.destination.amount).toLocaleString()} ${currency}` : (rate ? `${Number(amount * rate).toLocaleString()} ${currency}` : '-');
        showToast('Live rate fetched!', 'success');
    } catch (e) {
        showToast('Network error: ' + e.message, 'error');
    } finally {
        btn.innerHTML = originalText;
        btn.disabled = false;
    }
}

async function runFixWalletAddresses() {
    const btn = document.getElementById('btn-fix-wallets');
    const originalText = btn.innerHTML;
    btn.innerHTML = 'Running…';
    btn.disabled = true;

    try {
        const res = await fetch(`${API_BASE}/api/admin/tools/fix-wallet-addresses`, {
            method: 'POST',
            headers: { 'Authorization': adminKey }
        });
        const data = await res.json();
        if (data.success) {
            showToast(data.fixed ? `Filled in the wallet on ${data.fixed} orders` : 'No orders were missing a wallet', 'success');
            await fetchData();
        } else {
            showToast(data.error || 'Failed to sync wallet addresses', 'error');
        }
    } catch (e) {
        showToast('Network error: ' + e.message, 'error');
    } finally {
        btn.innerHTML = originalText;
        btn.disabled = false;
    }
}

function closeTxModal() { document.getElementById('tx-modal').style.display = 'none'; }
function toggleSidebar() { document.getElementById('main-sidebar').classList.toggle('active'); }
function closeSidebar() { document.getElementById('main-sidebar').classList.remove('active'); }
function logout() { localStorage.removeItem('velcro_admin_key'); location.reload(); }

document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape') {
        closeTxModal();
        closeSidebar();
    }
});

window.onload = () => {
    // Ensure icons render even before auth
    setTimeout(() => { if (window.lucide) lucide.createIcons(); }, 100);
    const overlay = document.getElementById('auth-overlay');
    if (adminKey) {
        if (overlay) overlay.style.display = 'none';
        fetchData();
        setInterval(fetchData, 60000);
    }
};


async function saveEmailSettings() {
    const host = (document.getElementById('smtp-host')?.value || '').trim();
    const port = parseInt(document.getElementById('smtp-port')?.value || '587', 10);
    const user = (document.getElementById('smtp-user')?.value || '').trim();
    const pass = (document.getElementById('smtp-pass')?.value || '');
    const from = (document.getElementById('smtp-from')?.value || '').trim();
    const mailhive = (document.getElementById('mailhive-api-key')?.value || '').trim();
    const msgEl = document.getElementById('email-settings-message');

    try {
        const body = {
            smtp_host: host,
            smtp_port: port,
            smtp_user: user,
            smtp_from: from,
            mailhive_api_key: mailhive,
        };
        if (pass && pass !== '••••••••') {
            body.smtp_pass = pass;
        }
        const res = await fetch(`${API_BASE}/api/admin/settings`, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Authorization': adminKey },
            body: JSON.stringify(body)
        });
        const data = await res.json();
        if (data.success) {
            if (msgEl) {
                msgEl.innerText = 'Email settings saved successfully!';
                msgEl.style.background = '#f0fdf4'; msgEl.style.color = '#15803d'; msgEl.style.border = '1px solid #bbf7d0';
                msgEl.classList.remove('hidden');
                setTimeout(() => msgEl.classList.add('hidden'), 4000);
            }
            showToast('Email settings saved', 'success');
        } else {
            throw new Error(data.error || 'Failed to save settings');
        }
    } catch (e) {
        if (msgEl) {
            msgEl.innerText = e.message;
            msgEl.style.background = '#fef2f2'; msgEl.style.color = '#b91c1c'; msgEl.style.border = '1px solid #fecaca';
            msgEl.classList.remove('hidden');
        }
        showToast(e.message, 'error');
    }
}

async function sendTestEmail() {
    const target = (document.getElementById('test-email-target')?.value || '').trim();
    const btn = document.getElementById('btn-test-email');
    const msgEl = document.getElementById('email-settings-message');

    if (!target) {
        showToast('Please enter an email address for the test', 'error');
        return;
    }

    if (btn) { btn.disabled = true; btn.innerText = 'Sending...'; }
    if (msgEl) {
        msgEl.innerText = 'Dispatching test email...';
        msgEl.style.background = '#eff6ff'; msgEl.style.color = '#1e40af'; msgEl.style.border = '1px solid #bfdbfe';
        msgEl.classList.remove('hidden');
    }

    try {
        const res = await fetch(`${API_BASE}/api/admin/email/test`, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Authorization': adminKey },
            body: JSON.stringify({
                email: target,
                smtp_host: (document.getElementById('smtp-host')?.value || '').trim(),
                smtp_port: parseInt(document.getElementById('smtp-port')?.value || '587', 10),
                smtp_user: (document.getElementById('smtp-user')?.value || '').trim(),
                smtp_pass: (document.getElementById('smtp-pass')?.value || ''),
                smtp_from: (document.getElementById('smtp-from')?.value || '').trim(),
                mailhive_api_key: (document.getElementById('mailhive-api-key')?.value || '').trim(),
            })
        });
        const data = await res.json();
        if (data.success) {
            if (msgEl) {
                msgEl.innerText = data.message || `Test email successfully delivered via ${data.transport || 'active transport'}! Check ${target}`;
                msgEl.style.background = '#f0fdf4'; msgEl.style.color = '#15803d'; msgEl.style.border = '1px solid #bbf7d0';
            }
            showToast('Test email delivered!', 'success');
        } else {
            throw new Error(data.error || 'Test email failed');
        }
    } catch (e) {
        if (msgEl) {
            msgEl.innerText = `Delivery Failed: ${e.message}`;
            msgEl.style.background = '#fef2f2'; msgEl.style.color = '#b91c1c'; msgEl.style.border = '1px solid #fecaca';
        }
        showToast(e.message, 'error');
    } finally {
        if (btn) { btn.disabled = false; btn.innerText = 'Send Test'; }
    }
}

// Reload / Tab Close Guard: Warn admin if unsaved campaign content exists
window.addEventListener('beforeunload', (e) => {
    const campBody = document.getElementById('campaign-body');
    const campSubject = document.getElementById('campaign-subject');
    if ((campBody && campBody.value.trim().length > 10) || (campSubject && campSubject.value.trim().length > 3)) {
        e.preventDefault();
        e.returnValue = '';
        return '';
    }
});
