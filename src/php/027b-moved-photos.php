/* -----------------------------------------------------------------------
 * Photos moved into another folder (FTP, a sync tool, mv). The rename check (items_rename_compute) follows a photo inside its own
 * folder; this follows it across folders, through one small list beside index.php (.gallery-moves.php, a guarded data file):
 *   - priv: the size of every photo that is private on its own, folder by folder, and since when that is written down;
 *   - lost: a photo with settings that went missing from its folder and was not found there (its entry waits, see rename_grace_seconds):
 *     its fingerprint (size and modified time) and its whole entry;
 *   - arr:  a file that appeared in a folder that had been looked at before, with no settings of its own: its fingerprint;
 *   - idx:  the fingerprint of every photo that has settings, folder by folder: a new file with one of them, whose photo is gone from its
 *     folder, makes the gallery look at that folder at once (a folder left with no photos is otherwise never looked at).
 * A lost photo and an arrival with the same fingerprint, each the only one with it, are the same photo: its settings go to the new folder
 * and name (moves_carry), whichever of the two was noticed second, and the links, collections and covers that named it follow.
 * Privacy first: a file new in any folder, with no settings, the size of a photo that is private on its own, and changed (ctime: a move, a
 * copy, a rename) after that was written down, is held back at once, private, for the owner to decide (as a renamed one is: its held marker
 * names the photo it may be by its path, "/Folder/name.jpg", a name with a slash in it, which no file in a folder can have). So it does not
 * matter which folder is looked at first. A photo private only because of its folder carries its own settings and nothing is held: a move
 * out of a private folder is the owner's choice.
 * Nothing is read while nothing is private on its own and nothing is lost; a folder reads the sizes of the names it has not seen before only.
 * ----------------------------------------------------------------------- */

function moves_path() { return __DIR__ . '/.gallery-moves.php'; }
function moves_default() { return ['v' => 1, 'priv' => [], 'lost' => [], 'arr' => [], 'idx' => []]; }
/** How many arrivals are kept at most (the oldest go first): enough for a large upload, small enough to read on every page. */
function moves_arrivals_max() { return 3000; }

/** The list as it is now, read once per request ($reset after a write). A list that can't be read is an empty one, except that its
 *  holds are kept by what each folder already wrote (a held photo stays held). */
function moves_state($reset = false) {
    static $memo = null;
    if ($reset) { $memo = null; return null; }
    if ($memo === null) {
        $memo = moves_default();
        if (is_file(moves_path())) {
            [$st, $d] = json_file_load(moves_path(), moves_default());
            if ($st !== 'broken') foreach (['priv', 'lost', 'arr', 'idx'] as $k) $memo[$k] = is_array($d[$k] ?? null) ? $d[$k] : [];
            else $GLOBALS['__moves_broken'] = true;
        }
    }
    return $memo;
}

/** Is there anything to look out for (a photo with settings anywhere, a lost one)? */
function moves_active() { $s = moves_state(); return !empty($s['priv']) || !empty($s['lost']) || !empty($s['idx']); }

function moves_update($modifier) {
    if (!empty($GLOBALS['__moves_broken'])) return false;   // (a list that can't be read is not written over: the owner restores it or deletes it)
    $before = !empty($GLOBALS['__data_write_failed']); $GLOBALS['__data_write_failed'] = false;
    json_file_update(moves_path(), moves_default(), function (&$d) use ($modifier) {
        foreach (['priv', 'lost', 'arr', 'idx'] as $k) if (!is_array($d[$k] ?? null)) $d[$k] = [];
        $d['v'] = 1;
        $modifier($d);
        moves_prune($d);
    }, true);
    $ok = empty($GLOBALS['__data_write_failed']); $GLOBALS['__data_write_failed'] = $before || !$ok;
    moves_state(true);
    return $ok;
}

/** Lost photos and arrivals older than the rename check's grace are forgotten; at most moves_arrivals_max() arrivals, the newest kept. */
function moves_prune(array &$d) {
    $old = time() - rename_grace_seconds();
    foreach (['lost', 'arr'] as $k) {
        foreach ($d[$k] as $rel => $names) {
            if (!is_array($names)) { unset($d[$k][$rel]); continue; }
            foreach ($names as $n => $r) if (!is_array($r) || (int) ($r['at'] ?? 0) < $old) unset($d[$k][$rel][$n]);
            if (!$d[$k][$rel]) unset($d[$k][$rel]);
        }
    }
    $all = [];
    foreach ($d['arr'] as $rel => $names) foreach ($names as $n => $r) $all[] = [(int) $r['at'], $rel, $n];
    if (count($all) > moves_arrivals_max()) {
        usort($all, function ($a, $b) { return $a[0] <=> $b[0]; });
        foreach (array_slice($all, 0, count($all) - moves_arrivals_max()) as [, $rel, $n]) { unset($d['arr'][$rel][$n]); if (!$d['arr'][$rel]) unset($d['arr'][$rel]); }
    }
}

/** A folder's path inside the gallery ('' is the top, a mapped place under its name), or null for a folder that is neither. */
function moves_rel($folderPath) {
    $dir = $GLOBALS['dir'] ?? null; if ($dir === null) return null;
    if ($folderPath === $dir || rtrim((string) (realpath($folderPath) ?: $folderPath), '/') === rtrim((string) (realpath($dir) ?: $dir), '/')) return '';
    $r = scan_path_as_named($folderPath . '/x');
    if ($r === '' || $r[0] === '/' || substr($r, -2) !== '/x') return null;
    return substr($r, 0, -2);
}

function moves_real($rel) {
    $dir = $GLOBALS['dir'] ?? null; if ($dir === null) return null;
    if ($rel === '') return $dir;
    $r = resolve_real_path($dir, $rel);
    return is_string($r) && $r !== '' && is_dir($r) ? $r : null;
}

/** The path a held marker uses for a photo in another folder: a slash first, so it can never be a file's own name. */
function moves_held_name($rel, $name) { return '/' . ($rel === '' ? '' : $rel . '/') . $name; }

/** [folder path, name] of a held marker's path ("/Folder/a.jpg"), or null for a plain name (a photo of the same folder). */
function moves_held_parts($from) {
    if (!is_string($from) || $from === '' || $from[0] !== '/') return null;
    $p = substr($from, 1); $i = strrpos($p, '/');
    return $i === false ? ['', $p] : [substr($p, 0, $i), substr($p, $i + 1)];
}

/**
 * Called by items_dir_pass with what it worked out for a folder: writes down this folder's private-on-its-own sizes and its lost photos
 * in the list, when they differ from what is there, and tries each newly lost photo against the arrivals. $fp is name => [fingerprint, since].
 */
function moves_sync_folder($folderPath, array $items, array $fp) {
    static $done = [];
    $key = $folderPath . "\0" . md5(json_encode([$items, $fp]));
    if (isset($done[$key])) return;
    $done[$key] = true;
    if (!$items && !moves_state()['priv'] && !moves_state()['lost'] && !moves_state()['idx']) return;
    $rel = moves_rel($folderPath); if ($rel === null) return;
    $priv = []; $lost = []; $idx = [];
    foreach ($items as $n => $e) {
        if (!is_array($e) || !isset($fp[$n][0])) continue;
        if (empty($e['waiting'])) $idx[$n] = (string) $fp[$n][0];
        $size = (int) explode('-', (string) $fp[$n][0])[0];
        if (($e['restriction'] ?? '') === 'private' && empty($e['held']) && $size > 0) $priv[$n] = [$size, time()];   // (a lost one too: a file of its size that turns up while it waits may be it)
        if (!empty($e['waiting'])) $lost[$n] = ['fp' => (string) $fp[$n][0], 'at' => (int) ($e['waitingAt'] ?? time()), 'e' => $e];   // (a held file is not one of the owner's private photos: the photo it may be is the one written down)
    }
    $s = moves_state();
    $hadPriv = is_array($s['priv'][$rel] ?? null) ? $s['priv'][$rel] : [];
    $hadLost = is_array($s['lost'][$rel] ?? null) ? $s['lost'][$rel] : [];
    $hadIdx = is_array($s['idx'][$rel] ?? null) ? $s['idx'][$rel] : [];
    foreach ($priv as $n => $v) {
        if (isset($hadPriv[$n][0]) && (int) $hadPriv[$n][0] === $v[0]) { $priv[$n][1] = (int) $hadPriv[$n][1]; continue; }
        foreach ($hadPriv as $on => $ov) if (!isset($priv[$on]) && is_array($ov) && (int) ($ov[0] ?? 0) === $v[0]) $priv[$n][1] = min($priv[$n][1], (int) ($ov[1] ?? $v[1]));   // (renamed here: it keeps the time it was first written down)
    }   // (since when it is written down here: only a file changed after that can be a move or a copy of it; a later look doesn't move it)
    $samePriv = $priv == $hadPriv;
    $sameLost = array_map(function ($r) { return [$r['fp'], $r['e']]; }, $lost) == array_map(function ($r) { return [(string) ($r['fp'] ?? ''), $r['e'] ?? null]; }, $hadLost);
    if ($samePriv && $sameLost && $idx == $hadIdx) return;
    moves_update(function (&$d) use ($rel, $priv, $lost, $idx) {
        if ($idx) $d['idx'][$rel] = $idx; else unset($d['idx'][$rel]);
        if ($priv) $d['priv'][$rel] = $priv; else unset($d['priv'][$rel]);
        if ($lost) $d['lost'][$rel] = $lost; else unset($d['lost'][$rel]);
    });
    // a photo that has just gone missing here may already have arrived somewhere else
    foreach ($lost as $n => $r) if (!isset($hadLost[$n])) {
        $hit = moves_find_arrival($r['fp'], $rel);
        if ($hit !== null) moves_carry($rel, $n, $hit[0], $hit[1]);
    }
}

/** The one arrival with this fingerprint outside $notRel whose file is still there with no settings of its own: [folder path, name], or null. */
function moves_find_arrival($fp, $notRel) {
    $hits = [];
    foreach ((array) (moves_state()['arr'] ?? []) as $rel => $names) {
        if ((string) $rel === $notRel || !is_array($names)) continue;
        foreach ($names as $n => $r) if (is_array($r) && (string) ($r['fp'] ?? '') === $fp) $hits[] = [(string) $rel, (string) $n];
    }
    if (count($hits) !== 1) return null;
    [$rel, $n] = $hits[0]; $real = moves_real($rel);
    if ($real === null || !is_file($real . '/' . $n) || file_fingerprint($real . '/' . $n) !== $fp) return null;
    return $hits[0];
}

/**
 * Called by items_read for every folder: the names it has not seen before. A new file with no settings is moved into (a lost photo with its
 * fingerprint), held back (the size of a photo private on its own, changed since), or written down as an arrival. Returns the folder's data,
 * read again when anything was written.
 */
function moves_folder_look($folderPath, $data) {
    static $busy = false, $looked = [];
    if ($busy || isset($looked[$folderPath]) || !moves_active()) return $data;
    $rel = moves_rel($folderPath); if ($rel === null) return $data;
    $looked[$folderPath] = true;
    $dm = (int) @filemtime($folderPath);
    $side = is_file(rename_side_path($folderPath)) ? json_file_read(rename_side_path($folderPath), []) : [];
    $seen = is_array($side['seen'] ?? null) ? $side['seen'] : null;
    if ($seen !== null && (int) ($seen['dm'] ?? -1) === $dm && $dm < time() - 2) return $data;
    global $mediaExtensions;
    $names = [];
    foreach ((array) @scandir($folderPath) as $n) {
        if (!is_string($n) || $n === '' || $n[0] === '.' || !is_file($folderPath . '/' . $n) || is_link($folderPath . '/' . $n)) continue;
        if (in_array(strtolower(pathinfo($n, PATHINFO_EXTENSION)), (array) $mediaExtensions, true)) $names[$n] = true;
    }
    $before = $seen !== null && is_array($seen['n'] ?? null) ? array_fill_keys(array_map('strval', $seen['n']), true) : [];
    $items = is_array($data['items'] ?? null) ? $data['items'] : [];
    $s = moves_state();
    $holds = []; $carries = []; $arrivals = [];
    foreach ($names as $n => $_) {
        if (isset($before[$n]) || (isset($items[$n]) && !photo_entry_is_mark_only($items[$n]))) continue;
        $path = $folderPath . '/' . $n;
        $size = (int) @filesize($path); $fp = file_fingerprint($path); $ct = (int) @filectime($path);
        if ($fp === '') continue;
        // a photo with settings elsewhere has this fingerprint and is gone from its folder: that folder is looked at now (it may have no photos left, and then nothing else would)
        foreach ((array) $s['idx'] as $ir => $in) {
            if ((string) $ir === $rel || !is_array($in)) continue;
            foreach ($in as $on => $ofp) if ($ofp === $fp && !isset($s['lost'][$ir][$on]) && ($oReal = moves_real((string) $ir)) !== null && !is_file($oReal . '/' . $on)) { items_read($oReal); $s = moves_state(); break 2; }
        }
        // a lost photo with this exact fingerprint (somewhere else: a rename in the same folder is the rename check's)
        $lostHits = [];
        foreach ((array) $s['lost'] as $lr => $ln) if ((string) $lr !== $rel && is_array($ln)) foreach ($ln as $on => $r) if (is_array($r) && (string) ($r['fp'] ?? '') === $fp) $lostHits[] = [(string) $lr, (string) $on];
        if (count($lostHits) === 1) { $carries[$n] = $lostHits[0]; continue; }
        // the size of a photo private on its own, written down before this file changed
        $from = [];
        foreach ((array) $s['priv'] as $pr => $pn) if (is_array($pn)) foreach ($pn as $on => $v) {
            if (!is_array($v) || (int) ($v[0] ?? 0) !== $size || (int) ($v[1] ?? PHP_INT_MAX) >= $ct) continue;   // (changed after it was written down: a file of that second was there already)
            if ((string) $pr === $rel && (string) $on === $n) continue;
            if ((string) $pr === $rel && !is_file($folderPath . '/' . $on) && !empty($items[$on])) continue;   // (a photo of this folder that went missing: the rename check holds for it)
            $from[] = moves_held_name((string) $pr, (string) $on);
        }
        if ($from) { $holds[$n] = $from; $arrivals[$n] = ['fp' => $fp, 'at' => time()]; continue; }   // (an arrival too: when the photo it may be is found lost with this very fingerprint, the move settles it)
        if ($seen !== null && !isset($items[$n])) $arrivals[$n] = ['fp' => $fp, 'at' => time()];
    }
    $busy = true;
    try {
        $changed = false;
        if ($holds) {
            $failedBefore = !empty($GLOBALS['__data_write_failed']); $GLOBALS['__data_write_failed'] = false;
            items_update($folderPath, function (&$d) use ($holds) {
                foreach ($holds as $n => $from) {
                    if (isset($d['items'][$n]) && !photo_entry_is_mark_only($d['items'][$n])) continue;
                    $d['items'][$n] = ['restriction' => 'private', 'held' => ['from' => $from]] + (is_array($d['items'][$n] ?? null) ? $d['items'][$n] : []);
                }
            });
            $saved = empty($GLOBALS['__data_write_failed']); $GLOBALS['__data_write_failed'] = $failedBefore;
            if (!$saved) {   // (the folder's settings can't be written: the holds are kept for this request, and worked out again on the next)
                foreach ($holds as $n => $from) if (!isset($data['items'][$n])) $data['items'][$n] = ['restriction' => 'private', 'held' => ['from' => $from]];
                return $data;
            }
            $GLOBALS['__rename_notices'][] = (count($holds) === 1 ? 'A file in ' : count($holds) . ' files in ') . ($rel === '' ? 'the top folder' : $rel) . (count($holds) === 1 ? ' is' : ' are') . ' held back: it may be a private photo moved or copied from another folder. See the Changes tab.';
            $changed = true;
        }
        foreach ($carries as $n => [$lr, $on]) if (moves_carry($lr, $on, $rel, $n)) $changed = true;
        if ($arrivals) moves_update(function (&$d) use ($rel, $arrivals) { foreach ($arrivals as $n => $r) $d['arr'][$rel][$n] = $r; });
        // what was seen (best effort: a folder whose cache can't be written looks again next time)
        $cacheDir = $folderPath . '/.gallery-cache';
        $sameSeen = $seen !== null && (int) ($seen['dm'] ?? -1) === $dm && $before == $names;   // (written only when it changed: a page view does not rewrite the cache file)
        if (!$sameSeen && (is_dir($cacheDir) || @mkdir($cacheDir, 0755))) {
            $fb = !empty($GLOBALS['__data_write_failed']);
            json_file_update(rename_side_path($folderPath), ['v' => 1, 'dm' => null, 'fp' => []], function (&$d) use ($dm, $names) { $d['seen'] = ['dm' => $dm, 'n' => array_keys($names)]; });
            $GLOBALS['__data_write_failed'] = $fb;
        }
        if ($changed) { folder_restriction_cached(null, null, true); [$st, $data] = json_file_load(items_path($folderPath), items_default()); if ($st === 'broken') return items_unreadable($folderPath, $data); }
        return $data;
    } finally { $busy = false; }
}

/**
 * The lost photo $srcName of the folder $srcRel is the file $destName in $destRel: its settings go there (the new folder first, so a private
 * photo is never without its mark), then the old folder drops them, and what names it follows. False when nothing was moved (the new name has
 * settings of its own, the lost photo is no longer lost, or a save failed).
 */
function moves_carry($srcRel, $srcName, $destRel, $destName) {
    $rec = moves_state()['lost'][$srcRel][$srcName] ?? null;
    if (!is_array($rec) || !is_array($rec['e'] ?? null)) return false;
    $srcReal = moves_real($srcRel); $destReal = moves_real($destRel);
    if ($srcReal === null || $destReal === null || is_file($srcReal . '/' . $srcName) || !is_file($destReal . '/' . $destName)) return false;
    if (file_fingerprint($destReal . '/' . $destName) !== (string) ($rec['fp'] ?? '')) return false;
    $entry = $rec['e']; unset($entry['waiting'], $entry['waitingAt'], $entry['held']);
    $ok = false;
    $failedBefore = !empty($GLOBALS['__data_write_failed']); $GLOBALS['__data_write_failed'] = false;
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
    items_update($srcReal, function (&$d) use ($srcName, $srcReal) {
        if (is_array($d['items'][$srcName] ?? null) && !empty($d['items'][$srcName]['waiting']) && !is_file($srcReal . '/' . $srcName)) unset($d['items'][$srcName]);
    });
    moves_update(function (&$d) use ($srcRel, $srcName, $destRel, $destName, $entry) {
        if (($entry['restriction'] ?? '') === 'private' && is_array($d['priv'][$srcRel][$srcName] ?? null)) $d['priv'][$destRel][$destName] = $d['priv'][$srcRel][$srcName];   // (it keeps the time it was first written down: a copy made from it later is still a copy)
        unset($d['priv'][$srcRel][$srcName]); if (empty($d['priv'][$srcRel])) unset($d['priv'][$srcRel]);
        unset($d['lost'][$srcRel][$srcName], $d['arr'][$destRel][$destName]);
        if (empty($d['lost'][$srcRel])) unset($d['lost'][$srcRel]);
        if (empty($d['arr'][$destRel])) unset($d['arr'][$destRel]);
    });
    moves_refs_after_move($srcReal, $srcRel, $srcName, $destReal, $destRel, $destName);
    $srcPath = ($srcRel === '' ? '' : $srcRel . '/') . $srcName; $destPath = ($destRel === '' ? '' : $destRel . '/') . $destName;
    changes_record_moved($srcPath, $destPath, $destRel);
    $GLOBALS['__rename_notices'][] = 'A photo moved to ' . ($destRel === '' ? 'the top folder' : $destRel) . ' kept its settings (it was ' . $srcPath . ').';
    folder_restriction_cached(null, null, true);
    return true;
}

/** What names a moved photo outside its own entry: share links (a photo in a link by its folder's id and name, a chosen preview picture by
 *  its path), collections (the same, and a cover by path), and the cover of a folder above the old one that chose it by its path from there
 *  (kept when the new place is below that folder too). Best effort: nothing depends on it for who may see what. */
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
 *  mark and caption), "new" makes it an ordinary photo of this folder and leaves the other photo alone. */
function moves_held_resolve($folderReal, $folderRel, $bare, $choice, $old) {
    [$oRel, $oName] = moves_held_parts($old);
    $oReal = moves_real($oRel);
    $oEntry = $oReal !== null ? (items_read($oReal)['items'][$oName] ?? null) : null;
    $oThere = $oReal !== null && is_file($oReal . '/' . $oName);
    $moved = $choice === 'same' && !$oThere && is_array($oEntry) && !empty($oEntry['waiting']);
    $result = null;
    items_update($folderReal, function (&$d) use ($bare, $choice, $old, $oEntry, $oThere, &$result) {
        $held = $d['items'][$bare]['held']['from'] ?? null;
        if (!is_array($held) || !in_array($old, $held, true)) { $result = 'not held'; return; }
        if ($choice === 'same') {
            $e = is_array($oEntry) ? $oEntry : ['restriction' => 'private'];
            unset($e['waiting'], $e['waitingAt'], $e['held']);
            if ($oThere) unset($e['linked']);   // (a copy: the links name the photo that is still there)
            $e['restriction'] = 'private';
            $d['items'][$bare] = $e;
        } else {
            $e = $d['items'][$bare]; unset($e['held'], $e['restriction']);
            $d['items'][$bare] = $e;
        }
        $result = 'ok';
    });
    if ($result === 'not held') return ['type' => 'error', 'text' => 'That file is not held back any more.'];
    if ($result !== 'ok') return ['type' => 'error', 'text' => 'The folder\'s settings could not be saved.'];
    $fp = file_fingerprint($folderReal . '/' . $bare);
    if ($fp !== '') { $side = rename_side_load($folderReal); $side['fp'][$bare] = [$fp, time()]; rename_side_store($folderReal, $side); }
    if ($moved) {
        items_update($oReal, function (&$d) use ($oName, $oReal) { if (is_array($d['items'][$oName] ?? null) && !is_file($oReal . '/' . $oName)) unset($d['items'][$oName]); });
        moves_update(function (&$d) use ($oRel, $oName, $folderRel, $bare) { unset($d['lost'][$oRel][$oName], $d['arr'][$folderRel][$bare]); if (empty($d['lost'][$oRel])) unset($d['lost'][$oRel]); if (empty($d['arr'][$folderRel])) unset($d['arr'][$folderRel]); });
        moves_refs_after_move($oReal, $oRel, $oName, $folderReal, $folderRel, $bare);
        changes_record_moved(($oRel === '' ? '' : $oRel . '/') . $oName, ($folderRel === '' ? '' : $folderRel . '/') . $bare, $folderRel);
    }
    folder_restriction_cached(null, null, true);
    $where = ($oRel === '' ? '' : $oRel . '/') . $oName;
    if ($choice === 'new') return ['type' => 'ok', 'text' => '"' . $bare . '" is now an ordinary photo of this folder.'];
    return ['type' => 'ok', 'text' => '"' . $bare . '" ' . ($moved ? 'keeps the settings of ' . $where . ', which it was: it stays private.' : 'is private, with the settings of ' . $where . '.')];
}
