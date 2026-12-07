# The server: locking down files, troubleshooting, security

Server rules for nginx and Apache, what to check when something is wrong, and the security notes.

← [Guide index](README.md) · [Project README](../../README.md)

## Locking down the files

Everything above governs requests that go through `index.php`. **A photo is still an ordinary static file** that the web server would hand to anyone who knows its address (`yoursite.com/kb/IMG_0412.jpg`), and sequential filenames show where something is missing. Only a server rule stops that. The same rules also give the gallery its **tidy addresses**:

| Address | What it opens |
|---|---|
| `/kb/Europe/France` (or with the closing slash) | the folder |
| `/kb/Europe/France/IMG_0412.jpg` | the photo, in the viewer on its folder's page (never the file itself; nginx) |
| `/kb/Europe/France/IMG_0412.jpg?full` | the picture as the viewer shows it (a video's file) |
| `/kb/Europe/France/IMG_0412.jpg?orig` | the original, where [visitors may download originals](private-and-sharing.md); where they may see the photo but not download it, they are sent on to `?full` |
| `/kb/k7QpR2mX`, `/kb/carol` | a share link; or, when no link has that name, a top-level folder |

They are the same pages as the long forms (`?folder=`, `?folder=…&photo=`, `?img=…&size=full`, `?original=`), which keep working: the gallery turns a tidy address into its long form and does exactly what that does, every check included. **To a stranger, a private, Only me or missing photo or folder answers the same "not found"**, byte for byte, in every shape, so guessing names tells nothing (on nginx; on Apache, see below). On Apache a photo's own address stays refused, so photos keep their long addresses there.

**Settings → Server setup → Web server rules** has everything the gallery can use, written for your gallery's address: one block for nginx and one for Apache, each in a fold with a single Copy button (the one that looks like your server is first and tagged). Above them one line says which rules this browser found working. Each block has the same parts between a begin and an end line, marked in comments: **needed** (the gallery's `.gallery-` data files are never public; a photo or video file is never sent by its address, which opens it in the gallery instead; **nothing else inside the gallery's folders**, such as a notes file or a text file, **nor a notes file at the top**, is sent by its address either: the gallery answers, so a private folder's other files can't be fetched by guessing their names) and **optional** (the tidy addresses). Other files at the gallery's top (a `robots.txt`, another app's files) are left to the server; **keep another app's files out of the gallery's folders**, where they would no longer be sent. **This block replaces the older rules** (a folder rule for paths ending in `/`, a share-address rule): replace the whole block.

**nginx** (strongest; needs shell access). Add inside the `server { }` block, then `sudo nginx -t && sudo systemctl reload nginx`:
```nginx
# ===== gallery rules: begin (for /kb/) =====

# needed: the gallery's data files (everything starting .gallery-) are never public
# (a second layer: the .php ones already answer 404 on their own)
location ~ /\.gallery- {
    return 404;
}

# needed: a photo or video file is never sent by its address; the address opens it in the gallery instead
# (the "nginx internal redirect" setting uses this same location to send the files)
location ~* ^/kb/.*\.(jpe?g|png|gif|webp|bmp|heic|heif|mov|mp4|m4v)$ {
    internal;
    error_page 404 = @gallery_kb_9f30a1;
}
location @gallery_kb_9f30a1 {
    rewrite ^ /kb/index.php last;
}

# needed: nothing else inside the gallery's folders (a notes file, a text file), nor a notes file at the top, is sent by its address either:
# the gallery answers (a private folder's files can't be fetched by guessing their names)
location ~ "^/kb/[^/]+/" {
    rewrite ^ /kb/index.php last;
}
location ~* "^/kb/[^/]*\.(md|markdown)$" {
    rewrite ^ /kb/index.php last;
}

# optional: tidy addresses: /kb/Europe/France (a folder), /kb/Europe/France/IMG_0412.jpg (a photo), /kb/k7QpR2mX (a share link)
# (any other path under /kb/ that is not a file of its own, nor PHP, goes to the gallery; other files at the top are left alone)
location ~ "^/kb/(?!.*\.php$)." {
    try_files $uri @gallery_kb_9f30a1;
}

# ===== gallery rules: end =====
```

How it works: a photo's own address stays `internal`, so nginx never sends the file to a visitor; nginx answers such a request with "not found", which `error_page` hands to the gallery instead (that is the tidy photo address). The gallery itself still has nginx send the files through the internal redirect, which uses this same location, so **`NGINX_ACCEL_REDIRECT_PREFIX` stays as it is** (`/kb` here). Any other path under `/kb/` that is not a file of its own, nor PHP, goes to the gallery (`try_files`); other files there (another app's) are left alone. The gallery reads the address from the original `REQUEST_URI`, which php-fpm passes on (the standard `fastcgi_param` does): no name passes through a rewrite, so spaces, `&`, `#` and `%` in names are safe.

Check: `curl -I https://yoursite.com/kb/IMG_0412.jpg` should answer with the gallery's page (it carries `X-Gallery-Tidy: 1`), or 404 for a photo that isn't there: never the picture. The rules assume the usual `index index.php;` and a `location ~ \.php$` for php-fpm. Behind `proxy_pass` instead of php-fpm the gallery sees the rewritten address, so the tidy addresses don't work there (the files stay locked, the check says tidy addresses aren't working, and the links stay in the long form); pass the real client address and protocol on. Set **`NGINX_ACCEL_REDIRECT_PREFIX`** to `/kb`, matching the location: the gallery then answers with `X-Accel-Redirect` and nginx sends the file itself.

nginx can only send files under the gallery's own folder, so photos from [Archive elsewhere](getting-started.md#archive-elsewhere) are always sent by the gallery, with the setting on or off (they have no address of their own on the web server, so there is nothing to lock for them).

**Apache** (works on FTP-only hosting). Save as `.htaccess` in the gallery's folder (add to the end if there is one):

```apache
# ===== gallery rules: begin (for /kb/) =====

# needed: the photo and video files themselves are never sent by their address, whatever else rewrites the request
# ((?i) matters: camera files are often IMG_0412.JPG; on Apache a photo's own address therefore stays refused: the tidy photo address needs nginx)
<FilesMatch "(?i)\.(jpe?g|png|gif|webp|bmp|heic|heif|mov|mp4|m4v)$">
    Require all denied
</FilesMatch>

# needed: the gallery's data files (everything starting .gallery-) are never public (a second layer)
<FilesMatch "^\.gallery-">
    Require all denied
</FilesMatch>

# needed: notes files are never sent by their address either (the gallery shows what may be seen of them)
<FilesMatch "(?i)\.(md|markdown)$">
    Require all denied
</FilesMatch>

# optional: tidy addresses: /kb/Europe/France (a folder), /kb/k7QpR2mX (a share link) (needs mod_rewrite; without it this part is skipped)
# (any path that is not a file of its own goes to the gallery; other files are left alone)
<IfModule mod_rewrite.c>
RewriteEngine On
# (a folder below with rewrite lines of its own still gets these first; Apache 2.4.8 or later)
RewriteOptions InheritDownBefore
# (refused by their shape, whether or not such a file or folder exists, so a refusal says nothing about what is there)
RewriteRule \.(jpe?g|png|gif|webp|bmp|heic|heif|mov|mp4|m4v)(/.*)?$ - [F,NC]
RewriteRule (^|/)\.gallery- - [F]
# (nothing else inside the gallery's folders is sent by its address: the gallery answers, so a private folder's other files can't be fetched by guessing their names)
RewriteCond %{REQUEST_URI} ^\/kb\/[^/]+/
RewriteRule ^ /kb/index.php [L,QSA]
RewriteCond %{REQUEST_URI} !^\/kb\/index\.php$
RewriteCond %{REQUEST_URI} !^\/kb\/$
RewriteCond %{REQUEST_FILENAME} !-f
RewriteRule ^ /kb/index.php [L,QSA]
</IfModule>

# ===== gallery rules: end =====
```

A bare photo address answers 403 whatever else rewrites the request (a subdomain or alias pointing at the folder, a folder's own `.htaccess`, extra path after the name): the refusal comes before any rewrite, which is what keeps the files safe. **So on Apache a photo keeps its long address** (`?folder=…&photo=…`, `?img=`, `?original=`); the tidy addresses are folders and share addresses, handed to the gallery by the rewrite, and without mod_rewrite the gallery works with its long addresses. With mod_rewrite, an address shaped like a photo's or a data file's is refused by its shape too, whether or not such a file or folder exists, so a refusal says nothing about what is there; `RewriteOptions InheritDownBefore` (Apache 2.4.8 or later) makes a folder with rewrite lines of its own still get these rules first, and a request that reaches the gallery's folder through a rewrite above it (a subdomain or a second name mapped onto it) is handed to the gallery as well. The tidy photo address (and `?full`, `?orig`) needs nginx. **It depends on `AllowOverride`**: if the server doesn't read `.htaccess` there (`All`; the rewrite needs `FileInfo`), the rules are silently ignored, so check with `curl -I` (expect 403). A real folder typed without its closing slash is first sent to the slash form by Apache itself (one redirect), so the gallery's folder links carry the slash there; that redirect also lets anyone tell a private folder from a missing one, which is Apache's and the gallery can't change. If MultiViews is on for the folder, turn it off (`Options -MultiViews`): it can say that a file exists under a name asked without its extension. The data files stay safe regardless (their own guard; the visitor log, a SQLite file, and the backup, a ZIP, have a random name in place of a guard).

**Private and Only me folders need these rules.** Without them your web server answers an address such as `/kb/SecretDrawer` itself, before the gallery runs: a folder that exists gets a redirect, a 403 or a file listing, one that doesn't gets 404, which tells anyone who guesses a name that the private folder is there. The status line under *Web server rules* turns red when a private or Only me folder exists and the rules aren't in place.

**The admin checks for you.** Each time it opens, your browser (not the server) asks, without signing in, for one photo and one cached thumbnail by their plain addresses (HEAD requests, nothing downloaded), for a folder by its tidy address (no closing slash), a photo by its address, and a share address. The line above the blocks has a chip for each: green when it works, red when private photos should be locked and aren't, grey when an optional rule is not set up or the check couldn't be made. **The gallery's own links use the tidy addresses only while this check last found them working** (folder cards, the way up, the copy buttons, the photo link menu, message previews; for visitors too). If the check finds them gone (the rules removed, the site moved), the links go back to the long forms, which always work.

## Troubleshooting

- **Something in a notes file didn't work** (a misspelt file in `{photos:}`, a duplicate claim, a missing `{gallery}`, a directive cut off by a blank line): it is excluded rather than erroring, and a collapsed "⚠ N setup notices for the gallery owner" banner says what. Once an admin password exists only the signed-in owner gets it.
- **A folder from elsewhere shows nothing:** the setup notices say when its path is missing or unreadable, and the Health check names it.
- **The password form keeps appearing after the right password:** the browser isn't keeping the login cookie. Check cookies aren't blocked and you're on HTTPS (the cookie is `Secure`).
- **"Nothing was saved: a settings file in this folder can't be read"** means a folder's `.gallery-items.php` was cut short or damaged (a full disk, a half-finished copy, a typo in a hand edit). The gallery **hides that whole folder from visitors** until you fix it (you still see everything, with a notice naming the folder), and saves nothing over it, so the file can still be repaired or restored from a backup. Put a good copy back, or delete the file to start that folder fresh (its private flags are then gone, so mark them again). The Health check lists such folders.
- **"Nothing was saved: this folder isn't writable"** means PHP can't write there, the most common hosting snag. Three things write to folders: saved captions and settings, view counts and the thumbnail cache. The gallery still works without them (the cache falls back to originals). Give the web server's user write permission on the folder, including any [extra folder](getting-started.md#archive-elsewhere) you edit. It never says "Saved" for something it couldn't write.
- **Not sure what's wrong with an install:** open the [Health check](admin.md#health-check).

## Security notes

**What it does**
- Everything it writes is private (guarded data files, [above](admin.md#data-files-are-guarded)). Output is HTML-escaped everywhere, and a request can only *select* among files the script found itself, never name a path (`..`, symlinks, wrong-case spellings and NUL bytes are refused).
- **Logins:** a form with a constant-time compare and a fresh session id; HTTPS-only admin and sign-in (except `localhost`; a request counts as https when the connection is TLS, the port is 443, or it carries `X-Forwarded-Proto: https`, a header the gallery believes **from any client**, so a proxy in front of it must set it itself (Cloudflare, Traefik and nginx with `proxy_set_header X-Forwarded-Proto $scheme;` do): a visitor can't add it to your browser's requests, so this can't be used against you, but it means the https-only rule is only as strong as that header); a throttle (five wrong access codes, or setup codes, in 15 minutes pause that address for a minute; the page says so, counts the seconds down and returns to the sign-in by itself; a session that is already signed in is never held back by it, and the lockout is written down in the Visitors tab; kept small: addresses with no lockout and no recent failure are forgotten, and an IPv6 visitor counts by their /64); CSRF tokens on every write; a stale-edit check; an `HttpOnly`, `SameSite=Strict`, uniquely named session cookie. **Every cookie is kept to the gallery's own folder** (`/trip` for a gallery in `/trip/`), so other applications on the same domain are never sent them.
- **Saves are whole-file.** A data file is replaced by a complete new one, so a visitor reading while you save never sees it empty or half-written. A file that holds your own work (a folder's settings, the share links, collections, the settings file) and cannot be read is treated as private, never as "nothing set", and is never overwritten (see Troubleshooting); the files that only keep records (the sign-in throttle, the signed-in browsers' list, lockouts, the backup's state, the Health check's cache) are made again when one is damaged. Thumbnail and clip file names are a keyed hash, so they can't be worked out from a photo's name and date. The map code (Leaflet, from cdnjs) is loaded with an integrity hash. PHP's version is not sent and errors are logged, not printed.
- The admin, every sign-in page and the pages the owner is shown are `no-store` and can't be framed by another site, and the admin and sign-in pages can't post forms elsewhere (a public or share-link page can be framed: it is public anyway); every response carries `nosniff`.
- **A script policy on every page** (`Content-Security-Policy`): the only scripts a page may run are the ones the gallery wrote into it, each carrying that page's own random mark (the map library too, from cdnjs, also checked by its hash); no outside host is allowed as such, since a host would let in every library it serves. No `onclick` or other script in the markup, no plugins, no other base address. So if text someone else chose (a file name, a caption) ever reached a page as markup without being escaped, a script in it would not run: a second wall behind the escaping. What it does not cover: text that got into one of the page's own scripts (the escaping into those scripts is the only wall there), and injected styles, `<meta>` redirects or frames. If you add your own `Content-Security-Policy` header in the web server, keep `script-src` out of it, or the gallery's pages stop working. **Behind Cloudflare**, the features that put scripts into pages (Email Address Obfuscation, Rocket Loader, Web Analytics' automatic beacon) are refused by this policy: switch them off for the gallery (an email address in a note would otherwise show as "[email protected]"). Every page says how it may be cached: the owner's, sign-in and share-link pages `no-store`, a stranger's page `no-cache` (a cache in front must ask each time, so no two visitors get one page and its mark); pictures stay cacheable.
- **Share links** are 8 random letters and digits (16 before 2.6.6; both work), compared in constant time; the sign-in they give is bound to the link and checked against its record on every request; wrong addresses are throttled; every link that doesn't work looks the same; and a person using one can't see, or be told about, what it doesn't cover. Hidden locations are removed from what a link hands out.
- Private items stay out of shared caches (`private, no-store`); ordinary photos stay cacheable, and a replaced photo gets a new `&v=` tag so browsers fetch it.
- The Host header is used in absolute URLs only if it looks like a real host name.

**Limits**
- A web server hands out any file it can see: private needs the [server rules](#locking-down-the-files).
- Your files keep their GPS. Every copy sent to a signed-out visitor (or to someone on a share link not set to show all locations) has it taken out while *Scrub location data* is on (the default); with it off, only where you hide the location.
- **A share link is a bearer secret:** whoever has the address can use it until it ends. Behind Cloudflare or another proxy, set `TRUSTED_PROXY` so a link's log and the throttle see the real visitor.
- A short password can be guessed from its hash.
- **Behind a reverse proxy the script believes what the server tells PHP** (`REMOTE_ADDR`, `HTTPS`, port 443, `X-Forwarded-Proto`). With php-fpm that is right. With `proxy_pass` to PHP on the same machine every visitor looks like `127.0.0.1`, so the HTTPS requirement protects nothing and the throttle is shared: pass the real address and protocol, or keep PHP behind FastCGI.
- Images and Markdown are processed from folders **you** control; it isn't built to accept uploads from strangers.

Found a security problem? Open a GitHub issue, or contact the author privately if it shouldn't be public yet.
