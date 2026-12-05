// Admin → Refunds: customers who sent money but weren't paid. Draws into #section-refunds.
// Loaded after admin.js and uses its helpers (adminKey, adminPost, scrub, escapeHtml, fmtDateTime, statusLabel, showToast).

let refundsShowAll = false;

const REFUND_STATUS_WORDS = {
    FAILED: 'Order failed', EXPIRED: 'Order expired', CANCELLED: 'Order cancelled', REVERSED: 'Payout bounced',
    NOT_CREDITED: 'Never credited', NOT_COLLECTED: 'Never collected', WAITING: 'Still waiting',
};

async function fetchRefunds() {
    const box = document.getElementById('section-refunds');
    if (!box) return;
    if (!box.dataset.drawn) {
        box.dataset.drawn = '1';
        box.innerHTML = `
            <header>
                <div class="header-title">
                    <h1>Refunds</h1>
                    <p>Customers who sent money but weren't paid. Work through each one, then mark it returned (with your refund's hash) or not owed.</p>
                </div>
                <div class="header-actions">
                    <label class="rf-toggle"><input type="checkbox" id="rf-show-all" onchange="refundsShowAll = this.checked; fetchRefunds()"> Show handled</label>
                    <button class="refresh-btn" onclick="fetchRefunds()" title="Refresh"><i data-lucide="rotate-cw"></i></button>
                </div>
            </header>
            <div class="table-card">
                <p id="rf-wallets" style="font-size: 12px; color: var(--text-secondary); margin-bottom: 14px;"></p>
                <div id="rf-list"><p style="color: var(--text-secondary); font-size: 13px;">Loading…</p></div>
            </div>`;
        if (window.lucide) lucide.createIcons();
    }
    const list = document.getElementById('rf-list');
    try {
        const res = await fetch(`${API_BASE}/api/admin/refunds${refundsShowAll ? '?show=all' : ''}`, { headers: { 'Authorization': adminKey } });
        const d = scrub(await res.json().catch(() => ({})));
        if (res.status === 401) { logout(); return; }
        if (!res.ok || d.success === false) throw new Error(d.error || 'Could not load refunds');
        renderRefunds(d);
    } catch (e) {
        list.innerHTML = `<p style="color: var(--failed); font-size: 13px;">${escapeHtml(e.message)}</p>`;
    }
}

function renderRefunds(d) {
    const badge = document.getElementById('nav-badge-refunds');
    if (badge) { badge.hidden = !d.open; badge.textContent = d.open > 99 ? '99+' : String(d.open || ''); }
    const w = d.fee_wallets || {};
    const short = s => { s = String(s || ''); return s.length > 16 ? `${s.slice(0, 7)}…${s.slice(-7)}` : s; };
    document.getElementById('rf-wallets').innerHTML = `Failed or late deposits on sells come back to your fee wallets: EVM <code>${escapeHtml(short(w.evm) || 'not set')}</code> · Solana <code>${escapeHtml(short(w.svm) || 'not set')}</code> · TRON <code>${escapeHtml(short(w.tron) || 'not set')}</code>. Ask the customer which wallet to send their refund to.`;
    const cases = d.cases || [];
    const list = document.getElementById('rf-list');
    if (!cases.length) {
        list.innerHTML = `<p class="attention-clear"><i data-lucide="check-circle-2"></i> ${refundsShowAll ? 'No refund cases yet.' : 'Nobody is waiting for money back.'}</p>`;
        if (window.lucide) lucide.createIcons();
        return;
    }
    list.innerHTML = cases.map(c => {
        const done = c.decision === 'RETURNED' ? `<span class="status-pill completed">Returned</span>`
            : c.decision === 'NOT_OWED' ? `<span class="status-pill cancelled">Not owed</span>` : '';
        const amount = `${Number(c.amount || 0).toLocaleString('en-US', { maximumFractionDigits: 6 })} ${escapeHtml(c.coin)} <span style="color: var(--text-secondary); font-weight: 400;">on ${escapeHtml(c.network)}</span>`;
        const key = escapeHtml(c.key);
        return `
        <div class="rf-case${c.decision ? ' is-done' : ''}">
            <div class="rf-top">
                <div>
                    <div class="rf-amount">${amount}</div>
                    <div class="rf-meta">${escapeHtml(REFUND_STATUS_WORDS[c.status] || statusLabel(c.status))} · ${escapeHtml(c.kind === 'order' ? 'Sell' : c.kind === 'swap' ? 'Swap' : c.reference)} · ${fmtDateTime(c.created_at)}</div>
                </div>
                ${done}
            </div>
            <dl class="rf-grid">
                <dt>Customer</dt><dd>${c.email ? `<a href="mailto:${escapeHtml(c.email)}">${escapeHtml(c.email)}</a>` : '—'}</dd>
                <dt>Was paying to</dt><dd>${escapeHtml(c.payout || '—')}</dd>
                <dt>Deposit</dt><dd><span style="font-family: monospace;" title="${escapeHtml(c.hash)}">${escapeHtml(short(c.hash))}</span>${c.explorer_url ? ` · <a href="${escapeHtml(c.explorer_url)}" target="_blank" rel="noopener noreferrer">Explorer</a>` : ''}</dd>
                ${c.kind !== 'chain' ? `<dt>Reference</dt><dd><span style="font-family: monospace;" title="${escapeHtml(c.reference)}">${escapeHtml(short(c.reference))}</span>${c.kind === 'order' ? ` · <a href="#" onclick="switchSection('transactions'); setTimeout(() => viewTransaction('${escapeHtml(c.reference)}'), 300); return false;">Open order</a>` : ''}</dd>` : ''}
                <dt>Where it is</dt><dd>${escapeHtml(c.where)}</dd>
                ${c.decision ? `<dt>Handled</dt><dd>${fmtDateTime(c.decided_at)}${c.return_hash ? ` · refund <span style="font-family: monospace;" title="${escapeHtml(c.return_hash)}">${escapeHtml(short(c.return_hash))}</span>` : ''}${c.note ? ` · ${escapeHtml(c.note)}` : ''}</dd>` : ''}
            </dl>
            <div class="rf-actions">
                ${c.decision
                    ? `<button class="btn-secondary" onclick="decideRefund('${key}', 'OPEN')">Reopen</button>`
                    : `<button class="btn-primary" onclick="decideRefund('${key}', 'RETURNED')">Mark returned</button>
                       <button class="btn-secondary" onclick="decideRefund('${key}', 'NOT_OWED')">Not owed</button>`}
            </div>
        </div>`;
    }).join('');
    if (window.lucide) lucide.createIcons();
}

async function decideRefund(key, decision) {
    const body = { key, decision };
    if (decision === 'RETURNED') {
        const hash = prompt('Paste the hash of the refund you sent the customer:');
        if (!hash) return;
        body.return_hash = hash.trim();
        body.note = (prompt('Note (optional), e.g. which wallet you sent it to:') || '').trim();
    } else if (decision === 'NOT_OWED') {
        const note = prompt("Why is nothing owed? (e.g. Switch paid them after all, or the customer was refunded another way)");
        if (!note) return;
        body.note = note.trim();
    }
    try {
        await adminPost('/api/admin/refunds/decide', body);
        showToast(decision === 'OPEN' ? 'Reopened' : decision === 'RETURNED' ? 'Marked returned' : 'Marked not owed', 'success');
        fetchRefunds();
    } catch (e) {
        showToast(e.message, 'error');
    }
}
