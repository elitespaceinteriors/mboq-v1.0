<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Marketing workspace · Elite</title>
    @vite(['resources/css/app.css', 'resources/js/marketing-workspace.js'])
    <style>
        .marketing-shell{max-width:1500px;margin:auto;padding:24px;color:#20232a}.marketing-head{display:flex;justify-content:space-between;align-items:center;gap:16px;border-bottom:1px solid #ddd;padding-bottom:16px}.marketing-layout{display:grid;grid-template-columns:220px minmax(0,1fr);gap:24px;margin-top:20px}.marketing-nav{display:grid;align-content:start;gap:6px}.marketing-nav button,.marketing-button{padding:9px 12px;border:1px solid #d2d5dc;border-radius:7px;background:white;color:inherit;text-align:left;cursor:pointer}.marketing-nav button[aria-current=true],.marketing-button.primary{background:#802e31;color:white;border-color:#802e31}.marketing-nav button:disabled,.marketing-button:disabled{opacity:.55;cursor:not-allowed}.marketing-panel{min-width:0}.marketing-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:12px;margin:16px 0}.marketing-card,.marketing-section{border:1px solid #e0e2e7;border-radius:9px;padding:15px;background:#fff;margin:12px 0}.marketing-card strong{display:block;font-size:1.45rem}.marketing-toolbar,.marketing-actions{display:flex;flex-wrap:wrap;gap:8px;align-items:center}.marketing-error{padding:12px;background:#fff0f0;border-left:4px solid #b42318;color:#8a1710}.marketing-notice{padding:12px;background:#f3f6fa;border-radius:6px}.marketing-table-wrap{overflow:auto}.marketing-table{border-collapse:collapse;width:100%;font-size:.9rem}.marketing-table th,.marketing-table td{padding:9px;border-bottom:1px solid #e6e7eb;text-align:left;vertical-align:top}.marketing-table th{background:#f7f7f8;position:sticky;top:0}.marketing-table td{max-width:360px;overflow-wrap:anywhere}.marketing-form{display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:10px;align-items:end}.marketing-form label{display:grid;gap:4px;font-size:.9rem}.marketing-form input,.marketing-form select,.marketing-form textarea{width:100%;padding:8px;border:1px solid #c9ccd3;border-radius:5px}.marketing-form textarea{min-height:95px}.marketing-title{margin:0 0 10px}.marketing-muted{color:#646b75;font-size:.9rem}.marketing-pre{white-space:pre-wrap;word-break:break-word;font:inherit}.marketing-pagination{display:flex;gap:8px;align-items:center}@media(max-width:760px){.marketing-layout{grid-template-columns:1fr}.marketing-nav{grid-template-columns:repeat(2,minmax(0,1fr))}.marketing-head{align-items:flex-start;flex-direction:column}}
    </style>
</head>
<body>
<main class="marketing-shell" id="marketing-workspace" data-api="{{ url('/api/marketing') }}" data-google-start="{{ url('/api/marketing/google/start') }}">
    <header class="marketing-head"><div><p class="marketing-muted"><a href="/">Elite Space Interiors</a></p><h1 class="marketing-title">Marketing workspace</h1></div><div class="marketing-toolbar"><span id="marketing-identity" class="marketing-muted">Authenticated workspace</span><button class="marketing-button" data-view="overview">Refresh</button></div></header>
    <div id="marketing-message" role="status" aria-live="polite"></div>
    <div class="marketing-layout"><nav class="marketing-nav" aria-label="Marketing sections" id="marketing-nav">
        <button data-view="overview">Overview</button><button data-view="contacts">Contacts</button><button data-view="accounts">Google Accounts</button><button data-view="imports">Imports &amp; Sync</button><button data-view="classification">Classification &amp; Review</button><button data-view="campaigns">Campaigns</button><button data-view="templates">Templates &amp; Media</button><button data-view="inbox">Inbox &amp; Replies</button><button data-view="reports">Reports</button><button data-view="settings">Settings &amp; Roles</button>
    </nav><section class="marketing-panel" id="marketing-content" aria-live="polite"><p>Loading Marketing workspace…</p></section></div>
</main>
</body>
</html>
