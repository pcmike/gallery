# Gallery

**A single-file, drop-in PHP photo gallery** for trips, family albums and "for sale" listings. No database server, no dependencies, no build step: put `index.php` in a folder of photos and it shows a gallery.

<p align="center">
<a href="https://github.com/pcmike/gallery/releases/latest"><img src="https://img.shields.io/github/v/release/pcmike/gallery?color=5865f2" alt="Latest release"></a>
<a href="docs/guide/getting-started.md"><img src="https://img.shields.io/badge/PHP-8.3%2B-5865f2" alt="PHP 8.3+"></a>
<a href="LICENSE"><img src="https://img.shields.io/badge/license-MIT%20%2B%20Commons%20Clause-5865f2" alt="MIT license with the Commons Clause"></a>
<a href="src"><img src="https://img.shields.io/badge/source-32k%20lines-5865f2" alt="About 32,000 lines of source (PHP, JavaScript and CSS), built into one file"></a>
</p>

<p align="center"><img src="docs/images/gallery-desktop.webp" alt="A trip gallery on a computer: three folder cards with covers, dates and photo counts" width="860"></p>

## Why you might like it

- **One file.** Upload `index.php`, open the folder in a browser, done. Folders become albums, to any depth.
- **Made for phones as much as computers.** A sharp, fast grid, a full-screen viewer with swipe, captions and a small map, and an admin that works with your thumb.
- **A slideshow and a photo info panel.** One press plays a folder as a slideshow (shuffle, speed, videos play to their end, a clean full-screen photo with the controls fading away). Each folder can offer an info panel with what the photo's own file says (camera, when it was taken, its size, position), with gallery-wide switches for every field and the location switches always respected. [Notes, folders and the viewer](docs/guide/notes-and-folders.md)
- **Private photos you can still share.** Hide any photo or folder, then send a temporary link that shows only what you chose, can be limited to a number of browsers or a date, and can be paused or revoked at once. You see who opened it.
- **A cover that keeps up.** A folder's (and the front page's) cover can be **Most recent** or **Random** (one a day) as well as a photo you pick, so a folder you keep adding to always shows its latest, in its card and in message previews; the front page takes any *public* photo in the gallery, or simply follows a public folder's cover (point it at *Sunrises* and it shows whatever Sunrises shows). The folder settings page is laid out around it: the cover beside who can see the folder, and the rarely used options in one box that stays closed until something in it is customised.
- **Who can see each folder, in one choice.** Public, **Unlisted** (open to anyone who has the address, left out of every list), Private, or Only me; a folder inside a stricter one follows it, and the owner gets a menu of links to any photo.
- **Folders only you can open, and albums that stand alone.** Keep an Only me folder for yourself and share its photos one at a time by their own links (replaceable in one press), and let someone who arrives on one album see just that album.
- **Hand-picked collections.** Group folders and single photos from anywhere under a name of your own ("Best of Paris") as a card of its own, without moving anything on disk, and give a share link just that set; each member shows only to people who could already see it.
- **Edit on the page.** A pencil on every photo for the caption, place and privacy; select many photos to change them together.
- **Everything else is opt-in.** Folders show as albums from the start; maps, video, share links and passwords stay off until you switch them on, and the admin says what each one publishes. Nothing about your photos leaves your server unless you turn it on (a map loads its tiles from OpenStreetMap when someone opens one). The one thing the server does by itself is the daily look at GitHub for a newer version, which you can switch off (`CHECK_FOR_UPDATES`).
- **Looks after itself.** A health check for the server (it says when a new version is out, and can install it with one press and go back), a built-in backup of everything it has made, and guarded data files.

## Quick start

1. **Download** `index.php` from the [latest release](https://github.com/pcmike/gallery/releases/latest).
2. **Put it in a folder of photos** on any host with PHP 8.3 or newer. Open that folder's address: it is a gallery.
3. **Open `?admin`** (for example `https://example.com/trip/?admin`). The first time, it asks for a code from a small file it made beside `index.php`, then for the password you want.

```
your-folder/
  index.php     <- this file
  photo1.jpg
  Rome/         <- a folder becomes an album
```

More: [Getting started](docs/guide/getting-started.md), with recipes for a plain gallery, a for-sale listing, a trip album, private photos and iPhone photos.

## See it

<table>
<tr>
<td width="50%"><img src="docs/images/viewer-desktop.webp" alt="The full-screen viewer on a computer, with a caption and a small map of where the photo was taken"><br><sub><b>The viewer:</b> arrow keys and swipe, captions, links, a map when the photo has a place.</sub></td>
<td width="50%"><img src="docs/images/admin-desktop.webp" alt="The admin shell on a computer: a sidebar with Features, Collections, Edited, Shares, Visitors, Changes and Settings, and a folder open with its private photos marked"><br><sub><b>The admin shell:</b> your folders on the left, your gallery on the right; private photos are marked.</sub></td>
</tr>
<tr>
<td width="50%"><img src="docs/images/features-desktop.webp" alt="The Features page listing each optional feature with an On or Off label"><br><sub><b>Features:</b> everything you can switch on, and where each one stands.</sub></td>
<td width="50%"><img src="docs/images/shares-desktop.webp" alt="The Shares page listing three share links with how many browsers have opened each"><br><sub><b>Share links:</b> who it is for, how many browsers have opened it, and a button to copy it.</sub></td>
</tr>
</table>

<table>
<tr>
<td width="25%"><img src="docs/images/gallery-phone.webp" alt="A folder on a phone"><br><sub><b>On a phone</b></sub></td>
<td width="25%"><img src="docs/images/viewer-phone.webp" alt="The viewer on a phone"><br><sub><b>The viewer</b></sub></td>
<td width="25%"><img src="docs/images/admin-phone-gallery.webp" alt="The owner's page on a phone, with edit tools on each photo and a bottom bar"><br><sub><b>Your page, signed in</b></sub></td>
<td width="25%"><img src="docs/images/admin-phone-menu.webp" alt="The phone Menu listing Features, Collections, Edited, Shares, Visitors, Changes, Settings and the folders"><br><sub><b>The Menu</b></sub></td>
</tr>
</table>

*The screenshots show a demo gallery of public-domain photographs ([credits](docs/images/CREDITS.md)).*

## What it does

- **Albums and notes:** folders (as cover cards, or flattened into one page, folder by folder, with pills to jump between them), captions, places, Markdown notes with sold/reserved markers, photo order you control. [Notes, folders and the viewer](docs/guide/notes-and-folders.md)
- **Tidy addresses:** with the server rules in place, `/photos/Europe/France`, and on nginx `/photos/Europe/France/IMG_0412.jpg` (add `?full` or `?orig`); the gallery's own links use them. [The server](docs/guide/server.md#locking-down-the-files)
- **Private items and share links:** hide photos, then send links that show only what you choose, and see who looked at what in the Visitors tab (it needs PHP's SQLite). [Private items, share links and sharing](docs/guide/private-and-sharing.md)
- **The admin:** a shell on computers, a bottom bar on phones, a health check, a list of every signed-in browser with its address history, and passkeys (sign in with your fingerprint or face; optionally passkeys only). [The admin](docs/guide/admin.md)
- **Settings:** every setting, its default and where to change it. [Settings](docs/guide/settings.md)
- **Servers:** locking down the data files, nginx and Apache rules, troubleshooting, security. [The server](docs/guide/server.md)
- **Upgrading:** what changes at each version, and what to back up. [Upgrading and backups](docs/guide/upgrading.md)

The full manual is in **[docs/guide](docs/guide/README.md)**. What changed in each version is in the [CHANGELOG](CHANGELOG.md); an example notes file is in [examples](examples/example-forsale.md).

## Status

A personal project, actively developed. Contributions: see [CONTRIBUTING](CONTRIBUTING.md).

**License:** MIT with the [Commons Clause](https://commonsclause.com), see [LICENSE](LICENSE). In plain words: use it, change it and share it freely, for yourself or for your own business's gallery; you may not sell it, or sell a product or service (including hosting or paid support) whose value comes mainly from it. Versions up to 2.4.1 were released under plain MIT and stay that way.

---

created by [github.com/pcmike](https://github.com/pcmike)
