/** The "Map" section of a folder's (or the gallery's) settings: whether its page
 *  shows a map of its own photos, and how close photos must be to share a pin.
 *  Both are per page; a blank radius means the site-wide setting. */
function render_admin_map_form($itemsHere, $csrfToken, $isRoot, $dir = null, $adminFolderPath = null) {
    $esc = function ($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); };
    $mapFlag = $isRoot ? null : folder_map_resolve($dir, $adminFolderPath);   // (this folder's own choice, or the one it takes from the folder above)
    $radFlag = $isRoot ? null : folder_map_radius_resolve($dir, $adminFolderPath);
    $on = $isRoot ? (($itemsHere['mapEnabled'] ?? null) !== false) : $mapFlag['on'];
    $radius = $itemsHere['mapRadius'] ?? null;   // (the folder's own value; blank follows the folder above, else the default)
    $radiusShown = $isRoot ? MAP_CLUSTER_RADIUS_MILES : $radFlag['value'];
?>
    <?php if (ENABLE_PHOTO_LOCATION): ?>
      <form method="post" class="instant-form map-form">
        <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>">
        <input type="hidden" name="action" value="save_map_settings">
        <input type="hidden" name="map_enabled" value="0">
        <div class="instant-row">
          <label class="switch<?= !$isRoot && $mapFlag['own'] === null ? ' following' : '' ?>"><input type="checkbox" name="map_enabled" value="1" aria-label="Show a map of <?= $isRoot ? 'the whole gallery' : 'this folder' ?>" <?= $on ? 'checked' : '' ?>><span class="slider"></span></label>
          <span class="instant-label">Show a map of <?= $isRoot ? 'the whole gallery on its front page' : 'this folder\'s photos on its page' ?></span>
          <span class="rowstate" role="status" aria-live="polite"></span>
        </div>
        <?php if (!$isRoot) render_admin_flag_source($csrfToken, 'save_map_settings', 'map_enabled', $mapFlag, $isRoot, $dir, folder_map_inherited($dir, $adminFolderPath)['on']); ?>
        <div class="warn-note">Visitors' browsers load code from cdnjs and tiles from OpenStreetMap, so those sites see the visit. Only photos with a visible location are plotted.</div>
        <p class="hint" style="margin:0 0 10px;"><?= $isRoot ? 'Covers every photo in the gallery with a visible location.' : 'Covers this folder\'s photos and subfolders with a visible location (needs this folder\'s location switch). Folders under it that have not chosen show a map too; one of them can switch it off for itself.' ?></p>
        <?php // Pin grouping is part of the map: set in under it, and only there while the map is on. ?>
        <div class="map-sub"<?= $on ? '' : ' hidden' ?>>
          <div class="field" style="max-width:300px;">
            <label>Pin grouping (miles)</label>
            <input type="number" name="map_radius" aria-label="Pin grouping (miles)" min="0" max="10000" step="any" value="<?= $radius === null ? '' : $esc($radius) ?>" placeholder="<?= $esc($radiusShown) ?>">
            <span class="rowstate" role="status" aria-live="polite"></span>
          </div>
          <p class="hint">Photos closer than this always share one numbered pin; pressing it zooms in (pins that would overlap on screen also merge until you zoom in). <strong>0 turns grouping off.</strong> <?php if ($isRoot): ?>Blank uses the default (<?= $esc(MAP_CLUSTER_RADIUS_MILES) ?>).<?php elseif ($radFlag['from'] !== null && !$radFlag['own']): ?>Blank follows <?= $esc($radFlag['from']) ?> (<?= $esc($radFlag['value']) ?>), the folder above that has one.<?php else: ?>Blank follows the folder above that has a value, else the default (<?= $esc(MAP_CLUSTER_RADIUS_MILES) ?>).<?php endif; ?></p>
        </div>
        <div class="nojs-only"><button type="submit" class="secondary">Save map settings</button></div>
      </form>
    <?php endif; ?>
<?php
}

/** The identity form — title, dates, description (and position, for a
 *  folder) — shared by a folder's settings and the gallery's own, so the root
 *  is configured the same way a folder is. */
/** A date span as a person would write it: "Oct 11th, 2026" for one day, "Oct 1-11th, 2026" inside one month, and
 *  "12/30/2025 - 10/09/2026" when it crosses a month. */
function format_date_range($min, $max) {
    $ordinal = function ($n) {
        $n = (int) $n;
        $suffix = ($n % 100 >= 11 && $n % 100 <= 13) ? 'th' : ([1 => 'st', 2 => 'nd', 3 => 'rd'][$n % 10] ?? 'th');
        return $n . $suffix;
    };
    if (gmdate('Y-m', $min) === gmdate('Y-m', $max)) {
        $month = gmdate('M', $min);
        $year = gmdate('Y', $min);
        $d1 = (int) gmdate('j', $min);
        $d2 = (int) gmdate('j', $max);
        return $d1 === $d2 ? $month . ' ' . $ordinal($d1) . ', ' . $year : $month . ' ' . $d1 . '-' . $ordinal($d2) . ', ' . $year;
    }
    return gmdate('m/d/Y', $min) . ' - ' . gmdate('m/d/Y', $max);
}

/**
 * What dates do a folder's photos span? Offered to the admin as a suggestion for the folder's Dates field and never
 * published unless they save it. Uses each photo's own capture date (JPEG or HEIC) when it has one, else the file's modified date.
 * Looks at no more than $cap photos, so a huge folder can't slow the admin down. Returns null with nothing to go on.
 */
function suggest_folder_dates($dir, $fileList, $cap = 300) {
    $times = [];
    $fromExif = 0;
    $looked = 0;
    foreach ($fileList as $f) {
        if (is_video_file($f)) continue;
        if (++$looked > $cap) break;
        $real = resolve_real_path($dir, $f);
        if (!$real || !is_file($real)) continue;
        // The capture date the gallery already recorded for this file, else read from the file now (a JPEG's or a HEIC's EXIF).
        $rec = media_meta_load(containing_folder_real_path($dir, $f))[basename($f)] ?? null;
        $t = media_meta_fresh($rec, $real) ? ($rec['t'] ?? null) : media_capture_time($real);
        if (is_int($t)) $fromExif++; else $t = null;
        if ($t === null) $t = @filemtime($real) ?: null;
        if ($t !== null) $times[] = $t;
    }
    if (!$times) return null;
    return [
        'text' => format_date_range(min($times), max($times)),
        'source' => $fromExif * 2 >= count($times) ? '' : 'from the files\' modified dates: these photos carry no capture date',
    ];
}

/** A row of choices drawn as one segmented control (radio buttons underneath, so it posts like any form field and works
 *  without JavaScript). $options is value => label. */
function ui_segmented($name, $options, $current, $label = '') {
    $esc = function ($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); };
    $out = '<div class="seg" role="radiogroup" aria-label="' . $esc($label) . '">';
    foreach ($options as $value => $text) {
        $out .= '<label><input type="radio" name="' . $esc($name) . '" value="' . $esc($value) . '"' . ((string) $current === (string) $value ? ' checked' : '') . '><span>' . $esc($text) . '</span></label>';
    }
    return $out . '</div>';
}

/** Two choices for something a folder can set for itself while Settings has an answer too: the choice that is what Settings says is drawn
 *  outlined and, picked, means "follow Settings" (its radio's value is ""); the other, picked, is the folder's own and is drawn filled.
 *  $options: [value => label], two of them; $current: the folder's own value, or "" for none. */
function ui_segmented_site($name, $options, $siteValue, $current, $label = '') {
    $esc = function ($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); };
    $out = '<div class="seg seg-site" role="radiogroup" aria-label="' . $esc($label) . '">';
    foreach ($options as $value => $text) {
        $isSite = (string) $value === (string) $siteValue;
        $checked = $isSite ? ($current === '' || (string) $current === (string) $value) : (string) $current === (string) $value;
        $out .= '<label' . ($isSite ? ' class="site" title="What Settings says"' : '') . '><input type="radio" name="' . $esc($name) . '" value="' . $esc($isSite ? '' : $value) . '"' . ($checked ? ' checked' : '') . '><span>' . $esc($text) . '</span></label>';
    }
    // The line that says where the choice comes from: Settings while the folder has none of its own (the dashed button), or its own choice. The page flips it as a button is pressed.
    $own = (string) $current !== '';
    $out .= '</div><p class="hint seg-src" data-own="' . ($own ? '1' : '0') . '"><span class="src-follow">Taken from <a href="#site" onclick="return adminGoTo(\'site\', \'setting-FOLDER_DISPLAY_MODE\');">Settings</a>.</span><span class="src-own">This folder\'s own choice. The dashed button is what Settings says: press it to follow Settings again.</span></p>';
    return $out;
}

/** A choice of three or more (or with long labels): a button showing the current choice, which opens a small dark list with a tick on the
 *  chosen row. The choices are real radio buttons inside it (so the page's scripts that listen to radios work unchanged); the menu code
 *  only opens, closes and shows the label. No browser dropdown anywhere. */
function ui_menu($name, $options, $current, $label = '') {
    $esc = function ($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); };
    $cur = isset($options[$current]) ? $options[$current] : (string) reset($options);
    $out = '<div class="menu" data-menu><button type="button" class="menu-btn" aria-expanded="false" aria-label="' . $esc($label) . ': ' . $esc($cur) . '"><span class="menu-label">' . $esc($cur) . '</span>'
         . '<svg class="menu-chev" viewBox="0 0 24 24" width="16" height="16" aria-hidden="true"><path d="M6 9l6 6 6-6" fill="none" stroke="#aab2ff" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"/></svg></button>'
         . '<div class="menu-pop" role="radiogroup" aria-label="' . $esc($label) . '" hidden>';
    foreach ($options as $value => $text) {
        $out .= '<label class="menu-opt"><input type="radio" name="' . $esc($name) . '" value="' . $esc($value) . '"' . ((string) $current === (string) $value ? ' checked' : '') . '><span class="menu-text">' . $esc($text) . '</span><span class="menu-tick" aria-hidden="true">&#10003;</span></label>';
    }
    return $out . '</div></div>';
}

function render_admin_identity_form($itemsHere, $csrfToken, $adminFolderPath, $dateSuggestion = null, $part = 'main', $collection = null) {
    $isRoot = $adminFolderPath === null;
    $esc = function ($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); };
    $name = $isRoot ? basename(__DIR__) : basename($adminFolderPath);
?>
    <form method="post" class="identity-form<?= $part === 'sort' ? ' identity-sort' : '' ?>">
      <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>">
      <input type="hidden" name="action" value="save_folder_identity">
      <input type="hidden" name="loaded_hash" value="<?= admin_record_hash(folder_identity_record($itemsHere)) ?>">
      <div class="settings-grid<?= $isRoot ? ' root' : '' ?>">
<?php if ($part === 'main'): ?>
        <?php if ($collection !== null): ?><div class="field-col"><?php endif; ?>
        <div class="field">
          <label><?= $isRoot ? 'Gallery title' : 'Display name' ?> <span class="rowstate" role="status" aria-live="polite"></span></label>
          <input type="text" name="display_name" aria-label="Name" maxlength="<?= text_limit('name') ?>" data-count="<?= text_limit('name') ?>" value="<?= $esc($itemsHere['displayName'] ?? '') ?>">
          <?php if ($isRoot): ?>
            <p class="hint">Shown at the top of the page, in the browser tab and in shared links, instead of "<?= $esc($name) ?>". If blank, a "# Heading" at the top of a notes file is used, then the folder name.</p>
          <?php elseif ($collection !== null): ?>
            <p class="hint">Shown on its card and page.</p>
          <?php else: ?>
            <p class="hint">Shown on its cover card instead of "<?= $esc($name) ?>".</p>
          <?php endif; ?>
        </div>
        <?php if ($collection !== null): ?>
        <div class="field">
          <label>Address <span class="rowstate" role="status" aria-live="polite"></span></label>
          <input type="text" name="coll_address" aria-label="Address" maxlength="60" value="<?= $esc($collection['name']) ?>">
          <p class="hint"><?= $esc(collection_address_text($collection['path'])) ?><?php if (($ownAt = collection_own_address_text($GLOBALS['dir'], $GLOBALS['allFiles'] ?? ($GLOBALS['files'] ?? []), $collection)) !== ''): ?> and, for visitors who can't see its folder, <?= $esc($ownAt) ?><?php endif; ?></p>
        </div>
        </div>
        <?php endif; ?>
        <div class="field">
          <label>Dates (optional) <span class="rowstate" role="status" aria-live="polite"></span></label>
          <input type="text" name="dates" aria-label="Dates" maxlength="80" data-count="80" placeholder="Oct 1-11th, 2026" value="<?= $esc($itemsHere['dates'] ?? '') ?>">
          <?php if ($dateSuggestion && $dateSuggestion['text'] !== trim((string) ($itemsHere['dates'] ?? ''))): ?>
            <p class="hint">This folder's photos span <strong><?= $esc($dateSuggestion['text']) ?></strong><?= $dateSuggestion['source'] !== '' ? ' (' . $esc($dateSuggestion['source']) . ')' : '' ?>.
              <button type="button" class="linklike date-suggest" data-dates="<?= $esc($dateSuggestion['text']) ?>">Use these dates</button></p>
          <?php endif; ?>
        </div>
        <?php if (!$isRoot): ?>
        <div class="field">
          <label>Position <span class="rowstate" role="status" aria-live="polite"></span></label>
          <input type="number" name="sort_order" aria-label="Position" min="-99999" max="99999" step="1" value="<?= isset($itemsHere['sortOrder']) && is_int($itemsHere['sortOrder']) ? (int) $itemsHere['sortOrder'] : '' ?>">
          <p class="hint">Among sibling folders, lowest first. Blank = natural order, after numbered ones.</p>
        </div>
        <?php endif; ?>
        <?php if (!$isRoot && $collection === null && AUTO_GROUP_BY_FOLDER) render_admin_cover_row($adminFolderPath); ?>
        <div class="field wide">
          <label>Description <span class="rowstate" role="status" aria-live="polite"></span></label>
          <textarea name="description" aria-label="Description" maxlength="1000" data-count="1000" rows="4" style="min-height:90px; font-family:inherit;"><?= $esc($itemsHere['description'] ?? '') ?></textarea>
          <p class="hint">Centred box at the top of <?= $isRoot ? 'the page' : 'its page' ?>, also used in shared-link previews. A little Markdown works (<code>**bold**</code>, <code>*italic*</code>, <code>[words](https://…)</code>, <code>- list</code>, <code>## heading</code>); <code>{left}</code>, <code>{center}</code> or <code>{right}</code> aligns a paragraph.</p>
        </div>
        <?php if (!$isRoot && AUTO_GROUP_BY_FOLDER):
          $siteFlat = in_array(FOLDER_DISPLAY_MODE, ['flat', 'inline'], true);
          $ownStyle = (string) ($itemsHere['subfolderStyle'] ?? ''); $ownNames = $itemsHere['flatNames'] ?? null; $ownNotes = $itemsHere['flatNotes'] ?? null;
          $nowFlat = $ownStyle !== '' ? $ownStyle === 'flat' : $siteFlat;
          $nowNames = is_bool($ownNames) ? $ownNames : FOLDER_FLAT_NAMES; ?>
        <div class="field wide flat-choices" data-site-flat="<?= $siteFlat ? '1' : '0' ?>" data-site-names="<?= FOLDER_FLAT_NAMES ? '1' : '0' ?>">
          <div class="flat-choice">
            <label>Folders under this one appear as <span class="rowstate" role="status" aria-live="polite"></span></label>
            <?= ui_segmented_site('subfolder_style', ['overview' => 'Cards', 'flat' => 'Flat'], $siteFlat ? 'flat' : 'overview', $ownStyle, 'Folders under this one appear as') ?>
          </div>
          <div class="flat-choice" data-flat-row="names"<?= $nowFlat ? '' : ' hidden' ?>>
            <label>Show folder names <span class="rowstate" role="status" aria-live="polite"></span></label>
            <?= ui_segmented_site('flat_names', ['0' => 'Off', '1' => 'On'], FOLDER_FLAT_NAMES ? '1' : '0', is_bool($ownNames) ? ($ownNames ? '1' : '0') : '', 'Show folder names') ?>
          </div>
          <div class="flat-choice" data-flat-row="notes"<?= $nowFlat && $nowNames ? '' : ' hidden' ?>>
            <label>Show folder notes <span class="rowstate" role="status" aria-live="polite"></span></label>
            <?= ui_segmented_site('flat_notes', ['0' => 'Off', '1' => 'On'], FOLDER_FLAT_NOTES ? '1' : '0', is_bool($ownNotes) ? ($ownNotes ? '1' : '0') : '', 'Show folder notes') ?>
          </div>
        </div>
        <?php endif; ?>
<?php endif; ?>
<?php if ($part === 'sort'): ?>
        <?php $ps = is_array($itemsHere['photoSort'] ?? null) ? $itemsHere['photoSort'] : []; $psSel = function ($key) use ($ps) { return isset($ps[$key]) && is_bool($ps[$key]) ? ($ps[$key] ? 'on' : 'off') : ''; }; ?>
        <details class="field wide sort-details"<?= $ps ? ' open' : '' ?>>
          <summary>Order of the photos here <span class="muted"><?= $ps ? '&middot; this folder\'s own order' : '&middot; taken from Settings' ?></span> <span class="rowstate" role="status" aria-live="polite"></span></summary>
          <?php $dirNow = isset($ps['desc']) && is_bool($ps['desc']) ? ($ps['desc'] ? 'desc' : 'asc') : ''; $triState = ['' => "Site's", 'on' => 'On', 'off' => 'Off']; ?>
          <div class="sort-rows">
            <div class="sort-row"><span class="sort-label">Order</span><?= ui_segmented('photo_sort_order', ['' => "Site's", 'name' => 'Name', 'taken' => 'Date'], ($ps['order'] ?? '') === 'modified' ? 'taken' : (string) ($ps['order'] ?? ''), 'Order') ?></div>
            <div class="sort-row"><span class="sort-label">Direction</span><?= ui_segmented('photo_sort_dir', ['' => "Site's", 'asc' => 'First to last', 'desc' => 'Last to first'], $dirNow, 'Direction') ?></div>
            <?php
              $sfNames = sort_priority_names(); $sfOwn = isset($ps['priority']) || isset($ps['video']) || isset($ps['located']) || isset($ps['private']);
              $sfOrder = (isset($ps['priority']) && is_array($ps['priority']) && count($ps['priority']) === 3) ? array_values($ps['priority']) : sort_priority_list();
              foreach (array_keys($sfNames) as $k) if (!in_array($k, $sfOrder, true)) $sfOrder[] = $k;
              $sfOn = []; foreach ($sfNames as $k => $nm) $sfOn[$k] = isset($ps[$k]) && is_bool($ps[$k]) ? $ps[$k] : (bool) constant($nm[2]);
              $sfOrder = array_merge(array_values(array_filter($sfOrder, function ($k) use ($sfOn) { return $sfOn[$k]; })), array_values(array_filter($sfOrder, function ($k) use ($sfOn) { return !$sfOn[$k]; })));
            ?>
            <?php $siteOrder = sort_priority_list(); $siteOn = []; foreach ($sfNames as $k => $nm) $siteOn[$k] = (bool) constant($nm[2]); $siteOrder = array_merge(array_values(array_filter($siteOrder, function ($k) use ($siteOn) { return $siteOn[$k]; })), array_values(array_filter($siteOrder, function ($k) use ($siteOn) { return !$siteOn[$k]; }))); ?>
            <div class="sort-row sort-row-list"><span class="sort-label">Put first</span>
            <div class="sortfirst sf-form" data-mode="form" data-site-order="<?= $esc(implode(',', $siteOrder)) ?>" data-site-on="<?= $esc(json_encode($siteOn)) ?>">
              <?= ui_segmented('photo_sort_first', ['' => "Site's", 'own' => "This folder's own"], $sfOwn ? 'own' : '', 'Put first') ?>
              <ol class="sf-list">
              <?php foreach ($sfOrder as $k): $nm = $sfNames[$k]; ?>
                <li data-kind="<?= $esc($k) ?>">
                  <button type="button" class="sf-grip" aria-label="Move <?= $esc($nm[1]) ?>: drag it, or press the up and down arrow keys" title="Drag to reorder"><svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true"><g fill="currentColor"><circle cx="9" cy="6" r="1.7"/><circle cx="15" cy="6" r="1.7"/><circle cx="9" cy="12" r="1.7"/><circle cx="15" cy="12" r="1.7"/><circle cx="9" cy="18" r="1.7"/><circle cx="15" cy="18" r="1.7"/></g></svg></button>
                  <span class="sf-name"><?= $esc($nm[0]) ?></span>
                  <input type="hidden" name="photo_sort_<?= $esc($k) ?>" value="off">
                  <label class="switch"><input type="checkbox" name="photo_sort_<?= $esc($k) ?>" value="on" <?= $sfOn[$k] ? 'checked' : '' ?> aria-label="<?= $esc($nm[0]) ?> first"><span class="slider"></span></label>
                </li>
              <?php endforeach; ?>
              </ol>
              <input type="hidden" name="photo_sort_priority" class="sf-order" value="<?= $esc(implode(',', $sfOrder)) ?>">
              <p class="sf-summary" aria-live="polite"><?= $esc(sort_priority_summary($sfOrder, $sfOn, $siteOrder, $siteOn)) ?></p>
            </div>
            </div>
          </div>
          <p class="hint">"Put first" is the same list as in Settings. Until you change it here, this folder follows the site's. Visitors can change the order with the sort button. Photos placed with <code>{photos:}</code> or a group keep your order.</p>
        </details>
<?php endif; ?>
      </div>
      <?php // Every field saves by itself as it is changed (the page's script); the button is only here for a browser without JavaScript. ?>
      <div class="nojs-only"><button type="submit"><?= $part === 'sort' ? 'Save the order' : ($isRoot ? 'Save gallery settings' : 'Save folder settings') ?></button></div>
    </form>
<?php
}

/** Like ui_segmented, with the "Site's" choice (the one whose value is "") drawn as what Settings says: outlined, and picked it means "follow Settings". */
function ui_segmented_inherit($name, $options, $current, $label = '') {
    $esc = function ($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); };
    $out = '<div class="seg seg-site" role="radiogroup" aria-label="' . $esc($label) . '">';
    foreach ($options as $value => $text) {
        $isSite = (string) $value === '';
        $out .= '<label' . ($isSite ? ' class="site" title="What Settings says"' : '') . '><input type="radio" name="' . $esc($name) . '" value="' . $esc($value) . '"' . ((string) $current === (string) $value ? ' checked' : '') . '><span>' . $esc($text) . '</span></label>';
    }
    return $out . '</div>';
}

/** Has this folder (or the gallery) a choice of its own in the "Inside this folder" box (how the folders under it are shown, the order of its photos)? Then the box starts open. */
function inside_box_is_custom($itemsHere, $isRoot) {
    if (is_array($itemsHere['photoSort'] ?? null) && $itemsHere['photoSort']) return true;
    if ($isRoot) return false;
    return (string) ($itemsHere['subfolderStyle'] ?? '') !== '' || is_bool($itemsHere['flatNames'] ?? null) || is_bool($itemsHere['flatNotes'] ?? null);
}

/** The box's one-line summary, so a closed box still says what is set: "Cards · photo order from Settings", or what this folder has chosen. The page's script keeps it in step. */
function inside_box_summary($itemsHere, $isRoot) {
    $parts = [];
    if (!$isRoot) {
        $siteFlat = in_array(FOLDER_DISPLAY_MODE, ['flat', 'inline'], true);
        $ownStyle = (string) ($itemsHere['subfolderStyle'] ?? '');
        $flat = $ownStyle !== '' ? $ownStyle === 'flat' : $siteFlat;
        $names = is_bool($itemsHere['flatNames'] ?? null) ? $itemsHere['flatNames'] : FOLDER_FLAT_NAMES;
        $notes = is_bool($itemsHere['flatNotes'] ?? null) ? $itemsHere['flatNotes'] : FOLDER_FLAT_NOTES;
        $parts[] = $flat ? 'Flat' . ($names ? ', folder names on' : '') . ($names && $notes ? ', notes on' : '') : 'Cards';
    }
    $ps = is_array($itemsHere['photoSort'] ?? null) ? $itemsHere['photoSort'] : [];
    if (!$ps) { $parts[] = $isRoot ? 'Taken from Settings' : 'photo order from Settings'; return implode(' · ', $parts); }
    $bits = [];
    if (isset($ps['order'])) $bits[] = $ps['order'] === 'name' ? 'Name' : 'Date';
    if (isset($ps['desc']) && is_bool($ps['desc'])) $bits[] = $ps['desc'] ? 'last to first' : 'first to last';
    if ($bits) $parts[] = implode(', ', $bits);
    if (isset($ps['priority']) || isset($ps['video']) || isset($ps['located']) || isset($ps['private'])) $parts[] = 'own put-first';
    return implode(' · ', $parts);
}

/** The order-of-photos rows of the "Inside this folder" box: Order, Direction and Put first (its choices and the real, draggable list). Each choice sends the whole group (the page's script). */
function render_admin_sort_rows($itemsHere) {
    $esc = function ($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); };
    $ps = is_array($itemsHere['photoSort'] ?? null) ? $itemsHere['photoSort'] : [];
    $dirNow = isset($ps['desc']) && is_bool($ps['desc']) ? ($ps['desc'] ? 'desc' : 'asc') : '';
    $sfNames = sort_priority_names(); $sfOwn = isset($ps['priority']) || isset($ps['video']) || isset($ps['located']) || isset($ps['private']);
    $sfOrder = (isset($ps['priority']) && is_array($ps['priority']) && count($ps['priority']) === 3) ? array_values($ps['priority']) : sort_priority_list();
    foreach (array_keys($sfNames) as $k) if (!in_array($k, $sfOrder, true)) $sfOrder[] = $k;
    $sfOn = []; foreach ($sfNames as $k => $nm) $sfOn[$k] = isset($ps[$k]) && is_bool($ps[$k]) ? $ps[$k] : (bool) constant($nm[2]);
    $sfOrder = array_merge(array_values(array_filter($sfOrder, function ($k) use ($sfOn) { return $sfOn[$k]; })), array_values(array_filter($sfOrder, function ($k) use ($sfOn) { return !$sfOn[$k]; })));
    $siteOrder = sort_priority_list(); $siteOn = []; foreach ($sfNames as $k => $nm) $siteOn[$k] = (bool) constant($nm[2]);
    $siteOrder = array_merge(array_values(array_filter($siteOrder, function ($k) use ($siteOn) { return $siteOn[$k]; })), array_values(array_filter($siteOrder, function ($k) use ($siteOn) { return !$siteOn[$k]; })));
?>
          <div class="sort-rows">
            <div class="sort-row ib-row"><span class="sort-label">Photo order</span><div class="ib-ctl"><?= ui_segmented_inherit('photo_sort_order', ['' => "Site's", 'name' => 'Name', 'taken' => 'Date'], ($ps['order'] ?? '') === 'modified' ? 'taken' : (string) ($ps['order'] ?? ''), 'Photo order') ?></div></div>
            <div class="sort-row ib-row"><span class="sort-label">Direction</span><div class="ib-ctl"><?= ui_segmented_inherit('photo_sort_dir', ['' => "Site's", 'asc' => 'First to last', 'desc' => 'Last to first'], $dirNow, 'Direction') ?></div></div>
            <div class="sort-row ib-row sort-row-list"><span class="sort-label">Put first</span>
            <div class="ib-ctl">
            <div class="sortfirst sf-form" data-mode="form" data-site-order="<?= $esc(implode(',', $siteOrder)) ?>" data-site-on="<?= $esc(json_encode($siteOn)) ?>">
              <?= ui_segmented_inherit('photo_sort_first', ['' => "Site's", 'own' => "This folder's own"], $sfOwn ? 'own' : '', 'Put first') ?>
              <ol class="sf-list">
              <?php foreach ($sfOrder as $k): $nm = $sfNames[$k]; ?>
                <li data-kind="<?= $esc($k) ?>">
                  <button type="button" class="sf-grip" aria-label="Move <?= $esc($nm[1]) ?>: drag it, or press the up and down arrow keys" title="Drag to reorder"><svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true"><g fill="currentColor"><circle cx="9" cy="6" r="1.7"/><circle cx="15" cy="6" r="1.7"/><circle cx="9" cy="12" r="1.7"/><circle cx="15" cy="12" r="1.7"/><circle cx="9" cy="18" r="1.7"/><circle cx="15" cy="18" r="1.7"/></g></svg></button>
                  <span class="sf-name"><?= $esc($nm[0]) ?></span>
                  <input type="hidden" name="photo_sort_<?= $esc($k) ?>" value="off">
                  <label class="switch"><input type="checkbox" name="photo_sort_<?= $esc($k) ?>" value="on" <?= $sfOn[$k] ? 'checked' : '' ?> aria-label="<?= $esc($nm[0]) ?> first"><span class="slider"></span></label>
                </li>
              <?php endforeach; ?>
              </ol>
              <input type="hidden" name="photo_sort_priority" class="sf-order" value="<?= $esc(implode(',', $sfOrder)) ?>">
              <p class="sf-summary" aria-live="polite"><?= $esc(sort_priority_summary($sfOrder, $sfOn, $siteOrder, $siteOn)) ?></p>
            </div>
            </div>
            </div>
          </div>
          <p class="hint ib-hint">"Put first" is the same list as in Settings; until you change it here this folder follows the site's. Visitors can change the order with the sort button. Photos placed with <code>{photos:}</code> or a group keep your order.</p>
<?php
}

/**
 * A folder's own settings (or the gallery's, at the root), as one block: the name, dates and position; the cover photo; who can see the folder (beside the cover on a wide screen);
 * the description; and, in one box that starts closed unless something in it is customised, how the folders under it are shown and the order of its photos. Every field saves by
 * itself as it is changed (the page's script). The folder's visibility is its own small block outside the form (it has a form of its own for a browser without scripts), laid out
 * with the form's fields in one grid. Collections keep render_admin_identity_form().
 */
function render_admin_folder_settings($itemsHere, $csrfToken, $adminFolderPath, $dateSuggestion, $counts) {
    $isRoot = $adminFolderPath === null;
    $esc = function ($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); };
    $name = $isRoot ? basename(__DIR__) : basename($adminFolderPath);
    $open = inside_box_is_custom($itemsHere, $isRoot);
    $flatRows = !$isRoot && AUTO_GROUP_BY_FOLDER;
?>
    <div class="fs-grid<?= $isRoot ? ' root' : '' ?>">
    <form method="post" class="identity-form" id="identity-form" hidden>
      <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>">
      <input type="hidden" name="action" value="save_folder_identity">
      <input type="hidden" name="loaded_hash" value="<?= admin_record_hash(folder_identity_record($itemsHere)) ?>">
    </form>
<?php ob_start(); ?>
        <div class="field fs-name">
          <label><?= $isRoot ? 'Gallery title' : 'Display name' ?> <span class="rowstate" role="status" aria-live="polite"></span></label>
          <input type="text" name="display_name" aria-label="Name" maxlength="<?= text_limit('name') ?>" data-count="<?= text_limit('name') ?>" value="<?= $esc($itemsHere['displayName'] ?? '') ?>">
          <?php if ($isRoot): ?>
            <p class="hint">Shown at the top of the page, in the browser tab and in shared links, instead of "<?= $esc($name) ?>". If blank, a "# Heading" at the top of a notes file is used, then the folder name.</p>
          <?php else: ?>
            <p class="hint">Shown on its cover card instead of "<?= $esc($name) ?>".</p>
          <?php endif; ?>
        </div>
        <div class="field fs-dates">
          <label>Dates (optional) <span class="rowstate" role="status" aria-live="polite"></span></label>
          <input type="text" name="dates" aria-label="Dates" maxlength="80" data-count="80" placeholder="Oct 1-11th, 2026" value="<?= $esc($itemsHere['dates'] ?? '') ?>">
          <?php if ($dateSuggestion && $dateSuggestion['text'] !== trim((string) ($itemsHere['dates'] ?? ''))): ?>
            <p class="hint">This folder's photos span <strong><?= $esc($dateSuggestion['text']) ?></strong><?= $dateSuggestion['source'] !== '' ? ' (' . $esc($dateSuggestion['source']) . ')' : '' ?>.
              <button type="button" class="linklike date-suggest" data-dates="<?= $esc($dateSuggestion['text']) ?>">Use these dates</button></p>
          <?php endif; ?>
        </div>
        <?php if (!$isRoot): ?>
        <div class="field fs-pos">
          <label>Position <span class="rowstate" role="status" aria-live="polite"></span></label>
          <input type="number" name="sort_order" aria-label="Position" min="-99999" max="99999" step="1" value="<?= isset($itemsHere['sortOrder']) && is_int($itemsHere['sortOrder']) ? (int) $itemsHere['sortOrder'] : '' ?>">
          <p class="hint">Among sibling folders, lowest first. Blank = natural order, after numbered ones.</p>
        </div>
        <?php endif; ?>
        <?php if ($isRoot || AUTO_GROUP_BY_FOLDER) render_admin_cover_row($adminFolderPath); ?>
<?php echo fs_attach_to_form(ob_get_clean(), 'identity-form');
      if (!$isRoot) render_admin_folder_switches($itemsHere, $csrfToken, $adminFolderPath, $counts);   // (in the page between the cover and the description, as on screen: the keyboard goes the way the eye does)
      ob_start(); ?>
        <div class="field wide fs-desc">
          <label>Description <span class="rowstate" role="status" aria-live="polite"></span></label>
          <textarea name="description" aria-label="Description" maxlength="1000" data-count="1000" rows="4" style="min-height:90px; font-family:inherit;"><?= $esc($itemsHere['description'] ?? '') ?></textarea>
          <p class="hint">Centred box at the top of <?= $isRoot ? 'the page' : 'its page' ?>, also used in shared-link previews. A little Markdown works (<code>**bold**</code>, <code>*italic*</code>, <code>[words](https://…)</code>, <code>- list</code>, <code>## heading</code>); <code>{left}</code>, <code>{center}</code> or <code>{right}</code> aligns a paragraph.</p>
        </div>
        <details class="field wide fs-inside inside-box sort-details"<?= $open ? ' open' : '' ?>>
          <summary><span class="ib-title"><?= $isRoot ? 'Photo order' : 'Inside this folder' ?></span><span class="ib-sum"><?= $esc(inside_box_summary($itemsHere, $isRoot)) ?></span><span class="rowstate" role="status" aria-live="polite"></span><span class="ib-chev" aria-hidden="true">&#8250;</span></summary>
          <div class="ib-body">
<?php if ($flatRows):
          $siteFlat = in_array(FOLDER_DISPLAY_MODE, ['flat', 'inline'], true);
          $ownStyle = (string) ($itemsHere['subfolderStyle'] ?? ''); $ownNames = $itemsHere['flatNames'] ?? null; $ownNotes = $itemsHere['flatNotes'] ?? null;
          $nowFlat = $ownStyle !== '' ? $ownStyle === 'flat' : $siteFlat;
          $nowNames = is_bool($ownNames) ? $ownNames : FOLDER_FLAT_NAMES; ?>
            <div class="flat-choices" data-site-flat="<?= $siteFlat ? '1' : '0' ?>" data-site-names="<?= FOLDER_FLAT_NAMES ? '1' : '0' ?>" data-site-notes="<?= FOLDER_FLAT_NOTES ? '1' : '0' ?>">
              <div class="flat-choice ib-row">
                <label>Folders inside it <span class="rowstate" role="status" aria-live="polite"></span></label>
                <div class="ib-ctl"><?= ui_segmented_site('subfolder_style', ['overview' => 'Cards', 'flat' => 'Flat'], $siteFlat ? 'flat' : 'overview', $ownStyle, 'Folders inside it') ?></div>
              </div>
              <div class="flat-choice ib-row" data-flat-row="names"<?= $nowFlat ? '' : ' hidden' ?>>
                <label>Show folder names <span class="rowstate" role="status" aria-live="polite"></span></label>
                <div class="ib-ctl"><?= ui_segmented_site('flat_names', ['0' => 'Off', '1' => 'On'], FOLDER_FLAT_NAMES ? '1' : '0', is_bool($ownNames) ? ($ownNames ? '1' : '0') : '', 'Show folder names') ?></div>
              </div>
              <div class="flat-choice ib-row" data-flat-row="notes"<?= $nowFlat && $nowNames ? '' : ' hidden' ?>>
                <label>Notes under folders <span class="rowstate" role="status" aria-live="polite"></span></label>
                <div class="ib-ctl"><?= ui_segmented_site('flat_notes', ['0' => 'Off', '1' => 'On'], FOLDER_FLAT_NOTES ? '1' : '0', is_bool($ownNotes) ? ($ownNotes ? '1' : '0') : '', 'Notes under folders') ?></div>
              </div>
            </div>
<?php endif; ?>
<?php render_admin_sort_rows($itemsHere); ?>
          </div>
        </details>
      <?php // Every field saves by itself as it is changed (the page's script); the button is only here for a browser without JavaScript. ?>
      <div class="nojs-only fs-save"><button type="submit"><?= $isRoot ? 'Save gallery settings' : 'Save folder settings' ?></button></div>
<?php echo fs_attach_to_form(ob_get_clean(), 'identity-form'); ?>
    </div>
<?php
}

/** The controls in $html belong to the form with this id (the form attribute), though they sit outside it: the folder's settings are one form whose fields are spread through a grid, with the
 *  visibility block (which has forms of its own, and so can't be inside) in between, in the page in the order it is on screen. */
function fs_attach_to_form($html, $formId) {
    return preg_replace('~<(input|textarea|select|button)(?=[\s>])~', '<$1 form="' . $formId . '"', $html);
}

/**
 * The settings the admin's "Settings" screen can change: one table that
 * drives both the form and the validation, so nothing outside it can ever be
 * written. Passwords are handled separately (never shown, confirmed). The one
 * deliberately file-only setting is UPDATE_FEED_URL: it decides where new code
 * is fetched from, so it does not belong behind a web form (an entry here with
 * 'in' is shown inside another control, or by a switch of its own, not as a row).
 * The two settings that name a program or an address the server will use,
 * FFMPEG_PATH and COUNTRY_DB_URL, are checked hard when saved. The screen only
 * ever writes .gallery-config.php.
 */
function gallery_setting_definitions() {
    return [
        ['title' => 'Folders and photos', 'items' => [
            ['name' => 'AUTO_GROUP_BY_FOLDER', 'type' => 'bool', 'label' => 'Show subfolders',
             'help' => 'Each subfolder becomes its own album, to any depth.',
             'risk' => 'Every photo in every subfolder becomes visible.',
             'offwarn' => 'Subfolders and links to them disappear. Nothing is deleted.'],
            ['name' => 'FOLDER_DISPLAY_MODE', 'type' => 'enum', 'label' => 'Folder style',
             'options' => ['overview' => 'Cover cards', 'flat' => 'Flat'],
             'help' => 'Cover cards open each folder. Flat puts every photo from the folders on one page, folder by folder.'],
            ['name' => 'FOLDER_FLAT_NAMES', 'type' => 'bool', 'label' => 'Show folder names',
             'help' => 'Only used in Flat. Each folder directly under a page gets a box with its name, and folders inside it a divider, so people can see how the photos are organised. The row at the top gets a pill for each folder to jump to it.', 'shown_when' => 'FOLDER_DISPLAY_MODE=flat'],
            ['name' => 'FOLDER_FLAT_NOTES', 'type' => 'bool', 'label' => 'Show folder notes',
             'help' => 'Only used in Flat, with folder names on. Each folder\'s notes text shows under its name.', 'requires' => 'FOLDER_FLAT_NAMES', 'shown_when' => 'FOLDER_DISPLAY_MODE=flat'],
            ['name' => 'AUTO_GROUP_BY_FILENAME', 'type' => 'bool', 'label' => 'Group photos by filename',
             'help' => 'alpha_01.jpg and alpha_02.jpg become one group. Good for listings; on a camera roll it can merge unrelated photos.'],
            ['name' => 'PHOTO_SORT_ORDER', 'type' => 'enum', 'label' => 'Photo order',
             'options' => ['filename' => 'Name', 'taken' => 'Date'],
             'help' => 'Inside each folder. Date is when the photo was taken. Left alone: Date, or Name when photos are grouped by filename. A folder can override it; visitors can use the sort button.'],
            ['name' => 'PHOTO_SORT_DESC', 'in' => 'PHOTO_SORT_ORDER', 'type' => 'bool', 'label' => 'Last first',   // (shown as the second half of the Photo order control; still saved as its own setting)
             'help' => 'Z to A, or newest first.'],
            ['name' => 'SORT_PRIORITY', 'type' => 'sortfirst', 'label' => 'Put first',
             'help' => 'Switch on what should come first, and drag the handles to order them. The rest follow in the order above.'],
            ['name' => 'SORT_VIDEOS_FIRST', 'in' => 'SORT_PRIORITY', 'type' => 'bool', 'label' => 'Videos first',
             'help' => 'Videos at the front of each folder.'],
            ['name' => 'SORT_LOCATED_FIRST', 'in' => 'SORT_PRIORITY', 'type' => 'bool', 'label' => 'Photos with a location first',
             'help' => 'Photos whose location is shown come first (after videos).'],
            ['name' => 'SORT_PRIVATE_FIRST', 'in' => 'SORT_PRIORITY', 'type' => 'bool', 'label' => 'Private items first',
             'help' => 'For you and private-view visitors; nobody else sees private items.'],
            ['name' => 'SHOW_SORT_BUTTON', 'type' => 'bool', 'label' => 'Sort button',
             'help' => 'Lets visitors reorder the photos (left out where a notes file places the photos).'],
        ]],
        ['title' => 'Videos and thumbnails', 'items' => [
            ['name' => 'ENABLE_VIDEO', 'type' => 'bool', 'label' => 'Show videos (.mov, .mp4)',
             'help' => 'Sent as recorded, with no conversion: big clips use real bandwidth.',
             'risk' => 'Every .mov and .mp4 becomes visible.',
             'offwarn' => 'Videos disappear. Nothing is deleted.'],
            ['name' => 'ENABLE_VIDEO_THUMBNAILS', 'type' => 'bool', 'label' => 'Video thumbnails', 'requires' => 'ENABLE_VIDEO', 'status' => 'ffmpeg',
             'help' => 'A real picture from each video, taken once with ffmpeg. Needs "Thumbnails".',
             'risk' => 'Runs ffmpeg on your server, once per new video.',
             'offwarn' => 'Videos show the generic icon again.'],
            ['name' => 'ENABLE_VIDEO_PREVIEWS', 'type' => 'bool', 'label' => 'Video previews', 'requires' => 'ENABLE_VIDEO',
             'help' => 'Hovering or scrubbing a video plays a short silent clip, made once with ffmpeg.',
             'risk' => 'Runs ffmpeg once per new video; each clip uses a little disk.',
             'offwarn' => 'Hover clips and scrubbing stop.'],
            ['name' => 'FFMPEG_PATH', 'type' => 'text', 'check' => 'ffmpeg', 'width' => '380px', 'placeholder' => 'found by itself', 'label' => 'Where ffmpeg is', 'requires' => 'ENABLE_VIDEO',
             'help' => 'Leave empty: the gallery looks in the usual places. Only if ffmpeg is somewhere unusual, enter its full path, ending in /ffmpeg. The server runs it, so it is checked when saved: a file named ffmpeg that answers "ffmpeg version", that neither it nor its folder is writable by everyone.'],
            ['name' => 'ENABLE_THUMBNAIL_CACHE', 'type' => 'bool', 'label' => 'Thumbnails',
             'help' => 'Small copies kept in .gallery-cache so pages load fast and iPhone photos show, plus what each file says about itself (when, where), read once. If it can\'t write, originals are sent.',
             'offwarn' => 'Photos are sent at full size, iPhone (HEIC) photos can\'t show, and nothing can be read from the files ahead of time, so photo locations read from the files stop showing. Nothing is deleted.'],
        ]],
        ['title' => 'Visitors and logs', 'items' => [
            ['name' => 'TRACK_VIEWS', 'type' => 'bool', 'label' => 'Count views',
             'help' => 'Visits (one per visitor per half hour) and each photo\'s views (every time it is opened large). Everyone is counted but you, bots and link previews: someone on a share link or with the private-view password counts too. You always see the numbers here.'],
            ['name' => 'SHOW_VIEW_COUNTS_PUBLICLY', 'type' => 'bool', 'label' => 'Show view counts to visitors',
             'help' => 'Off keeps the numbers to yourself: nobody else sees them, share-link guests and private-view visitors included (you still see them when signed in).', 'requires' => 'TRACK_VIEWS'],
            ['name' => 'LOG_PUBLIC_VISITS', 'type' => 'bool', 'label' => 'Log visitors to the public address', 'status' => 'visitlog',
             'help' => 'A log in the Visitors tab of who opens the gallery without a link: IP address, browser, country and what they looked at. Left out: you, link holders (their link keeps their records) and private-view visitors (logged on their own, as Private view, whether or not this is on), preview bots and browsers that don\'t run scripts.',
             'risk' => 'This stores every visitor\'s IP address. Check what your local privacy rules ask of you, and keep it only as long as you need it.',
             'offwarn' => 'Nothing more is logged. The log so far stays in the Visitors tab until you trim it.'],
            ['name' => 'LOG_KEEP_DAYS', 'type' => 'number', 'label' => 'Keep visitor records for (days)', 'min' => 0, 'max' => 3650, 'step' => 1, 'status' => 'visitlog',
             'help' => 'Covers visits to the public address and to every share link. Older records are removed by themselves, once a day. 0 keeps them until you trim the log yourself.'],
            ['name' => 'LOG_WARN_MB', 'type' => 'number', 'label' => 'Warn when visitor records pass (MB)', 'min' => 0, 'max' => 100000, 'step' => 1,
             'help' => 'Health shows a warning, with the size and the oldest record, when the visitor records take more room than this on disk. 0 turns the warning off.'],
            ['name' => 'CHANGES_KEEP_DAYS', 'type' => 'number', 'label' => 'Keep change records for (days)', 'min' => 0, 'max' => 3650, 'step' => 1, 'status' => 'visitlog',
             'help' => 'The Changes tab\'s log of what happened on disk (photos added, removed or renamed by a sync or by hand). Older entries are removed by themselves, once a day. 0 keeps them until you trim the log yourself.'],
            ['name' => 'CHANGES_WARN_MB', 'type' => 'number', 'label' => 'Warn when change records pass (MB)', 'min' => 0, 'max' => 100000, 'step' => 1,
             'help' => 'Health shows a warning when the Changes tab\'s entries take more room than this. 0 turns the warning off.'],
        ]],
        ['title' => 'Media metadata', 'items' => [
            ['name' => 'ENABLE_PHOTO_LOCATION', 'type' => 'bool', 'label' => 'Allow photo locations',
             'help' => 'Needed before any location shows; each folder and photo still has its own switch. Locations are read when thumbnails are made, or with Prepare media. Maps use OpenStreetMap, which the visitor\'s browser contacts.',
             'risk' => 'GPS can reveal where you live or have been. Nothing shows until a folder opts in.',
             'offwarn' => 'Locations and maps disappear. Nothing is deleted.'],   // (the map is part of this: no separate switch)
            ['name' => 'MAP_CLUSTER_RADIUS_MILES', 'type' => 'number', 'label' => 'Map pin grouping (miles)', 'min' => 0, 'max' => 10000, 'step' => 'any', 'requires' => 'ENABLE_PHOTO_LOCATION', 'in' => true,
             'help' => 'Photos closer than this always share one numbered pin; on top of that, pins that would overlap on screen merge until you zoom in. 1 suits a city trip, 0 turns grouping off (every photo keeps its own pin). Folders can override it.'],
            ['name' => 'SCRUB_LOCATION_DATA', 'type' => 'bool', 'label' => 'Scrub location data',
             'help' => 'Photos and videos that visitors open at full size or download have their GPS location taken out first, including from an Only me photo\'s link and on a share link. You, the private-view password and share links set to show all locations always get the file as it is. Off: only a location the gallery hides is taken out.'],
            ['name' => 'INFO_PANEL', 'type' => 'bool', 'label' => 'Info panel',
             'help' => 'Lets the viewer show an info panel with what a photo\'s own file says about it (camera, when it was taken, its size, position and more). Off: no folder is offered one. Turn it on, then switch it on in the folders that should have it (a folder\'s settings, under Media metadata); the switches under Media information choose what it says.',
             'risk' => 'A photo file can carry more than people expect. The switches below, and the location switches above, decide what visitors see.',
             'offwarn' => 'No info panel is offered anywhere. Each folder\'s own choice is kept.'],
            ['name' => 'INFO_CAMERA', 'type' => 'bool', 'more' => true, 'dim_when' => 'INFO_PANEL', 'label' => 'Camera',
             'help' => 'Which camera or phone took the photo: its make and model.'],
            ['name' => 'INFO_TAKEN', 'type' => 'bool', 'more' => true, 'dim_when' => 'INFO_PANEL', 'label' => 'Date and time taken',
             'help' => 'When the photo was taken, as the camera wrote it. The time zone is added only where that photo\'s location is allowed to show, because a time zone hints at the place.',
             'risk' => 'Dates can show when you were away.'],
            ['name' => 'INFO_RESOLUTION', 'type' => 'bool', 'more' => true, 'dim_when' => 'INFO_PANEL', 'label' => 'Resolution',
             'help' => 'The size in pixels, with megapixels for a photo (12.2 MP (4032 × 3024)).'],
            ['name' => 'INFO_FILE_SIZE', 'type' => 'bool', 'more' => true, 'dim_when' => 'INFO_PANEL', 'label' => 'File size',
             'help' => 'How big the file is on disk.'],
            ['name' => 'INFO_POSITION', 'type' => 'bool', 'more' => true, 'dim_when' => 'INFO_PANEL', 'label' => 'Position',
             'help' => 'The photo\'s position, a link that opens it pinned on OpenStreetMap in a new tab. It shows only where the photo\'s location does (the gallery, folder and photo switches above, and for a share link its own setting).',
             'risk' => 'This is the same location the map shows: GPS can reveal where you live or have been.'],
            ['name' => 'INFO_LENS', 'type' => 'bool', 'more' => true, 'dim_when' => 'INFO_PANEL', 'label' => 'Lens',
             'help' => 'The lens that was used.'],
            ['name' => 'INFO_EXPOSURE', 'type' => 'bool', 'more' => true, 'dim_when' => 'INFO_PANEL', 'label' => 'Exposure settings',
             'help' => 'Focal length, aperture, shutter speed, ISO and whether the flash fired.'],
            ['name' => 'INFO_SOFTWARE', 'type' => 'bool', 'more' => true, 'dim_when' => 'INFO_PANEL', 'label' => 'Software',
             'help' => 'The program or phone software that last saved the file.'],
            ['name' => 'INFO_VIDEO', 'type' => 'bool', 'more' => true, 'dim_when' => 'INFO_PANEL', 'label' => 'Video details',
             'help' => 'For a video (MP4 or MOV): its length, frame rate, video and audio kinds and bitrate. Other video files show only the switches above that apply.'],
            ['name' => 'INFO_SERIALS', 'type' => 'bool', 'more' => true, 'dim_when' => 'INFO_PANEL', 'label' => 'Serial numbers',
             'help' => 'The serial numbers of the camera body and the lens, if the file has them.',
             'risk' => 'A serial number identifies one particular camera, and so whoever owns it.'],
            ['name' => 'INFO_OWNER', 'type' => 'bool', 'more' => true, 'dim_when' => 'INFO_PANEL', 'label' => 'Owner or artist name',
             'help' => 'The name a camera or an editing program wrote into the file as its owner or artist.',
             'risk' => 'This is a person\'s name, written by a program you may not know about.'],
            ['name' => 'INFO_COPYRIGHT', 'type' => 'bool', 'more' => true, 'dim_when' => 'INFO_PANEL', 'label' => 'Copyright',
             'help' => 'The copyright text in the file.'],
            ['name' => 'INFO_IMAGE_ID', 'type' => 'bool', 'more' => true, 'dim_when' => 'INFO_PANEL', 'label' => 'Image id',
             'help' => 'The unique id some cameras give each picture.'],
            ['name' => 'INFO_COMMENTS', 'type' => 'bool', 'more' => true, 'dim_when' => 'INFO_PANEL', 'label' => 'Comments',
             'help' => 'Free text kept inside the file: its description and any comment.',
             'risk' => 'This is whatever someone typed into the file, which can be personal.'],
        ]],
        ['title' => 'Sharing and access', 'items' => [
            ['name' => 'ENABLE_SHARE_LINKS', 'type' => 'bool', 'label' => 'Allow share links',
             'help' => 'Temporary links that let someone see private photos, made in the Shares tab; each can be limited by opens, time, folders or photos, and keeps a log.',
             'risk' => 'Whoever opens a link sees what it allows. Keep each one as narrow and short-lived as you can.',
             'offwarn' => 'Every share link stops working (it looks invalid to whoever opens it). Nothing is deleted, and turning this back on revives them.'],
            ['name' => 'DEFAULT_LINK_USES', 'type' => 'number', 'label' => 'New links can be opened by (browsers)', 'min' => 0, 'max' => 1000, 'step' => 1, 'requires' => 'ENABLE_SHARE_LINKS',
             'help' => 'How many different browsers a new link lets in; once they are in, the next one is turned away and shows as a blocked try. 2 suits a link for one person (a phone and a computer). 0 is unlimited, for a group. Each link can be changed when you make it, or later with Edit.'],
            ['name' => 'SHARE_HEADS_UP', 'type' => 'bool', 'label' => 'Heads-up for people using a link', 'requires' => 'ENABLE_SHARE_LINKS',
             'help' => 'A thin line at the top for someone using a link: "The link being used to access this media expires on …". Each link can override it; a link with no end never shows it.'],
            ['name' => 'CLOSE_PUBLIC_GALLERY', 'type' => 'bool', 'label' => 'Close the public gallery', 'requires' => 'ENABLE_SHARE_LINKS',
             'help' => 'Strangers get the "link isn\'t valid" page; only you, private-view visitors and link holders see anything. Sign in at /admin. Needs share links on and an admin password.',
             'risk' => 'Nobody can see the gallery without a link. The web server can still hand out a photo file to anyone who knows its exact address unless the rule that makes a bare photo address answer 403 is in place (see the Health check).',
             'offwarn' => 'The public part of the gallery can be seen by anyone again.'],
            ['name' => 'PUBLIC_DOWNLOAD_MODE', 'type' => 'enum', 'in' => true, 'label' => 'Let visitors download originals', 'help' => '',
             'options' => ['off' => 'Off', 'all' => 'Everything', 'some' => 'Only some folders']],   // (no row: it is each folder's own switch now, and this entry only holds where they save)
            ['name' => 'PUBLIC_DOWNLOAD_FOLDERS', 'type' => 'pathlist', 'in' => true, 'label' => 'Folders visitors may download from', 'help' => ''],
        ]],
        ['title' => 'Signing in and passwords', 'items' => [
            ['name' => 'ADMIN_STAY_SIGNED_IN_DAYS', 'type' => 'number', 'label' => 'Stay signed in as the admin for (days)', 'min' => 0, 'max' => 365, 'step' => 1,
             'help' => 'Counted from your last visit, so regular use never signs you out; it keeps a Home Screen app signed in. 0 signs you out when the browser closes. Changing the password or pressing Log out ends it on every device, and the list below ends one device at a time.',
             'risk' => 'A phone or computer that is lost or left unlocked stays signed in as the admin for that long. End it in the list below, or change the admin password.'],
            ['name' => 'PRIVATE_VIEW_SIGNED_IN_DAYS', 'type' => 'number', 'label' => 'Stay in private view for (days)', 'min' => 0, 'max' => 365, 'step' => 1,
             'help' => 'How long a phone or computer that was given the private-view password keeps seeing private items, counted from its last visit. 0 ends it when the browser closes. Changing the private-view password ends it for everyone; the list below ends one device at a time.',
             'risk' => 'Whoever has typed the private-view password stays in private view on that device for that long.'],
            ['name' => 'COUNTRY_LOOKUP', 'type' => 'bool', 'in' => true, 'label' => 'Look up the country of each address', 'help' => ''],
            ['name' => 'BROWSER_HISTORY_DAYS', 'type' => 'number', 'label' => 'Keep each browser\'s address history for (days)', 'min' => 1, 'max' => 3650, 'step' => 1,
             'help' => 'Every address a signed-in browser has used, with the time, the country when known and the device it said it was. Inside this time nothing limits how much is kept; the list shows how big each one has grown.'],
            ['name' => 'BROWSER_ENDED_DAYS', 'type' => 'number', 'label' => 'Keep signed-out browsers listed for (days)', 'min' => 0, 'max' => 3650, 'step' => 1,
             'help' => 'A browser that was signed out, logged out, expired or ended automatically stays under Recently signed out, with its addresses, so you can see what it did. 0 forgets it at once.'],
            ['name' => 'BROWSER_NETWORKS_ALARM', 'type' => 'number', 'label' => 'Flag a browser used from more than this many networks in 24 hours', 'min' => 2, 'max' => 1000, 'step' => 1,
             'help' => 'A network is an IPv4 block of 256 addresses or an IPv6 /64 (one home, one phone connection). A phone moving between wifi and mobile data uses a few; a stolen cookie sent through a rotating pool uses many. Each row shows its busiest day: set this above your own.'],
            ['name' => 'BROWSER_END_ON_DEVICE', 'type' => 'bool', 'label' => 'Sign a browser out if it is used from a different device of the same kind',
             'help' => 'A sign-in made on an iPhone, then seen as an iPad or a Mac. An iPad (and an iPhone using "Request Desktop Website") says it is a Mac, so this can sign the right person out. Always flagged in amber; best left off.'],
            ['name' => 'BROWSER_END_ON_FAMILY', 'type' => 'bool', 'label' => 'Sign a browser out if it is used from a different kind of device',
             'help' => 'Apple (iPhone, iPad, Mac), Android, Windows and Linux are kinds: a sign-in made on an iPhone that is then used as a Windows PC. Always flagged in red; this also signs it out.'],
            ['name' => 'BROWSER_END_ON_COUNTRY', 'type' => 'bool', 'label' => 'Sign a browser out if it is used from a new country',
             'help' => 'Needs a country for each address (the country lookup below, or a country header from your proxy). Always flagged in red; this also signs it out. Someone travelling or on a VPN will have to type the password again.'],
            ['name' => 'BROWSER_END_ON_NETWORKS', 'type' => 'bool', 'label' => 'Sign a browser out if it passes the networks limit',
             'help' => 'The limit above. Always flagged in red; this also signs it out.'],
            ['name' => 'COUNTRY_DB_URL', 'type' => 'text', 'check' => 'countryurl', 'width' => '420px', 'placeholder' => 'DB-IP, by itself', 'label' => 'Another source for the country file',
             'help' => 'Only if DB-IP\'s address stops working: an https address of a country file in the same format (MMDB, gzipped), with {ym} where the month goes (2026-11). Leave empty for DB-IP. A public host only. After changing it, press Refresh now in the country lookup below.'],
        ]],
        ['title' => 'Server setup (advanced)', 'items' => [
            ['name' => 'CHECK_FOR_UPDATES', 'type' => 'bool', 'label' => 'Look for a new version of the gallery',
             'help' => 'Once a day the Health check asks GitHub which version is newest, and says so when it is newer (View release, Update now). GitHub sees this server\'s address and the request\'s name, Drop-in Photo Gallery ' . GALLERY_VERSION . '; nothing else. Off: no automatic look; Check now still works.'],
            ['name' => 'UPDATE_FEED_URL', 'type' => 'text', 'in' => true, 'label' => 'Where new versions are announced', 'help' => ''],
            ['name' => 'TRUSTED_PROXY', 'type' => 'enum', 'label' => 'Where visitors\' IP addresses come from', 'status' => 'clientip',
             'options' => ['direct' => 'The connection', 'cloudflare' => 'Cloudflare', 'proxy' => 'Another proxy'],
             'help' => 'Behind Cloudflare or another CDN, every visitor looks the same unless the gallery reads their real address. Choose yours; leave it on "The connection" if your web server already passes the real address on (the Visitors tab then shows no country, which comes from Cloudflare). Another proxy: list its addresses in the box below.'],
            ['name' => 'TRUSTED_PROXY_RANGES', 'type' => 'text', 'check' => 'ranges', 'width' => '380px', 'placeholder' => 'for example 127.0.0.1/32', 'label' => 'Proxy addresses to believe',
             'help' => 'For a proxy that is not Cloudflare (a tunnel on this server, a load balancer): its addresses or ranges, separated by commas, spaces or new lines. With "Another proxy" only these are believed; with Cloudflare they are added to its own list. A range so wide that nearly anyone could pick the visitor\'s address is refused.'],
            ['name' => 'EXTRA_FOLDERS', 'type' => 'folders', 'label' => 'Folders from elsewhere on the server',
             'help' => 'Show a place elsewhere on the server (an archive on another disk). Without a name, the folders inside it appear at the top of the gallery (/space/trip holding Paris and StTropez gives you Paris and StTropez); with a name, the whole place shows as that one folder. Needs "Show subfolders".',
             'risk' => 'Every photo and video there becomes visible.'],
            ['name' => 'NGINX_ACCEL_REDIRECT_PREFIX', 'type' => 'text', 'label' => 'nginx internal redirect', 'status' => 'accel',
             'help' => 'Lets nginx send photos and videos instead of PHP: faster, and videos seek better. Needs the matching internal location (it is in the Web server rules, just below these settings) and the gallery\'s own address, such as /kb. Files from elsewhere are always sent by the gallery.',
             'risk' => 'Without the matching nginx location, photos and videos stop loading.'],
        ]],
    ];
}

/** The places from elsewhere as a list for comparing: [label, path, new (not already saved as it is, so a line the owner is adding or changing), root (its folders are shown)].
 *  $saved is what the settings file holds now (['named' => .., 'roots' => ..]), or null to call none of them new. */
function extra_folder_entries(array $named, array $roots, $saved = null) {
    $out = [];
    $savedRoots = $saved === null ? [] : array_map(function ($r) { return rtrim((string) $r, '/\\'); }, (array) ($saved['roots'] ?? []));
    foreach ($named as $name => $path) {
        $name = (string) $name; if (!is_string($path)) continue;
        $old = $saved !== null && is_string($saved['named'][$name] ?? null) && rtrim($saved['named'][$name], '/\\') === rtrim($path, '/\\');
        $out[] = ['label' => '"' . $name . '"', 'path' => rtrim($path, '/\\'), 'new' => $saved !== null && !$old, 'root' => false];
    }
    foreach ($roots as $path) {
        if (!is_string($path)) continue;
        $old = $saved !== null && in_array(rtrim($path, '/\\'), $savedRoots, true);
        $out[] = ['label' => 'the folders in ' . rtrim($path, '/\\'), 'path' => rtrim($path, '/\\'), 'new' => $saved !== null && !$old, 'root' => true];
    }
    return $out;
}

/** Which of these places show the same photos twice: the same folder under two names, a place inside another, a named place inside a place whose folders are all
 *  shown. Messages, one for each pair; with $onlyNew a pair of two lines that were both saved already is left out (the Health check says those). */
function extra_folder_overlaps(array $entries, $onlyNew = true) {
    $out = []; $n = count($entries);
    $how = ' Keep one of them: to show a folder under another name, give it a Name in its own settings, or make a collection.';
    for ($i = 0; $i < $n; $i++) {
        for ($j = $i + 1; $j < $n; $j++) {
            $a = $entries[$i]; $b = $entries[$j];
            if ($onlyNew && !$a['new'] && !$b['new']) continue;
            $pa = $a['path']; $pb = $b['path'];
            if ($pa === $pb) $out[] = ucfirst($a['label']) . ' and ' . $b['label'] . ' are the same folder (' . $pa . '), so it would be shown twice.' . $how;
            elseif (strpos($pa . '/', $pb . '/') === 0) $out[] = ucfirst($a['label']) . ' (' . $pa . ') lies inside ' . $b['label'] . ($b['root'] ? ', which are all shown already' : '') . ', so it would be shown twice.' . $how;
            elseif (strpos($pb . '/', $pa . '/') === 0) $out[] = ucfirst($b['label']) . ' (' . $pb . ') lies inside ' . $a['label'] . ($a['root'] ? ', which are all shown already' : '') . ', so it would be shown twice.' . $how;
        }
    }
    return $out;
}

/** Checks the places from elsewhere that the Settings screen posts (JSON: {"named": {name: path}, "roots": [path]})
 *  before anything is stored. A path must be a real, readable folder, written as the real path (no symlink anywhere in
 *  it, since the scan refuses to follow them), outside this gallery's own folder and not one that contains it. Returns
 *  ['named' => ..., 'roots' => ...] clean, or null with reasons in $errors. */
function site_settings_validate_extra_folders($raw, &$errors) {
    $in = json_decode((string) $raw, true);
    if (!is_array($in) || !isset($in['named'], $in['roots']) || !is_array($in['named']) || !is_array($in['roots']) || !array_is_list($in['roots'])) { $errors[] = 'The list of folders from elsewhere wasn\'t understood.'; return null; }
    if (count($in['named']) + count($in['roots']) > 50) { $errors[] = 'That is more folders from elsewhere than the gallery allows (50).'; return null; }
    $gallery = realpath(__DIR__);
    $bad = false;
    // One path check for both kinds; $q names the entry in any message.
    $checkPath = function ($path, $q) use ($gallery, &$errors, &$bad) {
        if (!is_string($path)) { $errors[] = "The path for $q isn't text."; $bad = true; return null; }
        $p = rtrim($path, '/\\');
        if ($p === '' || preg_match('#[\x00-\x1F\x7F]#', $path) || !preg_match('#^(/|[A-Za-z]:[\\\\/])#', $p) || preg_grep('#^\.\.?$#', preg_split('#[\\\\/]+#', $p))) {
            $errors[] = "The path for $q must be a full path starting with / (no .. in it)."; $bad = true; return null;
        }
        foreach (['/etc', '/proc', '/sys', '/dev', '/boot', '/root'] as $sys) {
            if ($p === $sys || str_starts_with($p . '/', $sys . '/')) { $errors[] = "The path for $q ($p) is part of the system ($sys), not a place for photos: the gallery would list everything in it and write thumbnails and view counts there. Give a folder of photos."; $bad = true; return null; }
        }
        $tempDir = rtrim((string) (realpath(sys_get_temp_dir()) ?: sys_get_temp_dir()), '/');
        foreach (array_unique(['/var/lib', $tempDir]) as $sys) {
            if ($sys !== '' && $p === $sys) { $errors[] = "The path for $q ($p) is the system's own $sys folder, which holds other programs' files, not a place for photos. Give a folder of photos (a folder inside it is fine)."; $bad = true; return null; }
        }
        if (!@is_dir($p) || !@is_readable($p)) {
            $errors[] = "The path for $q ($p) isn't a folder this server can read. Check it exists and that the web server may open it (and, on shared hosting, that PHP is allowed outside the website's folder)."; $bad = true; return null;
        }
        $real = realpath($p);
        if (is_link($p) || $real === false || $real !== $p) {
            $errors[] = "The path for $q goes through a link or isn't written as its real path" . ($real ? " (it is $real)" : '') . ". The gallery doesn't follow links, so give the real path."; $bad = true; return null;
        }
        if ($gallery !== false && ($real === $gallery || str_starts_with($real . '/', $gallery . '/') || str_starts_with($gallery . '/', $real . '/'))) {
            $errors[] = "The path for $q overlaps this gallery's own folder (inside it, or containing it), which would show things twice or expose too much."; $bad = true; return null;
        }
        return $real;
    };
    $named = []; $seen = [];
    foreach ($in['named'] as $name => $path) {
        $name = (string) $name; $q = '"' . $name . '"';
        if ($name === '' || $name !== trim($name) || strlen($name) > 60 || $name[0] === '.' || preg_match('#[/\\\\\x00-\x1F\x7F]#', $name)) {
            $errors[] = "$q isn't a usable folder name: 1 to 60 characters, no slashes, no leading dot or space."; $bad = true; continue;
        }
        if (isset($seen[strtolower($name)])) { $errors[] = "The name $q is used twice."; $bad = true; continue; }
        $seen[strtolower($name)] = true;
        if (is_dir(__DIR__ . '/' . $name)) { $errors[] = "A folder called $q already exists in the gallery, so that name is taken."; $bad = true; continue; }
        $real = $checkPath($path, $q);
        if ($real !== null) $named[$name] = $real;
    }
    $roots = [];
    foreach ($in['roots'] as $path) {
        $real = $checkPath($path, is_string($path) ? '"' . $path . '"' : 'a folder');
        if ($real === null) continue;
        if (in_array($real, $roots, true)) { $errors[] = '"' . $real . '" is listed twice.'; $bad = true; continue; }
        $roots[] = $real;
    }
    $edit = null;   // (an Edit names the place it started from: its path, to carry that place's list of names to the new path)
    if (isset($in['edit']) && is_array($in['edit']) && is_string($in['edit']['path'] ?? null) && is_string($in['edit']['label'] ?? null)) $edit = ['path' => rtrim($in['edit']['path'], '/\\'), 'label' => $in['edit']['label']];
    // The same photos twice: the same place under two names, a place inside another, a named place inside one whose folders are all shown. Only a line that is being added or
    // changed is refused; two that were saved already are left alone (the Health check says they overlap), so an old setting never stops a save.
    $overlaps = extra_folder_overlaps(extra_folder_entries($named, $roots, ['named' => is_array(EXTRA_FOLDERS) ? EXTRA_FOLDERS : [], 'roots' => is_array(EXTRA_ROOTS) ? EXTRA_ROOTS : []]), true);
    foreach ($overlaps as $o) { $errors[] = $o; $bad = true; }
    return $bad ? null : ['named' => $named, 'roots' => $roots, 'edit' => $edit];
}

/** The names each named place has been shown under (path => [names]) after a save of the list: every name in the list before and after joins its
 *  place's names, and an Edit that moved the place to another path takes its names along. Kept short. $after is the validated name => path. */
function extra_folder_names_update($history, $before, $after, $edit) {
    $h = [];
    foreach ((array) $history as $path => $names) if (is_string($path) && is_array($names)) $h[$path] = array_values(array_filter($names, 'is_string'));
    foreach ([(array) $before, (array) $after] as $map) {
        foreach ($map as $label => $path) {
            if (!is_string($path) || !is_string($label)) continue;
            if (!isset($h[$path])) $h[$path] = [];
            if (!in_array($label, $h[$path], true)) $h[$path][] = $label;
        }
    }
    if ($edit !== null && isset($after[$edit['label']])) {
        $new = $after[$edit['label']];
        if ($edit['path'] !== '' && $edit['path'] !== $new && isset($h[$edit['path']]) && !in_array($edit['path'], array_values($after), true)) {
            foreach ($h[$edit['path']] as $label) { if (!isset($h[$new])) $h[$new] = []; if (!in_array($label, $h[$new], true)) $h[$new][] = $label; }
            unset($h[$edit['path']]);
        }
    }
    $shown = array_values((array) $after);
    foreach ($h as $path => $names) { if (count($names) < 2 && in_array($path, $shown, true)) unset($h[$path]); else $h[$path] = array_slice($names, -20); }   // (a place shown under one name needs no list; one taken out keeps its name for when it is added again)
    return array_slice($h, -50, null, true);
}

/** The nginx prefix: empty, or a plain URL path such as /kb. */
/** Why a typed ffmpeg path can't be used (''= it can, or it is empty): the setting names a program the server will run, so only a file called ffmpeg, in a folder and with
 *  permissions that only its owner can change, that really answers "ffmpeg version", is taken. */
function site_settings_check_ffmpeg($path) {
    static $memo = [];   // (asked before the settings lock is taken, so a slow program or lookup never holds up another save: the answer is kept for the save itself)
    if (isset($memo[$path])) return $memo[$path];
    return $memo[$path] = site_settings_check_ffmpeg_now($path);
}
function site_settings_check_ffmpeg_now($path) {
    if ($path === '') return '';
    if (strlen($path) > 400 || strpbrk($path, "\0\r\n") !== false || $path[0] !== '/') return 'must be the full path, starting with / (for example /opt/ffmpeg/bin/ffmpeg).';
    if (basename($path) !== 'ffmpeg') return 'must end in /ffmpeg: that is the program the gallery runs.';
    if (!is_file($path)) return 'is not there: no file at ' . $path . '. Check the path, or leave this empty to let the gallery look for ffmpeg itself.';
    if (!is_executable($path)) return 'can\'t be run by the web server: ' . $path . ' is not executable for it.';
    $real = realpath($path);
    if ($real === false || (@fileperms($real) & 0002) || (@fileperms(dirname($real)) & 0002)) return 'is writable by everyone on this server (the file or its folder), so someone else could replace it: tighten its permissions first.';
    if (!function_exists('proc_open')) return 'can\'t be checked: this server does not let PHP start programs.';
    $line = run_first_line([$path, '-version'], 5);
    if ($line === null || strncmp($line, 'ffmpeg version', 14) !== 0) return 'did not answer "ffmpeg version" when asked (-version), so it is not taken for ffmpeg.';
    return '';
}

/** Why a typed country-file address can't be used ('' = it can, or it is empty). A web form must not be a way to make the server ask for an address on its own network, so it is
 *  stricter than the settings file (which the tests also use for plain http to this machine): https only, the usual port, no user name, and a public host (an address that is
 *  private or reserved, or a name that does not resolve to a public address, is refused). Where the download goes after that is still checked at every step (https, redirects). */
function site_settings_check_country_url($url) {
    static $memo = [];
    if (isset($memo[$url])) return $memo[$url];
    return $memo[$url] = site_settings_check_country_url_now($url);
}
function site_settings_check_country_url_now($url) {
    if ($url === '') return '';
    if (strlen($url) > 300 || preg_match('/[\x00-\x20\x7f]/', $url)) return 'must be one address with no spaces, at most 300 characters.';
    if (preg_match('/\{(?!ym\})/', $url)) return 'may only use {ym} (the month) in braces.';
    $p = parse_url($url);
    if (!is_array($p) || ($p['scheme'] ?? '') !== 'https' || empty($p['host'])) return 'must start with https:// (a plain http address is not accepted here).';
    if (isset($p['user']) || isset($p['pass']) || isset($p['fragment'])) return 'must not hold a user name, a password or a # part.';
    if (isset($p['port']) && (int) $p['port'] !== 443) return 'must use the usual https port (443).';
    $host = strtolower(trim((string) $p['host'], '[]'));
    $isIp = filter_var($host, FILTER_VALIDATE_IP) !== false;
    if (!$isIp && ($host === 'localhost' || strpos($host, '.') === false || preg_match('/\.(?:local|localhost|internal|lan|home|corp|intranet|invalid)$/', $host))) return 'must be a public host name, such as download.example.com.';
    $ips = geo_resolve_ips($host);
    if ($ips === null) return 'can\'t be checked: this PHP can\'t look up host names (gethostbynamel is switched off), so an address in numbers is the only kind accepted here.';
    if (!$ips) return 'can\'t be found: the host name does not resolve from this server.';
    foreach ($ips as $ip) if (!geo_ip_is_public($ip)) return $isIp ? 'is an address on this machine or a private network: the gallery does not fetch from there.' : 'names a host that resolves to this machine or a private network: the gallery does not fetch from there.';
    return '';
}

/** The proxy addresses typed in Settings (commas, spaces or new lines between them) as a list, each an address or address/prefix: [list] or null with $why. A prefix of 0, and
 *  a range wide enough that nearly anyone could choose the visitor's address (under /8 for IPv4, /16 for IPv6), is refused. */
/** The first 60 characters of what was typed, cut at a character (never in the middle of one), for naming it in a refusal. */
function site_settings_short($text) {
    return preg_match('/^.{0,60}/su', (string) $text, $m) ? $m[0] : substr((string) $text, 0, 20);
}

function site_settings_parse_proxy_ranges($raw, &$why) {
    $items = preg_split('/[\s,;]+/', trim($raw), -1, PREG_SPLIT_NO_EMPTY);
    if (count($items) > 100) { $why = 'holds more than 100 entries.'; return null; }
    $out = [];
    foreach ($items as $item) {
        $parts = explode('/', $item, 2);
        $bin = filter_var($parts[0], FILTER_VALIDATE_IP) !== false ? ip_binary($parts[0]) : null;
        if ($bin === null) { $why = 'has "' . site_settings_short($item) . '", which is not an IP address or range (for example 127.0.0.1/32 or 2001:db8::/32).'; return null; }
        $max = strlen($bin) * 8;
        if (isset($parts[1])) {
            if (!preg_match('/^[0-9]{1,3}$/D', $parts[1]) || (int) $parts[1] > $max) { $why = 'has "' . site_settings_short($item) . '", whose number after the / is not from 0 to ' . $max . '.'; return null; }
            if ((int) $parts[1] < ($max === 32 ? 8 : 16)) { $why = 'has "' . site_settings_short($item) . '", a range so wide that nearly anyone could choose the visitor\'s address. Use the proxy\'s own addresses (not under /' . ($max === 32 ? 8 : 16) . ').'; return null; }
        }
        $out[] = $item;
    }
    return array_values(array_unique($out));
}

function site_settings_valid_nginx_prefix($value) {
    if ($value === '') return true;
    if (strlen($value) > 120 || $value[0] !== '/' || str_ends_with($value, '/') || str_contains($value, '//')) return false;
    foreach (explode('/', substr($value, 1)) as $segment) {
        if ($segment === '' || $segment === '.' || $segment === '..' || !preg_match('/^[A-Za-z0-9._~-]+$/', $segment)) return false;
    }
    return true;
}

/** The settings file's exact text for $cfg: the data guard, then the keys in
 *  a stable order as JSON. Returns null if it can't be encoded (invalid
 *  UTF-8 in a value). */
function gallery_config_render($cfg) {
    $order = [];
    foreach (gallery_setting_definitions() as $group) foreach ($group['items'] as $d) $order[] = $d['name'];
    foreach (['ADMIN_PASSWORD', 'PRIVATE_VIEW_PASSWORD', 'EXTRA_FOLDERS', 'EXTRA_FOLDER_NAMES', 'HEALTH_SET_ASIDE', 'PUBLIC_DOWNLOAD_MODE', 'PUBLIC_DOWNLOAD_FOLDERS', 'PUBLIC_DOWNLOAD_ROOT', 'EXTRA_ROOTS', 'NGINX_ACCEL_REDIRECT_PREFIX'] as $n) $order[] = $n;
    $keys = array_values(array_unique(array_merge(array_values(array_intersect($order, array_keys($cfg))), array_keys($cfg))));
    $ordered = [];
    foreach ($keys as $k) $ordered[$k] = $cfg[$k];
    $json = json_encode($ordered === [] ? new stdClass() : $ordered, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG);
    return $json === false ? null : data_file_guard_line() . $json . "\n";
}

/** Validates the Settings form and rewrites .gallery-config.php, and
 *  nothing else: captions, locations, hide flags, stats and notes are never
 *  read or written here. Returns an admin result array. */
function site_settings_save($ajax = false) {
    // One save at a time, and in line with the file's other writers (a password hashed at sign-in, the country-file switch), which hold
    // this same lock: two saves at the same moment each built the file from what they had read before the other finished, so both said
    // "Saved." and one change was gone.
    // (The two checks that can be slow, a program started and a host name looked up, are made first, outside the lock: the save below finds their answers kept.)
    // (Only for a value that differs from the one saved, and only when the page is not out of date: an unchanged value is never judged again, and a stale page is refused below without running anything.)
    $preState = gallery_config_load(); $prePath = gallery_config_path();
    if (in_array($preState['status'] ?? '', ['absent', 'ok'], true) && hash_equals(md5(is_file($prePath) ? (string) @file_get_contents($prePath) : ''), (string) ($_POST['config_hash'] ?? ''))) {
        $preCfg = (array) ($preState['cfg'] ?? []);
        if (isset($_POST['set_FFMPEG_PATH']) && is_string($_POST['set_FFMPEG_PATH']) && trim($_POST['set_FFMPEG_PATH']) !== (string) ($preCfg['FFMPEG_PATH'] ?? '')) site_settings_check_ffmpeg(trim($_POST['set_FFMPEG_PATH']));
        if (isset($_POST['set_COUNTRY_DB_URL']) && is_string($_POST['set_COUNTRY_DB_URL']) && trim($_POST['set_COUNTRY_DB_URL']) !== (string) ($preCfg['COUNTRY_DB_URL'] ?? '')) site_settings_check_country_url(trim($_POST['set_COUNTRY_DB_URL']));
    }
    $lock = @fopen(__FILE__, 'r');
    if ($lock) flock($lock, LOCK_EX);
    try {
        return site_settings_save_locked($ajax);
    } finally {
        if ($lock) { flock($lock, LOCK_UN); fclose($lock); }
    }
}

function site_settings_save_locked($ajax) {
    $state = gallery_config_load();
    $path = gallery_config_path();
    if (is_file($path)) {   // (read again now that the lock is ours: another save may have finished since this request began)
        [$freshStatus, $freshCfg] = gallery_config_parse((string) @file_get_contents($path));
        if ($freshStatus === 'ok') $state = ['status' => 'ok', 'cfg' => $freshCfg];
    }
    if (!in_array($state['status'], ['absent', 'ok'], true)) {
        return ['type' => 'error', 'text' => 'The settings file (.gallery-config.php) exists but can\'t be read as settings, so nothing was changed — saving would overwrite whatever is in it. Fix or delete that file, then try again.'];
    }
    $currentRaw = is_file($path) ? (string) file_get_contents($path) : '';
    if (!hash_equals(md5($currentRaw), (string) ($_POST['config_hash'] ?? ''))) {
        return ['type' => 'error', 'text' => 'The settings file' . admin_stale_message()];
    }
    $cfg = $state['cfg'];
    $defaults = $GLOBALS['__gallery_defaults'] ?? [];
    $errors = [];
    $setOrUnset = function ($name, $value) use (&$cfg, $defaults) {
        if (array_key_exists($name, $defaults) && $defaults[$name] === $value) unset($cfg[$name]); else $cfg[$name] = $value;
    };
    foreach (gallery_setting_definitions() as $group) {
        foreach ($group['items'] as $d) {
            $name = $d['name'];
            if (!isset($_POST['set_' . $name]) || !is_string($_POST['set_' . $name])) continue;
            $raw = $_POST['set_' . $name];
            if ($d['type'] === 'bool') {
                $value = $raw === '1';
            } elseif ($d['type'] === 'folders') {
                $value = site_settings_validate_extra_folders($raw, $errors);
                if ($value === null) continue;
                $setOrUnset('EXTRA_ROOTS', $value['roots']);
                $history = extra_folder_names_update($cfg['EXTRA_FOLDER_NAMES'] ?? [], $state['cfg']['EXTRA_FOLDERS'] ?? [], $value['named'], $value['edit']);
                if ($history) $cfg['EXTRA_FOLDER_NAMES'] = $history; else unset($cfg['EXTRA_FOLDER_NAMES']);
                $value = $value['named'];
            } elseif ($d['type'] === 'text' && ($d['check'] ?? '') === 'ffmpeg') {
                if (trim($raw) === (string) ($cfg['FFMPEG_PATH'] ?? '')) continue;   // (what is there is not judged again by a save that did not change it)
                $why = site_settings_check_ffmpeg(trim($raw));
                if ($why !== '') { $errors[] = '"' . $d['label'] . '" ' . $why; continue; }
                $value = trim($raw);
            } elseif ($d['type'] === 'text' && ($d['check'] ?? '') === 'ranges') {
                if (trim($raw) === (is_array($cfg['TRUSTED_PROXY_RANGES'] ?? null) ? implode(', ', array_filter($cfg['TRUSTED_PROXY_RANGES'], 'is_string')) : '')) continue;
                $value = site_settings_parse_proxy_ranges($raw, $why);
                if ($value === null) { $errors[] = '"' . $d['label'] . '" ' . $why; continue; }
            } elseif ($d['type'] === 'text' && ($d['check'] ?? '') === 'countryurl') {
                if (trim($raw) === (string) ($cfg['COUNTRY_DB_URL'] ?? '')) continue;
                $why = site_settings_check_country_url(trim($raw));
                if ($why !== '') { $errors[] = '"' . $d['label'] . '" ' . $why; continue; }
                $value = trim($raw);
            } elseif ($d['type'] === 'text') {
                if (!site_settings_valid_nginx_prefix($raw)) { $errors[] = '"' . $d['label'] . '" must be empty or a plain path like /kb (starting with /, no trailing slash, letters, digits and . _ ~ - only).'; continue; }
                $value = $raw;
            } elseif ($d['type'] === 'pathlist') {
                $list = json_decode($raw, true);
                $value = [];
                if (!is_array($list) || count($list) > 500) { $errors[] = '"' . $d['label'] . '" must be a list of folders.'; continue; }
                foreach ($list as $p) {
                    if (!is_string($p) || $p === '' || strlen($p) > 400 || $p[0] === '/' || strpbrk($p, "\0\\") !== false || preg_match('~(^|/)\.\.?(/|$)~', $p)) { $errors[] = '"' . $d['label'] . '" holds something that is not a folder of the gallery.'; continue 2; }
                    $value[] = rtrim($p, '/');
                }
                $value = array_values(array_unique($value));
            } elseif ($d['type'] === 'sortfirst') {
                $kinds = array_map('trim', explode(',', $raw));
                $want = ['private', 'video', 'located']; $sorted = $kinds; sort($sorted); sort($want);
                if ($sorted !== $want) { $errors[] = '"' . $d['label'] . '" must list private, video and located, each once.'; continue; }
                $value = implode(',', $kinds);
            } elseif ($d['type'] === 'enum') {
                if (!array_key_exists($raw, $d['options'])) { $errors[] = '"' . $d['label'] . '" must be one of the choices offered.'; continue; }
                $value = $raw;
            } else {
                if (!is_numeric($raw) || (float) $raw < $d['min'] || (float) $raw > $d['max']) { $errors[] = '"' . $d['label'] . '" must be a number from ' . $d['min'] . ' to ' . $d['max'] . '.'; continue; }
                $value = (float) $raw == (int) $raw ? (int) $raw : (float) $raw;
            }
            $setOrUnset($name, $value);
            if ($name === 'PUBLIC_DOWNLOAD_MODE') unset($cfg['ENABLE_PUBLIC_DOWNLOAD']);   // (the answer is now this setting's: the older on/off line would only get in its way)
        }
    }
    unset($cfg['ENABLE_MAP']);   // (the gallery-wide Map switch is gone: an older file's line is dropped by the next save)
    $newAdmin = null;
    $adminPw = (string) ($_POST['pw_admin'] ?? '');
    if ($adminPw !== '') {
        // The one credential that can change the gallery is changed only by someone who knows it: a signed-in session that was left open
        // (or borrowed) is not enough. A wrong one counts against the sign-in throttle, like a wrong one at the sign-in page.
        $curPw = $_POST['pw_admin_current'] ?? '';
        if (ADMIN_PASSWORD !== '' && !(is_string($curPw) && $curPw !== '' && login_throttle_allows(__DIR__, 'admin', client_ip()) && password_matches(ADMIN_PASSWORD, $curPw))) {
            if (is_string($curPw) && $curPw !== '') login_throttle_record_failure(__DIR__, 'admin', client_ip());
            $errors[] = !login_throttle_allows(__DIR__, 'admin', client_ip()) ? 'Too many wrong passwords were typed from your connection. Wait a moment, then try again.' : 'To change the admin password, type the current admin password first' . ($curPw === '' ? '.' : ': the one you typed isn\'t right.');
        }
        elseif ($adminPw !== (string) ($_POST['pw_admin2'] ?? '')) $errors[] = 'The two admin passwords you typed don\'t match.';
        elseif (($tooLong = password_length_problem($adminPw, 'The admin password')) !== '') $errors[] = $tooLong;
        elseif (!admin_password_ok($adminPw)) $errors[] = 'The admin password needs at least 8 characters, with at least one letter and one number: it is the one credential that can change your gallery.';
        elseif (preg_match('/[\x00-\x1F\x7F]/', $adminPw)) $errors[] = 'The admin password can\'t contain control characters.';
        else { $newAdmin = password_for_storage($adminPw); $setOrUnset('ADMIN_PASSWORD', $newAdmin); }
    }
    $viewPw = (string) ($_POST['pw_private'] ?? '');
    if (!empty($_POST['pw_private_remove'])) {
        $setOrUnset('PRIVATE_VIEW_PASSWORD', '');
    } elseif ($viewPw !== '') {
        if ($viewPw !== (string) ($_POST['pw_private2'] ?? '')) $errors[] = 'The two private-view passwords you typed don\'t match.';
        elseif (($tooLong = password_length_problem($viewPw, 'The private-view password')) !== '') $errors[] = $tooLong;
        elseif (preg_match('/[\x00-\x1F\x7F]/', $viewPw)) $errors[] = 'The private-view password can\'t contain control characters.';
        else $setOrUnset('PRIVATE_VIEW_PASSWORD', password_for_storage($viewPw));
    }
    // A closed gallery needs a way in: share links on and an admin password. Refused only when this save is what makes it so (a settings
    // file that was already that way by hand does not block every other change).
    $effective = function ($c, $n) use ($defaults) { return array_key_exists($n, $c) ? $c[$n] : ($defaults[$n] ?? false); };
    // The visitor log needs SQLite and a folder it can write to: it can't be switched on without them (the page greys the switch; this is the same answer for a request made by hand).
    if ($effective($cfg, 'LOG_PUBLIC_VISITS') === true && $effective($state['cfg'], 'LOG_PUBLIC_VISITS') !== true && !visitlog_usable()) $errors[] = '"Log visitors to the public address" can\'t be switched on here: ' . visitlog_check()[1];
    if ($effective($cfg, 'CLOSE_PUBLIC_GALLERY') === true
        && ($effective($cfg, 'CLOSE_PUBLIC_GALLERY') !== $effective($state['cfg'], 'CLOSE_PUBLIC_GALLERY') || $effective($cfg, 'ENABLE_SHARE_LINKS') !== $effective($state['cfg'], 'ENABLE_SHARE_LINKS'))) {
        if ($effective($cfg, 'ENABLE_SHARE_LINKS') !== true) $errors[] = '"Close the public gallery" needs share links: they are the only way in for anyone else. Turn "Allow share links" on, or switch "Close the public gallery" off first.';
        elseif ($newAdmin === null && (string) $effective($cfg, 'ADMIN_PASSWORD') === '') $errors[] = '"Close the public gallery" needs an admin password first, or nobody could sign in.';
    }
    if ($errors) {
        return ['type' => 'error', 'text' => 'Nothing was saved. ' . implode(' ', $errors)];
    }
    $a = $cfg; $b = $state['cfg']; ksort($a); ksort($b);
    if ($a === $b) {
        return ['type' => 'ok', 'text' => 'Nothing to change: those are the settings already in use.', 'hash' => md5($currentRaw), 'unchanged' => true];
    }
    $content = gallery_config_render($cfg);
    if ($content === null) {
        return ['type' => 'error', 'text' => 'Nothing was saved: one of the values isn\'t valid text (it has bytes that aren\'t UTF-8).'];
    }
    $fail = function ($why) use ($content) {
        $GLOBALS['__site_settings_manual'] = $content;
        return ['type' => 'error', 'text' => 'Nothing was saved: ' . $why . ' The text below is the settings file; put it in a file named .gallery-config.php next to index.php yourself.', 'manual' => $content];
    };
    if (!is_writable(__DIR__)) return $fail('the gallery\'s folder isn\'t writable by the web server.');
    $tmp = $path . '.tmp.' . bin2hex(random_bytes(4));
    if (@file_put_contents($tmp, $content, LOCK_EX) === false) { @unlink($tmp); return $fail('the settings file couldn\'t be written.'); }
    @chmod($tmp, 0600);
    // Read back what was written, as the loader will, and refuse to install it unless it is exactly the settings intended.
    [$roundStatus, $roundTrip] = gallery_config_parse((string) @file_get_contents($tmp));
    ksort($roundTrip);
    if ($roundStatus !== 'ok' || $roundTrip !== $a) { @unlink($tmp); return $fail('the file that would have been written didn\'t read back correctly, so it was not installed.'); }
    if (!@rename($tmp, $path)) { @unlink($tmp); return $fail('the settings file couldn\'t be replaced.'); }
    // Changing the admin password must not log the person who just changed it out.
    if ($newAdmin !== null) {
        $_SESSION['admin_auth'] = admin_session_marker($newAdmin);
        set_admin_reveal_cookie($newAdmin);   // every token made under the old password stops working; this browser gets a new one
        admin_session_bind(true);   // (this session follows the new token, so the owner who changed the password stays signed in)
    }
    $n = count($cfg);
    if ($ajax) {
        // The page updates in place, so there is no "next page" to carry a message: say it now, and hand back the new file fingerprint.
        return ['type' => 'ok', 'text' => ($newAdmin !== null ? 'Admin password changed; you stay signed in.' . (passkeys_count() > 0 ? ' Your passkeys keep working (remove one under Passkeys if you need to).' : '') : 'Saved.'), 'hash' => md5_file($path), 'differing' => $n, 'extra' => ['named' => (object) ($cfg['EXTRA_FOLDERS'] ?? []), 'roots' => array_values($cfg['EXTRA_ROOTS'] ?? [])]];
    }
    $_SESSION['admin_flash'] = ['type' => 'ok', 'text' => 'Settings saved' . ($newAdmin !== null ? ' (admin password changed; you stay signed in)' : '') . '. ' . ($n === 0 ? 'Everything is on its default.' : $n . ' setting' . ($n === 1 ? '' : 's') . ' differ' . ($n === 1 ? 's' : '') . ' from the defaults and will survive updating index.php.') . ' Your photos, captions, locations and counts were not touched.'];
    return ['type' => 'redirect'];
}

