/* -----------------------------------------------------------------------
 * Photos moved into another folder (FTP, a sync tool, mv). The rename check (items_rename_compute) follows a photo inside its own folder;
 * this follows it across folders.
 *
 * Privacy is decided every time a folder's settings are read (items_read), not once: in a folder, a media file that is not itself private
 * and has the exact size of a photo that is private on its own somewhere in the gallery, changed (ctime: a move, a copy, a rename, a write)
 * at or after the moment that photo was written down as private, is treated as private and held back, for the owner to decide (Same photo /
 * A new photo), unless the owner already said this very file is a new photo (its fingerprint in the entry's notCopy). Because it is worked
 * out on every read, nothing can be missed: not the order in which folders are looked at, not two requests at once, not a folder whose
 * settings can't be written (the hold then lives in memory, request after request), not a file that landed on a name the folder already
 * knew. The held marker is also written into the folder's settings when it can be, so the owner is told; it names the photo the file may be
 * by its path, "/Folder/name.jpg" (a slash first: no file in a folder can have such a name). (A copy still being written has another size
 * until it is whole: someone asking for it in those seconds can get the part written so far. That is said in the guide.)
 * A photo private only because of its folder is not watched: a move out of a private folder is the owner's choice.
 *
 * Settings follow a moved photo through two small lists beside index.php (guarded data files):
 *   .gallery-moves.php     priv: folder => name => [size, since] of every photo private on its own (and every held file);
 *                          lost: folder => name => {fp, at, e[, h]}: a photo with settings gone from its folder (its entry waits 14 days);
 *                          gone: folder => since when a folder in the lists is missing (after 14 days its lines are dropped);
 *                          sig:  folder => a checksum of its line in the index (so the index is read only when it has to change);
 *                          keep: "folder\0name" => [when, size, since]: a private photo's size watched on its own (a hold that could not be
 *                          saved names it, or the owner forgot its caption), whatever becomes of its own line, for 14 days after
 *                          "when" (a hold that still needs it, while the photo is still private, renews it once a day).
 *   .gallery-moves-idx.php folder => name => [fingerprint, hash]: every photo with settings (the hash of its first 64 KB, for one a link
 *                          names). Read only when a folder has names it had not seen before, or to write it.
 * A file with no settings whose fingerprint (size and modified time) is the one of exactly one lost photo is that photo: its settings go to
 * the new folder and name (moves_carry), and the links, collections and covers that named it follow (a photo a link names only when the
 * first 64 KB match too). A new name whose fingerprint is in the index for a photo gone from its folder makes the gallery look at that
 * folder at once (a folder left with no photos is never looked at otherwise), so either order ends in the carry.
 * ----------------------------------------------------------------------- */

function moves_path() { return __DIR__ . '/.gallery-moves.php'; }
function moves_idx_path() { return __DIR__ . '/.gallery-moves-idx.php'; }
function moves_default() { return ['v' => 2, 'priv' => [], 'lost' => [], 'gone' => [], 'sig' => [], 'keep' => []]; }
/** A file changed less than this many seconds ago is not written down as seen (it may still be arriving: it is looked at again). */
function moves_young_seconds() { return 10; }

/** The list as it is now, read once per request ($reset after a write). An empty file is a missing one (a save cut off before it began).
 *  A list that is missing is made again from the folders; one that can't be read is made again in memory, every request, and the owner is
 *  told (Health): the protection never switches itself off. */
function moves_state($reset = false) {
    static $memo = null;
    if ($reset) { $memo = null; return null; }
    if ($memo !== null) return $memo;
    if (isset($GLOBALS['__moves_kept'])) return $memo = $GLOBALS['__moves_kept'];
    $GLOBALS['__moves_ver'] = ($GLOBALS['__moves_ver'] ?? 0) + 1;   // (what was worked out from the list is worked out again)
    $path = moves_path(); $st = 'missing'; $d = null;
    if (is_file($path) && (int) @filesize($path) > 0) {
        if (!is_readable($path) || !is_writable($path)) $st = 'broken';   // (one that can't be read, or can't be kept up to date, is not trusted: it is made again, every request)
        else [$st, $d] = json_file_load($path, moves_default());
        if ($st !== 'broken' && (!is_array($d['priv'] ?? null) || !is_array($d['lost'] ?? null))) $st = 'broken';   // (a file of another shape)
    } elseif (is_file($path) || is_link($path)) $st = (int) @filesize($path) === 0 && !is_link($path) ? 'missing' : 'broken';
    if ($st === 'broken') {
        $ro = is_file($path) && !is_link($path) && is_readable($path) && !is_writable($path);
        if ($ro) $GLOBALS['__moves_unwritable'] = true; else $GLOBALS['__moves_broken'] = true;
        // made again from the folders, with a time that is not known taken as "always" (it can't be kept, so it can't start from now); kept a
        // minute in the top folder's cache, so it is not made again on every request
        $dir = $GLOBALS['dir'] ?? null; $note = $dir !== null ? rename_side_path($dir) : null;
        $c = $note !== null && is_file($note) ? (json_file_read($note, [])['movesRebuilt'] ?? null) : null;
        if (is_array($c) && time() - (int) ($c[0] ?? 0) < 60 && is_array($c[1] ?? null)) $memo = array_replace(moves_default(), $c[1]);
        else {
            $memo = moves_rebuild(true);
            if ($ro && is_array($old = json_file_read($path, [])) && is_array($old['priv'] ?? null)) {   // (a list that is only read-only still knows its own lines: they win, being older)
                foreach (['priv', 'lost', 'keep'] as $k) if (is_array($old[$k] ?? null)) foreach ($old[$k] as $rel => $v) $memo[$k][$rel] = is_array($v) && is_array($memo[$k][$rel] ?? null) ? $v + $memo[$k][$rel] : $v;
            }
            if ($note !== null && is_dir(dirname($note))) { $fb = $GLOBALS['__data_write_failed'] ?? false; $mm = $memo; json_file_update($note, ['v' => 1, 'dm' => null, 'fp' => []], function (&$d) use ($mm) { $d['movesRebuilt'] = [time(), $mm]; }); $GLOBALS['__data_write_failed'] = $fb; }
        }
        $GLOBALS['__moves_kept'] = $memo;
        return $memo;
    }
    if ($st === 'missing') {
        // a gallery with no settings anywhere writes no list (nothing to watch); that it has none is remembered in its cache for a minute, so it is not walked on every request
        $dir = $GLOBALS['dir'] ?? null; $note = $dir !== null ? rename_side_path($dir) : null;
        if ($note !== null && is_file($note) && time() - (int) (json_file_read($note, [])['movesNone'] ?? 0) < 60) return $memo = moves_default();
        $memo = moves_rebuild(false);
        if (!empty($GLOBALS['__moves_found'])) moves_write_whole($memo);   // (once: a gallery is not walked on every request)
        elseif ($note !== null && (is_dir(dirname($note)) || (ENABLE_THUMBNAIL_CACHE && @mkdir(dirname($note), 0755)))) {   // (with the thumbnail cache off no cache folder is made for this)
            $fb = $GLOBALS['__data_write_failed'] ?? false; json_file_update($note, ['v' => 1, 'dm' => null, 'fp' => []], function (&$d) { $d['movesNone'] = time(); }); $GLOBALS['__data_write_failed'] = $fb; }
        return $memo;
    }
    $memo = moves_clean($d);
    return $memo;
}

/** A list as read, with anything not of the shape the gallery writes left out (a file edited by hand): lines are arrays, names are text. */
function moves_clean($d) {
    $o = moves_default();
    foreach (['priv', 'lost'] as $k) foreach ((array) ($d[$k] ?? []) as $rel => $names) if (is_array($names)) foreach ($names as $n => $v) if (is_array($v) && is_string($n) && $n !== '') {
        if ($k === 'priv' && (!is_numeric($v[0] ?? null) || !is_numeric($v[1] ?? null))) continue;
        if ($k === 'lost' && (!is_string($v['fp'] ?? null) || !is_array($v['e'] ?? null))) continue;
        $o[$k][(string) $rel][$n] = $k === 'priv' ? [(int) $v[0], (int) $v[1]] : $v;
    }
    foreach (['gone', 'sig'] as $k) foreach ((array) ($d[$k] ?? []) as $rel => $v) if (is_scalar($v)) $o[$k][(string) $rel] = $v;
    foreach ((array) ($d['keep'] ?? []) as $kk => $v) if (is_array($v) && is_numeric($v[0] ?? null)) $o['keep'][(string) $kk] = [(int) $v[0], (int) ($v[1] ?? 0), (int) ($v[2] ?? 0)];
    return $o;
}

/** A save of a folder's settings: a list made again from the folders (where the list can't be used) is made again, not taken from the minute's copy. */
function moves_rebuild_forget() {
    if (empty($GLOBALS['__moves_broken']) && empty($GLOBALS['__moves_unwritable']) && !isset($GLOBALS['__moves_kept'])) return;
    unset($GLOBALS['__moves_kept']); moves_state(true);
    $dir = $GLOBALS['dir'] ?? null; $note = $dir !== null ? rename_side_path($dir) : null;
    if ($note !== null && is_file($note)) { $fb = $GLOBALS['__data_write_failed'] ?? false; json_file_update($note, ['v' => 1, 'dm' => null, 'fp' => []], function (&$d) { unset($d['movesRebuilt']); }); $GLOBALS['__data_write_failed'] = $fb; }
}

/** The list made again from the folders' own settings: every photo private on its own (or held), with "since" taken from when its fingerprint
 *  was first written down (earlier than when it was made private, never later: more files are held, never fewer). Lost photos are not made
 *  again (their folders find them again at their next look). Bounded like the scan. */
function moves_rebuild($unknownIsAlways) {
    $out = moves_default(); $GLOBALS['__moves_found'] = false; $traces = is_file(moves_idx_path()); $unknown = []; $fromSide = [];
    $dir = $GLOBALS['dir'] ?? null; if ($dir === null) return $out;
    $roots = ['' => $dir]; foreach (gallery_mounts() as $name => $real) $roots[(string) $name] = (string) $real;
    $seen = 0; $now = time();
    foreach ($roots as $base => $real) {
        $stack = [[$base, $real]];
        while ($stack && $seen < SCAN_MAX_FOLDERS) {
            [$rel, $path] = array_pop($stack); $seen++;
            if (is_file(items_path($path))) {
                $GLOBALS['__moves_found'] = true;
                [$st, $d] = json_file_load(items_path($path), items_default());
                $side = rename_side_load($path);
                if (!$traces && is_file(rename_side_path($path)) && isset(json_file_read(rename_side_path($path), [])['seen'])) $traces = true;   // (this version has run here before: a list was lost, not never made)
                if ($st !== 'broken') foreach ((array) ($d['items'] ?? []) as $n => $e) {
                    if (!is_array($e)) continue;
                    if (($e['restriction'] ?? '') !== 'private') continue;
                    $fp = (string) ($side['fp'][$n][0] ?? ''); if ($fp === '' && is_file($path . '/' . $n)) $fp = file_fingerprint($path . '/' . $n);
                    $size = (int) explode('-', $fp)[0]; if ($size <= 0) continue;
                    $since = (int) ($e['held']['at'] ?? 0);
                    if ($since <= 0) { $since = (int) ($side['fp'][$n][1] ?? 0); $fromSide[] = [(string) $rel, (string) $n]; }   // (when its fingerprint was first written down: but a cache made again later says later)
                    $out['priv'][(string) $rel][(string) $n] = [$size, $since > 0 ? min($since, $now) : 0];
                    if ($since <= 0) $unknown[] = [(string) $rel, (string) $n];
                }
            }
            foreach ((array) @scandir($path) as $c) {
                if (!is_string($c) || $c === '' || $c[0] === '.' || in_array($c, SCAN_SKIP_FOLDERS, true) || !name_is_text($c)) continue;
                $cp = $path . '/' . $c;
                if (is_link($cp) || !is_dir($cp)) continue;
                $stack[] = [$rel === '' ? $c : $rel . '/' . $c, $cp];
            }
        }
    }
    // a time nobody wrote down: "always" (every file of that size is held) when the list was lost or can't be kept; from the next second only on
    // a gallery where this version never ran (its photos were there before: nothing old is held)
    if (!$unknownIsAlways && !$traces) foreach ($unknown as [$rel, $n]) $out['priv'][$rel][$n][1] = $now + 1;
    if ($unknownIsAlways || $traces) foreach ($fromSide as [$rel, $n]) $out['priv'][$rel][$n][1] = 0;   // (a list was lost, or can't be kept: a cache's time is not trusted, it may have been made again since)
    return $out;
}

/** A list made again that could not be written: used as it is for the rest of this request (and made again by the next). */
function moves_state_keep(array $d) { $GLOBALS['__moves_kept'] = $d; $GLOBALS['__moves_unwritable'] = true; }

function moves_write_whole(array $d) {
    $ok = moves_update(function (&$x) use ($d) { foreach (['priv', 'lost', 'gone', 'sig', 'keep'] as $k) if (empty($x[$k])) $x[$k] = $d[$k]; });
    if (!$ok) moves_state_keep($d);   // (it can't be written: what was made is used for the rest of this request)
    return $ok;
}

/** Saves a change to the list (never over one that can't be read). The save's own failure is noted for Health, not passed on as the
 *  owner's save failing. */
function moves_update($modifier) {
    if (!empty($GLOBALS['__moves_broken'])) return false;
    $before = $GLOBALS['__data_write_failed'] ?? false; $GLOBALS['__data_write_failed'] = false;
    json_file_update(moves_path(), moves_default(), function (&$d) use ($modifier) {
        foreach (['priv', 'lost', 'gone', 'sig', 'keep'] as $k) if (!is_array($d[$k] ?? null)) $d[$k] = [];
        unset($d['arr'], $d['idx']);   // (an earlier shape of this list during 2.6.8's making)
        $d['v'] = 2;
        $modifier($d);
        moves_prune($d);
    }, true);
    $ok = empty($GLOBALS['__data_write_failed']); $GLOBALS['__data_write_failed'] = $before;
    if (!$ok) $GLOBALS['__moves_unwritable'] = true;
    moves_state(true);
    return $ok;
}

/** Lost photos older than the rename check's grace are forgotten; the lines of a folder missing for that long are dropped. */
function moves_prune(array &$d) {
    $now = time(); $old = $now - rename_grace_seconds();
    foreach ($d['lost'] as $rel => $names) {
        if (!is_array($names)) { unset($d['lost'][$rel]); continue; }
        foreach ($names as $n => $r) if (!is_array($r) || (int) ($r['at'] ?? 0) < $old) unset($d['lost'][$rel][$n]);
        if (!$d['lost'][$rel]) unset($d['lost'][$rel]);
    }
    foreach ($d['keep'] as $k => $t) if (!is_array($t) || (int) ($t[0] ?? 0) < $old) unset($d['keep'][$k]);
    foreach (array_unique(array_merge(array_keys($d['priv']), array_keys($d['lost']), array_keys($d['gone']))) as $rel) {
        $rel = (string) $rel;
        if (moves_real($rel) !== null) { unset($d['gone'][$rel]); continue; }
        if (!isset($d['gone'][$rel])) $d['gone'][$rel] = $now;
        elseif ((int) $d['gone'][$rel] < $old) unset($d['gone'][$rel], $d['priv'][$rel], $d['lost'][$rel], $d['sig'][$rel]);
    }
}

/** The index of fingerprints (read only when needed). */
function moves_idx($reset = false) {
    static $memo = null;
    if ($reset) { $memo = null; return null; }
    if ($memo === null) {
        $memo = [];
        if (is_file(moves_idx_path()) && (int) @filesize(moves_idx_path()) > 0) { [$st, $d] = json_file_load(moves_idx_path(), ['v' => 1, 'idx' => []]); if ($st !== 'broken' && is_array($d['idx'] ?? null)) $memo = $d['idx']; }
    }
    return $memo;
}

function moves_idx_set($rel, array $lines) {
    $before = $GLOBALS['__data_write_failed'] ?? false;
    json_file_update(moves_idx_path(), ['v' => 1, 'idx' => []], function (&$d) use ($rel, $lines) {
        if (!is_array($d['idx'] ?? null)) $d['idx'] = [];
        if ($lines) $d['idx'][$rel] = $lines; else unset($d['idx'][$rel]);
        foreach (array_keys($d['idx']) as $r) if (moves_real((string) $r) === null && !isset(moves_state()['gone'][$r])) unset($d['idx'][$r]);
    }, true);
    $GLOBALS['__data_write_failed'] = $before;
    moves_idx(true);
}

/** A folder's path inside the gallery ('' is the top, a mapped place under its name), or null for a folder that is neither. */
function moves_rel($folderPath) {
    $dir = $GLOBALS['dir'] ?? null; if ($dir === null) return null;
    if ($folderPath === $dir || rtrim((string) (realpath($folderPath) ?: $folderPath), '/') === rtrim((string) (realpath($dir) ?: $dir), '/')) return '';
    $r = scan_path_as_named($folderPath . '/x');
    if ($r === '' || $r[0] === '/' || substr($r, -2) !== '/x') return null;
    return substr($r, 0, -2);
}

/** The real folder of a path inside the gallery, or null: only a well-formed path (no empty, "." or ".." part) whose folder is the gallery's
 *  own or a mapped place's (it reads back as the same path). */
function moves_real($rel) {
    $dir = $GLOBALS['dir'] ?? null; if ($dir === null || !is_string($rel)) return null;
    if ($rel === '') return $dir;
    foreach (explode('/', $rel) as $part) if ($part === '' || $part === '.' || $part === '..' || $part[0] === '.') return null;
    $r = resolve_real_path($dir, $rel);
    if (!is_string($r) || $r === '' || !is_dir($r) || is_link($r)) return null;
    return moves_rel($r) === $rel ? $r : null;
}

/** The path a held marker uses for a photo in another folder: a slash first, so it can never be a file's own name. */
function moves_held_name($rel, $name) { return '/' . ($rel === '' ? '' : $rel . '/') . $name; }

/** [folder path, name] of a held marker's path ("/Folder/a.jpg"), or null for a plain name (a photo of the same folder) or a path that is not well formed. */
function moves_held_parts($from) {
    if (!is_string($from) || $from === '' || $from[0] !== '/') return null;
    $p = substr($from, 1); $i = strrpos($p, '/');
    [$rel, $name] = $i === false ? ['', $p] : [substr($p, 0, $i), substr($p, $i + 1)];
    if ($name === '' || $name[0] === '.' || $name === '..') return null;
    if ($rel !== '') foreach (explode('/', $rel) as $part) if ($part === '' || $part === '.' || $part === '..') return null;
    return [$rel, $name];
}

/** size => [[folder, name, since], ...] of the photos private on their own (and held files), for this request. */
function moves_priv_by_size() {
    static $memo = null, $ver = -1;
    $s = moves_state();
    if ($memo !== null && $ver === ($GLOBALS['__moves_ver'] ?? 0)) return $memo;
    $memo = []; $ver = $GLOBALS['__moves_ver'] ?? 0; $have = [];
    foreach ((array) $s['priv'] as $rel => $names) if (is_array($names)) foreach ($names as $n => $v) if (is_array($v) && (int) ($v[0] ?? 0) > 0) { $memo[(int) $v[0]][] = [(string) $rel, (string) $n, (int) ($v[1] ?? 0)]; $have[$rel . "\0" . $n . "\0" . (int) $v[0]] = true; }
    foreach ((array) ($s['keep'] ?? []) as $k => $t) {   // (sizes watched on their own: see keep)
        if (!is_array($t) || (int) ($t[1] ?? 0) <= 0 || isset($have[$k . "\0" . (int) $t[1]]) || strpos((string) $k, "\0") === false) continue;
        [$rel, $n] = explode("\0", (string) $k, 2);
        $memo[(int) $t[1]][] = [$rel, $n, (int) ($t[2] ?? 0)];
    }
    return $memo;
}

/** A request for one file (a picture, an original, a video, its information, a view): only that file of its folder needs looking at. Its name
 *  when $rel is that file's folder, else null (every file of the folder is looked at). */
function moves_one_file($rel) {
    static $one = false;
    if ($one === false) {
        $one = null;
        $route = request_route(); $p = ['img' => isset($_GET['video']) ? 'video' : 'img', 'original' => 'original', 'strip' => 'strip', 'preview' => 'preview', 'photoinfo' => 'photoinfo', 'track' => 'track'][$route] ?? null;
        $v = $p !== null ? ($_GET[$p] ?? null) : null;
        if (is_string($v) && $v !== '' && strpos($v, "\0") === false) {
            $v = trim(str_replace('\\', '/', $v), '/'); $i = strrpos($v, '/');
            $one = [$i === false ? '' : substr($v, 0, $i), $i === false ? $v : substr($v, $i + 1)];
        }
    }
    return $one !== null && $one[0] === $rel && $one[1] !== '' && $one[1][0] !== '.' ? $one[1] : null;
}

/** The hash a link-named photo is known by besides its fingerprint: its first 64 KB. */
function moves_head_hash($path) {
    $h = @fopen($path, 'rb'); if (!$h) return '';
    $b = (string) @fread($h, 65536); fclose($h);
    return $b === '' ? '' : md5($b);
}

/**
 * Called by items_dir_pass with what it worked out for a folder ($fp: name => [fingerprint, since] from the rename check's record): writes
 * down this folder's private sizes, its lost photos and its line in the index, when they differ from what is there. A photo that was in the
 * lists and is gone from a folder that could not write its fingerprint down becomes a lost photo here, from what the lists knew.
 */
function moves_sync_folder($folderPath, array $items, array $fp) {
    static $done = [];
    $key = $folderPath . "\0" . md5(json_encode([$items, $fp]));
    if (isset($done[$key])) return;
    $done[$key] = true;
    $rel = moves_rel($folderPath); if ($rel === null) return;
    $s = moves_state();
    if (!$items && empty($s['priv'][$rel]) && empty($s['lost'][$rel]) && empty($s['sig'][$rel])) return;
    $hadPriv = is_array($s['priv'][$rel] ?? null) ? $s['priv'][$rel] : [];
    $hadLost = is_array($s['lost'][$rel] ?? null) ? $s['lost'][$rel] : [];
    $now = time();
    $priv = []; $lost = []; $idx = []; $idxNeed = false; $gone = [];
    foreach ($items as $n => $e) {
        if (!is_array($e)) continue;
        $there = is_file($folderPath . '/' . $n);
        $f = (string) ($fp[$n][0] ?? '');
        if ($f === '' && $there) $f = file_fingerprint($folderPath . '/' . $n);
        if (!$there && $f === '' && empty($e['waiting'])) { $gone[$n] = $e; continue; }   // (gone, and this folder could not write its fingerprint down: see below)
        $size = (int) explode('-', $f)[0];
        if (($e['restriction'] ?? '') === 'private' && $size > 0) {
            $since = isset($hadPriv[$n][0]) && (int) $hadPriv[$n][0] === $size ? (int) $hadPriv[$n][1] : (!empty($e['held']['at']) ? (int) $e['held']['at'] + 1 : $now + 1);   // (from the next second: a file changed in this very second can't be told from one that was there)
            if (!isset($hadPriv[$n][0]) || (int) $hadPriv[$n][0] !== $size) foreach ($hadPriv as $on => $ov) if (!isset($items[$on]) && is_array($ov) && (int) ($ov[0] ?? 0) === $size) $since = min($since, (int) ($ov[1] ?? $since));   // (renamed here: it keeps its time)
            $priv[$n] = [$size, $since];
        }
        if (!empty($e['waiting']) && $f !== '') { $lost[$n] = ['fp' => $f, 'at' => (int) ($e['waitingAt'] ?? $now), 'e' => $e]; if (isset($hadLost[$n]['h'])) $lost[$n]['h'] = $hadLost[$n]['h']; continue; }
        if ($there && $f !== '') { $idx[$n] = [$f, '']; if (!empty($e['linked'])) $idxNeed = true; }
    }
    // a photo gone from a folder that has no fingerprint for it: the lists keep it (its size watched, its entry ready to follow it) for the 14 days
    if ($gone) {
        $oldIdx = moves_idx()[$rel] ?? [];
        foreach ($gone as $n => $e) {
            if (isset($hadLost[$n])) { $lost[$n] = $hadLost[$n]; if (isset($hadPriv[$n])) $priv[$n] = $hadPriv[$n]; continue; }
            $f = (string) ($oldIdx[$n][0] ?? '');
            if ($f === '') { if (isset($hadPriv[$n])) $priv[$n] = $hadPriv[$n]; continue; }
            $lost[$n] = ['fp' => $f, 'at' => $now, 'e' => $e]; if (($oldIdx[$n][1] ?? '') !== '') $lost[$n]['h'] = $oldIdx[$n][1];
            if (isset($hadPriv[$n])) $priv[$n] = $hadPriv[$n];
        }
    }
    // a link-named photo is known by its first 64 KB too (read once, kept while its fingerprint stays)
    if ($idxNeed) {
        $oldIdx = moves_idx()[$rel] ?? [];
        foreach ($idx as $n => $v) if (!empty($items[$n]['linked'])) $idx[$n][1] = (($oldIdx[$n][0] ?? '') === $v[0] && ($oldIdx[$n][1] ?? '') !== '') ? $oldIdx[$n][1] : moves_head_hash($folderPath . '/' . $n);
    }
    foreach ($lost as $n => $r) if (!isset($r['h'])) { $oi = moves_idx()[$rel][$n] ?? null; if (is_array($oi) && ($oi[0] ?? '') === $r['fp'] && ($oi[1] ?? '') !== '') $lost[$n]['h'] = $oi[1]; }
    $sig = $idx ? md5(json_encode(array_map(function ($v) { return $v[0]; }, $idx))) : '';
    $hadSig = (string) ($s['sig'][$rel] ?? '');
    if ($sig !== $hadSig || ($idxNeed && $sig !== '')) {
        $cur = moves_idx()[$rel] ?? [];
        if ($cur != $idx) moves_idx_set($rel, $idx);
    }
    // a private photo whose file now has the size of another private photo (a copy written over it): held, as a new file of that size would be
    $byP = moves_priv_by_size(); $mark = [];
    foreach ($priv as $n => $v) if (isset($hadPriv[$n][0]) && (int) $hadPriv[$n][0] !== $v[0] && empty($items[$n]['held'])) foreach ($byP[$v[0]] ?? [] as [$pr, $pn]) if (!($pr === $rel && $pn === $n)) $mark[$n][] = moves_held_name($pr, $pn);
    if ($mark) {
        $qb = $GLOBALS['__moves_quiet'] ?? false; $GLOBALS['__moves_quiet'] = true;
        $fb = $GLOBALS['__data_write_failed'] ?? false;
        $GLOBALS['__moves_marked'][$folderPath] = true;   // (the answer being worked out read the folder before this: it reads it again, see moves_folder_check)
        items_update($folderPath, function (&$d) use ($mark, $now) { foreach ($mark as $n => $from) if (is_array($d['items'][$n] ?? null) && ($d['items'][$n]['restriction'] ?? '') === 'private') $d['items'][$n]['held'] = ['from' => array_values(array_unique(array_merge((array) ($d['items'][$n]['held']['from'] ?? []), $from))), 'at' => $now, 'was' => 'private']; });   // ("was": it was private before: "a new photo" leaves it private)
        $GLOBALS['__data_write_failed'] = $fb; $GLOBALS['__moves_quiet'] = $qb;
    }
    $lostCmp = function ($l) { return array_map(function ($r) { return [(string) ($r['fp'] ?? ''), $r['e'] ?? null]; }, $l); };
    if ($priv == $hadPriv && $lostCmp($lost) == $lostCmp($hadLost) && $sig === $hadSig) return;
    moves_update(function (&$d) use ($rel, $priv, $lost, $sig) {
        if ($priv) $d['priv'][$rel] = $priv; else unset($d['priv'][$rel]);
        if ($lost) $d['lost'][$rel] = $lost; else unset($d['lost'][$rel]);
        if ($sig !== '') $d['sig'][$rel] = $sig; else unset($d['sig'][$rel]);
    });
    // the Changes tab: what was typed for a photo that has just gone missing is shown at once (on its REMOVED line, kept until its 14 days end); one that is back says so
    foreach ($lost as $n => $r) if (!isset($hadLost[$n])) changes_kept_add($rel, $n, $r['e'], (int) $r['at']);
    foreach ($hadLost as $n => $r) if (!isset($lost[$n]) && is_file($folderPath . '/' . $n)) changes_kept_state($rel, $n, 'back');
}

/**
 * Called by items_read for every folder, every time: the holds (worked out from the sizes), the carries (a lost photo's fingerprint), and
 * the look at names not seen before (the index). Returns the folder's data as visitors may be shown it.
 */
function moves_folder_check($folderPath, $data) {
    static $busy = false, $memo = [];
    if ($busy) return $data;
    $s = moves_state();
    $byPriv = moves_priv_by_size();
    if (!$byPriv && empty($s['lost']) && empty($s['sig'])) return $data;
    $rel = moves_rel($folderPath); if ($rel === null) return $data;
    if (!empty($GLOBALS['__moves_marked'][$folderPath])) {   // (a held mark was just written for a photo of this folder: what was read before it is read again)
        unset($GLOBALS['__moves_marked'][$folderPath]);
        [$st0, $d0] = json_file_load(items_path($folderPath), items_default()); if ($st0 !== 'broken' && is_array($d0['items'] ?? null)) $data['items'] = $d0['items'];
    }
    $items = is_array($data['items'] ?? null) ? $data['items'] : [];
    $mkey = $folderPath . "\0" . ($GLOBALS['__moves_ver'] ?? 0) . "\0" . md5(json_encode($items));
    if (isset($memo[$mkey])) { $data['items'] = $memo[$mkey]; return $data; }
    global $mediaExtensions;
    $now = time();
    // the folder's media files: name => [size, mtime, ctime, fingerprint], read only when something below needs them (a stat each)
    $files = null; $one = moves_one_file($rel);
    $list = function () use (&$files, $folderPath, $mediaExtensions, $one) {
        if ($files !== null) return $files;
        $files = [];
        foreach ($one !== null ? [$one] : (array) @scandir($folderPath) as $n) {
            if (!is_string($n) || $n === '' || $n[0] === '.' || !name_is_text($n)) continue;
            $p = $folderPath . '/' . $n;
            if (is_link($p) || !is_file($p) || !in_array(strtolower(pathinfo($n, PATHINFO_EXTENSION)), (array) $mediaExtensions, true)) continue;
            $st = @stat($p); if (!$st) continue;
            $files[$n] = [(int) $st['size'], (int) $st['mtime'], (int) $st['ctime'], (int) $st['size'] . '-' . (int) $st['mtime']];
        }
        return $files;
    };
    $busy = true; $quietBefore = $GLOBALS['__moves_quiet'] ?? false; $GLOBALS['__moves_quiet'] = true;
    try {
        $wrote = false;
        // 1. names not seen before (the index): a photo with settings elsewhere that is gone from its folder: that folder is looked at now
        if (!empty($s['sig']) && $one === null) {   // (not for a request that asks for one file: the folder's page does this)
            $side = is_file(rename_side_path($folderPath)) ? json_file_read(rename_side_path($folderPath), []) : [];
            $seen = is_array($side['seen'] ?? null) ? $side['seen'] : null;
            $dm = (int) @filemtime($folderPath);
            if ($seen === null || (int) ($seen['dm'] ?? -1) !== $dm || $dm >= $now - 2 || !empty($seen['y'])) {   // (y: a file was too young to be written down last time: looked at again)
                $before = $seen !== null && is_array($seen['n'] ?? null) ? $seen['n'] : [];
                $known = []; foreach ($before as $k => $v) if (is_string($k)) $known[$k] = (string) $v;   // (name => the fingerprint it had)
                $fresh = []; foreach ($list() as $n => $f) if (($known[$n] ?? null) !== $f[3] && !(is_array($items[$n] ?? null) && !photo_entry_is_mark_only($items[$n]) && empty($items[$n]['held']))) $fresh[$n] = $f[3];
                if ($fresh) {
                    $byFp = [];
                    foreach (moves_idx() as $ir => $in) if ((string) $ir !== $rel && is_array($in)) foreach ($in as $on => $v) if (is_array($v)) $byFp[(string) $v[0]][] = [(string) $ir, (string) $on];
                    foreach ($fresh as $n => $f) foreach ($byFp[$f] ?? [] as [$ir, $on]) {
                        if (isset($s['lost'][$ir][$on])) continue;
                        $oReal = moves_real($ir);
                        if ($oReal !== null && !is_file($oReal . '/' . $on)) { $busy = false; items_read($oReal); $busy = true; $s = moves_state(); }
                    }
                }
                // what was seen, with each file's fingerprint (a name whose file changed is looked at again); a file still young is left for the next look
                $rec = []; $young = false; foreach ($list() as $n => $f) { if ($now - max($f[1], $f[2]) >= moves_young_seconds()) $rec[$n] = $f[3]; else $young = true; }
                if ($rec !== $known || (int) ($seen['dm'] ?? -1) !== $dm || $young !== !empty($seen['y'])) {
                    $cacheDir = $folderPath . '/.gallery-cache';
                    if (is_dir($cacheDir) || (ENABLE_THUMBNAIL_CACHE && @mkdir($cacheDir, 0755))) {
                        $fb = $GLOBALS['__data_write_failed'] ?? false;
                        json_file_update(rename_side_path($folderPath), ['v' => 1, 'dm' => null, 'fp' => []], function (&$d) use ($dm, $rec, $young) { $d['seen'] = ['dm' => $dm, 'n' => $rec] + ($young ? ['y' => true] : []); });
                        $GLOBALS['__data_write_failed'] = $fb;
                    }
                }
            }
        }
        // 2. carries: a file with no settings of its own whose fingerprint is the one of exactly one lost photo elsewhere
        if (!empty($s['lost']) && $one === null) {   // (a request for one file carries nothing: which of two alike files moved is the folder's page to say)
            $lostFp = [];
            foreach ((array) $s['lost'] as $lr => $ln) if ((string) $lr !== $rel && is_array($ln)) foreach ($ln as $on => $r) if (is_array($r)) $lostFp[(string) ($r['fp'] ?? '')][] = [(string) $lr, (string) $on];
            foreach ($list() as $n => $f) {
                $e = $items[$n] ?? null;
                if (is_array($e) && !photo_entry_is_mark_only($e) && empty($e['held'])) continue;
                $hits = $lostFp[$f[3]] ?? [];
                if (count($hits) !== 1) continue;
                $sameFp = 0; foreach ($list() as $f2) if ($f2[3] === $f[3]) $sameFp++;
                if ($sameFp !== 1) continue;   // (two files here with that fingerprint: which one it is can't be told)
                $twins = 0; foreach (moves_idx() as $ir => $in) if (is_array($in)) foreach ($in as $on => $v) if (is_array($v) && (string) ($v[0] ?? '') === $f[3] && !((string) $ir === $hits[0][0] && (string) $on === $hits[0][1])) $twins++;
                if ($twins > 0) continue;   // (another photo with settings has that very fingerprint too: which one moved can't be told)
                if (moves_carry($hits[0][0], $hits[0][1], $rel, $n)) $wrote = true;
            }
            if ($wrote) { [$st0, $d0] = json_file_load(items_path($folderPath), items_default()); if ($st0 !== 'broken') $items = is_array($d0['items'] ?? null) ? $d0['items'] : []; $s = moves_state(); $byPriv = moves_priv_by_size(); }
        }
        // 3. holds: the size of a photo private on its own, changed at or after it was written down
        $holds = [];
        if ($byPriv) foreach ($list() as $n => $f) {
            $e = $items[$n] ?? null;
            if (is_array($e) && ($e['restriction'] ?? '') === 'private') continue;
            if (is_array($e) && in_array($f[3], (array) ($e['notCopy'] ?? []), true)) continue;   // (the owner said: a new photo)
            $from = [];
            foreach ($byPriv[$f[0]] ?? [] as [$pr, $pn, $since]) {
                if ($pr === $rel && $pn === $n) continue;
                if ($f[2] < $since) continue;
                if ($pr === $rel && is_array($e) && in_array($pn, (array) ($e['held']['from'] ?? []), true)) continue;   // (the rename check already names it, by its plain name)
                $from[] = moves_held_name($pr, $pn);   // (by its path, even in this folder: the rename check's tidy-up drops a plain name whose file is there)
            }
            if ($from) $holds[$n] = $from;
        }
        $toWrite = [];
        foreach ($holds as $n => $from) {
            $had = is_array($items[$n] ?? null) ? $items[$n] : [];
            $all = array_values(array_unique(array_merge((array) ($had['held']['from'] ?? []), $from)));
            $items[$n] = ['restriction' => 'private', 'held' => ['from' => $all, 'at' => (int) ($had['held']['at'] ?? $now)]] + $had;
            if (($had['held']['from'] ?? null) !== $all || ($had['restriction'] ?? '') !== 'private') $toWrite[$n] = $items[$n];
        }
        if ($toWrite) {
            $fb = $GLOBALS['__data_write_failed'] ?? false; $GLOBALS['__data_write_failed'] = false;
            items_update($folderPath, function (&$d) use ($toWrite) {
                foreach ($toWrite as $n => $e) {
                    $had = is_array($d['items'][$n] ?? null) ? $d['items'][$n] : [];
                    if (($had['restriction'] ?? '') === 'private' && empty($had['held'])) continue;   // (made private by the owner in the meantime)
                    $d['items'][$n] = ['restriction' => 'private', 'held' => ['from' => array_values(array_unique(array_merge((array) ($had['held']['from'] ?? []), (array) $e['held']['from']))), 'at' => (int) ($had['held']['at'] ?? $e['held']['at'])]] + $had;
                }
            });
            $saved = empty($GLOBALS['__data_write_failed']); $GLOBALS['__data_write_failed'] = $fb;
            if (!$saved) {   // (the hold lives in memory, request after request: the sizes it is worked out from are kept on the list while it needs them; written at most once a day)
                $pins = [];
                foreach ($toWrite as $n => $e) foreach ((array) $e['held']['from'] as $o) {
                    $pp = moves_held_parts($o); if ($pp === null) continue;
                    $line = $s['priv'][$pp[0]][$pp[1]] ?? null; $k = $pp[0] . "\0" . $pp[1];
                    if (is_array($line) && $now - (int) ($s['keep'][$k][0] ?? 0) > 86400) $pins[$k] = [$now, (int) $line[0], (int) $line[1]];   // (renewed only while that photo is still private)
                }
                if ($pins) moves_update(function (&$d) use ($pins) { foreach ($pins as $k => $t) $d['keep'][$k] = $t; });
            }
            if ($saved) $GLOBALS['__rename_notices'][] = (count($toWrite) === 1 ? 'A file in ' : count($toWrite) . ' files in ') . ($rel === '' ? 'the top folder' : $rel) . (count($toWrite) === 1 ? ' is' : ' are') . ' held back: it may be a private photo moved or copied from another folder. See the Changes tab.';
            folder_restriction_cached(null, null, true);
        }
        $memo[$mkey] = $items;
        $data['items'] = $items;
        return $data;
    } finally { $busy = false; $GLOBALS['__moves_quiet'] = $quietBefore; }
}

/**
 * The lost photo $srcName of the folder $srcRel is the file $destName in $destRel: its settings go there (the new folder first, so a private
 * photo is never without its mark), then the old folder drops them (when it is still there), and what names it follows. A photo a link names
 * moves only when its first 64 KB match too. False when nothing was moved.
 */
function moves_carry($srcRel, $srcName, $destRel, $destName) {
    $rec = moves_state()['lost'][$srcRel][$srcName] ?? null;
    if (!is_array($rec) || !is_array($rec['e'] ?? null)) return false;
    $srcReal = moves_real($srcRel); $destReal = moves_real($destRel);
    if ($destReal === null || !is_file($destReal . '/' . $destName)) return false;
    if ($srcReal !== null && is_file($srcReal . '/' . $srcName)) return false;   // (it is back where it was)
    if (file_fingerprint($destReal . '/' . $destName) !== (string) ($rec['fp'] ?? '')) return false;
    $entry = $rec['e']; unset($entry['waiting'], $entry['waitingAt']);   // (a held file moved on stays held; "a new photo" goes with the very file it was said of)
    if (!empty($entry['linked']) && (($rec['h'] ?? '') === '' || !hash_equals((string) $rec['h'], moves_head_hash($destReal . '/' . $destName)))) {
        if (($entry['restriction'] ?? '') !== 'private' && photo_entry_is_mark_only($entry)) return false;
        unset($entry['linked']); $rec['noRefs'] = true;   // (not sure enough to move the links: the settings go, the links stay where they were)
    }
    $ok = false;
    $failedBefore = $GLOBALS['__data_write_failed'] ?? false; $GLOBALS['__data_write_failed'] = false;
    items_update($destReal, function (&$d) use ($destName, $entry, &$ok) {
        $have = $d['items'][$destName] ?? null;
        if (is_array($have) && !photo_entry_is_mark_only($have) && empty($have['held'])) return;   // (settings of its own: they stay, nothing moves)
        $d['items'][$destName] = $entry + (is_array($have) && !empty($have['linked']) ? ['linked' => true] : []);
        $ok = true;
    });
    $saved = empty($GLOBALS['__data_write_failed']); $GLOBALS['__data_write_failed'] = $failedBefore;
    if (!$ok || !$saved) return false;
    $side = rename_side_load($destReal); $fpNow = file_fingerprint($destReal . '/' . $destName);
    if ($fpNow !== '') { $side['fp'][$destName] = [$fpNow, time()]; rename_side_store($destReal, $side); }
    if ($srcReal !== null) items_update($srcReal, function (&$d) use ($srcName, $srcReal) {
        if (is_array($d['items'][$srcName] ?? null) && !is_file($srcReal . '/' . $srcName)) unset($d['items'][$srcName]);
    });
    moves_update(function (&$d) use ($srcRel, $srcName, $destRel, $destName, $entry) {
        if (($entry['restriction'] ?? '') === 'private' && is_array($d['priv'][$srcRel][$srcName] ?? null)) $d['priv'][$destRel][$destName] = $d['priv'][$srcRel][$srcName];   // (it keeps the time it was first written down: a copy made from it later is still a copy)
        unset($d['priv'][$srcRel][$srcName]); if (empty($d['priv'][$srcRel])) unset($d['priv'][$srcRel]);
        unset($d['lost'][$srcRel][$srcName]); if (empty($d['lost'][$srcRel])) unset($d['lost'][$srcRel]);
    });
    if ($srcReal !== null && empty($rec['noRefs'])) moves_refs_after_move($srcReal, $srcRel, $srcName, $destReal, $destRel, $destName);
    $srcPath = ($srcRel === '' ? '' : $srcRel . '/') . $srcName; $destPath = ($destRel === '' ? '' : $destRel . '/') . $destName;
    changes_record_moved($srcPath, $destPath, $destRel);
    changes_kept_state($srcRel, $srcName, 'moved', $destPath);
    $GLOBALS['__rename_notices'][] = 'A photo moved into another folder kept its settings. See the Changes tab.';
    folder_restriction_cached(null, null, true);
    return true;
}

function moves_refs_after_move($srcReal, $srcRel, $srcName, $destReal, $destRel, $destName) {
    $dir = $GLOBALS['dir'] ?? null; if ($dir === null) return;
    $srcPath = ($srcRel === '' ? '' : $srcRel . '/') . $srcName; $destPath = ($destRel === '' ? '' : $destRel . '/') . $destName;
    $srcFid = folder_id_read($srcReal); $files = $GLOBALS['allFiles'] ?? ($GLOBALS['__admin_files'] ?? ($GLOBALS['files'] ?? []));
    if ($srcFid !== '' && $files && count(folder_id_map_folders($dir, $files)[$srcFid] ?? []) > 1) $srcFid = '';   // (a copied folder carries the same id: which one a link meant can't be told)
    $names = function ($p, $fid) use ($srcFid, $srcName) { return is_array($p) && $srcFid !== '' && ($p['fid'] ?? '') === $srcFid && (string) $fid === $srcName; };
    $needL = false;
    foreach ((array) (links_read()['links'] ?? []) as $l) {
        if (!is_array($l)) continue;
        if ((string) ($l['pictureFile'] ?? '') === $srcPath) $needL = true;
        foreach ((array) ($l['scope']['photos'] ?? []) as $p) if ($names($p, $p['name'] ?? '')) $needL = true;
    }
    $needC = false;
    collections_cache_reset();
    $cd = is_file(collections_path()) ? json_file_read(collections_path(), collections_default()) : ['collections' => []];
    foreach ((array) ($cd['collections'] ?? []) as $r) {
        if (!is_array($r)) continue;
        if ((string) ($r['cover'] ?? '') === $srcPath) $needC = true;
        foreach ((array) ($r['items'] ?? []) as $it) if (isset($it['file']) && $names($it, $it['file'])) $needC = true;
    }
    $destFid = ($needL || $needC) ? folder_id_stamp($destReal) : '';
    if ($needL) {
        links_update(function (&$d) use ($srcPath, $destPath, $destFid, $destName, $names) {
            foreach ($d['links'] as &$l) {
                if (!is_array($l)) continue;
                if ((string) ($l['pictureFile'] ?? '') === $srcPath) $l['pictureFile'] = $destPath;
                if ($destFid !== '' && isset($l['scope']['photos']) && is_array($l['scope']['photos'])) foreach ($l['scope']['photos'] as &$p) if ($names($p, $p['name'] ?? '')) { $p['fid'] = $destFid; $p['name'] = $destName; }
                unset($p);
            }
            unset($l);
        });
        if ($destFid !== '') photo_link_mark($destReal, $destName);
    }
    if ($needC) {
        collections_update(function (&$d) use ($srcPath, $destPath, $destFid, $destName, $names) {
            foreach ($d['collections'] as &$r) {
                if (!is_array($r)) continue;
                if ((string) ($r['cover'] ?? '') === $srcPath) $r['cover'] = $destPath;
                if ($destFid !== '' && isset($r['items']) && is_array($r['items'])) foreach ($r['items'] as &$it) if (isset($it['file']) && $names($it, $it['file'])) { $it['fid'] = $destFid; $it['file'] = $destName; }
                unset($it);
            }
            unset($r);
        });
        if ($destFid !== '') photo_link_mark($destReal, $destName);
    }
    // the cover of a folder above the old place that chose the photo by its path from there: it follows when the new place is below it too
    $parts = $srcRel === '' ? [] : explode('/', $srcRel);
    for ($i = 0; $i <= count($parts); $i++) {
        $above = implode('/', array_slice($parts, 0, $i));
        $sub = ltrim(substr($srcPath, strlen($above)), '/');
        $real = $above === '' ? $dir : resolve_real_path($dir, $above);
        if (!is_string($real) || !is_dir($real) || !is_file(items_path($real))) continue;
        [$st, $d] = json_file_load(items_path($real), items_default());
        if ($st === 'broken' || (string) ($d['cover'] ?? '') !== $sub) continue;
        if ($above !== '' && strpos($destPath, $above . '/') !== 0) continue;
        $newSub = ltrim(substr($destPath, strlen($above)), '/');
        if ($above === $destRel) $newSub = $destName;   // (a folder's own photo is named without a path)
        items_update($real, function (&$x) use ($sub, $newSub) { if ((string) ($x['cover'] ?? '') === $sub) $x['cover'] = $newSub; });
    }
}

/** The owner settles a file held back because it may be the private photo $old of another folder ("/Folder/name.jpg"): "same" gives it that
 *  photo's settings (a photo that is gone moves here, with what names it; one that is still there was copied, and the copy gets its private
 *  mark and caption), "new" makes it an ordinary photo of this folder (this very file is not held again) and leaves the other photo alone.
 *  The other folder's settings are read as they are (no look, nothing written there but the moved entry's removal). */
function moves_held_resolve($folderReal, $folderRel, $bare, $choice, $old) {
    $parts = moves_held_parts($old);
    if ($parts === null) return ['type' => 'error', 'text' => 'That file is not held back any more.'];
    [$oRel, $oName] = $parts;
    $oReal = moves_real($oRel);
    $oEntry = null;
    if ($oReal !== null && is_file(items_path($oReal))) { [$ost, $od] = json_file_load(items_path($oReal), items_default()); if ($ost !== 'broken' && is_array($od['items'][$oName] ?? null)) $oEntry = $od['items'][$oName]; }
    if ($oEntry === null && is_array(moves_state()['lost'][$oRel][$oName]['e'] ?? null)) $oEntry = moves_state()['lost'][$oRel][$oName]['e'];   // (its folder is gone or could not keep it: the list kept it)
    $oThere = $oReal !== null && is_file($oReal . '/' . $oName);
    $moved = $choice === 'same' && !$oThere && is_array($oEntry);
    $fp = file_fingerprint($folderReal . '/' . $bare);
    $result = null;
    items_update($folderReal, function (&$d) use ($bare, $choice, $old, $oEntry, $oThere, $fp, &$result) {
        $held = $d['items'][$bare]['held']['from'] ?? null;
        if (!is_array($held) || !in_array($old, $held, true)) { $result = 'not held'; return; }
        if ($choice === 'same') {
            $e = is_array($oEntry) ? $oEntry : ['restriction' => 'private'];
            unset($e['waiting'], $e['waitingAt'], $e['held'], $e['notCopy']);
            if ($oThere) unset($e['linked']);   // (a copy: the links name the photo that is still there)
            $e['restriction'] = 'private';
            $d['items'][$bare] = $e;
        } else {
            $e = $d['items'][$bare]; $wasPrivate = ($e['held']['was'] ?? '') === 'private'; unset($e['held'], $e['restriction']);
            if ($wasPrivate) $e['restriction'] = 'private';   // (it was one of the owner's private photos before: it stays so)
            if ($fp !== '') $e['notCopy'] = array_values(array_unique(array_merge((array) ($e['notCopy'] ?? []), [$fp])));   // (the owner said: a new photo)
            $d['items'][$bare] = $e;
        }
        $result = 'ok';
    });
    if ($result === 'not held') return ['type' => 'error', 'text' => 'That file is not held back any more.'];
    if ($result !== 'ok') return ['type' => 'error', 'text' => 'The folder\'s settings could not be saved.'];
    if ($fp !== '') { $side = rename_side_load($folderReal); $side['fp'][$bare] = [$fp, time()]; rename_side_store($folderReal, $side); }
    if ($moved) {
        if ($oReal !== null) items_update($oReal, function (&$d) use ($oName, $oReal) { if (is_array($d['items'][$oName] ?? null) && !is_file($oReal . '/' . $oName)) unset($d['items'][$oName]); });
        moves_update(function (&$d) use ($oRel, $oName, $folderRel, $bare) {
            if (is_array($d['priv'][$oRel][$oName] ?? null)) $d['priv'][$folderRel][$bare] = $d['priv'][$oRel][$oName];
            unset($d['priv'][$oRel][$oName], $d['lost'][$oRel][$oName]);
            if (empty($d['priv'][$oRel])) unset($d['priv'][$oRel]); if (empty($d['lost'][$oRel])) unset($d['lost'][$oRel]);
        });
        if ($oReal !== null) moves_refs_after_move($oReal, $oRel, $oName, $folderReal, $folderRel, $bare);
        changes_record_moved(($oRel === '' ? '' : $oRel . '/') . $oName, ($folderRel === '' ? '' : $folderRel . '/') . $bare, $folderRel);
        changes_kept_state($oRel, $oName, 'moved', ($folderRel === '' ? '' : $folderRel . '/') . $bare);
    }
    folder_restriction_cached(null, null, true);
    $where = ($oRel === '' ? '' : $oRel . '/') . $oName;
    if ($choice === 'new') return ['type' => 'ok', 'text' => '"' . $bare . '" is now an ordinary photo of this folder.'];
    return ['type' => 'ok', 'text' => '"' . $bare . '" ' . ($moved ? 'keeps the settings of ' . $where . ', which it was: it stays private.' : 'is private, with the settings of ' . $where . '.')];
}
