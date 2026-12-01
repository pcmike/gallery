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
  // Passkeys (the owner's). Where this device can really use one (Face ID, a fingerprint or a PIN built in, or a phone nearby), a small key
  // shows in the box; pressing it, or Return in the empty box, opens the device's passkey prompt. A device that has used a passkey here before
  // (it signed in with one, or one was added on it) tries it by itself when the page opens; if that fails or is cancelled, the box is ready
  // for the password, and the device stops trying by itself until a passkey works here again. So a stranger never sees a prompt, nor does a
  // browser that can't use passkeys (a car's). The box itself is unchanged: no suggestions are asked for. A refusal looks like a wrong password.
  (function () {
    if (!window.PublicKeyCredential || !navigator.credentials || !navigator.credentials.get || !window.fetch) return;
    var box = document.getElementById('lens'); if (!box) return;
    var q = new URLSearchParams(location.search), toAdmin = q.has('admin'); q.delete('admin'); q.delete('reveal'); q.delete('pk');
    var extra = q.toString(), busy = false, key = document.getElementById('pk-key'), FLAG = 'galleryPasskeyHere';
    function url(step) { return '?reveal' + (extra ? '&' + extra : '') + '&pk=' + step; }   // (relative to this page, never built from the page's path: a page served under //other.example/ would turn that into another site)
    function b64u(buf) { var b = new Uint8Array(buf), s = ''; for (var i = 0; i < b.length; i++) s += String.fromCharCode(b[i]); return btoa(s).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, ''); }
    function unb64u(s) { s = s.replace(/-/g, '+').replace(/_/g, '/'); while (s.length % 4) s += '='; var bin = atob(s), b = new Uint8Array(bin.length); for (var i = 0; i < bin.length; i++) b[i] = bin.charCodeAt(i); return b.buffer; }
    function flag(on) { try { if (on) localStorage.setItem(FLAG, '1'); else localStorage.removeItem(FLAG); } catch (e) {} }
    function flagged() { try { return localStorage.getItem(FLAG) === '1'; } catch (e) { return false; } }
    function miss() { var m = document.querySelector('.miss'); if (!m) { m = document.createElement('div'); m.className = 'miss'; box.form.parentNode.insertBefore(m, box.form); } m.textContent = 'Out of focus.'; }
    function toPassword() { var b = document.getElementById('lens'); if (b) { b.removeAttribute('readonly'); b.focus(); } }
    function run(again) {
      if (busy) return Promise.resolve(); busy = true;
      return fetch(url('challenge'), { credentials: 'same-origin', cache: 'no-store' }).then(function (r) { return r.json(); }).then(function (c) {
        if (!c || !c.ok) throw new Error('server');
        return navigator.credentials.get({ publicKey: { challenge: unb64u(c.challenge), rpId: c.rpId, userVerification: 'preferred', allowCredentials: [], timeout: 120000 } });
      }).then(function (cred) {
        if (!cred) throw new Error('none');
        return fetch(url('signin'), { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ id: cred.id, clientDataJSON: b64u(cred.response.clientDataJSON), authenticatorData: b64u(cred.response.authenticatorData), signature: b64u(cred.response.signature) }) })
          .then(function (r) { return r.json(); }).then(function (j) {
            busy = false;
            if (j && j.ok) { flag(true); location.replace(toAdmin ? location.href : j.to); return; }
            if (j && j.again && !again) return run(true);   // (the challenge went stale while the prompt was open: once more, with a fresh one)
            flag(false); miss(); toPassword();
          });
      }).catch(function () { busy = false; flag(false); toPassword(); });   // (cancelled, no passkey on this device, or refused: the password, and no trying by itself next time)
    }
    // Can this device use a passkey at all? Built-in Face ID / fingerprint / PIN, or a phone nearby (a browser that can only take a USB key, such as a car's, can't).
    var can = PublicKeyCredential.isUserVerifyingPlatformAuthenticatorAvailable ? PublicKeyCredential.isUserVerifyingPlatformAuthenticatorAvailable().catch(function () { return false; }) : Promise.resolve(false);
    var caps = PublicKeyCredential.getClientCapabilities ? PublicKeyCredential.getClientCapabilities().catch(function () { return {}; }) : Promise.resolve({});
    Promise.all([can, caps]).then(function (r) {
      if (!(r[0] || (r[1] && (r[1].hybridTransport || r[1].passkeyPlatformAuthenticator)))) return;
      return fetch(url('challenge'), { credentials: 'same-origin', cache: 'no-store' }).then(function (x) { return x.json(); }).then(function (c) {
        if (!c || !c.ok) return;   // (this server can't take passkeys here: nothing changes)
        if (key) { key.hidden = false; box.form.classList.add('has-key'); key.addEventListener('click', function () { run(false); }); }
        box.addEventListener('keydown', function (e) { if (e.key === 'Enter' && box.value === '' && !busy) { e.preventDefault(); run(false); } });
        if (flagged()) run(false);
      });
    }).catch(function () {});
  })();
