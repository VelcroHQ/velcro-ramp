// Admin → Switch: stablecoin swaps, missed status updates (webhooks) and reconciliation.
// Draws into #section-switch; loaded after admin.js and uses its helpers (adminKey, adminPost, scrub, …).

let switchToolsDrawn = false;

function drawSwitchTools() {
    const box = document.getElementById('section-switch');
    if (!box || switchToolsDrawn) return;
    switchToolsDrawn = true;
    const today = new Date().toISOString().slice(0, 10);
    const weekAgo = new Date(Date.now() - 6 * 86400000).toISOString().slice(0, 10);
    box.innerHTML = `
        <header>
            <div class="header-title">
                <h1>Switch</h1>
                <p>Stablecoin swaps, status updates Switch couldn't deliver, and Switch's totals next to ours.</p>
            </div>
            <div class="header-actions">
                <button class="refresh-btn" onclick="fetchSwitchTools()" title="Refresh"><i data-lucide="rotate-cw"></i></button>
            </div>
        </header>

        <div class="hostfi-grid">
            <div class="table-card">
                <h3 style="font-size: 16px; margin-bottom: 4px;">Swaps</h3>
                <p style="font-size: 12px; color: var(--text-secondary); margin-bottom: 14px;">Customers swap one stablecoin for another (e.g. USDT on TRON for USDC on Base). Your platform fee applies and goes to your fee wallet on the sending chain, which is also where failed or late deposits are refunded.</p>
                <label class="cfg-toggle-card">
                    <div class="cfg-toggle-info">
                        <span class="cfg-toggle-title">Offer swaps</span>
                        <span class="cfg-toggle-sub" id="swap-admin-sub">Loading…</span>
                    </div>
                    <div class="cfg-switch-wrap">
                        <input type="checkbox" id="swap-admin-toggle" class="cfg-switch-input" onchange="setSwapsEnabled(this)">
                        <span class="cfg-switch-slider"></span>
                    </div>
                </label>
                <div class="hostfi-inputs" style="grid-template-columns: 1fr 1fr; margin-top: 14px;">
                    <div>
                        <label class="camp-label" for="swap-admin-min">Minimum (USD)</label>
                        <input type="number" id="swap-admin-min" step="1" min="1" style="margin-bottom: 0;">
                    </div>
                    <div>
                        <label class="camp-label" for="swap-admin-max">Maximum (USD)</label>
                        <input type="number" id="swap-admin-max" step="100" min="1" style="margin-bottom: 0;">
                    </div>
                </div>
                <button class="btn-secondary" onclick="saveSwapLimits()" style="width: 100%;">Save limits</button>
                <div id="swap-admin-access" style="display: none; font-size: 12px; line-height: 1.6; margin-top: 14px; padding: 10px 12px; border-radius: 10px; background: rgba(245, 158, 11, 0.1); color: var(--text-main);"></div>
                <div id="swap-admin-wallets" style="font-size: 12px; color: var(--text-secondary); margin-top: 14px;"></div>
                <div id="swap-admin-pairs" style="font-size: 12px; line-height: 1.6; color: var(--text-secondary); margin-top: 14px;"></div>
            </div>
            <div class="table-card">
                <h3 style="font-size: 16px; margin-bottom: 14px;">Swap totals</h3>
                <div class="sw-stats" id="swap-admin-totals"><p style="color: var(--text-secondary); font-size: 13px;">Loading…</p></div>
            </div>
        </div>

        <div class="table-card" style="margin-top: 20px;">
            <h3 style="margin-bottom: 4px; font-size: 16px;">Recent swaps <span id="swap-admin-attention" class="status-pill failed" style="display: none; margin-left: 6px;"></span></h3>
            <p style="font-size: 12px; color: var(--text-secondary); margin-bottom: 14px;">Newest first. "Check" asks Switch for the latest status.</p>
            <table>
                <thead><tr><th>Started</th><th>Customer</th><th>Sends</th><th>Gets</th><th>Status</th><th></th></tr></thead>
                <tbody id="swap-admin-body"><tr><td colspan="6" style="text-align: center; padding: 24px; color: var(--text-secondary);">Loading…</td></tr></tbody>
            </table>
        </div>

        <div class="table-card" style="margin-top: 20px;">
            <h3 style="margin-bottom: 4px; font-size: 16px;">Missed status updates</h3>
            <p style="font-size: 12px; color: var(--text-secondary); margin-bottom: 14px;">Each time a payment changes, Switch tells Velcro. When that message doesn't get through, the order can sit on the wrong status (like an order showing expired that was really paid). Rows in red are where Velcro's record disagrees with what Switch sent. "Resend" asks Switch to send it again and re-checks the order straight away.</p>
            <div class="sw-filters">
                <select id="sw-wh-status" onchange="fetchSwitchWebhooks()" aria-label="Which updates">
                    <option value="FAILED">Not delivered</option>
                    <option value="SUCCESSFUL">Delivered</option>
                    <option value="ALL">All</option>
                </select>
                <input type="search" id="sw-wh-search" placeholder="Search by reference" onkeydown="if (event.key === 'Enter') fetchSwitchWebhooks()">
                <button class="btn-secondary" onclick="fetchSwitchWebhooks()">Search</button>
            </div>
            <table>
                <thead><tr><th>When</th><th>Payment</th><th>Switch said</th><th>Velcro has</th><th>Delivery</th><th></th></tr></thead>
                <tbody id="sw-wh-body"><tr><td colspan="6" style="text-align: center; padding: 24px; color: var(--text-secondary);">Loading…</td></tr></tbody>
            </table>
        </div>

        <div class="table-card" style="margin-top: 20px;">
            <h3 style="margin-bottom: 4px; font-size: 16px;">Reconciliation</h3>
            <p style="font-size: 12px; color: var(--text-secondary); margin-bottom: 14px;">Switch's own totals for the dates next to Velcro's, then every payment whose status differs. Switch's totals also count payment links and dedicated addresses, which aren't Velcro orders.</p>
            <div class="sw-filters">
                <label class="sw-date">From <input type="date" id="sw-rec-start" value="${weekAgo}" max="${today}"></label>
                <label class="sw-date">To <input type="date" id="sw-rec-end" value="${today}" max="${today}"></label>
                <button class="btn-primary" id="sw-rec-btn" onclick="runSwitchReconcile()">Compare</button>
            </div>
            <div id="sw-rec-out"><p style="color: var(--text-secondary); font-size: 13px;">Choose dates and press Compare.</p></div>
        </div>

        <div class="table-card" style="margin-top: 20px;">
            <h3 style="margin-bottom: 4px; font-size: 16px;">Look up a deposit address</h3>
            <p style="font-size: 12px; color: var(--text-secondary); margin-bottom: 14px;">Paste any deposit address (a dedicated address, payment link or order) to see every payment Switch has on it next to what Velcro recorded and what the on-chain watcher saw. Use it when a customer says a deposit didn't arrive.</p>
            <div class="sw-filters">
                <input type="search" id="sw-addr-input" placeholder="Deposit address" autocomplete="off" spellcheck="false" onkeydown="if (event.key === 'Enter') lookupSwitchAddress()">
                <button class="btn-primary" id="sw-addr-btn" onclick="lookupSwitchAddress()">Look up</button>
            </div>
            <div id="sw-addr-out"></div>
        </div>`;
    if (window.lucide) lucide.createIcons();
}

function fetchSwitchTools() {
    drawSwitchTools();
    fetchSwapsAdmin();
    fetchSwitchWebhooks();
}

const swMoney = (n, d = 2) => Number(n || 0).toLocaleString('en-US', { minimumFractionDigits: d, maximumFractionDigits: d });
const swShort = s => { s = String(s || ''); return s.length > 14 ? `${s.slice(0, 6)}…${s.slice(-6)}` : s; };
const swPill = st => st ? `<span class="status-pill ${String(st).toLowerCase()}">${statusLabel(st)}</span>` : '<span style="color: var(--text-secondary);">—</span>';

async function swGet(path) {
    const res = await fetch(`${API_BASE}${path}`, { headers: { 'Authorization': adminKey } });
    const data = scrub(await res.json().catch(() => ({})));
    if (res.status === 401) { logout(); throw new Error('Your session ended. Sign in again.'); }
    if (!res.ok || data.success === false) throw new Error(data.error || data.message || `Request failed (${res.status})`);
    return data;
}

// ─── Swaps ───

async function fetchSwapsAdmin() {
    const body = document.getElementById('swap-admin-body');
    try {
        renderSwapsAdmin(await swGet('/api/admin/swaps'));
    } catch (e) {
        if (body) body.innerHTML = `<tr><td colspan="6" style="text-align: center; padding: 24px; color: var(--text-secondary);">${escapeHtml(e.message)}</td></tr>`;
    }
}

function renderSwapsAdmin(d) {
    const toggle = document.getElementById('swap-admin-toggle');
    if (toggle) toggle.checked = !!d.enabled;
    const sub = document.getElementById('swap-admin-sub');
    const access = d.switch_access || {};
    if (sub) sub.innerText = !d.enabled ? 'Off: the Swap tab is hidden from customers.'
        : access.state === 'closed' ? 'On, but customers see "Coming soon" until Switch enables swaps on your key (see below).'
        : `On: customers see a Swap tab. Fee ${d.fee_percent}% (your platform fee).`;
    const note = document.getElementById('swap-admin-access');
    if (note) {
        const when = access.checked_at ? fmtDateTime(access.checked_at) : 'not yet';
        note.style.display = access.state === 'closed' || access.state === 'unknown' ? 'block' : 'none';
        note.innerHTML = access.state === 'closed'
            ? `<b>Switch hasn't enabled swaps on your access key yet.</b> Switch said: <code>${escapeHtml(access.reason || 'not enabled')}</code>. `
              + `Customers see Swap as "Coming soon". We ask Switch again every ${Number(access.recheck_minutes || 30)} minutes, and swaps open by themselves once it says yes. Last asked: ${escapeHtml(when)}. `
              + `<button class="btn-view" onclick="checkSwapAccessAdmin(this)">Check now</button>`
            : `We haven't asked Switch yet whether your key can swap. <button class="btn-view" onclick="checkSwapAccessAdmin(this)">Check now</button>`;
    }
    const min = document.getElementById('swap-admin-min');
    const max = document.getElementById('swap-admin-max');
    if (min && document.activeElement !== min) min.value = d.min;
    if (max && document.activeElement !== max) max.value = d.max;
    const w = d.fee_wallets || {};
    const missing = ['evm', 'svm', 'tron'].filter(k => !w[k]);
    document.getElementById('swap-admin-wallets').innerHTML = `Fee and refund wallets: EVM <code>${escapeHtml(swShort(w.evm) || 'not set')}</code> · Solana <code>${escapeHtml(swShort(w.svm) || 'not set')}</code> · TRON <code>${escapeHtml(swShort(w.tron) || 'not set')}</code>`
        + (missing.length ? `<br><span style="color: var(--failed);">Coins sent on a chain without a wallet can't be swapped. Set DEVELOPER_RECIPIENT_${missing.map(m => m.toUpperCase()).join(' / _')} in php-backend/.env.</span>` : '');
    // Which pairs Switch will price. Customers are only offered the ones that work.
    const pairs = d.pairs || {};
    const pairsBox = document.getElementById('swap-admin-pairs');
    if (pairsBox) {
        const refused = pairs.refused || [];
        pairsBox.innerHTML = !pairs.total ? '' : `<b style="color: var(--text-main);">Pairs:</b> ${Number(pairs.working || 0)} of ${Number(pairs.total)} work`
            + (refused.length ? `, ${refused.length} refused by Switch` : '')
            + (pairs.unchecked ? `, ${Number(pairs.unchecked)} not checked yet (offered until then)` : '')
            + '. Customers only see pairs that work. We ask Switch again every few hours, so a fixed pair comes back by itself.'
            + (refused.length ? `<details style="margin-top: 6px;"><summary style="cursor: pointer; color: var(--text-main);">Pairs Switch refuses (send this list to Switch)</summary>`
                + `<ul style="margin: 6px 0 0; padding-left: 18px;">${refused.map(p => `<li>${escapeHtml(p.from)} → ${escapeHtml(p.to)}: <code>${escapeHtml(p.reason || 'no price')}</code></li>`).join('')}</ul></details>` : '');
    }
    const t = d.totals || {};
    document.getElementById('swap-admin-totals').innerHTML = `
        <div class="sw-stat"><span>Completed</span><b>${Number(t.completed || 0).toLocaleString()}</b></div>
        <div class="sw-stat"><span>Volume</span><b>$${swMoney(t.volume)}</b></div>
        <div class="sw-stat"><span>Fees earned</span><b>$${swMoney(t.fees, 2)}</b></div>
        <div class="sw-stat"><span>Need attention</span><b style="${t.attention ? 'color: var(--failed);' : ''}">${Number(t.attention || 0)}</b></div>`;
    const badge = document.getElementById('swap-admin-attention');
    if (badge) { badge.style.display = t.attention ? 'inline-block' : 'none'; badge.innerText = `${t.attention} need attention`; }
    const rows = d.swaps || [];
    document.getElementById('swap-admin-body').innerHTML = rows.length ? rows.map(s => `
        <tr>
            <td data-label="Started">${fmtDateTime(s.created_at)}</td>
            <td data-label="Customer">${escapeHtml(s.email)}<div style="font-size: 11px; color: var(--text-secondary); font-family: monospace;" title="${escapeHtml(s.reference)}">${escapeHtml(swShort(s.reference))}</div></td>
            <td data-label="Sends">${swMoney(s.amount, 2)} ${escapeHtml(s.from_label)}${s.deposit_address ? `<div style="font-size: 11px; color: var(--text-secondary); font-family: monospace;" title="${escapeHtml(s.deposit_address)}">to ${escapeHtml(swShort(s.deposit_address))}</div>` : ''}</td>
            <td data-label="Gets">${s.receive_amount != null ? swMoney(s.receive_amount, 2) + ' ' : ''}${escapeHtml(s.to_label)}<div style="font-size: 11px; color: var(--text-secondary); font-family: monospace;" title="${escapeHtml(s.wallet_address)}">to ${escapeHtml(swShort(s.wallet_address))}</div>${s.explorer_url ? `<a href="${escapeHtml(s.explorer_url)}" target="_blank" rel="noopener noreferrer" style="font-size: 11px;">Explorer</a>` : ''}</td>
            <td data-label="Status">${swPill(s.status)}${s.fee_developer ? `<div style="font-size: 11px; color: var(--text-secondary);">fee ${swMoney(s.fee_developer, 4)}</div>` : ''}</td>
            <td data-label="">${['COMPLETED', 'EXPIRED', 'CANCELLED'].includes(s.status) ? '' : `<button class="btn-view" onclick="checkSwapAdmin('${escapeHtml(s.reference)}', this)">Check</button>`}</td>
        </tr>`).join('') : '<tr><td colspan="6" style="text-align: center; padding: 24px; color: var(--text-secondary);">No swaps yet.</td></tr>';
}

async function setSwapsEnabled(input) {
    const on = input.checked;
    if (on && !confirm('Turn swaps on for customers?\n\nTest one small swap first: send a few dollars of USDT on TRON for USDC on Base and check the fee reaches your wallet.')) {
        input.checked = false;
        return;
    }
    input.disabled = true;
    try {
        await adminPost('/api/admin/swaps/settings', { enabled: on });
        showToast(on ? 'Swaps are on' : 'Swaps are off', 'success');
        fetchSwapsAdmin();
    } catch (e) {
        input.checked = !on;
        showToast(e.message, 'error');
    } finally {
        input.disabled = false;
    }
}

// Asks Switch now whether our key can swap (the cron also asks every 30 minutes while it can't).
async function checkSwapAccessAdmin(btn) {
    btn.disabled = true;
    btn.innerText = 'Checking…';
    try {
        const r = await adminPost('/api/admin/swaps/check-access', {});
        const state = r.switch_access?.state;
        showToast(state === 'open' ? 'Switch accepts swaps on your key: the Swap tab is live' : state === 'closed' ? "Switch still hasn't enabled swaps on your key" : "Switch didn't answer. Try again shortly", state === 'open' ? 'success' : 'info');
        fetchSwapsAdmin();
    } catch (e) {
        showToast(e.message, 'error');
        btn.disabled = false;
        btn.innerText = 'Check now';
    }
}

async function saveSwapLimits() {
    try {
        await adminPost('/api/admin/swaps/settings', {
            enabled: !!document.getElementById('swap-admin-toggle')?.checked,
            min: document.getElementById('swap-admin-min').value,
            max: document.getElementById('swap-admin-max').value,
        });
        showToast('Swap limits saved', 'success');
        fetchSwapsAdmin();
    } catch (e) {
        showToast(e.message, 'error');
    }
}

async function checkSwapAdmin(ref, btn) {
    btn.disabled = true;
    btn.innerText = 'Checking…';
    try {
        const r = await adminPost(`/api/admin/swaps/${encodeURIComponent(ref)}/refresh`, {});
        showToast(r.status === r.previousStatus ? `Still ${statusLabel(r.status).toLowerCase()}` : `Now ${statusLabel(r.status).toLowerCase()}`, 'info');
        fetchSwapsAdmin();
    } catch (e) {
        showToast(e.message, 'error');
        btn.disabled = false;
        btn.innerText = 'Check';
    }
}

// ─── Missed status updates ───

async function fetchSwitchWebhooks() {
    const body = document.getElementById('sw-wh-body');
    if (!body) return;
    const status = document.getElementById('sw-wh-status')?.value || 'FAILED';
    const search = (document.getElementById('sw-wh-search')?.value || '').trim();
    body.innerHTML = '<tr><td colspan="6" style="text-align: center; padding: 24px; color: var(--text-secondary);">Loading…</td></tr>';
    try {
        const d = await swGet(`/api/admin/switch/webhooks?status=${encodeURIComponent(status)}&search=${encodeURIComponent(search)}`);
        const items = d.items || [];
        body.innerHTML = items.length ? items.map(w => `
            <tr class="${w.out_of_sync ? 'sw-row-bad' : ''}">
                <td data-label="When">${fmtDateTime(w.created_at)}</td>
                <td data-label="Payment"><span style="font-family: monospace;" title="${escapeHtml(w.payment_reference)}">${escapeHtml(swShort(w.payment_reference) || '—')}</span><div style="font-size: 11px; color: var(--text-secondary);">${escapeHtml(w.type || '')}${w.our_kind ? ` · ${w.our_kind === 'swap' ? 'Swap' : `<a href="#" onclick="switchSection('transactions'); setTimeout(() => viewTransaction('${escapeHtml(w.payment_reference)}'), 300); return false;">Order</a>`}` : ' · not a Velcro order'}</div></td>
                <td data-label="Switch said">${swPill(w.sent_status)}</td>
                <td data-label="Velcro has">${swPill(w.our_status)}${w.out_of_sync ? '<div style="font-size: 11px; color: var(--failed);">Out of sync</div>' : ''}</td>
                <td data-label="Delivery">${w.delivery === 'SUCCESSFUL' ? 'Delivered' : 'Not delivered'}<div style="font-size: 11px; color: var(--text-secondary);">${w.http_status ? `HTTP ${escapeHtml(String(w.http_status))} · ` : ''}${w.retry_count} retr${w.retry_count === 1 ? 'y' : 'ies'}${w.error ? ` · ${escapeHtml(String(w.error).slice(0, 80))}` : ''}</div></td>
                <td data-label="">${/^[0-9a-f-]{36}$/i.test(w.payment_reference || '') ? `<button class="btn-view" onclick="resendSwitchWebhook('${escapeHtml(w.payment_reference)}', this)">Resend</button>` : ''}</td>
            </tr>`).join('') : `<tr><td colspan="6" style="text-align: center; padding: 24px; color: var(--text-secondary);">${status === 'FAILED' ? 'Every status update got through.' : 'Nothing found.'}</td></tr>`;
    } catch (e) {
        body.innerHTML = `<tr><td colspan="6" style="text-align: center; padding: 24px; color: var(--text-secondary);">${escapeHtml(e.message)}</td></tr>`;
    }
}

async function resendSwitchWebhook(ref, btn) {
    btn.disabled = true;
    btn.innerText = 'Resending…';
    try {
        const r = await adminPost('/api/admin/switch/webhooks/resend', { reference: ref });
        const now = r.our_status ? statusLabel(r.our_status).toLowerCase() : 'unknown';
        showToast(r.resent ? `Resent. Velcro now has it as ${now}.` : `Switch didn't resend it${r.error ? ` (${r.error})` : ''}, but Velcro re-checked: ${now}.`, r.resent ? 'success' : 'info');
        fetchSwitchWebhooks();
    } catch (e) {
        showToast(e.message, 'error');
        btn.disabled = false;
        btn.innerText = 'Resend';
    }
}

// ─── Address lookup ───

async function lookupSwitchAddress() {
    const input = document.getElementById('sw-addr-input');
    const out = document.getElementById('sw-addr-out');
    const btn = document.getElementById('sw-addr-btn');
    const address = (input.value || '').trim();
    if (!address) { input.focus(); return; }
    btn.disabled = true;
    out.innerHTML = '<p style="color: var(--text-secondary); font-size: 13px;">Asking Switch… this can take a few seconds.</p>';
    try {
        const d = await swGet(`/api/admin/switch/address?address=${encodeURIComponent(address)}`);
        const v = d.velcro || {};
        const money = (n, c) => n == null ? '—' : `${Number(n).toLocaleString('en-US', { maximumFractionDigits: 6 })}${c ? ' ' + escapeHtml(c) : ''}`;
        const payRows = list => list.map(p => `
            <tr>
                <td data-label="When">${fmtDateTime(p.created_at)}</td>
                <td data-label="Reference"><span style="font-family: monospace;" title="${escapeHtml(p.reference)}">${escapeHtml(swShort(p.reference))}</span></td>
                <td data-label="Status">${swPill(p.status)}</td>
                <td data-label="Expected">${money(p.expected, (p.asset || '').split(':')[1]?.toUpperCase())}</td>
                <td data-label="Received">${money(p.received)}</td>
                <td data-label="Paid out">${money(p.paid_out, p.paid_out_currency)}</td>
                <td data-label="Deposit hash"><span style="font-family: monospace;" title="${escapeHtml(p.hash)}">${escapeHtml(swShort(p.hash) || '—')}</span></td>
            </tr>`).join('');
        const table = (head, body, empty) => body ? `<table><thead><tr>${head.map(h => `<th>${h}</th>`).join('')}</tr></thead><tbody>${body}</tbody></table>` : `<p style="color: var(--text-secondary); font-size: 13px;">${empty}</p>`;
        const owner = (v.dedicated || []).map(r => `Dedicated address #${r.id} · ${escapeHtml(r.email)} · ${escapeHtml(r.bank_name || '')} ${escapeHtml(r.account_number || '')} · ${escapeHtml(r.asset)}`)
            .concat((v.payment_links || []).map(r => `Payment link ${escapeHtml(r.slug)} · ${escapeHtml(r.email)} · ${escapeHtml(r.bank_name || '')} ${escapeHtml(r.account_number || '')} · ${escapeHtml(r.status)}`))
            .concat((v.orders || []).map(r => `Order ${escapeHtml(swShort(r.reference))} · ${escapeHtml(r.type)} · ${escapeHtml(r.status)}`));
        const ours = (v.dedicated_payments || []).concat(v.payment_link_payments || []);
        out.innerHTML = `
            <p style="font-size: 13px; margin-bottom: 12px;"><b>On Velcro:</b> ${owner.length ? owner.join('<br>') : 'no dedicated address, payment link or order uses this address.'}</p>
            ${d.latest_error ? `<p class="modal-warning"><i data-lucide="alert-triangle"></i><span>Switch's latest-payment check failed: ${escapeHtml(d.latest_error)}</span></p>` : ''}
            ${d.history_error ? `<p class="modal-warning"><i data-lucide="alert-triangle"></i><span>Couldn't read Switch's payment list: ${escapeHtml(d.history_error)}</span></p>` : ''}
            <h4 style="font-size: 14px; margin: 14px 0 8px;">Switch's payments on this address (${(d.payments || []).length}, from ${Number(d.history_scanned || 0).toLocaleString()} checked)</h4>
            ${table(['When', 'Reference', 'Status', 'Expected', 'Received', 'Paid out', 'Deposit hash'], payRows(d.payments || []), "Switch's payment list has none on this address in the last 14 days.")}
            <h4 style="font-size: 14px; margin: 14px 0 8px;">Switch's latest payment (status by address)</h4>
            ${table(['When', 'Reference', 'Status', 'Expected', 'Received', 'Paid out', 'Deposit hash'], d.latest ? payRows([d.latest]) : '', 'Switch returned no payment for this address.')}
            <h4 style="font-size: 14px; margin: 14px 0 8px;">Payments Velcro recorded</h4>
            ${table(['When', 'Reference', 'Status', 'Amount', 'Paid out', 'Deposit hash'], ours.map(p => `
                <tr>
                    <td data-label="When">${fmtDateTime(p.created_at)}</td>
                    <td data-label="Reference"><span style="font-family: monospace;" title="${escapeHtml(p.switch_reference)}">${escapeHtml(swShort(p.switch_reference))}</span></td>
                    <td data-label="Status">${swPill(p.status)}</td>
                    <td data-label="Amount">${money(p.amount, (p.asset || '').split(':')[1]?.toUpperCase())}</td>
                    <td data-label="Paid out">${money(p.fiat_amount, p.fiat_currency)}</td>
                    <td data-label="Deposit hash"><span style="font-family: monospace;" title="${escapeHtml(p.tx_hash)}">${escapeHtml(swShort(p.tx_hash) || '—')}</span></td>
                </tr>`).join(''), 'None.')}
            <h4 style="font-size: 14px; margin: 14px 0 8px;">Transfers the on-chain watcher saw</h4>
            ${table(['Sent', 'Hash', 'Amount', 'State', 'Note'], (v.chain_deposits || []).map(c => `
                <tr>
                    <td data-label="Sent">${fmtDateTime(c.sent_at)}</td>
                    <td data-label="Hash"><span style="font-family: monospace;" title="${escapeHtml(c.tx_hash)}">${escapeHtml(swShort(c.tx_hash))}</span></td>
                    <td data-label="Amount">${money(c.amount, (c.asset || '').split(':')[1]?.toUpperCase())}</td>
                    <td data-label="State">${escapeHtml(c.state)}${c.attempts ? ` · ${c.attempts} tries` : ''}</td>
                    <td data-label="Note">${escapeHtml(c.last_error || '')}</td>
                </tr>`).join(''), 'None recorded.')}`;
        if (window.lucide) lucide.createIcons();
    } catch (e) {
        out.innerHTML = `<p style="color: var(--failed); font-size: 13px;">${escapeHtml(e.message)}</p>`;
    } finally {
        btn.disabled = false;
    }
}

// ─── Reconciliation ───

async function runSwitchReconcile() {
    const out = document.getElementById('sw-rec-out');
    const btn = document.getElementById('sw-rec-btn');
    const start = document.getElementById('sw-rec-start').value;
    const end = document.getElementById('sw-rec-end').value;
    btn.disabled = true;
    out.innerHTML = '<p style="color: var(--text-secondary); font-size: 13px;">Comparing… this reads every Switch payment in the range.</p>';
    try {
        const d = await swGet(`/api/admin/switch/reconcile?start=${encodeURIComponent(start)}&end=${encodeURIComponent(end)}`);
        const s = d.switch || {};
        const v = d.velcro || {};
        const diffs = d.differences || [];
        out.innerHTML = `
            ${d.switch_error ? `<p class="modal-warning"><i data-lucide="alert-triangle"></i><span>Couldn't load Switch's totals: ${escapeHtml(d.switch_error)}</span></p>` : ''}
            ${d.history_error ? `<p class="modal-warning"><i data-lucide="alert-triangle"></i><span>Couldn't read Switch's payment list: ${escapeHtml(d.history_error)}</span></p>` : ''}
            ${d.truncated ? '<p class="modal-warning"><i data-lucide="alert-triangle"></i><span>Only the first 1,000 Switch payments were compared. Pick fewer days.</span></p>' : ''}
            <div class="sw-compare">
                <div></div><b>Switch</b><b>Velcro</b>
                <span>Completed volume</span><span>$${swMoney(s.volume_usd)}</span><span>$${swMoney(v.volume_usd)}</span>
                <span>Payments</span><span>${Number(s.payments || 0).toLocaleString()}</span><span>${Number((v.orders || 0) + (v.swaps || 0)).toLocaleString()} <small>(${Number(v.completed || 0)} completed)</small></span>
                <span>Fees</span><span>$${swMoney(s.fees)}</span><span>—</span>
                <span>Fees ready to withdraw</span><span>${d.fees_to_withdraw == null ? '—' : '$' + swMoney(d.fees_to_withdraw)}</span><span></span>
            </div>
            <h4 style="font-size: 14px; margin: 18px 0 8px;">${diffs.length ? `${diffs.length} payment${diffs.length === 1 ? '' : 's'} to look at` : `All ${Number(d.checked || 0).toLocaleString()} payments match`}</h4>
            ${diffs.length ? `<table>
                <thead><tr><th>Payment</th><th>Switch</th><th>Velcro</th><th>Amount</th><th>What it means</th></tr></thead>
                <tbody>${diffs.map(x => `
                    <tr>
                        <td data-label="Payment"><span style="font-family: monospace;" title="${escapeHtml(x.reference)}">${escapeHtml(swShort(x.reference))}</span><div style="font-size: 11px; color: var(--text-secondary);">${escapeHtml(x.type || '')} · ${fmtDateTime(x.created_at)}</div></td>
                        <td data-label="Switch">${swPill(x.switch_status)}</td>
                        <td data-label="Velcro">${swPill(x.our_status)}${x.kind === 'order' ? `<div><a href="#" style="font-size: 11px;" onclick="switchSection('transactions'); setTimeout(() => viewTransaction('${escapeHtml(x.reference)}'), 300); return false;">Open order</a></div>` : ''}</td>
                        <td data-label="Amount">${x.amount_usd ? '$' + swMoney(x.amount_usd) : '—'}</td>
                        <td data-label="What it means">${escapeHtml(x.note)}</td>
                    </tr>`).join('')}</tbody>
            </table>` : ''}`;
        if (window.lucide) lucide.createIcons();
    } catch (e) {
        out.innerHTML = `<p style="color: var(--failed); font-size: 13px;">${escapeHtml(e.message)}</p>`;
    } finally {
        btn.disabled = false;
    }
}
