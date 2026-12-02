<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Secure workspace sign-in</title>
    <style>
        body{margin:0;min-height:100vh;display:grid;place-items:center;background:#10151b;color:#edf2f7;font:16px system-ui,sans-serif}
        .card{width:min(440px,calc(100% - 40px));padding:32px;border:1px solid #2c3a48;border-radius:20px;background:#18212b;box-sizing:border-box}
        h1{margin:0 0 12px}p{color:#aab7c4;line-height:1.6}button{width:100%;padding:12px 16px;border:0;border-radius:10px;background:#8ce0c0;color:#10151b;font-weight:700;cursor:pointer}button:disabled{opacity:.6;cursor:wait}
    </style>
</head>
<body>
<main class="card">
    <h1>Secure workspace sign-in</h1>
    <p id="status">Preparing Microsoft sign-in…</p>
    <button id="sign-in" disabled>Sign in with Microsoft</button>
</main>
<script src="https://alcdn.msauth.net/browser/2.38.0/js/msal-browser.min.js"></script>
<script>
(async()=>{const status=document.getElementById('status');const button=document.getElementById('sign-in');let client;const set=(text,disabled=false)=>{status.textContent=text;button.disabled=disabled};try{const configResponse=await fetch('/auth/config',{credentials:'same-origin',cache:'no-store'});if(!configResponse.ok)throw new Error('Microsoft sign-in is not configured');const config=await configResponse.json();client=new msal.PublicClientApplication({auth:{clientId:config.clientId,authority:'https://login.microsoftonline.com/'+config.tenantId,redirectUri:config.redirectUri||location.origin+'/'},cache:{cacheLocation:'sessionStorage'},system:{allowPlatformBroker:false,loggerOptions:{piiLoggingEnabled:false}}});await client.initialize();const result=await client.handleRedirectPromise();if(result?.idToken){set('Creating your secure session…',true);const response=await fetch('/auth/microsoft',{method:'POST',credentials:'same-origin',headers:{'content-type':'application/json'},body:JSON.stringify({idToken:result.idToken})});if(!response.ok)throw new Error('Microsoft session was not accepted');location.replace('/');return}set('Sign in with your organization Microsoft account.');button.disabled=false;button.onclick=()=>{set('Opening Microsoft sign-in…',true);client.loginRedirect({scopes:['openid','profile','email','User.Read'],prompt:'select_account'})}}catch(error){set(error.message||'Microsoft sign-in is unavailable.')}})();
</script>
</body>
</html>
