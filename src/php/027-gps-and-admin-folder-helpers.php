/** HEIC/HEIF carry the same EXIF GPS tags, but exif_read_data() can't
 *  open the container — Imagick can, and exposes them as exif:GPS*
 *  properties (each coordinate as "n/d,n/d,n/d"). pingImage() reads
 *  just the metadata, without decoding the pixels. Needs Imagick with
 *  HEIC support, the same condition HEIC display already has. */
function extract_heic_gps($realPath, &$status = null) {
    $status = 'none';
    if (!class_exists('Imagick')) { $status = 'unreadable'; return null; }
    try {
        $im = new Imagick();
        $coder = picture_coder_for($realPath);
        if ($coder === null) { $status = 'unreadable'; return null; }   // (not a kind of picture: nothing is handed to ImageMagick to guess at)
        $im->pingImage($coder . ':' . $realPath);
        $props = $im->getImageProperties('exif:GPS*');
        $im->clear();
    } catch (Exception $e) {
        $status = 'unreadable';
        return null;
    }
    $split = function ($value) {
        return array_map('trim', explode(',', (string) $value));
    };
    if (empty($props['exif:GPSLatitude']) || empty($props['exif:GPSLongitude'])) return null;
    $lat = exif_gps_to_decimal($split($props['exif:GPSLatitude']), $props['exif:GPSLatitudeRef'] ?? 'N');
    $lng = exif_gps_to_decimal($split($props['exif:GPSLongitude']), $props['exif:GPSLongitudeRef'] ?? 'E');
    if ($lat === null || $lng === null || !is_valid_coordinate($lat, $lng) || ($lat == 0.0 && $lng == 0.0)) return null;   // (0 N 0 E is in the sea off Africa: what a camera with no fix writes, not a place)
    $status = 'ok';
    return ['lat' => round($lat, 6), 'lng' => round($lng, 6)];
}

/** JPEG half of extract_photo_gps(). */
function extract_jpeg_gps($realPath, &$status = null) {
    $status = 'none';
    if (!function_exists('exif_read_data')) { $status = 'unreadable'; return null; }
    $ext = strtolower(pathinfo($realPath, PATHINFO_EXTENSION));
    if (!in_array($ext, ['jpg', 'jpeg'], true)) return null;
    $exif = @exif_read_data($realPath, 'GPS');
    if (!is_array($exif) || empty($exif['GPSLatitude']) || empty($exif['GPSLongitude'])) return null;
    $lat = exif_gps_to_decimal($exif['GPSLatitude'], $exif['GPSLatitudeRef'] ?? 'N');
    $lng = exif_gps_to_decimal($exif['GPSLongitude'], $exif['GPSLongitudeRef'] ?? 'E');
    if ($lat === null || $lng === null || !is_valid_coordinate($lat, $lng) || ($lat == 0.0 && $lng == 0.0)) return null;   // (0 N 0 E is in the sea off Africa: what a camera with no fix writes, not a place)
    $status = 'ok';
    return ['lat' => round($lat, 6), 'lng' => round($lng, 6)];
}

/** A file's size and modified time as one string ("size-mtime"), or '' when it can't be read. A rename keeps both, so two files with the same one are plainly the same file. */
function file_fingerprint($path) {
    $size = @filesize($path); $time = @filemtime($path);
    return $size === false || $time === false ? '' : $size . '-' . $time;
}

/**
 * Photos renamed on disk (FTP, a sync tool, mv). A folder's settings are kept by file name, so a renamed photo used to lose its private mark, its caption and the rest at once, and the
 * new name showed publicly. The gallery now keeps, apart from the owner's data (in the folder's .gallery-cache, which can be deleted at any time), the fingerprint of each photo that has
 * settings ("size-mtime", and when it was first seen so) and a signature of the folder's file names. Whenever the names have changed (or a photo has settings that are not written down yet),
 * and BEFORE anything is decided from the folder's data (see items_read), this looks again:
 *  - an entry whose file is gone and exactly one new file (one with no entry) that has that very fingerprint: the same file renamed, so the whole entry moves to the new name;
 *  - a PRIVATE entry whose file is gone with no such match, and new files of the same size that arrived after the old photo was first seen as it was (a copy that got a new date): those
 *    files are HELD BACK. Each gets a private entry with a "held" marker naming the old photo(s), and the old entry stays ("waiting") until the owner says which is which (held_resolve);
 *  - anything else is left to the clean-up (gc_items_data), which writes what was typed down in the Changes tab before it removes it.
 * Nothing is written by looking at a folder unless one of the first two happens. A photo that went missing before its fingerprint was written down (before this version first looked) can't be matched.
 */
function rename_side_path($folderPath) { return $folderPath . '/.gallery-cache/' . RENAME_FP_FILE; }

function rename_side_load($folderPath) {
    $path = rename_side_path($folderPath);
    if (!is_file($path)) return ['dm' => null, 'fp' => []];
    $d = json_file_read($path, ['v' => 1, 'dm' => null, 'fp' => []]);
    return ['dm' => is_int($d['dm'] ?? null) ? $d['dm'] : null, 'fp' => is_array($d['fp'] ?? null) ? $d['fp'] : []];
}

/** Writes the side file (best effort: a folder that can't take it simply looks again next time). Only written when it differs from what was read. */
function rename_side_store($folderPath, array $side, ?array $was = null) {
    if ($was !== null && $was['dm'] === $side['dm'] && $was['fp'] === $side['fp']) return true;
    $cacheDir = $folderPath . '/.gallery-cache';
    if (!is_dir($cacheDir) && !@mkdir($cacheDir, 0755)) return false;
    $failedBefore = !empty($GLOBALS['__data_write_failed']); $GLOBALS['__data_write_failed'] = false;
    json_file_update(rename_side_path($folderPath), ['v' => 1, 'dm' => null, 'fp' => []], function (&$d) use ($side) { $d['v'] = 1; unset($d['sig']); $d['dm'] = $side['dm']; $d['fp'] = $side['fp']; });
    $ok = empty($GLOBALS['__data_write_failed']); $GLOBALS['__data_write_failed'] = $failedBefore;
    return $ok;
}

/** An entry that holds nothing the owner typed: only the mark that a link or collection names the photo. Nothing to write in the Changes tab when its photo is gone. */
function photo_entry_is_mark_only($entry) { return is_array($entry) && !array_diff(array_keys($entry), ['linked']); }

/** What a folder's own settings say about photos by name, rewritten when photos are renamed ($map is old name => new name, all at once: a swap or a chain is safe): the folder's cover (a photo's name) and the stacks that name them. */
function photo_refs_rewrite_in_data(array $data, array $map) {
    if (is_string($data['cover'] ?? null) && isset($map[$data['cover']])) $data['cover'] = $map[$data['cover']];
    if (!empty($data['stacks']) && is_array($data['stacks'])) {
        foreach ($data['stacks'] as &$st) {
            if (!is_array($st)) continue;
            if (isset($st['files']) && is_array($st['files'])) foreach ($st['files'] as &$f) if (is_string($f) && isset($map[$f])) $f = $map[$f];
            unset($f);
            if (is_string($st['anchor'] ?? null) && isset($map[$st['anchor']])) $st['anchor'] = $map[$st['anchor']];
        }
        unset($st);
    }
    return $data;
}

/** Everything else that names a renamed photo outside its own entry: a folder above that chose it as its cover (by its path inside that folder), and its view count (kept under its name in the folder's
 *  own store). $pairs is old name => new name, in the folder at $folderRel ('' is the top). Best effort: nothing depends on it for who may see what. */
function photo_refs_after_rename($folderReal, $folderRel, array $pairs) {
    $dir = $GLOBALS['dir'] ?? null; if ($dir === null || !$pairs) return;
    $parts = $folderRel === '' ? [] : explode('/', $folderRel);
    for ($i = 0; $i < count($parts); $i++) {   // the folders above, nearest first: each may name the photo by its path from there
        $above = implode('/', array_slice($parts, 0, $i)); $sub = implode('/', array_slice($parts, $i));
        $real = $above === '' ? $dir : resolve_real_path($dir, $above);
        if (!is_string($real) || !is_dir($real) || !is_file(items_path($real))) continue;
        [$st, $d] = json_file_load(items_path($real), items_default());
        if ($st === 'broken' || !is_string($d['cover'] ?? null)) continue;
        foreach ($pairs as $o => $n) if ($d['cover'] === $sub . '/' . $o) {
            $newCover = $sub . '/' . $n;
            items_update($real, function (&$x) use ($sub, $o, $newCover) { if (($x['cover'] ?? null) === $sub . '/' . $o) $x['cover'] = $newCover; });
        }
    }
    foreach ($pairs as $o => $n) stats_move_photo_views($folderReal, $o, $n);
    // share links and collections that name the photo (a link by its folder's id and the photo's name, a chosen preview photo by its path; a collection the same, and its cover by path)
    $fid = folder_id_read($folderReal); $paths = [];
    if ($fid !== '' && count(folder_id_map_folders($dir, $GLOBALS['allFiles'] ?? ($GLOBALS['__admin_files'] ?? ($GLOBALS['files'] ?? [])))[$fid] ?? []) > 1) $fid = '';   // (a copy carries the same id: a link or collection that names a photo in it can't be told which folder is meant, so only paths are followed)
    foreach ($pairs as $o => $n) $paths[($folderRel === '' ? '' : $folderRel . '/') . $o] = ($folderRel === '' ? '' : $folderRel . '/') . $n;
    $need = false;
    foreach ((array) (links_read()['links'] ?? []) as $l) {
        if (!is_array($l)) continue;
        if (isset($paths[(string) ($l['pictureFile'] ?? '')])) $need = true;
        foreach ((array) ($l['scope']['photos'] ?? []) as $p) if (is_array($p) && $fid !== '' && ($p['fid'] ?? '') === $fid && isset($pairs[(string) ($p['name'] ?? '')])) $need = true;
    }
    if ($need) links_update(function (&$d) use ($fid, $pairs, $paths) {
        foreach ($d['links'] as &$l) {
            if (!is_array($l)) continue;
            if (isset($paths[(string) ($l['pictureFile'] ?? '')])) $l['pictureFile'] = $paths[$l['pictureFile']];
            if (isset($l['scope']['photos']) && is_array($l['scope']['photos'])) foreach ($l['scope']['photos'] as &$p) if (is_array($p) && $fid !== '' && ($p['fid'] ?? '') === $fid && isset($pairs[(string) ($p['name'] ?? '')])) $p['name'] = $pairs[$p['name']];
            unset($p);
        }
        unset($l);
    });
    $need = false;
    collections_cache_reset();
    $cd = is_file(collections_path()) ? json_file_read(collections_path(), collections_default()) : ['collections' => []];
    foreach ((array) ($cd['collections'] ?? []) as $r) {
        if (!is_array($r)) continue;
        if (isset($paths[(string) ($r['cover'] ?? '')])) $need = true;
        foreach ((array) ($r['items'] ?? []) as $it) if (is_array($it) && isset($it['file']) && $fid !== '' && ($it['fid'] ?? '') === $fid && isset($pairs[(string) $it['file']])) $need = true;
    }
    if ($need) collections_update(function (&$d) use ($fid, $pairs, $paths) {
        foreach ($d['collections'] as &$r) {
            if (!is_array($r)) continue;
            if (isset($paths[(string) ($r['cover'] ?? '')])) $r['cover'] = $paths[$r['cover']];
            if (isset($r['items']) && is_array($r['items'])) foreach ($r['items'] as &$it) if (is_array($it) && isset($it['file']) && $fid !== '' && ($it['fid'] ?? '') === $fid && isset($pairs[(string) $it['file']])) $it['file'] = $pairs[$it['file']];
            unset($it);
        }
        unset($r);
    });
}

/** A link or a collection names this photo: it gets an entry in its folder's settings, marked "linked", so the rename check keeps track of it (a public photo with no caption has no entry, so a rename
 *  would otherwise go unnoticed and the link would lose it). Nothing else is stored. */
function photo_link_mark($folderReal, $bare) {
    items_update($folderReal, function (&$d) use ($bare) {
        if (!isset($d['items'][$bare]) || !is_array($d['items'][$bare])) $d['items'][$bare] = [];
        $d['items'][$bare]['linked'] = true;
    });
}

/** The photos the existing links and collections name (made before this was kept track of) get their mark, once the owner opens the admin: only in the gallery's own folders (opening a page writes nothing into a
 *  place from elsewhere on the server: those are marked when a link or collection is next changed). */
function photo_refs_mark_existing() {
    static $done = false;
    if ($done) return; $done = true;
    $dir = $GLOBALS['dir']; $files = $GLOBALS['__admin_files'] ?? [];
    $todo = [];
    foreach ((array) (links_read()['links'] ?? []) as $l) if (is_array($l) && !link_is_public_log($l)) foreach ((array) ($l['scope']['photos'] ?? []) as $p) if (is_array($p) && is_string($p['fid'] ?? null) && is_string($p['name'] ?? null)) $todo[$p['fid']][$p['name']] = true;
    $cd = is_file(collections_path()) ? json_file_read(collections_path(), collections_default()) : ['collections' => []];
    foreach ((array) ($cd['collections'] ?? []) as $r) if (is_array($r)) foreach ((array) ($r['items'] ?? []) as $it) if (is_array($it) && isset($it['file']) && is_string($it['fid'] ?? null) && is_string($it['file'])) $todo[$it['fid']][$it['file']] = true;
    if (!$todo) return;
    $map = folder_id_map_folders($dir, $files); $ownRoot = rtrim((string) (realpath($dir) ?: $dir), '/') . '/';
    foreach ($todo as $fid => $names) {
        if (!isset($map[$fid]) || count($map[$fid]) !== 1) continue;
        $rel = $map[$fid][0]; $real = $rel === '' ? $dir : resolve_real_path($dir, $rel);
        if (!is_string($real) || !is_dir($real) || strpos(rtrim((string) (realpath($real) ?: $real), '/') . '/', $ownRoot) !== 0) continue;
        [$st, $d] = json_file_load(items_path($real), items_default());
        if ($st === 'broken') continue;
        $missing = [];
        foreach (array_keys($names) as $n) if (is_file($real . '/' . $n) && empty($d['items'][$n]['linked'])) $missing[] = $n;
        if ($missing) items_update($real, function (&$x) use ($missing) { foreach ($missing as $n) { if (!isset($x['items'][$n]) || !is_array($x['items'][$n])) $x['items'][$n] = []; $x['items'][$n]['linked'] = true; } });
    }
}

/** How long a private (or linked) photo's entry is kept after its file went missing, for a file that arrives later (a tool that deletes before it writes, a slow sync): the days. */
function rename_grace_seconds() { return 14 * 86400; }

function items_rename_compute($folderPath, $data, array $oldFp, array &$newFp, &$moves, &$heldNames, &$replaced) {
    global $mediaExtensions;
    $now = time(); $moves = []; $replaced = []; $heldNames = []; $newFp = [];
    $all = []; $media = [];
    foreach ((array) @scandir($folderPath) as $n) {   // (what is really there, by its exact name: a case-only rename is a rename)
        if (!is_string($n) || $n === '' || $n[0] === '.' || !is_file($folderPath . '/' . $n)) continue;
        $all[$n] = true;
        if (in_array(strtolower(pathinfo($n, PATHINFO_EXTENSION)), (array) $mediaExtensions, true)) $media[$n] = true;
    }
    $items = is_array($data['items'] ?? null) ? $data['items'] : [];
    $cur = []; $displaced = []; $lost = [];   // displaced: a file is there under the entry's name but it is not the file the entry was about (its size or date differs from what was written down)
    foreach ($items as $bare => $e) {
        if (!is_array($e)) continue;
        $old = (string) ($oldFp[$bare][0] ?? '');
        if (isset($all[$bare])) {
            $fp = file_fingerprint($folderPath . '/' . $bare); $cur[$bare] = $fp;
            if ($old !== '' && $fp !== '' && $old !== $fp) $displaced[$bare] = $old;
        } else $lost[$bare] = $old;
    }
    // where did each such file go? Any file now there with the fingerprint written down for it, that has no entry of its own or whose own entry is displaced, is the same file under another name
    $allFp = [];
    if ($displaced || array_filter($lost, function ($f) { return $f !== ''; })) foreach ($media as $n => $_) $allFp[$n] = $cur[$n] ?? file_fingerprint($folderPath . '/' . $n);
    $matches = []; $claims = [];
    foreach ($displaced + $lost as $src => $F) {
        if ($F === '') continue;
        foreach ($allFp as $t => $tfp) if ($tfp === $F && $t !== $src && (!isset($items[$t]) || isset($displaced[$t]))) { $matches[$src][] = $t; $claims[$t][] = $src; }
    }
    foreach ($matches as $src => $ts) if (count($ts) === 1 && count($claims[$ts[0]]) === 1) $moves[$src] = $ts[0];
    $newItems = $items;
    foreach ($moves as $src => $t) unset($newItems[$src]);
    foreach ($moves as $src => $t) {
        if (isset($items[$t]) && !isset($moves[$t]) && !photo_entry_is_mark_only($items[$t])) $replaced[$t] = $items[$t];   // (an entry the arriving photo replaces: what was typed for it is written down by the caller)
        $moved = $items[$src]; unset($moved['waiting'], $moved['waitingAt']);   // (a held file renamed stays held: it is still the owner's to decide)
        $newItems[$t] = $moved;
    }
    $data['items'] = $newItems;
    if ($moves) $data = photo_refs_rewrite_in_data($data, $moves);
    $rev = array_flip($moves);
    foreach ($data['items'] as $bare => $e) {   // fingerprints of what is there now
        if (!is_array($e) || !isset($all[$bare])) continue;
        $fp = $cur[$bare] ?? file_fingerprint($folderPath . '/' . $bare);
        if ($fp === '') continue;
        // another file under this name (not the one its settings were about): an explicit "public" or "show the location" is not given to it (it may be a different photo; an edited one gets its mark again by hand)
        if (isset($displaced[$bare]) && !isset($rev[$bare])) {
            if (($data['items'][$bare]['restriction'] ?? '') === 'public') unset($data['items'][$bare]['restriction']);
            if (($data['items'][$bare]['locationVisibility'] ?? '') === 'show') unset($data['items'][$bare]['locationVisibility']);
        }
        if (isset($rev[$bare])) { $newFp[$bare] = [$fp, (int) ($oldFp[$rev[$bare]][1] ?? $now)]; continue; }
        $newFp[$bare] = [$fp, ($oldFp[$bare][0] ?? null) === $fp ? (int) ($oldFp[$bare][1] ?? $now) : $now];   // (an edited-in-place photo is a photo seen as it is now)
    }
    // lost entries nothing matched: a private one holds back the files that might be it; a private or linked one is kept for a while (grace) for a file that arrives later
    foreach ($lost as $o => $F) {
        if (isset($moves[$o]) || !is_array($data['items'][$o] ?? null)) continue;
        $e = $data['items'][$o]; $private = ($e['restriction'] ?? '') === 'private'; $since = (int) ($oldFp[$o][1] ?? 0);
        if ($F !== '' && $private) {
            $size = explode('-', $F)[0];
            foreach ($media as $c => $_) {
                if (isset($data['items'][$c]) || (string) ($allFp[$c] ?? '') === '' || explode('-', $allFp[$c])[0] !== $size || (int) @filectime($folderPath . '/' . $c) < $since) continue;
                $from = array_values(array_unique(array_merge((array) ($data['items'][$c]['held']['from'] ?? []), [$o])));
                $data['items'][$c] = ['restriction' => 'private', 'held' => ['from' => $from, 'at' => (int) ($data['items'][$c]['held']['at'] ?? $now)]];
                $newFp[$c] = [$allFp[$c], $now]; $heldNames[$c] = $from;
            }
        }
        if ($F !== '' || !empty($e['waiting'])) {   // (every entry waits, not only a private or linked one: a photo moved to another folder is found by its fingerprint within the grace, see 027b; one already waiting ends on time even when its fingerprint was lost)
            $at = (int) ($e['waitingAt'] ?? 0) ?: $now;
            if ($now - $at > rename_grace_seconds()) {   // too long: an ordinary lost entry again (the clean-up writes what was typed in the Changes tab), a bare mark is dropped
                unset($data['items'][$o]['waiting'], $data['items'][$o]['waitingAt']);
                if (photo_entry_is_mark_only($data['items'][$o])) unset($data['items'][$o]);
            } elseif ($F !== '') {
                $data['items'][$o]['waiting'] = true; $data['items'][$o]['waitingAt'] = $at; $newFp[$o] = [$F, $since];
                // a waiting entry never opens anything up: whatever file it ends up on (back, renamed or moved), an explicit "public" or "show the location" is not carried
                if (($data['items'][$o]['restriction'] ?? '') === 'public') unset($data['items'][$o]['restriction']);
                if (($data['items'][$o]['locationVisibility'] ?? '') === 'show') unset($data['items'][$o]['locationVisibility']);
            }
        }
    }
    foreach ($data['items'] as $bare => &$e) {   // a photo that is back stops waiting and is no longer what a held file might be; a held file the owner made public by hand is not held any more
        if (!is_array($e)) continue;
        if (!empty($e['waiting']) && isset($all[$bare]) && isset($displaced[$bare]) && !isset($rev[$bare])) {   // (a different file came under the name of one that went missing: it starts clean, what was typed is written down by the caller; one that was private stays private, it may be that photo edited)
            $replaced[$bare] = $e; $e = ($e['restriction'] ?? '') === 'private' ? ['restriction' => 'private'] : [];
            continue;
        }
        if (isset($all[$bare])) unset($e['waiting'], $e['waitingAt']);
        if (!empty($e['held']['from'])) {
            $from = array_values(array_filter((array) $e['held']['from'], function ($o) use ($all) { return !isset($all[$o]); }));
            if ($from) $e['held']['from'] = $from; else unset($e['held']);
        }
        if (!empty($e['held']) && ($e['restriction'] ?? '') !== 'private') unset($e['held']);
    }
    unset($e);
    foreach ($data['items'] as $bare => $e) if ($e === []) unset($data['items'][$bare]);
    foreach ($heldNames as $c => $_) if (empty($data['items'][$c]['held'])) unset($heldNames[$c]);
    return $data;
}

/** Called by items_read() for every folder's data: the rename check, made here, before anyone is told what is private. The answer is used even where it can't be saved (then it is worked out again on the next
 *  request, from what was written down before, so a folder whose settings can't be written is protected too). Folders with no entries have nothing to protect and are not looked at. A look costs a stat of the folder and
 *  of each photo that has an entry; the folder's files are listed only when something changed. */
function items_dir_pass($folderPath, $data) {
    static $busy = false, $looked = [];
    if ($busy) return $data;
    if (empty($data['items']) || !is_array($data['items'])) { moves_sync_folder($folderPath, [], []); return $data; }   // (nothing here now: what the moved-photo list had for this folder goes, see 027b)
    if (isset($looked[$folderPath]) && $looked[$folderPath] == $data['items']) return $data;   // (looked at already in this request, and nothing has changed since: a photo made private is looked at again)
    $side = rename_side_load($folderPath);
    $dm = (int) @filemtime($folderPath); $quick = $side['dm'] === $dm && $dm < time() - 2;   // (a change in the last moments can share the modified time that was written down: looked at again until it is older)
    if ($quick) foreach ($data['items'] as $bare => $e) {
        if (!is_array($e)) continue;
        if (!empty($e['waiting'])) { if (time() - (int) ($e['waitingAt'] ?? 0) > rename_grace_seconds()) { $quick = false; break; } continue; }   // (a waiting entry whose time is up is let go even in a folder where nothing else changed)
        $fp = file_fingerprint($folderPath . '/' . $bare);
        if ($fp === '') continue;   // (no such file: nothing to be fooled by, and a file that comes back changes the folder's time)
        if ((string) ($side['fp'][$bare][0] ?? '') !== $fp) { $quick = false; break; }
    }
    if ($quick) { $looked[$folderPath] = $data['items']; moves_sync_folder($folderPath, $data['items'], $side['fp']); return $data; }
    $busy = true; $quietBefore = $GLOBALS['__moves_quiet'] ?? false; $GLOBALS['__moves_quiet'] = true;
    try {
        $moves = []; $heldNames = []; $newFp = []; $replaced = [];
        $new = items_rename_compute($folderPath, $data, $side['fp'], $newFp, $moves, $heldNames, $replaced);
        $saved = true;
        if (json_encode($new['items']) !== json_encode($data['items'])) {   // something was found out: the owner's data changes, inside the file's lock (two requests at once do it once)
            $m2 = []; $h2 = []; $fp2 = []; $r2 = []; $oldFp = $side['fp'];
            $failedBefore = !empty($GLOBALS['__data_write_failed']); $GLOBALS['__data_write_failed'] = false;
            items_update($folderPath, function (&$d) use ($folderPath, $oldFp, &$fp2, &$m2, &$h2, &$r2) { $d = items_rename_compute($folderPath, $d, $oldFp, $fp2, $m2, $h2, $r2); });
            $saved = empty($GLOBALS['__data_write_failed']); $GLOBALS['__data_write_failed'] = $failedBefore;
            if ($saved) { $moves = $m2; $heldNames = $h2; $newFp = $fp2; $replaced = $r2; }
            if ($saved && ($moves || $heldNames || $replaced)) {
                global $dir; $rel = $folderPath === ($dir ?? null) ? '' : (string) substr(scan_path_as_named($folderPath . '/x'), 0, -2);
                if ($replaced) { changes_record_removed_data($rel, $replaced); foreach (array_keys($replaced) as $rn) changes_kept_state($rel, $rn, 'done'); }   // (what was typed for a photo whose file is gone and whose name another photo took)
                if ($moves) {
                    photo_refs_after_rename($folderPath, $rel, $moves);
                    changes_record_carried($rel, $moves);
                    foreach ($moves as $o => $nw) changes_kept_state($rel, $o, 'renamed', $nw);
                    $GLOBALS['__rename_notices'][] = count($moves) === 1 ? 'A renamed photo kept its settings.' : count($moves) . ' renamed photos kept their settings.';
                }
                if ($heldNames) $GLOBALS['__rename_notices'][] = (count($heldNames) === 1 ? 'A file in ' : count($heldNames) . ' files in ') . ($rel === '' ? 'the top folder' : $rel) . (count($heldNames) === 1 ? ' is held back: it may be a private photo renamed.' : ' are held back: they may be private photos renamed.') . ' Open the folder to decide.';
            }
        }
        if ($saved) rename_side_store($folderPath, ['dm' => $dm, 'fp' => $newFp], $side);   // (not while the owner's data could not be saved: the next request works it out again from what was written down)
        $looked[$folderPath] = $new['items'];
    } finally { $busy = false; $GLOBALS['__moves_quiet'] = $quietBefore; }
    if ($saved) moves_sync_folder($folderPath, $new['items'], $newFp);   // (this folder's private sizes and lost photos, for the moved-photo check: see 027b)
    return $new;
}

/** What is held back anywhere in the gallery, for the admin's Health row, the Changes tab and the sidebar: [file => ['size', 'from' => [['name', 'caption'], ...]]]. Asked once per request. */
function held_back_files() {
    static $memo = null;
    if ($memo === null) {
        $dir = $GLOBALS['dir'] ?? ''; $files = $GLOBALS['__admin_files'] ?? ($GLOBALS['allFiles'] ?? ($GLOBALS['files'] ?? []));
        $memo = $files ? owner_held_state($dir, $files, $GLOBALS['itemsData'] ?? items_get_all_for_files($dir, $files)) : [];
    }
    return $memo;
}

/** For the owner's page: the files held back as possible renamed private photos, each with what the dialog says about the old photo(s): [file => ['size' => text, 'from' => [['name', 'caption'], ...]]]. */
function owner_held_state($dir, $files, $itemsData) {
    $out = [];
    foreach ($files as $f) {
        $held = $itemsData[$f]['held']['from'] ?? null;
        if (!is_array($held) || !$held) continue;
        $real = containing_folder_real_path($dir, $f);
        $stored = items_read($real)['items'] ?? [];
        $from = [];
        foreach ($held as $o) {
            $other = moves_held_parts($o);   // (a photo of another folder that this may be a move or a copy of: named by its path, see 027b)
            if ($other === null) { $from[] = ['name' => (string) $o, 'caption' => (string) ($stored[$o]['caption'] ?? '')]; continue; }
            $oReal = moves_real($other[0]); $oItems = [];
            if ($oReal !== null && is_file(items_path($oReal))) { [$ost, $od] = json_file_load(items_path($oReal), items_default()); if ($ost !== 'broken' && is_array($od['items'] ?? null)) $oItems = $od['items']; }   // (read as it is: no look at that folder from here)
            $from[] = ['name' => (string) $o, 'caption' => (string) ($oItems[$other[1]]['caption'] ?? ''), 'path' => substr((string) $o, 1), 'there' => $oReal !== null && is_file($oReal . '/' . $other[1])];
        }
        $bytes = (int) @filesize($real . '/' . basename($f));
        $out[$f] = ['size' => $bytes >= 1048576 ? round($bytes / 1048576, 1) . ' MB' : round($bytes / 1024) . ' KB', 'from' => $from];
    }
    return $out;
}

/**
 * Garbage-collects stale .gallery-items.php entries — a photo deleted
 * (or renamed by hand, not via a real folder rename) orphans its caption
 * entry within a folder that itself still exists. Same precedent as
 * thumbnail-cache cleanup: swept here, and reported through the existing
 * notices mechanism, the same way an unknown {photos:} reference already
 * is. A whole folder disappearing needs no separate handling — its
 * .gallery-items.php is deleted along with it in the same operation.
 *
 * An entry is an orphan only if its file is GONE from the disk — never
 * merely because a setting currently keeps that file out of the gallery.
 * Switching ENABLE_VIDEO off hides every video, and switching the thumbnail
 * cache off hides every HEIC photo; neither means those files were deleted,
 * and their captions, locations and hide flags must survive until the
 * setting is switched back on.
 */
function gc_items_data($dir, $files, &$galleryNotices) {
    foreach ((array) ($GLOBALS['__rename_notices'] ?? []) as $n) $galleryNotices[] = $n;   // (what the rename check did while the folders' data was being read, see items_dir_pass)
    $byFolder = [];
    foreach ($files as $file) {
        $byFolder[containing_folder_real_path($dir, $file)][] = basename($file);
    }
    // Only ever GC folders that actually have an items store — a gallery
    // that's never touched the admin tool pays nothing for this.
    $candidateFolders = array_unique(array_merge(array_keys($byFolder), [$dir]));
    $holds = null;
    foreach ($candidateFolders as $folderPath) {
        $path = items_path($folderPath);
        if (!file_exists($path)) continue;
        items_read($folderPath);   // (the rename check looks first, whatever read this folder before: an entry whose photo just went missing waits, it is not cleaned up)
        [$status, $stored] = json_file_load($path, items_default());
        if ($status === 'broken') {
            // (Not written to: see items_unreadable. The owner is told which folder, the visitor nothing.)
            $galleryNotices[] = 'The settings file of ' . ($folderPath === $dir ? 'the top folder' : 'the folder "' . basename($folderPath) . '"') . ' can\'t be read, so its photos are hidden from visitors until it is restored from a backup or deleted. The Health check in Settings names it.';
            items_unreadable($folderPath, $stored);
            continue;
        }
        $validBareNames = array_fill_keys($byFolder[$folderPath] ?? [], true);
        $folderRel = $folderPath === $dir ? '' : (string) substr(scan_path_as_named($folderPath . '/x'), 0, -2);
        $orphanCount = 0;
        foreach ($stored['items'] as $bare => $entry) {
            if (!isset($validBareNames[$bare]) && empty($entry['waiting']) && !photo_entry_is_mark_only($entry) && !file_exists($folderPath . '/' . $bare)) $orphanCount++;
        }
        if ($orphanCount === 0) {   // (nothing of the kind here: a note that this folder's typed data waits for its save is no longer true, e.g. the photos came back; asked once per look)
            if ($holds === null) $holds = changes_holds();
            if ($holds) { $rel0 = $folderPath === $dir ? '' : (string) substr(scan_path_as_named($folderPath . '/x'), 0, -2); if (isset($holds['datahold:' . md5($rel0)])) changes_removed_data_done($rel0); }
            continue;
        }
        $keptCount = 0; $goneNames = []; $logged = false; $saveRan = false; $firstCount = $orphanCount;
        if ($orphanCount > 0) items_update($folderPath, function (&$data) use ($validBareNames, $folderPath, $folderRel, &$orphanCount, &$keptCount, &$goneNames, &$logged, &$saveRan) {
            $saveRan = true;
            $gone = [];
            foreach ($data['items'] as $bare => $entry) {
                if (!isset($validBareNames[$bare]) && empty($entry['waiting']) && !photo_entry_is_mark_only($entry) && !file_exists($folderPath . '/' . $bare)) $gone[$bare] = $entry;
            }
            // what the Changes tab already shows on the photo's REMOVED line (kept while it waited) goes quietly: no second entry, no notice
            $quiet = changes_kept_waiting($folderRel, array_keys($gone));
            foreach (array_keys($quiet) as $bare) { unset($data['items'][$bare], $gone[$bare]); changes_kept_state($folderRel, $bare, 'done'); }
            if (!$gone) { $orphanCount = 0; return; }
            // (written in the Changes tab first, inside this save so that only one request does it; where no log is kept they go as before; where one is kept and can't take it, they stay)
            $rec = changes_record_removed_data($folderRel, $gone);
            if ($rec === false) { $keptCount = count($gone); $orphanCount = 0; return; }
            $logged = $rec === true;
            foreach (array_keys($gone) as $bare) { unset($data['items'][$bare]); changes_kept_state($folderRel, $bare, 'done'); }   // (a kept line that waited for it is closed: its words are in the entry just written)
            $orphanCount = count($gone); $goneNames = array_keys($gone);
        });
        // (a save that never began: the folder's file can't be opened for writing, so nothing was removed and nothing was written in the Changes tab. What stopped it is said as it is.)
        if ($firstCount > 0 && !$saveRan) {
            $cause = (string) (((array) ($GLOBALS['__data_write_cause'] ?? []))[$path] ?? '');
            $reason = ['file' => 'the web server may not open it for writing: it has another owner, or is read-only', 'lock' => 'the server would not let the gallery lock it, which it needs to save safely', 'busy' => 'other saves kept changing it for too long', 'dir' => 'it is a folder, not a file'][$cause] ?? (is_file($path) && !@is_writable($path) ? 'neither it nor its folder may be written by the web server' : 'its folder is not writable by the web server');
            $galleryNotices[] = $firstCount . ' caption/location/web ' . ($firstCount === 1 ? 'entry' : 'entries') . ' for deleted or renamed photos ' . ($firstCount === 1 ? 'is' : 'are') . ' still in ' . ($folderPath === $dir ? 'the top folder' : 'the folder "' . basename($folderPath) . '"') . ': its settings file could not be saved (' . $reason . '), so nothing was removed' . (changes_tab_wanted() ? ' and nothing was written in the Changes tab' : '') . '. It is tried again at the next look. The Health check in Settings says more.';
            $orphanCount = 0;
        }
        // (was it saved? the log has the entries by now, but the folder's own file may have refused them: no room, a quota. Then they are still there, and said to be.)
        if ($goneNames && array_intersect_key(items_read($folderPath)['items'] ?? [], array_flip($goneNames))) {
            $galleryNotices[] = count($goneNames) . ' caption/location/web ' . (count($goneNames) === 1 ? 'entry' : 'entries') . ' for deleted or renamed photos ' . (count($goneNames) === 1 ? 'is' : 'are') . ($logged ? ' written in the Changes tab, but' : '') . ' still in ' . ($folderPath === $dir ? 'the top folder' : 'the folder "' . basename($folderPath) . '"') . ': its settings file could not be saved (is the disk full, or is the folder not writable by the web server?). It is tried again at the next look. The Health check in Settings says more.';
            $orphanCount = 0;
        } elseif ($goneNames && $logged) changes_removed_data_done($folderRel);
        if ($keptCount > 0) $galleryNotices[] = $keptCount . ' caption/location/web ' . ($keptCount === 1 ? 'entry' : 'entries') . ' for deleted or renamed photos could not be written in the Changes tab (the log could not be written to), so ' . ($keptCount === 1 ? 'it was' : 'they were') . ' left where ' . ($keptCount === 1 ? 'it is' : 'they are') . ' and nothing was removed. It is tried again at the next look.';
        if ($orphanCount > 0) {
            $galleryNotices[] = $orphanCount === 1
                ? 'A caption/location/web entry for a deleted or renamed photo was cleaned up.' . (changes_tab_wanted() ? ' What it said is in the Changes tab.' : '')
                : $orphanCount . ' caption/location/web entries for deleted or renamed photos were cleaned up.' . (changes_tab_wanted() ? ' What they said is in the Changes tab.' : '');
        }
    }
}

/* -----------------------------------------------------------------------
 * The admin editor (?admin). Entirely inert when ADMIN_PASSWORD is
 * empty — see its own doc comment above. Manages the current folder's
 * (root or one subfolder) caption/location/web per item, its folder- or
 * filename-group display names, its chosen cover photo, and every .md
 * in it (active or not) with raw-text save/save-as/delete.
 * ----------------------------------------------------------------------- */

/** ?admin's own &folder= — validated against the real $folderGroupKeys
 *  the same way the public ?folder= is. false means "was given but
 *  invalid" (caller 404s); null means root. */
function admin_resolve_folder($files) {
    if (!isset($_GET['folder'])) return null;
    $requested = $_GET['folder'];
    // Valid at any depth, but only if the script's own file list has
    // something under it — same allowlist-not-trust rule as the public
    // ?folder=.
    if (!empty(folder_files_under($files, $requested))) return $requested;
    return is_string($requested) && AUTO_GROUP_BY_FOLDER && collection_at($GLOBALS['dir'], $requested, $files) !== null ? $requested : false;   // (a collection has a settings page of its own)
}

/** Every folder at every depth, as a flat row of links labelled with the
 *  full path — parents before children, so the tree reads top-down. */
/** How many photos/videos each folder holds: [own, total] keyed by folder path
 *  ('' is the root). "Own" is what is directly in that folder (what its Photos
 *  tab lists); "total" includes everything beneath it. */
function admin_folder_counts($files) {
    $own = []; $total = [];
    foreach ($files as $f) {
        $d = dirname($f);
        $d = ($d === '.' || $d === '') ? '' : $d;
        $own[$d] = ($own[$d] ?? 0) + 1;
        for ($p = $d; ; $p = (strpos($p, '/') === false ? '' : substr($p, 0, strrpos($p, '/')))) {
            $total[$p] = ($total[$p] ?? 0) + 1;
            if ($p === '') break;
        }
    }
    return [$own, $total];
}

/** The folders as a tree: each folder under its parent with guide lines, a
 *  count of what is directly in it, and a chevron to fold the ones beneath it.
 *  The folder being edited is marked (the script keeps its ancestors open and
 *  folds the other branches; without JavaScript everything stays open). */
function render_admin_folder_nav($files, $currentFolder) {
    $folderPaths = all_folder_paths($files);   // (no subfolders still leaves the Root entry: it is the way back to the folder's own tabs from Edited, Share and Settings)
    [$own, $total] = admin_folder_counts($files);
    $children = [];
    foreach ($folderPaths as $path) {
        $parent = strpos($path, '/') === false ? '' : substr($path, 0, strrpos($path, '/'));
        $children[$parent][] = $path;
    }
    $collNodes = []; $collCount = [];   // the collections stand among the folders they live beside, in italics (they are not folders on disk)
    if (AUTO_GROUP_BY_FOLDER && collections_any()) {
        foreach (collections_registry($GLOBALS['dir'], $files)['byPath'] as $cPath => $cRec) {
            $cPath = (string) $cPath;   // (an address of digits is a number as a key)
            $collNodes[$cPath] = $cRec; $collCount[$cPath] = count(collection_member_files($GLOBALS['dir'], $cRec, $files));
            $children[$cRec['parentPath']][] = $cPath;
        }
        foreach ($children as $cParent => $cList) { usort($cList, function ($a, $b) { return strnatcasecmp(basename($a), basename($b)); }); $children[$cParent] = $cList; }
    }
    $link = function ($path, $label, $href) use ($own, $total, $currentFolder, $collNodes, $collCount) {
        $current = ($path === '' ? $currentFolder === null : $currentFolder === $path);
        if (isset($collNodes[$path])) {
            return '<a href="' . $href . '"' . ($current ? ' class="current coll" aria-current="page"' : ' class="coll"') . ' title="' . htmlspecialchars('Collection: ' . $collCount[$path] . ' photo' . ($collCount[$path] === 1 ? '' : 's') . ' in it', ENT_QUOTES, 'UTF-8') . '">'
                 . '<span class="fname coll">' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</span><span class="fcount">' . $collCount[$path] . '</span></a>';
        }
        $here = $own[$path] ?? 0; $all = $total[$path] ?? 0;
        $title = ($path === '' ? 'Root' : $path) . ': ' . $here . ' here' . ($all !== $here ? ', ' . $all . ' including subfolders' : '');
        return '<a href="' . $href . '"' . ($current ? ' class="current" aria-current="page"' : '') . ' title="' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '">'
             . '<span class="fname">' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</span><span class="fcount">' . $here . '</span></a>';
    };
    $branch = function ($parent) use (&$branch, $children, $link, $collNodes) {
        $out = '';
        foreach ($children[$parent] ?? [] as $path) {
            $kids = !empty($children[$path]);
            $label = isset($collNodes[$path]) ? ($collNodes[$path]['title'] !== '' ? $collNodes[$path]['title'] : basename($path)) : basename($path);
            $out .= '<li' . ($kids ? ' class="has-children"' : '') . '>'
                  . ($kids ? '<button type="button" class="ftoggle" aria-expanded="true" aria-label="Show or hide the folders inside ' . htmlspecialchars(basename($path), ENT_QUOTES, 'UTF-8') . '"></button>' : '')
                  . $link($path, $label, '?admin&amp;folder=' . htmlspecialchars(rawurlencode($path), ENT_QUOTES, 'UTF-8'));
            if ($kids) $out .= '<ul>' . $branch($path) . '</ul>';
            $out .= '</li>';
        }
        return $out;
    };
    $hiddenHtml = '';
    if (!AUTO_GROUP_BY_FOLDER) {   // folders that exist but are not shown (Show subfolders is off): listed greyed, so they are not a surprise
        [$hiddenFolders] = hidden_subfolders_summary($GLOBALS['dir'], $GLOBALS['mediaExtensions'] ?? []);
        foreach ($hiddenFolders as $hf) $hiddenHtml .= '<li class="hidden-folder" title="Not shown: Show subfolders is off"><span class="fname">' . htmlspecialchars($hf['name'], ENT_QUOTES, 'UTF-8') . '</span><span class="fcount">' . (int) $hf['count'] . '</span><span class="ftag">hidden</span></li>';
        if ($hiddenHtml !== '') $hiddenHtml .= '<li class="hidden-note">Subfolders are off. <a href="#site" onclick="return adminGoTo(\'site\', \'setting-AUTO_GROUP_BY_FOLDER\');">Show subfolders</a></li>';
    }
    return '<nav class="admin-folder-nav" aria-label="Folders"><ul class="ftree"><li>' . $link('', 'Root', '?admin') . '</li>' . $branch('') . $hiddenHtml . '</ul></nav>';
}

/** The notes reference: everything about writing a notes file, in full, beside
 *  the editors rather than folded away. The Insert buttons put a directive at
 *  the cursor of the note you last clicked in (plain text insertion, no
 *  different from typing it, so it never touches the byte-for-byte save
 *  guarantee of the textarea itself). */
function render_admin_notes_reference() {
    $e = function ($t) { return htmlspecialchars($t, ENT_QUOTES, 'UTF-8'); };
    $c = function ($t) use ($e) { return '<code>' . $e($t) . '</code>'; };
    $ins = function ($label, $snippet) use ($e) { return '<button type="button" class="admin-insert-btn" data-snippet="' . $e($snippet) . '">' . $e($label) . '</button>'; };
    $ex = function ($t) use ($e) { return '<pre class="ref-example">' . $e($t) . '</pre>'; };
    ob_start();
?>
    <h2 class="section-title">How notes work</h2>
    <nav class="ref-tabs" role="tablist" aria-label="Notes reference sections">
      <button type="button" role="tab" data-ref="start" class="active">Start here</button>
      <button type="button" role="tab" data-ref="format">Formatting</button>
      <button type="button" role="tab" data-ref="directives">Directives</button>
      <button type="button" role="tab" data-ref="photos">Photos</button>
      <button type="button" role="tab" data-ref="folders">Folders</button>
      <button type="button" role="tab" data-ref="fix">Fixing</button>
    </nav>

    <section class="ref-panel" data-ref="start">
      <h3>Start here</h3>
      <p>A notes file is a short box of text at the top of a page. Add <strong>directives</strong> in {curly braces} to attach photos, mark things sold, or colour a box. A complete small example:</p>
      <?= $ex("{gallery}\n# Summer trip\n\nOur week in Lisbon. {color: gold}\n\nHand-built keyboard, 65%. {group: Keyboard} {photos: kb1.jpg, kb2.jpg}\n\nThis one has gone. {sold}") ?>
      <ol class="ref-steps">
        <li>The <strong>first line must be exactly</strong> <?= $c('{gallery}') ?>. Any other <code>.md</code> file is left completely alone (a personal notes file is never read). A file without it is listed as "not active", with a one-click button to add the line.</li>
        <li>A <?= $c('# Heading') ?> on the next line becomes the <strong>page title</strong> (in the gallery's first notes file) and isn't repeated in the box. A <strong>Gallery title</strong> set in Settings wins over it.</li>
        <li>A paragraph can carry directives. A directive only ever affects <strong>its own paragraph</strong>, and visitors never see it.</li>
        <li>A notes file inside a folder shows on <strong>that folder's page</strong> and works the same way there.</li>
      </ol>
      <p class="hint">Not sure where to look? <button type="button" class="linklike" data-goto="directives">What can I put in {braces}?</button> <button type="button" class="linklike" data-goto="photos">How do I attach photos?</button> <button type="button" class="linklike" data-goto="fix">Something isn't working.</button></p>
    </section>

    <section class="ref-panel" data-ref="format">
      <h3>Formatting</h3>
      <table class="ref-table">
        <tr><td><?= $c('# Heading') ?><br><?= $c('## Smaller') ?> <?= $c('### Smaller still') ?></td><td>Headings</td></tr>
        <tr><td><?= $c('**bold**') ?> <?= $c('*italic*') ?> <?= $c('_italic_') ?><br><?= $c('***both***') ?> <?= $c('__underline__') ?><br><?= $c('~~strikethrough~~') ?></td><td>Text styles</td></tr>
        <tr><td><?= $c('`code`') ?></td><td>Inline code, shown as typed (this is also how you write a directive without it doing anything: <?= $c('`{sold}`') ?> shows the word and marks nothing)</td></tr>
        <tr><td><?= $c('[words](https://example.com)') ?></td><td>A link. Only <code>http://</code> and <code>https://</code> addresses become links.</td></tr>
        <tr><td><?= $c('- an item') ?> <?= $c('* an item') ?><br><?= $c('1. a numbered item') ?></td><td>Bulleted and numbered lists</td></tr>
        <tr><td><?= $c('> a quote') ?></td><td>A block quote</td></tr>
        <tr><td><?= $c('```') ?> on its own line, before and after</td><td>A block of code, shown exactly as typed</td></tr>
      </table>
      <p class="hint">HTML you type is never run: it appears as plain text.</p>
    </section>

    <section class="ref-panel" data-ref="directives">
      <h3>Directives</h3>
      <p>Write them anywhere in a paragraph. Press a button to put one at the cursor of the note you last clicked in.</p>
      <div class="ref-cards">
        <div class="ref-card"><div class="ref-card-head"><?= $ins('Group a box', '{group: Name}') ?> <?= $c('{group: Name}') ?></div>
          <p>Draws a labelled <strong>box</strong> around this paragraph's photos, with its own view count. On its own it renames a box the gallery already made (a folder, or <code>alpha_01.jpg</code> and <code>alpha_02.jpg</code> grouped by name).</p></div>
        <div class="ref-card"><div class="ref-card-head"><?= $ins('Claim photos', '{photos: a.jpg, b.jpg}') ?> <?= $c('{photos: a.jpg, b.jpg}') ?></div>
          <p>Attaches exactly these files to this paragraph, <strong>whatever they're called</strong>. Separate names with commas, spelled as in the folder. A file belongs to one paragraph only: the first claim wins.</p></div>
        <div class="ref-card"><div class="ref-card-head"><?= $ins('Accent color', '{color: #ff0000}') ?> <?= $c('{color: gold}') ?> or <?= $c('{color: #5865f2}') ?></div>
          <p>The accent colour of that item's box: a hex code or a plain colour word. The paragraph's own text gets a bar in the same colour, so the two read as one item; with no photo or folder to colour, the bar is all it does.</p></div>
        <div class="ref-card"><div class="ref-card-head"><?= $ins('Sold', '{sold}') ?> <?= $c('{sold}') ?></div>
          <p>Marks the item <strong>sold</strong>: dimmed, struck-through text, grayscale photos and a red SOLD ribbon.</p></div>
        <div class="ref-card"><div class="ref-card-head"><?= $ins('Reserved', '{reserved}') ?> <?= $c('{reserved}') ?> or <?= $c('{held}') ?></div>
          <p>Marks it <strong>reserved</strong>: an orange tag; the photos stay in colour.</p></div>
        <div class="ref-card"><div class="ref-card-head"><?= $c('{left}') ?> <?= $c('{center}') ?> <?= $c('{right}') ?></div>
          <p>Aligns that paragraph's text (or a heading's, written at the end of its line). Notes are left-aligned; a folder's or the gallery's description box is centred unless you say otherwise.</p></div>
      </div>
      <p class="hint insert-hint" hidden>Click inside the note you want to add it to first, then press the button.</p>
      <p class="hint">If an item has both, sold wins over reserved, and either one overrides a custom colour, so the signal is never ambiguous.</p>
    </section>

    <section class="ref-panel" data-ref="photos">
      <h3>Attaching photos to a paragraph</h3>
      <p>Three ways, from least to most typing:</p>
      <ol class="ref-steps">
        <li><strong>Just mention it.</strong> If a paragraph contains a photo's name as a whole word (not case-sensitive), its photos appear under it. With filename grouping off the name is the file's name without its extension (<code>zebra.jpg</code> is "zebra"); with it on, a trailing <code>_01</code> or <code>-02</code> is dropped, so <code>alpha_01.jpg</code> and <code>alpha_02.jpg</code> are both "alpha".</li>
        <li><strong>List them</strong>, which works with any filenames:
          <?= $ex("The blue one is my favourite. {photos: IMG_0231.jpg, IMG_0232.jpg}") ?></li>
        <li><strong>List them and give the item a box:</strong>
          <?= $ex("Hand-built keyboard, 65%. {group: Keyboard} {photos: kb1.jpg, kb2.jpg} {color: gold}") ?></li>
      </ol>
      <p>A photo you list always beats the automatic matching, and is taken out of it.</p>
      <h3>Where a directive applies</h3>
      <p>A directive only ever affects <strong>its own paragraph</strong>, never the one above or below, even with nothing in between. A paragraph ends at a <strong>blank line</strong> (the usual cause of surprises), a heading, a quote or a list item (each stands alone), a code block, and a line starting <?= $c('(1)') ?>, <?= $c('(2)') ?> and so on, which starts a new paragraph straight away so a numbered listing needs no blank lines.</p>
      <p>So this does <em>not</em> work as hoped, because the blank line makes two paragraphs:</p>
      <?= $ex("Take a look at my rack\n\n{group: Rack} {photos: rack.jpg, rack2.jpg}") ?>
      <p>Remove the blank line to make it one item:</p>
      <?= $ex("Take a look at my rack. {group: Rack} {photos: rack.jpg, rack2.jpg}") ?>
    </section>

    <section class="ref-panel" data-ref="folders">
      <h3>Notes and folders</h3>
      <p>Notes work the same at the top and inside every folder: a notes file affects the page it sits on, and can use every directive on the photos <strong>directly in its own folder</strong>.</p>
      <table class="ref-table">
        <tr><td>Mention a folder's name</td><td>Write a subfolder's name as a whole word in a paragraph. A <em>cover card</em> takes that paragraph's <?= $c('{sold}') ?>, <?= $c('{reserved}') ?> and <?= $c('{color:}') ?>. With <em>Inline</em> folders its photos also appear under the paragraph.</td></tr>
        <tr><td><?= $c('{group: Name}') ?> on a folder's paragraph</td><td>Renames that folder's card or box on the page you're on. To rename it everywhere, use the folder's <strong>Display name</strong> in its settings.</td></tr>
        <tr><td><?= $c('{photos: a.jpg}') ?></td><td>Reaches photos <strong>directly in the folder the notes are in</strong>. A photo inside a subfolder can't be claimed from above: write the subfolder's name instead, or put the notes in that subfolder.</td></tr>
        <tr><td>Mention a photo by name</td><td><?= $c('eiffel') ?> pulls <code>eiffel.jpg</code> up to the paragraph, in any folder's notes.</td></tr>
        <tr><td>The photo viewer</td><td>The arrows stay inside one folder, so a trip's days don't run into each other.</td></tr>
      </table>
    </section>

    <section class="ref-panel" data-ref="fix">
      <h3>If something doesn't work</h3>
      <p>The page shows a small, collapsed <strong>setup notices</strong> banner when something in a notes file didn't resolve:</p>
      <ul>
        <li>a filename in <?= $c('{photos:}') ?> that isn't in the folder, or is inside a subfolder,</li>
        <li>a file claimed twice, or a <?= $c('{group:}') ?> name used twice,</li>
        <li>a directive cut off from its text by a blank line,</li>
        <li>a <code>.md</code> file missing <?= $c('{gallery}') ?>.</li>
      </ul>
      <h3>Showing a directive as text</h3>
      <p>To write about a directive without it doing anything, put it in backticks: <?= $c('`{sold}`') ?> shows the word <code>{sold}</code> and marks nothing. Everything on this page is written that way.</p>
      <p class="hint">The complete reference, with a table of every combination of <code>{group:}</code> and <code>{photos:}</code>, is in the README under "Directive syntax".</p>
    </section>
<?php
    return ob_get_clean();
}

/**
 * Processes exactly one admin POST action. Every action is CSRF-checked
 * first; a save can touch at most one concern (an item, a group label, a
 * folder setting, or one .md file) so a failure in one never silently
 * implies success in another — reported per-action, not assumed
 * all-or-nothing.
 */
/** A short fingerprint of one record as it was when an admin form was
 *  rendered, posted back as `loaded_hash` and compared against the record
 *  as it is at save time, under the same lock. If it differs, someone
 *  else (a second tab, a second device) changed that exact record in the
 *  meantime — warn instead of silently overwriting. Per-record, not
 *  per-file: two sessions editing *different* photos in one folder never
 *  collide. A save with no loaded_hash at all (an older client) skips the
 *  check rather than failing. */
function admin_record_hash($record) {
    return md5(json_encode($record));
}

/** The fingerprint of a photo's own record for the stale-edit check. Its privacy and location-visibility switches save
 *  by themselves, so they are left out: flipping one must not make the photo's caption form look out of date. */
function admin_item_record_hash($entry) {
    unset($entry['restriction'], $entry['locationVisibility'], $entry['addr'], $entry['linked'], $entry['held'], $entry['waiting'], $entry['waitingAt']);   // (the photo's address is replaced by itself too; the rename check's marks are not something another tab changed)
    return admin_record_hash($entry);
}

/** The folder-level fields the "This folder's own settings" form edits,
 *  normalized so the render-time and save-time fingerprints match. */
function folder_identity_record($data) {
    return [
        'displayName' => $data['displayName'] ?? null,
        'description' => $data['description'] ?? null,
        'dates' => $data['dates'] ?? null,
        'sortOrder' => $data['sortOrder'] ?? null,
        'photoSort' => $data['photoSort'] ?? null,
    ];
}

/** The fingerprint of a notes file as the editor was opened on it (32 hex digits), or nothing when what was posted is not that: it is printed back into the
 *  form when a save is refused, so only a real fingerprint is kept. */
function admin_notes_fingerprint($value) {
    return is_string($value) && preg_match('/^[0-9a-f]{32}$/', $value) === 1 ? $value : '';
}

/** A new note's file name ("....md") with every dot but the one before the final "md" turned into _ (the page's script does the same as you type). */
function admin_notes_name_without_dots($name) {
    $name = (string) $name;
    if (strlen($name) < 3 || strcasecmp(substr($name, -3), '.md') !== 0) return str_replace('.', '_', $name) . '.md';
    return str_replace('.', '_', substr($name, 0, -3)) . substr($name, -3);
}

/** What the answer adds when a note's name was changed because it had a dot in it ('' when it was not). */
function admin_notes_renamed_say($from) {
    return $from === '' ? '' : ' (a dot in a note\'s name becomes _, because a web server can take a name with ".php" in it for a script: "' . $from . '" would have been one)';
}

/** A function, not a const: the admin route runs before execution ever
 *  reaches this point in the file, and only functions are hoisted. */
function admin_stale_message() {
    return ' was changed somewhere else (another tab or device) since you opened this page, so nothing was saved. Reload to see the current values, then make your change again.';
}

/** The first $max characters of $text (not bytes: a cut in the middle of a character is not valid text, and the data file that held
 *  it could not be written). Without the mbstring extension the characters are counted by the pattern matcher. */
function text_clip($text, $max) {
    $text = (string) $text; $max = max(0, (int) $max);
    if (function_exists('mb_substr')) return mb_substr($text, 0, $max, 'UTF-8');
    if ($max <= 65000 && preg_match('/^.{0,' . $max . '}/su', $text, $m) === 1) return $m[0];
    return substr($text, 0, $max);
}

/** The longest each text the owner types may be, in characters. The pages show it beside the field (n / max) and a save past it is refused with the number. */
function text_limits() {
    return ['caption' => 1000, 'web' => 500, 'place' => 100, 'name' => 200, 'notes' => 50000, 'description' => 1000, 'dates' => 80, 'linkname' => 80, 'linknote' => 200, 'linktitle' => 80];
}
function text_limit($key) { return (int) (text_limits()[$key] ?? 0); }
function text_length($text) { $text = (string) $text; return function_exists('mb_strlen') ? mb_strlen($text, 'UTF-8') : (int) (preg_match_all('/./su', $text) ?: strlen($text)); }
/** Control characters dropped (a form field has no use for them); newline and tab stay when $keep says so. */
function text_strip_controls($text, $keep = "\n\t") {
    $drop = '';
    foreach (range(0, 31) as $c) if (strpos((string) $keep, chr($c)) === false) $drop .= sprintf('\x%02X', $c);
    return (string) preg_replace('/[' . $drop . '\x7F]/u', '', (string) $text);
}
/** The first refusal among [noun, new text, the text it replaces, limit key]: a text past its limit is refused with the number and what to do, unless it is the very text already saved (one kept from before the limit is not locked out, only what is changed is held to it). '' when all fit. */
function text_limit_refusal(array $checks) {
    foreach ($checks as [$noun, $new, $old, $key]) {
        $max = text_limit($key); $n = text_length($new);
        if ($n > $max && (string) $new !== trim(text_strip_controls((string) $old))) return 'The ' . $noun . ' is ' . number_format($n) . ' characters; the limit is ' . number_format($max) . '. Shorten it and save again; nothing was changed.';
    }
    return '';
}

/** Plain single-line-ish text from a form field: control characters
 *  dropped, whitespace runs collapsed, length capped. Output is always
 *  HTML-escaped where it's shown, so this is about tidiness and bounding
 *  what a .gallery-items.php can grow to, not about escaping. */
/** Like admin_clean_text() but keeps line breaks and blank lines (a folder's description is a little Markdown, so
 *  paragraphs and lists must survive): carriage returns and control characters dropped, runs of blank lines
 *  collapsed to one, trailing spaces trimmed, length capped. */
function admin_clean_description($value, $maxLen) {
    $text = str_replace(["\r\n", "\r"], "\n", (string) $value);
    $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text);
    $text = preg_replace('/\t/', ' ', (string) $text);
    $text = preg_replace('/[ ]+\n/', "\n", (string) $text);
    $text = trim(preg_replace('/\n{3,}/', "\n\n", (string) $text));
    return text_clip($text, $maxLen);
}

/** A folder's (or the gallery's) description as HTML: the same small Markdown as the notes (bold, italic, links, lists,
 *  headings), centred by default; {left}, {center} or {right} in a paragraph sets that paragraph's alignment. */
function render_description_html($text) {
    $colors = []; $status = []; $labels = []; $claims = [];
    return markdown_to_html(protect_inline_code((string) $text), [], [], $colors, $status, $labels, $claims, []);
}

function admin_clean_text($value, $maxLen) {
    $text = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string) $value);
    $text = trim(preg_replace('/\s+/u', ' ', (string) $text));
    return text_clip($text, $maxLen);
}

/** The admin password rule: at least 8 characters, with a letter (either case) and a number. It is the one credential
 *  that can change the gallery. */
function admin_password_ok($pw) {
    return strlen($pw) >= 8 && preg_match('/[A-Za-z]/', $pw) && preg_match('/\d/', $pw);
}

/** What is wrong with a password's length, in words, or '': bcrypt (what stores every password here) reads only the first 72 BYTES, so a longer one
 *  would be accepted and then sign in with just those 72, which is weaker than it looks. Said in bytes because that is what counts: a letter, digit
 *  or symbol on a plain keyboard is one byte, so most passwords fit; an accented letter takes two, other alphabets two or three, an emoji four. */
function password_length_problem($pw, $what) {
    $n = strlen((string) $pw);
    if ($n <= 72) return '';
    return $what . ' is ' . $n . ' bytes long, and the most the gallery can use is 72 (a plain letter, digit or symbol is one byte; an accented letter takes two, a letter of another alphabet two or three, an emoji four, so those fit fewer). Use a shorter one.';
}

/** Answers a request made by the admin page's own script (a switch saved in
 *  place) with JSON, and ends the request. */
function admin_json_exit($payload) {
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode($payload, JSON_HEX_TAG | JSON_HEX_AMP);
    exit;
}

/** A folder's own order of photos (or a collection's), as the settings form posts it: the array kept in its record, or [] for "follow the site's". */
function admin_photo_sort_from_post() {
    $own = [];
    $order = (string) $_POST['photo_sort_order'];
    if (in_array($order, ['name', 'taken', 'modified'], true)) $own['order'] = $order;
    $dirChoice = (string) ($_POST['photo_sort_dir'] ?? '');
    if ($dirChoice === 'asc' || $dirChoice === 'desc') $own['desc'] = $dirChoice === 'desc';
    if (array_key_exists('photo_sort_first', $_POST)) {   // the list form: "" = follow the site's, "own" = this folder's own list
        if ((string) $_POST['photo_sort_first'] === 'own') {
            foreach (['private', 'video', 'located'] as $kind) $own[$kind] = ((string) ($_POST['photo_sort_' . $kind] ?? 'off')) === 'on';
            $kinds = array_map('trim', explode(',', (string) ($_POST['photo_sort_priority'] ?? '')));
            $want = ['private', 'video', 'located']; $sortedKinds = $kinds; sort($sortedKinds); sort($want);
            if ($sortedKinds === $want) $own['priority'] = $kinds;
            // A list that would sort exactly as the site's does is not a setting of this folder's own (so it keeps following the site).
            if (isset($own['priority'])) {
                $namesMap = sort_priority_names();
                $ownEff = array_values(array_filter($own['priority'], function ($k) use ($own) { return !empty($own[$k]); }));
                $siteEff = array_values(array_filter(sort_priority_list(), function ($k) use ($namesMap) { return (bool) constant($namesMap[$k][2]); }));
                if ($ownEff === $siteEff) foreach (['private', 'video', 'located', 'priority'] as $drop) unset($own[$drop]);
            }
        }
    } else {
        foreach (['private', 'video', 'located'] as $kind) {
            $choice = (string) ($_POST['photo_sort_' . $kind] ?? '');
            if ($choice === 'on' || $choice === 'off') $own[$kind] = $choice === 'on';
        }
    }
    return $own;
}

/** One photo's own record, as the editor in the viewer shows it: caption, link, place, the two switches, whether it is the
 *  folder's cover, and the fingerprint a later save is checked against. A place read from the photo's GPS but not saved yet
 *  comes back as `auto` (not as `lat`/`lng`), so opening the editor never turns it into a saved location by itself. */
function admin_item_json($dir, $files) {
    header('Cache-Control: no-store');
    $file = (string) $_GET['item'];
    if ($file === '' || strpos($file, "\0") !== false || !in_array($file, $files, true)) {
        http_response_code(404);
        admin_json_exit(['ok' => false, 'text' => 'Unknown file.']);
    }
    $real = containing_folder_real_path($dir, $file);
    $bare = basename($file);
    $data = items_read($real);
    $entry = $data['items'][$bare] ?? [];
    $rest = item_restriction($entry);
    $folderPrivate = folder_above_is_private($dir, $file);
    $vis = $entry['locationVisibility'] ?? 'inherit';
    $loc = $entry['location'] ?? null;
    $auto = null;
    if ($loc === null && empty($entry['locationCleared']) && ENABLE_PHOTO_LOCATION) {
        if (media_meta_enabled()) {
            $rec = media_meta_load($real)[$bare] ?? null;
            $fromFile = media_meta_fresh($rec, $real . '/' . $bare) ? media_file_location($entry, $rec) : null;
            if ($fromFile !== null) $auto = ['lat' => $fromFile['lat'], 'lng' => $fromFile['lng']];
        } else {
            $auto = extract_photo_gps(resolve_real_path($dir, $file));   // (no cache to keep a record in: read it now)
        }
    }
    $cover = $data['cover'] ?? null;
    admin_json_exit([
        'ok' => true,
        'file' => $file,
        'caption' => (string) ($entry['caption'] ?? ''),
        'web' => (string) ($entry['web'] ?? ''),
        'lat' => $loc !== null ? (string) $loc['lat'] : '',
        'lng' => $loc !== null ? (string) $loc['lng'] : '',
        'label' => $loc !== null ? (string) ($loc['label'] ?? '') : '',
        'auto' => $auto !== null ? ['lat' => (string) $auto['lat'], 'lng' => (string) $auto['lng']] : null,
        'hash' => admin_item_record_hash($entry),
        'private' => $rest === 'private' || ($rest === 'inherit' && $folderPrivate),
        'own' => $rest === 'inherit' ? '' : $rest,   // the photo's own setting: "private", "public", or "" (it follows its folder)
        'folderPrivate' => $folderPrivate,
        'locationOwn' => $vis === 'show' || $vis === 'hide' ? $vis : '',   // (the photo's own choice: "" when it follows its folder)
        'locationShown' => $vis === 'show' || ($vis === 'inherit' && folder_location_on($dir, dirname($file) === '.' ? '' : dirname($file))),
        'folderLocationOn' => folder_location_on($dir, dirname($file) === '.' ? '' : dirname($file)),
        'locationsOff' => !ENABLE_PHOTO_LOCATION,
        'cover' => is_string($cover) && $cover !== '' && $cover === $bare,
        'views' => TRACK_VIEWS ? (int) (stats_get_all_photo_views($dir, [$file])[$file] ?? 0) : null,
    ]);
}

function handle_admin_post($dir, $adminFolderPath, $adminFolderReal, $files, $groups, $explicitGroups) {
    // Normalize every posted value once, up front: a field sent as an
    // array (name[]=x) is dropped to '' rather than reaching code that
    // expects a string, and NUL bytes — which make file functions throw —
    // are removed. No admin field is ever legitimately either.
    foreach ($_POST as $postKey => $postValue) {
        $_POST[$postKey] = is_string($postValue) ? str_replace("\0", '', $postValue) : '';
    }
    $isFetch = ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'gallery-fetch';
    if (!admin_csrf_valid($_POST['csrf_token'] ?? '')) {
        if ($isFetch) admin_json_exit(['ok' => false, 'text' => 'Your session expired — reload the page and sign in again.']);
        return ['type' => 'error', 'text' => 'Your session expired — please try again.'];
    }
    // A posted value that isn't valid text can't be kept in the gallery's data files (a browser always sends valid text; a script or a
    // broken client may not): nothing is saved, and the answer names the field so it can be retyped.
    $fieldNames = ['caption' => 'Caption', 'description' => 'Description', 'dates' => 'Dates', 'display_name' => 'Name', 'web' => 'Web link', 'label' => 'Place name', 'loc_label' => 'Place name', 'coll_address' => 'Address', 'name' => 'Name'];
    foreach ($_POST as $postKey => $postValue) {
        if ($postKey === 'csrf_token' || preg_match('//u', $postValue) === 1) continue;
        $what = isset($fieldNames[$postKey]) ? 'the ' . $fieldNames[$postKey] . ' field' : (preg_match('/^[a-z_]{1,40}$/', (string) $postKey) ? 'the "' . $postKey . '" field' : 'one of the fields');
        $text = 'Nothing was saved: ' . $what . ' contains a character the gallery can\'t store (it isn\'t valid text). Retype that part, or paste it as plain text, and save again.';
        if ($isFetch) admin_json_exit(['ok' => false, 'text' => $text]);
        return ['type' => 'error', 'text' => $text];
    }
    $action = $_POST['action'] ?? '';

    if ($action === 'logout') {
        return ['type' => 'logout'];
    }

    if ($action === 'changes_seen') { if (changes_tab_wanted()) changes_mark_seen(); admin_json_exit(['ok' => true]); }   // (the Changes tab was opened: what is in it counts as seen)
    if ($action === 'changes_trim') {   // Trim the log…: how many entries are older than that (apply off), or take them out (apply on)
        $days = (string) ($_POST['days'] ?? ''); $cutoff = $days === 'all' ? PHP_INT_MAX : time() - max(1, (int) $days) * 86400;
        admin_json_exit(['ok' => true, 'n' => changes_trim($cutoff, !empty($_POST['apply'])), 'cutoff' => $cutoff === PHP_INT_MAX ? 'all' : $cutoff, 'applied' => !empty($_POST['apply'])]);
    }
    if ($action === 'changes_forget') {   // Forget on a REMOVED line: what was typed for photos that went missing leaves their folder's settings now (see changes_kept_add)
        $rel = (string) ($_POST['folder'] ?? ''); $names = json_decode((string) ($_POST['names'] ?? ''), true);
        $real = moves_real($rel);
        if ($real === null || !is_array($names) || !$names) admin_json_exit(['ok' => false, 'text' => 'Nothing to forget.']);
        $names = array_values(array_unique(array_filter($names, function ($n) { return is_string($n) && $n !== '' && strpos($n, '/') === false && $n[0] !== '.'; })));
        $waiting = changes_kept_waiting($rel, $names, false);
        // a private one stays watched for (by its size) until its 14 days end: written first, so no look in between can drop its size
        $keptRows = changes_kept_rows([$rel])[$rel] ?? []; $pins = [];
        foreach ($names as $n) { $line = moves_state()['priv'][$rel][$n] ?? null; if (isset($waiting[$n]) && is_array($line)) $pins[$rel . "\0" . $n] = [(int) ($keptRows[$n][0]['t'] ?? time()), (int) $line[0], (int) $line[1]]; }
        if ($pins) moves_update(function (&$d) use ($pins) { foreach ($pins as $k => $t) $d['keep'][$k] = $t; });
        $gone = []; $priv = [];
        $fb = $GLOBALS['__data_write_failed'] ?? false; $GLOBALS['__data_write_failed'] = false;
        items_update($real, function (&$d) use ($names, $waiting, $real, &$gone, &$priv) {
            foreach ($names as $n) {
                if (!isset($waiting[$n]) || is_file($real . '/' . $n) || !is_array($d['items'][$n] ?? null)) continue;   // (only a photo that is still missing and still waiting)
                if (($d['items'][$n]['restriction'] ?? '') === 'private') $priv[] = $n;
                unset($d['items'][$n]); $gone[] = $n;
            }
        });
        $saved = empty($GLOBALS['__data_write_failed']); $GLOBALS['__data_write_failed'] = $fb;
        if (!$saved) admin_json_exit(['ok' => false, 'text' => 'The folder\'s settings could not be saved, so nothing was forgotten.']);
        foreach ($gone as $n) changes_kept_state($rel, $n, 'forgot');
        folder_restriction_cached(null, null, true);
        admin_json_exit(['ok' => true, 'n' => count($gone)]);
    }
    if ($action === 'visits_seen') { if (visitlog_usable() && lockout_unseen_count() > 0) lockout_mark_seen(); admin_json_exit(['ok' => true]); }   // (the Visitors tab was opened: the lockouts up to now are seen, and the sidebar number stops being red)
    if ($action === 'visits_trim') visits_trim_action();   // the Visitors tab's Trim the log (answers JSON and ends the request)
    if (strncmp($action, 'link_', 5) === 0) {   // the Shares tab (answers JSON and ends the request)
        links_admin_action($action, $dir, $files);
    }
    if (strncmp($action, 'collection_', 11) === 0 || $action === 'toggle_collection_flag' || ($action === 'save_folder_identity' && $adminFolderPath !== null && collection_at($dir, $adminFolderPath, $files) !== null)) collections_admin_action($action, $dir, $adminFolderPath, $files);   // (collections: a record in one file; answers JSON and ends the request)
    if (strncmp($action, 'update_', 7) === 0) update_admin_action($action);   // the Health check's new-version buttons (answers JSON and ends the request)
    if (strncmp($action, 'geo_', 4) === 0) geo_admin_action($action);
    if (strncmp($action, 'passkey', 7) === 0) passkey_admin_action($action);
    if ($action === 'tidy_check') {   // the admin's check of the tidy addresses, from the owner's browser: the gallery's links use them only while it last found them working
        $st = ['folders' => ($_POST['folders'] ?? '') === '1', 'photos' => ($_POST['photos'] ?? '') === '1', 'slash' => ($_POST['slash'] ?? '') === '1', 'base' => gallery_base_path()];
        $was = is_file(tidy_state_path()) ? json_file_read(tidy_state_path(), []) : [];
        if (!is_array($was) || $st != array_intersect_key($was, $st)) json_file_update(tidy_state_path(), [], function (&$d) use ($st) { $d = $st + ['at' => time()]; });   // (written only when it changed)
        admin_json_exit(['ok' => empty($GLOBALS['__data_write_failed'])]);
    }   // Settings > Signing in: passkeys and Sign in with passkeys only (answers JSON and ends the request)   // Settings > Signing in: the country file (answers JSON and ends the request)
    if ($action === 'browser_ack') {   // "Looks fine": that flag is cleared until something new raises it
        $bid = (string) ($_POST['id'] ?? ''); $bflag = (string) ($_POST['flag'] ?? '');
        if (!preg_match('/^[0-9a-f]{12}$/', $bid) || !in_array($bflag, ['device', 'family', 'country', 'networks'], true)) admin_json_exit(['ok' => false, 'text' => 'Unknown flag.']);
        $acked = browser_ack($bid, $bflag);
        if (!empty($GLOBALS['__data_write_failed'])) admin_json_exit(['ok' => false, 'text' => data_write_failure_text('the gallery\'s folder')]);
        admin_json_exit(['ok' => true, 'count' => $acked, 'text' => 'Cleared. It comes back if something new happens.']);
    }
    if ($action === 'browser_cancel' || $action === 'browser_cancel_others') {   // Settings > Signing in: end one signed-in browser, or every other one (answers JSON)
        $bid = (string) ($_POST['id'] ?? '');
        if ($action === 'browser_cancel' && !preg_match('/^[0-9a-f]{12}$/', $bid)) admin_json_exit(['ok' => false, 'text' => 'Unknown browser.']);
        $ended = browser_cancel($bid, $action === 'browser_cancel_others');
        if (!empty($GLOBALS['__data_write_failed'])) admin_json_exit(['ok' => false, 'text' => data_write_failure_text('the gallery\'s folder')]);
        admin_json_exit(['ok' => true, 'count' => $ended, 'text' => $ended === 0 ? 'Nothing to end: it had already ended.' : ($ended === 1 ? 'Signed out.' : $ended . ' browsers signed out.')]);
    }
    if (strncmp($action, 'files_', 6) === 0) {   // Settings > Files this gallery has made (answers JSON and ends the request)
        files_admin_action($action, $dir, $files);
    }

    if ($action === 'save_site_settings') {
        $result = site_settings_save($isFetch);
        if ($isFetch) {
            admin_json_exit(['ok' => ($result['type'] ?? '') === 'ok', 'text' => (string) ($result['text'] ?? ''), 'hash' => $result['hash'] ?? null, 'manual' => $result['manual'] ?? null, 'unchanged' => !empty($result['unchanged']), 'extra' => $result['extra'] ?? null]);
        }
        return $result;
    }

    // Prepare media: makes the tile pictures and records what the files say about themselves (when taken, where), a few seconds' worth
    // per request; the page asks again until it is done.
    if ($action === 'prepare_media') {
        if (!ENABLE_THUMBNAIL_CACHE) admin_json_exit(['ok' => false, 'text' => 'The thumbnail cache is switched off in Settings, so there is nowhere to keep anything it prepares.']);
        @set_time_limit(60);
        session_write_close();   // the page runs a few of these side by side: none may wait for another's hold on the session
        $again = !empty($_POST['again']);
        $r = media_prepare_batch($dir, $files, (int) ($_POST['from'] ?? 0), 1.0, min(8, max(1, (int) ($_POST['step'] ?? 1))), $again, $again && !empty($_POST['remake']));
        $r['ok'] = true; $r['text'] = '';
        admin_json_exit($r);
    }

    // The Prepare media panel itself, for the Settings page to put in place the moment the Thumbnails switch is turned on (no reload).
    if ($action === 'media_panel') {
        $GLOBALS['dir'] = $dir; $GLOBALS['__admin_files'] = $files;
        ob_start(); render_admin_thumbnails_panel(htmlspecialchars(admin_csrf_token(), ENT_QUOTES, 'UTF-8')); $html = ob_get_clean();
        admin_json_exit(['ok' => true, 'text' => '', 'cache' => ENABLE_THUMBNAIL_CACHE, 'html' => $html]);
    }

    // The Health check again, for Check again to put in place (no page reload): the same panel the page is drawn with.
    if ($action === 'health_panel') {
        $GLOBALS['dir'] = $dir; $GLOBALS['__admin_files'] = $files;
        $hid = admin_any_hidden($dir, $files, []) ? admin_hidden_data($dir, $files) : null;
        $GLOBALS['__lock_probe'] = ['anyPrivate' => !empty($hid['folders']) || !empty($hid['items']), 'anyHiddenFolder' => !empty($hid['folders'])];   // (as the page sets it: the lock row only worries once something is private)
        ob_start(); render_admin_health_panel(); $html = ob_get_clean();
        admin_json_exit(['ok' => true, 'text' => '', 'html' => $html]);
    }

    // What the photos and videos in the gallery take on their disks, for the Health check's disk card: counted here, on request, not while the admin page is drawn (it can be slow).
    if ($action === 'health_media_size') {
        session_write_close();   // (a long count must not hold up the admin's other requests)
        admin_json_exit(['ok' => true, 'text' => ''] + health_media_figures($dir, $files));
    }

    // What the gallery knows and doesn't know about each folder's files (Prepare media's list).
    if ($action === 'media_report') {
        session_write_close();
        $out = [];
        foreach (media_report($dir, $files) as $row) $out[] = $row;
        $att = media_attention($dir, $files);
        admin_json_exit(['ok' => true, 'text' => '', 'cache' => ENABLE_THUMBNAIL_CACHE, 'rows' => $out, 'attention' => $att['attention']]);
    }

    // Moved in from another gallery (Prepare media): the thumbnails another gallery left in these folders, and what to do about them.
    if ($action === 'media_moved') {
        session_write_close();
        $lo = moved_in_leftovers($dir, $files);
        admin_json_exit(['ok' => true, 'text' => '',
            'leftovers' => ['count' => $lo['count'], 'bytes' => $lo['bytes'], 'folders' => array_map(function ($f) { return ['folder' => $f['folder'], 'count' => $f['count'], 'bytes' => $f['bytes']]; }, array_slice($lo['folders'], 0, 60)), 'more' => max(0, count($lo['folders']) - 60)]]);
    }
    if ($action === 'media_moved_remove') {
        if (empty($_POST['others_gone'])) admin_json_exit(['ok' => false, 'text' => 'Tick the box that says no other gallery still shows these folders first.']);
        @set_time_limit(120);
        $r = moved_in_remove_leftovers($dir, $files);
        if (is_array(HEALTH_SET_ASIDE) && isset(HEALTH_SET_ASIDE['leftover-thumbs'])) { $kept = HEALTH_SET_ASIDE; unset($kept['leftover-thumbs']); gallery_config_merge(['HEALTH_SET_ASIDE' => $kept ?: null]); }   // (they are gone: what was set aside is too)
        admin_json_exit(['ok' => true, 'text' => '', 'count' => $r['count'], 'bytes' => $r['bytes']]);
    }
    // Set aside / Bring back a Health check row about something left behind. What is noted (how many, and a fingerprint of exactly those things) is worked out here, now, never taken from
    // the request: the row comes back by itself when anything about it changes.
    if ($action === 'health_set_aside') {
        $key = (string) ($_POST['key'] ?? '');
        $state = health_aside_state($key, $dir, $files);
        if ($state === null) admin_json_exit(['ok' => false, 'text' => 'That row can\'t be set aside.']);
        $now = is_array(HEALTH_SET_ASIDE) ? HEALTH_SET_ASIDE : [];
        if (!empty($_POST['back'])) unset($now[$key]); else $now[$key] = ['n' => $state[0], 'h' => $state[1]];
        $why = gallery_config_merge(['HEALTH_SET_ASIDE' => $now ?: null]);
        admin_json_exit($why === '' ? ['ok' => true, 'text' => !empty($_POST['back']) ? 'Brought back.' : 'Set aside.'] : ['ok' => false, 'text' => $why]);
    }
    if ($action === 'stats_afresh') { [$ok, $text] = stats_start_afresh((string) ($_POST['rel'] ?? ''), $dir, $files); admin_json_exit(['ok' => $ok, 'text' => $text]); }
    if (in_array($action, ['backup_run', 'backup_accept', 'backup_restore_log', 'backup_new_log', 'backup_download_prepare'], true)) backup_admin_action($action, $dir, $files);

    if ($action === 'save_item') {
        $bare = basename((string) ($_POST['file'] ?? ''));
        $fullPath = $adminFolderPath === null ? $bare : $adminFolderPath . '/' . $bare;
        if (!in_array($fullPath, $files, true)) {
            return ['type' => 'error', 'text' => 'Unknown file.'];
        }
        $caption = trim(text_strip_controls((string) ($_POST['caption'] ?? '')));
        $web = trim(text_strip_controls((string) ($_POST['web'] ?? ''), ''));
        $lat = trim((string) ($_POST['lat'] ?? ''));
        $lng = trim((string) ($_POST['lng'] ?? ''));
        $locLabel = trim(text_strip_controls((string) ($_POST['loc_label'] ?? '')));
        $was = items_read($adminFolderReal)['items'][$bare] ?? [];
        $tooLong = text_limit_refusal([['caption', $caption, $was['caption'] ?? '', 'caption'], ['web link', $web, $was['web'] ?? '', 'web'], ['place name', $locLabel, $was['location']['label'] ?? '', 'place']]);
        if ($tooLong !== '') {
            if ($isFetch) admin_json_exit(['ok' => false, 'text' => $tooLong]);
            return ['type' => 'error', 'text' => $tooLong];
        }
        // (The privacy and location-visibility switches save themselves: set_item_flag. This save leaves them as they are.)
        if ($web !== '' && !preg_match('#^https?://#i', $web)) {
            return ['type' => 'error', 'text' => 'The web link needs to start with http:// or https://.'];
        }
        if (($lat !== '' || $lng !== '') && !is_valid_coordinate($lat === '' ? 0 : $lat, $lng === '' ? 0 : $lng)) {
            return ['type' => 'error', 'text' => 'That latitude/longitude isn\'t a valid coordinate.'];
        }
        $loadedHash = isset($_POST['loaded_hash']) ? (string) $_POST['loaded_hash'] : null;
        // The editor in the viewer saves caption and link as they are typed: with keep_loc it leaves the place alone (a place
        // read from the photo's GPS stays "not saved yet" until the owner chooses to keep it).
        $keepLoc = ($_POST['keep_loc'] ?? '') === '1';
        if (!$keepLoc && ($lat === '') !== ($lng === '')) {   // (only one of the two typed: the place used to be deleted, with its label, and the answer was "Saved")
            $msg = 'A place needs both a latitude and a longitude: fill in the ' . ($lat === '' ? 'latitude' : 'longitude') . ' too, or clear both to remove the place. Nothing was changed.';
            if ($isFetch) admin_json_exit(['ok' => false, 'text' => $msg]);
            return ['type' => 'error', 'text' => $msg];
        }
        $stale = false; $newHash = null;
        items_update($adminFolderReal, function (&$data) use ($bare, $caption, $web, $lat, $lng, $locLabel, $loadedHash, $keepLoc, &$stale, &$newHash) {
            $entry = $data['items'][$bare] ?? [];
            if ($loadedHash !== null && !hash_equals(admin_item_record_hash($entry), $loadedHash)) {
                $stale = true;
                return;
            }
            if ($caption !== '') { $entry['caption'] = $caption; } else { unset($entry['caption']); }
            if ($web !== '') { $entry['web'] = $web; } else { unset($entry['web']); }
            if (!$keepLoc) {
                if ($lat !== '' && $lng !== '') {
                    $entry['location'] = ['lat' => (float) $lat, 'lng' => (float) $lng, 'label' => $locLabel];
                    unset($entry['locationCleared']);
                } else {
                    // Cleared by the owner: what the file says is not shown in its place.
                    unset($entry['location']);
                    $entry['locationCleared'] = true;
                }
            }
            $data['items'][$bare] = $entry;
            $newHash = admin_item_record_hash($entry);
        });
        if ($stale) {
            if ($isFetch) admin_json_exit(['ok' => false, 'stale' => true, 'text' => '"' . $bare . '"' . admin_stale_message()]);
            return ['type' => 'error', 'text' => '"' . $bare . '"' . admin_stale_message()];
        }
        if ($isFetch) {
            if (!empty($GLOBALS['__data_write_failed'])) admin_json_exit(['ok' => false, 'text' => data_write_failure_text(data_write_failure_place($dir, $adminFolderReal))]);
            $saved = items_read($adminFolderReal)['items'][$bare] ?? [];
            admin_json_exit(['ok' => true, 'text' => 'Saved "' . $bare . '".', 'hash' => $newHash, 'caption' => (string) ($saved['caption'] ?? ''), 'web' => (string) ($saved['web'] ?? ''),
                'lat' => isset($saved['location']) ? (string) $saved['location']['lat'] : '', 'lng' => isset($saved['location']) ? (string) $saved['location']['lng'] : '', 'label' => isset($saved['location']) ? (string) ($saved['location']['label'] ?? '') : '']);
        }
        return ['type' => 'ok', 'text' => 'Saved "' . $bare . '".'];
    }

    // Making photos private (or public again), and showing or not showing their location, one switch or many at a time.
    // What is posted is the state wanted ("on"). Switching privacy ON, or a location OFF, is always stored on the photo itself,
    // so the protection survives the folder's own setting changing later; switching the other way is stored only when the
    // photo has to differ from what its folder gives it (otherwise it simply follows the folder again).
    if ($action === 'set_item_flag' || $action === 'bulk_item_flag') {
        $flag = (string) ($_POST['flag'] ?? '');
        if (!in_array($flag, ['private', 'location'], true)) return ['type' => 'error', 'text' => 'Unknown setting.'];
        $on = ($_POST['on'] ?? '') === '1';
        // Privacy can also be asked for as a state: "private" (kept private on the photo itself), "public" (public even inside a private
        // folder) or "inherit" (no setting of its own: it follows its folder). Without it, "on" means private / back to public as before.
        $state = null;
        if ($flag === 'private' && isset($_POST['state'])) {
            $state = (string) $_POST['state'];
            if (!in_array($state, ['private', 'public', 'inherit'], true)) return ['type' => 'error', 'text' => 'Unknown setting.'];
            $on = $state === 'private';
        }
        if ($action === 'set_item_flag') {
            $names = [basename((string) ($_POST['file'] ?? ''))];
        } else {
            $decoded = json_decode((string) ($_POST['files'] ?? ''), true);
            if (!is_array($decoded) || !array_is_list($decoded) || !$decoded) return ['type' => 'error', 'text' => 'Choose at least one photo first.'];
            if (count($decoded) > 2000) return ['type' => 'error', 'text' => 'That is more photos at once than the gallery allows (2000).'];
            $names = array_values(array_unique(array_map(function ($f) { return basename((string) $f); }, $decoded)));
        }
        foreach ($names as $bare) {
            $fullPath = $adminFolderPath === null ? $bare : $adminFolderPath . '/' . $bare;
            if ($bare === '' || !in_array($fullPath, $files, true)) return ['type' => 'error', 'text' => 'Unknown file: nothing was changed.'];
            if ($flag === 'private' && !empty(items_read($adminFolderReal)['items'][$bare]['held'])) return ['type' => 'error', 'text' => '"' . $bare . '" is held back: it may be a private photo moved, copied or renamed. Decide in its dialog (Same photo, or A new photo) first: nothing was changed.'];
        }
        $changed = 0;
        $folderLocationOnNow = folder_location_on($dir, $adminFolderPath ?? '');   // (this folder's own choice, or the one it takes from the folder above)
        items_update($adminFolderReal, function (&$data) use ($names, $flag, $on, $state, $dir, $adminFolderPath, &$changed, $folderLocationOnNow) {
            $folderLocationOn = $folderLocationOnNow;
            foreach ($names as $bare) {
                $fullPath = $adminFolderPath === null ? $bare : $adminFolderPath . '/' . $bare;
                $entry = $data['items'][$bare] ?? [];
                $before = $entry;
                if ($flag === 'private' && $state !== null) {
                    if ($state === 'inherit') { unset($entry['restriction']); } else { $entry['restriction'] = $state; }
                } elseif ($flag === 'private') {
                    if ($on) { $entry['restriction'] = 'private'; }
                    elseif (folder_above_is_private($dir, $fullPath)) { $entry['restriction'] = 'public'; }
                    else { unset($entry['restriction']); }
                } else {
                    // (stored only where it differs from what the folder gives: a photo that is set to what its folder does follows it again)
                    // (hiding is the narrower choice and is always kept, so a photo switched off stays off if its folder starts showing locations; showing it where the folder already shows is the same as following)
                    if (!$on) { $entry['locationVisibility'] = 'hide'; }
                    elseif ($folderLocationOn) { unset($entry['locationVisibility']); }
                    else { $entry['locationVisibility'] = 'show'; }
                }
                if ($entry !== $before) { $data['items'][$bare] = $entry; $changed++; }
            }
        });
        $n = count($names);
        $what = $flag === 'private' ? ($state === 'inherit' ? (count($names) === 1 ? 'following its folder' : 'following their folder') : ($on ? 'private' : 'public')) : ($on ? 'showing its location' : 'not showing its location');
        $text = $n === 1
            ? ($flag === 'private' ? '"' . $names[0] . '" is now ' . $what . '.' : '"' . $names[0] . '" is now ' . $what . '.')
            : $n . ' photos are now ' . $what . '.';
        if ($flag === 'private' && $names && file_is_unlisted($dir, $adminFolderPath === null ? $names[0] : $adminFolderPath . '/' . $names[0])) {   // (an Only me folder: there is no public or private there, only whether a photo's address works)
            $addrOff = $state === 'private' || ($state === null && $on);
            $text = $n === 1 ? 'The link of "' . $names[0] . '" is now ' . ($addrOff ? 'off' : 'on') . '.' : 'The links of ' . $n . ' photos are now ' . ($addrOff ? 'off' : 'on') . '.';
        } elseif ($flag === 'private' && $on) $text .= ' Visitors can\'t see ' . ($n === 1 ? 'it' : 'them') . ' (a share link can still show ' . ($n === 1 ? 'it' : 'them') . ').';
        $locOut = [];
        if ($flag === 'location' && count($names) === 1) { $visNow = (string) ((items_read($adminFolderReal)['items'][$names[0]]['locationVisibility'] ?? 'inherit')); $locOut = ['locationOwn' => $visNow === 'show' || $visNow === 'hide' ? $visNow : '']; }   // (the photo's own choice after this press: "" when it follows its folder)
        return ['type' => 'ok', 'text' => $text] + $locOut;
    }

    if ($action === 'save_group_label') {
        $groupKey = (string) ($_POST['group_key'] ?? '');
        if (!isset($groups[$groupKey])) {
            return ['type' => 'error', 'text' => 'Unknown group.'];
        }
        if (isset($explicitGroups[$groupKey])) {
            return ['type' => 'error', 'text' => 'That name is controlled by a {group:} directive and can\'t be changed here.'];
        }
        $displayName = trim(text_strip_controls((string) ($_POST['display_name'] ?? ''), ''));
        $tooLong = text_limit_refusal([['group name', $displayName, items_read($dir)['groups'][$groupKey]['displayName'] ?? '', 'name']]);
        if ($tooLong !== '') return ['type' => 'error', 'text' => $tooLong];
        items_update($dir, function (&$data) use ($groupKey, $displayName) {
            if ($displayName === '') {
                unset($data['groups'][$groupKey]);
            } else {
                $data['groups'][$groupKey] = ['displayName' => $displayName];
            }
        });
        return ['type' => 'ok', 'text' => 'Display name saved.'];
    }

    if ($action === 'save_folder_identity') {
        // Only fields actually present in the POST are touched, so a form
        // (or an older client) that only sends one field never wipes the others
        // (the page saves each field as it is changed).
        $updates = [];
        if (array_key_exists('display_name', $_POST)) {
            $displayName = trim(text_strip_controls((string) $_POST['display_name'], ''));
            $tooLong = text_limit_refusal([['name', $displayName, items_read($adminFolderReal)['displayName'] ?? '', 'name']]);
            if ($tooLong !== '') { if ($isFetch) admin_json_exit(['ok' => false, 'text' => $tooLong]); return ['type' => 'error', 'text' => $tooLong]; }
            $updates['displayName'] = $displayName !== '' ? $displayName : null;
        }
        if (array_key_exists('description', $_POST)) {
            $text = admin_clean_description($_POST['description'], 1000000);   // (not cut here: a text past its limit is refused below, never saved cut short while saying "saved")
            $tooLong = text_limit_refusal([['description', $text, items_read($adminFolderReal)['description'] ?? '', 'description']]);
            if ($tooLong !== '') { if ($isFetch) admin_json_exit(['ok' => false, 'text' => $tooLong]); return ['type' => 'error', 'text' => $tooLong]; }
            $updates['description'] = $text !== '' ? $text : null;
        }
        if (array_key_exists('dates', $_POST)) {
            $text = admin_clean_text($_POST['dates'], 1000000);   // (not cut here: refused below when past its limit)
            $tooLong = text_limit_refusal([['dates', $text, items_read($adminFolderReal)['dates'] ?? '', 'dates']]);
            if ($tooLong !== '') { if ($isFetch) admin_json_exit(['ok' => false, 'text' => $tooLong]); return ['type' => 'error', 'text' => $tooLong]; }
            $updates['dates'] = $text !== '' ? $text : null;
        }
        if ($adminFolderPath !== null && array_key_exists('sort_order', $_POST)) {   // no position at the root
            $raw = trim((string) $_POST['sort_order']);
            if ($raw === '') {
                $updates['sortOrder'] = null;
            } elseif (preg_match('/^-?\d{1,5}$/', $raw)) {
                $updates['sortOrder'] = (int) $raw;
            } else {
                return ['type' => 'error', 'text' => 'Position must be a whole number (or blank for natural order).'];
            }
        }
        foreach (['flat_names' => 'flatNames', 'flat_notes' => 'flatNotes'] as $postKey => $itemKey) {   // this folder's own choice for Flat: "" = what Settings says
            if ($adminFolderPath !== null && array_key_exists($postKey, $_POST)) {
                $v = (string) $_POST[$postKey];
                $updates[$itemKey] = $v === '1' ? true : ($v === '0' ? false : null);
            }
        }
        if ($adminFolderPath !== null && array_key_exists('subfolder_style', $_POST)) {   // how this folder's own page shows the folders under it: "" = the site's
            $style = (string) $_POST['subfolder_style'];
            $updates['subfolderStyle'] = in_array($style, ['overview', 'flat'], true) ? $style : null;
        }
        if (array_key_exists('photo_sort_order', $_POST)) {   // this folder's own order of photos: "" = the site's
            $own = admin_photo_sort_from_post();
            $updates['photoSort'] = $own !== [] ? $own : null;
        }
        $loadedHash = isset($_POST['loaded_hash']) ? (string) $_POST['loaded_hash'] : null;
        $stale = false; $newHash = null;
        items_update($adminFolderReal, function (&$data) use ($updates, $loadedHash, &$stale, &$newHash) {
            if ($loadedHash !== null && !hash_equals(admin_record_hash(folder_identity_record($data)), $loadedHash)) {
                $stale = true;
                return;
            }
            foreach ($updates as $k => $v) {
                $data[$k] = $v;
            }
            $newHash = admin_record_hash(folder_identity_record($data));
        });
        if ($stale) {
            return ['type' => 'error', 'text' => ($adminFolderPath === null ? 'The gallery\'s settings' : 'This folder\'s settings') . admin_stale_message(), 'stale' => true];
        }
        return ['type' => 'ok', 'text' => $adminFolderPath === null ? 'Gallery settings saved.' : 'Folder settings saved.', 'hash' => $newHash];
    }

    if ($action === 'toggle_folder_restriction') {
        if ($adminFolderPath === null) {
            return ['type' => 'error', 'text' => 'Not applicable at the root — make individual items private instead.'];
        }
        $hidden = !empty($_POST['hidden']);
        items_update($adminFolderReal, function (&$data) use ($hidden) {
            if ($hidden) { $data['restriction'] = 'private'; unset($data['quiet']); } else { unset($data['restriction'], $data['unlisted']); }   // (public again is not "Only me" either; a private folder is not Unlisted: the stricter one stands)
        });
        return ['type' => 'ok', 'text' => 'This entire folder is now ' . ($hidden ? 'private: only you, and share links that include it, can see it.' : 'public again.'),
                'counts' => folder_privacy_counts($dir, $files, $adminFolderPath)];
    }

    // Who can see this folder: one of four levels, from open to closed. Public; Unlisted (public, but left out of every list: `quiet`); Private (people with
    // share links that include it); Only me (private plus the `unlisted` flag: the owner's alone, shared one photo at a time).
    // Each level is the whole of what is stored for it, so moving between them never leaves a flag of another behind.
    if ($action === 'set_folder_visibility') {
        if ($adminFolderPath === null) return ['type' => 'error', 'text' => 'Not applicable at the root.'];
        $level = (string) ($_POST['level'] ?? '');
        if (!in_array($level, ['public', 'unlisted', 'private', 'me'], true)) return ['type' => 'error', 'text' => 'Unknown choice: nothing was changed.'];
        // The page says which level it showed when the choice was made: if the folder has been changed since (another tab, the lock beside it, a phone), nothing is changed
        // here and the page is told where the folder stands, so that opening a private folder is never done without the question that goes with it.
        $was = $_POST['was'] ?? null;
        $nowLevel = folder_visibility_level(items_read($adminFolderReal));
        if (is_string($was) && in_array($was, ['public', 'unlisted', 'private', 'me'], true) && $was !== $nowLevel) {
            $labels = ['public' => 'Public', 'unlisted' => 'Unlisted', 'private' => 'Private', 'me' => 'Only me'];
            return ['type' => 'error', 'stale' => true, 'level' => $nowLevel, 'text' => 'This folder was changed since the page was opened: it is ' . $labels[$nowLevel] . ' now. Nothing was changed; choose again.'];
        }
        // The question the page asked (or did not ask) was worked out from the folders above this one as they were when the page was drawn: if the strictest of them is
        // not what the page believed, the folder's own level can be right and the answer still wrong (a stale tab could open a folder with no question), so nothing is changed.
        $aboveClaimed = $_POST['above'] ?? null;
        if (is_string($aboveClaimed) && in_array($aboveClaimed, ['', 'public', 'unlisted', 'private', 'me'], true)) {
            $aboveNow = folder_above_info($dir, $adminFolderPath)['level'] ?? '';
            if ($aboveClaimed !== $aboveNow) return ['type' => 'error', 'stale' => true, 'level' => $nowLevel, 'text' => 'The folders above this one were changed since the page was opened. Nothing was changed: reload the page.'];
        }
        items_update($adminFolderReal, function (&$data) use ($level) {
            unset($data['restriction'], $data['unlisted'], $data['quiet']);
            if ($level === 'unlisted') { $data['quiet'] = true; }
            elseif ($level === 'private') { $data['restriction'] = 'private'; }
            elseif ($level === 'me') { $data['restriction'] = 'private'; $data['unlisted'] = true; }
        });
        if ($level === 'me') { install_secret(true); folder_id_stamp($adminFolderReal); }   // (what a photo's address is worked out from: every photo in it has one from now on)
        $texts = ['public' => 'This folder is public: it shows on the gallery\'s page like any other.',
                  'unlisted' => 'Unlisted: anyone with the folder\'s address can open it, but it is left out of every list (the gallery\'s page, the folders beside it, the map, counts, notes and ZIPs), and search engines are asked to skip it.',
                  'private' => 'This entire folder is now private: only you, and share links that include it, can see it.',
                  'me' => 'Only me: only you can open this folder. Visitors, and an "Everything" share link, see nothing of it.'];
        $ownNow = items_read($adminFolderReal)['ownGallery'] ?? null;
        return ['type' => 'ok', 'level' => $level, 'private' => $level === 'private' || $level === 'me', 'unlisted' => $level === 'me', 'quiet' => $level === 'unlisted',
                'own' => ['on' => is_bool($ownNow) ? $ownNow : $level === 'unlisted', 'explicit' => is_bool($ownNow) ? ($ownNow ? 1 : 0) : -1, 'note' => own_gallery_note($level, is_bool($ownNow) ? $ownNow : null)],
                'counts' => folder_privacy_counts($dir, $files, $adminFolderPath), 'text' => $texts[$level]];
    }


    // An Only me folder's photo has an address (eight letters and digits) that opens that one photo for anyone who has it. This gives the
    // owner the address (the page already carries it, so this is for a folder that has no id yet and for "fresh"), and with "fresh" a new one:
    // the old stops working at once (a random string kept on the photo changes the code).
    if ($action === 'photo_address') {
        if ($adminFolderPath === null || !folder_is_unlisted($dir, $adminFolderPath)) return ['type' => 'error', 'text' => 'Only a photo in an Only me folder has an address like this.'];
        $name = basename((string) ($_POST['file'] ?? ''));
        $rel = $adminFolderPath . '/' . $name;
        if ($name === '' || !in_array($rel, $files, true)) return ['type' => 'error', 'text' => 'Unknown file: nothing was changed.'];
        if (item_restriction(items_read($adminFolderReal)['items'][$name] ?? null) === 'private') return ['type' => 'error', 'text' => 'This photo\'s link is switched off, so it has none. Switch it on first (its lock).'];
        if (install_secret(true) === '') return ['type' => 'error', 'text' => install_secret_damaged()
            ? 'The gallery\'s secret key file (.gallery-secret.php) is there but holds no key (it may have been cut short or changed in an editor), so it cannot make an address. Put the file back from the backup, or delete it so a new key is made (a new key changes every Only me photo\'s address), then try again. Nothing was changed.'
            : 'The gallery could not make its secret key, so it cannot make an address (is the folder writable?).'];
        $fid = folder_id_stamp($adminFolderReal);
        if ($fid === '') return ['type' => 'error', 'text' => 'This folder is not writable, so it cannot be given the id its photos\' addresses need.'];
        $fresh = !empty($_POST['fresh']);
        if ($fresh) items_update($adminFolderReal, function (&$data) use ($name) { $data['items'][$name]['addr'] = bin2hex(random_bytes(6)); });
        $code = photo_address_code($dir, $rel, items_get_all_for_files($dir, [$rel]), $fid);
        if ($code === '') return ['type' => 'error', 'text' => 'Could not make the address.'];
        return ['type' => 'ok', 'code' => $code, 'fresh' => $fresh,
                'text' => $fresh ? 'New link copied. The old one no longer opens this photo.' : 'Link copied.'];
    }

    // "Gallery of its own": visitors who arrive inside this folder are offered nothing above it (see nav_top). The gallery's own settings file
    // keeps whether any folder is marked, so a gallery that uses none reads nothing more and sets no cookie.
    if ($action === 'toggle_folder_own_gallery') {
        if ($adminFolderPath === null) return ['type' => 'error', 'text' => 'Not applicable at the root.'];
        $on = !empty($_POST['owngallery']);
        items_update($adminFolderReal, function (&$data) use ($on) {
            if ($on) $data['ownGallery'] = true;   // (limiting the way up is the narrower choice: always kept)
            elseif (quiet_flag_of($data)) $data['ownGallery'] = false;   // (an Unlisted folder is one by default: switching it off is a choice to keep)
            else unset($data['ownGallery']);
        });
        $ownData = items_read($adminFolderReal); $ownLevel = folder_visibility_level($ownData); $ownExplicit = is_bool($ownData['ownGallery'] ?? null) ? $ownData['ownGallery'] : null;
        return ['type' => 'ok', 'text' => $on ? 'Visitors who arrive inside this folder are offered nothing above it.' : 'Back to ordinary: visitors who arrive inside this folder can go up as usual.',
            'own' => ['on' => $ownExplicit !== null ? $ownExplicit : $ownLevel === 'unlisted', 'explicit' => $ownExplicit === null ? -1 : ($ownExplicit ? 1 : 0), 'note' => own_gallery_note($ownLevel, $ownExplicit)]];   // (the line under the switch follows it: an Unlisted folder's "on because it is Unlisted" goes when its owner switches it off)
    }

    // Whether visitors without a link may download the originals of the photos directly in this folder (or, with no folder, on the main page).
    // Each folder stands on its own. The choice is kept in the gallery's own settings file, not in the folder.
    if ($action === 'toggle_folder_downloads') {
        $on = !empty($_POST['dl']);
        [$cf, $cr] = public_download_current();
        if ($adminFolderPath === null) {
            $cr = $on;
        } else {
            if (!in_array($adminFolderPath, all_folder_paths($files), true)) return ['type' => 'error', 'text' => 'Unknown folder: nothing was changed.'];
            if ($on && folder_is_private($dir, $adminFolderPath)) return ['type' => 'error', 'text' => 'A private folder offers nothing to visitors, so there is nothing to switch on.'];
            $cf = array_values(array_diff($cf, [$adminFolderPath])); if ($on) $cf[] = $adminFolderPath;
        }
        $why = public_download_write($cf, $cr);
        if ($why !== '') return ['type' => 'error', 'text' => $why];
        return ['type' => 'ok', 'text' => $on ? 'Visitors can now download the originals of ' . ($adminFolderPath === null ? 'the photos on the main page' : 'the photos in this folder') . '.' : 'Visitors can no longer download them.'];
    }
    // The same for every folder inside this one, once (nothing links them afterwards). Asked first (no "apply"): what would change, for the
    // confirmation; the list is always worked out here from the gallery's own files.
    if ($action === 'downloads_inside') {
        if ($adminFolderPath === null) return ['type' => 'error', 'text' => 'Not applicable at the main page.'];
        $mode = (string) ($_POST['mode'] ?? '');
        if (!in_array($mode, ['on', 'off'], true)) return ['type' => 'error', 'text' => 'Unknown choice.'];
        [$cf, $cr] = public_download_current();
        [$inPub, $inPriv] = admin_download_folders_inside($dir, $files, $adminFolderPath);
        $targets = $mode === 'on' ? $inPub : array_values(array_intersect(array_merge($inPub, $inPriv), $cf));
        $short = function ($p) use ($adminFolderPath) { return substr($p, strlen($adminFolderPath) + 1); };
        $names = implode(', ', array_map($short, array_slice($targets, 0, 3))) . (count($targets) > 3 ? ' and ' . (count($targets) - 3) . ' more' : '');
        if (empty($_POST['apply'])) {
            if (!$targets) return ['type' => 'ok', 'n' => 0, 'text' => $mode === 'on' ? 'There is no public folder inside this one to switch on.' : 'None of the folders inside this one has it switched on.'];
            $text = $mode === 'on'
                ? 'Switch on downloads in ' . count($targets) . ' folder' . (count($targets) === 1 ? '' : 's') . ' inside this one: ' . $names . '.' . ($inPriv ? ' ' . count($inPriv) . ' private folder' . (count($inPriv) === 1 ? ' is' : 's are') . ' skipped.' : '') . ' The original files of ' . (count($targets) === 1 ? 'that folder become' : 'these folders become') . ' downloadable by anyone who opens ' . (count($targets) === 1 ? 'it' : 'them') . '.'
                : 'Switch off downloads in ' . count($targets) . ' folder' . (count($targets) === 1 ? '' : 's') . ' inside this one: ' . $names . '.';
            return ['type' => 'ok', 'n' => count($targets), 'text' => $text];
        }
        $cf = $mode === 'on' ? array_merge($cf, $targets) : array_values(array_diff($cf, $targets));
        $why = public_download_write($cf, $cr);
        if ($why !== '') return ['type' => 'error', 'text' => $why];
        $row = admin_downloads_inside_html($dir, $files, $adminFolderPath, array_values(array_unique($cf)));
        if (!$targets) return ['type' => 'ok', 'n' => 0, 'html' => $row, 'short' => 'Nothing to change.', 'text' => $mode === 'on' ? 'There is no public folder inside this one to switch on.' : 'None of the folders inside this one had it switched on.'];
        return ['type' => 'ok', 'n' => count($targets), 'html' => $row, 'short' => ($mode === 'on' ? 'Switched on in ' : 'Switched off in ') . count($targets) . ' folder' . (count($targets) === 1 ? '' : 's') . '.', 'text' => ($mode === 'on' ? 'Switched on in ' : 'Switched off in ') . count($targets) . ' folder' . (count($targets) === 1 ? '' : 's') . ': ' . $names . '.' . ($mode === 'on' && $inPriv ? ' ' . count($inPriv) . ' private folder' . (count($inPriv) === 1 ? '' : 's') . ' skipped.' : '')];
    }

    // What an Only me folder's photo addresses open: off, the photo in the gallery's viewer; on, the bare picture or video.
    if ($action === 'toggle_folder_address_file') {
        if ($adminFolderPath === null) return ['type' => 'error', 'text' => 'Not applicable at the root.'];
        $on = !empty($_POST['addrfile']);
        items_update($adminFolderReal, function (&$data) use ($on) { if ($on) $data['addressFile'] = true; else unset($data['addressFile']); });
        return ['type' => 'ok', 'label' => $on ? 'Links send the bare file' : 'Links open in the gallery', 'text' => $on ? 'A photo\'s link now sends the bare picture (or video), with no page around it.' : 'A photo\'s link opens the photo in the gallery.'];
    }

    if ($action === 'toggle_folder_originals') {
        if ($adminFolderPath === null) return ['type' => 'error', 'text' => 'Not applicable at the root.'];
        $on = !empty($_POST['originals']);
        items_update($adminFolderReal, function (&$data) use ($on) { if ($on) $data['allowOriginals'] = true; else unset($data['allowOriginals']); });
        return ['type' => 'ok', 'text' => $on ? 'Someone opening a photo by its link can download the original.' : 'Photos opened by their link can\'t be downloaded.'];
    }

    if ($action === 'arrange_items') {
        // Placing photos by hand: they go next to another photo of the folder and stay with it whatever the sort (see media_stacks_change).
        $mode = (string) ($_POST['mode'] ?? '');
        if (!in_array($mode, ['place', 'release', 'reset'], true)) return ['type' => 'error', 'text' => 'Unknown request.'];
        $names = []; $target = ''; $side = 'after';
        if ($mode !== 'reset') {
            $decoded = json_decode((string) ($_POST['files'] ?? ''), true);
            if (!is_array($decoded) || !array_is_list($decoded) || !$decoded) return ['type' => 'error', 'text' => 'Choose at least one photo first.'];
            if (count($decoded) > 2000) return ['type' => 'error', 'text' => 'That is more photos at once than the gallery allows (2000).'];
            $names = array_values(array_unique(array_map(function ($f) { return basename((string) $f); }, $decoded)));
            foreach ($names as $bare) {
                if ($bare === '' || !in_array($adminFolderPath === null ? $bare : $adminFolderPath . '/' . $bare, $files, true)) return ['type' => 'error', 'text' => 'Unknown file: nothing was changed.'];
            }
        }
        if ($mode === 'place') {
            $target = basename((string) ($_POST['target'] ?? ''));
            $side = (string) ($_POST['side'] ?? '') === 'before' ? 'before' : 'after';
            if ($target === '' || !in_array($adminFolderPath === null ? $target : $adminFolderPath . '/' . $target, $files, true)) return ['type' => 'error', 'text' => 'Unknown file: nothing was changed.'];
            if (in_array($target, $names, true)) return ['type' => 'error', 'text' => 'A photo can\'t be placed next to itself.'];
        }
        items_update($adminFolderReal, function (&$data) use ($mode, $names, $target, $side) { media_stacks_change($data, $mode, $names, $target, $side); });
        $n = count($names);
        if ($mode === 'reset') return ['type' => 'ok', 'text' => 'Every photo in this folder is back in its sorted place.'];
        if ($mode === 'release') return ['type' => 'ok', 'text' => ($n === 1 ? '"' . $names[0] . '" is' : $n . ' photos are') . ' back in the sorted place.'];
        return ['type' => 'ok', 'text' => ($n === 1 ? '"' . $names[0] . '" now sits' : $n . ' photos now sit') . ' ' . $side . ' "' . $target . '".'];
    }

    if ($action === 'set_cover') {
        $bare = basename((string) ($_POST['file'] ?? ''));
        if (!in_array($adminFolderPath === null ? $bare : $adminFolderPath . '/' . $bare, $files, true)) {
            return ['type' => 'error', 'text' => 'Unknown file.'];
        }
        if (strncmp($bare, 'follow:', 7) === 0) return ['type' => 'error', 'text' => 'A file whose name starts with "follow:" can\'t be a cover (the gallery would read it as "follow a folder"). Rename the file first.'];
        if ($adminFolderPath === null && !root_cover_allows($dir, $bare)) {   // (the front page is what everyone sees: nothing narrower than Public, no video)
            return ['type' => 'error', 'text' => 'Only a public photo can be the front page\'s cover.'];
        }
        items_update($adminFolderReal, function (&$data) use ($bare) {
            $data['cover'] = $bare;
            unset($data['coverFollowId']);   // (the latest choice is the one that counts)
        });
        return ['type' => 'ok', 'text' => '"' . $bare . '" set as ' . ($adminFolderPath === null ? 'the front page\'s cover photo (a shared link\'s preview may use it).' : 'this folder\'s cover photo.')];
    }

    // A file held back because it may be a private photo that was renamed (see items_rename_compute): "same" gives it the old photo's settings (so it stays private, caption and all), "new" makes it
    // an ordinary photo of the folder (public unless the folder is private) and writes the old settings in the Changes tab before dropping them. Nothing else in the folder is touched.
    if ($action === 'held_resolve') {
        $bare = basename((string) ($_POST['file'] ?? '')); $choice = (string) ($_POST['choice'] ?? ''); $pick = (string) ($_POST['from'] ?? '');
        if (!in_array($choice, ['same', 'new'], true)) return ['type' => 'error', 'text' => 'Unknown choice.'];
        $folderRel = $adminFolderPath === null ? '' : $adminFolderPath;
        if (!is_file($adminFolderReal . '/' . $bare)) return ['type' => 'error', 'text' => 'That file is not there.'];
        $heldNow = items_read($adminFolderReal)['items'][$bare]['held']['from'] ?? null;
        if (is_array($heldNow) && $heldNow) { $old0 = in_array($pick, $heldNow, true) ? $pick : $heldNow[0]; if (moves_held_parts($old0) !== null) return moves_held_resolve($adminFolderReal, $folderRel, $bare, $choice, $old0); }   // (it may be a photo of another folder: see 027b)
        $result = null; $pickedOld = null; $oldBack = false;
        items_update($adminFolderReal, function (&$data) use ($bare, $choice, $pick, $adminFolderReal, $folderRel, &$result, &$pickedOld, &$oldBack) {
            $held = $data['items'][$bare]['held']['from'] ?? null;
            if (!is_array($held) || !$held) { $result = 'not held'; return; }
            $old = in_array($pick, $held, true) ? $pick : $held[0]; $pickedOld = $old;
            $oldEntry = is_array($data['items'][$old] ?? null) ? $data['items'][$old] : null;
            $oldBack = is_file($adminFolderReal . '/' . $old);   // (the old photo came back: it keeps its own entry, whatever is said about the new file)
            $fp = file_fingerprint($adminFolderReal . '/' . $bare);
            if ($choice === 'same') {
                $entry = $oldEntry ?? ['restriction' => 'private'];
                unset($entry['waiting'], $entry['held']);
                $data['items'][$bare] = $entry;
                if (!$oldBack) {
                    if ($oldEntry !== null) unset($data['items'][$old]);
                    $data = photo_refs_rewrite_in_data($data, [$old => $bare]);
                }
            } else {
                if (!$oldBack && $oldEntry !== null && changes_record_removed_data($folderRel, [$old => $oldEntry]) === false) { $result = 'nolog'; return; }   // (what was typed for the old photo is written in the Changes tab first; where that can't be done the data stays)
                $entry = $data['items'][$bare]; unset($entry['held'], $entry['restriction']);
                if ($fp !== '') $entry['notCopy'] = array_values(array_unique(array_merge((array) ($entry['notCopy'] ?? []), [$fp])));   // (the owner said: a new photo. The size check leaves this very file alone from now on, see 027b)
                $data['items'][$bare] = $entry;
                if (!$oldBack && $oldEntry !== null) { unset($data['items'][$old]); changes_kept_state($folderRel, $old, 'done'); }
            }
            // the old photo is accounted for: no other held file waits for it any more
            foreach ($data['items'] as $b2 => &$e2) {
                if (!is_array($e2) || empty($e2['held']['from'])) continue;
                $e2['held']['from'] = array_values(array_diff((array) $e2['held']['from'], [$old]));
                if (!$e2['held']['from']) unset($e2['held']);   // (nothing is left that it could be: it stays private, as it is, for the owner to open up by hand)
            }
            unset($e2);
            $result = 'ok';
        });
        if ($result === 'not held') return ['type' => 'error', 'text' => 'That file is not held back any more.'];
        if ($result === 'ok' && $choice === 'same' && $pickedOld !== null && !$oldBack) { photo_refs_after_rename($adminFolderReal, $folderRel, [$pickedOld => $bare]); changes_kept_state($folderRel, $pickedOld, 'renamed', $bare); }
        if ($result === 'ok' && $choice === 'same') { $side = rename_side_load($adminFolderReal); $fp = file_fingerprint($adminFolderReal . '/' . $bare); if ($fp !== '') { $side['fp'][$bare] = [$fp, time()]; if ($pickedOld !== null) unset($side['fp'][$pickedOld]); rename_side_store($adminFolderReal, $side); } }
        if ($result === 'nolog') return ['type' => 'error', 'text' => 'The Changes tab can\'t take what was typed for the old photo, so nothing was changed.'];
        return ['type' => 'ok', 'text' => $choice === 'same' ? '"' . $bare . '" keeps the old photo\'s settings: it stays private.' : '"' . $bare . '" is now an ordinary photo of this folder.'];
    }

    // A folder's cover (and the front page's): automatic, the newest photo, one a day, a photo picked, or (a folder that holds folders) the cover of one folder under it.
    // What it follows or holds is checked against the gallery's own files here, never taken from the request; the front page takes public photos only.
    if ($action === 'set_folder_cover') {
        $isRoot = $adminFolderPath === null;
        $prefix = $isRoot ? '' : $adminFolderPath . '/'; $mode = (string) ($_POST['mode'] ?? '');
        $targetReal = $isRoot ? $dir : $adminFolderReal;
        if ($mode === 'auto') {
            items_update($targetReal, function (&$data) { unset($data['cover'], $data['coverFollowId']); });
            $text = 'The cover is automatic again.';
        } elseif ($mode === 'latest' || $mode === 'random') {
            $word = $mode === 'latest' ? COVER_LATEST : COVER_RANDOM;
            items_update($targetReal, function (&$data) use ($word) { $data['cover'] = $word; unset($data['coverFollowId']); });
            $text = $mode === 'latest' ? 'The cover is now the most recent photo.' : 'The cover is now a random photo, a different one each day.';
        } elseif ($mode === 'follow') {
            $child = trim((string) ($_POST['child'] ?? ''), '/');
            if ($isRoot) {   // the front page follows any folder that is public all the way up and holds a public photo, at any depth
                $segs = explode('/', $child);
                $ok = $child !== '' && !array_intersect($segs, ['', '.', '..']) && strpbrk($child, "\\\0") === false && in_array($child, all_folder_paths($files), true);
                if ($ok) { $items = items_get_all_for_files($dir, folder_files_under($files, $child)); $ok = false; foreach (folder_files_under($files, $child) as $f) if (root_cover_allows($dir, $f, $items)) { $ok = true; break; } }
                if (!$ok) return ['type' => 'error', 'text' => 'That folder is not public (or holds no public photo): the front page can follow only a public folder. Nothing was changed.'];
                $fid = folder_id_stamp(resolve_real_path($dir, $child));
                if ($fid === '') return ['type' => 'error', 'text' => 'Nothing was saved: that folder isn\'t writable by the web server, so the gallery can\'t remember it.'];
                items_update($targetReal, function (&$data) use ($fid) { unset($data['cover']); $data['coverFollowId'] = $fid; });
                $text = 'The front page now shows the cover of that folder.';
            } else {
                $has = false; foreach ($files as $f) if (strncmp($f, $prefix . $child . '/', strlen($prefix . $child) + 1) === 0) { $has = true; break; }
                if ($child === '' || strpbrk($child, "/\\") !== false || !$has) return ['type' => 'error', 'text' => 'Unknown folder: nothing was changed.'];
                $fid = folder_id_stamp(resolve_real_path($dir, $prefix . $child));
                if ($fid === '') return ['type' => 'error', 'text' => 'Nothing was saved: that folder isn\'t writable by the web server, so the gallery can\'t remember it.'];
                items_update($targetReal, function (&$data) use ($fid) { unset($data['cover']); $data['coverFollowId'] = $fid; });   // (by the folder's hidden id: renaming it keeps the choice)
                $text = 'This folder now shows the cover of that folder.';
            }
        } elseif ($mode === 'pin') {
            $rel = (string) ($_POST['file'] ?? '');
            if ($rel === '' || !in_array($prefix . $rel, $files, true)) return ['type' => 'error', 'text' => 'Unknown photo: nothing was changed.'];
            if (strncmp($rel, 'follow:', 7) === 0) return ['type' => 'error', 'text' => 'A name starting with "follow:" can\'t be a cover (the gallery would read it as "follow a folder"). Rename it first: nothing was changed.'];
            if ($isRoot && !root_cover_allows($dir, $rel)) return ['type' => 'error', 'text' => 'Only a public photo can be the front page\'s cover: nothing was changed.'];
            if (!$isRoot && is_video_file($rel)) return ['type' => 'error', 'text' => 'A video can\'t be a cover: nothing was changed.'];
            items_update($targetReal, function (&$data) use ($rel) { $data['cover'] = $rel; unset($data['coverFollowId']); });
            $text = '"' . basename($rel) . '" is now ' . ($isRoot ? 'the front page\'s cover.' : 'this folder\'s cover.');
        } else return ['type' => 'error', 'text' => 'Unknown choice.'];
        return ['type' => 'ok', 'text' => $text, 'cover' => admin_cover_state($dir, $files, $adminFolderPath)];
    }
    // The photos to pick a cover from: this folder's own ("child" empty) or those inside one folder under it, in the folder's own order (the first 300). The front page lists public
    // photos only, from anywhere in the gallery.
    if ($action === 'cover_photos') {
        $isRoot = $adminFolderPath === null;
        $prefix = $isRoot ? '' : $adminFolderPath . '/'; $child = (string) ($_POST['child'] ?? '');
        if (strpbrk($child, "/\\") !== false) return ['type' => 'error', 'text' => 'Unknown folder.'];
        $under = array_values(array_filter($files, function ($f) use ($prefix, $child) {
            if ($child === '') return strncmp($f, $prefix, strlen($prefix)) === 0 && strpos(substr($f, strlen($prefix)), '/') === false;
            return strncmp($f, $prefix . $child . '/', strlen($prefix . $child) + 1) === 0;
        }));
        $under = array_values(array_filter($under, function ($f) { return !is_video_file($f); }));
        if ($isRoot && $under) { $items = items_get_all_for_files($dir, $under); $under = array_values(array_filter($under, function ($f) use ($dir, $items) { return root_cover_allows($dir, $f, $items); })); }
        $out = [];
        foreach (array_slice($under, 0, 300) as $f) $out[] = ['path' => substr($f, strlen($prefix)), 'url' => img_url($f, 'cover')];
        return ['type' => 'ok', 'text' => '', 'photos' => $out, 'more' => count($under) > 300];
    }

    if ($action === 'save_map_settings') {
        $targetReal = $adminFolderPath === null ? $dir : $adminFolderReal;
        $updates = [];
        $mapFolded = false; $mapPinned = false;
        if (isset($_POST['map_enabled'])) {
            if ($_POST['map_enabled'] === 'inherit' && $adminFolderPath !== null) $updates['mapEnabled'] = null;
            elseif ($_POST['map_enabled'] === 'pin' && $adminFolderPath !== null) { $updates['mapEnabled'] = false; $mapPinned = true; }   // (kept off for this folder, whatever the folder above chooses later)
            elseif ($_POST['map_enabled'] !== 'inherit' && $_POST['map_enabled'] !== 'pin') {
                $updates['mapEnabled'] = $_POST['map_enabled'] === '1';
                if ($adminFolderPath !== null && $updates['mapEnabled'] === true && folder_map_inherited($dir, $adminFolderPath)['on'] === true) { $updates['mapEnabled'] = null; $mapFolded = true; }   // (switched on where the folder above already has it on: not kept, the folder follows again; a narrowing, an off, is always kept)
            }
        }   // ("inherit": the folder drops its own choice and takes the one above it; the front page has none above)
        if (isset($_POST['map_radius'])) {
            $rawRadius = trim((string) $_POST['map_radius']);
            if ($rawRadius === '') {
                $updates['mapRadius'] = null;
            } elseif (is_numeric($rawRadius) && (float) $rawRadius >= 0 && (float) $rawRadius <= 10000) {
                $updates['mapRadius'] = (float) $rawRadius == (int) $rawRadius ? (int) $rawRadius : (float) $rawRadius;
            } else {
                return ['type' => 'error', 'text' => 'Pin grouping must be a number of miles from 0 (no grouping) to 10000, or blank to use the site-wide setting.'];
            }
        }
        if (!$updates) return ['type' => 'error', 'text' => 'Nothing to save.'];
        items_update($targetReal, function (&$data) use ($updates) {
            foreach ($updates as $k => $v) $data[$k] = $v;
        });
        $where = $adminFolderPath === null ? 'the gallery\'s front page' : 'this folder\'s page';
        $parts = [];
        if (array_key_exists('mapEnabled', $updates)) {
            if ($mapPinned) {
                $part = 'The map is kept off for this folder, even if the folder above turns it on.';
            } elseif ($mapFolded) {
                $part = 'Back to following the folder above: the map is ' . (folder_map_resolve($dir, $adminFolderPath)['on'] ? 'on' : 'off') . ' here, as there.';
            } elseif ($updates['mapEnabled'] === null) {
                $part = 'This folder now takes the map choice of the folder above it.';
            } elseif ($updates['mapEnabled']) {
                $part = 'A map now shows on ' . $where . ', from the photos whose location is visible.' . ($adminFolderPath !== null ? ' The folders under it that have not chosen show one too.' : '');
                if (!ENABLE_PHOTO_LOCATION) $part .= ' It stays empty until Allow photo locations is switched on in Settings → Media metadata.';
            } else {
                $part = 'The map no longer shows on ' . $where . ($adminFolderPath !== null ? ' (nor on the folders under it that have not chosen)' : '') . '. Nothing is deleted.';
            }
            $parts[] = $part;
        }
        if (array_key_exists('mapRadius', $updates)) {
            $parts[] = $updates['mapRadius'] === null ? 'This map uses the default pin grouping.' : 'Photos within ' . $updates['mapRadius'] . ' mile' . ($updates['mapRadius'] == 1 ? '' : 's') . ' of each other share a pin.';
        }
        $text = 'Saved. ' . implode(' ', $parts);
        return ['type' => 'ok', 'text' => $text] + (array_key_exists('mapEnabled', $updates) && $adminFolderPath !== null ? ['flag' => admin_flag_payload($dir, $adminFolderPath, 'mapEnabled', 'save_map_settings', 'map_enabled')] : []);
    }

    // "Keep the location in files visitors get": this folder's photos whose location the gallery shows are sent with it, though Scrub location data is
    // on for the gallery. A location the gallery hides is still taken out. Only the photos directly in the folder.
    if ($action === 'toggle_keep_location') {
        $on = !empty($_POST['keeploc']);
        $targetReal = $adminFolderPath === null ? $dir : $adminFolderReal;
        items_update($targetReal, function (&$data) use ($on) { if ($on) $data['keepLocation'] = true; else unset($data['keepLocation']); });
        return ['type' => 'ok', 'text' => $on ? 'Files visitors get from here keep the location, where the gallery shows it.' : 'Files visitors get from here lose the location, as everywhere else.'];
    }

    if ($action === 'toggle_media_info') {
        $choice = $_POST['info'] ?? '';
        $targetReal = $adminFolderPath === null ? $dir : $adminFolderReal;
        $val = $choice === 'inherit' ? null : ($choice === 'pin' ? false : !empty($choice));   // ("pin": kept off for this folder, whatever the folder above chooses later)
        $folded = $choice !== 'pin' && $val === true && $adminFolderPath !== null && folder_flag_inherited($dir, $adminFolderPath, 'mediaInfo')['on'] === true;   // (switched on where the folder above already has it on: not kept, the folder follows again; a narrowing, an off, is always kept)
        if ($folded) $val = null;
        items_update($targetReal, function (&$data) use ($val) { $data['mediaInfo'] = $val; });
        $flagOut = ['flag' => admin_flag_payload($dir, $adminFolderPath, 'mediaInfo', 'toggle_media_info', 'info')];
        if ($choice === 'inherit') return ['type' => 'ok', 'text' => 'This folder now takes the choice of the folder above it.'] + $flagOut;
        if ($choice === 'pin') return ['type' => 'ok', 'text' => 'Media info is kept off for this folder, even if the folder above turns it on.'] + $flagOut;
        if ($folded) return ['type' => 'ok', 'text' => 'Back to following the folder above: media info is ' . ($flagOut['flag']['on'] ? 'on' : 'off') . ' here, as there.'] + $flagOut;
        return $flagOut + ['type' => 'ok', 'text' => empty($choice) ? 'Media info is off for this folder (and the folders under it that have not chosen).' : 'Media info is on for this folder (and the folders under it that have not chosen).' . (photo_info_wanted() ? '' : ' Nothing shows yet: the info panel is switched off, or every field is, in Settings, under Media metadata.')];
    }

    if ($action === 'toggle_location_enabled') {
        $choice = $_POST['enabled'] ?? '';
        $enabled = $choice !== 'inherit' && $choice !== 'pin' && !empty($choice);   // ("pin": kept off for this folder, whatever the folder above chooses later)
        $targetReal = $adminFolderPath === null ? $dir : $adminFolderReal;
        $locFolded = $choice !== 'inherit' && $choice !== 'pin' && $adminFolderPath !== null && $enabled === true && folder_flag_inherited($dir, $adminFolderPath, 'locationEnabled')['on'] === true;   // (switched on where the folder above already has it on: not kept, the folder follows again; a narrowing, an off, is always kept)
        $locVal = $choice === 'inherit' || $locFolded ? null : $enabled;   // (a pin is $enabled = false, stored)
        items_update($targetReal, function (&$data) use ($locVal) {
            $data['locationEnabled'] = $locVal;
        });
        $flagOut = ['flag' => admin_flag_payload($dir, $adminFolderPath, 'locationEnabled', 'toggle_location_enabled', 'enabled')];
        if ($choice === 'inherit') return ['type' => 'ok', 'text' => 'This folder now takes the choice of the folder above it.'] + $flagOut;
        if ($choice === 'pin') return ['type' => 'ok', 'text' => 'Locations are kept off for this folder, even if the folder above turns them on.'] + $flagOut;
        if ($locFolded) return ['type' => 'ok', 'text' => 'Back to following the folder above: locations are ' . ($flagOut['flag']['on'] ? 'on' : 'off') . ' here, as there.'] + $flagOut;
        if (!$enabled) {
            return ['type' => 'ok', 'text' => 'Location sharing disabled for this folder. Saved coordinates are kept, just not shown.'] + $flagOut;
        }
        $prefix = $adminFolderPath === null ? '' : $adminFolderPath . '/';
        $loose = split_folder_level($files, $prefix)['loose'];
        $text = 'Location sharing enabled for this folder.';
        if (!ENABLE_PHOTO_LOCATION) {
            $text .= ' Nothing shows yet, because Allow photo locations is off for the whole gallery (Settings → Media metadata).';
        } else {
            // Nothing is read now: the gallery has already read what its files say (when their pictures were made, or by Prepare media).
            $shown = 0;
            foreach (items_get_all_for_files($dir, $loose) as $e) if (!empty($e['location']) && ($e['locationVisibility'] ?? 'inherit') !== 'hide') $shown++;
            $sum = media_folder_summary($dir, $targetReal, $loose);
            if ($shown > 0) $text .= ' ' . $shown . ' photo' . ($shown === 1 ? ' has' : 's have') . ' a location and now show' . ($shown === 1 ? 's' : '') . ' it to visitors and on the map. To keep one private, press its pencil and switch off Location (or clear its coordinates).';
            else $text .= ' None of its photos has a location to show; add coordinates by hand on any photo.';
            if ($sum['unread'] > 0) $text .= ' ' . $sum['unread'] . ' file' . ($sum['unread'] === 1 ? ' hasn\'t' : 's haven\'t') . ' been read yet: Prepare media (in Settings) reads them.';
            if ($sum['unreadable'] > 0) $text .= ' ' . $sum['unreadable'] . ' couldn\'t be read at all (' . implode(', ', array_slice($sum['bad'], 0, 3)) . ($sum['unreadable'] > 3 ? ', …' : '') . ').';
        }
        return ['type' => 'ok', 'text' => $text] + $flagOut;
    }

    if ($action === 'add_gallery_marker') {
        $mdFile = basename((string) ($_POST['md_file'] ?? ''));
        $path = $adminFolderReal . '/' . $mdFile;
        if (strtolower(pathinfo($mdFile, PATHINFO_EXTENSION)) !== 'md' || !is_file($path)) {
            return ['type' => 'error', 'text' => 'Unknown file.'];
        }
        $content = (string) file_get_contents($path);
        if (has_gallery_marker($content)) {
            return ['type' => 'error', 'text' => 'Already active.'];
        }
        if (!file_write_whole($path, "{gallery}\n" . $content)) {
            return ['type' => 'error', 'text' => 'Could not write to "' . $mdFile . '".'];
        }
        return ['type' => 'ok', 'text' => '"' . $mdFile . '" is now active.'];
    }

    if ($action === 'save_notes') {
        $existing = basename((string) ($_POST['md_file'] ?? ''));
        $newName = trim((string) ($_POST['new_name'] ?? ''));
        $content = text_strip_controls((string) ($_POST['content'] ?? ''), "\n\r\t");
        $target = basename($newName !== '' ? $newName : $existing);
        if ($target === '') {
            return ['type' => 'error', 'text' => 'A filename is required.'];
        }
        if (strtolower(pathinfo($target, PATHINFO_EXTENSION)) !== 'md') {
            $target .= '.md';
        }
        // (nothing before the "md", or only spaces and invisible characters: controls and format characters such as U+200B (not every character this PHP does not know yet: a new emoji or a private-use symbol is something to see), and the letters and marks that show nothing: the Hangul fillers U+115F U+1160 U+3164 U+FFA0,
        // the Braille blank U+2800, the combining grapheme joiner U+034F, the Khmer inherent vowels U+17B4 U+17B5, the Mongolian variation selectors, U+1D159, U+16FE4, the object replacement character U+FFFC and the variation selectors.
        // A note that is ALREADY there under such a name (earlier versions allowed it, or it was made by hand) is not saved under it either: it is moved to a name the owner types, so it can be seen in the list.)
        $noName = function ($n) { return strcasecmp($n, '.md') === 0 || !preg_match('/[^\p{Z}\p{Cc}\p{Cf}\p{Cs}\x{115F}\x{1160}\x{3164}\x{FFA0}\x{2800}\x{034F}\x{17B4}\x{17B5}\x{FE00}-\x{FE0F}\x{E0100}-\x{E01EF}\x{180B}-\x{180D}\x{180F}\x{1D159}\x{16FE4}\x{FFFC}]/u', (string) substr($n, 0, -3)); };
        $moveFrom = '';   // (the old note with no name to see, when what is saved goes to a name that has one)
        if ($noName($target)) {
            if (!is_file($adminFolderReal . '/' . $target)) return ['type' => 'error', 'text' => 'A note needs a name before .md, for example notes.md. Nothing was saved.'];
            $GLOBALS['__notes_stale'] = ['file' => $existing, 'content' => $content, 'hash' => admin_notes_fingerprint($_POST['loaded_hash'] ?? '')];   // (what was typed goes back into the box, so nothing is lost)
            return ['type' => 'error', 'text' => 'This note\'s name has nothing to see in it (nothing before .md), so it can\'t be saved as it is. Type a name in the New name box (for example notes.md) and save again: the note moves to that name. Nothing was saved this time; what you typed is still in the box.'];
        }
        if ($existing !== '' && $existing !== $target && strtolower(pathinfo($existing, PATHINFO_EXTENSION)) === 'md' && $noName($existing) && is_file($adminFolderReal . '/' . $existing)) $moveFrom = $existing;
        // A name for a note that is not there yet has no dot in it but the one before "md": a web server set up the old way hands any name with ".php" in it to PHP, so
        // shell.php.md would run what was typed in it. The dots become _ (and the answer says so). A note that is already there keeps the name it has.
        $renamedFrom = '';
        if (!is_file($adminFolderReal . '/' . $target)) {
            $clean = admin_notes_name_without_dots($target);
            if ($clean !== $target) { $renamedFrom = $target; $target = $clean; }
        }
        $targetPath = $adminFolderReal . '/' . $target;
        $tooLong = text_limit_refusal([['notes text', $content, is_file($targetPath) ? (string) @file_get_contents($targetPath) : '', 'notes']]);
        if ($tooLong !== '') {
            $GLOBALS['__notes_stale'] = ['file' => $existing, 'content' => $content, 'hash' => admin_notes_fingerprint($_POST['loaded_hash'] ?? '')];   // (what was typed goes back into the box, so nothing is lost)
            return ['type' => 'error', 'text' => $tooLong];
        }
        // The editor was opened on the file as it was then (loaded_hash, from the page). Saving over a file that has changed since would put
        // the old text back whole, so it is refused, and what was typed is handed back to the page so it can be copied. (A save with no
        // fingerprint, from an older page, skips the check, as the other forms do; a save under another name overwrites nothing.)
        $loadedHash = isset($_POST['loaded_hash']) && is_string($_POST['loaded_hash']) ? $_POST['loaded_hash'] : null;
        $watchPath = $target === $existing ? $targetPath : ($moveFrom !== '' ? $adminFolderReal . '/' . $moveFrom : '');   // (the file the editor was opened on: the note itself, or the nameless one that is being moved: its newer text must not be removed unseen)
        if ($watchPath !== '' && $loadedHash !== null && is_file($watchPath) && !hash_equals(md5((string) @file_get_contents($watchPath)), $loadedHash)) {
            $GLOBALS['__notes_stale'] = ['file' => $existing, 'content' => $content, 'hash' => admin_notes_fingerprint($loadedHash)];
            return ['type' => 'error', 'text' => '"' . $existing . '"' . admin_stale_message() . ' What you typed is still in the box below, so you can copy it first.'];
        }
        if ($target !== $existing && file_exists($targetPath)) {   // a different name that something already has (a README, another note): saving would replace it
            return ['type' => 'error', 'text' => 'A file named "' . $target . '" is already in this folder, so nothing was saved (it would have been overwritten). Choose another name, or open that file to change it.'];
        }
        if (!file_write_whole($targetPath, $content)) {
            return ['type' => 'error', 'text' => 'Could not write to "' . $target . '".'];
        }
        $moved = $moveFrom !== '' ? (@unlink($adminFolderReal . '/' . $moveFrom) ? ' (the note that had no name to see was moved to it)' : ' (the note that had no name to see is still in the folder as well: it could not be removed; delete it from the list)') : '';
        if (!has_gallery_marker($content)) {
            return ['type' => 'ok', 'text' => 'Saved to "' . $target . '"' . admin_notes_renamed_say($renamedFrom) . $moved . ', but it is not active: its first line is not {gallery}, so the gallery ignores it. Put {gallery} on the first line to switch it on.'];
        }
        return ['type' => 'ok', 'text' => 'Notes saved to "' . $target . '"' . admin_notes_renamed_say($renamedFrom) . $moved . '.'];
    }

    if ($action === 'delete_notes') {
        $mdFile = basename((string) ($_POST['md_file'] ?? ''));
        $path = $adminFolderReal . '/' . $mdFile;
        if (strtolower(pathinfo($mdFile, PATHINFO_EXTENSION)) !== 'md' || !is_file($path)) {
            return ['type' => 'error', 'text' => 'Unknown file.'];
        }
        if (!@unlink($path)) {
            return ['type' => 'error', 'text' => 'Could not delete "' . $mdFile . '".'];
        }
        return ['type' => 'ok', 'text' => '"' . $mdFile . '" deleted.'];
    }

    if ($action === 'export_tree') {
        return ['type' => 'export_tree'];
    }

    if ($action === 'export_items') {
        return ['type' => 'export'];
    }

    return ['type' => 'error', 'text' => 'Unknown action.'];
}

