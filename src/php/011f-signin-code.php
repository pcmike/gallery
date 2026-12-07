/* -----------------------------------------------------------------------
 * Sign in another device with a code. For a browser where passkeys can't be used (a car's browser, an older computer): on a device that is
 * signed in, Settings > Signing in > Sign in another device asks Confirm it's you (a passkey, the device checking the person), then shows six
 * digits. Typed into the sign-in box on the other browser within 30 seconds, they sign it in as the owner, once, for four hours (not renewed by
 * use, whatever "Stay signed in" says). Only one code lives at a time (a new one ends the old one), five wrong tries from anywhere end it, and
 * each try counts against that address's sign-in throttle as a wrong password does. An admin password has a letter in it, so six digits typed
 * into the box are always a code, never a password. The code is kept only as a keyed hash (the install's secret), in a guarded data file.
 * ----------------------------------------------------------------------- */

/** How long a code lasts (seconds), how many wrong tries end it, and how long a browser it signs in stays signed in (hours). Functions, not
 *  constants: a route can answer before this part of the file has run. */
function signin_code_seconds() { return 30; }
function signin_code_tries() { return 5; }
function signin_code_hours() { return 4; }

function signin_code_path() {
    return __DIR__ . '/.gallery-signin-code.php';
}

/** Is what was typed into the sign-in box shaped like a code (six digits; spaces and hyphens between them are allowed, as the code is shown "123 456")? */
function signin_code_shape($typed) {
    return is_string($typed) && preg_match('/^[0-9]{6}$/D', signin_code_digits($typed)) === 1;
}

/** The digits of what was typed, without the spaces and hyphens a person may type between them. */
function signin_code_digits($typed) {
    return str_replace([' ', '-', "\u{00A0}"], '', trim((string) $typed));
}

function signin_code_hash($code) {
    return hash_hmac('sha256', 'signin-code|' . $code, install_secret(true));
}

/** A new code, replacing any other: [the six digits, when it ends], or null when it could not be kept (the folder is not writable). */
function signin_code_make() {
    if (install_secret(true) === '') return null;
    $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $exp = time() + signin_code_seconds();
    $id = bin2hex(random_bytes(8));   // (its id, for the window that shows it to ask whether it was used: see signin_code_status)
    $rec = ['h' => signin_code_hash($code), 'exp' => $exp, 'tries' => 0, 'id' => $id];
    $before = !empty($GLOBALS['__data_write_failed']); $GLOBALS['__data_write_failed'] = false;
    json_file_update(signin_code_path(), [], function (&$d) use ($rec) { $d = $rec; });
    $failed = !empty($GLOBALS['__data_write_failed']); $GLOBALS['__data_write_failed'] = $before || $failed;
    return $failed ? null : [$code, $exp, $id];
}

/** Ends the code that is waiting, if there is one. */
function signin_code_cancel() {
    if (is_file(signin_code_path()) && !is_link(signin_code_path())) json_file_update(signin_code_path(), [], function (&$d) { $d = []; });
}

/** Does $typed match the code that is waiting? A match uses it up; a wrong one counts against it (the fifth ends it); an ended one is
 *  cleared. Under the data file's lock, so two tries at once can't both use one code. */
function signin_code_take($typed) {
    if (!signin_code_shape($typed) || !is_file(signin_code_path()) || is_link(signin_code_path())) return false;
    $typed = signin_code_digits($typed);
    $ok = false;
    $before = !empty($GLOBALS['__data_write_failed']); $GLOBALS['__data_write_failed'] = false;
    json_file_update(signin_code_path(), [], function (&$d) use ($typed, &$ok) {
        if (!is_string($d['h'] ?? null)) { if (!isset($d['used'])) $d = []; return; }   // (none waiting; a used one's note stays for its maker to see, see signin_code_status)
        if ((int) ($d['exp'] ?? 0) <= time() || (int) ($d['tries'] ?? 0) >= signin_code_tries()) { $d = []; return; }
        if (hash_equals($d['h'], signin_code_hash($typed))) { $ok = true; $d = ['used' => time(), 'id' => (string) ($d['id'] ?? '')]; return; }   // (used up; only a note that it was used is left)
        $d['tries'] = (int) ($d['tries'] ?? 0) + 1;
        if ($d['tries'] >= signin_code_tries()) $d = [];
    });
    $failed = !empty($GLOBALS['__data_write_failed']); $GLOBALS['__data_write_failed'] = $before || $failed;
    return $ok && !$failed;   // (a code whose use could not be written down is not used: it would still be there to use again)
}

/** What became of the code with this id, for the window that shows it (the owner's page only): 'waiting', 'used' (another browser signed in
 *  with it) or 'ended' (it ran out, was ended, failed five times, or a newer code replaced it). */
function signin_code_status($id) {
    if (!is_string($id) || !preg_match('/^[0-9a-f]{16}$/D', $id) || !is_file(signin_code_path()) || is_link(signin_code_path())) return 'ended';
    $d = json_file_read(signin_code_path(), []);
    if (!hash_equals((string) ($d['id'] ?? ''), $id)) return 'ended';
    if (isset($d['used']) && !isset($d['h'])) return 'used';
    return is_string($d['h'] ?? null) && (int) ($d['exp'] ?? 0) > time() && (int) ($d['tries'] ?? 0) < signin_code_tries() ? 'waiting' : 'ended';
}
