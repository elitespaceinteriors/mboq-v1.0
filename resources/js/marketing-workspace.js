const root = document.querySelector('#marketing-workspace');

if (root) {
    const api = root.dataset.api;
    const content = document.querySelector('#marketing-content');
    const message = document.querySelector('#marketing-message');
    const nav = document.querySelector('#marketing-nav');
    const state = { view: 'overview', data: null, company: '', page: 0 };
    const labels = { overview: 'Overview', contacts: 'Contacts', accounts: 'Google Accounts', imports: 'Imports & Sync', import: 'Import review', classification: 'Classification & Review', campaigns: 'Campaigns', preview: 'Audience preview', history: 'Contact history', templates: 'Templates & Media', reports: 'Reports', inbox: 'Inbox & Replies', settings: 'Settings & Roles', backup: 'Backup', media: 'Media' };
    const esc = (value) => String(value ?? '').replace(/[&<>"']/g, (char) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[char]);
    const json = (value) => typeof value === 'string' ? value : JSON.stringify(value ?? '', null, 2);
    const items = (value) => Array.isArray(value) ? value : [];
    const table = (rows, actions = null) => {
        rows = items(rows);
        if (!rows.length) return '<p class="marketing-muted">No records to display.</p>';
        const keys = [...new Set(rows.flatMap((row) => row && typeof row === 'object' ? Object.keys(row) : ['value']))].filter((key) => !['data', 'payload', 'snapshot'].includes(key));
        return `<div class="marketing-table-wrap"><table class="marketing-table"><thead><tr>${keys.map((key) => `<th>${esc(key)}</th>`).join('')}<th>Actions</th></tr></thead><tbody>${rows.map((row) => `<tr>${keys.map((key) => `<td>${esc(json(row?.[key] ?? ''))}</td>`).join('')}<td>${actions ? actions(row) : '—'}</td></tr>`).join('')}</tbody></table></div>`;
    };
    const section = (title, body, note = '') => `<section class="marketing-section"><h2>${esc(title)}</h2>${note ? `<p class="marketing-muted">${esc(note)}</p>` : ''}${body}</section>`;
    const field = (label, name, type = 'text', required = false, options = null) => `<label>${esc(label)}${options ? `<select name="${esc(name)}" ${required ? 'required' : ''}><option value="">Choose…</option>${options.map((item) => `<option value="${esc(item.value)}">${esc(item.label)}</option>`).join('')}</select>` : type === 'textarea' ? `<textarea name="${esc(name)}" ${required ? 'required' : ''}></textarea>` : `<input name="${esc(name)}" type="${esc(type)}" ${required ? 'required' : ''}>`}</label>`;
    const form = (action, fields, label, extra = {}) => `<form class="marketing-form" data-action="${esc(action)}" ${Object.entries(extra).map(([k,v]) => `data-${esc(k)}="${esc(v)}"`).join(' ')}>${fields.join('')}<button class="marketing-button primary" type="submit">${esc(label)}</button></form>`;
    const companyOptions = () => items(state.data?.companies).map((company) => ({ value: company.id, label: company.name }));
    const actionButton = (action, id, label, extra = {}) => `<button class="marketing-button" data-action="${esc(action)}" data-id="${esc(id)}" ${Object.entries(extra).map(([k,v]) => `data-${esc(k)}="${esc(v)}"`).join(' ')}>${esc(label)}</button>`;
    const card = (title, value) => `<article class="marketing-card"><span>${esc(title)}</span><strong>${esc(value)}</strong></article>`;
    const setMessage = (text, error = false) => { message.innerHTML = text ? `<div class="${error ? 'marketing-error' : 'marketing-notice'}">${esc(text)}</div>` : ''; };
    const request = async (view, params = {}) => {
        const url = new URL(api, location.href); url.searchParams.set('view', view);
        if (params.id) url.searchParams.set('id', params.id);
        if (params.company) url.searchParams.set('company', params.company);
        const response = await fetch(url, { credentials: 'same-origin', headers: { Accept: 'application/json' }, cache: 'no-store' });
        if (!response.ok) throw new Error(await errorText(response));
        return response;
    };
    const errorText = async (response) => { try { const body = await response.json(); return body.error || `Request failed (${response.status}).`; } catch { return `Request failed (${response.status}).`; } };
    const post = async (action, values = {}) => {
        const response = await fetch(api, { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, body: JSON.stringify({ action, ...values }) });
        const result = await response.json().catch(() => ({}));
        if (!response.ok) throw new Error(result.error || `Request failed (${response.status}).`);
        return result;
    };
    const load = async (view = state.view, params = {}) => {
        state.view = view; nav.querySelectorAll('[data-view]').forEach((button) => button.setAttribute('aria-current', String(button.dataset.view === view || (view === 'import' && button.dataset.view === 'imports'))));
        content.innerHTML = '<p>Loading…</p>'; setMessage('');
        try {
            const response = await request(view, { ...params, company: params.company ?? state.company });
            if (view === 'backup') { const blob = await response.blob(); const link = document.createElement('a'); link.href = URL.createObjectURL(blob); link.download = `elite-marketing-backup-${new Date().toISOString().slice(0,10)}.json`; link.click(); URL.revokeObjectURL(link.href); state.view = 'settings'; return load('settings'); }
            if (view === 'media') { const blob = await response.blob(); const url = URL.createObjectURL(blob); content.innerHTML = section('Verified media', `<img src="${url}" alt="Stored campaign image" style="max-width:100%;height:auto">`); return; }
            state.data = await response.json(); content.innerHTML = render(view, state.data); bindContent();
        } catch (error) { content.innerHTML = `<div class="marketing-error">${esc(error.message)}</div>`; }
    };
    const render = (view, d) => {
        const companySelect = (name = 'company') => field('Company', name, 'text', true, companyOptions());
        if (view === 'overview') {
            if (!d.initialized) return `<h2>Marketing is not initialized</h2><p>This creates the Marketing owner state in the configured Marketing database.</p>${form('initialize', [], 'Initialize workspace')}`;
            return `<h2>Overview</h2><p class="marketing-muted">Campaign transport: disabled. Outbound campaign queueing is unavailable.</p><div class="marketing-grid">${Object.entries(d.counts || {}).map(([k,v]) => card(k, v)).join('')}</div>${section('Available companies', table(d.companies))}<div class="marketing-actions">${actionButton('download-backup', '', 'Download backup')}</div>`;
        }
        if (view === 'contacts') return `<h2>Contacts</h2><p class="marketing-muted">Contact details and source histories are role-scoped by the API.</p>${table(d.contacts, (c) => `${actionButton('history', c.id, 'History')} ${actionButton('contact-consent', c.id, 'Consent')} ${actionButton('contact-exclude', c.id, 'Exclusion')} ${actionButton('classify-contact', c.id, 'Classify')}`)}`;
        if (view === 'accounts') return `<h2>Google Accounts</h2><p>${d.configured ? 'Google Contacts OAuth is configured.' : 'Google Contacts OAuth is not configured.'} ${d.runner?.active ? 'Background sync runner is configured.' : 'Background sync runner is inactive.'}</p>${d.configured ? '<button class="marketing-button primary" data-action="google-start">Connect Google account</button>' : ''}${section('Accounts', table(d.accounts, (a) => `${actionButton('sync-start', a.id, 'Start sync')} ${actionButton('daily-toggle', a.id, Number(a.daily_enabled) ? 'Disable daily sync' : 'Enable daily sync', {enabled: Number(a.daily_enabled) ? '0' : '1'})} ${actionButton('disconnect', a.id, 'Disconnect')}`))}${section('Sync jobs', table(d.jobs, (job) => `${actionButton('sync-step', job.id, 'Fetch next page')} ${actionButton('sync-accept', job.id, 'Stage for import review')}`))}`;
        if (view === 'imports') return `<h2>Imports &amp; Sync</h2>${form('source', [field('Source label', 'label', 'text', true)], 'Add source')}${section('Google Contacts import', `<p class="marketing-muted">Export contacts as Google CSV, then review the proposed changes before applying.</p>${form('previewImport', [field('Google account', 'accountId'), field('Import mode', 'mode', 'text', true, [{value:'merge',label:'Merge and update'},{value:'append',label:'Append new contacts'}]), field('CSV content', 'csv', 'textarea', true)], 'Preview import')}`)}${section('Recent imports', table(d.imports, (row) => `${actionButton('view-import', row.id, 'Review')} ${actionButton('apply-import', row.id, 'Apply reviewed import')} ${actionButton('rollback-import', row.id, 'Rollback')}`))}`;
        if (view === 'import') return `<h2>Import review</h2><p>Status: ${esc(d.status)} · ${esc(d.cursor)} / ${esc(d.total)} reviewed records</p>${d.truncated ? '<p class="marketing-notice">Preview is limited to the first 200 records.</p>' : ''}${section('Proposed changes', table(d.preview))}<div class="marketing-actions">${actionButton('apply-import', d.id, 'Apply reviewed import')} ${actionButton('rollback-import', d.id, 'Rollback import')}</div>`;
        if (view === 'classification') return `<h2>Classification &amp; Review</h2>${form('source', [field('New source label', 'label', 'text', true)], 'Add source')}${section('Contact classification', table(d.contacts, (c) => actionButton('classify-contact', c.id, 'Classify')))}${section('Identity conflicts', table(d.conflicts, (f) => `${actionButton('resolve-conflict', f.id, 'Resolve')} ${actionButton('history', f.contact_id, 'History')}`))}${section('Merged identities', table(d.merges, (m) => actionButton('undo-merge', m.id, 'Undo merge')))}${form('merge', [field('From contact ID', 'fromId', 'text', true), field('To contact ID', 'toId', 'text', true)], 'Merge contacts')}`;
        if (view === 'campaigns') return `<h2>Campaigns</h2><p class="marketing-notice">Outbound campaign delivery is disabled. Saving drafts and reviewing audiences are available; queueing returns HTTP 409.</p>${form('saveCampaign', [companySelect(), field('Campaign name', 'name', 'text', true), field('Relationship', 'relationship', 'text'), field('Template ID', 'templateId'), field('Media ID', 'mediaId'), field('Rate per message', 'rate', 'number'), field('Maximum spend', 'maxSpend', 'number'), field('Message body', 'body', 'textarea')], 'Save campaign draft')}${section('Saved campaigns', table(d.campaigns, (c) => `${actionButton('preview-campaign', c.id, 'Preview audience')} ${actionButton('approve-campaign', c.id, 'Approve preview')} ${actionButton('queue-campaign', c.id, 'Queue campaign')} ${actionButton('cancel-campaign', c.id, 'Cancel')} ${actionButton('internal-test', c.id, 'Send internal test')}`))}${section('Templates', table(d.templates))}${section('Media', table(d.media, (m) => actionButton('show-media', m.id, 'View')))}${section('Provider status', `<pre class="marketing-pre">${esc(json(d.meta))}</pre>`)}`;
        if (view === 'preview') return `<h2>Audience preview</h2>${section('Campaign', `<pre class="marketing-pre">${esc(json(d.campaign))}</pre>`)}${section('Recipients', table(d.audience?.recipients))}${section('Excluded audience', table(d.audience?.excluded))}<p>Estimated cost: ${esc(d.estimatedCost ?? 'Unavailable')}</p><p>Preview hash: <code>${esc(d.hash)}</code></p>${actionButton('approve-campaign', d.campaign?.id, 'Approve exact preview', {hash:d.hash})}<button class="marketing-button" disabled title="Campaign transport is disabled">Queue campaign (disabled)</button>`;
        if (view === 'history') return `<h2>Contact history: ${esc(d.contact?.name)}</h2>${section('Contact', `<pre class="marketing-pre">${esc(json(d.contact))}</pre>`)}${section('Sources', table(d.sources))}${section('Audit history', table(d.audit))}${section('Campaign history', table(d.campaigns))}`;
        if (view === 'templates') return `<h2>Templates &amp; Media</h2>${form('draftTemplate', [companySelect(), field('Template name (lowercase, underscore allowed)', 'name', 'text', true), field('Language', 'language', 'text', true), field('Body', 'body', 'textarea')], 'Save template draft')}${section('Templates', table(d.templates, (t) => actionButton('meta-templates', t.company, 'Sync Meta templates')))}${section('Campaign media', table(d.media, (m) => actionButton('show-media', m.id, 'View media')))}${form('media', [field('Image name', 'name', 'text', true), field('JPEG, PNG or WebP image (max 1 MB)', 'file', 'file', true)], 'Upload media')}${section('Meta provider status', `<pre class="marketing-pre">${esc(json(d.meta))}</pre>`)}`;
        if (view === 'inbox') return `<h2>Inbox &amp; Replies</h2><p class="marketing-notice">Replies are read-only. Sending replies is disabled.</p>${field('Company filter', 'company-filter', 'text', false, companyOptions())}${table(d.events, (event) => event.kind === 'stop' ? '<strong>Suppressed</strong>' : 'Read only')}`;
        if (view === 'reports') return `<h2>Reports</h2>${section('Campaigns', table(d.campaigns))}${section('Recipients', table(d.recipients))}${section('Suppressions', table(d.suppressions))}${section('Audit', table(d.audit))}`;
        if (view === 'settings') return `<h2>Settings &amp; Roles</h2><div class="marketing-grid">${card('Production sending', d.productionEnabled ? 'Enabled' : 'Disabled')}${card('Google configured', d.googleConfigured ? 'Yes' : 'No')}${card('Eligible recipients', d.eligibleRecipients)}${card('Approved templates', d.approvedTemplates)}</div><p>${esc(d.backup)}</p><p>Webhook endpoint: <code>${esc(d.webhookEndpoint)}</code></p>${section('Google sync runner', `<pre class="marketing-pre">${esc(json(d.syncRunner))}</pre>`)}${section('Meta integration status', `<pre class="marketing-pre">${esc(json(d.meta))}</pre>`)}${section('Workspace roles', table(d.roles, (role) => actionButton('remove-role', role.actor, 'Remove role', {company:role.company})))}${form('role', [field('Workspace user ID', 'actor', 'text', true), companySelect(), field('Role', 'role', 'text', true, ['admin','operator','approver','viewer'].map((x) => ({value:x,label:x})))], 'Save role')}${section('Backup', '<button class="marketing-button" data-action="download-backup">Download Marketing backup</button>')}${section('Google account controls', `${items(d.accounts).map((a) => `<div class="marketing-actions">${esc(a.label)} ${actionButton('daily-toggle',a.id,Number(a.daily_enabled)?'Disable daily sync':'Enable daily sync',{enabled:Number(a.daily_enabled)?'0':'1'})} ${actionButton('disconnect',a.id,'Disconnect')}</div>`).join('')}`)}`;
        return `<h2>${esc(labels[view] || view)}</h2><pre class="marketing-pre">${esc(json(d))}</pre>`;
    };
    const bindContent = () => {
        content.querySelectorAll('[data-action]').forEach((node) => node.addEventListener('click', (event) => { if (node.tagName === 'BUTTON' && node.closest('form')) return; event.preventDefault(); act(node.dataset.action, node.dataset.id || '', node.dataset); }));
        content.querySelectorAll('form[data-action]').forEach((formEl) => formEl.addEventListener('submit', async (event) => {
            event.preventDefault(); const data = Object.fromEntries(new FormData(formEl).entries()); const action = formEl.dataset.action;
            if (data.file instanceof File) { const file = data.file; if (file.size > 1_000_000) return setMessage('Image must be no larger than 1 MB.', true); data.data = await new Promise((resolve, reject) => { const reader = new FileReader(); reader.onload = () => resolve(reader.result); reader.onerror = reject; reader.readAsDataURL(file); }); data.name = data.name || file.name; delete data.file; }
            if (['rate','maxSpend'].some((key) => key in data) && !data.rate) delete data.rate;
            try { const result = await post(action, data); setMessage(`Saved successfully${result.id ? ` (ID ${result.id})` : ''}.`); await load(state.view); } catch (error) { setMessage(error.message, true); }
        }));
        content.querySelector('[name="company-filter"]')?.addEventListener('change', (event) => { state.company = event.target.value; load('inbox'); });
    };
    const act = async (action, id, data = {}) => {
        try {
            if (action === 'history') return load('history', { id });
            if (action === 'view-import') return load('import', { id });
            if (action === 'preview-campaign') return load('preview', { id });
            if (action === 'show-media') return load('media', { id });
            if (action === 'download-backup') return load('backup');
            if (action === 'queue-campaign') { setMessage('Campaign delivery is disabled by the service (HTTP 409).', true); return; }
            if (action === 'google-start') { const response = await fetch(root.dataset.googleStart, { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, body: '{}' }); const result = await response.json().catch(() => ({})); if (!response.ok) throw new Error(result.error || `Request failed (${response.status}).`); location.assign(result.url); return; }
            if (action === 'apply-import' && !confirm('Apply this reviewed import? Existing source values may be updated.')) return;
            if (action === 'rollback-import' && !confirm('Rollback this import and restore its recorded source changes?')) return;
            if (action === 'disconnect' && !confirm('Disconnect this Google account? Imported contacts are retained.')) return;
            if (action === 'internal-test' && !confirm('Send the configured static test template to the allow-listed internal test number?')) return;
            let body = { id };
            if (action === 'apply-import') body.confirmMissing = confirm('Also confirm processing contacts missing from the source?');
            if (action === 'rollback-import') body.confirmed = true;
            if (action === 'sync-start') body = { action: 'syncStart', id };
            if (action === 'sync-step' || action === 'sync-accept') body = { action, id };
            if (action === 'daily-toggle') body = { id, enabled: data.enabled === '1' };
            if (action === 'disconnect') body = { id, confirmed: true };
            if (action === 'queue-campaign') body = { id };
            if (action === 'approve-campaign') { let hash = data.hash; if (!hash) { const response = await request('preview', { id }); const preview = await response.json(); hash = preview.hash; } body = { id, explicit: true, hash }; if (!confirm('Approve this exact current audience and content preview?')) return; }
            if (action === 'cancel-campaign' && !confirm('Cancel this campaign?')) return;
            if (action === 'meta-templates') body = { company: id };
            if (action === 'classify-contact') { const companies = prompt('Company IDs separated by commas (elite, ergo, designbooth):'); if (companies === null) return; const relationship = prompt('Primary relationship (Client, Supplier, Labor, Friend, Other):'); if (!relationship) return; body = { ids: [id], companies: companies.split(',').map((x) => x.trim()).filter(Boolean), relationship }; }
            if (action === 'contact-consent') { const company = prompt('Company ID (elite, ergo, designbooth):'); if (!company) return; const phone = prompt('Mobile number to record consent for:'); if (!phone) return; const status = confirm('Grant consent? Choose Cancel to record denied/opt-out.') ? 'granted' : 'denied'; const source = prompt('Consent source:'); if (!source) return; const evidence = prompt('Consent evidence:'); if (!evidence) return; body = { contactId: id, company, phone, status, source, evidence, optedAt: new Date().toISOString() }; }
            if (action === 'contact-exclude') { const company = prompt('Company ID (elite, ergo, designbooth):'); if (!company) return; const reason = prompt('Reason for exclusion:'); if (!reason) return; body = { contactId: id, company, reason, active: true }; }
            if (action === 'resolve-conflict') { const keepSeparate = confirm('Keep identities separate? Choose Cancel to merge into a selected candidate.'); if (keepSeparate) body = { id, keepSeparate: true }; else { const targetId = prompt('Target contact ID from the conflict candidates:'); if (!targetId) return; body = { id, targetId, keepSeparate: false }; } }
            if (action === 'undo-merge' && !confirm('Undo this identity merge?')) return;
            if (action === 'remove-role' && !confirm('Remove this role grant?')) return;
            if (action === 'internal-test') { const phone = prompt('Allow-listed internal test phone number:'); if (!phone) return; body = { id, phone, explicit: true }; }
            if (action === 'remove-role') { if (!confirm('Remove this user role for the selected company?')) return; body = { actor: id, company: data.company, role: 'remove' }; action = 'role'; }
            const result = await post(action, body); setMessage(`Action completed${result.id ? ` (ID ${result.id})` : ''}.`); await load(state.view);
        } catch (error) { setMessage(error.message, true); }
    };
    nav.addEventListener('click', (event) => { const button = event.target.closest('[data-view]'); if (button) load(button.dataset.view); });
    document.querySelectorAll('[data-view="overview"]').forEach((button) => button.addEventListener('click', () => load('overview')));
    load('overview');
}
