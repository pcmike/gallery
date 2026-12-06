# Link view: what a share link's cookie grants, and when its navigation applies (FINAL DESIGN FOR REVIEW, nothing built; 2026-11-26)

Replaces the earlier "Continue button / refusal page / token" design, which is DROPPED (it added the only real attack surface and is not needed).

## The problem (owner's own case, confirmed)
A browser held a share-link cookie for a link scoped to "Eurotrip (everything)" with "Show only these" on. Signed in as the owner the cookie was
ignored. Signed out, it took over: `/p` showed only Eurotrip although `Sunrises` is a public folder; a private window showed it. The owner's own
visits while signed out were also logged against that link. Confirmed on the owner's site: after the sign-out fix (3572df4) Sunrises shows on sign-out.
The sign-out fix removes the owner's instance of it; a guest who opened a narrow link has the same problem in their own browser, for up to a year.

## The rule (owner's two questions, judged separately)
- **Content: what can they see?** The link cookie decides, as it does today: whatever the link grants (hidden photos in a public folder, private
  folders it covers) is shown wherever it belongs, in any view. Eurotrip clicked into from `/p` shows its 58 private photos.
- **Navigation: how far can they wander?** The ARRIVAL decides. Arriving through the link's own address, or at a place the link covers = the link's
  navigation (what "Show only these" narrows, the link's banner, its front page). Arriving anywhere else (typed `/p`, a bookmark of an uncovered
  place, a link from elsewhere) = open navigation: the whole public gallery, nothing narrowed. Clicks keep whichever navigation they arrived with.
- `/p` typed therefore shows: everything public + whatever the link grants (private cards included), not narrowed.
- A private page the link does not cover: "not found" for the cookie holder, as for anyone. No special page, no button, no token.

## Mechanism
1. `link_viewer()` keeps answering "which link's grants apply" (content). UNCHANGED, so the 22 call sites that mean content stay as they are.
2. New `link_view_navigation()` = "is this request in the link's navigation?" It gates ONLY: the "show only" narrowing (one place today:
   `viewer_may_see_item`), the link's expiry banner, the link's front-page/opening-place behaviour, and (decision below) logging.
3. A signed **navigation marker** (session cookie: mode L (link) + link id + time of last page, or O (open)); signed with the install secret.
   It records a navigation mode only; it never grants anything. Absent or damaged = undecided = the request is judged as an arrival.
4. Arrival test, for page navigations only (never pictures/videos/scripts/downloads): Sec-Fetch-Site same-origin = a click (keep the marker's mode);
   none / cross-site / same-site = an arrival. A browser that sends no Sec-Fetch-Site: the Referer decides (the gallery's own normal pages set no
   Referrer-Policy, so a click carries the gallery's own address and a typed address or bookmark carries none): Referer on this gallery = a click;
   no Referer or another site's = an arrival. A missing or ambiguous signal always means ARRIVAL (judged by target): the failure direction is the
   open public view, never narrower. No idle clock (owner 2026-11-26: a typed /p within any window must give the public view). The marker also
   needs no idle time, only the mode and the link id.
5. An arrival chooses the mode by its target: the link's own address, or a place the link covers (front page for an Everything link, a folder in or at a
   scope folder, a photo it allows; ancestors that are only on the way to a covered folder do NOT count) = L; anything else = O. Map/slideshow/collection
   pages take their folder's answer. An unknown kind of page keeps the current mode.
6. Every pre-existing check of item access (`viewer_may_see_item`, `link_allows_item`, folder visibility, downloads) is untouched: a wrong mode can only
   change narrowing and banner, never open an item to someone who could not see it.

## Decisions to settle in the design pass (defaults proposed)
- Downloads: a link holder is never worse off than a stranger. A PUBLIC item: allowed if the public rule OR the link's rule allows it. A private item that
  only the link grants: the link's rule alone. (The old code applied the link's rule to everything a link holder views, which could take a public
  download away: against "a link only adds". A first draft of this default, "covered items follow the link's rule", still could, inside a covered
  folder; corrected 2026-11-26.)
- Logging: link navigation -> the link's log; open navigation -> the public log if on; an open of a private item that only the link grants is also
  written to the link's log. (An Only me photo address ignores the link entirely: no banner, public log; unchanged from what was agreed.)
- Idle limit: NONE (replaced by the Referer fallback above).
- The link form's "Show only these" wording and the guide: a link's narrowing applies when you arrive through it.

## How it can go wrong, and what stops it
| Risk | Direction | Stopped by |
|---|---|---|
| Arrival misjudged (a reload read as typed) | guest sees the open public gallery: wider, never private | tests in Chromium; failure is benign; link address always restores |
| Header-less browser: Referer stripped by a privacy tool, so a click reads as an arrival | open public view instead of the narrowed hub: benign | Referer fallback; missing signal = arrival; documented |
| A content place misclassified as navigation | granted photos vanish in open mode (a bug, not a leak) | the Eurotrip scenario tests, each of the 22 `link_viewer()` sites classified and covered |
| A navigation place misclassified as content | narrowing persists in open mode (the original bug) | same tests; a source test lists every reader of the link cookie |
| Coverage judged wrongly | wrong navigation only; access is still judged per item | per-item rules untouched; coverage tests (folder, nested, photo, ancestor-only, mixed) |
| Marker forged or moved to another link | changes only the forger's own navigation | signed, bound to the link id |
| Cache serving a page built for another mode | wrong navigation shown | `Vary: Cookie, Sec-Fetch-Site, Sec-Fetch-Mode` and `Cache-Control: private` on those pages |
| Two tabs: arrival in one flips the other's clicks | benign | documented |
| Existing guests see a change on `/p` | intended | CHANGELOG + guide |
| Wrong-code Only me attempts | none: unchanged | existing tests |

Security stance: no new input, no redirect, no token, no new page, no echoed data; content access identical to today; the new decision can only REMOVE
a narrowing. The remaining attack surface is the marker cookie, the arrival-header parsing and the coverage function.

## Cases (each a test; new server tests must fail on the old build)
The owner's scenario, link "Eurotrip (everything)" + Show only on, cookie held:
1. Typed `/p`: Sunrises and every public folder listed and openable; Eurotrip listed; nothing narrowed; no banner.
2. From that page, click Eurotrip: its public photos AND the 58 private ones show (grants).
3. Link's own address (first open, and re-open with the cookie, which is not counted): lands in the link's navigation; clicking "up" to the front page
   shows the link's narrowed front page (Eurotrip only).
4. Typed or bookmarked address inside Eurotrip (public or private page): link navigation, content as in 2.
5. Typed address of an uncovered PUBLIC folder (Sunrises): open navigation, public content.
6. Typed address of an uncovered PRIVATE folder: "not found", byte-identical to a stranger's.
7. Click from inside the link's navigation to an uncovered public place: stays in the link's navigation (narrowed as the link says).
8. Reload and back/forward in each mode (Chromium); a request with no Sec-Fetch-Site: with a Referer on the gallery (click), with none (arrival), with another site's (arrival).
9. A second link's address replaces the first's cookie and marker; the first link then means nothing.
10. An Only me photo address, with a link cookie held: ignores the link (no banner, public log, no narrowing).
11. Owner signed in / private-view password: unchanged and still win. Owner sign-out already clears the cookies (3572df4).
12. Link paused, ended, expired, deleted: no grants, no navigation; a used-up link still serves its cookie holder (as today).
13. Closed gallery: a cookie holder is let in as today; a stranger is not.
14. Media addresses (picture, video, ZIP, download) follow the same grants; they never decide navigation.
15. Link-preview bots (no cookie): unchanged. Owner's "Preview as this link": unchanged.
16. Logging per the decisions above; the owner is never logged.
17. A forged, truncated, other-link or replayed marker: ignored (undecided), never an error, never more access.
18. Every other link scope type (Everything, Just the public gallery, Some folders and photos, Some photos, Public items only) in both modes.
19. Source test: the link cookie is read in exactly the places that are expected.
20. The browser suite: typed address vs click vs reload vs back, desktop and iPhone-sized, in real Chromium.

## After it is built
One independent Fable security audit (report-only, one agent, cost stated first), brief: abuse every part of it (marker, arrival parsing, coverage,
caching, logs, Only me codes, closed gallery, every scope type). Findings verified by me, fixed with tests, suites rerun, reported before any commit
beyond the dev branch.
