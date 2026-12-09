// Admin → Email → Automatic emails: the feature series sent three times a week. Draws into #email-series-card.
// Loaded after admin.js and uses its helpers (adminKey, adminPost, scrub, escapeHtml, showToast).

const SERIES_DAYS = [[1, 'Mon'], [2, 'Tue'], [3, 'Wed'], [4, 'Thu'], [5, 'Fri'], [6, 'Sat'], [7, 'Sun']];
const SERIES_NEEDS = { swap: 'Sends once swaps are live', dedicated: 'Sends while dedicated addresses are on', paylinks: 'Sends while payment links are on', countries: 'Sends while more than one country is on' };
let seriesData = null;

async function fetchEmailSeries() {
    const box = document.getElementById('email-series-card');
    if (!box) return;
    try {
        const res = await fetch(`${API_BASE}/api/admin/email-series`, { headers: { 'Authorization': adminKey } });
        const d = await res.json().catch(() => ({})); // our own copy, not customer data: no scrub (it would drop apostrophes)
        if (res.status === 401) { logout(); return; }
        if (!res.ok || d.success === false) throw new Error(d.error || 'Could not load automatic emails');
        seriesData = d;
        renderEmailSeries();
    } catch (e) {
        box.innerHTML = `<p style="color: var(--failed); font-size: 13px;">${escapeHtml(e.message)}</p>`;
    }
}

function renderEmailSeries() {
    const d = seriesData;
    const box = document.getElementById('email-series-card');
    const hours = Array.from({ length: 24 }, (_, h) => `<option value="${h}" ${h === d.hour ? 'selected' : ''}>${String(h).padStart(2, '0')}:00</option>`).join('');
    const last = (d.history || [])[0];
    box.innerHTML = `
        <div style="display: flex; justify-content: space-between; align-items: flex-start; flex-wrap: wrap; gap: 12px; margin-bottom: 14px;">
            <div>
                <h3 style="font-size: 16px; margin: 0 0 4px;">Automatic emails</h3>
                <p style="font-size: 13px; color: var(--text-secondary); margin: 0; max-width: 640px;">A series of ${d.emails.length} short emails about Velcro's features, sent on the days below. Each one goes out like a normal campaign, with an unsubscribe link. Throwaway inboxes and people who unsubscribed are skipped. After the last email the series starts again.</p>
            </div>
            <label class="cfg-toggle-card" style="margin: 0; min-width: 240px;">
                <div class="cfg-toggle-info">
                    <span class="cfg-toggle-title">Send automatically</span>
                    <span class="cfg-toggle-sub">${d.enabled ? 'On' : 'Off: nothing is sent'}</span>
                </div>
                <div class="cfg-switch-wrap">
                    <input type="checkbox" id="series-enabled" class="cfg-switch-input" ${d.enabled ? 'checked' : ''} onchange="saveEmailSeries(this)">
                    <span class="cfg-switch-slider"></span>
                </div>
            </label>
        </div>
        ${d.mail_ready ? '' : '<p class="modal-warning"><i data-lucide="alert-triangle"></i><span>Email isn\'t set up on the server, so nothing can be sent yet.</span></p>'}
        <div class="es-controls">
            <div>
                <span class="camp-label">Days</span>
                <div class="es-days">${SERIES_DAYS.map(([n, label]) => `<label class="es-day"><input type="checkbox" value="${n}" ${d.days.includes(n) ? 'checked' : ''} onchange="saveEmailSeries()"><span>${label}</span></label>`).join('')}</div>
            </div>
            <div>
                <label class="camp-label" for="series-hour">Time (Lagos)</label>
                <select id="series-hour" onchange="saveEmailSeries()">${hours}</select>
            </div>
            <div>
                <label class="camp-label" for="series-audience">Send to</label>
                <select id="series-audience" onchange="saveEmailSeries()">
                    <option value="all" ${d.audience === 'all' ? 'selected' : ''}>Everyone (customers and uploaded)</option>
                    <option value="uploaded" ${d.audience === 'uploaded' ? 'selected' : ''}>Uploaded emails only</option>
                    <option value="transactions" ${d.audience === 'transactions' ? 'selected' : ''}>Customers who ordered only</option>
                </select>
                <div style="font-size: 12px; color: var(--text-secondary); margin-top: 4px;">${Number(d.audience_size || 0).toLocaleString()} people</div>
            </div>
        </div>
        <p style="font-size: 13px; margin: 14px 0 10px;">${last ? `Last sent: <b>${escapeHtml(last.subject)}</b> to ${Number(last.recipients).toLocaleString()} people on ${escapeHtml(last.date)}.` : 'Nothing sent yet.'}
            <button class="btn-secondary" style="width: auto; padding: 7px 14px; margin-left: 8px;" onclick="sendEmailSeriesNow()">Send the next one now</button></p>
        <div class="es-list">${d.emails.map((e, i) => `
            <div class="es-item${e.off || !e.available ? ' is-off' : ''}">
                <span class="es-num">${i + 1}</span>
                ${e.image_url ? `<img class="es-thumb" src="${escapeHtml(e.image_url)}" alt="" loading="lazy">` : ''}
                <div class="es-text">
                    <div class="es-subject">${escapeHtml(e.subject)}${e.key === d.next_key ? ' <span class="status-pill pending">Next</span>' : ''}</div>
                    <div class="es-pre">${escapeHtml(e.preheader)}${e.requires && !e.available ? ` · <i>${escapeHtml(SERIES_NEEDS[e.requires] || 'Waiting for its feature')}</i>` : ''}</div>
                </div>
                <div class="es-actions">
                    <button class="btn-view" onclick="previewSeriesEmail('${escapeHtml(e.key)}')">Preview</button>
                    <button class="btn-view" onclick="testSeriesEmail('${escapeHtml(e.key)}')">Test</button>
                    <label class="es-skip" title="Leave this email out of the series"><input type="checkbox" ${e.off ? '' : 'checked'} onchange="toggleSeriesEmail('${escapeHtml(e.key)}', !this.checked)"> Send</label>
                </div>
            </div>`).join('')}
        </div>
        <div id="series-preview" class="es-preview" hidden></div>`;
    if (window.lucide) lucide.createIcons();
}

async function saveEmailSeries(toggle) {
    const enabled = !!document.getElementById('series-enabled')?.checked;
    if (toggle && enabled && !confirm(`Start sending automatic emails?\n\nThe next one goes out on the next send day after ${document.getElementById('series-hour').value}:00 (Lagos), to ${Number(seriesData.audience_size || 0).toLocaleString()} people. Preview a few first if you haven't.`)) {
        toggle.checked = false;
        return;
    }
    const days = [...document.querySelectorAll('.es-day input:checked')].map(i => Number(i.value));
    try {
        await adminPost('/api/admin/email-series/settings', {
            enabled, days,
            hour: Number(document.getElementById('series-hour').value),
            audience: document.getElementById('series-audience').value,
        });
        showToast(toggle ? (enabled ? 'Automatic emails are on' : 'Automatic emails are off') : 'Saved', 'success');
        fetchEmailSeries();
    } catch (e) {
        showToast(e.message, 'error');
        fetchEmailSeries();
    }
}

async function toggleSeriesEmail(key, off) {
    try {
        await adminPost('/api/admin/email-series/email', { key, off });
        fetchEmailSeries();
    } catch (e) {
        showToast(e.message, 'error');
    }
}

async function previewSeriesEmail(key) {
    const box = document.getElementById('series-preview');
    try {
        const res = await fetch(`${API_BASE}/api/admin/email-series/preview?key=${encodeURIComponent(key)}`, { headers: { 'Authorization': adminKey } });
        const d = await res.json().catch(() => ({}));
        if (!res.ok || d.success === false) throw new Error(d.error || 'Could not load the preview');
        box.hidden = false;
        box.innerHTML = `<div class="es-preview-head"><b>${escapeHtml(d.subject)}</b><button class="btn-view" onclick="document.getElementById('series-preview').hidden = true">Close</button></div><iframe title="Email preview" sandbox=""></iframe>`;
        box.querySelector('iframe').srcdoc = d.html;
        box.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
    } catch (e) {
        showToast(e.message, 'error');
    }
}

async function testSeriesEmail(key) {
    const email = prompt('Send a test of this email to:');
    if (!email) return;
    try {
        await adminPost('/api/admin/email-series/test', { key, email: email.trim() });
        showToast(`Test sent to ${email.trim()}`, 'success');
    } catch (e) {
        showToast(e.message, 'error');
    }
}

async function sendEmailSeriesNow() {
    if (!confirm(`Send the next email to ${Number(seriesData.audience_size || 0).toLocaleString()} people now?\n\nIt counts as today's email, so the automatic one won't also go out today.`)) return;
    try {
        const r = await adminPost('/api/admin/email-series/send-now', {});
        showToast(`Sending (campaign #${r.campaign_id})`, 'success');
        fetchEmailSeries();
        if (typeof fetchCampaigns === 'function') fetchCampaigns();
    } catch (e) {
        showToast(e.message, 'error');
    }
}
