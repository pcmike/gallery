// ---------------------------------------------------------------------------------------------------------------------------------------------------------------
// The log of disk activity (the Changes tab): what the gallery noticed change in its folders on its own (a sync, an upload, a rename by hand). It lives in the visitor log's
// SQLite file (two more tables), is written by a cheap check that every admin page and (at most once a minute) every visitor's page makes, and keeps no process of its own:
// there is nothing running in the background, the check is the only thing that looks.
//
// How the check works: the page already has the list of every media file. It is grouped by folder, each folder's names are sorted and fingerprinted (an md5 of the names), and
// that is compared with the fingerprints kept from the last time. Everywhere equal: nothing is written. A folder that differs is looked at closely (which names are new, which are
// gone, when the new files arrived by their inode change time) and one entry is written for it; its snapshot is replaced. The first ever check only takes the snapshot (no flood of
// "added"), and so does the first one after something that changes what is scanned (the places from elsewhere, the subfolders and videos switches) was altered.
// ---------------------------------------------------------------------------------------------------------------------------------------------------------------

/** The names an entry keeps (the rest is only counted). (A function, not a constant: this part is read after the code that calls the check.) */
function changes_names_per_entry() { return 200; }
/** Seconds between two checks made by a visitor's request (the owner's own pages check every time). */
function changes_visitor_every() { return 60; }

/** The tables (made with the rest of the log's, and on a log made before them). */
function changes_schema($pdo) {
    $pdo->exec('CREATE TABLE IF NOT EXISTS changes (id INTEGER PRIMARY KEY AUTOINCREMENT, t INTEGER NOT NULL, t0 INTEGER NOT NULL, t1 INTEGER NOT NULL, kind TEXT NOT NULL, folder TEXT NOT NULL, n INTEGER NOT NULL DEFAULT 0, names TEXT NOT NULL DEFAULT \'[]\', more INTEGER NOT NULL DEFAULT 0, gone TEXT NOT NULL DEFAULT \'[]\')');
    $pdo->exec('CREATE INDEX IF NOT EXISTS changes_t ON changes (t)');
    $pdo->exec('CREATE TABLE IF NOT EXISTS changes_snap (folder TEXT PRIMARY KEY, n INTEGER NOT NULL, fp TEXT NOT NULL, names TEXT NOT NULL) WITHOUT ROWID');
    // What was typed for a photo that went missing, kept while its settings wait (see changes_kept_add): shown on the REMOVED line at once
    $pdo->exec('CREATE TABLE IF NOT EXISTS changes_kept (id INTEGER PRIMARY KEY AUTOINCREMENT, t INTEGER NOT NULL, until INTEGER NOT NULL, folder TEXT NOT NULL, name TEXT NOT NULL, line TEXT NOT NULL, priv INTEGER NOT NULL DEFAULT 0, state TEXT NOT NULL, info TEXT NOT NULL DEFAULT \'\', at INTEGER NOT NULL DEFAULT 0)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS changes_kept_fn ON changes_kept (folder, name)');
}

/** What decides which files are scanned at all: when it changes the snapshot is taken again quietly (files appearing because a place was added are not "added"). */
function changes_scan_signature() {
    return md5(json_encode([ENABLE_VIDEO, AUTO_GROUP_BY_FOLDER, EXTRA_FOLDERS, EXTRA_ROOTS]));
}

/** The media files grouped by the folder they are directly in ('' is the front page): folder => sorted bare names. */
function changes_by_folder($files) {
    $by = [];
    foreach ($files as $f) $by[link_item_folder($f)][] = basename($f);
    foreach ($by as $d => $names) { sort($names, SORT_STRING); $by[$d] = $names; }
    return $by;
}

/** The names that are in $new and not in $old (in $new's order), in linear time. */
function changes_names_not_in($new, $old) {
    $have = array_flip($old);
    $out = [];
    foreach ($new as $n) if (!isset($have[$n])) $out[] = $n;
    return $out;
}

/** One entry's names: the first changes_names_per_entry() as JSON, and how many more there were. */
function changes_pack($names) {
    return [json_encode(array_slice($names, 0, changes_names_per_entry()), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), max(0, count($names) - changes_names_per_entry())];
}

/** The earliest and latest time (their inode change time: copied in, renamed, synced) of the files named in a folder, looking at no more than 500 of them. */
function changes_arrival($dir, $folder, $names, $fallback) {
    $lo = 0; $hi = 0;
    foreach (array_slice($names, 0, 500) as $n) {
        $real = resolve_real_path($dir, $folder === '' ? $n : $folder . '/' . $n);
        $c = is_string($real) ? (int) @filectime($real) : 0;
        if ($c <= 0) continue;
        $lo = $lo === 0 ? $c : min($lo, $c); $hi = max($hi, $c);
    }
    return $lo === 0 ? [$fallback, $fallback] : [$lo, $hi];
}

/** Looks at the list of files against what was seen last time and writes what differs. $files is the COMPLETE list (never the one a visitor's page filters), $throttle makes it
 *  skip when it looked less than changes_visitor_every() seconds ago (a visitor's page). Quiet and safe: no log, no write access or any trouble means it does nothing. Once per request. */
function changes_check($dir, $files, $throttle) {
    static $ran = false;
    if ($ran) return;
    $ran = true;
    if (($_POST['action'] ?? '') === 'health_panel') return;   // (Check again does not look at the disk first: with a log another process holds, that look waits for it, and nothing is lost by leaving it to the next page, which compares the disk with the snapshot again)
    if (!visitlog_driver_ok() || !visitlog_ready()) return;
    try {
        $db = visitlog_db();
        if ($db === null) return;
        $now = time();
        if ($throttle && $now - (int) visitlog_meta_get($db, 'chg_checked') < changes_visitor_every()) return;
        $by = changes_by_folder($files);
        $cur = [];
        foreach ($by as $d => $names) $cur[(string) $d] = md5(implode("\n", $names));
        $sig = changes_scan_signature();
        // the first look, and the first after what is scanned changed: the picture is taken, nothing is said
        if (visitlog_meta_get($db, 'chg_base') !== '1' || visitlog_meta_get($db, 'chg_sig') !== $sig) {
            visitlog_tx(function ($db) use ($by, $cur, $sig, $now) {
                $db->exec('DELETE FROM changes_snap');
                $ins = $db->prepare('INSERT INTO changes_snap (folder, n, fp, names) VALUES (?, ?, ?, ?)');
                foreach ($by as $d => $names) $ins->execute([(string) $d, count($names), $cur[(string) $d], json_encode($names, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
                visitlog_meta_set($db, 'chg_base', '1'); visitlog_meta_set($db, 'chg_sig', $sig); visitlog_meta_set($db, 'chg_checked', $now); visitlog_meta_set($db, 'chg_wait', '');
            });
            return;
        }
        $snap = [];
        foreach ($db->query('SELECT folder, n, fp FROM changes_snap') as $r) $snap[(string) $r['folder']] = [(int) $r['n'], (string) $r['fp']];
        // a drive that went away for a moment must not look like everything was deleted (and then added again): when nearly everything is gone it takes a second look to believe it
        $was = array_sum(array_column($snap, 0)); $isNow = count($files);
        if ($was >= 20 && $isNow < $was * 0.1) {
            $key = md5(json_encode($cur));
            if (visitlog_meta_get($db, 'chg_wait') !== $key) { visitlog_tx(function ($db) use ($key) { visitlog_meta_set($db, 'chg_wait', $key); }); return; }
        }
        $changed = [];
        foreach ($cur as $d => $fp) if (!isset($snap[$d]) || $snap[$d][1] !== $fp) $changed[] = $d;
        $goneFolders = array_keys(array_diff_key($snap, $cur));
        if (!$changed && !$goneFolders) {
            if ($throttle) visitlog_tx(function ($db) use ($now) { visitlog_meta_set($db, 'chg_checked', $now); });
            changes_retention($now);
            return;
        }
        $oldNames = function ($d) use ($db) { $st = $db->prepare('SELECT names FROM changes_snap WHERE folder = ?'); $st->execute([$d]); $j = $st->fetchColumn(); $a = is_string($j) ? json_decode($j, true) : null; return is_array($a) ? $a : []; };
        $entries = [];
        foreach ($changed as $d) {
            $new = $by[$d];
            if (!isset($snap[$d])) {
                [$j, $more] = changes_pack($new);
                [$t0, $t1] = changes_arrival($dir, $d, $new, $now);
                $entries[] = [$now, $t0, $t1, 'new', $d, count($new), $j, $more, '[]'];
                continue;
            }
            $old = $oldNames($d);
            $added = changes_names_not_in($new, $old); $removed = changes_names_not_in($old, $new);
            if ($added && $removed && count($added) === count($removed)) {
                [$j, $more] = changes_pack($added); [$g] = changes_pack($removed);
                [$t0, $t1] = changes_arrival($dir, $d, $added, $now);
                $entries[] = [$now, $t0, $t1, 'ren', $d, count($added), $j, $more, $g];
                continue;
            }
            if ($added) { [$j, $more] = changes_pack($added); [$t0, $t1] = changes_arrival($dir, $d, $added, $now); $entries[] = [$now, $t0, $t1, 'add', $d, count($added), $j, $more, '[]']; }
            if ($removed) { [$j, $more] = changes_pack($removed); $entries[] = [$now, $now, $now, 'rem', $d, count($removed), $j, $more, '[]']; }
        }
        foreach ($goneFolders as $d) {
            $old = $oldNames($d); [$j, $more] = changes_pack($old);
            $entries[] = [$now, $now, $now, 'gone', $d, count($old), $j, $more, '[]'];
        }
        visitlog_tx(function ($db) use ($entries, $changed, $goneFolders, $by, $cur, $now, $snap) {
            // Several requests can look at the same moment (an admin page opens a few at once). Whoever writes first says it; the others, finding the picture already changed under them, say nothing
            // (anything left over is seen by the next look).
            $latest = [];
            foreach ($db->query('SELECT folder, fp FROM changes_snap') as $r) $latest[(string) $r['folder']] = (string) $r['fp'];
            foreach (array_merge($changed, $goneFolders) as $d) if (($latest[(string) $d] ?? null) !== ($snap[(string) $d][1] ?? null)) return false;
            $ins = $db->prepare('INSERT INTO changes (t, t0, t1, kind, folder, n, names, more, gone) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
            foreach ($entries as $e) $ins->execute($e);
            $up = $db->prepare('INSERT OR REPLACE INTO changes_snap (folder, n, fp, names) VALUES (?, ?, ?, ?)');
            foreach ($changed as $d) $up->execute([$d, count($by[$d]), $cur[$d], json_encode($by[$d], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
            $del = $db->prepare('DELETE FROM changes_snap WHERE folder = ?');
            foreach ($goneFolders as $d) $del->execute([$d]);
            visitlog_meta_set($db, 'chg_checked', $now); visitlog_meta_set($db, 'chg_wait', '');
        });
        changes_retention($now);
    } catch (Throwable $e) {
        error_log('gallery: the disk-activity check did not run: ' . $e->getMessage());
    }
}

/** One line for what was typed or saved for a photo that is gone: its name, then each thing that was kept for it (caption, web link, place, location, any other setting), exactly. */
/** A number too large for PHP to hold (a hand-typed 1e999 comes back as infinity) can't be written as JSON or as text: it is written as those words, wherever it sits in the entry. */
function changes_data_finite($x) {
    if (is_float($x) && !is_finite($x)) return '(a number too large to keep)';
    if (is_array($x)) foreach ($x as $k => $v) $x[$k] = changes_data_finite($v);
    return $x;
}
function changes_data_line($bare, $entry) {
    $entry = changes_data_finite($entry);
    $labels = ['caption' => 'Caption', 'web' => 'Web link', 'name' => 'Name'];
    $empty = function ($x) { return $x === '' || $x === null || $x === false || $x === []; };
    $json = function ($x) { return json_encode($x, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); };
    if (!is_array($entry)) return (string) $bare . ($empty($entry) ? ' — (a setting only, nothing typed)' : ' — Entry: ' . (is_scalar($entry) ? (string) $entry : $json($entry)));   // (a shape the gallery never writes, from a file edited by hand: written as it is)
    $bits = [];
    foreach ($entry as $k => $v) {
        if ($k === 'location' && is_array($v)) {
            $rest = $v;
            if (isset($v['lat'], $v['lng']) && is_scalar($v['lat']) && is_scalar($v['lng'])) { $bits[] = 'Location: ' . $v['lat'] . ', ' . $v['lng']; unset($rest['lat'], $rest['lng']); }
            if (isset($v['label']) && is_scalar($v['label'])) { if ((string) $v['label'] !== '') $bits[] = 'Place: ' . $v['label']; unset($rest['label']); }
            $rest = array_filter($rest, function ($x) use ($empty) { return !$empty($x); });
            if ($rest) $bits[] = 'Location (as saved): ' . $json($rest);   // (a latitude without a longitude, or anything else a hand-edited file holds: nothing is dropped)
            continue;
        }
        if ($empty($v)) continue;
        $bits[] = ($labels[$k] ?? ucfirst((string) $k)) . ': ' . (is_scalar($v) ? (string) $v : $json($v));
    }
    return $bare . ($bits ? ' — ' . implode(' · ', $bits) : ' — (a setting only, nothing typed)');   // (never cut: what was typed is what is written)
}

/** Writes what was typed for photos that are gone (a deleted file, or one renamed by hand) into the log before the gallery takes it out of the folder's data: every photo, every
 *  word, however many. They go in as many entries as it takes (a photo's line is never cut or split; an entry holds at most changes_names_per_entry() photos and about 200 KB),
 *  all in one write, so either all of it is in the log or none of it is.
 *  $gone is bare photo name => its data. Returns true when the log took it (or already has these very entries, see below), 'nolog' when this server keeps no log (no SQLite, or no
 *  log file yet in a folder that can't be written: the data is removed all the same), and false when a log is kept but could not take all of it (the caller then leaves the data
 *  where it is). A log FILE that is there but that the web server may not write counts as a log that can't take it: nothing typed is lost without a record.
 *  A caller whose own save then fails leaves the data in place and asks again at the next look; so that the log is not written to again each time, these entries are
 *  remembered (a note in the log's meta table, made in the same write) and found again by their text; changes_removed_data_done() forgets the note once the data is gone. */
function changes_record_removed_data($folderRel, array $gone) {
    if (!$gone) return true;
    if (!changes_tab_wanted()) return visitlog_driver_ok() && is_file(visitlog_path()) ? false : 'nolog';
    $entries = []; $cur = []; $curBytes = 0;
    foreach ($gone as $bare => $entry) {
        $line = changes_data_line((string) $bare, $entry);
        if ($cur && (count($cur) >= changes_names_per_entry() || $curBytes + strlen($line) > 200000)) { $entries[] = $cur; $cur = []; $curBytes = 0; }
        $cur[] = $line; $curBytes += strlen($line);
    }
    if ($cur) $entries[] = $cur;
    $rows = [];
    foreach ($entries as $lines) {
        $j = json_encode($lines, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($j) || json_decode($j, true) !== $lines) return false;   // (text that can't be written down exactly is never removed)
        $rows[] = [$j, count($lines)];
    }
    $now = time();
    $note = 'datahold:' . md5((string) $folderRel); $hash = md5(implode("\n", array_column($rows, 0)));
    $ok = visitlog_tx(function ($db) use ($folderRel, $rows, $now, $note, $hash) {
        // (notes older than 30 days go: a folder renamed or emptied while its save was stuck would keep its note for good; a folder that is still stuck after that writes its entry once more)
        $db->prepare('DELETE FROM meta WHERE k LIKE ? AND k <> ? AND instr(v, \'@\') > 0 AND CAST(substr(v, 34) AS INTEGER) < ?')->execute(['datahold:%', $note, $now - 30 * 86400]);   // (not the note of the folder being asked about, and not a note made without a time by an earlier development build: the first is handled just below, the second is replaced when its folder writes again)
        $has = $db->prepare('SELECT v FROM meta WHERE k = ?'); $has->execute([$note]);
        if (explode('@', (string) $has->fetchColumn())[0] === $hash) {   // (asked once before and the caller could not finish: if every entry is still in the log, nothing is written again)
            $in = $db->prepare('SELECT 1 FROM changes WHERE kind = ? AND folder = ? AND names = ? LIMIT 1'); $all = true;
            foreach ($rows as [$j]) { $in->execute(['data', (string) $folderRel, $j]); if ($in->fetchColumn() === false) { $all = false; break; } }
            if ($all) return true;
        }
        $ins = $db->prepare('INSERT INTO changes (t, t0, t1, kind, folder, n, names, more, gone) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
        foreach ($rows as [$j, $n]) $ins->execute([$now, $now, $now, 'data', (string) $folderRel, $n, $j, 0, '[]']);
        $db->prepare('INSERT OR REPLACE INTO meta (k, v) VALUES (?, ?)')->execute([$note, $hash . '@' . $now]);
        return true;
    });
    return $ok === true ? true : false;
}

/** Written in the Changes tab: photos renamed on disk whose settings (private mark, caption...) moved to the new name. $pairs is old name => new name. Best effort: nothing depends on it. */
function changes_record_carried($folderRel, array $pairs) {
    if (!$pairs || !changes_tab_wanted()) return false;
    $lines = []; foreach ($pairs as $old => $new) $lines[] = $old . ' → ' . $new;
    $lines = array_slice($lines, 0, changes_names_per_entry());
    $j = json_encode($lines, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); if (!is_string($j)) return false;
    $now = time();
    return visitlog_tx(function ($db) use ($folderRel, $j, $lines, $now) {
        $db->prepare('INSERT INTO changes (t, t0, t1, kind, folder, n, names, more, gone) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')->execute([$now, $now, $now, 'carry', (string) $folderRel, count($lines), $j, 0, '[]']);
        return true;
    }) === true;
}

/**
 * What was typed for a photo that went missing (its caption, link, place, location: changes_data_line), written down the moment its entry
 * starts to wait (the rename check keeps it 14 days, for a move), so the Changes tab can show it on the REMOVED line at once, with Forget.
 * Its state follows what happens: 'wait', 'moved' (info: where to), 'renamed' (info: the new name), 'back', 'forgot', 'done' (the 14 days
 * passed and it was let go, quietly: no separate entry, no notice). Nothing here decides anything: the folder's settings do.
 */
function changes_kept_add($folderRel, $name, $entry, $t) {
    if (!changes_tab_wanted() || photo_entry_is_mark_only($entry)) return;
    $priv = (int) (is_array($entry) && ($entry['restriction'] ?? '') === 'private');
    if (is_array($entry)) unset($entry['waiting'], $entry['waitingAt'], $entry['held'], $entry['linked'], $entry['notCopy'], $entry['restriction']);   // (the gallery's own marks, and the private mark, which the line says in words)
    if (is_array($entry) && !$entry && !$priv) return;   // (nothing was typed: no line)
    $line = changes_data_line((string) $name, $entry);
    visitlog_tx(function ($db) use ($folderRel, $name, $line, $priv, $t) {
        $has = $db->prepare("SELECT 1 FROM changes_kept WHERE folder = ? AND name = ? AND state = 'wait' AND t >= ? LIMIT 1"); $has->execute([(string) $folderRel, (string) $name, (int) $t - rename_grace_seconds()]);
        if ($has->fetchColumn() !== false) return true;
        $db->prepare('INSERT INTO changes_kept (t, until, folder, name, line, priv, state, info, at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')->execute([(int) $t, (int) $t + rename_grace_seconds(), (string) $folderRel, (string) $name, $line, $priv, 'wait', '', time()]);
        return true;
    });
}

/** What became of a kept photo: its waiting row (if there is one) takes the new state. */
function changes_kept_state($folderRel, $name, $state, $info = '') {
    if (!changes_tab_wanted()) return;
    visitlog_tx(function ($db) use ($folderRel, $name, $state, $info) {
        $db->prepare("UPDATE changes_kept SET state = ?, info = ?, at = ? WHERE folder = ? AND name = ? AND state = 'wait'")->execute([(string) $state, (string) $info, time(), (string) $folderRel, (string) $name]);
        return true;
    });
}

/** The names of a folder that have a waiting row: name => true (for the clean-up, which lets them go quietly). */
function changes_kept_waiting($folderRel, array $names, $shownOnly = true) {
    if (!$names || !changes_tab_wanted()) return [];
    return changes_read(function ($db) use ($folderRel, $names, $shownOnly) {
        $o = []; $st = $db->prepare("SELECT name, t FROM changes_kept WHERE folder = ? AND state = 'wait'"); $st->execute([(string) $folderRel]);
        $want = array_fill_keys(array_map('strval', $names), true);
        $lines = null;
        foreach ($st->fetchAll() as $r) {
            $n = (string) $r['name']; if (!isset($want[$n])) continue;
            if ($shownOnly) {   // (only what a REMOVED or renamed-or-replaced line still in the log names, near that time, was shown: anything else goes the older way)
                if ($lines === null) { $q = $db->prepare("SELECT t, kind, names, gone FROM changes WHERE folder = ? AND kind IN ('rem', 'ren')"); $q->execute([(string) $folderRel]); $lines = $q->fetchAll(); }
                $shown = false;
                foreach ($lines as $l) {
                    if (abs((int) $l['t'] - (int) $r['t']) > 172800) continue;
                    $ns = json_decode((string) ($l['kind'] === 'rem' ? $l['names'] : $l['gone']), true);
                    if (is_array($ns) && in_array($n, $ns, true)) { $shown = true; break; }
                }
                if (!$shown) continue;
            }
            $o[$n] = true;
        }
        return $o;
    }, []);
}

/** For the list: the rows of the folders named, folder => name => [row, ...] (newest first). */
function changes_kept_rows(array $folders) {
    if (!$folders) return [];
    return changes_read(function ($db) use ($folders) {
        $o = []; $st = $db->prepare('SELECT * FROM changes_kept WHERE folder = ? ORDER BY id DESC');
        foreach (array_unique(array_map('strval', $folders)) as $f) { $st->execute([$f]); foreach ($st->fetchAll() as $r) $o[$f][(string) $r['name']][] = $r; }
        return $o;
    }, []);
}

/** A photo moved into another folder kept its settings (see moves_carry): one entry, in the new folder, naming where it was. */
function changes_record_moved($srcPath, $destPath, $destRel) {
    if (!changes_tab_wanted()) return false;
    $j = json_encode([$srcPath . ' → ' . $destPath], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); if (!is_string($j)) return false;
    $now = time();
    return visitlog_tx(function ($db) use ($destRel, $j, $now) {
        $db->prepare('INSERT INTO changes (t, t0, t1, kind, folder, n, names, more, gone) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')->execute([$now, $now, $now, 'move', (string) $destRel, 1, $j, 0, '[]']);
        return true;
    }) === true;
}

/** The folders that have a note of typed data waiting for the folder's own save (the meta keys, 'datahold:' and the md5 of the folder's name): [] when there is none or no log. A page
 *  view asks this once, so a folder whose photos came back can forget its note (see gc_items_data). */
function changes_holds() {
    return changes_read(function ($db) { $o = []; foreach ($db->query("SELECT k FROM meta WHERE k LIKE 'datahold:%'") as $r) $o[(string) $r['k']] = 1; return $o; }, []);
}

/** The caller has taken the data out of the folder's file: the note that these entries were waiting for that is no longer needed. */
function changes_removed_data_done($folderRel) {
    if (!changes_tab_wanted()) return;
    visitlog_tx(function ($db) use ($folderRel) { $db->prepare('DELETE FROM meta WHERE k = ?')->execute(['datahold:' . md5((string) $folderRel)]); return true; });
}

/** Does this server keep the log of disk activity (and so show the Changes tab)? It lives in the visitor log's SQLite file. */
function changes_tab_wanted() {
    return visitlog_driver_ok() && visitlog_ready();
}

/** Runs $fn($db) against the log, or returns $none when there is none (no SQLite, nothing written yet, any trouble): the readers below never make the file. */
function changes_read(callable $fn, $none = null) {
    if (!visitlog_driver_ok() || !is_file(visitlog_path()) || ($db = visitlog_db()) === null) return $none;
    try { return $fn($db); } catch (Throwable $e) { return $none; }
}

/** How many entries the owner has not seen: those newer than the newest one there was when the Changes tab was last opened. */
function changes_unseen_count() {
    return (int) changes_read(function ($db) {
        $st = $db->prepare('SELECT COUNT(*) FROM changes WHERE id > ?'); $st->execute([(int) visitlog_meta_get($db, 'chg_seen')]);
        return $st->fetchColumn();
    }, 0);
}

/** The Changes tab was opened: everything in the log counts as seen, and when and how many were new then is kept (the number goes grey, and is gone a day later). */
function changes_mark_seen() {
    visitlog_tx(function ($db) {
        $new = (int) $db->query('SELECT COUNT(*) FROM changes WHERE id > ' . (int) visitlog_meta_get($db, 'chg_seen'))->fetchColumn();
        $top = (int) $db->query('SELECT COALESCE(MAX(id), 0) FROM changes')->fetchColumn();
        visitlog_meta_set($db, 'chg_seen', $top);
        if ($new > 0) { visitlog_meta_set($db, 'chg_opened', time()); visitlog_meta_set($db, 'chg_open_n', $new); }   // (opening the tab again with nothing new must not wipe the grey number: it stays the day, from the last time there was news)
    });
}

/** The number on the Changes entry of the sidebar and the phone Menu: amber while there is something new; grey with how many were new when the tab was opened, for a day after;
 *  then nothing. In the shape admin_nav_badges() draws. */
function changes_badges() {
    if (!changes_tab_wanted()) return [];
    $held = count(held_back_files());   // (red while a file is held back: that one needs a decision, not just a look)
    if ($held > 0) return [['text' => (string) $held, 'kind' => 'bad', 'title' => $held . ' file' . ($held === 1 ? ' is' : 's are') . ' held back until you decide']];
    $un = changes_unseen_count();
    if ($un > 0) return [['text' => (string) $un, 'kind' => 'warn', 'title' => number_format($un) . ' change' . ($un === 1 ? '' : 's') . ' on disk you have not looked at']];
    [$at, $n] = changes_read(function ($db) { return [(int) visitlog_meta_get($db, 'chg_opened'), (int) visitlog_meta_get($db, 'chg_open_n')]; }, [0, 0]);
    if ($n > 0 && $at > 0 && time() - $at < 86400) return [['text' => (string) $n, 'kind' => '', 'title' => number_format($n) . ' change' . ($n === 1 ? '' : 's') . ' were new when you last opened the tab']];
    return [];
}

/** The newest entries first, as rows. */
function changes_list($limit = 500) {
    return changes_read(function ($db) use ($limit) { return $db->query('SELECT id, t, t0, t1, kind, folder, n, names, more, gone FROM changes ORDER BY id DESC LIMIT ' . (int) $limit)->fetchAll(); }, []);
}

/** Entries older than $cutoff: how many there are, or (apply) removed (with what was kept of the photos they name, once it is no longer waiting). */
function changes_trim($cutoff, $apply) {
    $r = visitlog_tx(function ($db) use ($cutoff, $apply) {
        $st = $db->prepare('SELECT COUNT(*) FROM changes WHERE t < ?'); $st->execute([(int) $cutoff]); $n = (int) $st->fetchColumn();
        if ($apply && $n > 0) { $d = $db->prepare('DELETE FROM changes WHERE t < ?'); $d->execute([(int) $cutoff]); }
        if ($apply) { $d = $db->prepare("DELETE FROM changes_kept WHERE t < ? AND state <> 'wait'"); $d->execute([(int) $cutoff]); }
        return $n;
    });
    return is_int($r) ? $r : 0;
}

/** Once a day, entries older than the days Settings says go (0 keeps them until they are trimmed by hand). Assumes the caller holds no transaction. */
function changes_retention($now) {
    if (CHANGES_KEEP_DAYS <= 0) return;
    $last = changes_read(function ($db) { return (int) visitlog_meta_get($db, 'chg_trimmed'); }, $now);
    if ($now - $last <= 86400) return;
    changes_trim($now - CHANGES_KEEP_DAYS * 86400, true);
    visitlog_tx(function ($db) use ($now) { visitlog_meta_set($db, 'chg_trimmed', $now); });
}

/** What the entries take in the log, in bytes (an estimate from what is stored: the names, the folders and a little for each row; not the whole file). */
function changes_size() {
    return (int) changes_read(function ($db) { return $db->query('SELECT COALESCE(SUM(LENGTH(names) + LENGTH(gone) + LENGTH(folder) + 48), 0) FROM changes')->fetchColumn(); }, 0);
}
function changes_oldest() { return (int) changes_read(function ($db) { return $db->query('SELECT COALESCE(MIN(t), 0) FROM changes')->fetchColumn(); }, 0); }
function changes_count() { return (int) changes_read(function ($db) { return $db->query('SELECT COUNT(*) FROM changes')->fetchColumn(); }, 0); }

/** The newest entry's number (0 when there is none): what a page remembers, to ask later for what came after. */
function changes_last_id() { return (int) changes_read(function ($db) { return $db->query('SELECT COALESCE(MAX(id), 0) FROM changes')->fetchColumn(); }, 0); }

/** Entries newer than $after, in or under $folder (null: anywhere), oldest first, no more than 200. */
function changes_after($after, $folder) {
    return changes_read(function ($db) use ($after, $folder) {
        if ($folder === null || $folder === '') { $st = $db->prepare('SELECT id, t, t0, kind, folder, n FROM changes WHERE id > ? AND kind <> \'data\' ORDER BY id LIMIT 200'); $st->execute([(int) $after]); }
        else {
            $st = $db->prepare('SELECT id, t, t0, kind, folder, n FROM changes WHERE id > ? AND kind <> \'data\' AND (folder = ? OR folder LIKE ? ESCAPE \'\\\') ORDER BY id LIMIT 200');
            $st->execute([(int) $after, $folder, addcslashes($folder, '%_\\') . '/%']);
        }
        return $st->fetchAll();
    }, []);
}

/** What the owner has not seen, for each folder and every folder above it: path => counts of media added (add, ren), removed (rem), folders that came (new) and went (gone),
 *  and the earliest arrival (t0), for the amber text on a folder's card. Worked out once per request. */
function changes_unseen_map() {
    static $map = null;
    if ($map !== null) return $map;
    $map = [];
    $rows = changes_read(function ($db) { $st = $db->prepare('SELECT kind, folder, n, t0 FROM changes WHERE id > ?'); $st->execute([(int) visitlog_meta_get($db, 'chg_seen')]); return $st->fetchAll(); }, []);
    foreach ($rows as $r) {
        if ($r['kind'] === 'data') continue;   // (the data of photos that are gone: listed in the tab, no count on a folder's card)
        $path = (string) $r['folder'];
        while ($path !== '') {
            $m = &$map[$path];
            if ($m === null) $m = ['add' => 0, 'rem' => 0, 'new' => 0, 'gone' => 0, 'ren' => 0, 't0' => (int) $r['t0']];
            // a folder that came adds its media to the folder itself and, with itself counted as one folder, to every folder above it; one that went takes its media and itself from those above
            $own = $path === (string) $r['folder'];
            if ($r['kind'] === 'new') { $m['add'] += (int) $r['n']; if (!$own) $m['new']++; }
            elseif ($r['kind'] === 'gone') { if (!$own) { $m['rem'] += (int) $r['n']; $m['gone']++; } }
            else { $k = in_array($r['kind'], ['carry', 'move'], true) ? 'ren' : (string) $r['kind']; if (isset($m[$k])) $m[$k] += (int) $r['n']; }   // (a carried or moved photo counts with the renamed ones)
            $m['t0'] = min($m['t0'], (int) $r['t0']);
            unset($m);
            $path = link_item_folder($path);
        }
    }
    return $map;
}

/** The files under $folder (null: the front page) that arrived since $since (their inode changed: copied, renamed, synced in), no more than 200, for a page to mark as new. */
function changes_fresh_files($dir, $files, $folder, $since) {
    $under = $folder === null || $folder === '' ? $files : folder_files_under($files, $folder);
    sort($under);
    $fresh = [];
    foreach ($under as $f) {
        $path = resolve_real_path($dir, $f);
        if (is_string($path) && @filectime($path) >= $since) { $fresh[] = $f; if (count($fresh) >= 200) break; }
    }
    return $fresh;
}

/** The folders that came since $since, in or under $folder: their paths, for a page to mark their cards. */
function changes_new_folders($folder, $since) {
    return changes_read(function ($db) use ($folder, $since) {
        $st = $db->prepare('SELECT folder FROM changes WHERE kind = \'new\' AND t0 >= ?'); $st->execute([(int) $since]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $p) if ($folder === null || $folder === '' || $p === $folder || strncmp($p, $folder . '/', strlen($folder) + 1) === 0) $out[] = $p;
        return array_slice($out, 0, 200);
    }, []);
}

/** The amber text on a folder's card for the owner: what in it (and below it) the Changes tab has not been opened for, "(+1 photo ›)", "(+2 photos, −1 ›)", "(+1 folder ›)",
 *  "(changed ›)" when it would take more than two kinds. A link to the folder that marks what is new. Empty when there is nothing (a rename changes no count: the pill and the tab say it). */
function changes_card_text($folderPath) {
    if (!is_admin_browser() || !changes_tab_wanted()) return '';
    $m = changes_unseen_map()[(string) $folderPath] ?? null;
    if ($m === null) return '';
    $parts = [];
    if ($m['add'] > 0) $parts[] = '+' . count_noun((int) $m['add']);
    if ($m['rem'] > 0) $parts[] = "\xE2\x88\x92" . number_format((int) $m['rem']);
    if ($m['new'] > 0) $parts[] = '+' . number_format((int) $m['new']) . ' folder' . ($m['new'] === 1 ? '' : 's');
    if ($m['gone'] > 0) $parts[] = "\xE2\x88\x92" . number_format((int) $m['gone']) . ' folder' . ($m['gone'] === 1 ? '' : 's');
    if (!$parts) return '';
    $text = count($parts) > 2 ? 'changed' : implode(', ', $parts);
    $href = '?folder=' . rawurlencode((string) $folderPath) . '&since=' . max(0, (int) $m['t0'] - 2);
    return '<a class="fc-chg" href="' . htmlspecialchars($href, ENT_QUOTES, 'UTF-8') . '" data-chg="' . htmlspecialchars(json_encode(['add' => (int) $m['add'], 'rem' => (int) $m['rem'], 'new' => (int) $m['new'], 'gone' => (int) $m['gone']]), ENT_QUOTES, 'UTF-8') . '" title="Open the folder with what is new marked">(' . htmlspecialchars($text, ENT_QUOTES, 'UTF-8') . ui_icon('chev-right') . ')</a>';
}
