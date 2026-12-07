</style>
</head>
<body>
<div class="wrap">
  <a class="mark<?= passkeys_only_active() ? ' pk-only' : '' ?>" id="goback" href="./<?= htmlspecialchars(login_return_query(), ENT_QUOTES, 'UTF-8') ?>" aria-label="Back to the gallery"><?= LINK_ICON_GALLERY ?></a>
  <?php if ($blurb !== ''): ?><p><?= htmlspecialchars($blurb, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
  <?php if ($error !== ''): ?><div class="miss"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>
  <form method="post" action="" autocomplete="off">
    <?php // Not a password field (a browser or manager offers to fill, and to save, whatever is typed into one): a text box
          // drawn as dots, named nothing a manager recognises, every common manager told to leave it alone, and read-only
          // until it is focused, which keeps iOS Safari's Autofill from picking it up when the page loads. Return sends it.
          // THE OWNER'S DECISION (2026-11-17, audit group 15, H-22): this page is made like the owner's other one (pcmike.net/dp/a): nothing on it
          // says what it is, so there is no label, no heading, no button and no aria- names, and a screen reader is not helped here on purpose.
          // An audit will flag it; it is not to be "fixed". ?>
    <input type="text" class="lens" id="lens" name="lens" readonly autocomplete="off" autocapitalize="off" autocorrect="off" spellcheck="false" enterkeyhint="go" autofocus required
           data-lpignore="true" data-1p-ignore="true" data-bwignore="true" data-form-type="other">
    <?php // The passkey: a key drawn in the box's left edge, shown by the script only where this browser and this server can use passkeys (the owner's
          // choice, 2026-11-29: a browser that offers no suggestions, such as a car's, needs something to press). Nothing else on the page changes. ?>
    <button type="button" class="pk-key" id="pk-key" hidden><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="7.5" cy="12" r="4"/><path d="M11.5 12H21M17.5 12v3M20.5 12v2.5"/></svg></button>
  </form>
</div>
<script nonce="<?= csp_nonce() ?>">
(function () { var l = document.getElementById('lens'); if (!l) return; var u = function () { l.removeAttribute('readonly'); }; l.addEventListener('focus', u); if (document.activeElement === l) u(); })();   // (read-only until it is focused, so no password manager fills it on its own)
