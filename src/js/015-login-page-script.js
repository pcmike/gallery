  (function () {
    var box = document.getElementById('lens');
    // Where the browser can't draw text as dots, showing what is typed would be worse than a manager's pop-up: use a real password box.
    if (!(window.CSS && CSS.supports && (CSS.supports('-webkit-text-security', 'disc') || CSS.supports('text-security', 'disc')))) {
      var pw = document.createElement('input');
      pw.type = 'password'; pw.name = box.name; pw.id = box.id; pw.className = box.className; pw.required = true; pw.autocomplete = 'current-password';
      box.parentNode.replaceChild(pw, box); pw.focus();
    }
  })();
  // The drawing is the way back, and really goes back to where the visitor was (same scroll position, same open photo)
  // when they came from a page of this site; otherwise its link takes them to that page.
  document.getElementById('goback').addEventListener('click', function (e) {
    try {
      var ref = document.referrer ? new URL(document.referrer) : null;
      if (ref && ref.origin === location.origin && history.length > 1 && !/[?&](reveal|admin)\b/.test(ref.search)) { e.preventDefault(); history.back(); }
    } catch (x) {}
  });
  // Passkeys (the owner's): a browser that holds one for this site offers it in the box's own suggestions (nothing on the page shows it), and
  // Return in an empty box opens the device's passkey prompt (which also offers "use a phone"). Either way the answer goes to ?reveal&pk=signin;
  // a refusal looks exactly like a wrong password. A browser without passkeys, or a server that can't check them, sees no difference at all.
  (function () {
    if (!window.PublicKeyCredential || !navigator.credentials || !navigator.credentials.get || !window.fetch || !window.AbortController) return;
    var box = document.getElementById('lens'); if (!box) return;
    var q = new URLSearchParams(location.search), toAdmin = q.has('admin'); q.delete('admin'); q.delete('reveal'); q.delete('pk');
    var extra = q.toString(), ctl = null, busy = false;
    function url(step) { return '?reveal' + (extra ? '&' + extra : '') + '&pk=' + step; }   // (relative to this page, never built from the page's path: a page served under //other.example/ would turn that into another site)
    function b64u(buf) { var b = new Uint8Array(buf), s = ''; for (var i = 0; i < b.length; i++) s += String.fromCharCode(b[i]); return btoa(s).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, ''); }
    function unb64u(s) { s = s.replace(/-/g, '+').replace(/_/g, '/'); while (s.length % 4) s += '='; var bin = atob(s), b = new Uint8Array(bin.length); for (var i = 0; i < bin.length; i++) b[i] = bin.charCodeAt(i); return b.buffer; }
    function miss() { var m = document.querySelector('.miss'); if (!m) { m = document.createElement('div'); m.className = 'miss'; box.form.parentNode.insertBefore(m, box.form); } m.textContent = 'Out of focus.'; }
    function run(conditional) {
      if (ctl) ctl.abort();
      ctl = new AbortController(); var mine = ctl;
      return fetch(url('challenge'), { credentials: 'same-origin', cache: 'no-store' }).then(function (r) { return r.json(); }).then(function (c) {
        if (!c || !c.ok || mine.signal.aborted) return;
        var opts = { publicKey: { challenge: unb64u(c.challenge), rpId: c.rpId, userVerification: 'required', allowCredentials: [], timeout: 120000 }, signal: mine.signal };
        if (conditional) opts.mediation = 'conditional';
        return navigator.credentials.get(opts).then(function (cred) {
          if (!cred) return;
          busy = true;
          return fetch(url('signin'), { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ id: cred.id, clientDataJSON: b64u(cred.response.clientDataJSON), authenticatorData: b64u(cred.response.authenticatorData), signature: b64u(cred.response.signature) }) })
            .then(function (r) { return r.json(); }).then(function (j) {
              busy = false;
              if (j && j.ok) { location.replace(toAdmin ? location.href : j.to); return; }
              miss(); if (!conditional) run(true);
            });
        });
      }).catch(function () { busy = false; });
    }
    if (PublicKeyCredential.isConditionalMediationAvailable) {
      PublicKeyCredential.isConditionalMediationAvailable().then(function (yes) {
        if (!yes) return;
        box.setAttribute('autocomplete', 'webauthn');   // (passkeys only: no "username", which would bring a manager's saved passwords back to this box)
        run(true);
      }).catch(function () {});
    }
    box.addEventListener('keydown', function (e) {
      if (e.key !== 'Enter' || box.value !== '' || busy) return;
      e.preventDefault(); run(false);
    });
  })();
