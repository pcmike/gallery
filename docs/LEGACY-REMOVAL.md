# Code that exists only to carry old installs forward

Everything here is there so that an install made with an older version keeps working after an upgrade. None of it is needed by a fresh install. When upgrade support is dropped, this is the list to work through. **Rule: when you add code like this, add a line here in the same commit.** Line numbers are not given (the code is in `src/php`, `src/js` and `src/css` and moves); search for the name.

## The list

Empty. 2.6.8 removed everything that was on it (the private-view password, the plain-text password in the settings file, the older names of the sign-in box, actions and settings, the view-count and visitor-log upgrades, Tidy up and its old marks, the 2.3.2 stay-signed-in token, the older cookie paths, the 16-character share-link shape, the `#hidden` tab address, and the 2.6.8-dev converters for followed covers and download folders). The upgrade note for 2.6.8 in [the guide](guide/upgrading.md) says what that means for a gallery that still has one of them.

## Kept on purpose (not legacy)

- **Download folders kept by path.** `PUBLIC_DOWNLOAD_FOLDERS` holds folders by their hidden id, but a folder the server can't write to (so it can't be given an id) is kept by its path, so `public_download_folder_on()` and `public_download_current()` still read a path. That is a current case, not an upgrade one.
- **A session without its time or token mark** is accepted once and marked (`admin_session_authed()`, `admin_session_bind()`): every sign-in marks it at once, so this only matters for a session that was half-made; sessions last four hours.
- The Health panel's "Upgraded from X on Y" record: a feature, not a compatibility shim.
- Orphan cleanup for deleted or renamed photos: ongoing housekeeping.
- `legacyCopy()` in the share and copy scripts: the always-allowed copy method that Safari needs; the name is only a name.

## How to find more

Search `index.php` for `legacy`, `older`, `earlier version`, `upgrade`, `not yet`, `before 2.`. When a removal pass starts, search again and add what turns up.
