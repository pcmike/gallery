  // The sort button: what comes first and in which order. A choice is kept in a cookie (so it follows the visitor from folder
  // to folder) and the page is loaded again, because the server puts the photos in order, the viewer's next/previous with them.
  (function () {
    const combo = document.getElementById('sort-combo');
    if (!combo) return;
    const pop = document.getElementById('sort-pop'), menu = document.getElementById('sort-menu-btn');
    const resetBtn = pop && pop.querySelector('.sort-reset');
    if (!pop || !menu || !resetBtn) return;
    const parse = function (text) {
      const parts = String(text).split('.');
      const s = { order: parts.shift() || 'name', desc: false, private: false, video: false, located: false };
      parts.forEach(function (p) { if (p in s && p !== 'order') s[p] = true; });
      return s;
    };
    const encode = function (s) { return [s.order].concat(['desc', 'private', 'video', 'located'].filter(function (k) { return s[k]; })).join('.'); };
    let spec = parse(combo.getAttribute('data-spec'));
    const paint = function () {
      pop.querySelectorAll('[data-order]').forEach(function (b) { b.setAttribute('aria-pressed', b.getAttribute('data-order') === (spec.order === 'modified' ? 'taken' : spec.order) ? 'true' : 'false'); });
      const dates = spec.order !== 'name';
      pop.querySelector('[data-dir="asc"]').textContent = dates ? 'Oldest first' : 'A to Z';
      pop.querySelector('[data-dir="desc"]').textContent = dates ? 'Newest first' : 'Z to A';
      pop.querySelectorAll('[data-dir]').forEach(function (b) { b.setAttribute('aria-pressed', (b.getAttribute('data-dir') === 'desc') === spec.desc ? 'true' : 'false'); });
      combo.querySelectorAll('.sort-flag').forEach(function (b) { b.setAttribute('aria-pressed', spec[b.getAttribute('data-flag')] ? 'true' : 'false'); });
    };
    const go = function (text) {
      const u = new URL(location.href);
      u.searchParams.delete('sort');
      const cookie = 'gallery_sort=' + (text === null ? '' : text) + '; path=' + combo.getAttribute('data-path') + '; max-age=' + (text === null ? 0 : 31536000) + '; SameSite=Lax' + (location.protocol === 'https:' ? '; Secure' : '');
      try { document.cookie = cookie; } catch (e) {}
      if (u.toString() === location.href) location.reload(); else location.assign(u.toString());
    };
    const close = function () { pop.hidden = true; menu.setAttribute('aria-expanded', 'false'); };
    menu.addEventListener('click', function (e) { e.stopPropagation(); const open = pop.hidden; pop.hidden = !open; menu.setAttribute('aria-expanded', open ? 'true' : 'false'); });
    pop.addEventListener('click', function (e) { e.stopPropagation(); });
    document.addEventListener('click', close);
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') close(); });
    pop.querySelectorAll('[data-order]').forEach(function (b) { b.addEventListener('click', function () { spec.order = b.getAttribute('data-order'); go(encode(spec)); }); });
    pop.querySelectorAll('[data-dir]').forEach(function (b) { b.addEventListener('click', function () { spec.desc = b.getAttribute('data-dir') === 'desc'; go(encode(spec)); }); });
    combo.querySelectorAll('.sort-flag').forEach(function (b) { b.addEventListener('click', function () { const k = b.getAttribute('data-flag'); spec[k] = !spec[k]; go(encode(spec)); }); });
    resetBtn.addEventListener('click', function () { go(null); });
    paint();
  })();
  // The owner's lock and star, on every tile and in the viewer: flip a photo between private and public, or make it its folder's
  // cover, with the admin's own save (a token is fetched first). The state lives in ownerState; every button is drawn from it.
  // A photo's privacy has up to three states. Its own setting is "private", "public" or "" (none: it follows its folder). Where a folder
  // above it is private ("inh") the lock goes round Folder (dashed) -> Private (kept on its own) -> Public -> Folder; elsewhere it is
  // Public <-> Private. lockKind() names what is drawn: own (solid red), inh (dashed, "Folder"), pub (open lock, public inside a
  // private folder) or none (an ordinary public photo).
  function lockKind(f) {
    const o = ownerState.own[f] || '';
    if (ownerState.unl && ownerState.unl[f]) return o === 'private' ? 'aoff' : 'aon';   // a photo in an Only me folder: there is no public or private, only whether its address works
    if (o === 'private') return 'own';
    if (o === 'public' && ownerState.inh[f]) return 'pub';
    return o === '' && ownerState.inh[f] ? 'inh' : 'none';
  }
  function nextOwn(f) {
    const o = ownerState.own[f] || '';
    if (ownerState.unl && ownerState.unl[f]) return o === 'private' ? 'inherit' : 'private';   // (address on <-> off)
    if (ownerState.inh[f]) return o === '' ? 'private' : (o === 'private' ? 'public' : 'inherit');
    return o === 'private' ? 'inherit' : 'private';
  }
  function setOwn(f, state) {
    ownerState.own[f] = state === 'inherit' ? '' : state;
    ownerState.priv[f] = state === 'private' || (state === 'inherit' && !!ownerState.inh[f]);
    privBannerRefresh();
  }
  // On a private folder's own page the banner says how many photos would stay private and how many would become public if it were
  // opened; it is asked for again after each change, so it always matches the locks.
  let bannerTimer = 0;
  function privBannerRefresh() {
    const el = document.getElementById('folder-priv-banner'); if (!el) return;
    clearTimeout(bannerTimer);
    bannerTimer = setTimeout(function () {
      fetch('?admin&folder=' + encodeURIComponent(el.getAttribute('data-folder')) + '&privcounts=1', { credentials: 'same-origin', cache: 'no-store' })
        .then(function (r) { return r.ok && (r.headers.get('content-type') || '').indexOf('json') >= 0 ? r.json() : null; })
        .then(function (j) {
          const c = j && j.counts, n = el.querySelector('.fpb-counts');
          const noun = el.getAttribute('data-noun') || 'photo', many = function (k) { return k + ' ' + noun + (k === 1 ? '' : 's'); };
          if (c && n) n.textContent = many(c.stay) + ' will stay private \u00b7 ' + many(c.open) + (c.open === 1 ? ' becomes' : ' become') + ' public when you open it';
        }).catch(function () {});
    }, 250);
  }
  function lockTitle(f) {
    const k = lockKind(f);
    if (k === 'aon') return 'Link on: anyone with this photo\u2019s link can open it. Press to switch it off';
    if (k === 'aoff') return 'Link off: this photo can\u2019t be opened by its link. Press to switch it on';
    if (k === 'inh') return 'Private because its folder is: press to keep it private on its own';
    if (k === 'pub') return 'Public, though its folder is private: press to follow the folder again';
    if (k === 'own') return ownerState.inh[f] ? 'Kept private on its own: press to make it public' : 'Private: press to make it public';
    return 'Public: press to make it private';
  }
  function lockSaid(f, state) {
    if (ownerState.unl && ownerState.unl[f]) return state === 'private' ? 'Link switched off' : 'Link switched on';
    if (state === 'private') return ownerState.inh[f] ? 'Kept private on its own' : 'Now private';
    if (state === 'public') return ownerState.inh[f] ? 'Public, though its folder is private' : 'Now public';
    return ownerState.inh[f] ? 'Follows its folder (private)' : 'Now public';
  }
  function ownerPaint() {
    if (!ownerState) return;
    document.querySelectorAll('.priv-toggle').forEach(function (b) {
      const f = b.getAttribute('data-file'), k = lockKind(f), addr = k === 'aon' || k === 'aoff', on = addr ? k === 'aoff' : !!ownerState.priv[f];
      b.classList.toggle('is-private', on); b.classList.toggle('is-folder', k === 'inh'); b.classList.toggle('is-addr', addr); b.setAttribute('aria-pressed', on ? 'true' : 'false');
      b.title = lockTitle(f); b.setAttribute('aria-label', b.title);
      b.innerHTML = '<svg class="ico" aria-hidden="true"><use href="#i-' + (on ? 'lock' : 'unlock') + '"></use></svg>' + (addr ? '' : (k === 'inh' ? '<span>Folder</span>' : (on ? '<span>Private</span>' : '')));
    });
    document.querySelectorAll('.cover-toggle').forEach(function (b) {
      const on = !!ownerState.cover[b.getAttribute('data-file')];
      b.classList.toggle('is-cover', on); b.setAttribute('aria-pressed', on ? 'true' : 'false');
      b.title = on ? 'This is the folder’s cover photo' : 'Make this the folder’s cover photo'; b.setAttribute('aria-label', b.title);
    });
    const file = files[current], lc = document.getElementById('lightbox-cover'), lp = document.getElementById('lightbox-private');
    if (lc && file !== undefined) {
      const on = !!ownerState.cover[file];
      lc.classList.toggle('on', on); lc.title = on ? 'This is the folder’s cover photo' : 'Make this the folder’s cover photo'; lc.setAttribute('aria-label', lc.title);
    }
    if (lp && file !== undefined) {
      const on = lockKind(file) === 'aoff' || (lockKind(file) !== 'aon' && !!ownerState.priv[file]);
      lp.classList.toggle('on', on); lp.classList.toggle('folder', lockKind(file) === 'inh'); lp.title = lockTitle(file); lp.setAttribute('aria-label', lp.title);
      lp.innerHTML = '<svg class="ico" aria-hidden="true"><use href="#i-' + (on ? 'lock' : 'unlock') + '"></use></svg>';
    }
  }
  // Files held back because they may be a private photo that was renamed (owner only; the files are private, so no visitor has them): a red ring and "Held back" on the tile, a strip above the
  // grid, and a dialog that settles each one (the same photo: it keeps the old settings and stays private; or a new photo: it becomes an ordinary one). Nothing changes until a button is pressed.
  function heldPaint() {
    if (!ownerState || !ownerState.held) return;
    const names = Object.keys(ownerState.held); if (!names.length) return;
    const cards = {}; document.querySelectorAll('.card[data-file]').forEach(function (c) { cards[c.getAttribute('data-file')] = c; });
    const mine = names.filter(function (f) { return cards[f]; });
    mine.forEach(function (f) {
      const c = cards[f]; if (c.classList.contains('is-held')) return;
      c.classList.add('is-held');
      const pill = document.createElement('button'); pill.type = 'button'; pill.className = 'held-pill'; pill.textContent = 'Held back'; pill.setAttribute('aria-label', 'Held back: decide what this file is');
      pill.addEventListener('click', function (e) { e.preventDefault(); e.stopPropagation(); openHeld(f); });
      c.appendChild(pill);
    });
    if (!mine.length || document.getElementById('held-strip')) return;
    const first = cards[mine[0]], grid = first.parentNode, strip = document.createElement('div');
    strip.id = 'held-strip'; strip.className = 'held-strip'; strip.setAttribute('role', 'status');
    const txt = document.createElement('div'); txt.className = 'held-text';
    const b = function (t) { const e = document.createElement('b'); e.textContent = t; return e; };
    if (mine.length === 1) {
      const h = ownerState.held[mine[0]], from = h.from.map(function (x) { return x.name; });
      txt.appendChild(b('1 photo is held back. ')); txt.appendChild(document.createTextNode('It looks like the private photo '));
      txt.appendChild(b(from.join(', '))); txt.appendChild(document.createTextNode(' renamed to ')); txt.appendChild(b(mine[0].slice(mine[0].lastIndexOf('/') + 1)));
      txt.appendChild(document.createTextNode('. Visitors cannot see it until you decide.'));
    } else {
      txt.appendChild(b(mine.length + ' photos are held back. ')); txt.appendChild(document.createTextNode('They may be private photos that were renamed. Visitors cannot see them until you decide.'));
    }
    const go = document.createElement('button'); go.type = 'button'; go.className = 'held-go'; go.textContent = 'Review…'; go.addEventListener('click', function () { openHeld(mine[0]); });
    strip.appendChild(txt); strip.appendChild(go);
    grid.parentNode.insertBefore(strip, grid);
    if (/[?&]held=1\b/.test(location.search)) cards[mine[0]].scrollIntoView({ block: 'center' });   // (arrived from the Health check or the Changes tab: the photo itself, not just the strip)
  }
  function openHeld(file) {
    const held = ownerState && ownerState.held ? ownerState.held : {}, order = Object.keys(held).filter(function (f) { return held[f]; });
    let at = Math.max(0, order.indexOf(file));
    const prev = document.activeElement, ov = document.createElement('div'); ov.className = 'held-overlay';
    const box = document.createElement('div'); box.className = 'held-dialog'; box.setAttribute('role', 'dialog'); box.setAttribute('aria-modal', 'true'); box.setAttribute('aria-labelledby', 'held-title');
    ov.appendChild(box); document.body.appendChild(ov);
    function close() { ov.remove(); document.removeEventListener('keydown', onKey, true); if (prev && prev.focus) try { prev.focus(); } catch (e) {} }
    function onKey(e) { if (e.key === 'Escape') { e.stopPropagation(); close(); } }
    document.addEventListener('keydown', onKey, true);
    ov.addEventListener('mousedown', function (e) { if (e.target === ov) close(); });
    function el(tag, cls, text) { const e = document.createElement(tag); if (cls) e.className = cls; if (text !== undefined) e.textContent = text; return e; }
    function post(f, choice, from, status) {
      const slash = f.lastIndexOf('/'), folder = slash < 0 ? '' : f.slice(0, slash), bare = f.slice(slash + 1), base = '?admin' + (folder ? '&folder=' + encodeURIComponent(folder) : '');
      status.textContent = 'Saving…';
      return fetch('?admin&csrf=1', { credentials: 'same-origin', cache: 'no-store' })
        .then(function (r) { if ((r.headers.get('content-type') || '').indexOf('json') < 0) throw new Error('signed out'); return r.json(); })
        .then(function (j) {
          const body = new URLSearchParams(); body.set('csrf_token', j.token); body.set('action', 'held_resolve'); body.set('file', bare); body.set('choice', choice); if (from) body.set('from', from);
          return fetch(base, { method: 'POST', credentials: 'same-origin', body: body.toString(), headers: { 'X-Requested-With': 'gallery-fetch', 'Content-Type': 'application/x-www-form-urlencoded' } });
        })
        .then(function (r) { if ((r.headers.get('content-type') || '').indexOf('json') < 0) throw new Error('signed out'); return r.json(); })
        .then(function (j) { if (!j.ok) throw new Error(j.text || 'not saved'); location.reload(); })
        .catch(function (err) { status.textContent = err && err.message === 'signed out' ? 'Your admin session ended: sign in again.' : 'Not saved: ' + (err && err.message ? err.message : 'try again'); });
    }
    function draw() {
      const f = order[at], h = held[f], bare = f.slice(f.lastIndexOf('/') + 1), img = [].find.call(document.querySelectorAll('.card[data-file]'), function (c) { return c.getAttribute('data-file') === f; });
      box.textContent = '';
      const other = !!(h.from[0] && h.from[0].path), copy = other && h.from.length === 1 && h.from[0].there;   // (a photo of another folder: moved here, or copied while it is still there)
      box.appendChild(el('h2', 'held-title', other ? (copy ? 'Is this a copy of a private photo?' : 'Is this a private photo moved from another folder?') : 'Is this the private photo you renamed?')).id = 'held-title';
      const row = el('div', 'held-row');
      const im = img ? img.querySelector('img') : null; if (im) { const t = el('img', 'held-thumb'); t.src = im.currentSrc || im.src; t.alt = ''; row.appendChild(t); }
      const say = el('div', 'held-say');
      const p1 = el('p'); p1.appendChild(el('b', '', bare)); p1.appendChild(document.createTextNode(other ? ' appeared in this folder.' : ' appeared in this folder with a new date.')); say.appendChild(p1);
      const p2 = el('p'); h.from.forEach(function (x, i) { if (i) p2.appendChild(document.createTextNode(', ')); p2.appendChild(el('b', '', x.path || x.name)); });
      p2.appendChild(document.createTextNode(' (private' + (h.from.length === 1 && h.from[0].caption ? ', caption “' + h.from[0].caption + '”' : '') + ') ' + (copy ? 'is still in its folder: this may be a copy of it.' : other ? 'is gone from its folder: this may be it, moved here.' : 'disappeared at about the same time.') + ' The new file is ' + h.size + ', the same size.')); say.appendChild(p2);
      row.appendChild(say); box.appendChild(row);
      let sel = null;
      if (h.from.length > 1) { const l = el('label', 'held-which', 'Which old photo was it? '); sel = document.createElement('select'); h.from.forEach(function (x) { const o = document.createElement('option'); o.value = x.name; o.textContent = x.path || x.name; sel.appendChild(o); }); l.appendChild(sel); box.appendChild(l); }
      box.appendChild(el('p', 'held-note', 'Until you decide, visitors cannot see ' + bare + '.'));
      const status = el('p', 'held-status'); status.setAttribute('role', 'status');
      const same = el('button', 'held-same'); same.type = 'button'; same.appendChild(el('b', '', 'Yes, same photo — keep it private')); same.appendChild(el('span', '', copy ? bare + ' gets that photo’s private mark and caption.' : 'Its private mark and caption move to ' + bare + '.'));
      const neu = el('button', 'held-new'); neu.type = 'button'; neu.appendChild(el('b', '', 'No, a new photo — make it public')); neu.appendChild(el('span', '', copy ? 'The other photo is left as it is.' : 'The old photo’s settings are dropped (they stay readable in the Changes tab).'));
      const later = el('button', 'held-later', 'Decide later'); later.type = 'button';
      same.addEventListener('click', function () { post(f, 'same', sel ? sel.value : '', status); });
      neu.addEventListener('click', function () { post(f, 'new', sel ? sel.value : '', status); });
      later.addEventListener('click', close);
      const btns = el('div', 'held-btns'); btns.appendChild(same); btns.appendChild(neu); btns.appendChild(later);
      if (order.length > 1) { const nx = el('button', 'held-next', 'Next (' + (at + 1) + ' of ' + order.length + ')'); nx.type = 'button'; nx.addEventListener('click', function () { at = (at + 1) % order.length; draw(); }); btns.appendChild(nx); }
      box.appendChild(status); box.appendChild(btns);
      same.focus();
    }
    draw();
  }
  heldPaint();
  document.addEventListener('click', function (e) {
    const btn = e.target.closest ? e.target.closest('.priv-toggle, .cover-toggle, [data-owner]') : null;
    if (!btn || !ownerState) return;
    e.preventDefault(); e.stopPropagation();
    if (btn.classList.contains('busy')) return;
    const act = btn.hasAttribute('data-owner') ? btn.getAttribute('data-owner') : (btn.classList.contains('cover-toggle') ? 'cover' : 'private');
    const file = btn.hasAttribute('data-owner') ? files[current] : btn.getAttribute('data-file');
    const slash = file.lastIndexOf('/'), folder = slash < 0 ? '' : file.slice(0, slash), bare = file.slice(slash + 1);
    const say = function (text) {
      const t = document.getElementById(lightbox.classList.contains('open') ? 'lightbox-toast' : 'owner-toast'); if (!t) return;
      t.textContent = text; t.hidden = false; clearTimeout(say.timer); say.timer = setTimeout(function () { t.hidden = true; }, 3500);
    };
    const nextState = act === 'private' ? nextOwn(file) : '';
    if (act === 'cover' && ownerState.cover[file]) { say('Already this folder’s cover photo'); return; }
    btn.classList.add('busy');
    const base = '?admin' + (folder ? '&folder=' + encodeURIComponent(folder) : '');
    fetch('?admin&csrf=1', { credentials: 'same-origin', cache: 'no-store' })
      .then(function (r) { if ((r.headers.get('content-type') || '').indexOf('json') < 0) throw new Error('signed out'); return r.json(); })
      .then(function (j) {
        const body = new URLSearchParams();
        body.set('csrf_token', j.token); body.set('file', bare);
        if (act === 'cover') body.set('action', 'set_cover');
        else { body.set('action', 'set_item_flag'); body.set('flag', 'private'); body.set('state', nextState); }
        return fetch(base, { method: 'POST', credentials: 'same-origin', body: body.toString(), headers: { 'X-Requested-With': 'gallery-fetch', 'Content-Type': 'application/x-www-form-urlencoded' } });
      })
      .then(function (r) { if ((r.headers.get('content-type') || '').indexOf('json') < 0) throw new Error('signed out'); return r.json(); })
      .then(function (j) {
        if (!j.ok) throw new Error(j.text || 'not saved');
        if (act === 'cover') {
          files.forEach(function (f) { if (folderOf(f) === folder) ownerState.cover[f] = false; });
          ownerState.cover[file] = true;
          say('Now the folder’s cover photo');
        } else {
          setOwn(file, nextState);
          say(lockSaid(file, nextState));
        }
        ownerPaint();
      })
      .catch(function (err) { say(err && err.message === 'signed out' ? 'Your admin session ended: sign in again' : 'Not saved: ' + (err && err.message ? err.message : 'try again')); })
      .then(function () { btn.classList.remove('busy'); });
  }, true);
