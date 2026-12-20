# Changelog

All notable changes to this project are documented here. The format is
[Keep a Changelog](https://keepachangelog.com/en/2.0.0/) 2.0.0, and this project adheres to
[Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## 3.6.4 - 2026-12-20

A watermark is the mark pressed into the paper — quiet, but hard to forge. This release is a
security audit of the 3.6.3 tree, run on PHP 8.5.14: the CSRF gap on GET admin actions,
anonymous updater modes, missing trust anchors in the self-updater, the symlink tunnel in the
file layer, media served under a false type, and lower-severity hardening items found by four
independent audits. The documented v2 contracts (download URLs, machine API envelope, admin
action names) stay unchanged.

### Added

- `SECURITY_HSTS_SECONDS` (default `0`, off): emits `Strict-Transport-Security: max-age=<value>`
  on HTTPS requests once set (for example `31536000`).
- `MDSCRIBE_RELEASE_PIN` (environment): pins the release archive by sha256; the updater refuses
  an archive that does not match before reading it.
- Health checks `setup-log` (a leftover `storage/logs/setup.log` after setup) and `docroot`
  (Layout B reminder).
- Tests: media magic bytes, symlink containment, the admin CSRF gate, auth hardening, updater
  trust anchors, search snippet escaping, sanitizer `srcset`/protocol-relative/`data-*` checks,
  and literal-render pins for template syntax (`{{7*7}}` stays `{{7*7}}` — MD.Scribe has no
  template engine, so a third-party report claiming SSTI through Jinja describes another
  product).

### Changed

- Admin JSON API: GET reaches only the read-only allowlist (`file.read`, `revision.list`,
  `revision.read`, `update.status`, `backup.list`, `trash.list`, `index.stats`, `logs.tail`,
  `health.run`, `links.check`, `update.check` without `force=1`); every other action is
  POST + CSRF and answers `405` on GET. The panel's forced update check now POSTs.
- `updater.php`: the HTML modes `?update=true` and `?restore=…` require POST + an admin session
  + the CSRF token; the landing page (tracked files) is visible to signed-in administrators
  only.
- Machine API prefers `X-Api-Key`; a key in the query string still works but is deprecated and
  logged on every use (updater and render API).
- `X-Powered-By` is no longer sent; the session cookie's Secure flag follows the
  trusted-proxy-aware HTTPS test; `Request::origin()` validates the Host header and the
  sitemap/RSS responses carry `Vary: Host`.
- `league/commonmark` constrained to `>=2.10.15` (three advisories against 2.10.7:
  GHSA-jj45-w5cj-2hc8, GHSA-8q9g-2c37-97xp and a low one); `composer audit` is clean.
- `bootstrap.php` verified on PHP 8.5.14.

### Fixed

- **Markdown line-length DoS (high).** Inline parsing cost is quadratic in the length of one
  line: measured on PHP 8.5.14 with commonmark 2.10.15, 100 kB of `*b* ` on one line takes
  ~10 s while the same bytes as plain text take 44 ms. Content-size caps alone do not stop it
  (256 kB via the machine render API, 4 MB via the clipboard preview, which is enabled by
  default for readers). `InputGuard` now refuses user input with a line over 4000 bytes at
  the entry points: render API `413 line_too_long`, clipboard preview/save, admin preview and
  reader upload. Documents already stored on disk are not re-checked.
- **CSRF on GET admin actions (critical).** `AdminKernel::handle()` validated the token only on
  POST while the action name came from the query string; a top-level cross-site GET
  (SameSite=Lax sends the cookie) could run `settings.regenerate-key`, `index.rebuild`,
  `cache.clear`, `update.apply`, `logout` and others without a token.
- **Anonymous updater modes (high).** `updater.php?update=true` and `?restore=` applied code
  changes without any authentication when the ALLOW_* flag was on.
- **Updater trust anchors (high).** `tag_name` from the GitHub API is compared with the manifest
  version inside the archive; the download length must equal the reported asset size; manifest
  paths are validated (`..`, leading `/`, backslash refused, not skipped); release notes are
  cached with HTML tags stripped.
- **Symlink tunnel in the file layer (medium).** `ensureParentDirs()` and `createFolder()`
  created directories through a symlink pointing outside the browse root; `scan()` and `tree()`
  followed symlinks and listed or indexed files outside the root. Directory chains are created
  segment by segment with an `insideRoot` check, and walkers skip links (a root `content`
  symlink and links that stay inside the root keep working).
- **Media served under a false type (medium).** `/content/*.svg` was reachable statically in
  Layout B (the root `.htaccess` did not deny `content/`); the media controller now checks
  magic bytes (SVG must begin as an SVG document) and answers 404 on a mismatch, and
  `validateMedia()` re-checks the extension after symlink resolution. `storage/` gets a
  deny-all `.htaccess` on first run; nginx rules are documented.
- **Search snippet escaping (medium).** Past the tenth result the fallback used the raw stored
  excerpt while the template prints it unescaped; it is now escaped with the same contract as
  `snippet()`.
- `HtmlSanitizer`: `srcset` candidates go through the same scheme/external-image policy as
  `src`; protocol-relative image URLs obey `ALLOW_EXTERNAL_IMAGES`; `data-*` values carrying
  scheme-only payloads (`javascript:`, `data:` — no `://` needed) are removed.
- `AdminAuth`: the one-time setup code carries its issue time and expires after 24 hours
  (legacy bare codes are accepted once and stamped); usernames over 64 characters or with
  control bytes are rejected before comparison; failed-attempt counters are updated under
  `flock`.
- `adminUploadMd`: checks the PHP upload error and `is_uploaded_file()`; its comment no longer
  claims admin uploads bypass `DISABLE_UPLOAD` (they never did).

### Verification

- PHPUnit on Windows, PHP 8.5.14: 290 tests, 988 assertions, 12 skipped (the symlink cases need
  a privilege Windows does not grant; CI runs them on Linux); PHPStan level 6 clean; doctrine
  checker 12 checks, 0 errors, 0 warnings.
- `composer audit`: no advisories. `php -l` clean across `src`, `public`, `templates`, `tools`,
  `tests`. Browser gate (`check-render.mjs`) and release artifact check ran before publishing.

## 3.6.3 - 2026-11-14

An errata slip lists what a book got wrong. Both fixes here were found the same way: by
opening a page that had been working and getting a 404.

### Fixed

- **The library listed file names with their first character missing.** `scan()` walks a
  base directory that the path validator returns already resolved through `realpath()`, then
  built each relative path with `substr($full, strlen($root))` — where `$root` was the
  *unresolved* browse root. When the content directory is a symlink (the documented release
  layout: `<release>/content -> mdscribe-data/content`) the two prefixes differ in length,
  the cut lands inside the last segment, and every file in a sub-directory loses its first
  letter. Measured in production: `index.md` was listed as `ndex.md`,
  `autoyap-roles-security-2026-11-13.md` as `utoyap-roles-security-2026-11-13.md`, and every
  link the browser offered answered 404 while the viewer itself was fine
  (`?file=autoyap/autoyap-roles-security-2026-11-13.md` → 200). Paths are now relative to
  the same resolved root the walk started from, and a path outside it is logged and skipped
  instead of truncated. Three tests build that layout; with the old arithmetic all three
  fail.
- **A config that cannot be read is no longer replaced with defaults.** `Config::load()`
  treated "file exists" as "file is readable", carried on with empty values and called
  `appendMissingKeys()`, which rewrote the file — destroying whatever it held. Measured in
  production: a config written by the CLI as `root:root 0640` was unreadable for the pool
  user, and the next request replaced 1 166 bytes of settings with defaults, taking the site
  name and the home document with it, without a word in the log. `readIniFile()` now
  distinguishes parsed keys, an empty or absent file (a legitimate first run) and an
  existing file that cannot be read; in the last case the app runs on defaults, marks the
  config unwritable and logs the failure.

### Verification

- PHPUnit on Linux as a non-root user: `OK (241 tests, 865 assertions)`, 0 skipped — the two
  cases Windows cannot stage (an unreadable config, a dangling symlink) run there.
- PHPStan level 6 clean; doctrine checker 12 checks, 0 errors, 0 warnings.
- Live check after the deploy: the browser lists `autoyap/autoyap-roles-security-2026-11-13.md`
  and that link answers 200; `?file=autoyap/…` still answers 200 for the folder form.

## 3.6.2 - 2026-11-14

A colophon is the note at the end of a book that says how it was made. This release is
about the same question for an archive: it is now byte-identical wherever it is built,
and a CI job rebuilds every published release to say so.

### Fixed

- **Settings written through a symlinked `.md.ini` no longer replace the link.** In the
  release-directory layout the deploy points `.md.ini` at `mdscribe-data/.md.ini`, the
  only runtime state an upgrade does not replace. `rename()` replaces the link, not its
  target, so the app's atomic write turned the layout inside out. Measured in production:
  after one page request `mdscribe.releases/3.6.1/.md.ini` was a 1 125-byte regular file
  while the data directory kept an 18-byte seed — and the next deploy seeds every release
  from that seed, so every panel setting (admin password hash included) would have been
  discarded silently. Writes now resolve a symlinked path once and land in the target,
  atomically, leaving the link in place. Two tests, one of them for a dangling link.

### Added

- **`.github/workflows/release.yml` — the published archive is rebuilt and compared.**
  On every `release: published` (and on demand) it builds the tag twice, asserts the two
  archives are byte-identical, compares the digest with the published asset through the
  API, and runs `verify-release` on the rebuilt copy. It never uploads: a job that could
  replace the published asset would make the comparison pointless.

### Changed

- **The archive is a deterministic zip.** Two builds of one commit used to differ by
  platform — same size, same 987 manifest hashes, digests `1259cc70…` on Windows and
  `ab6c1f2d…` on Linux — because `ZipArchive` decides the container's metadata itself.
  The archive is now written by hand with every choice fixed: Unix "version made by",
  mode 0644 per entry, the commit time in DOS format computed in UTC, no extra fields, no
  comment, sorted entries, deflate level 9. Measured after the change: the same commit
  built on Windows and on Debian (different PHP patch level, different Composer build,
  different timezone) gives **`6fe11549…`** on both, and `unzip -t` and python's
  `zipfile.testzip()` both accept it.
- **`COMPOSER_ROOT_VERSION` is pinned to the version being built.** Composer records the
  root package version in `vendor/composer/installed.php`, resolved from git: `dev-main`
  on a branch or an untagged commit, `v3.6.1` at the tag. That one file moved the digest
  by its whole value between a build made before tagging and a rebuild made after.
- **The cost of a shorter opcache window is measured.** One page request compiles 41 PHP
  files; a `stat()` of such a file costs 4.2 µs on this filesystem (2.2 µs when PHP's
  stat cache answers instead). `opcache.revalidate_freq=0` would therefore add about
  0.17 ms per request against a measured mean of 39 ms (n=30, p95 46 ms) — the window can
  be shortened without touching the response time. The direct A/B was not run: it needs a
  second pool on a host that serves 25 sites, and is recorded as not measured.

## 3.6.1 - 2026-11-14

### Fixed

- **The CSP header no longer repeats `img-src` sources.** With `ALLOW_EXTERNAL_IMAGES`
  on, production served `img-src 'self' blob: data: https: data:`: the base of the
  directive already ended in `data:` and the switch appended `' https: data:'`. A
  browser ignores the repeat, so nothing broke — which is why it survived: the CSP
  header is read by the browser and by no check in this repository. The policy is now
  assembled in `src/Core/ContentSecurityPolicy.php`, which collects sources per
  directive and de-duplicates them, so the class of defect is gone rather than the one
  string. Five tests pin it, including the exact production value.

- **`php tools/build-manifest.php` in a working tree no longer lists the local scratch
  directories.** It walked the filesystem and knew nothing about `.work/`, `.wiki/`,
  `.zwork/` or `.ragraf/`, so a manifest generated in a checkout came out at 5 139
  entries and 1 122 MB — a gigabyte of this repository's own code index, listed as
  shippable. Which files ship (`ReleaseBuilder::ships()`) and which the manifest
  describes (`inManifest()`) are now two named predicates in one place:
  `content/` and `tests/` travel in the archive but are never described, because an
  update must not replace the owner's documents. After the change: 987 entries,
  12.2 MB.

### Changed

- **The opcache window is measured, not assumed.** On the live pool (PHP 8.5.12
  fpm-fcgi, `opcache.validate_timestamps=1`, `opcache.revalidate_freq=60`) a replaced
  file keeps serving the old bytecode for **61 s** — polled once a second, flip at 61 s.
  A token-scoped `opcache_reset()` closes it on the **first** request (0.06 s), which is
  what `tools/deploy/mdscribe-deploy` does after the symlink switch. Also recorded: on
  this host `php -i` describes the CLI (where `revalidate_freq` is 2), not the pool;
  the effective values were read from inside a worker.


### Added

- **`tools/build-release.php` — the release artifact in one command.**
  The checklist had nine manual steps, and both ways of getting them wrong happened
  for real: an archive assembled from a git snapshot without `vendor/` (every page
  served a fatal once deployed) and an archive wrapped in `MD.Scribe-<version>/`
  while the previous release was flat (correctly refused by the deploy, but only
  after the tag was published). The tool clones the release commit
  (`--no-hardlinks`), installs runtime dependencies only, regenerates
  `config/manifest.json` inside that clone, checks that the code version, the
  manifest and `--version` agree, re-verifies every manifest entry against its file,
  and writes a flat archive plus its `.sha256`. It refuses a dirty tree without
  `--commit`, a file changed after the manifest was built, a missing manifest entry
  and a shipped file the manifest never mentions — naming the file each time.

- **Reproducible archives.** Two builds of one commit produced the same size and a
  different `sha256`. Both wall-clock dependencies were found and pinned to the
  commit time: the manifest's `generated` field (`tools/build-manifest.php` now
  honours `SOURCE_DATE_EPOCH`; unchanged behaviour when it is unset) and every
  file's mtime, which the zip records. Two builds of one commit are now
  byte-identical, so a published digest describes a build rather than a moment.

### Changed

- `tests/Unit/ReleaseBuilderTest.php` covers the checks that catch the two real
  failures: a changed file, a missing file and an unlisted file are each refused by
  name, the exclusion rules are pinned, and the archive is asserted flat,
  forward-slashed and reproducible.

## 3.6.0 - 2026-11-14

### Added

- **A rendering gate in CI** (`tools/frontend/check-render.mjs`, job `render`).
  21 structural checks in a real browser: diagrams rendered per page, no failed
  diagram, no empty icon, KaTeX nodes present with zero errors, display math
  inside the column, zero CSP violations, zero console errors, the table fits
  and wraps, the Mermaid bundle matches the major `package.json` asks for, the
  theme switch re-renders with other colours, and a generated fixture proving a
  server-side repair reaches the renderer while a broken diagram keeps its
  source. It drives the system Chrome through puppeteer-core: the checks are
  structural, so a downloaded pinned browser would add weight and nothing else.
  Proven by reverting the loader — the gate fails with `repair: the repaired
  source reaches the renderer`, exit 1.

- **`tools/verify-release.php` — the published artifact is verified, not assumed.**
  One command downloads the release asset, compares the digest the release
  publishes, extracts it, checks every manifest entry, refuses unexpected files,
  boots the extracted tree on a free port, runs the six routes CI smokes, and
  hands the base URL to the browser gate with `--root`, so the gate's fixture
  lands in the extracted copy instead of the working tree. Proven negative: one
  changed byte in a copy of the archive fails `integrity` and the page-version
  check, exit 1.
- **`tools/deploy/mdscribe-deploy` — placement that proves itself.** Verifies
  the digest, refuses an archive without `config/manifest.json` or
  `vendor/autoload.php`, checks the staged tree against its own manifest, swaps
  one symlink (`mv -T`), resets opcache, then verifies the live URL (manifest,
  six routes, version, PWA media type) and rolls back by itself when anything
  fails. `--dry-run` prints every step and writes nothing; `--status` and
  `--rollback` are read-only and reversible respectively.
- **`tools/deploy/verify-tree.php` — one tree against its own manifest**, used
  after the switch and available on demand; it reports missing, modified and
  unexpected files separately.

- **Two fingerprints that can be quoted next to a release tag.**
  `tools/deploy/verify-tree.php --fingerprint` prints one sha256 computed from the
  manifest's (path, sha256) pairs, so two installations of one release agree;
  `tools/deploy/page-fingerprint.php <url>` hashes the served HTML after
  normalising the CSP nonce and the CSRF token, so it is stable across requests and
  changes when the page changes. `mdscribe-deploy` prints both in a
  `=== release evidence ===` block after a successful deploy and after a rollback:
  a deployment report that only says HTTP 200 proves a request was answered, not
  what was answered.

### Changed

- **The self-updater now proves itself in tests.** `apply()` and `restoreApp()`
  are exercised end to end against a real zip through the substituted client: the
  manifest that travels with the archive must become the installed manifest, and a
  restore must bring the previous pairing back without dropping `backup.json` into
  the project root.

- **Asset drift is blocking, and it covers the vendored bundles.** The CI job
  rebuilt the frontend without `--vendor` and only warned, comparing `css/js`;
  a dependency bump could merge with `package.json` ahead of
  `public/assets/vendor/` and `src/View/Icons.php` and nothing failed. It now
  rebuilds with `--vendor` and exits 1 on any difference.
- **Tailwind scans only the files that carry class names.**
  `@import "tailwindcss" source(none)` plus the three explicit `@source` lines.
  Before this, v4 scanned the whole repository and the word "invisible" in a
  changelog entry added `.invisible` to the shipped CSS (60 918 → 60 602 bytes),
  so editing prose changed the bundle; now a prose edit leaves it alone, which
  is what makes the blocking drift check stable.

- **PHPUnit 12.5** (was 11.5). PHPUnit 12 reports any output a test produces as
  risky, and one test exercises a path where the application logs through
  rror_log(). The test now declares that line with
  xpectOutputRegex() instead of the suite silencing the check: the warning is
  part of the contract, so it is asserted rather than hidden.

- **The browser gate waits 45 s for the diagram settle.** The Mermaid bundle is
  5.5 MB; one run against the live site timed out at 25 s while the same page
  rendered a minute later and the next run passed 18/18. A real failure still ends
  with the same explicit FAIL line.

### Fixed

- **The updater replaced the files but not the manifest.** `config/manifest.json`
  is excluded from its own file list (see `tools/build-manifest.php`), so the
  replacement loop could never carry it: after an update the tree held the new
  release's files while still describing the old one, and every later `status()`
  reported the files it had just written as locally modified. `apply()` now
  installs the archive's manifest as part of the update and the previous manifest
  travels in the backup, so a restore puts the pairing back. Measured on a sandbox
  copy of 3.5.0: before the fix, 3.5.0 -> 3.4.4 left the manifest at 3.5.0 and
  `verify-tree` reported 81 modified files; after it, the manifest is 3.4.4 (949
  entries), `status()` reports 949 present and `verify-tree` reports 0 modified.
- **`restoreApp()` skipped every file in a subdirectory on Windows.** The iterator
  yields native separators, `config/manifest.json` failed the path allowlist and
  was silently dropped — including the manifest. Caught by the new restore test.

- **A deploy could remove `vendor/` and still look successful.** Running
  `rsync -a --delete` from a `git archive` (which never contains `vendor/`)
  deleted 731 files and every page served a PHP fatal. The deploy path now
  installs the release archive only, refuses a tree without
  `vendor/autoload.php`, and verifies the result on the live URL.
- **A switch did not change the code that ran.** opcache keys scripts by the
  path it was given rather than the resolved target, so after pointing the
  symlink at another release the site kept reporting the previous version for
  minutes, with `ts=0` on the cached entry; `systemctl reload php8.5-fpm` does
  not clear the shared segment. The deploy resets opcache through a one-shot
  token-scoped endpoint in the site docroot and removes it immediately.
- **Deployed files were world-writable.** An archive built by `zipfile` carries
  no POSIX modes and `unzip` produced `0666` on every file. `/opt/php85` runs
  the pool as a normal user, so any local account could rewrite the application.
  The deploy normalises directories to 0755 and files to 0644.

## 3.5.0 - 2026-11-14

### Added

- **Mermaid 12.3.0 for authors.** Edge IDs with animation (`A e1@--> B` plus
  `e1@{ animate: true }` / `e1@{ animation: fast }`), step-by-step flow
  animation (`e1@{ step: 1 }`, `flowchart.stepDuration`, `flowchart.stepNumbers`),
  the `A ---o B` and `A ---x B` edge markers, and the `@{ shape: … }` family
  (manual-file, cylinder, document, paper-tape and the rest). Verified on a
  18-diagram matrix in a live browser: 17 render, the 18th is the deliberate
  broken fixture.
- README translations for Russian, German, Chinese, Hindi, Spanish and French
  (`README.ru.md`, `README.de.md`, `README.zh.md`, `README.hi.md`,
  `README.es.md`, `README.fr.md`) with a language switcher in every language.
- Community and compliance files — `CONTRIBUTING.md`, `CODE_OF_CONDUCT.md`,
  `SUPPORT.md`, `SECURITY.md`, `CITATION.cff`, `.editorconfig`,
  `.gitattributes`, the pull-request template, issue forms, `CODEOWNERS`,
  Dependabot configuration — and `assets/social-preview.png` + `.svg` for the
  README banner.
- `.ghagent.json`, which records the repository's documentation contract for
  the steward (`ghagent audit`, `doc`, `changelog`, `assets`, `privacy`); the
  sample corpus under `content/` is excluded because it uses the application's
  own query routes and a deliberate dead-link fixture.

### Changed

- README rebuilt to the repository documentation contract: one-paragraph
  summary, table of contents, banner image, measured numbers and their source,
  "For agents" link, language switcher.
- CHANGELOG normalized to Keep a Changelog (ISO-dated version headings,
  standard change types); repository metadata (description, topics) refreshed
  to PHP 8.5.
- `AGENTS.md` reduced to a 118-line map (commands, invariants, traps, machine
  APIs, verification, prohibitions); the deep reference it used to carry moved
  to `docs/AGENTS-context.md`, and stale PHP 8.3 / 3.3.0 facts were corrected.
- Dependabot version updates moved from a weekly to a monthly cadence with an
  `open-pull-requests-limit` of two per ecosystem: the seven first-run pull
  requests showed that a bump only reaches a user when the owner regenerates
  `public/assets/vendor/` or the release archive, so the weekly stream asked for
  reviews without shipping anything.
- Two major bumps are deferred in `dependabot.yml` by version, not by update
  type: lucide-static `1.x` (icon names can change and `src/View/Icons.php`
  falls back to `circle-alert` without a word) and phpunit `13.x`
  (`require-dev` pins `^11.5`). An `update-types: semver-major` rule was
  rejected on purpose: `ignore` also silences security updates, so it would hide
  a future advisory along with the noise. The mermaid `12.x` deferral this
  section used to carry is gone — that major is taken below.
- **Mermaid 11.17.2 → 12.3.0.** The vendored IIFE bundle goes from 3.5 MB to
  5.5 MB raw (0.98 MB → 1.58 MB gzip) and stays loaded only on pages with
  diagrams. Authors gain edge IDs with animation (`A e1@--> B` +
  `e1@{ animate: true }`), step-by-step flow animation (`e1@{ step: 1 }`, 12.3+),
  the `A ---o B` / `A ---x B` markers and the `@{ shape: … }` family.
- **Mermaid 12's new defaults are pinned to the previous appearance.** 12 draws
  flowcharts with the `redux-color` theme, the `neo` look and an ELK layout,
  which would restyle every existing diagram silently; the loader sets
  `look: 'classic'` and `layout: 'dagre'` (`tools/frontend/src/js/mermaid.js`).
  Measured against 11.17.2 on the same document: a sequence diagram keeps its
  geometry exactly (`-50 -10 514 451` on both), a flowchart is laid out with
  12's wider spacing (`0 0 624.66 140` → `0 0 837.88 140`, same height, still
  scaled by `useMaxWidth`). `flowchart.htmlLabels` moved to the root key, where
  12 reads it; the per-diagram one is deprecated.
- `docs/development.md` gained a dependency policy section: which packages are
  installed at release time, which files travel inside the archive, what the
  frontend pipeline copies into the repository, and that the only outbound
  request the application makes is the updater's release check.

### Fixed

- Dead anchor in `docs/admin-guide.md`, a placeholder link in
  `docs/http-api.md`, and code fences without a language tag in `docs/`.
- Sample content still claimed PHP 8.3 (`content/index.md`,
  `content/getting-started.md`, including an nginx snippet); both now state the
  8.5 floor.
- **The vendor rebuild dropped the icon fallback.** `node build.mjs --vendor` and
  `node generate-icons.mjs` both write `src/View/Icons.php`, but only the second
  added the `circle-alert` entry that `Icons::svg()` falls back to. After the
  lucide-static refresh the class raised `Undefined array key "circle-alert"`
  and drew an empty `<svg>` for any name not in `icons.json`, which is what the
  admin editor badge and the updater notice use. Both generators now apply the
  same rule, and `tests/Unit/IconsTest.php` fails if the fallback goes missing.
- **A repaired Mermaid diagram was parsed unrepaired.** The server writes the
  repaired source into the `<pre>` body and the author's text into
  `data-mermaid-source` for the copy control
  (`src/Markdown/Extensions/CodeBlockRenderer.php:66-77`), but the loader read
  the attribute, so every auto-repair was thrown away: the badge promised a
  repair and the diagram failed to parse. Measured on both 11.17.2 and 12.3.0
  before the fix. The client now renders the body (remembered on the wrapper,
  because a successful render replaces it with the SVG) and keeps the author's
  text for repair and copy; `tests/Feature/MarkdownEngineTest.php` pins the DOM
  contract the client relies on.

## 3.4.4 - 2026-11-13

### Changed

- **The web app manifest is served by the application** (`?api=manifest`) with
  `Content-Type: application/manifest+json`, and the layout links to that instead
  of the static `public/manifest.webmanifest`. The media type no longer depends on
  the host knowing the extension, so no server configuration is needed at all. The
  static file still ships as a fallback.

### Fixed

- **Wide tables were clipped at the column edge.** `.md-body table` was drawn at
  `width: max-content` with `white-space: nowrap` in the header row, so a table
  wider than the reading column ran past it and its text was cut off mid-word —
  with no visible hint that it scrolls. Tables now take the column width and wrap
  their cells (`overflow-wrap: break-word`), so nothing is clipped; genuinely wide
  tables still scroll inside `.md-table-wrap`. Measured on a real document before
  and after with a 1440px window: 896px table in a 736px column, then 736px.
- **The documented MIME fix could break a whole vhost.** `docs/installation.md`
  advised `types { application/manifest+json webmanifest; }`, but a `types` block
  *replaces* the inherited MIME table (and Debian's `mime.types` is itself wrapped
  in one, so re-including it there is a syntax error). Applying that advice on
  nginx 1.24 served every `.css`, `.js` and `.svg` as `application/octet-stream`
  and the site rendered unstyled. The guide now maps only the extension
  (`location ~ \.webmanifest$ { default_type … }`), explains why `types` must not
  be used, and adds a four-command check of the whole MIME table rather than of the
  one new entry.
- `docs/troubleshooting.md` gained the three symptoms that were found this way:
  an unstyled vhost after a MIME change, a manifest served as octet-stream, and a
  clipped wide table.

## 3.4.3 - 2026-11-13

### Changed

- **Static MIME type for the PWA manifest.** nginx and Apache do not know
  `.webmanifest`, so `public/manifest.webmanifest` was served as
  `application/octet-stream` on a real host (measured on nginx 1.24: browsers
  accept it, devtools reports a bad type). `docs/installation.md` now carries the
  one-line `types` / `AddType` fix, next to a note that `sw.js` needs nothing.
- `docs/installation.md` gained a **Verified installations** table: layouts that
  were actually exercised end to end, with the PHP version and the checks that ran.

## 3.4.2 - 2026-11-13

### Fixed

- **A dry run lied about what an update would do.** `dry_run=1` compared the
  local files with the *local* manifest, so an install that matched its own
  manifest reported "nothing to replace" no matter what the release contained —
  a green answer that examined the wrong object. It now downloads the release
  archive, verifies every entry against the manifest embedded in it and reports
  the files that would really be replaced (`to`, `asset`, `verified`,
  `unchanged`, `steps`); it still writes nothing, and it fails loudly when the
  release has no archive instead of reporting success.
- The admin Updates panel now shows whether the release carries an installable
  archive and disables **Apply** when it does not, instead of offering a button
  that fails at the last step.
- Download and verification moved into one `openRelease()` path shared by
  `apply()` and `plan()`, so a dry run and a real update cannot drift apart.

## 3.4.1 - 2026-11-13

### Fixed

- **The updater was unreachable on the recommended layout.** With docroot set to
  `public/`, `updater.php` sits above the document root, so `GET /updater.php`
  answered 404 and the machine API (`action=status|conflicts|install`) could not
  be used at all. `public/updater.php` is now a one-line bridge to the root file;
  the root file computes its paths from its own `__DIR__`, so both layouts behave
  identically.
- The updater landing page linked to `public/admin.php` unconditionally; on a
  docroot-at-root install that path does not exist. It now points at whichever of
  `admin.php` / `public/admin.php` is actually present.

## 3.4.0 - 2026-11-13

PHP 8.3 and 8.4 are dropped; the platform is **PHP 8.5** (verified on 8.5.12).
The updater becomes installable again, the editor gains a toolbar and templates,
search learns operators, and the viewer can be installed as an offline app.

### Added

- **Search operators**: `tag:`, `path:` and quoted values (`tag:"release notes"`),
  combinable with free text (`deploy tag:ops path:runbooks/`). Documents carry
  their tags in the search index, so a filter needs no second lookup; an unknown
  `word:` stays prose instead of silently dropping the word.
- **Document templates**: five built-in skeletons (blank, ADR, meeting notes,
  how-to, reference) with a **New from template** panel on the admin Files page.
  A title becomes a path-safe slug, an existing document is refused with `409`,
  and the new file opens in the editor.
- **Editor toolbar**: bold, italic, inline code, link, wikilink, list, alert and
  table insertions at the cursor (Ctrl/⌘+B and +I too), wired through a CSP-nonce
  script so nothing has to be rebuilt.
- **Offline reading (PWA)**: `public/manifest.webmanifest` plus `public/sw.js` —
  assets are cache-first, documents are network-first with the last read copy as
  the fallback, and JSON APIs are never cached. Toggle: `PWA_ENABLED`.
- Admin action `file.createFromTemplate`; the toolbar buttons are text glyphs
  because the generated icon map has no `bold`, `italic`, `link` or `table`.

### Changed

- **PHP requirement raised to 8.5.** The bootstrap gate, `composer.json` and the
  CI matrix no longer accept 8.3 or 8.4. Any 8.5.x patch release is accepted so a
  host on the 8.5 line is not bricked by a patch-level floor; 8.5.12 is the
  version the project is verified on.
- **Licence is MIT** (was PolyForm Noncommercial 1.0.0). Commercial and private
  use, modification and redistribution are allowed with the notice kept.
- **The self-updater installs the release archive, not a branch tarball.**
  `apply()` downloads the `MD.Scribe-<version>.zip` asset of the latest release,
  refuses archives with unsafe paths, verifies every file against the manifest
  embedded in the archive, backs up what it replaces and refuses the whole update
  on the first mismatch. A branch tarball can never satisfy the manifest because
  it does not contain `vendor/` — that was the reason every update failed.
  `check()` now reports `archive` and `installable`, and the panel disables the
  apply button when the release carries no archive.
- `config/manifest.json` is regenerated for the release (it had been frozen at
  3.1.0, so `status()` reported every later file as `modified`).

### Fixed

- Admin and editor buttons referenced icon names that do not exist in the
  generated map (`file-plus`, `folder-plus`, `image-plus`), so they rendered as
  the fallback warning triangle.
- `docs/development.md` now documents why `bin/md-scribe-render` sits outside
  PHPStan and the CI lint step, and what that costs.

## 3.3.0 - 2026-11-13

A knowledge-base release: documents can link to each other by name, the
library knows who links where, frontmatter tags get a real index, every save
keeps history, and the whole site can be exported as static HTML.

### Added

- **Wikilinks** — `[[Page]]`, `[[Page|Alias]]`, `[[Page#Heading]]` and
  `[[#Heading]]` render as links to documents in the library. Resolution is
  relative to the source document first, then the browse root; `.md` is
  optional. A link whose document does not exist is still clickable but
  carries `md-wikilink-missing`; absolute paths, `..` segments and URL schemes
  are refused (`md-wikilink-refused`). Inline code and fenced blocks are never
  rewritten. Toggle: `FEATURE_WIKILINKS` (default on).
- **Backlink index** (`MdViewer\Files\BacklinkIndex`) — target → sources map
  in `storage/index/backlinks.json`, refreshed lazily from a corpus stamp and
  rebuildable from Tools. The viewer renders a **“Linked from”** panel under
  every document. Toggle: `BACKLINKS_ENABLED` (default on).
- **Tag index** (`MdViewer\Files\TagService`) — reads `tags:` from frontmatter
  (inline or block list), normalises them and serves the public
  `?page=tags` page with a tag cloud and per-tag document lists. Toggle:
  `TAGS_ENABLED` (default on).
- **Document revisions** (`MdViewer\Files\RevisionService`) — every successful
  editor save keeps the content under `storage/revisions/`, newest
  `REVISIONS_MAX` (default 20) per document, identical content skipped. New
  admin page **Revisions**: history per document, read-only preview and
  restore. Restoring first stores the current content as a `(pre-restore)`
  revision, so it is itself undoable. Toggle: `REVISIONS_ENABLED`.
- **Static site export** (`MdViewer\Admin\StaticExportService`) — renders every
  document to a self-contained HTML file with one embedded stylesheet, copies
  content assets (bounded at 200 MB / 5000 files) and packs everything into
  `storage/exports/site-<timestamp>.zip`. Admin action `export.static` plus an
  authenticated `export.download` route; the archive opens from `file://`.
  Mermaid and math stay as source: rendering them needs JavaScript.
- Admin JSON actions `backlinks.rebuild`, `tags.rebuild`, `revision.list`,
  `revision.read`, `revision.restore`, `export.static`.
- Tests: wikilink parser/renderer/resolver, backlink and tag indexes, revision
  retention and restore inputs, static export archive (184 tests total).

### Changed

- The render-cache key and the document ETag now include a **corpus stamp**
  (paths + mtime + size of every document), so creating, deleting or renaming a
  document invalidates cached wikilink states without invalidating every page
  for an ordinary content edit.
- `FileManager` accepts an optional `RevisionService` and stores a revision
  after every successful write.
- `RenderCache::key()` takes an optional corpus stamp (backwards compatible).
- `config/manifest.json` is still the 3.1.0 release manifest; regenerate it
  with `php tools/build-manifest.php` when cutting a release (see
  `docs/development.md`).

### Fixed

- **In-page anchors for non-Latin headings.** The sanitizer kept an `id` only
  when it matched `^[A-Za-z]…`, so every Cyrillic or CJK heading id was silently
  deleted and the TOC, the heading permalink and any `#fragment` link pointed at
  a fragment that no longer existed. `id` now accepts Unicode letters and digits
  (still bounded, still without spaces, quotes or angle brackets), and heading
  anchors such as `#что-сначала-попробовал` survive sanitising.
- `PathValidatorTest::testValidateNewPath` compared a native Windows path with a
  `/`-separated literal and failed on Windows only; the assertion now normalises
  the separator.

## 3.2.3 - 2026-10-29

### Changed

- **`format=text` now wraps.** Plain text is emitted as
  `<div class="md-text" style="white-space:pre-wrap;overflow-wrap:anywhere">`
  instead of `<pre>`: verbatim text was right, but `<pre>` does not break
  long lines, so a stored answer turned the portal's «Ответ AI» window
  into a horizontal scrollbar. The inline style keeps the wrapping in any
  consumer (portal modal, HTML e-mail) without a stylesheet.
- Tests and `docs/http-api.md` follow the new fragment shape.

## 3.2.2 - 2026-10-29

Machine rendering over HTTP. The standalone renderer already worked from PHP
and the shell; an application that stores Markdown answers needed it as a
service — no session, no CSRF token, no browser.

### Added

- **Machine render endpoint** — `POST /index.php?api=render`, authenticated
  with the `API_KEY` from `.md.ini` in the `X-Api-Key` header (or `?api_key=`).
  JSON body `{"content": "…", "format": "auto"}`; answer
  `{ok: true, data: {format, html, bytes, elapsed_ms, renderer}}`.
  - `format=markdown` → `MdViewer\Standalone\Renderer` in embed mode: a bare
    HTML fragment (no `<html>`/`<head>`/`<body>`, no viewer chrome).
  - `format=html` → the DOM allowlist `HtmlSanitizer` — `<script>`, `on*`
    handlers and `javascript:` URLs are removed.
  - `format=text` → `<pre>` with `htmlspecialchars()`.
  - `format=auto` (default) → HTML when the payload starts with a block-level
    tag from the allowlist, Markdown when any explicit Markdown construct is
    present (ties go to Markdown), plain text otherwise.
  - Statuses: `401 bad_key`, `422 empty_content`, `422 bad_format`,
    `413 too_large` (content above 256 KiB).
  - Stateless: no session, no CSRF, nothing written to disk. The legacy
    session+CSRF `POST ?api=render` (clipboard preview) is unchanged and still
    handles every request that carries no key.
- **`MdViewer\Api\{RenderService, RenderedFragment, RenderError, ApiKeyAuth}`**
  — the validation and rendering half of the endpoint, usable without HTTP.
- PHPUnit coverage for the three formats, sanitisation, auto-detection and the
  status codes.

### Changed

- `docs/http-api.md` — new section documenting the machine render API.
- `AGENTS.md`, `README`-adjacent docs reference version 3.2.2.

## 3.2.1 - 2026-10-22

### Added

- **`MdViewer\Standalone\BadgeStripper`** and the `stripBadges` renderer option:
  remove a README badge plate (img.shields.io, badgen, codecov, CI badges…) in
  memory before rendering. The source file on disk is never modified.
- `bin/md-scribe-render --strip-badges` exposes the same behaviour for CLI
  embedding (documented in `docs/standalone-renderer.md`).

### Fixed

- Standalone HTML pages now use the neutral `← Files` back label.

## 3.2.0 - 2026-10-22

Embedding release: the rendering pipeline is now usable outside the viewer.

### Added

- **`MdViewer\Standalone\Renderer`** — framework-free renderer for any PHP
  caller. No front controller, no session, no output buffering:
  `(new Renderer())->renderFile($path)->html`. Defaults to **embed mode**:
  portable code blocks without toolbars, no automatic heading numbering, no
  auto-TOC — the markup a GitHub-README stylesheet expects.
- **`bin/md-scribe-render` CLI** — renders one file (or stdin) to an HTML
  fragment, a complete page (`--html`, `--title`, `--css`, `--lang`) or JSON
  (`--json`); `--base-url` rewrites relative links/media; `--viewer-mode`
  keeps the viewer chrome. Documented in
  [docs/standalone-renderer.md](docs/standalone-renderer.md).
- `MarkdownEngine::render()` option **`plainCodeBlocks`** and the matching
  `RenderContext::$plainCodeBlocks` flag: fenced code blocks can be emitted as
  plain `<pre><code class="hljs language-…">` for external stylesheets.
- **`RenderContext::$embedMode`** (`embedMode` render option): suppresses
  viewer-only chrome in embedded output — external-link icons, quote copy
  buttons and glossary tooltips.
- PHPUnit coverage for the standalone renderer (embed markup, base-URL link
  rewriting, viewer-mode regression).

### Changed

- README: new "Embedding and CLI rendering" section.
- `AGENTS.md` and `docs/` reference version 3.2.0.

## 3.1.0 - 2026-10-14

A rename release. The project is published as **MD.Scribe** — same code, same
contracts, new name and new home. Nothing in the application behaviour changes.

### Changed

- **Product name: MD.Viewer → MD.Scribe**, repository
  `paulmann/MD.Scribe`. The old name described only the reading half of what v3
  became: v3 is an editor, an admin panel, a publisher and a search index as
  well as a viewer. "Scribe" covers the whole.
- `Version::REPO`, `Version::RAW_BASE` and `Version::API_BASE` now point at
  `paulmann/MD.Scribe`; `Version::userAgent()` reports `MD.Scribe/<version>`.
- User-facing strings follow: window titles, the admin panel header and login
  page, the `<meta name="generator">` tag, the footer, the `X-Powered-By`
  header, the default `SITE_NAME`, the `console.info` banner and the messages
  the bootstrap prints on a fatal misconfiguration.
- Documentation, `composer.json` (now `mdscribe/md-scribe`), `LICENSE`,
  deployment samples (`deploy/Dockerfile`, `docker-compose.yml`, `nginx.conf`,
  `Caddyfile`, `php.ini`) and the `content/` pages.
- `composer.lock` `content-hash` recomputed for the renamed package; verified
  with `composer validate --check-lock` → *"composer.json is valid"*.
- `config/manifest.json` rebuilt (921 shipped files).
- The PHP namespace `MdViewer\` is unchanged. It is an internal identifier
  namespace, shared by every class in `src/`, and renaming it would touch every
  file for no user-visible gain. Third-party code that type-hints these classes
  keeps working.
- Historical references to **v2** still read `MD.Viewer v2 …` where they
  describe the previous product (upgrade guide, changelog, compatibility
  notes). That is deliberate: v2 *was* MD.Viewer.
- Upgrading an existing v3.0.x installation in place works: the tracked file
  list and the machine-API envelope are unchanged, and `.md.ini` keys are the
  same (`SITE_NAME` keeps whatever value the installation already has).

### Fixed

- **The self-updater no longer pins a product name when unpacking a release
  archive.** It located the extracted root with `glob('.../MD.Viewer-*')`, so a
  renamed repository — which GitHub names after the repository, e.g.
  `MD.Scribe-main/` — would have been rejected with *"does not look like a
  release"*. It now accepts any `<name>-<ref>` directory that contains
  `config/manifest.json`, with a fallback for a flat archive.

## 3.0.1 - 2026-10-14

Bug-fix release. Two defects of the same class — a path comparison that assumed
`/` as the directory separator — both found by serving the application rather
than by reading it.

### Changed

- Behaviour on Linux and macOS is unchanged by both fixes — there the separator
  is `/`, so the old comparisons already held. Confirmed by serving the same
  tree on Debian (PHP 8.5) and on Windows.
- `REPAIR_VERSION` in `MermaidNormalizer` stays at `3.0.0`: it versions the
  mermaid repair rules, which this release does not touch.

### Fixed

- **`public/router.php` — `/admin.php` was served by the viewer.** The router
  compared `realpath()` results against strings joined with `/`
  (`$real === $publicDir . '/admin.php'`). Where the separator is `\`, that
  comparison can never hold, so every `/admin.php` request fell through to
  `index.php`: the admin panel was unreachable under the built-in dev server,
  and the request still looked healthy — HTTP 200 with the viewer page. The two
  front controllers are now addressed by `realpath()` on both sides, with
  `DIRECTORY_SEPARATOR` used for the prefixes.
- **`tools/build-manifest.php` — exclusions silently did not apply** when the
  manifest was built on Windows. Directory and file prefixes are written with
  `/`, the iterator yields native paths, and the two were compared directly, so
  `content/`, `storage/` and `tests/` were listed as shipped files: a locally
  built manifest disagreed with the archive the updater verifies against
  (940 entries against the correct 921). Both sides are normalised before
  comparing, and `config/manifest.json` was rebuilt.

## 3.0.0 - 2026-10-10

A complete professional refactor of MD.Viewer v2 (the 4,700-line `md.php`
monolith) into a structured PHP 8.3 application — plus a full admin panel,
a 2026 design system and zero CDN dependencies.

### Added

- **NEW**: math ($…$ / $$…$$) via local KaTeX; GitHub-style alerts
  (`> [!NOTE]` …); definition lists; `{#id .class}` attributes; smart
  punctuation (opt-in); YAML frontmatter (title/description/tags/author/
  date/**draft**/toc/numbering); `==mark==` (was v2-extra); inline
  footnotes; `[TOC]` placeholder; relative `.md` link rewriting with
  dead-link markers; media route for relative images; 1,913 emoji aliases
  (was 16).
- **KEEP & PORT**: glossary tooltips with alias expansion, universal
  pattern chains, Mermaid auto-repair engine (extended: balance-aware
  quoting of round node labels), heading numbering with manual-detection,
  colon-split hero titles, DOUBLE_LINE_BREAKS soft-break behaviour.
- **FIX (inherited)**: the v2.16 `<path>` infinite-loop input is a
  regression test; fence-length nesting (v2.2.8) is native to CommonMark.
- Session login (password_hash, per-IP rate limiting, first-run setup gated
  by localhost-or-one-time-code), CSRF on every mutation, full audit trail.
- Dashboard · file manager (tree, CRUD, soft-delete + trash, folders,
  multi-upload) · split-pane editor (live engine preview, sha256 conflict
  detection, image insertion, deep links) · search-index control · content
  backups (create/list/restore/download/delete, pre-restore safety
  snapshots) · updater (GitHub release check, sha256-verified apply,
  app backups/restore) · schema-driven settings editor · custom themes ·
  logs & audit viewer · security/health checks (20+) · tools (broken-link /
  dead-anchor / missing-media / orphan checker, cache control).

### Changed

- **REWRITE**: monolith → PSR-4 application (`src/Core`, `Http`, `Markdown`,
  `Files`, `Admin`, `Theme`, `View`) with strict types everywhere.
- **NEW**: Markdown engine on `league/commonmark` (CommonMark 0.31 + GFM)
  with MD.Scribe extensions; server-side syntax highlighting via
  `scrivo/highlight.php` (~190 languages, no client JS).
- **NEW**: DOM-allowlist HTML sanitizer applied to every rendered document.
- **NEW**: render cache (source × feature fingerprint), ETag/Last-Modified
  + 304 responses, server-side full-text search index (CJK-aware),
  sitemap.xml, RSS feed.
- **NEW**: template engine with layouts/sections/partials; generated icon
  sprite (lucide) and full gemoji emoji map.
- **KEEP**: every v2 URL/config contract via shims (`md.php`,
  `updater.php`, machine API envelope, `mdv_feat_*` cookies, per-directory
  `.md.ini` layering, glossary DOM contract, 14-layer path validation with
  the v2.16/v2.18 Unicode rules).
- **NEW**: shadcn/ui-token design system on a **local Tailwind CSS v4
  build** — hand-built vanilla-JS components (dialogs, sheets, dropdowns,
  switches, toasts, command palette) with keyboard/a11y support.
- **NEW**: theme system — 12 curated presets, neutral × accent × radius ×
  font mixer, light/dark/**system** with auto-detection, FOUC-free
  pre-paint bootstrap, per-visitor persistence, admin-managed custom
  accents, dedicated Themes catalog page.
- **NEW**: Ctrl+K command palette (documents, headings, actions), reading
  progress bar, scrollspy TOC, image lightbox, prev/next pager,
  breadcrumbs, print stylesheet, copy controls (code/quote/source/mermaid),
  word-wrap toggle, reading-preference steppers.
- **CHANGE**: zero CDN — Mermaid, KaTeX (+mhchem), Inter, JetBrains Mono
  and all icons are vendored; CSP enforces `default-src 'self'`.
- **NEW**: 126 PHPUnit tests (333 assertions) incl. security regression
  suites; PHPStan level 6 clean; GitHub Actions CI; Docker + nginx + Caddy +
  Apache configs; `php -S` dev router; release manifest builder;
  `.gitignore`; MIT LICENSE retained.
- **DOCS**: README rewritten; `docs/` — installation, configuration
  reference, markdown matrix, admin guide, theming, security model, HTTP &
  machine API, development & release process, troubleshooting, upgrade
  guide.

### Security

- **NEW**: CSP with per-request nonces; hardened session cookies; COOP /
  referrer / permissions policies; `X-Robots-Tag: noindex` on admin;
  SVG uploads refused; image uploads content-sniffed; admin editor
  optimistic concurrency; secrets never rendered; `.md.ini` write mode 0640.
- **KEEP**: 14-layer path validator (ported verbatim + tested), opaque
  octet-stream downloads, per-directory flag layering, machine-API key
  semantics, three-level feature gating (ini / server / UI).

**2.x (legacy).** See the v2 repository history — `md.php` up to v2.18.0 and
`updater.php` up to v3.14.0, with the changelog embedded in the file headers.
