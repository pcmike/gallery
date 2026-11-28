/* -----------------------------------------------------------------------
 * What the visitor log shows the owner (the Visitors tab; all server-rendered
 * fragments fetched into it): the visitors of the public address and of every
 * share link, the folders and photos they looked at, the timeline, and the CSV
 * exports. Every view is a query over the SQLite log, narrowed by the same
 * few choices: which sources (the public address, share links), which
 * countries, and a search (an address, a browser, a country).
 * ----------------------------------------------------------------------- */

/** The folder an item lives in ('' for the gallery's own). */
function link_item_folder($rel) { $s = strrpos($rel, '/'); return $s === false ? '' : substr($rel, 0, $s); }

/** How many items are under a folder in the gallery (all of them: the owner's list). */
function link_folder_total($files, $folder) {
    static $counts = null;
    if ($counts === null) { $counts = ['' => count($files)]; foreach ($files as $f) { $d = link_item_folder($f); while ($d !== '') { $counts[$d] = ($counts[$d] ?? 0) + 1; $d = link_item_folder($d); } } }
    return $counts[$folder] ?? 0;
}

function link_csv_cell($v) {
    $s = (string) $v;
    if ($s !== '' && strpbrk($s[0], "=+-@\t\r") !== false) $s = "'" . $s;   // a spreadsheet would run it as a formula otherwise
    return '"' . str_replace('"', '""', $s) . '"';
}

/** Country names by their two-letter codes. */
function visit_country_names() {
    static $names = [
        'AD' => 'Andorra', 'AE' => 'United Arab Emirates', 'AF' => 'Afghanistan', 'AG' => 'Antigua and Barbuda', 'AI' => 'Anguilla', 'AL' => 'Albania', 'AM' => 'Armenia', 'AO' => 'Angola', 'AQ' => 'Antarctica', 'AR' => 'Argentina',
        'AS' => 'American Samoa', 'AT' => 'Austria', 'AU' => 'Australia', 'AW' => 'Aruba', 'AX' => 'Åland Islands', 'AZ' => 'Azerbaijan', 'BA' => 'Bosnia and Herzegovina', 'BB' => 'Barbados', 'BD' => 'Bangladesh', 'BE' => 'Belgium',
        'BF' => 'Burkina Faso', 'BG' => 'Bulgaria', 'BH' => 'Bahrain', 'BI' => 'Burundi', 'BJ' => 'Benin', 'BL' => 'Saint Barthélemy', 'BM' => 'Bermuda', 'BN' => 'Brunei', 'BO' => 'Bolivia', 'BQ' => 'Caribbean Netherlands',
        'BR' => 'Brazil', 'BS' => 'Bahamas', 'BT' => 'Bhutan', 'BV' => 'Bouvet Island', 'BW' => 'Botswana', 'BY' => 'Belarus', 'BZ' => 'Belize', 'CA' => 'Canada', 'CC' => 'Cocos Islands', 'CD' => 'DR Congo',
        'CF' => 'Central African Republic', 'CG' => 'Congo', 'CH' => 'Switzerland', 'CI' => 'Côte d\'Ivoire', 'CK' => 'Cook Islands', 'CL' => 'Chile', 'CM' => 'Cameroon', 'CN' => 'China', 'CO' => 'Colombia', 'CR' => 'Costa Rica',
        'CU' => 'Cuba', 'CV' => 'Cape Verde', 'CW' => 'Curaçao', 'CX' => 'Christmas Island', 'CY' => 'Cyprus', 'CZ' => 'Czechia', 'DE' => 'Germany', 'DJ' => 'Djibouti', 'DK' => 'Denmark', 'DM' => 'Dominica',
        'DO' => 'Dominican Republic', 'DZ' => 'Algeria', 'EC' => 'Ecuador', 'EE' => 'Estonia', 'EG' => 'Egypt', 'EH' => 'Western Sahara', 'ER' => 'Eritrea', 'ES' => 'Spain', 'ET' => 'Ethiopia', 'FI' => 'Finland',
        'FJ' => 'Fiji', 'FK' => 'Falkland Islands', 'FM' => 'Micronesia', 'FO' => 'Faroe Islands', 'FR' => 'France', 'GA' => 'Gabon', 'GB' => 'United Kingdom', 'GD' => 'Grenada', 'GE' => 'Georgia', 'GF' => 'French Guiana',
        'GG' => 'Guernsey', 'GH' => 'Ghana', 'GI' => 'Gibraltar', 'GL' => 'Greenland', 'GM' => 'Gambia', 'GN' => 'Guinea', 'GP' => 'Guadeloupe', 'GQ' => 'Equatorial Guinea', 'GR' => 'Greece', 'GS' => 'South Georgia',
        'GT' => 'Guatemala', 'GU' => 'Guam', 'GW' => 'Guinea-Bissau', 'GY' => 'Guyana', 'HK' => 'Hong Kong', 'HM' => 'Heard Island', 'HN' => 'Honduras', 'HR' => 'Croatia', 'HT' => 'Haiti', 'HU' => 'Hungary',
        'ID' => 'Indonesia', 'IE' => 'Ireland', 'IL' => 'Israel', 'IM' => 'Isle of Man', 'IN' => 'India', 'IO' => 'British Indian Ocean Territory', 'IQ' => 'Iraq', 'IR' => 'Iran', 'IS' => 'Iceland', 'IT' => 'Italy',
        'JE' => 'Jersey', 'JM' => 'Jamaica', 'JO' => 'Jordan', 'JP' => 'Japan', 'KE' => 'Kenya', 'KG' => 'Kyrgyzstan', 'KH' => 'Cambodia', 'KI' => 'Kiribati', 'KM' => 'Comoros', 'KN' => 'Saint Kitts and Nevis',
        'KP' => 'North Korea', 'KR' => 'South Korea', 'KW' => 'Kuwait', 'KY' => 'Cayman Islands', 'KZ' => 'Kazakhstan', 'LA' => 'Laos', 'LB' => 'Lebanon', 'LC' => 'Saint Lucia', 'LI' => 'Liechtenstein', 'LK' => 'Sri Lanka',
        'LR' => 'Liberia', 'LS' => 'Lesotho', 'LT' => 'Lithuania', 'LU' => 'Luxembourg', 'LV' => 'Latvia', 'LY' => 'Libya', 'MA' => 'Morocco', 'MC' => 'Monaco', 'MD' => 'Moldova', 'ME' => 'Montenegro',
        'MF' => 'Saint Martin', 'MG' => 'Madagascar', 'MH' => 'Marshall Islands', 'MK' => 'North Macedonia', 'ML' => 'Mali', 'MM' => 'Myanmar', 'MN' => 'Mongolia', 'MO' => 'Macao', 'MP' => 'Northern Mariana Islands', 'MQ' => 'Martinique',
        'MR' => 'Mauritania', 'MS' => 'Montserrat', 'MT' => 'Malta', 'MU' => 'Mauritius', 'MV' => 'Maldives', 'MW' => 'Malawi', 'MX' => 'Mexico', 'MY' => 'Malaysia', 'MZ' => 'Mozambique', 'NA' => 'Namibia',
        'NC' => 'New Caledonia', 'NE' => 'Niger', 'NF' => 'Norfolk Island', 'NG' => 'Nigeria', 'NI' => 'Nicaragua', 'NL' => 'Netherlands', 'NO' => 'Norway', 'NP' => 'Nepal', 'NR' => 'Nauru', 'NU' => 'Niue',
        'NZ' => 'New Zealand', 'OM' => 'Oman', 'PA' => 'Panama', 'PE' => 'Peru', 'PF' => 'French Polynesia', 'PG' => 'Papua New Guinea', 'PH' => 'Philippines', 'PK' => 'Pakistan', 'PL' => 'Poland', 'PM' => 'Saint Pierre and Miquelon',
        'PN' => 'Pitcairn Islands', 'PR' => 'Puerto Rico', 'PS' => 'Palestine', 'PT' => 'Portugal', 'PW' => 'Palau', 'PY' => 'Paraguay', 'QA' => 'Qatar', 'RE' => 'Réunion', 'RO' => 'Romania', 'RS' => 'Serbia',
        'RU' => 'Russia', 'RW' => 'Rwanda', 'SA' => 'Saudi Arabia', 'SB' => 'Solomon Islands', 'SC' => 'Seychelles', 'SD' => 'Sudan', 'SE' => 'Sweden', 'SG' => 'Singapore', 'SH' => 'Saint Helena', 'SI' => 'Slovenia',
        'SJ' => 'Svalbard and Jan Mayen', 'SK' => 'Slovakia', 'SL' => 'Sierra Leone', 'SM' => 'San Marino', 'SN' => 'Senegal', 'SO' => 'Somalia', 'SR' => 'Suriname', 'SS' => 'South Sudan', 'ST' => 'São Tomé and Príncipe', 'SV' => 'El Salvador',
        'SX' => 'Sint Maarten', 'SY' => 'Syria', 'SZ' => 'Eswatini', 'TC' => 'Turks and Caicos Islands', 'TD' => 'Chad', 'TF' => 'French Southern Territories', 'TG' => 'Togo', 'TH' => 'Thailand', 'TJ' => 'Tajikistan', 'TK' => 'Tokelau',
        'TL' => 'Timor-Leste', 'TM' => 'Turkmenistan', 'TN' => 'Tunisia', 'TO' => 'Tonga', 'TR' => 'Türkiye', 'TT' => 'Trinidad and Tobago', 'TV' => 'Tuvalu', 'TW' => 'Taiwan', 'TZ' => 'Tanzania', 'UA' => 'Ukraine',
        'UG' => 'Uganda', 'UM' => 'U.S. Outlying Islands', 'US' => 'United States', 'UY' => 'Uruguay', 'UZ' => 'Uzbekistan', 'VA' => 'Vatican City', 'VC' => 'Saint Vincent and the Grenadines', 'VE' => 'Venezuela', 'VG' => 'British Virgin Islands', 'VI' => 'U.S. Virgin Islands',
        'VN' => 'Vietnam', 'VU' => 'Vanuatu', 'WF' => 'Wallis and Futuna', 'WS' => 'Samoa', 'XK' => 'Kosovo', 'YE' => 'Yemen', 'YT' => 'Mayotte', 'ZA' => 'South Africa', 'ZM' => 'Zambia', 'ZW' => 'Zimbabwe',
    ];
    return $names;
}

/** The English name of a country from its two-letter code (the code itself when unknown). */
function visit_country_name($cc) { return visit_country_names()[strtoupper((string) $cc)] ?? (string) $cc; }

/** The codes of the countries whose name holds this word (so searching "germany" finds the visitors from DE). */
function visit_country_codes_matching($word) {
    $out = [];
    $w = strtolower($word);
    if (strlen($w) < 3) return $out;
    foreach (visit_country_names() as $cc => $name) if (stripos($name, $w) !== false) $out[] = $cc;
    return $out;
}

/** The visitor log's name for a source: the public address, or a link's name. */
function visits_source_labels() {
    $out = [PUBLIC_LOG_ID => 'Public', PRIVATE_LOG_ID => 'Private view', LOCKOUT_LOG_ID => 'Lockouts'];
    foreach ((array) (links_read()['links'] ?? []) as $l) if (is_array($l) && isset($l['id'], $l['label']) && !link_is_public_log($l)) $out[$l['id']] = (string) $l['label'];
    return $out;
}

/** What the Visitors tab takes from the address bar: sources ("public" and link ids, comma separated), countries (codes), a search, and for the Media view the folders, the choice and "show all". */
function visits_filters() {
    $raw = function ($k) { return isset($_GET[$k]) && is_string($_GET[$k]) ? text_clip($_GET[$k], 1000) : ''; };
    $csv = function ($k, $rx) use ($raw) {
        $out = [];
        foreach (explode(',', $raw($k)) as $v) {
            $v = trim($v);
            if ($k === 'src' && $v === 'public') $v = PUBLIC_LOG_ID;
            if ($k === 'src' && $v === 'private') $v = PRIVATE_LOG_ID;
            if ($k === 'src' && $v === 'lockouts') $v = LOCKOUT_LOG_ID;
            if (preg_match($rx, $v)) $out[$v] = true;
        }
        return array_slice(array_keys($out), 0, 60);
    };
    $list = function ($k) {
        $out = [];
        foreach (isset($_GET[$k]) && is_array($_GET[$k]) ? array_slice($_GET[$k], 0, 300) : [] as $v) if (is_string($v)) { $v = str_replace("\0", '', $v); if ($v !== '') $out[$v] = true; }
        return array_keys($out);
    };
    $what = isset($_GET['what']) && is_string($_GET['what']) ? $_GET['what'] : '';
    $blocked = in_array('blocked', array_map('trim', explode(',', $raw('src'))), true);   // ("Blocked" in the Sources pill: the turned-away tries, not a source of visitors)
    return [
        'src' => $csv('src', '/^[0-9a-f]{10}$/'),
        'blocked' => $blocked,
        'cc' => $csv('cc', '/^[A-Z]{2}$/'),
        'q' => text_clip(trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', isset($_GET['q']) && is_string($_GET['q']) ? $_GET['q'] : '')), 80),
        'folders' => array_map(function ($f) { return $f === '/' ? '' : (string) $f; }, $list('folders')),
        'what' => in_array($what, ['viewed', 'recent', 'photos', 'videos', 'private', 'opened', 'downloaded'], true) ? $what : 'viewed',
        'all' => isset($_GET['all']) && $_GET['all'] === '1',
        'exact' => isset($_GET['exact']) && $_GET['exact'] === '1',   // (a folder's own files only, not the folders inside it: what a number on the Folders view counted)
    ];
}

/** [" WHERE ...", params] narrowing a query over the visitors table (or a table with the same src, ip, ua and country columns) to the chosen sources, countries and search. $a is the table's alias. */
function visits_where(array $f, $a = 'v') {
    $w = []; $p = [];
    foreach ([['src', 'src'], ['cc', 'country']] as [$key, $col]) {
        if (!$f[$key]) continue;
        $w[] = $a . '.' . $col . ' IN (' . implode(',', array_fill(0, count($f[$key]), '?')) . ')';
        foreach ($f[$key] as $x) $p[] = $x;
    }
    foreach (preg_split('/\s+/', (string) $f['q'], -1, PREG_SPLIT_NO_EMPTY) as $word) {
        $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $word) . '%';
        $or = [$a . ".ip LIKE ? ESCAPE '\\'", $a . ".ua LIKE ? ESCAPE '\\'", $a . ".country LIKE ? ESCAPE '\\'"];
        array_push($p, $like, $like, $like);
        if ($codes = visit_country_codes_matching($word)) { $or[] = $a . '.country IN (' . implode(',', array_fill(0, count($codes), '?')) . ')'; foreach ($codes as $c) $p[] = $c; }
        $w[] = '(' . implode(' OR ', $or) . ')';
    }
    return [$w ? ' WHERE ' . implode(' AND ', $w) : '', $p];
}

function visits_query($db, $sql, array $p = []) { $st = $db->prepare($sql); $st->execute($p); return $st; }

/** SQL for how many times a visitor's photos and videos came on screen (the sum of their per-item tallies; 0 for anything logged before the log counted them). $a is the visitors table's alias. */
function visits_seen_sql($a) { return '(SELECT COALESCE(SUM(i.sn), 0) FROM items i WHERE i.src = ' . $a . '.src AND i.vid = ' . $a . '.vid)'; }

/** The visitors the choices leave, newest first: [rows, how many there are in all]. */
function visits_load_visitors($db, array $f, $limit) {
    [$w, $p] = visits_where($f, 'v');
    $total = (int) visits_query($db, 'SELECT COUNT(*) FROM visitors v' . $w, $p)->fetchColumn();
    $rows = visits_query($db, 'SELECT v.*, ' . visits_seen_sql('v') . ' AS seen FROM visitors v' . $w . ' ORDER BY v.last DESC LIMIT ' . (int) $limit, $p)->fetchAll();
    return [$rows, $total];
}
/** Per file, across the visitors the choices leave: when first seen, times seen / opened / played / downloaded, last activity (file => ['sf', 'sn' (times on screen, counted since the log began to count them), 'on', 'pn', 'dn', 'last']). */
function visits_load_media($db, array $f) {
    [$w, $p] = visits_where($f, 'v');
    $st = visits_query($db, 'SELECT i.item, MIN(NULLIF(i.sf, 0)) AS sf, SUM(i.sn) AS sn, SUM(i.opn) AS opn, SUM(i.pln) AS pln, SUM(i.dwn) AS dwn, MAX(MAX(i.sl, i.opl, i.pll, i.dwl)) AS last FROM items i JOIN visitors v ON v.src = i.src AND v.vid = i.vid' . $w . ' GROUP BY i.item', $p);
    $m = [];
    foreach ($st as $r) $m[$r['item']] = ['sf' => (int) $r['sf'], 'sn' => (int) $r['sn'], 'on' => (int) $r['opn'], 'pn' => (int) $r['pln'], 'dn' => (int) $r['dwn'], 'last' => (int) $r['last']];
    return $m;
}
/** Folder pages opened, across the visitors the choices leave (folder => ['n', 'first', 'last']). */
function visits_load_folder_opens($db, array $f) {
    [$w, $p] = visits_where($f, 'v');
    $st = visits_query($db, 'SELECT o.folder, SUM(o.n) AS n, MIN(o.first) AS first, MAX(o.last) AS last FROM folders o JOIN visitors v ON v.src = o.src AND v.vid = o.vid' . $w . ' GROUP BY o.folder', $p);
    $out = [];
    foreach ($st as $r) $out[$r['folder']] = ['n' => (int) $r['n'], 'first' => (int) $r['first'], 'last' => (int) $r['last']];
    return $out;
}
/** The happenings in order, newest first: [events, how many there are in all]. */
function visits_load_events($db, array $f, $limit) {
    [$w, $p] = visits_where($f, 'v');
    $from = ' FROM events e JOIN visitors v ON v.src = e.src AND v.vid = e.vid' . $w;
    $total = (int) visits_query($db, 'SELECT COUNT(*)' . $from, $p)->fetchColumn();
    $out = [];
    foreach (visits_query($db, 'SELECT e.*, v.ip AS _ip' . $from . ' ORDER BY e.t1 DESC, e.id DESC LIMIT ' . (int) $limit, $p) as $r) {
        $e = ['t' => (int) $r['t'], 't1' => (int) $r['t1'], 'k' => $r['k'], 'f' => $r['f'], 'd' => $r['d'], 'n' => (int) $r['n'], 's' => $r['s'] !== null ? (array) json_decode($r['s'], true) : [], 'h' => (string) $r['h'], 'u' => (int) $r['u'], '_src' => $r['src'], '_ip' => $r['_ip']];
        $out[] = $e;
    }
    return [$out, $total];
}

/** The turned-away tries the choices leave, newest first: [rows, how many there are]. Only links have them (the public address and the lockouts are never turned away). */
function visits_load_blocked($db, array $f, $limit) {
    [$w, $p] = visits_where($f, 'b');
    $w = ($w === '' ? ' WHERE ' : $w . ' AND ') . 'b.src NOT IN (?, ?)'; array_push($p, PUBLIC_LOG_ID, LOCKOUT_LOG_ID);
    $total = (int) visits_query($db, 'SELECT COUNT(*) FROM blocked b' . $w, $p)->fetchColumn();
    return [visits_query($db, 'SELECT b.* FROM blocked b' . $w . ' ORDER BY b.last DESC LIMIT ' . (int) $limit, $p)->fetchAll(), $total];
}

/** Per folder, from the per-file tallies and the folder opens: ['opens', 'seen' (files on their screen), 'opened', 'down', 'first', 'last'], the latest activity first. What the Folders view lists and its CSV holds. */
function visits_folder_stats(array $m, array $opens) {
    $fo = []; $blank = ['opens' => 0, 'seen' => 0, 'opened' => 0, 'down' => 0, 'first' => 0, 'last' => 0];
    foreach ($m as $rel => $a) {
        $d = link_item_folder($rel); $x = &$fo[$d]; $x = $x ?? $blank;
        if ($a['sf']) { $x['seen']++; $x['first'] = $x['first'] ? min($x['first'], $a['sf']) : $a['sf']; }
        if ($a['on'] || $a['pn']) $x['opened']++;
        if ($a['dn']) $x['down']++;
        $x['last'] = max($x['last'], $a['last']); unset($x);
    }
    foreach ($opens as $d => $o) { $x = &$fo[$d]; $x = $x ?? $blank; $x['opens'] = $o['n']; $x['first'] = $x['first'] ? min($x['first'], $o['first']) : $o['first']; $x['last'] = max($x['last'], $o['last']); unset($x); }
    uasort($fo, function ($a, $b) { return $b['last'] <=> $a['last']; });
    return $fo;
}

/** The Media view's kind choice: its value => what it is called. */
function visits_media_choices() {
    return ['viewed' => 'Most viewed', 'recent' => 'Most recent', 'photos' => 'Photos', 'videos' => 'Videos', 'private' => 'Private', 'opened' => 'Opened', 'downloaded' => 'Downloaded'];
}

/** What the choices narrowed a CSV to, as the end of its file name (a link, countries, a search, each made safe for a file name; nothing when nothing is chosen): "-maureen-US-203.0.113.5". */
function visits_scope_slug(array $f, array $labels) {
    $safe = function ($v, $max) { return trim(substr((string) preg_replace('/[^A-Za-z0-9.]+/', '-', (string) $v), 0, $max), '-.'); };
    $parts = [];
    if ($f['src']) $parts[] = count($f['src']) <= 2 ? implode('+', array_map(function ($id) use ($labels, $safe) { return $safe($labels[$id] ?? 'deleted', 24); }, $f['src'])) : count($f['src']) . '-links';
    if ($f['cc']) $parts[] = count($f['cc']) <= 3 ? implode('+', $f['cc']) : count($f['cc']) . '-countries';
    if ($f['q'] !== '') $parts[] = $safe($f['q'], 40);
    $parts = array_values(array_filter($parts, function ($x) { return $x !== ''; }));
    return $parts ? '-' . implode('-', $parts) : '';
}

/** The files the Media view shows for the choices (the folders ticked, "only their own files", and the Photos / Videos / Opened / Downloaded / Private / Most viewed / Most recent choice), in its order. What its grid lists and its CSV holds. */
function visits_media_pick($dir, array $m, array $f) {
    if ($f['folders']) { $fs = array_flip($f['folders']); $ex = $f['exact']; $m = array_filter($m, function ($a, $rel) use ($fs, $ex) { return link_folder_selected(link_item_folder($rel), $fs, $ex); }, ARRAY_FILTER_USE_BOTH); }
    $wh = $f['what'];
    if ($wh === 'photos') $m = array_filter($m, function ($a, $rel) { return !is_video_file($rel); }, ARRAY_FILTER_USE_BOTH);
    elseif ($wh === 'videos') $m = array_filter($m, function ($a, $rel) { return is_video_file($rel); }, ARRAY_FILTER_USE_BOTH);
    elseif ($wh === 'opened') $m = array_filter($m, function ($a) { return $a['on'] + $a['pn'] > 0; });
    elseif ($wh === 'downloaded') $m = array_filter($m, function ($a) { return $a['dn'] > 0; });
    elseif ($wh === 'private') { $allItems = items_get_all_for_files($dir, array_keys($m)); $m = array_filter($m, function ($a, $rel) use ($dir, $allItems) { return file_is_hidden($dir, $rel, $allItems); }, ARRAY_FILTER_USE_BOTH); }
    if ($wh === 'recent') uasort($m, function ($a, $b) { return $b['last'] <=> $a['last']; });
    else uasort($m, function ($a, $b) { return ($b['on'] + $b['pn']) <=> ($a['on'] + $a['pn']) ?: $b['last'] <=> $a['last']; });
    return $m;
}

/** An address for a narrow column: an IPv4 address whole, a long IPv6 one as its first two groups, an ellipsis and its last group (2600:1700:…:b21e), so both fit the room of 255.255.255.255. The whole address stays in the tooltip and in the button's data (a press puts it in the search box). */
function visits_ip_short($ip) {
    $ip = (string) $ip;
    if (strlen($ip) <= 15 || strpos($ip, ':') === false) return $ip;
    $g = explode(':', $ip);
    if (count($g) >= 4 && $g[0] !== '' && $g[1] !== '' && end($g) !== '') return $g[0] . ':' . $g[1] . ':…:' . end($g);
    return substr($ip, 0, 9) . '…' . substr($ip, -4);   // (an odd shape, such as ::ffff:1.2.3.4 written long)
}
/** The address as a button that narrows the views to it. */
function visits_ip_button($ip) {
    $esc = function ($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); };
    $short = visits_ip_short($ip);
    return '<button type="button" class="linklike vt-ip" data-ip="' . $esc($ip) . '"' . ($short !== (string) $ip ? ' title="' . $esc($ip) . '"' : '') . '>' . $esc($short) . '</button>';
}

/** A link's name as a button that goes to that link on the Shares tab ($bare: just the arrow, for a place that already shows the name). A deleted link has nothing to go to. */
function visits_link_go($id, array $labels, $bare = false) {
    $esc = function ($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); };
    if (!isset($labels[$id]) || $id === PUBLIC_LOG_ID || $id === PRIVATE_LOG_ID || $id === LOCKOUT_LOG_ID) return $bare ? '' : $esc('A deleted link');
    return '<button type="button" class="vt-gl' . ($bare ? ' vt-gla' : '') . '" data-link-go="' . $esc($id) . '" title="Show this link on the Shares tab" aria-label="Show ' . $esc($labels[$id]) . ' on the Shares tab">' . ($bare ? '' : $esc($labels[$id]) . ' ') . '&rarr;</button>';
}

/** The Blocked tries table: who was turned away, from which link, why and what to do about it. */
function visits_blocked_html(array $rows, array $labels) {
    $esc = function ($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); };
    $reasons = ['expired' => ['expired', 'extend it'], 'used_up' => ['already used', 'raise its browser limit, or extend it'], 'paused' => ['paused', 'resume it'], 'revoked' => ['revoked', 'it was ended on purpose'], 'scheduled' => ['not started', 'it opens on its start date'], 'replaced' => ['old address', 'the link has a new address']];
    $out = '<div class="sl-scroll"><table class="sl-table sl-cards vt-table vt-blk"><thead><tr><th scope="col">IP address</th><th scope="col">Where</th><th scope="col">Browser</th><th scope="col">Link</th><th scope="col">First tried</th><th scope="col">Last tried</th><th scope="col">Tries</th></tr></thead><tbody>';
    foreach ($rows as $b) {
        $why = []; $hint = [];
        foreach (array_keys((array) json_decode((string) $b['why'], true)) as $s) { $r = $reasons[$s] ?? [$s, '']; $why[$r[0]] = true; if ($r[1] !== '') $hint[$r[1]] = true; }
        $out .= '<tr class="rj"><td data-label="IP address"><span class="sl-ipt"' . (visits_ip_short($b['ip']) !== (string) $b['ip'] ? ' title="' . $esc($b['ip']) . '"' : '') . '>' . $esc(visits_ip_short($b['ip'])) . '</span></td><td data-label="Where">' . visits_country_html($b['country']) . '</td><td data-label="Browser">' . $esc($b['ua']) . '</td><td data-label="Link">' . visits_link_go($b['src'], $labels) . '</td><td data-label="First tried">' . link_time_html($b['first']) . '</td><td data-label="Last tried">' . link_time_html($b['last']) . '</td><td data-label="Tries" class="sl-why">' . (int) $b['tries'] . ' &middot; ' . $esc(implode(', ', array_keys($why))) . ($hint ? '<span class="sl-via">To let them in: ' . $esc(implode('; ', array_keys($hint))) . '</span>' : '') . '</td></tr>';
    }
    return $out . '</tbody></table></div>';
}

/** One menu of the filter line: a button that opens a list of tick boxes (any number; the first row, "All", is ticked while none of the others is) or of round buttons (one). Both apply as soon as they are touched.
 *  $options: value => [text, text for the button, depth in the tree]. */
function link_pop_html($key, $multi, $allLabel, $noun, $options, $chosen, $default = '', $note = '', $exact = false) {
    $esc = function ($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); };
    $chosen = array_values(array_filter(array_map('strval', $chosen), function ($v) use ($options) { return isset($options[$v]); }));
    $n = count($chosen);
    if ($multi) $label = $n === 0 ? $allLabel : ($n === 1 ? $options[$chosen[0]][1] . ($exact ? ' only' : '') : $n . ' ' . $noun);
    else $label = $options[$chosen[0] ?? $default][1] ?? $allLabel;
    $active = $multi ? $n > 0 : ($chosen && $chosen[0] !== $default);
    $clearTip = $multi ? 'Show all ' . $noun : 'Back to ' . ($options[$default][1] ?? $allLabel);
    $out = '<div class="sl-pop' . ($active ? ' has-x' : '') . '" data-pop="' . $esc($key) . '" data-multi="' . ($multi ? '1' : '0') . '"><button type="button" class="sl-popbtn' . ($active ? ' on' : '') . '" aria-haspopup="true" aria-expanded="false"><span class="sl-poplab">' . $esc($label) . '</span><span class="sl-caret" aria-hidden="true"><i class="tri"></i></span></button>'
         . ($active ? '<button type="button" class="sl-popx" data-popclear="' . $esc($key) . '" aria-label="' . $esc($clearTip) . '" title="' . $esc($clearTip) . '">&times;</button>' : '') . '<div class="sl-popmenu" hidden>';
    if ($multi) $out .= '<label class="sl-popopt sl-popall"><input type="checkbox" data-all value=""' . ($n === 0 ? ' checked' : '') . '><span>' . $esc($allLabel) . '</span></label>';
    foreach ($options as $v => $o) {
        $on = $multi ? in_array((string) $v, $chosen, true) : ((string) ($chosen[0] ?? $default) === (string) $v);
        $depth = min(6, (int) ($o[2] ?? 0));
        $out .= '<label class="sl-popopt' . ($depth > 0 ? ' sl-d' . $depth : '') . '"><input type="' . ($multi ? 'checkbox' : 'radio') . '" name="pop-' . $esc($key) . '" value="' . $esc($v) . '"' . ($on ? ' checked' : '') . '><span>' . $esc($o[0]) . '</span></label>';
    }
    if ($note !== '') $out .= '<p class="sl-popnote">' . $esc($note) . '</p>';
    return $out . '</div></div>';
}

/** Is this folder one of the chosen folders, or inside one? (The front page is only itself.) $exact: only the chosen folders themselves. */
function link_folder_selected($f, $set, $exact) {
    if (isset($set[$f])) return true;
    if ($exact || $f === '') return false;
    for ($d = dirname($f); $d !== '.' && $d !== ''; $d = dirname($d)) if (isset($set[$d])) return true;
    return false;
}

/** A small linked picture of a photo or video: it opens the folder at that photo, as the thumbnails everywhere else in the log do. */
function link_pic_html($rel, $cls = 'sl-tth') {
    $esc = function ($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); };
    return '<a class="' . $cls . '" href="' . admin_find_href($rel) . '" title="' . $esc($rel) . '"><img src="' . $esc(img_url($rel, 'thumb')) . '" alt="" loading="lazy" decoding="async"></a>';
}

/** A folder (or the front page) as a link that opens it in the gallery, in a new tab. */
function visits_folder_link($dir, $rel) {
    $esc = function ($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); };
    $label = $rel === '' ? 'Front page' : link_folder_label($dir, $rel);
    return '<a class="vt-ci" href="' . ($rel === '' ? '?' : '?folder=' . $esc(rawurlencode($rel))) . '" target="_blank" rel="noopener" title="Open it in the gallery"><b>' . $esc($label) . '</b></a>';
}

/** Where a visit came in (the public address's records): a folder or the front page, or an Only me photo opened by its own address, each a link to it. */
function visits_entry_html($dir, $a) {
    if (!is_array($a) || !is_string($a['f'] ?? null)) return '<span class="muted">—</span>';
    $esc = function ($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); };
    if (!empty($a['u'])) return '<a class="vt-ci" href="' . admin_find_href($a['f']) . '" target="_blank" rel="noopener" title="Open it in the gallery"><span class="sl-lock" title="Only me">' . ui_icon('lock') . '</span> Only me photo <b>' . $esc(basename($a['f'])) . '</b></a>';
    return visits_folder_link($dir, $a['f']);
}

/** The country as a button that picks it in the All menu above (the name is its tooltip). */
function visits_country_html($cc) {
    if ($cc === '') return '<span class="muted">—</span>';
    $esc = function ($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); };
    return '<button type="button" class="vt-cc" data-cc="' . $esc($cc) . '" title="' . $esc(visit_country_name($cc)) . '">' . $esc($cc) . '</button>';
}

/** The old addresses a link's visitors came in on, for the links that have had more than one: [src => [vid => "name, name"]]. */
function visits_via_map($db, array $srcs, array $labels) {
    $out = [];
    if (!$srcs) return $out;
    foreach (visits_query($db, 'SELECT src, vid, name FROM notes WHERE kind = \'via\' AND src IN (' . implode(',', array_fill(0, count($srcs), '?')) . ')', array_values($srcs))->fetchAll() as $r) {
        $out[$r['src']][$r['vid']][] = link_address_label($r['name'], link_address_is_custom($r['name']));
    }
    return $out;
}

/** Which of a link's addresses a visitor came in on: the old addresses their notes name; else, for someone first seen after the link got a second address, the present one; else ''. Only for links that have had a second address. */
function visits_via_text($l, $names, $anyVia, $first) {
    if (!is_array($l) || (empty($l['aliases']) && !$anyVia)) return '';
    $text = $names ? implode(', ', array_unique($names)) : '';
    if ($text === '' && ($since = (int) ($l['aliasSince'] ?? 0)) > 0 && (int) $first > $since) $text = link_address_label($l['token'], !empty($l['custom']));
    return $text;
}

/** The part of the Visitors tab that changes with the choices: the table (or grid, or timeline) of one view for the visitors the choices leave. Wrapped in a div that says how many visitors match. */
function render_visits_fragment($tab, array $f, $dir, $files) {
    $esc = function ($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); };
    $db = is_file(visitlog_path()) && visitlog_ready() ? visitlog_db() : null;
    $none = function ($text) { return '<div class="vt-frag" data-match="0" data-all="0"><p class="muted sl-none">' . $text . '</p></div>'; };
    if ($db === null) return $none('The visitor log isn\'t available: ' . $esc(visitlog_check()[1]));
    if ($f['blocked']) {   // "Blocked" is ticked under Sources: the turned-away tries (of the links ticked beside it, else of every link), in place of the visitors
        if ($tab !== 'visitors') return $none('Blocked tries are listed on the Visitors view. <button type="button" class="linklike" data-vt="blockedview">Show them</button> &middot; <button type="button" class="linklike" data-vt="unblock">Untick Blocked</button>');
        $labelsB = visits_source_labels();
        [$brows, $bmatch] = visits_load_blocked($db, $f, 300);
        [$none0, $ball] = visits_load_blocked($db, ['src' => [], 'cc' => [], 'q' => '', 'blocked' => true], 0);
        $wrapB = function ($html) use ($bmatch, $ball) { return '<div class="vt-frag" data-match="' . $bmatch . '" data-all="' . $ball . '">' . $html . '</div>'; };
        if ($ball === 0) return $wrapB('<p class="muted sl-none">Nobody has been turned away yet. When someone tries a link that has ended, been used up, paused or replaced, they are listed here.</p>');
        if ($bmatch === 0) return $wrapB('<p class="muted sl-none">No blocked tries match. <button type="button" class="linklike" data-vt="clear">Clear the choices</button></p>');
        return $wrapB('<div class="sl-sub2 warn">Blocked tries &middot; ' . $bmatch . ' address' . ($bmatch === 1 ? '' : 'es') . '</div>' . visits_blocked_html($brows, $labelsB) . ($bmatch > count($brows) ? '<p class="muted">Showing the latest ' . count($brows) . ' of ' . number_format($bmatch) . '. Narrow it with the choices above.</p>' : '') . '<p class="note">A try is someone using a link that wasn\'t open for them. Press a link\'s name to go to it on the Shares tab, where you can extend, resume or replace it.</p>');
    }
    $all = (int) visits_query($db, 'SELECT COUNT(*) FROM visitors')->fetchColumn();
    $wantLock = $f['src'] === [LOCKOUT_LOG_ID];
    [$w0, $p0] = visits_where($f, 'v');
    $match = (int) visits_query($db, 'SELECT COUNT(*) FROM visitors v' . $w0, $p0)->fetchColumn();
    $wrap = function ($html) use ($match, $all) { return '<div class="vt-frag" data-match="' . $match . '" data-all="' . $all . '">' . $html . '</div>'; };
    if ($all === 0) return $wrap('<p class="muted sl-none">' . ($wantLock ? 'No lockouts have been logged.' : 'Nobody has been logged yet.') . '</p>');
    if ($match === 0) return $wrap('<p class="muted sl-none">Nobody matches. <button type="button" class="linklike" data-vt="clear">Clear the choices</button></p>');
    $labels = visits_source_labels();
    $links = (array) (links_read()['links'] ?? []);

    if ($tab === 'visitors') {
        [$rows, $total] = visits_load_visitors($db, $f, 300);
        $linkSrcs = []; foreach ($rows as $r) if ($r['src'] !== PUBLIC_LOG_ID && $r['src'] !== PRIVATE_LOG_ID && $r['src'] !== LOCKOUT_LOG_ID) $linkSrcs[$r['src']] = true;
        $via = visits_via_map($db, array_keys($linkSrcs), $labels);
        $out = '<div class="sl-scroll"><table class="sl-table sl-cards vt-table"><thead><tr><th scope="col">IP address</th><th scope="col">Where</th><th scope="col">Browser</th><th scope="col">Came in at</th><th scope="col">First seen</th><th scope="col">Last seen</th><th scope="col">Visits</th><th scope="col">Seen</th><th scope="col">Opened</th></tr></thead><tbody>';
        foreach ($rows as $r) {
            $pub = $r['src'] === PUBLIC_LOG_ID; $priv = $r['src'] === PRIVATE_LOG_ID; $lock = $r['src'] === LOCKOUT_LOG_ID; $l = $links[$r['src']] ?? null;
            if ($lock) $came = '<button type="button" class="vt-src" data-src="lockouts" title="Show only the lockouts">Locked out: ' . $esc(lockout_kind_names()[(string) $r['entry_h']] ?? 'sign-in') . (((int) $r['opens']) > 1 ? ' &times;' . (int) $r['opens'] : '') . '</button>';
            elseif ($priv) $came = '<button type="button" class="vt-src" data-src="private" title="Show only the visitors who came in with the private-view password">Private view</button>';
            elseif ($pub) $came = visits_entry_html($dir, $r['entry_f'] !== null ? ['f' => $r['entry_f'], 'h' => $r['entry_h']] + ($r['entry_u'] ? ['u' => 1] : []) : null);
            else {
                $viaText = visits_via_text($l, $via[$r['src']][$r['vid']] ?? null, !empty($via[$r['src']]), $r['first']);
                $srcBtn = '<button type="button" class="vt-src" data-src="' . $esc($r['src']) . '" title="Show only visitors who came in on this link">' . $esc($labels[$r['src']] ?? 'A deleted link') . '</button>'; $srcGo = visits_link_go($r['src'], $labels, true);
                $came = ($srcGo !== '' ? '<span class="vt-pillgo">' . $srcBtn . $srcGo . '</span>' : $srcBtn) . ($viaText !== '' ? '<span class="sl-via">via: ' . $esc($viaText) . '</span>' : '');
            }
            $out .= '<tr><td data-label="IP address">' . visits_ip_button($r['ip']) . '</td><td data-label="Where">' . visits_country_html($r['country']) . '</td><td data-label="Browser">' . $esc($r['ua']) . '</td><td data-label="Came in at">' . $came . '</td><td data-label="First seen">' . link_time_html($r['first']) . '</td><td data-label="Last seen">' . link_time_html($r['last']) . '</td><td data-label="Visits">' . ($lock ? '—' : (int) $r['opens']) . '</td><td data-label="Seen">' . ($lock ? '—' : ((int) $r['seen'] > 0 ? (int) $r['seen'] : '<span class="muted" title="Nothing counted: the log counts what came on screen from the update on">–</span>')) . '</td><td data-label="Opened">' . ($lock ? '—' : '<button type="button" class="linklike vt-viewed" data-ip="' . $esc($r['ip']) . '" data-go="media" title="Photos, videos and folders they opened: press to see what">' . (int) $r['views'] . ' opened &rsaquo;</button><a href="#" class="vt-rep" data-export="report" data-ip="' . $esc($r['ip']) . '" title="Everything this address did, in one CSV: who, what they looked at, and the timeline">report &darr;</a>') . '</td></tr>';
        }
        $out .= '</tbody></table></div>';
        if ($total > count($rows)) $out .= '<p class="muted">Showing the latest ' . count($rows) . ' of ' . number_format($total) . '. Narrow it with the choices above, or export the rest.</p>';
        $folded = 0;
        if (!$f['cc'] && $f['q'] === '') foreach ($f['src'] ?: array_keys($labels) as $s) $folded += visitlog_folded($db, $s);
        if ($folded > 0) $out .= '<p class="muted">+ ' . number_format($folded) . ' earlier visitor' . ($folded === 1 ? '' : 's') . ' (trimmed out of the list; their opens and views were counted before).</p>';
        [$brows, $bmatch] = visits_load_blocked($db, $f, 100);
        if ($brows) $out .= '<div class="sl-sub2 warn">Blocked tries &middot; ' . count($brows) . ' address' . (count($brows) === 1 ? '' : 'es') . '</div>' . visits_blocked_html($brows, $labels);
        return $wrap($out . '<details class="fold sl-howto"><summary>How to read this</summary><p class="note">An IP address is a device on a network, not a person: a phone moving from wifi to cellular looks like two. On the public address a visit is a visitor arriving, or coming back after half an hour; on a link, opens count the &ldquo;Open the gallery&rdquo; presses. Views count photos and folder pages looked at afterwards. Someone who used the public address and a link is in the list once for each.</p></details>');
    }

    $m = visits_load_media($db, $f); $opens = visits_load_folder_opens($db, $f);

    if ($tab === 'folders') {
        $fo = visits_folder_stats($m, $opens);
        if (!$fo) return $wrap('<p class="muted sl-none">Nothing has been looked at yet.</p>');
        $out = '<div class="sl-scroll"><table class="sl-table"><thead><tr><th scope="col">Folder</th><th scope="col">Opens</th><th scope="col">Media seen</th><th scope="col">Opened</th><th scope="col">Downloaded</th><th scope="col">First seen</th><th scope="col">Last activity</th></tr></thead><tbody>';
        foreach ($fo as $rel => $x) {
            $rel = (string) $rel; $priv = $rel !== '' && folder_is_private($dir, $rel);
            $go = function ($n, $what, $text) use ($esc, $rel) { return $n > 0 ? '<button type="button" class="linklike sl-num" data-media="' . $what . '" data-folder="' . $esc($rel === '' ? '/' : $rel) . '">' . $esc($text) . '</button>' : '—'; };
            $out .= '<tr><td>' . ($priv ? '<span class="sl-lock" title="Private folder">' . ui_icon('lock') . '</span> ' : '') . $esc($rel === '' ? 'Front page' : link_folder_label($dir, $rel)) . '</td><td>' . ($x['opens'] ?: '—') . '</td><td>' . $go($x['seen'], 'viewed', $x['seen'] . ' of ' . link_folder_total($files, $rel)) . '</td><td>' . $go($x['opened'], 'opened', $x['opened']) . '</td><td>' . $go($x['down'], 'downloaded', $x['down']) . '</td><td>' . ($x['first'] ? link_time_html($x['first']) : '—') . '</td><td>' . ($x['last'] ? link_time_html($x['last']) : '—') . '</td></tr>';
        }
        return $wrap($out . '</tbody></table></div><details class="fold sl-howto"><summary>How to read this</summary><p class="note">&ldquo;Opens&rdquo; is how many times the folder&rsquo;s page was opened. &ldquo;Media seen&rdquo; is photos and videos that were on their screen, even as a thumbnail; &ldquo;Opened&rdquo; is the ones shown large in the viewer or played; &ldquo;Downloaded&rdquo; is the ones whose original was downloaded. A lock marks a private folder. Press a number to see those photos and videos.</p></details>');
    }

    if ($tab === 'media') {
        $dirs = []; foreach (array_keys($m) as $rel) $dirs[link_item_folder($rel)] = true; foreach (array_keys($opens) as $d) $dirs[(string) $d] = true;
        $opts = [];
        if (isset($dirs[''])) $opts['/'] = ['Front page', 'Front page', 0];   // (the front page first, then the folders as a tree in the gallery's own order)
        $nested = false;
        foreach (folder_tree_rows($dir, array_values(array_filter(array_map('strval', array_keys($dirs)), function ($d) { return $d !== ''; }))) as $r) { $opts[$r['p']] = [$r['n'], link_folder_label($dir, $r['p']), $r['d']]; if ($r['d'] > 0) $nested = true; }
        $what = [];
        foreach (visits_media_choices() as $k => $t) $what[$k] = [$t, $t, 0];
        $bar = '<div class="sl-filterbar">' . link_pop_html('folders', true, 'All folders', 'folders', $opts, array_map(function ($x) { return $x === '' ? '/' : $x; }, $f['folders']), '', $nested ? 'A folder includes the folders inside it.' : '', $f['exact']) . link_pop_html('what', false, 'Most viewed', '', $what, [$f['what']], 'viewed') . '</div>';
        $kept = $m;
        $m = visits_media_pick($dir, $m, $f);
        if (!$m) return $wrap($bar . '<p class="muted sl-none">' . ($kept ? 'No photo or video matches that.' : 'Nothing has been looked at yet.') . '</p>');
        $shown = $f['all'] ? $m : array_slice($m, 0, 60, true);
        $inAll = items_get_all_for_files($dir, array_keys($shown));
        $out = '<div class="sl-grid">';
        foreach ($shown as $rel => $a) {
            $priv = file_is_hidden($dir, $rel, $inAll);
            $badge = ($a['pn'] > 0 ? 'played ×' . $a['pn'] : ($a['on'] > 0 ? '×' . $a['on'] : ($a['sn'] > 0 ? 'seen ×' . $a['sn'] : 'seen'))) . ($a['dn'] > 0 ? ' · downloaded' : '');
            $tip = $rel . "\n" . implode(', ', array_filter([$a['sn'] > 0 ? 'on screen ' . $a['sn'] . ($a['sn'] === 1 ? ' time' : ' times') : '', $a['on'] > 0 ? 'opened ' . $a['on'] . ($a['on'] === 1 ? ' time' : ' times') : '', $a['pn'] > 0 ? 'played ' . $a['pn'] . ($a['pn'] === 1 ? ' time' : ' times') : '', $a['dn'] > 0 ? 'downloaded ' . $a['dn'] . ($a['dn'] === 1 ? ' time' : ' times') : '']));
            $out .= '<a class="sl-th" href="' . admin_find_href($rel) . '" title="' . $esc(rtrim($tip)) . '"><img src="' . $esc(img_url($rel, 'thumb')) . '" alt="" loading="lazy" decoding="async"><span class="sl-badge">' . $esc($badge) . '</span>' . ($priv ? '<span class="sl-lk">' . ui_icon('lock') . '</span>' : '') . '</a>';
        }
        $out .= '</div>';
        if (!$f['all'] && count($m) > 60) $out .= '<button type="button" class="secondary sl-more" data-more>Show all ' . count($m) . '</button>';
        return $wrap($bar . $out . '<p class="note">Showing ' . count($shown) . ' of ' . count($m) . ' photos and videos that were on their screen. A lock marks a private one; the badge is how many times it was opened, or &ldquo;seen&rdquo; with how many times it came on screen (counted from 2.6.6 on) when it was never opened; hover for all the counts. Press one to open it in the gallery.</p>');
    }

    // timeline
    [$events, $evTotal] = visits_load_events($db, $f, 300);
    if (!$events) return $wrap('<p class="muted sl-none">Nothing to show yet.</p>');
    $out = '<div class="sl-timeline">';
    foreach ($events as $e) {
        $k = $e['k']; $pic = '';
        $when = (int) $e['t1'] !== (int) $e['t'] ? link_time_html($e['t']) . ' – ' . link_time_html($e['t1']) : link_time_html($e['t']);
        if ($k === 'scroll') {
            $text = 'Scrolled through <b>' . $esc(($e['d'] ?? '') === '' ? 'the front page' : link_folder_label($dir, $e['d'])) . '</b> &middot; saw ' . (int) $e['n'] . ' photo' . ((int) $e['n'] === 1 ? '' : 's');
            $thumbs = ''; foreach ($e['s'] as $s) $thumbs .= link_pic_html($s);
            $more = (int) $e['n'] - count($e['s']);
            if ($thumbs !== '') $text .= '<div class="sl-strip">' . $thumbs . ($more > 0 ? '<span class="sl-more-n">+' . $more . ' more</span>' : '') . '</div>';
        }
        elseif ($k === 'opened' || $k === 'played' || $k === 'saved') {
            $verb = ['opened' => 'Opened', 'played' => 'Played', 'saved' => 'Downloaded the original of'][$k];
            $text = $verb . ' <b>' . $esc(basename((string) $e['f'])) . '</b>' . (file_is_unlisted($dir, (string) $e['f']) ? ' <span class="sl-lock" title="Only me">' . ui_icon('lock') . ' Only me</span>' : '') . ($k === 'opened' ? '<div class="muted">' . $esc(link_folder_label($dir, link_item_folder((string) $e['f']))) . '</div>' : '');
            $pic = link_pic_html((string) $e['f']);
        }
        elseif ($k === 'arrive') $text = 'Arrived at ' . visits_entry_html($dir, ['f' => (string) $e['f'], 'h' => $e['h']] + ($e['u'] ? ['u' => 1] : [])) . '<div class="muted">' . $esc(['typed' => 'an address typed or pasted, or a bookmark or app', 'link' => 'a link on another site', 'other' => 'a way the browser did not say'][$e['h']] ?? '') . '</div>';
        elseif ($k === 'folder') $text = 'Opened the folder <b>' . $esc(($e['f'] ?? '') === '' ? 'front page' : link_folder_label($dir, (string) $e['f'])) . '</b>';
        elseif ($k === 'zip') $text = 'Downloaded a ZIP of <b>' . $esc(($e['f'] ?? '') === '' ? 'the gallery' : link_folder_label($dir, (string) $e['f'])) . '</b> (' . (int) ($e['n'] ?? 0) . ' files)';
        elseif ($k === 'link') $text = ($e['_src'] === PUBLIC_LOG_ID || $e['_src'] === PRIVATE_LOG_ID) ? 'Visited the gallery' : 'Opened the link';
        elseif ($k === 'lockout') $text = ['signin' => 'Locked out of signing in: too many wrong access codes', 'setup' => 'Locked out of setting up: too many wrong setup codes', 'addr' => 'Locked out: too many addresses that did not work'][(string) $e['d']] ?? 'Locked out';
        else continue;
        $who = visits_ip_button($e['_ip']) . ' &middot; ' . ($e['_src'] === LOCKOUT_LOG_ID ? 'paused for a minute' : ($e['_src'] === PUBLIC_LOG_ID ? 'public address' : ($e['_src'] === PRIVATE_LOG_ID ? 'private view' : 'via ' . (isset($labels[$e['_src']]) ? visits_link_go($e['_src'], $labels) : 'a deleted link'))));
        $out .= '<div class="sl-ev"><span class="sl-evt">' . $when . '</span><div class="' . ($pic !== '' ? 'sl-evpic' : 'sl-evbody') . '">' . $pic . '<div>' . $text . '<div class="muted sl-evl">' . $who . '</div></div></div></div>';
    }
    $out .= '</div>' . ($evTotal > count($events) ? '<p class="note">Showing the latest ' . count($events) . ' of ' . number_format($evTotal) . ' lines. Narrow it with the choices above, or export the whole timeline.</p>' : '');
    return $wrap($out . '<details class="fold sl-howto"><summary>How to read this</summary><p class="note">Scrolling is one line per stretch. Opened, played and downloaded items get their own line. The Folders and Media views keep their own, exact tallies.</p></details>');
}

/** Is there anything for the Visitors tab to show? The log is usable here and share links or the public log are on, or something was logged before. */
function visits_tab_wanted() {
    static $w = null;
    if ($w !== null) return $w;
    if (!visitlog_driver_ok()) return $w = false;
    if (!ENABLE_SHARE_LINKS && !LOG_PUBLIC_VISITS && (!is_file(visitlog_path()) || visitlog_visitor_count() === 0)) return $w = false;
    return $w = visitlog_ready();
}

/** The Visitors tab: who opened the gallery without a link and who used each share link. The pills, search and views are the page's own; the table under them is a fragment (render_visits_fragment) fetched as they change. */
/** What the top of the Visitors panel shows besides its table: whether the log is usable, the numbers behind the pills (info), the summary line (HTML), the
 *  share links and how many public visitors there are. The panel draws from it, and asks for it again (as JSON, ?admin&visits=1&tab=info) when the window comes back. */
function visits_panel_data() {
    $esc = function ($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); };
    $ok = visitlog_usable();
    if ($ok) visitlog_tx(function ($db) { visitlog_retention($db, time()); });
    $db = $ok ? visitlog_db() : null;
    $labels = visits_source_labels();
    $links = [];
    foreach ((array) (links_read()['links'] ?? []) as $l) if (is_array($l) && isset($l['id'], $l['label']) && !link_is_public_log($l)) $links[] = $l;
    $bySrc = []; $countries = []; $total = 0; $lockN = 0; $lockTrips = 0; $blockedBy = [];
    if ($db !== null) {
        foreach (visits_query($db, 'SELECT src, COUNT(*) AS c FROM blocked WHERE src NOT IN (?, ?) GROUP BY src', [PUBLIC_LOG_ID, LOCKOUT_LOG_ID])->fetchAll() as $r) $blockedBy[$r['src']] = (int) $r['c'];
        foreach (visits_query($db, 'SELECT src, COUNT(*) AS c, SUM(opens) AS o FROM visitors GROUP BY src')->fetchAll() as $r) {
            if ($r['src'] === LOCKOUT_LOG_ID) { $lockN = (int) $r['c']; $lockTrips = (int) $r['o']; }
            $bySrc[$r['src']] = (int) $r['c']; $total += (int) $r['c'];
        }
        foreach (visits_query($db, 'SELECT country, COUNT(*) AS c FROM visitors WHERE country <> \'\' GROUP BY country ORDER BY c DESC, country')->fetchAll() as $r) $countries[] = ['c' => $r['country'], 'name' => visit_country_name($r['country']), 'n' => (int) $r['c']];
    }
    $pubN = (int) ($bySrc[PUBLIC_LOG_ID] ?? 0); $privN = (int) ($bySrc[PRIVATE_LOG_ID] ?? 0); $linkN = $total - $pubN - $privN - $lockN;
    $info = ['total' => $total, 'pub' => $pubN, 'priv' => $privN, 'lock' => $lockN, 'blocked' => array_sum($blockedBy), 'links' => array_map(function ($l) use ($bySrc, $blockedBy) { return ['id' => $l['id'], 'name' => $l['label'], 'n' => (int) ($bySrc[$l['id']] ?? 0), 'b' => (int) ($blockedBy[$l['id']] ?? 0)]; }, $links), 'countries' => $countries];
    $plural = function ($n, $one, $many) { return number_format($n) . ' ' . ($n === 1 ? $one : $many); };
    $span = LOG_KEEP_DAYS > 0 ? 'in the last ' . ($plural(LOG_KEEP_DAYS, 'day', 'days')) : 'so far';
    $summary = $plural($pubN, 'public visitor', 'public visitors') . ($privN > 0 ? ', ' . $plural($privN, 'visitor', 'visitors') . ' with the private-view password' : '') . ' and ' . $plural($linkN, 'visitor', 'visitors') . ' on share links ' . $span . ' &middot; ' . $plural(count($links), 'share', 'shares') . ($lockTrips > 0 ? ' &middot; ' . $plural($lockTrips, 'lockout', 'lockouts') : '');
    $info['unseen'] = $ok ? lockout_unseen_count() : 0;   // (lockouts since the tab was last opened: what the sidebar's red number counts)
    return ['ok' => $ok, 'info' => $info, 'summary' => $summary, 'links' => $links, 'pubN' => $pubN];
}

/** The Trim dialog's choice of which records: all, the public address, the lockouts, each link. */
function visits_trim_options(array $links) {
    $esc = function ($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); };
    $h = '<option value="all">All of them</option><option value="' . $esc(PUBLIC_LOG_ID) . '">The public address</option><option value="' . $esc(PRIVATE_LOG_ID) . '">The private view</option><option value="' . $esc(LOCKOUT_LOG_ID) . '">The lockouts</option>';
    foreach ($links as $l) $h .= '<option value="' . $esc($l['id']) . '">' . $esc($l['label']) . '</option>';
    return $h;
}

function render_admin_visits_panel($csrfToken, $dir, $files) {
    $esc = function ($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); };
    $d = visits_panel_data();
    $ok = $d['ok']; $info = $d['info']; $summary = $d['summary']; $links = $d['links']; $pubN = $d['pubN'];
    $csrf = $esc($csrfToken);
?>
    <section class="panel vt" id="vt-root" data-csrf="<?= $csrf ?>" data-info="<?= $esc(json_encode($info, JSON_HEX_TAG | JSON_HEX_AMP)) ?>">
      <h2 class="section-title">Visitors</h2>
      <?php if (!$ok): ?>
        <div class="sl-off">The visitor log isn't available here. <?= $esc(visitlog_check()[1]) ?></div>
      <?php else: ?>
      <?php if (($proxyHint = client_ip_proxy_hint()) !== ''): ?>
        <div class="sl-warn"><?= ui_icon('warn') ?><div><strong>Visitors may all look like one address.</strong> <?= $esc($proxyHint) ?> It is the proxy setting in Settings (<em>Where visitors' IP addresses come from</em>).</div></div>
      <?php endif; ?>
      <?php if (!LOG_PUBLIC_VISITS): ?>
        <p class="muted vt-off">Logging visitors to the public address is off<?= $pubN > 0 ? ' (what was logged stays here until you trim it)' : '' ?>. <a href="#site" onclick="return adminGoTo('site', 'setting-LOG_PUBLIC_VISITS');">Turn it on in Settings</a>.</p>
      <?php endif; ?>
      <p class="muted vt-sum"><?= $summary ?></p>
      <div class="vt-top">
        <div class="vt-pills">
          <span class="vt-pw"><button type="button" class="vt-chip" data-pill="cc" aria-haspopup="true" aria-expanded="false"><span class="vt-l">All</span> <i class="tri" aria-hidden="true"></i> <em></em></button><button type="button" class="vt-pillx" data-vt="clearpill" data-for="cc" aria-label="Show all countries" title="Show all countries" hidden>&times;</button></span>
          <span class="vt-pw"><button type="button" class="vt-chip" data-pill="src" aria-haspopup="true" aria-expanded="false"><span class="vt-l">Sources</span> <i class="tri" aria-hidden="true"></i> <em></em></button><button type="button" class="vt-pillx" data-vt="clearpill" data-for="src" aria-label="Show all sources" title="Show all sources" hidden>&times;</button></span>
        </div>
        <div class="vt-sw"><input type="search" class="vt-search" placeholder="Find a visitor" aria-label="Find a visitor" autocomplete="off" spellcheck="false" enterkeyhint="search"><button type="button" class="vt-sx" data-vt="clearq" aria-label="Clear the search" title="Clear the search" hidden>&times;</button></div>
        <div class="vt-menuwrap">
          <button type="button" class="vt-ic" data-vt="menu" title="Export or trim the log" aria-label="Export or trim the log" aria-haspopup="true" aria-expanded="false"><?= ui_icon('download') ?></button>
          <div class="vt-menu" hidden>
            <a href="#" data-export="view" class="vt-thisview"><span class="vt-vn">This view</span><small>What this tab shows now, with all your choices applied</small></a>
            <span class="vt-menu-sep" role="separator"></span>
            <a href="#" data-export="visitors">Visitors<small>One line per IP: opens, first and last seen</small></a>
            <a href="#" data-export="items">What they looked at<small>One line per item: seen, opened, played, downloaded</small></a>
            <a href="#" data-export="blocked">Blocked tries<small>One line per address turned away: link, why, how many times</small></a>
            <a href="#" data-export="events">Everything, in order<small>The timeline, one line per happening</small></a>
            <a href="#" data-export="report" class="vt-repmenu" hidden>This visitor's report<small>Everything this address did, all links together: who, what they looked at, the timeline</small></a>
            <button type="button" data-vt="trim">Trim the log&hellip;</button>
            <span class="sl-menu-note">Every CSV but the report follows the choices above (countries, sources, search); all of them hold IP addresses and go to your downloads.</span>
          </div>
        </div>
      </div>
      <div class="sl-segbar vt-views" role="group" aria-label="Part of the log"><button type="button" class="sl-segbtn on" data-view="visitors">Visitors</button><button type="button" class="sl-segbtn" data-view="folders">Folders</button><button type="button" class="sl-segbtn" data-view="media">Media</button><button type="button" class="sl-segbtn" data-view="timeline">Timeline</button></div>
      <div class="vt-note" role="status"></div>
      <div class="vt-body"><?= render_visits_fragment('visitors', visits_filters(), $dir, $files) ?></div>
      <div class="admin-modal" id="vt-modal" role="dialog" aria-modal="true" aria-labelledby="vt-modal-title" hidden>
        <div class="admin-modal-card">
          <h3 id="vt-modal-title">Trim the log</h3>
          <div class="sl-modal-body">
            <div class="sl-f"><span class="sl-k">Which records</span><select id="vt-trim-src" aria-label="Which records"><?= visits_trim_options($links) ?></select></div>
            <div class="sl-f"><span class="sl-k">Remove what is older than</span><select id="vt-trim-age" aria-label="Remove what is older than"><option value="7">7 days</option><option value="30" selected>30 days</option><option value="90">90 days</option><option value="pick">A date&hellip;</option></select> <input type="date" id="vt-trim-date" aria-label="Remove what is older than this date" hidden></div>
            <p class="hint" id="vt-trim-out" role="status">Counting&hellip;</p>
            <p class="hint">Opens, views and the number of visitors stay. To keep the lines themselves, download them first: <a id="vt-trim-dl-events" href="#">the timeline</a> &middot; <a id="vt-trim-dl-items" href="#">what they looked at</a> &middot; <a id="vt-trim-dl-visitors" href="#">visitors</a> (CSV, with IP addresses).</p>
          </div>
          <div class="pm-btns"><button type="button" class="secondary" data-vt-modal="cancel">Cancel</button><button type="button" class="sl-danger-btn" data-vt-modal="ok">Trim</button></div>
        </div>
      </div>
      <div class="pv-toast" id="vt-toast" role="status" aria-live="polite" hidden></div>
      <?php endif; ?>
    </section>
<?php
}

/** The Trim the log dialog's request: what is older than a number of days or a date goes from one source's records or from all of them; apply=1 does it, otherwise it only counts. Answers JSON. */
function visits_trim_action() {
    $now = time();
    $bad = function ($text) { admin_json_exit(['ok' => false, 'text' => $text]); };
    if (!visitlog_usable()) $bad('The visitor log isn\'t available here: ' . visitlog_check()[1]);
    $id = (string) ($_POST['id'] ?? 'all');
    if ($id !== 'all' && !preg_match('/^[0-9a-f]{10}$/', $id)) $bad('Unknown source.');
    $before = (int) ($_POST['before'] ?? 0); $days = (int) ($_POST['days'] ?? 0);
    $cutoff = $before > 0 ? $before : $now - $days * 86400;
    if (($before <= 0 && $days <= 0) || $cutoff > $now) $bad('Pick how old a line has to be to go: a number of days, or a date in the past.');
    $apply = ($_POST['apply'] ?? '') === '1';
    $tot = link_log_trim($id === 'all' ? null : $id, $cutoff, $apply);
    $lines = $tot['events'] + $tot['items'] + $tot['folders'] + $tot['blocked'];
    $what = number_format($tot['events']) . ' line' . ($tot['events'] === 1 ? '' : 's') . ' of the timeline, ' . number_format($tot['visitors']) . ' visitor' . ($tot['visitors'] === 1 ? '' : 's') . ' and ' . number_format($tot['items'] + $tot['folders']) . ' record' . ($tot['items'] + $tot['folders'] === 1 ? '' : 's') . ' of what was looked at' . ($tot['blocked'] ? ', and ' . number_format($tot['blocked']) . ' turned-away ' . ($tot['blocked'] === 1 ? 'try' : 'tries') : '');
    $none = $lines + $tot['visitors'] === 0;
    admin_json_exit(['ok' => true, 'applied' => $apply, 'counts' => $tot, 'nothing' => $none,
        'text' => $none ? 'Nothing is that old: there is nothing to trim.' : ($apply ? 'Trimmed: ' : 'This would remove ') . $what . '.' . ($apply ? '' : ' Opens, views and the total number of visitors stay.')]);
}

/** The zone a CSV is written in: the one the browser sent (?tz=America/New_York, its own name for it, so each line gets the right daylight-saving hour), else UTC. Returns the DateTimeZone. */
function visits_tz() {
    $n = isset($_GET['tz']) && is_string($_GET['tz']) ? $_GET['tz'] : '';
    if ($n !== '' && strlen($n) <= 64 && preg_match('~^[A-Za-z0-9_+/-]+$~', $n)) { try { return new DateTimeZone($n); } catch (Exception $e) { /* an unknown name: UTC */ } }
    return new DateTimeZone('UTC');
}

/** A writer of times for a CSV: 2026-11-12 21:04:05 in the given zone, or nothing for 0. $firstOffset is set to the UTC offset (UTC-04:00) of the first time written since it was last emptied: the line's own offset, which tells the repeated hour of a daylight-saving change apart. */
function visits_time_writer(DateTimeZone $tz, &$firstOffset = null) {
    return function ($t) use ($tz, &$firstOffset) {
        if (!$t) return '';
        $d = (new DateTime('@' . (int) $t))->setTimezone($tz);
        if ($firstOffset === null) $firstOffset = 'UTC' . $d->format('P');   // (UTC-04:00, not -04:00: a cell that starts with a minus sign is made safe for a spreadsheet by a quote in front of it)
        return $d->format('Y-m-d H:i:s');
    };
}

/** One line of the timeline CSV: [time, source, ip, what, folder, file, count] for an event row (joined to its visitor's ip). $src names a source, $iso writes a time. */
function visits_event_cells(array $e, callable $src, callable $iso) {
    $k = $e['k']; $fl = (string) ($e['f'] ?? $e['d'] ?? '');
    if ($k === 'lockout') return [$iso($e['t']), $src($e['src']), $e['ip'], 'lockout: ' . (lockout_kind_names()[(string) $e['d']] ?? ''), '', '', 1];
    $isDir = $k === 'scroll' || $k === 'folder' || $k === 'zip' || ($k === 'arrive' && !$e['u']);
    return [$iso($e['t']), $src($e['src']), $e['ip'], $k === 'scroll' ? 'seen' : ($k === 'saved' ? 'downloaded' : ($k === 'arrive' ? 'arrived' : $k)), $isDir ? ($k === 'scroll' ? (string) $e['d'] : $fl) : link_item_folder($fl), $isDir ? '' : basename($fl), $e['n'] ?: 1];
}

/** Is this an IP address the Visitors tab could be showing (an IPv4 or IPv6 address, as written in the log)? */
function visits_is_ip($v) { return is_string($v) && $v !== '' && strlen($v) <= 45 && filter_var($v, FILTER_VALIDATE_IP) !== false; }

/** The report for one IP address, as one CSV: who they are (a line per source and browser), what they looked at (a line per file), the folders they opened, and the timeline, oldest first, all sources together. The choices on the tab (sources, countries, search) are not applied: the address is the one choice. Sections are separated by an empty line, each starting with its name. */
function visits_report($ip, $dir) {
    if (!visitlog_usable()) { http_response_code(503); header('Content-Type: text/plain; charset=UTF-8'); echo 'The visitor log isn\'t available here.'; return; }
    $db = visitlog_db();
    $who = visits_is_ip($ip) ? visits_query($db, 'SELECT v.*, ' . visits_seen_sql('v') . ' AS seen FROM visitors v WHERE v.ip = ? ORDER BY v.first', [$ip])->fetchAll() : [];
    if (!$who) { http_response_code(404); header('Content-Type: text/plain; charset=UTF-8'); echo 'Nothing is logged for that address.'; return; }
    $labels = visits_source_labels();
    $src = function ($s) use ($labels) { return $labels[$s] ?? 'A deleted link'; };
    $off = null; $tz = visits_tz(); $tzName = $tz->getName(); $iso = visits_time_writer($tz, $off);
    $slug = trim(substr((string) preg_replace('/[^A-Za-z0-9.]+/', '-', $ip), 0, 45), '-.');
    header('Content-Type: text/csv; charset=UTF-8');
    shell_frame_headers();
    header('Content-Disposition: attachment; filename="visitors-report-' . $slug . '.csv"');
    header('X-Content-Type-Options: nosniff');
    echo "\xEF\xBB\xBF";
    $line = function (array $r) use (&$off) { $off = null; echo implode(',', array_map('link_csv_cell', $r)) . "\r\n"; };
    $lineT = function (array $r) use (&$off) { $r[] = $off ?? ''; $off = null; echo implode(',', array_map('link_csv_cell', $r)) . "\r\n"; };   // (a line with times ends with the UTC offset of its first one)
    $first = $last = 0; $visits = $seen = $opened = 0;
    foreach ($who as $r) { $first = $first ? min($first, (int) $r['first']) : (int) $r['first']; $last = max($last, (int) $r['last']); if ($r['src'] !== LOCKOUT_LOG_ID) { $visits += (int) $r['opens']; $seen += (int) $r['seen']; $opened += (int) $r['views']; } }
    $line(['Visitor report']);
    $line(['IP address', $ip]);
    $line(['Where', ($who[0]['country'] ?? '') === '' ? '' : visit_country_name($who[0]['country']) . ' (' . $who[0]['country'] . ')']);
    $line(['Made', $iso(time()) . ' (every time in this file is ' . ($tzName === 'UTC' ? 'UTC' : $tzName . ', UTC' . (new DateTime('now', $tz))->format('P') . ' now') . ')']);
    $line(['First seen', $iso($first)]);
    $line(['Last seen', $iso($last)]);
    $line(['Visits', $visits]);
    $line(['Seen', $seen ?: '']);
    $line(['Opened', $opened]);
    $line([]);
    $line(['Who: one line per source and browser']);
    $line(['source', 'browser', 'first_seen', 'last_seen', 'visits', 'seen', 'opened', 'came_in_on', 'came_in_at', 'utc_offset']);
    $links = (array) (links_read()['links'] ?? []); $via = [];
    foreach (visits_query($db, 'SELECT n.src, n.vid, n.name FROM notes n JOIN visitors v ON v.src = n.src AND v.vid = n.vid WHERE n.kind = \'via\' AND v.ip = ?', [$ip])->fetchAll() as $n) $via[$n['src']][$n['vid']][] = link_address_label($n['name'], link_address_is_custom($n['name']));
    foreach ($who as $r)
        $lineT([$src($r['src']), $r['ua'], $iso($r['first']), $iso($r['last']), $r['opens'], (int) $r['seen'] ?: '', $r['views'], visits_via_text($links[$r['src']] ?? null, $via[$r['src']][$r['vid']] ?? null, !empty($via[$r['src']]), $r['first']),
               $r['entry_f'] === null ? '' : ($r['entry_u'] ? 'Only me photo ' . basename((string) $r['entry_f']) : ($r['entry_f'] === '' ? 'Front page' : $r['entry_f']))]);
    $line([]);
    $line(['What they looked at: one line per photo or video']);
    $line(['source', 'folder', 'file', 'first_seen', 'seen', 'opened', 'played', 'downloaded', 'last_activity', 'utc_offset']);
    foreach (visits_query($db, 'SELECT i.* FROM items i JOIN visitors v ON v.src = i.src AND v.vid = i.vid WHERE v.ip = ? ORDER BY i.src, i.item', [$ip]) as $r)
        $lineT([$src($r['src']), link_item_folder($r['item']), basename($r['item']), $iso($r['sf']), (int) $r['sn'] ?: '', (int) $r['opn'], (int) $r['pln'], (int) $r['dwn'], $iso(max((int) $r['sl'], (int) $r['opl'], (int) $r['pll'], (int) $r['dwl']))]);
    $line([]);
    $line(['Folders they opened']);
    $line(['source', 'folder', 'opens', 'first_opened', 'last_opened', 'utc_offset']);
    foreach (visits_query($db, 'SELECT o.* FROM folders o JOIN visitors v ON v.src = o.src AND v.vid = o.vid WHERE v.ip = ? ORDER BY o.src, o.folder', [$ip]) as $r)
        $lineT([$src($r['src']), $r['folder'] === '' ? 'Front page' : $r['folder'], $r['n'], $iso($r['first']), $iso($r['last'])]);
    $line([]);
    $line(['Timeline: everything in order']);
    $line(['time', 'source', 'what', 'folder', 'file', 'count', 'utc_offset']);
    foreach (visits_query($db, 'SELECT e.*, v.ip FROM events e JOIN visitors v ON v.src = e.src AND v.vid = e.vid WHERE v.ip = ? ORDER BY e.t, e.id', [$ip]) as $e) {
        $c = visits_event_cells($e, $src, $iso); unset($c[2]);   // (the address is at the top of the file)
        $lineT(array_values($c));
    }
}

/** CSV of the visitor log: what=visitors | items | events, for the sources, countries and search the Visitors tab has chosen. */
function visits_export($what, array $f, $dir, $tab = '') {
    if (!visitlog_usable()) { http_response_code(503); header('Content-Type: text/plain; charset=UTF-8'); echo 'The visitor log isn\'t available here.'; return; }
    $db = visitlog_db();
    $name = '';
    if ($what === 'view') {   // "This view": what the tab being looked at shows, with every choice on it (the pills, the search, and the Media view's folders and kind)
        $tab = in_array($tab, ['visitors', 'folders', 'media', 'timeline'], true) ? $tab : 'visitors';
        $what = ['visitors' => $f['blocked'] ? 'blocked' : 'visitors', 'folders' => 'folders', 'media' => 'media', 'timeline' => 'events'][$tab];
        $name = $what === 'blocked' ? 'blocked' : $tab . ($tab === 'media' && $f['what'] !== 'viewed' ? '-' . $f['what'] : '');
    }
    if (!in_array($what, ['visitors', 'items', 'events', 'blocked', 'folders', 'media'], true)) $what = 'items';
    if ($name === '') $name = $what;
    $labels = visits_source_labels();
    [$w, $p] = visits_where($f, 'v');
    // (a CSV of the Folders or Media view starts with what it was narrowed to, so the file says what it is once it is renamed or put beside others: every column is the same on each line)
    $ctxHead = ['link', 'country', 'search']; $isCtx = $what === 'folders' || $what === 'media';
    $head = ['visitors' => ['source', 'ip', 'where', 'browser', 'first_seen', 'last_seen', 'visits', 'seen', 'opened', 'came_in_on', 'came_in_at'], 'blocked' => ['source', 'ip', 'where', 'browser', 'first_tried', 'last_tried', 'tries', 'why'], 'items' => ['source', 'ip', 'browser', 'folder', 'file', 'first_seen', 'seen', 'opened', 'played', 'downloaded', 'last_activity'], 'events' => ['time', 'source', 'ip', 'what', 'folder', 'file', 'count'], 'folders' => array_merge($ctxHead, ['folder', 'opens', 'media_seen', 'opened', 'downloaded', 'first_seen', 'last_activity']), 'media' => array_merge($ctxHead, ['folders', 'show', 'folder', 'file', 'first_seen', 'seen', 'opened', 'played', 'downloaded', 'last_activity'])][$what];
    $off = null; $tz = visits_tz(); $tzName = $tz->getName(); $iso = visits_time_writer($tz, $off);
    $head[] = 'time_zone';   // (the zone every time on the line is in: a file says so on each line, as the Folders and Media ones say what they were narrowed to)
    $head[] = 'utc_offset';   // (the offset of the line's first time, such as UTC-04:00 or UTC-05:00: the repeated hour when the clocks go back reads the same twice in the time column)
    header('Content-Type: text/csv; charset=UTF-8');
    shell_frame_headers();   // (a download may sit in this site's own admin frame, as it does on a desktop; no other site may frame it)
    header('Content-Disposition: attachment; filename="visitors-' . $name . visits_scope_slug($f, $labels) . '.csv"');
    header('X-Content-Type-Options: nosniff');
    echo "\xEF\xBB\xBF" . implode(',', array_map('link_csv_cell', $head)) . "\r\n";
    $line = function (array $r) use ($tzName, &$off) { $r[] = $tzName; $r[] = $off ?? ''; $off = null; echo implode(',', array_map('link_csv_cell', $r)) . "\r\n"; };
    $src = function ($s) use ($labels) { return $labels[$s] ?? 'A deleted link'; };
    $ctx = $isCtx ? [$f['src'] ? implode('; ', array_map($src, $f['src'])) : 'all links', $f['cc'] ? implode('; ', $f['cc']) : 'all countries', $f['q']] : [];
    if ($what === 'folders') {
        $m = visits_load_media($db, $f);
        foreach (visits_folder_stats($m, visits_load_folder_opens($db, $f)) as $rel => $x) {
            $rel = (string) $rel;
            $line(array_merge($ctx, [$rel === '' ? 'Front page' : link_folder_label($dir, $rel), $x['opens'], $x['seen'], $x['opened'], $x['down'], $iso($x['first']), $iso($x['last'])]));
        }
    } elseif ($what === 'media') {   // (one line per photo or video, as the Media view lists them: all of them, not only the first screenful)
        $inFolders = $f['folders'] ? implode('; ', array_map(function ($d) use ($dir) { return $d === '' ? 'Front page' : link_folder_label($dir, $d); }, $f['folders'])) . ($f['exact'] ? ' (their own files only)' : '') : 'all folders';
        $show = visits_media_choices()[$f['what']];
        foreach (visits_media_pick($dir, visits_load_media($db, $f), $f) as $rel => $a)
            $line(array_merge($ctx, [$inFolders, $show, link_item_folder($rel) === '' ? 'Front page' : link_item_folder($rel), basename($rel), $iso($a['sf']), $a['sn'] ?: '', (int) $a['on'], (int) $a['pn'], (int) $a['dn'], $iso($a['last'])]));
    } elseif ($what === 'blocked') {
        $reasons = ['expired' => 'expired', 'used_up' => 'already used', 'paused' => 'paused', 'revoked' => 'revoked', 'scheduled' => 'not started', 'replaced' => 'old address'];
        [$brows] = visits_load_blocked($db, $f, 1000000);
        foreach ($brows as $r) {
            $why = []; foreach (array_keys((array) json_decode((string) $r['why'], true)) as $k) $why[] = $reasons[$k] ?? $k;
            $line([$src($r['src']), $r['ip'], $r['country'], $r['ua'], $iso($r['first']), $iso($r['last']), $r['tries'], implode('; ', $why)]);
        }
    } elseif ($what === 'visitors') {
        $links = (array) (links_read()['links'] ?? []); $via = [];
        foreach (visits_query($db, 'SELECT src, vid, name FROM notes WHERE kind = \'via\'')->fetchAll() as $n) $via[$n['src']][$n['vid']][] = link_address_label($n['name'], link_address_is_custom($n['name']));
        foreach (visits_query($db, 'SELECT v.*, ' . visits_seen_sql('v') . ' AS seen FROM visitors v' . $w . ' ORDER BY v.last DESC', $p) as $r)
            $line([$src($r['src']), $r['ip'], $r['country'], $r['ua'], $iso($r['first']), $iso($r['last']), $r['opens'], (int) $r['seen'] ?: '', $r['views'], visits_via_text($links[$r['src']] ?? null, $via[$r['src']][$r['vid']] ?? null, !empty($via[$r['src']]), $r['first']),
                   $r['entry_f'] === null ? '' : ($r['entry_u'] ? 'Only me photo ' . basename((string) $r['entry_f']) : ($r['entry_f'] === '' ? 'Front page' : $r['entry_f']))]);
    } elseif ($what === 'items') {
        foreach (visits_query($db, 'SELECT i.*, v.ip, v.ua FROM items i JOIN visitors v ON v.src = i.src AND v.vid = i.vid' . $w . ' ORDER BY i.src, v.ip, i.item', $p) as $r)
            $line([$src($r['src']), $r['ip'], $r['ua'], link_item_folder($r['item']), basename($r['item']), $iso($r['sf']), (int) $r['sn'] ?: '', (int) $r['opn'], (int) $r['pln'], (int) $r['dwn'], $iso(max((int) $r['sl'], (int) $r['opl'], (int) $r['pll'], (int) $r['dwl']))]);
    } else {
        foreach (visits_query($db, 'SELECT e.*, v.ip FROM events e JOIN visitors v ON v.src = e.src AND v.vid = e.vid' . $w . ' ORDER BY e.t, e.id', $p) as $e) $line(visits_event_cells($e, $src, $iso));
    }
}

/** The fragments and downloads the Visitors tab and the Shares tab ask for: ?admin&visits=1 (the table under the choices), &visitsexport=visitors|items|events, and the link form's linkphotos and linkcover. */
function run_links_view_route($dir, $files) {
    header('Cache-Control: no-store');
    $str = function ($k) { return isset($_GET[$k]) && is_string($_GET[$k]) ? str_replace("\0", '', $_GET[$k]) : ''; };
    $data = links_read();
    if (isset($_GET['visitsexport']) && $str('visitsexport') === 'report') { visits_report($str('ip'), $dir); return; }
    if (isset($_GET['visitsexport'])) { visits_export($str('visitsexport'), visits_filters(), $dir, $str('tab')); return; }
    if (isset($_GET['browserspanel'])) {   // the "Browsers signed in" row on its own (the window came back)
        header('Content-Type: text/html; charset=UTF-8');
        render_admin_browsers_panel(htmlspecialchars(admin_csrf_token(), ENT_QUOTES, 'UTF-8'));
        return;
    }
    if (isset($_GET['linkspanel'])) {   // the Shares panel on its own (the window came back): what the page draws for it, without the rest of the page
        header('Content-Type: text/html; charset=UTF-8');
        render_admin_links_panel(htmlspecialchars(admin_csrf_token(), ENT_QUOTES, 'UTF-8'), $dir, $files);
        return;
    }
    if (isset($_GET['visits']) && $str('tab') === 'info') {   // the panel's numbers again (the window came back): small, and not the whole page
        header('Content-Type: application/json; charset=UTF-8');
        $d = visits_panel_data();
        echo json_encode(['ok' => $d['ok'], 'info' => $d['info'], 'sum' => $d['summary'], 'trim' => visits_trim_options($d['links'])], JSON_HEX_TAG | JSON_HEX_AMP);
        return;
    }
    header('Content-Type: text/html; charset=UTF-8');
    if (isset($_GET['visits'])) {
        $tab = in_array($str('tab'), ['visitors', 'folders', 'media', 'timeline'], true) ? $str('tab') : 'visitors';
        echo render_visits_fragment($tab, visits_filters(), $dir, $files);
        return;
    }
    if (isset($_GET['linkphotos'])) { echo render_link_photo_picker($str('linkphotos'), $files, $dir, $str('cover') === '1', link_draft_scope_from_request()); return; }
    if ($str('linkcover') === 'folders') {   // the folders that have public photos directly in them (among those the link covers), as a tree, for the preview photo dialog: the first one is where it opens
        header('Content-Type: application/json; charset=UTF-8');
        [, $public] = link_public_media($dir);
        $coverDraft = link_draft_scope_from_request();
        $public = array_values(array_filter($public, function ($f) use ($dir, $coverDraft) { return link_cover_in_scope(null, $dir, $f, $coverDraft) && link_cover_allows_quiet(null, $dir, $f, $coverDraft); }));   // (an Unlisted folder's photos only when the link names them: the opening page would not use them)
        $count = [];
        foreach ($public as $f) if (!is_video_file($f)) { $d = link_item_folder($f); $count[$d] = ($count[$d] ?? 0) + 1; }
        $out = [];
        if (!empty($count[''])) $out[] = ['p' => '', 'l' => 'The front page', 'n' => 'The front page', 'd' => 0, 'c' => $count['']];
        foreach (folder_tree_rows($dir, array_values(array_filter(array_map('strval', array_keys($count)), function ($d) { return $d !== ''; }))) as $r) {
            if (!empty($count[$r['p']])) $out[] = ['p' => $r['p'], 'l' => link_folder_label($dir, $r['p']), 'n' => $r['n'], 'd' => $r['d'], 'c' => $count[$r['p']]];
        }
        echo json_encode(['folders' => $out]);
        return;
    }
    if (isset($_GET['linkcover'])) {   // the picture a link would use, for the form's preview and the settings line: ?admin&linkcover=1&id=ID&seed=SEED&file=CHOSEN
        header('Content-Type: application/json; charset=UTF-8');
        $rec = preg_match('/^[0-9a-f]{10}$/', $str('id')) ? ($data['links'][$str('id')] ?? null) : null;
        $asked = isset($_GET['file']) ? $str('file') : (is_array($rec) ? (string) ($rec['pictureFile'] ?? '') : '');
        $l = ['picture' => true, 'token' => is_array($rec) ? (string) ($rec['token'] ?? '') : '', 'pictureFile' => $asked,
              'pictureSeed' => preg_match('/^[0-9a-f]{8}$/', $str('seed')) ? $str('seed') : (is_array($rec) ? (string) ($rec['pictureSeed'] ?? '') : '')];
        $draft = link_draft_scope_from_request();   // (the form's unsaved choice of what the link covers)
        if ($draft === null && is_array($rec)) $l['scope'] = $rec['scope'] ?? null;
        $file = link_preview_picture($l, $dir, $draft);
        echo json_encode(['file' => $file, 'how' => $file === null ? 'none' : ($asked !== '' && $file === $asked ? 'chosen' : 'auto'), 'name' => $file === null ? '' : basename($file), 'img' => $file === null ? '' : img_url($file, 'thumb')]);
        return;
    }
    http_response_code(400);
}

/** The photos of one folder (not the ones inside its subfolders), as check boxes with thumbnails: the "Add photos" picker of the link form. */
function render_link_photo_picker($folder, $files, $dir = '', $cover = false, $draft = null) {
    $esc = function ($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); };
    $folder = trim(str_replace('\\', '/', $folder), '/');
    if ($folder !== '' && !in_array($folder, all_folder_paths($files), true)) return '<p class="muted">That folder isn\'t in the gallery.</p>';
    $list = [];
    foreach ($files as $f) {
        $slash = strrpos($f, '/');
        if (($slash === false ? '' : substr($f, 0, $slash)) === $folder && (!$cover || (link_picture_ok($f, $dir) && link_cover_in_scope(null, $dir, $f, $draft) && link_cover_allows_quiet(null, $dir, $f, $draft)))) $list[] = $f;   // (a cover: public photos only, and only ones the link covers)
    }
    natcasesort($list);
    if (!$list) return '<p class="muted">' . ($cover ? 'There are no public photos the link covers directly in this folder.' : 'There are no photos directly in this folder.') . '</p>';
    $out = '';
    foreach (array_slice(array_values($list), 0, 400) as $f) {
        $out .= '<label class="sl-pickphoto"><input type="' . ($cover ? 'radio' : 'checkbox') . '"' . ($cover ? ' name="sl-cover"' : '') . ' value="' . $esc($f) . '"><img src="?img=' . rawurlencode($f) . '&amp;size=thumb" alt="" loading="lazy"><span>' . $esc(basename($f)) . '</span></label>';
    }
    return $out . (count($list) > 400 ? '<p class="muted">Showing the first 400 of ' . count($list) . '.</p>' : '');
}

/** What an older version's visitor logs left beside index.php: [paths of the files, their size in bytes, whether the public address's stand-in record is still in the links file]. Only names owned_kind_of_name knows, regular files, no links. */
function visitlog_old_leftovers() {
    $files = []; $bytes = 0; $real = realpath(__DIR__) ?: __DIR__;
    foreach ((array) @scandir($real) as $name) {
        if (!is_string($name) || owned_kind_of_name($name, true) !== 'oldlogs') continue;
        $path = $real . '/' . $name;
        if (is_link($path) || !is_file($path)) continue;
        $files[] = $path; $bytes += (int) @filesize($path);
    }
    $rec = (array) (links_read()['links'] ?? []);
    return [$files, $bytes, isset($rec[PUBLIC_LOG_ID])];
}

/** Takes those leftovers away: the files (each checked again as the gallery's own) and the stand-in record. Returns how many files went, or null when something did not check out. */
function visitlog_old_leftovers_remove() {
    [$files, , $rec] = visitlog_old_leftovers();
    $real = realpath(__DIR__) ?: __DIR__;
    foreach ($files as $path) if (!owned_verify($path, $real, 'oldlogs', true)) return null;   // (nothing is deleted unless every one checks out)
    $n = 0;
    foreach ($files as $path) if (@unlink($path)) $n++;
    if ($rec) links_update(function (&$d) { if (isset($d['links'][PUBLIC_LOG_ID]) && link_is_public_log($d['links'][PUBLIC_LOG_ID])) unset($d['links'][PUBLIC_LOG_ID]); });
    return $n;
}

/** Remembers which version of this script last ran against this install (a small guarded data file beside index.php), so
 *  the health panel can say "upgraded from X on Y". Written only when the version changes; null if it can't be kept. */
function health_version_record($dir) {
    $path = rtrim($dir, '/') . '/.gallery-health.php';
    $data = json_file_read($path, ['version' => '', 'from' => '', 'at' => '', 'first' => '']);
    if (($data['version'] ?? '') === GALLERY_VERSION) return $data;
    $new = ['version' => GALLERY_VERSION, 'from' => (string) ($data['version'] ?? ''), 'at' => gmdate('Y-m-d'),
            'first' => ($data['first'] ?? '') !== '' ? (string) $data['first'] : gmdate('Y-m-d')];
    $encoded = data_file_encode($new);
    return $encoded !== false && file_write_whole($path, $encoded, '.php') ? $new : null;
}

/** The server-side half of the health panel: rows of [group, status (ok|warn|bad|info), label, detail], and nothing is
 *  changed by looking. Folders are sampled (the first 300 that hold media) so a huge gallery stays quick. */
function health_checks($dir, $files) {
    $rows = [];
    $add = function ($group, $status, $label, $detail = '', $link = null, $html = '', $how = null) use (&$rows) { $rows[] = [$group, $status, $label, $detail, $link, $html, $how]; };

    // --- this install
    $rec = health_version_record($dir);
    $running = 'Running ' . GALLERY_VERSION . ' · build ' . substr((string) @hash_file('sha256', __FILE__), 0, 8);   // (the first characters of this file's checksum: two builds of one version are told apart by it, and it matches the release's index.php.sha256)
    if ($rec === null) $add('This install', 'warn', $running, 'The folder is not writable by the web server, so the version history can\'t be kept.');
    elseif (($rec['from'] ?? '') !== '') $add('This install', 'ok', $running, (version_compare((string) $rec['from'], GALLERY_VERSION, '>') ? 'Went back from ' : 'Upgraded from ') . $rec['from'] . ' on ' . $rec['at'] . ' (first recorded ' . $rec['first'] . ').');
    else $add('This install', 'ok', $running, 'First recorded ' . ($rec['first'] ?? $rec['at'] ?? '') . '; upgrades are noted here.');
    $add('This install', 'ok', 'New versions', '', null, update_status_html());
    $add('This install', PHP_VERSION_ID >= 80300 ? 'ok' : 'bad', 'PHP ' . PHP_VERSION, PHP_VERSION_ID >= 80300 ? '' : 'This gallery needs PHP 8.3 or newer.');
    $hasGd = extension_loaded('gd'); $hasImagick = class_exists('Imagick');
    $add('This install', ($hasGd || $hasImagick) ? 'ok' : 'bad', 'Picture resizing: ' . ($hasImagick && $hasGd ? 'GD and Imagick' : ($hasImagick ? 'Imagick' : ($hasGd ? 'GD' : 'none')) ),
        ($hasGd || $hasImagick) ? '' : 'Neither GD nor Imagick is installed, so thumbnails can\'t be made.');
    $heic = 0; foreach ($files as $f) if (preg_match('/\.hei[cf]$/i', $f)) $heic++;
    if ($heic > 0 && !$hasImagick) $add('This install', 'warn', 'HEIC photos can\'t be shown', $heic . ' HEIC photo' . ($heic === 1 ? '' : 's') . ' found, and HEIC needs the Imagick extension (it isn\'t installed).');
    $add('This install', function_exists('exif_read_data') ? 'ok' : 'warn', 'Photo details (EXIF): ' . (function_exists('exif_read_data') ? 'available' : 'missing'),
        function_exists('exif_read_data') ? '' : 'Without the exif extension, a photo\'s location and date can\'t be read from the file.');

    health_database_rows($add, $dir, $files);   // (the visitor log, the change log, the view counts' databases and the backup: 035b)

    // --- settings and passwords
    $state = gallery_config_load();
    $cfgPath = gallery_config_path();
    if ($state['status'] === 'absent') $add('Settings and passwords', 'info', 'No settings file yet', 'Everything runs on the defaults; .gallery-config.php appears when you change something here.');
    elseif ($state['status'] === 'ok') $add('Settings and passwords', is_writable($cfgPath) ? 'ok' : 'bad', 'Settings file readable' . (is_writable($cfgPath) ? ' and writable' : ' but not writable'), is_writable($cfgPath) ? '' : 'Changes in Settings can\'t be saved until the web server may write .gallery-config.php (a file made by another user, for example by a restore or a copy made as root, is not writable by the web server).');
    else $add('Settings and passwords', 'bad', 'Settings file can\'t be read as settings', 'Fix or delete .gallery-config.php; until then the settings in index.php apply.');
    foreach (($GLOBALS['__gallery_config_problems'] ?? []) as $problem) $add('Settings and passwords', 'warn', 'Settings problem', $problem);
    $pwRow = function ($label, $value, $emptyStatus, $emptyDetail) use ($add) {
        if ($value === '') $add('Settings and passwords', $emptyStatus, $label . ': not set', $emptyDetail);
        elseif (password_is_hashed($value)) $add('Settings and passwords', 'ok', $label . ': stored as a hash', '');
        else $add('Settings and passwords', 'info', $label . ': stored as plain text', 'It is changed to a hash by the next successful sign-in with it; nothing to do.');
    };
    $pwRow('Admin password', ADMIN_PASSWORD, 'warn', 'Without one the admin is not available (open ?admin to set one: it asks for the code in gallery-setup-code.php).');
    $pwRow('Private-view password', PRIVATE_VIEW_PASSWORD, 'info', 'Fine if you have no private items to share.');
    $add('Settings and passwords', is_file(rtrim($dir, '/') . '/.gallery-secret.php') ? 'ok' : 'info', is_file(rtrim($dir, '/') . '/.gallery-secret.php') ? 'Sign-in key present' : 'Sign-in key not made yet', is_file(rtrim($dir, '/') . '/.gallery-secret.php') ? '' : 'It is made the first time someone signs in.');

    // --- lockouts: how many times a connection was paused for too many wrong codes or addresses. A small count of times and kinds is kept whether or not anything is logged; with the Visitors tab there, the addresses are in it.
    $lo = lockout_counts(7);
    if ($lo['total'] > 0) {
        $loParts = []; foreach (['signin' => ['sign-in', 'sign-in'], 'setup' => ['setup', 'setup'], 'addr' => ['address', 'addresses']] as $k => $loName) if ($lo[$k] > 0) $loParts[] = $lo[$k] . ' ' . $loName[$lo[$k] === 1 ? 0 : 1];
        $loTab = visits_tab_wanted();
        $add('Settings and passwords', 'heads', number_format($lo['total']) . ' lockout' . ($lo['total'] === 1 ? '' : 's') . ' in the last 7 days' . (count($loParts) > 1 ? ' (' . implode(', ', $loParts) . ')' : ''),
            $loTab ? '' : 'Who it was is not kept. Turn on share links or the public log and the Visitors tab shows it.',
            null, $loTab ? '<a class="health-more" href="#visits" data-vt-go="lockouts">&rarr; Visitors</a>' : '');
    }

    health_sharing_rows($add);   // (the share links and collections files, links ending soon, a closed gallery: 035b)

    // --- files held back because they may be a private photo that was renamed (see items_rename_compute): hidden from visitors until the owner decides
    $heldFiles = held_back_files();
    if ($heldFiles) {
        $hn = count($heldFiles); $firstHeld = array_key_first($heldFiles); $hFrom = $heldFiles[$firstHeld]['from'][0]['name'] ?? '';
        $hFolder = dirname($firstHeld) === '.' ? 'the top folder' : dirname($firstHeld);
        $add('Your photos', 'warn', $hn === 1 ? '1 photo is held back' : $hn . ' photos are held back',
            $hn === 1 ? 'A private photo, ' . $hFrom . ', went missing from ' . $hFolder . ' and a new file, ' . basename($firstHeld) . ', appeared. Visitors cannot see it until you decide.'
                      : 'Private photos went missing and new files of the same size appeared (the first is ' . basename($firstHeld) . ' in ' . $hFolder . '). Visitors cannot see them until you decide.',
            null, changes_tab_wanted() ? '<a class="health-more" href="#changes" onclick="return adminGoTo(\'changes\');">&rarr; Changes</a>' : '<a class="health-more" href="?folder=' . rawurlencode(dirname($firstHeld) === '.' ? '' : dirname($firstHeld)) . '&amp;held=1">&rarr; Open the folder</a>');
    }

    // --- where the gallery's folders live
    $named = is_array(EXTRA_FOLDERS) ? EXTRA_FOLDERS : [];
    $roots = is_array(EXTRA_ROOTS) ? EXTRA_ROOTS : [];
    $extraBad = [];
    foreach ($named as $name => $path) if (!is_string($path) || !is_dir($path) || !is_readable($path)) $extraBad[] = (is_string($name) ? $name . ' = ' : '') . (is_string($path) ? $path : '?');
    foreach ($roots as $path) if (!is_string($path) || !is_dir($path) || !is_readable($path)) $extraBad[] = is_string($path) ? $path : '?';
    if ($named || $roots) {
        $total = count($named) + count($roots);
        $add('Folders and files', $extraBad ? 'bad' : 'ok', $extraBad ? count($extraBad) . ' of ' . $total . ' folders from elsewhere are missing or unreadable' : 'All ' . $total . ' folders from elsewhere on the server exist and can be read',
            $extraBad ? 'Missing: ' . implode(', ', array_slice($extraBad, 0, 5)) . '. Their photos are not shown until the path exists again.' : '');
    }
    $folders = [rtrim($dir, '/') => true];
    foreach ($files as $f) { $folders[containing_folder_real_path($dir, $f)] = true; if (count($folders) >= 300) break; }
    foreach (gallery_mounts() as $mountPath) if (is_string($mountPath) && is_dir($mountPath) && !is_link($mountPath)) $folders[rtrim($mountPath, '/')] = true;   // (a place from elsewhere that holds only folders is never reached by the line above, and its own title and settings are saved in it)
    $unwritable = []; $badData = []; $withData = 0; $entries = 0; $unwritableFiles = [];
    $nameOf = function ($folder) use ($dir) { return $folder === rtrim($dir, '/') ? '(top folder)' : substr(scan_path_as_named($folder . '/x'), 0, -2); };
    foreach (array_keys($folders) as $folder) {
        if (!is_writable($folder)) $unwritable[] = $folder;
        $cacheDir = $folder . '/.gallery-cache';   // (thumbnails and what the gallery knows about the folder's files: a folder or a file there that has another owner, after a restore made as root, can't be written)
        if (ENABLE_THUMBNAIL_CACHE && is_dir($cacheDir) && !is_link($cacheDir)) {   // (with the thumbnail cache switched off nothing is kept there, so a folder there that can't be written is not a problem)
            $cacheLocked = !is_writable($cacheDir);
            foreach (['meta1.php', 'taken4.php'] as $cacheFile) if (!$cacheLocked && is_file($cacheDir . '/' . $cacheFile) && !is_link($cacheDir . '/' . $cacheFile) && !is_writable($cacheDir . '/' . $cacheFile)) $cacheLocked = true;
            if ($cacheLocked) $unwritableFiles[] = $nameOf($folder) . ' (its thumbnail folder)';
        }
        $itemsFile = items_path($folder);
        if (!is_file($itemsFile)) continue;
        if (!is_link($itemsFile) && !is_writable($itemsFile)) $unwritableFiles[] = $nameOf($folder) . ' (the settings file for its photos)';
        $withData++;
        [$state, $decoded] = json_file_load($itemsFile, []);
        if ($state === 'broken') { $badData[] = $folder; continue; }
        $entries += count($decoded['items'] ?? []);
    }
    $sampled = count($folders) >= 300 ? ' (the first 300 folders with media)' : '';
    $rel = function ($p) use ($dir) { $d = rtrim($dir, '/'); return $p === $d ? '(top folder)' : (strncmp($p, $d . '/', strlen($d) + 1) === 0 ? substr($p, strlen($d) + 1) : $p); };
    foreach ([[links_path(), 'the share links file'], [collections_path(), 'the collections file'], [__DIR__ . '/.gallery-backup.lock', 'the backup\'s lock file .gallery-backup.lock']] as [$gf, $gl]) if (is_file($gf) && !is_link($gf) && !is_writable($gf)) $unwritableFiles[] = $gl;   // (the backup's lock file has no other place to go: the zip and video locks fall back to one in the temp folder, so they are not a problem)
    $lockOnly = $unwritableFiles && count(array_filter($unwritableFiles, function ($u) { return strncmp($u, 'the backup\'s lock file', 22) === 0; })) === count($unwritableFiles);   // (only the lock file: what fails is the backup, not the captions)
    if ($unwritableFiles) $add('Folders and files', 'bad', count($unwritableFiles) . ' of the gallery\'s own files ' . (count($unwritableFiles) === 1 ? 'is' : 'are') . ' not writable by the web server',
        ($lockOnly ? 'The web server may not open the file the gallery uses to run one backup at a time, so no backup can be made (your captions, settings and share links are not affected): '
            : 'What is saved in ' . (count($unwritableFiles) === 1 ? 'it' : 'them') . ' (captions, locations, private flags, share links, collections, thumbnails) can\'t be changed, and a deleted photo\'s caption can\'t be tidied away: ') . implode(', ', array_slice($unwritableFiles, 0, 5)) . (count($unwritableFiles) > 5 ? ' and ' . (count($unwritableFiles) - 5) . ' more' : '') . '. This happens when the files belong to another user (a restore, or a copy made as root); the folder being writable is not enough.', null, '', [
        'Find the web server\'s user (usually `www-data` on Debian or Ubuntu; `nginx`, `apache` or `http` elsewhere: `ps aux | grep -E "php-fpm|apache|nginx"` shows it).',
        ['Give it just the gallery\'s own files and the thumbnail folders (the ones named above; your photos and folders stay with their owner), for example:', 'sudo find /path/to/the/gallery/ \\( -type f \\( -name \'.gallery-*.php\' -o -name \'.gallery-*.lock\' -o -name \'.gallery-*.sqlite*\' -o -name \'.gallery-*.zip\' -o -name \'.gallery-*.tmp\' -o -name \'.gallery-*.tmp.*\' -o -name \'.gallery-stats.json\' -o -name \'.gallery-setup\' \\) -o -type d -name \'.gallery-cache\' -o -path \'*/.gallery-cache/*\' \\) ! -type l -execdir chown -h www-data: {} +'],
        'Or let the group write to those only: `sudo find /path/to/the/gallery/ \\( -type f -name \'.gallery-*.php\' -o -type f -name \'.gallery-*.lock\' -o -type d -name \'.gallery-cache\' -o -path \'*/.gallery-cache/*\' \\) ! -type l -execdir chmod g+w {} +`, with the web server\'s user in that group. A network share may need its own permissions changed instead. A place from elsewhere that is named above needs the same command with its own path.',
        'Then press Check again at the top of this page.']);
    $add('Folders and files', $unwritable ? 'bad' : 'ok', $unwritable ? count($unwritable) . ' of ' . count($folders) . ' folders ' . (count($unwritable) === 1 ? 'is' : 'are') . ' not writable by the web server' . $sampled : 'All ' . count($folders) . ' folders are writable' . $sampled,
        $unwritable ? 'Captions, locations, privacy flags and cached thumbnails can\'t be saved in: ' . implode(', ', array_map($rel, array_slice($unwritable, 0, 5))) . (count($unwritable) > 5 ? ' and ' . (count($unwritable) - 5) . ' more' : '') . '. Photos still show.' : '', null, '', $unwritable ? [
        'The web server\'s user needs to be able to write in those folders. On Debian or Ubuntu that user is usually `www-data`; on other systems it may be `nginx`, `apache` or `http` (the command `ps aux | grep -E "php-fpm|apache|nginx"` shows it).',
        ['Give it the folder, for example:', 'sudo chown -R www-data: /path/to/the/folder'],
        'Or, if the files must stay with their owner, let the group write: `sudo chmod -R g+w /path/to/the/folder` and make the web server\'s user a member of that group. A folder on a network share (NAS) may need the share\'s own permissions changed instead.',
        'Then press Check again at the top of this page.'] : null);
    $add('Folders and files', $badData ? 'bad' : 'ok', $badData ? count($badData) . ' folder data file' . (count($badData) === 1 ? '' : 's') . ' can\'t be read' : 'Folder data files all read fine (' . $withData . ' folder' . ($withData === 1 ? '' : 's') . ', ' . $entries . ' photo' . ($entries === 1 ? '' : 's') . ' with saved details)',
        $badData ? 'Everything in them is hidden from visitors until the file is restored from a backup or deleted, and nothing is saved over them meanwhile: ' . implode(', ', array_map($rel, array_slice($badData, 0, 5))) : 'Wiping a folder wipes its captions, locations and private flags.');
    $videos = 0; foreach ($files as $f) if (is_video_file($f)) $videos++;
    $add('Folders and files', 'info', number_format(count($files) - $videos) . ' photo' . (count($files) - $videos === 1 ? '' : 's') . ($videos ? ' and ' . number_format($videos) . ' video' . ($videos === 1 ? '' : 's') : ''), 'in ' . number_format(count($folders)) . ' folder' . (count($folders) === 1 ? '' : 's') . $sampled . '.');

    if (!empty($GLOBALS['__scan_truncated'])) $add('Folders and files', 'warn', 'The folder scan stopped early', 'This gallery looks at no more than ' . number_format(SCAN_MAX_FOLDERS) . ' folders and ' . number_format(SCAN_MAX_FILES) . ' photos on one visit, and this folder has more, so the rest are left out. Move the gallery into a smaller folder, or the extra folders out of it.');
    gallery_mounts();   // (fills the list of places that a folder of the gallery's own, with the same name, keeps out)
    $clashes = array_keys((array) ($GLOBALS['__mount_clashes'] ?? []));
    if ($clashes) {
        $clN = count($clashes);
        $add('Folders and files', 'warn', $clN === 1 ? 'A place from elsewhere called "' . $clashes[0] . '" is not shown' : number_format($clN) . ' places from elsewhere are not shown',
            'The gallery has a folder of its own with ' . ($clN === 1 ? 'that name' : 'those names') . ' (' . implode(', ', array_slice($clashes, 0, 5)) . ($clN > 5 ? ' and ' . number_format($clN - 5) . ' more' : '') . '), and a folder of its own always wins, so the place with the same name is left out. '
            . 'Give the place another name in Settings (Server setup: folders from elsewhere), or rename the folder.');
    }
    $ovl = extra_folder_overlaps(extra_folder_entries(is_array(EXTRA_FOLDERS) ? EXTRA_FOLDERS : [], is_array(EXTRA_ROOTS) ? EXTRA_ROOTS : [], null), false);
    if ($ovl) $add('Folders and files', 'warn', count($ovl) === 1 ? 'Two places from elsewhere show the same photos' : number_format(count($ovl)) . ' places from elsewhere overlap',
        implode(' ', array_slice($ovl, 0, 3)) . (count($ovl) > 3 ? ' (and ' . number_format(count($ovl) - 3) . ' more.)' : '') . ' Change it in Settings (Server setup: folders from elsewhere); the Settings screen refuses a new line like these.');
    $cacheLinks = cache_link_folders($dir, $files);   // (a thumbnail folder that is a link is never followed: see image_cache_path)
    if ($cacheLinks) {
        $clN = count($cacheLinks);
        $add('Folders and files', 'warn', $clN === 1 ? 'The thumbnail folder of "' . $cacheLinks[0] . '" is a link' : number_format($clN) . ' thumbnail folders are links',
            'The gallery never follows a link, so it does not use ' . ($clN === 1 ? 'it' : 'them') . ' and keeps no pictures for ' . implode(', ', array_slice($cacheLinks, 0, 5)) . ($clN > 5 ? ' and ' . number_format($clN - 5) . ' more' : '')
            . ': each picture there is sent as the original file, and a HEIC photo can\'t be shown. Delete the link (the folder called .gallery-cache inside ' . ($clN === 1 ? 'it' : 'each of them') . ') and the gallery makes a real folder at the next page load.');
    }
    if (install_secret_damaged()) {
        $add('Folders and files', 'bad', 'The install secret file is damaged', 'The file .gallery-secret.php is there but holds no key (it may have been cut short or changed in an editor), so the gallery can\'t make an Only me photo\'s address, and its thumbnails are named without the key. Nothing was replaced, because a new key would change every Only me photo\'s address without a word. Put the file back from the backup (it keeps the key), or delete it: a new key is made, every Only me photo\'s address stops working, and people on a share link open their link again.');
    }
    $unreadable = (array) (health_heavy($dir, $files, false)['unreadable'] ?? []);
    if ($unreadable) {   // (a folder the web server may not open is simply not there on the page: this is the only place that says so)
        $unN = count($unreadable);
        $add('Folders and files', 'warn', $unN === 1 ? 'A folder can\'t be read by the web server' : number_format($unN) . ' folders can\'t be read by the web server',
            'The gallery leaves ' . ($unN === 1 ? 'it' : 'them') . ' out, with everything inside, and touches nothing there: ' . implode(', ', array_slice($unreadable, 0, 8)) . ($unN > 8 ? ' and ' . number_format($unN - 8) . ' more' : '')
            . '. Give the web server\'s user permission to open ' . ($unN === 1 ? 'it' : 'each one') . ' (on many hosts: chmod 755, owned by that user, in your file manager or over SFTP), then press Check again.');
    }
    if (!empty($GLOBALS['__dot_files'])) {   // (pictures and videos whose name starts with a dot: left out like a dot folder, said once and quietly)
        $dotN = count($GLOBALS['__dot_files']); $dotAll = array_keys($GLOBALS['__dot_files']);
        $add('Folders and files', 'ok', $dotN === 1 ? 'A file starting with a dot is left out' : number_format($dotN) . ' files starting with a dot are left out',
            'A name that starts with a dot is a hidden file, so the gallery leaves it out the way it leaves out a folder that starts with one. Nothing on disk is touched. A Mac that copies photos to a disk or share it can\'t keep its extra data on leaves one ._ copy beside each photo (a few kilobytes, not a picture): ' . implode(', ', array_slice($dotAll, 0, 6)) . ($dotN > 6 ? ' and ' . number_format($dotN - 6) . ' more' : '') . '. To show one, rename it without the dot.');
    }
    if (!empty($GLOBALS['__not_pictures'])) {   // (files with a picture's name whose first bytes say they are no picture: left out, so no visitor meets a broken tile)
        $npAll = array_keys($GLOBALS['__not_pictures']); $npN = count($npAll);
        $add('Folders and files', 'warn', $npN === 1 ? 'A file with a picture\'s name is not a picture' : number_format($npN) . ' files with a picture\'s name are not pictures',
            'The gallery leaves ' . ($npN === 1 ? 'it' : 'them') . ' out, so no visitor sees a broken tile (nothing on disk is touched): ' . implode(', ', array_slice($npAll, 0, 8)) . ($npN > 8 ? ' and ' . number_format($npN - 8) . ' more' : '')
            . '. ' . ($npN === 1 ? 'Its first bytes are' : 'The first bytes of each are') . ' none of a picture\'s (an empty file, text, a web page or a program\'s output saved under a picture\'s name, often a download or copy that went wrong). Replace ' . ($npN === 1 ? 'it' : 'each one') . ' with the real picture, or delete ' . ($npN === 1 ? 'it' : 'it') . ', and the next page load looks again. A picture that is only too big, or in a kind this server can\'t make thumbnails of (a HEIC without Imagick), is not in this list: it is shown.');
    }
    if (!empty($GLOBALS['__odd_names'])) {   // (names the scan left out because they are not valid text: an old Latin-1 archive or disk has them)
        $oddAll = array_keys($GLOBALS['__odd_names']); $oddN = count($oddAll);
        $add('Folders and files', 'warn', $oddN === 1 ? 'A file or folder has a name that is not valid text' : number_format($oddN) . ' files and folders have names that are not valid text',
            'The gallery leaves ' . ($oddN === 1 ? 'it' : 'them') . ' out (nothing on disk is touched), and everything inside a folder named this way with it, because such a name can\'t be written into a page or a link without changing it: '
            . implode(', ', array_map('odd_name_display', array_slice($oddAll, 0, 8))) . ($oddN > 8 ? ' and ' . number_format($oddN - 8) . ' more' : '') . '. Names like this come from old Windows disks and archives (they are in Latin-1, not UTF-8). '
            . 'Rename ' . ($oddN === 1 ? 'it' : 'each one') . ', in your file manager or over SFTP, so the name is plain text, and it appears at the next page load.');
    }

    // --- signed-in browsers: what looks wrong, and how big the histories have grown
    foreach (browser_rows() as $br) {
        foreach ($br['flags'] as $flagName => [$flagDetail, $flagAt, $flagLoud]) {
            $add('Signed-in browsers', $flagLoud, signin_flag_info($flagName)[0] . ': ' . ($br['kind'] === 'owner' ? 'you' : 'private view') . ' on ' . ($br['lab'] !== '' ? $br['lab'] : 'a device'),
                $flagDetail . ' (' . date('M j, g:i a', $flagAt) . '). Looks fine clears it, Sign out ends that browser.', ['site', 'browsers-row', '→ Browsers signed in']);
        }
    }
    $sgFiles = (array) @glob(__DIR__ . '/.gallery-signin-*.php'); $sgTotal = 0; $sgBig = 0; $sgBigId = '';
    foreach ($sgFiles as $sgF) { $sgSz = (int) @filesize($sgF); $sgTotal += $sgSz; if ($sgSz > $sgBig && preg_match('/-([0-9a-f]{12})\.php$/', $sgF, $sgM)) { $sgBig = $sgSz; $sgBigId = $sgM[1]; } }
    if ($sgFiles) {
        $sgSizes = (array) (signin_log_read()['sizes'] ?? []); krsort($sgSizes);
        $sgAgo = function ($days) use ($sgSizes) { $want = date('Y-m-d', time() - $days * 86400); foreach ($sgSizes as $day => $v) if ($day <= $want) return signin_size_text((int) ($v[0] ?? 0)); return 'not noted yet'; };
        $sgWho = ''; foreach (browser_rows() as $sgR) if ($sgR['id'] === $sgBigId) $sgWho = ' (' . ($sgR['kind'] === 'owner' ? 'you' : 'private view') . ' on ' . $sgR['lab'] . ')';
        $add('Signed-in browsers', 'info', 'Address history: ' . signin_size_text($sgTotal) . ' in ' . count($sgFiles) . ' file' . (count($sgFiles) === 1 ? '' : 's'),
            'The largest is ' . signin_size_text($sgBig) . $sgWho . '. A week ago the total was ' . $sgAgo(7) . ', a month ago ' . $sgAgo(30) . '. It is kept ' . BROWSER_HISTORY_DAYS . ' days and nothing else caps it; a history that grows fast is worth a look.', ['site', 'browsers-row', '→ Browsers signed in']);
    }

    // --- the country file
    if (COUNTRY_LOOKUP) {
        $gs = geo_state(); $gHave = is_file(geo_db_path());
        $add('Signed-in browsers', 'info', $gHave ? 'Country file: the ' . ($gs['ym'] !== '' ? date('F Y', (int) strtotime($gs['ym'] . '-01')) : 'current') . ' edition, ' . signin_size_text((int) @filesize(geo_db_path())) : 'Country file: not fetched yet',
            ($gHave ? 'IP geolocation by DB-IP (CC BY 4.0); fetched ' . date('M j', (int) ($gs['at'] ?: @filemtime(geo_db_path()))) . ', and it looks for a newer one every 7 days.' : 'It is fetched at the next visit, or press Refresh now in Settings.') . ($gs['error'] !== '' ? ' The last try (' . date('M j, g:i a', (int) $gs['triedAt']) . ') did not work: ' . $gs['error'] : ''), ['site', 'geo-row', '→ Country lookup']);
    }

    // --- videos
    if (ENABLE_VIDEO) {
        $ff = ffmpeg_binary();
        $add('Videos', $ff !== '' ? 'ok' : 'opt', 'ffmpeg ' . ($ff !== '' ? 'found' : 'not found'), $ff !== '' ? $ff . ' — real thumbnails, hover clips and scrubbing are available.' : 'Videos show the browser\'s own first frame; no hover clips or scrubbing.');
    }
    // --- media: what Prepare media looks after. Loud (amber) for what needs doing something about; quiet rows (shown under "Show all
    // checks") for what the Prepare button does by itself, or is only for information. Each lists its files, linked to their editors.
    if (ENABLE_THUMBNAIL_CACHE && $files) {
        $mr = media_readiness($dir, $files); $ma = media_attention($dir, $files);
        $go = ['site', 'media-panel', '→ Prepare media'];
        $n = function ($x, $one, $many = null) { return number_format($x) . ' ' . ($x === 1 ? $one : ($many ?? $one . 's')); };
        $rowFor = [
            'notpicture' => ['warn', function ($c) use ($n) { return $n($c, 'picture') . ' couldn\'t be made'; }, 'These files start like a picture but no program here can open them (a damaged or cut-off one), so their tiles stay blank. Replace or delete them. (A file that is no picture at all, an empty or text file, is left out and named in its own row above.)'],
            'unreadable' => ['warn', function ($c) use ($n) { return $n($c, 'file') . ' couldn\'t be read'; }, 'No capture date or location could be read from these (a damaged file, or a kind the gallery can\'t read). They still show.'],
            'legacy' => ['info', function ($c) use ($n) { return $n($c, 'old "nothing found" mark'); }, 'An earlier version looked at these and found no location; they are left alone. Tidy up and Read everything again deal with them.'],
            'videoFailed' => ['warn', function ($c) use ($n) { return $n($c, 'video') . ' ffmpeg couldn\'t make pictures for'; }, 'Not tried again for six hours.'],
            'unread' => ['info', function ($c) use ($n) { return $n($c, 'file') . ' not read yet'; }, 'Prepare media reads them (it happens by itself the first time a photo is shown).'],
            'videoMissing' => ['info', function ($c) use ($n) { return $n($c, 'video') . ' without pictures yet'; }, 'Prepare media makes them.'],
            'undated' => ['info', function ($c) use ($n) { return $n($c, 'file') . ' with no capture date'; }, 'They are ordered by when the file was changed. Nothing to fix: screenshots, downloads and some videos carry no date.'],
            'differs' => ['info', function ($c) use ($n) { return $n($c, 'saved location') . ' that differ from their file'; }, 'Yours, kept as they are.'],
        ];
        foreach ($ma['groups'] as $grp) {
            [$status, $labelFn, $detail] = $rowFor[$grp['key']];
            $add('Media', $status, $labelFn($grp['count']), $detail, $status === 'warn' ? $go : null, render_media_group_html($grp));
        }
        if ($mr['left'] > 0) $add('Media', 'info', $n($mr['left'], 'file') . ' not prepared yet', 'Thumbnails, what the files say about themselves and video pictures are made the first time a photo is shown; Prepare media does the rest in one go.', $go);
        elseif (!$ma['attention']) $add('Media', 'ok', 'All prepared', number_format($mr['total']) . ' file' . ($mr['total'] === 1 ? '' : 's') . ': thumbnails made, video pictures made and read from the files.', $go);
        if ($mr['videos'] > 0 && !$mr['videoWanted']) $add('Videos', 'info', 'Video pictures are switched off', 'Video thumbnails and video previews are off in Settings, so videos show the browser\'s own first frame.');
    }

    [$olFiles, $olBytes, $olRec] = visitlog_old_leftovers();
    if ($olFiles || $olRec) {
        $olText = $olBytes >= 1048576 ? number_format($olBytes / 1048576, 1) . ' MB' : max(1, (int) ceil($olBytes / 1024)) . ' KB';
        $add('Left behind', 'info', 'Older visitor logs are still on disk', ($olFiles ? count($olFiles) . ' file' . (count($olFiles) === 1 ? '' : 's') . ' (' . $olText . ')' : 'The public address\'s stand-in record in the links file') . ' from before 2.6.6. Nothing reads them now: the log lives in the new SQLite file. Remove them once you have seen the new log work.', null,
            '<div class="health-act"><button type="button" class="secondary" data-oldlogs-remove>Remove them</button></div>');
    }
    $odd = old_dates_leftovers($dir, $files); $odCut = !empty($GLOBALS['__old_dates_cut']); $odCutText = ' Only the first ' . number_format((int) ($GLOBALS['__old_dates_looked'] ?? 0)) . ' folders were looked through for these (a very large tree is not walked to its end: the most is ' . number_format(old_dates_ceiling()) . ' folders or a few seconds), so there may be more further on.';
    if ($odd) {   // (the plain capture-dates files an earlier version made: they hold file names, and no look of the gallery's own reaches them with the cache off and the order by name, or in a place from elsewhere)
        $odN = count($odd); $odElse = count(array_filter($odd, function ($e) { return $e['elsewhere']; }));
        $odWhere = array_values(array_unique(array_map(function ($e) { return $e['folder'] === '' ? 'the main page' : $e['folder']; }, $odd)));
        $add('Left behind', 'info', number_format($odN) . ' old capture-date file' . ($odN === 1 ? '' : 's') . ' from an earlier version',
            'Earlier versions kept the dates used for the date order in plain files (taken3.json and its older names) inside each folder\'s .gallery-cache. They hold the names of the folder\'s files and, where the web server has no rule for .gallery- names, can be read by their address. Nothing reads them now: the dates are in a guarded file (taken4.php). In: '
            . implode(', ', array_slice($odWhere, 0, 6)) . (count($odWhere) > 6 ? ' and ' . number_format(count($odWhere) - 6) . ' more' : '') . '.' . ($odCut ? $odCutText : ''), null,
            '<div class="health-act">' . ($odElse ? '<label class="check"><input type="checkbox" class="olddates-others"> Also the ' . number_format($odElse) . ' in places from elsewhere on the server (no other gallery that shows those places still needs them)</label> ' : '') . '<button type="button" class="secondary" data-olddates-remove>Remove them</button></div>');
    }
    elseif ($odCut) $add('Left behind', 'info', 'Old capture-date files: the look was cut short', trim($odCutText) . ' None were found in those.');
    health_server_rows($add);   // (disk room, HTTPS, the visitor address, what PHP allows: 035b)

    // --- what another gallery, a copy or a tidy-up left that nothing has acted on. Each can be set aside (it then sits among the quiet rows, and comes
    // back by itself if there is more of it), except a copied folder, which stays until it is dealt with.
    $aside = is_array(HEALTH_SET_ASIDE) ? HEALTH_SET_ASIDE : [];
    $leftBehind = function ($key, $status, $label, $detail, $link) use (&$add, $aside, $dir, $files) {
        $esc = function ($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); };
        $isAside = is_array($aside[$key] ?? null) && ($aside[$key]['h'] ?? null) === (health_aside_state($key, $dir, $files)[1] ?? '');   // (set aside only while it is about exactly the same things)
        $btn = $isAside ? '<div class="health-act"><button type="button" class="secondary" data-aside-back="' . $esc($key) . '">Bring back</button></div>'
                        : '<div class="health-act"><button type="button" class="secondary" data-aside="' . $esc($key) . '">Set aside</button></div>';
        $add('Left behind', $isAside ? 'aside' : $status, $label . ($isAside ? ' (set aside)' : ''), $detail, $link, $btn);
    };
    if (AUTO_GROUP_BY_FOLDER) {
        $lo = moved_in_leftovers($dir, $files);
        if ($lo['count'] > 0) $leftBehind('leftover-thumbs', 'opt', number_format($lo['count']) . ' leftover thumbnail' . ($lo['count'] === 1 ? '' : 's') . ' (' . ($lo['bytes'] >= 1048576 ? round($lo['bytes'] / 1048576, 1) . ' MB' : max(1, (int) round($lo['bytes'] / 1024)) . ' KB') . ') in folders from elsewhere on the server',
            'Pictures made for photos that are gone now (deleted, renamed or replaced), or by another gallery that showed the same folders. They only take up disk. Tidy leftover thumbnails removes them once no other gallery shows those folders.', ['site', 'media-panel', '→ Prepare media']);
        if (EXTRA_ROOTS && ($loose = count_loose_media_in_roots()) > 0) $leftBehind('loose-photos', 'warn', number_format($loose) . ' photo' . ($loose === 1 ? '' : 's') . ' lying directly in a place added without a name',
            'Only the folders inside such a place are shown, so these photos are not. Move them into a folder to show them, or give the place a name.', ['site', 'setting-EXTRA_FOLDERS', '→ Folders from elsewhere']);
        $copied = [];
        foreach (folder_id_map_folders($dir, $files) as $fid => $paths) {
            if (count($paths) < 2) continue;
            $unl = false; foreach ($paths as $pp) if (folder_is_unlisted($dir, $pp)) { $unl = true; break; }
            $copied[] = [$paths, $unl];
        }
        if ($copied) {
            $sample = implode('; ', array_map(function ($c) { return implode(' = ', array_slice($c[0], 0, 3)); }, array_slice($copied, 0, 3)));
            $anyUnl = (bool) array_filter($copied, function ($c) { return $c[1]; });
            $add('Left behind', 'warn', number_format(count($copied)) . ' hidden id' . (count($copied) === 1 ? ' is' : 's are') . ' carried by more than one folder (a copy)',
                $sample . '. A link to such a folder, ' . ($anyUnl ? 'and the photo links of an Only me one, ' : '') . 'open nothing until it is told apart: remove the copy, or delete the .gallery-items.php inside the copy so it gets an id of its own (its captions and settings go with that file).');
        }
        $bk = media_tidy_backups($dir, $files);
        $bkN = is_array($bk) ? (isset($bk['count']) ? (int) $bk['count'] : count($bk)) : 0;
        if ($bkN > 0) $add('Left behind', 'info', number_format($bkN) . ' backup' . ($bkN === 1 ? '' : 's') . ' from Tidy up saved locations', 'Copies of folder data from before a tidy-up. They stay until you delete them in Prepare media, once you are sure.', ['site', 'media-panel', '→ Prepare media']);
    }
    return $rows;
}

