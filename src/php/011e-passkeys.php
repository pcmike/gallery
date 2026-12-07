/* -----------------------------------------------------------------------
 * Passkeys: the owner signs in to the admin with a fingerprint, a face or a device's PIN (WebAuthn), as well as with the admin password,
 * or instead of it (PASSKEYS_ONLY). Checked here by hand, with no library: the browser's answer is read (CBOR), its site, challenge and
 * origin are compared, the person must have been verified on the device to make a passkey or to confirm a sensitive change (an ordinary sign-in
 * lets the device decide, and records whether it did), and the signature is checked with the public
 * key kept when the passkey was added (openssl). Only ES256 and RS256 keys are asked for and accepted. A passkey sign-in ends in the very
 * same step as a password sign-in (owner_signin_complete), so the session, the list of signed-in browsers (and each one's history), and the lockouts are the same.
 * The passkeys are kept in .gallery-passkeys.php beside index.php (a data file: unreadable from the web): their public keys, names and use.
 * ----------------------------------------------------------------------- */

function passkeys_path() {
    return __DIR__ . '/.gallery-passkeys.php';
}

/** Whether this server can check passkeys at all (openssl, and the hash functions it needs). */
function passkeys_supported() {
    return function_exists('openssl_verify') && function_exists('openssl_pkey_get_public') && in_array('sha256', hash_algos(), true);
}

/** Why passkeys can't be used on this request ('' when they can): browsers allow them only on HTTPS (or on localhost). */
function passkeys_unusable_reason() {
    if (!passkeys_supported()) return 'This server\'s PHP has no openssl extension, which checking a passkey needs.';
    if (!is_https_request() && !passkey_host_is_localhost()) return 'Passkeys need the gallery on HTTPS: browsers refuse them on a plain http:// address.';
    if (passkey_rp_id() === '') return 'This address is a bare IP address; browsers allow passkeys only on a name (example.com).';
    return '';
}

function passkey_host_is_localhost() {
    $h = strtolower((string) parse_url('//' . (string) ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST));
    return $h === 'localhost' || substr($h, -10) === '.localhost';
}

/** The site name a passkey belongs to: the host this page was asked for, without its port. '' for an IP address (browsers refuse those). */
function passkey_rp_id() {
    $h = strtolower((string) parse_url('//' . (string) ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST));
    if ($h === '' || filter_var(trim($h, '[]'), FILTER_VALIDATE_IP) !== false || preg_match('/^[a-z0-9.-]+$/', $h) !== 1) return '';
    return $h;
}

/** The origin a browser reports for this page: scheme, host and (when not the default) port, exactly as the browser forms it. */
function passkey_expected_origin() {
    $https = is_https_request();
    $host = strtolower((string) parse_url('//' . (string) ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST));
    $port = parse_url('//' . (string) ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_PORT);
    $o = ($https ? 'https' : 'http') . '://' . $host;
    if ($port !== null && $port !== false && !(($https && (int) $port === 443) || (!$https && (int) $port === 80))) $o .= ':' . (int) $port;
    return $o;
}

/** The stored record: ['uid' => the owner's random handle (base64url), 'keys' => [credential id (base64url) => [...]]]. */
function passkeys_read() {
    $d = json_file_read(passkeys_path(), []);
    if (!is_array($d)) $d = [];
    $keys = [];
    foreach (is_array($d['keys'] ?? null) ? $d['keys'] : [] as $id => $k) if (passkey_entry_valid($id, $k)) $keys[$id] = $k;
    return ['uid' => is_string($d['uid'] ?? null) && preg_match('/^[A-Za-z0-9_-]{22,64}$/', $d['uid']) ? $d['uid'] : '', 'keys' => $keys];
}

/** Whether a stored passkey record is one that can sign in (the shape this gallery writes). */
function passkey_entry_valid($id, $k) {
    return is_string($id) && preg_match('/^[A-Za-z0-9_-]{16,1400}$/', $id) === 1 && is_array($k) && is_string($k['pk'] ?? null) && in_array($k['alg'] ?? null, [-7, -257], true);
}

function passkeys_count() {
    static $n = null;
    if ($n === null) $n = is_file(passkeys_path()) ? count(passkeys_read()['keys']) : 0;
    return $n;
}

/** Whether the admin password is refused at the sign-in box now: PASSKEYS_ONLY is on, there is at least one passkey, and this server can
 *  check passkeys. (Without a passkey, or where none can be checked, the password works: the switch never locks the owner out by itself.) */
function passkeys_only_active() {
    return PASSKEYS_ONLY === true && ADMIN_PASSWORD !== '' && passkeys_supported() && passkeys_count() > 0;
}

function b64url_enc($bin) { return rtrim(strtr(base64_encode($bin), '+/', '-_'), '='); }
function b64url_dec($s) {
    if (!is_string($s) || preg_match('/^[A-Za-z0-9_-]*$/', $s) !== 1) return null;
    $r = base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4), true);
    return $r === false ? null : $r;
}

/** A small CBOR reader (RFC 8949): unsigned and negative integers, byte and text strings, arrays, maps, true, false, null. Nothing else
 *  (no floats, tags or indefinite lengths) appears in what WebAuthn sends, so anything else is refused. $pos moves past what was read.
 *  Throws on anything malformed. Depth is limited. */
function cbor_read($s, &$pos, $depth = 0) {
    if ($depth > 8) throw new RuntimeException('too deep');
    $len = strlen($s);
    if ($pos >= $len) throw new RuntimeException('short');
    $ib = ord($s[$pos++]); $mt = $ib >> 5; $ai = $ib & 31;
    if ($mt === 7) {
        if ($ai === 20) return false; if ($ai === 21) return true; if ($ai === 22) return null;
        throw new RuntimeException('simple');
    }
    if ($ai < 24) $val = $ai;
    elseif ($ai <= 27) {
        $n = 1 << ($ai - 24);
        if ($pos + $n > $len) throw new RuntimeException('short');
        $val = 0;
        for ($i = 0; $i < $n; $i++) { $val = $val * 256 + ord($s[$pos + $i]); }
        $pos += $n;
        if (!is_int($val) || $val < 0) throw new RuntimeException('big');
    } else throw new RuntimeException('indefinite');
    switch ($mt) {
        case 0: return $val;
        case 1: return -1 - $val;
        case 2: case 3:
            if ($val > $len - $pos) throw new RuntimeException('short');
            $str = substr($s, $pos, $val); $pos += $val;
            return $mt === 2 ? ['__bytes' => $str] : $str;
        case 4:
            if ($val > 1000) throw new RuntimeException('long');
            $a = []; for ($i = 0; $i < $val; $i++) $a[] = cbor_read($s, $pos, $depth + 1);
            return $a;
        case 5:
            if ($val > 1000) throw new RuntimeException('long');
            $m = [];
            for ($i = 0; $i < $val; $i++) {
                $k = cbor_read($s, $pos, $depth + 1);
                if (!is_int($k) && !is_string($k)) throw new RuntimeException('key');
                if (array_key_exists($k, $m)) throw new RuntimeException('dup');
                $m[$k] = cbor_read($s, $pos, $depth + 1);
            }
            return $m;
    }
    throw new RuntimeException('type');
}

function cbor_bytes($v) { return is_array($v) && count($v) === 1 && isset($v['__bytes']) && is_string($v['__bytes']) ? $v['__bytes'] : null; }

function der_len($n) {
    if ($n < 128) return chr($n);
    $b = ''; while ($n > 0) { $b = chr($n & 255) . $b; $n >>= 8; }
    return chr(0x80 | strlen($b)) . $b;
}
function der_int($bin) {
    $bin = ltrim($bin, "\0"); if ($bin === '') $bin = "\0";
    if (ord($bin[0]) & 0x80) $bin = "\0" . $bin;
    return "\x02" . der_len(strlen($bin)) . $bin;
}

/** A COSE public key (as a CBOR map) as PEM, with its algorithm: [pem, alg], or null when it isn't a key this gallery accepts
 *  (ES256 on P-256, or RS256 with a modulus of at least 2048 bits). */
function cose_key_to_pem($m) {
    if (!is_array($m)) return null;
    $kty = $m[1] ?? null; $alg = $m[3] ?? null;
    if ($kty === 2 && $alg === -7 && ($m[-1] ?? null) === 1) {
        $x = cbor_bytes($m[-2] ?? null); $y = cbor_bytes($m[-3] ?? null);
        if ($x === null || $y === null || strlen($x) !== 32 || strlen($y) !== 32) return null;
        $der = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . "\x04" . $x . $y;
    } elseif ($kty === 3 && $alg === -257) {
        $n = cbor_bytes($m[-1] ?? null); $e = cbor_bytes($m[-2] ?? null);
        $eb = ltrim((string) $e, "\0");
        if ($n === null || $e === null || strlen(ltrim($n, "\0")) < 256 || $eb === '' || strlen($eb) > 8 || !(ord($eb[strlen($eb) - 1]) & 1) || (strlen($eb) === 1 && ord($eb) < 3)) return null;   // (an odd exponent of 3 or more, as every real key has)
        $rsa = der_int($n) . der_int($e); $rsa = "\x30" . der_len(strlen($rsa)) . $rsa;
        $bits = "\x03" . der_len(strlen($rsa) + 1) . "\0" . $rsa;
        $algId = hex2bin('300d06092a864886f70d0101010500');
        $der = "\x30" . der_len(strlen($algId) + strlen($bits)) . $algId . $bits;
    } else return null;
    $pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
    $k = @openssl_pkey_get_public($pem);
    if ($k === false) return null;
    $det = openssl_pkey_get_details($k);
    if ($alg === -7 && (($det['type'] ?? -1) !== OPENSSL_KEYTYPE_EC || ($det['ec']['curve_name'] ?? '') !== 'prime256v1')) return null;
    if ($alg === -257 && (($det['type'] ?? -1) !== OPENSSL_KEYTYPE_RSA || ($det['bits'] ?? 0) < 2048)) return null;
    return [$pem, $alg];
}

/** The browser's clientDataJSON, checked: it must be of $type, carry exactly $challenge and come from this page's origin. Returns '' or why not. */
function passkey_check_client_data($json, $type, $challenge) {
    $c = json_decode((string) $json, true);
    if (!is_array($c)) return 'unreadable client data';
    if (($c['type'] ?? null) !== $type) return 'wrong type';
    $got = b64url_dec($c['challenge'] ?? null);
    if ($got === null || !is_string($challenge) || $challenge === '' || !hash_equals($challenge, $got)) return 'wrong challenge';
    if (!is_string($c['origin'] ?? null) || !hash_equals(passkey_expected_origin(), $c['origin'])) return 'wrong origin';
    if (($c['crossOrigin'] ?? false) === true) return 'cross-origin';
    return '';
}

/** authenticatorData, read: ['rp' => rpIdHash, 'flags' => int, 'count' => int, 'rest' => what follows], or null when too short. */
function passkey_auth_data($ad) {
    if (!is_string($ad) || strlen($ad) < 37) return null;
    return ['rp' => substr($ad, 0, 32), 'flags' => ord($ad[32]), 'count' => unpack('N', substr($ad, 33, 4))[1], 'rest' => substr($ad, 37)];
}

/** The common checks on authenticatorData: this site, the person present (UP), and, when $needVerified, verified on the device (UV: a
 *  fingerprint, a face or the device's password). Making a passkey and confirming a sensitive change need UV; an ordinary sign-in does not
 *  (the device verifies when it easily can, and the session records whether it did). Returns '' or why not. */
function passkey_check_auth_data($a, $needVerified = true) {
    if ($a === null) return 'short authenticator data';
    $rp = passkey_rp_id();
    if ($rp === '' || !hash_equals(hash('sha256', $rp, true), $a['rp'])) return 'another site';
    if (!($a['flags'] & 0x01)) return 'not present';
    if ($needVerified && !($a['flags'] & 0x04)) return 'not verified';
    return '';
}

/** A fresh one-time challenge, kept in the session under $slot with the time; it is used once (taken out on the first answer) and only for five minutes. */
function passkey_new_challenge($slot) {
    $c = random_bytes(32);
    $_SESSION['pk_' . $slot] = [b64url_enc($c), time()];
    return $c;
}
function passkey_take_challenge($slot) {
    $v = $_SESSION['pk_' . $slot] ?? null;
    unset($_SESSION['pk_' . $slot]);
    if (!is_array($v) || !is_string($v[0] ?? null) || !is_int($v[1] ?? null) || time() - $v[1] > 300 || time() < $v[1]) return '';
    return (string) b64url_dec($v[0]);
}

/** A sign-in challenge that needs no session (so a visitor to the sign-in page makes nothing on the server): the time, 16 random bytes and a
 *  keyed MAC over both and this site's name, with the install's secret. Any number can be open at once (two tabs work), each is good for five
 *  minutes, and each is used once (passkey_challenge_use). */
function passkey_signin_challenge() {
    $t = pack('J', time()); $r = random_bytes(16);
    return $t . $r . substr(hash_hmac('sha256', 'pk-signin|' . passkey_rp_id() . '|' . $t . $r, install_secret(true), true), 0, 16);
}
/** Whether $c is a sign-in challenge this gallery made for this site in the last five minutes (not yet looked at for use). */
function passkey_signin_challenge_ok($c) {
    if (!is_string($c) || strlen($c) !== 40 || install_secret() === '') return false;
    $t = substr($c, 0, 8); $r = substr($c, 8, 16);
    if (!hash_equals(substr(hash_hmac('sha256', 'pk-signin|' . passkey_rp_id() . '|' . $t . $r, install_secret(), true), 0, 16), substr($c, 24, 16))) return false;
    $age = time() - unpack('J', $t)[1];
    return $age >= -5 && $age <= 300;
}
function passkey_used_path() { return __DIR__ . '/.gallery-passkeys-used.php'; }
/** Marks a sign-in challenge used; false when it already was (or the list is full of live ones: then nothing more is accepted for a few minutes,
 *  which fails closed). Kept for five minutes each, at most 2000. */
function passkey_challenge_use($c) {
    $h = substr(hash('sha256', $c), 0, 32); $now = time(); $fresh = false;
    json_file_update(passkey_used_path(), [], function (&$d) use ($h, $now, &$fresh) {
        if (!is_array($d)) $d = [];
        foreach ($d as $k => $exp) if (!is_int($exp) || $exp < $now) unset($d[$k]);
        if (isset($d[$h]) || count($d) >= 2000) return;
        $d[$h] = $now + 310; $fresh = true;
    });
    return $fresh && empty($GLOBALS['__data_write_failed']);
}

/** Where a passkey is kept, from its maker's id (AAGUID), for the list: only well-known ones; '' when it doesn't say or isn't known. */
function passkey_provider_name($aaguidHex) {
    return [
        'fbfc3007154e4ecc8c0b6e020557d7bd' => 'iCloud Keychain', 'dd4ec289e01d41c9bb8970fa845d4bf2' => 'iCloud Keychain',
        'ea9b8d664d011d213ce4b6b48cb575d4' => 'Google Password Manager', 'adce000235bcc60a648b0b25f1f05503' => 'Chrome on Mac',
        'bada5566a7aa401fbd9645619a55120d' => '1Password', 'd548826e79b4db40a3d811116f7e8349' => 'Bitwarden',
        '531126d6e717415c93203d9aa6981239' => 'Dashlane', '53414d53554e47000000000000000000' => 'Samsung Pass',
        '08987058cadc4b81b6e130de50dcbe96' => 'Windows Hello', '9ddd1817af5a4672a2b93e3dd95000a9' => 'Windows Hello', '6028b017b1d44c02b4b3afcdafc96bb2' => 'Windows Hello',
    ][strtolower((string) $aaguidHex)] ?? '';
}

/** What the browser needs to make a passkey (navigator.credentials.create), for the signed-in owner. Makes the owner's handle on first use. */
function passkey_registration_options() {
    $uid = passkeys_read()['uid'];
    if ($uid === '') {
        $new = b64url_enc(random_bytes(32));
        json_file_update(passkeys_path(), [], function (&$d) use ($new, &$uid) {
            if (!is_array($d)) $d = [];
            if (!is_string($d['uid'] ?? null) || $d['uid'] === '') $d['uid'] = $new;
            $uid = $d['uid'];
            if (!is_array($d['keys'] ?? null)) $d['keys'] = [];
        });
        if (!empty($GLOBALS['__data_write_failed'])) return null;
    }
    $title = function_exists('gallery_title_early') ? gallery_title_early(__DIR__) : '';
    return [
        'challenge' => b64url_enc(passkey_new_challenge('reg')),
        'rp' => ['id' => passkey_rp_id(), 'name' => $title !== '' ? text_clip($title, 60) : 'Gallery'],
        'user' => ['id' => $uid, 'name' => ($who = ($title !== '' ? text_clip($title, 50) : 'Gallery') . ' admin'), 'displayName' => $who],   // (what the device lists the passkey as: the gallery's title and "admin", e.g. "Photos admin")
        'pubKeyCredParams' => [['type' => 'public-key', 'alg' => -7], ['type' => 'public-key', 'alg' => -257]],
        'authenticatorSelection' => ['residentKey' => 'required', 'requireResidentKey' => true, 'userVerification' => 'required'],
        'attestation' => 'none',
        'timeout' => 120000,
        'excludeCredentials' => array_map(fn ($id) => ['type' => 'public-key', 'id' => $id], array_keys(passkeys_read()['keys'])),
    ];
}

/** Checks a new passkey from the browser (its clientDataJSON and attestationObject, base64url) and keeps it. Returns ['ok' => true, 'id' => ...]
 *  or ['ok' => false, 'text' => why]. The attestation statement is not looked at (none was asked for): the key is the one in the
 *  authenticator data, which the browser made for this site and this challenge. */
function passkey_register($clientDataB64, $attObjB64) {
    $challenge = passkey_take_challenge('reg');
    if ($challenge === '') return ['ok' => false, 'text' => 'That took too long or was already used: press Add again.'];
    $cd = b64url_dec($clientDataB64); $ao = b64url_dec($attObjB64);
    if ($cd === null || $ao === null || strlen($cd) > 4096 || strlen($ao) > 16384) return ['ok' => false, 'text' => 'The browser\'s answer couldn\'t be read.'];
    if (($why = passkey_check_client_data($cd, 'webauthn.create', $challenge)) !== '') return ['ok' => false, 'text' => 'The browser\'s answer doesn\'t match this page (' . $why . ').'];
    try { $p = 0; $att = cbor_read($ao, $p); } catch (Throwable $e) { return ['ok' => false, 'text' => 'The browser\'s answer couldn\'t be read.']; }
    $ad = is_array($att) ? cbor_bytes($att['authData'] ?? null) : null;
    $a = passkey_auth_data($ad);
    if (($why = passkey_check_auth_data($a)) !== '') return ['ok' => false, 'text' => $why === 'not verified' ? 'The device didn\'t check that it was you (a fingerprint, a face or its PIN): passkeys here need that.' : 'The browser\'s answer doesn\'t match this page (' . $why . ').'];
    if (!($a['flags'] & 0x40) || strlen($a['rest']) < 18) return ['ok' => false, 'text' => 'The browser\'s answer holds no new passkey.'];
    $aaguid = bin2hex(substr($a['rest'], 0, 16));
    $idLen = unpack('n', substr($a['rest'], 16, 2))[1];
    if ($idLen < 16 || $idLen > 1023 || strlen($a['rest']) < 18 + $idLen + 1) return ['ok' => false, 'text' => 'The browser\'s answer couldn\'t be read.'];
    $credId = substr($a['rest'], 18, $idLen);
    $kp = 0; $keyBytes = substr($a['rest'], 18 + $idLen);
    try { $cose = cbor_read($keyBytes, $kp); } catch (Throwable $e) { return ['ok' => false, 'text' => 'The browser\'s answer couldn\'t be read.']; }
    $pk = cose_key_to_pem($cose);
    if ($pk === null) return ['ok' => false, 'text' => 'That device offered a kind of key this gallery doesn\'t accept.'];
    $id = b64url_enc($credId); $now = time(); $ip = client_ip();
    $provider = passkey_provider_name($aaguid);
    $exists = false;
    json_file_update(passkeys_path(), [], function (&$d) use ($id, $pk, $a, $aaguid, $now, $ip, $provider, &$exists) {
        if (!is_array($d)) $d = [];
        if (!is_array($d['keys'] ?? null)) $d['keys'] = [];
        if (isset($d['keys'][$id])) { $exists = true; return; }
        if (count($d['keys']) >= 20) { $exists = true; return; }
        $d['keys'][$id] = ['pk' => $pk[0], 'alg' => $pk[1], 'count' => $a['count'], 'aaguid' => $aaguid, 'name' => $provider !== '' ? $provider : 'Passkey', 'made' => $now, 'madeIp' => $ip, 'used' => 0];
    });
    if (!empty($GLOBALS['__data_write_failed'])) return ['ok' => false, 'text' => data_write_failure_text('the gallery\'s folder')];
    if ($exists) return ['ok' => false, 'text' => count(passkeys_read()['keys']) >= 20 ? 'Twenty passkeys is the most the gallery keeps: remove one first.' : 'That passkey is already in the list.'];
    return ['ok' => true, 'id' => $id, 'name' => $provider !== '' ? $provider : 'Passkey', 'provider' => $provider];
}

/** Checks an answer from the browser (a passkey used) against the kept passkeys. Returns the passkey's id, or '' when it doesn't check out. Never says
 *  why to the visitor (the page answers as for a wrong password); the reason is left in $why for the tests. $mode 'signin': the challenge is one
 *  of the sign-in page's (signed, five minutes, used once) and the person need not have been verified; $mode 'confirm': the challenge is this
 *  admin session's own and the person must have been verified (a sensitive change). $verified says whether the device verified the person. */
function passkey_verify_assertion($idB64, $clientDataB64, $authDataB64, $sigB64, &$why = null, $mode = 'signin', &$verified = null) {
    $verified = false;
    $cd = b64url_dec($clientDataB64); $ad = b64url_dec($authDataB64); $sig = b64url_dec($sigB64);
    if (!is_string($idB64) || $cd === null || $ad === null || $sig === null || strlen($cd) > 4096 || strlen($ad) > 4096 || strlen($sig) > 1024) { $why = 'unreadable'; return ''; }
    // The challenge the browser signed. Sign-in: one this gallery made for this site in the last five minutes, used once; a stale or used one is
    // no guess at anything (a page left open, a second tab): $why 'challenge', which the route does not count against the lockout. Confirm: the
    // one this session was given, taken out on the first answer.
    if ($mode === 'confirm') {
        $challenge = passkey_take_challenge('confirm');
        if ($challenge === '') { $why = 'challenge'; return ''; }
    } else {
        $cj = json_decode((string) $cd, true);
        $challenge = is_array($cj) ? b64url_dec($cj['challenge'] ?? null) : null;
        if (!passkey_signin_challenge_ok($challenge) || !passkey_challenge_use($challenge)) { $why = 'challenge'; return ''; }
    }
    $keys = passkeys_read()['keys'];
    if (!isset($keys[$idB64])) { $why = 'unknown passkey'; return ''; }
    $k = $keys[$idB64];
    if (($why = passkey_check_client_data($cd, 'webauthn.get', $challenge)) !== '') return '';
    $a = passkey_auth_data($ad);
    if (($why = passkey_check_auth_data($a, $mode === 'confirm')) !== '') return '';
    $pub = @openssl_pkey_get_public($k['pk']);
    if ($pub === false || openssl_verify($ad . hash('sha256', $cd, true), $sig, $pub, OPENSSL_ALGO_SHA256) !== 1) { $why = 'bad signature'; return ''; }
    // A counter that went backwards means a copy of the key is in use somewhere: refused. (Passkeys that sync between devices always say 0.)
    $was = (int) ($k['count'] ?? 0);
    if ($a['count'] !== 0 || $was !== 0) {
        if ($a['count'] <= $was) { $why = 'counter'; return ''; }
    }
    $now = time(); $ip = client_ip(); $cc = function_exists('geo_country') ? geo_country($ip) : '';
    json_file_update(passkeys_path(), [], function (&$d) use ($idB64, $a, $now, $ip, $cc) {
        if (!isset($d['keys'][$idB64]) || !is_array($d['keys'][$idB64])) return;
        $d['keys'][$idB64]['count'] = max((int) ($d['keys'][$idB64]['count'] ?? 0), $a['count']);
        $d['keys'][$idB64]['used'] = $now; $d['keys'][$idB64]['usedIp'] = $ip; $d['keys'][$idB64]['usedCc'] = $cc;
    });
    $why = ''; $verified = (bool) ($a['flags'] & 0x04);
    return $idB64;
}

/** The ?reveal&pk=… requests of the sign-in page: 'challenge' (GET: a fresh challenge, the same answer whether or not any passkey exists, so the
 *  page says nothing about it) and 'signin' (POST: the browser's answer; signed in as the owner, or the same refusal as a wrong password). JSON. */
function passkey_signin_route($dir) {
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store');
    $step = (string) ($_GET['pk'] ?? '');
    if (ADMIN_PASSWORD === '' || passkeys_unusable_reason() !== '') { echo json_encode(['ok' => false]); return; }
    $ip = client_ip();
    if ($step === 'challenge' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {   // (no session: nothing is made on the server for a visitor)
        echo json_encode(['ok' => true, 'challenge' => b64url_enc(passkey_signin_challenge()), 'rpId' => passkey_rp_id()]);
        return;
    }
    if ($step !== 'signin' || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { http_response_code(400); echo json_encode(['ok' => false]); return; }
    // Only the gallery's own page may send a sign-in (a form or script on another site is refused before anything is looked at).
    $site = $_SERVER['HTTP_SEC_FETCH_SITE'] ?? null;
    if ($site !== null && $site !== 'same-origin') { http_response_code(403); echo json_encode(['ok' => false]); return; }
    if (!login_throttle_allows($dir, 'admin', $ip)) { http_response_code(429); echo json_encode(['ok' => false, 'wait' => login_throttle_wait($dir, 'admin', $ip)]); return; }
    $in = json_decode((string) file_get_contents('php://input', false, null, 0, 65536), true);
    $why = ''; $verified = false;
    $id = is_array($in) ? passkey_verify_assertion($in['id'] ?? null, $in['clientDataJSON'] ?? null, $in['authenticatorData'] ?? null, $in['signature'] ?? null, $why, 'signin', $verified) : '';
    if ($id === '') {
        if ($why !== 'challenge') login_throttle_record_failure($dir, 'admin', $ip);   // (a stale or used challenge is no guess: a page left open, a second tab)
        echo json_encode(['ok' => false, 'again' => $why === 'challenge']);
        return;
    }
    owner_signin_complete($dir, $verified);   // (a passkey the device let through without checking it was you signs in, but doesn't count for the sensitive changes)
    echo json_encode(['ok' => true, 'to' => './' . login_return_query()]);
}

/** The passkeys of Settings > Signing in, for the page: newest first. */
function passkeys_for_page() {
    $out = [];
    foreach (passkeys_read()['keys'] as $id => $k) {
        $prov = passkey_provider_name((string) ($k['aaguid'] ?? '')); $made = (int) ($k['made'] ?? 0); $used = (int) ($k['used'] ?? 0); $cc = (string) ($k['usedCc'] ?? '');
        $sub = ($prov !== '' && $prov !== ($k['name'] ?? '') ? $prov . ' · ' : '') . 'added ' . date('M j, Y', $made) . ' · '
             . ($used ? 'last used ' . date('M j, Y, H:i', $used) . ($cc !== '' ? ' from ' . visit_country_name($cc) : '') : 'never used');
        $out[] = ['id' => $id, 'name' => text_clip((string) ($k['name'] ?? 'Passkey'), 60), 'provider' => $prov, 'made' => $made, 'sub' => $sub];
    }
    usort($out, fn ($x, $y) => $y['made'] <=> $x['made']);
    return $out;
}

/** True when this admin session proved it is the owner in the last fifteen minutes: the password typed, or a passkey the device verified (a
 *  fingerprint, a face or the device's password), at sign-in or by Confirm it's you. Not a browser that was only remembered, and not a passkey
 *  let through with one click: adding or removing a passkey and the passkeys-only switch need it, so a session at an unattended device can't. */
function owner_signin_is_fresh() {
    return is_int($_SESSION['signin_fresh'] ?? null) && time() - $_SESSION['signin_fresh'] <= 900 && $_SESSION['signin_fresh'] <= time();
}

/** The answer to a sensitive change asked for without a recent proof: says why, and whether a passkey here can give that proof now (the page then
 *  asks the device, with Confirm it's you, and tries again). */
function passkey_needs_confirm($text, array $more = []) {
    $can = passkeys_unusable_reason() === '' && count(passkeys_read()['keys']) > 0;
    admin_json_exit(['ok' => false, 'confirm' => $can, 'text' => $can ? 'Confirm it\'s you first (your fingerprint, face or device password).' : $text] + $more);
}

/** Settings > Signing in: the passkey buttons (answer JSON and end the request). */
function passkey_admin_action($action) {
    $why = passkeys_unusable_reason();
    if ($action === 'passkey_confirm_begin') {   // Confirm it's you: a passkey used again, the device must verify the person; this session's own challenge
        if ($why !== '' || !passkeys_read()['keys']) admin_json_exit(['ok' => false, 'text' => $why !== '' ? $why : 'There is no passkey to confirm with: sign out and sign in again with the password.']);
        admin_json_exit(['ok' => true, 'options' => ['challenge' => b64url_enc(passkey_new_challenge('confirm')), 'rpId' => passkey_rp_id(), 'userVerification' => 'required', 'timeout' => 120000,
            'allowCredentials' => array_map(fn ($kid) => ['type' => 'public-key', 'id' => $kid], array_keys(passkeys_read()['keys']))]]);
    }
    if ($action === 'passkey_confirm_finish') {
        $cwhy = ''; $cver = false;
        $cid = $why === '' ? passkey_verify_assertion($_POST['id'] ?? null, $_POST['clientDataJSON'] ?? null, $_POST['authenticatorData'] ?? null, $_POST['signature'] ?? null, $cwhy, 'confirm', $cver) : '';
        if ($cid === '' || !$cver) admin_json_exit(['ok' => false, 'text' => $cwhy === 'not verified' ? 'Your device didn\'t check that it was you, so nothing was confirmed.' : 'That didn\'t confirm it: try again.']);
        session_regenerate_id(true);   // (a new session id, as at a sign-in: a copy of this session's cookie taken earlier stays unproven)
        $_SESSION['signin_fresh'] = time();
        if (($_POST['purpose'] ?? '') === 'code') $_SESSION['code_ok'] = time();   // (a confirm made for a code, and for nothing else, lets one code be made: see passkey_code_make)
        admin_json_exit(['ok' => true, 'text' => 'Confirmed.']);
    }
    // Sign in another device: one code, after a Confirm it's you made for it (a passkey, the device checking the person) in the last two minutes.
    if ($action === 'passkey_code_make') {
        if ($why !== '' || !passkeys_read()['keys']) admin_json_exit(['ok' => false, 'text' => $why !== '' ? $why : 'Add a passkey first: a code is made after you confirm it\'s you with one.']);
        $ok = is_int($_SESSION['code_ok'] ?? null) && time() - $_SESSION['code_ok'] <= 120 && $_SESSION['code_ok'] <= time();
        if (!$ok) passkey_needs_confirm('Confirm it\'s you with a passkey first.');
        unset($_SESSION['code_ok']);   // (one confirm, one code)
        $made = signin_code_make();
        if ($made === null) admin_json_exit(['ok' => false, 'text' => data_write_failure_text('the gallery\'s folder')]);
        admin_json_exit(['ok' => true, 'code' => $made[0], 'left' => $made[1] - time(), 'id' => $made[2]]);
    }
    if ($action === 'passkey_code_status') admin_json_exit(['ok' => true, 'state' => signin_code_status((string) ($_POST['id'] ?? ''))]);   // (the code's window asks, every couple of seconds while it shows one: used, so it can close)
    if ($action === 'passkey_code_cancel') {
        signin_code_cancel();
        admin_json_exit(['ok' => true, 'text' => 'Code ended.']);
    }
    if ($action === 'passkey_reg_begin') {
        if ($why !== '') admin_json_exit(['ok' => false, 'text' => $why]);
        if (!owner_signin_is_fresh()) passkey_needs_confirm('For safety, adding a passkey needs a sign-in in the last 15 minutes. Sign out, sign in again, then press Add.', ['fresh' => false]);
        $o = passkey_registration_options();
        if ($o === null) admin_json_exit(['ok' => false, 'text' => data_write_failure_text('the gallery\'s folder')]);
        admin_json_exit(['ok' => true, 'options' => $o]);
    }
    if ($action === 'passkey_reg_finish') {
        if ($why !== '') admin_json_exit(['ok' => false, 'text' => $why]);
        // (no new check of the 15 minutes here: the challenge being answered was only handed out under them, is this session's own and lasts five
        // minutes, so a passkey the device has just made is not left unused because the minutes ran out in between)
        $r = passkey_register($_POST['clientDataJSON'] ?? null, $_POST['attestationObject'] ?? null);
        admin_json_exit($r + ['list' => passkeys_for_page(), 'only' => passkey_only_text(PASSKEYS_ONLY === true, count(passkeys_read()['keys']))]);
    }
    $id = (string) ($_POST['id'] ?? '');
    if ($action === 'passkey_rename') {
        if (!owner_signin_is_fresh()) passkey_needs_confirm('For safety, renaming a passkey needs a sign-in in the last 15 minutes. Sign out, sign in again, then rename it.', ['list' => passkeys_for_page()]);   // (names decide which one you remove)
        $name = trim(preg_replace('/\s+/u', ' ', (string) ($_POST['name'] ?? '')));
        if (preg_match('/^.{1,60}$/u', $name) !== 1) admin_json_exit(['ok' => false, 'text' => 'A name of 1 to 60 characters, please.']);
        $found = false;
        json_file_update(passkeys_path(), [], function (&$d) use ($id, $name, &$found) { if (isset($d['keys'][$id]) && is_array($d['keys'][$id])) { $d['keys'][$id]['name'] = $name; $found = true; } });
        if (!empty($GLOBALS['__data_write_failed'])) admin_json_exit(['ok' => false, 'text' => data_write_failure_text('the gallery\'s folder')]);
        admin_json_exit(['ok' => $found, 'text' => $found ? 'Renamed.' : 'That passkey is no longer in the list.', 'list' => passkeys_for_page()]);
    }
    if ($action === 'passkey_remove') {
        if (!owner_signin_is_fresh()) passkey_needs_confirm('For safety, removing a passkey needs a sign-in in the last 15 minutes. Sign out, sign in again, then remove it.', ['list' => passkeys_for_page()]);
        $gone = null; $refused = false;
        json_file_update(passkeys_path(), [], function (&$d) use ($id, &$gone, &$refused) {
            if (!isset($d['keys'][$id])) return;
            $valid = 0; foreach ((array) ($d['keys'] ?? []) as $kid => $k) if (passkey_entry_valid($kid, $k)) $valid++;
            if (PASSKEYS_ONLY === true && $valid <= 1 && passkey_entry_valid($id, $d['keys'][$id])) { $refused = true; return; }   // (the last way in while the password is refused)
            $gone = $d['keys'][$id]; unset($d['keys'][$id]);
        });
        if ($refused) admin_json_exit(['ok' => false, 'text' => 'This is your only passkey and Sign in with passkeys only is on, so it can\'t be removed: turn that off first, or add another passkey.', 'list' => passkeys_for_page()]);
        if (!empty($GLOBALS['__data_write_failed'])) admin_json_exit(['ok' => false, 'text' => data_write_failure_text('the gallery\'s folder')]);
            admin_json_exit(['ok' => true, 'text' => is_array($gone) ? 'Removed.' : 'It was already gone.', 'list' => passkeys_for_page(), 'only' => passkey_only_text(PASSKEYS_ONLY === true, count(passkeys_read()['keys']))]);
    }
    if ($action === 'passkeys_only') {
        $on = ($_POST['on'] ?? '') === '1';
        if ($on && ($why !== '' || count(passkeys_read()['keys']) < 1)) admin_json_exit(['ok' => false, 'text' => $why !== '' ? $why : 'Add a passkey first: this can only be turned on while you have one.']);
        if (!owner_signin_is_fresh()) passkey_needs_confirm($on ? 'For safety, turning this on needs a sign-in in the last 15 minutes. Sign out, sign in again, then turn it on.' : 'For safety, letting the password back in needs a sign-in in the last 15 minutes. Sign out, sign in again with your passkey, then turn this off.');
        $err = gallery_config_merge(['PASSKEYS_ONLY' => $on ? true : null]);
        if ($err !== '') admin_json_exit(['ok' => false, 'text' => $err]);
        // A script that sent the admin password keeps a one-hour token: it ends now, as the password no longer gets in.
        if ($on && is_file(browsers_path())) json_file_update(browsers_path(), [], function (&$d) { foreach ((array) $d as $h => $r) if (is_array($r) && ($r['via'] ?? '') === 'script' && ($r['kind'] ?? '') === 'owner') unset($d[$h]); });
        admin_json_exit(['ok' => true, 'on' => $on, 'hash' => md5(is_file(gallery_config_path()) ? (string) file_get_contents(gallery_config_path()) : ''), 'only' => passkey_only_text($on, count(passkeys_read()['keys'])), 'text' => $on ? 'On: the admin password is refused at the sign-in box.' : 'Off: the admin password works again.']);
    }
    admin_json_exit(['ok' => false, 'text' => 'Unknown choice.']);
}

/** The one step every owner sign-in ends in (the admin password at ?admin or at ?reveal, or a passkey): a fresh admin session (a new id), the
 *  browser's token, the lockout cleared, and the time of the sign-in (owner_signin_is_fresh). */
function owner_signin_complete($dir, $verified = true, $byCode = false) {   // ($verified: false for a passkey the device let through without checking the person)
    admin_start_session();
    session_regenerate_id(true);
    $_SESSION['admin_auth'] = admin_session_marker();
    if ($verified) $_SESSION['signin_fresh'] = time(); else unset($_SESSION['signin_fresh']);
    login_throttle_record_success($dir, 'admin', client_ip());
    set_admin_reveal_cookie(null, $byCode, true);
    admin_session_bind(true);
}
