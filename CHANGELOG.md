# Changelog

All notable changes to this project are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/).

## [Unreleased]

### Added

- Nextcloud 35 support: `appinfo/info.xml` now declares `31`–`35`. CI gains
  `stable35` cells on PHP 8.3 and 8.4 (NC 35 requires PHP 8.3+), and the
  informational PHP 8.5 cell moves to `stable35`. `make ci-matrix` includes 35.

### Changed

- The Files viewer streams ZIP entries and video ranges on demand. Author and
  theme scripts run inside an opaque frame, including on direct HTML access.
  Read links last one hour. The visible page renews them automatically when
  session keepalive is enabled and prompts before expiry otherwise. They stop working when the file changes or read access is revoked.
- Packages on object or external storage are downloaded once per revision while
  they are in use, not once per request. The copies are private and limited.
- HTML websites in `content/resources/` can load. If the web server adds
  `X-Frame-Options`, as Nextcloud's `.htaccess` does, this needs the
  [exception described in the development guide](DEVELOPMENT.md#pages-nested-inside-a-package).
- The editor preview shows images and media from HTTPS sites.
- The shared player opens supported videos in place. The editor handles its
  own local and detached previews. Editing and creation require write access
  and a compatible editor. Older editors leave the viewer available.

### Fixed

- Distribution archives preserve nested editor dependencies, including the
  external media player, formula editor and SCORM files.
- A video that an activity plays itself, such as a game question or an
  interactive video, appears inside the activity and starts with the
  learner's Start, without a second press on Play. A game's own fullscreen
  button works in the viewer and in the editor preview.
- Unit tests no longer depend on whether `js/editor/` happens to exist. The
  editor lookup moved behind an injectable `EditorAssetService`, so the suite
  passes identically with and without the bundle. `EditorControllerTest` also
  stopped writing to (and restoring) the repository's real
  `js/editor/index.html`, which clobbered a downloaded editor if a case aborted.
- CI now checks that every `<screenshot>` URL in `appinfo/info.xml` resolves to
  a file that exists in the repository. The appstore schema only validates the
  URL's syntax, which is why a URL pointing at a non-existent
  `img/screenshot.png` went unnoticed.
- README and both app store descriptions: corrected the claim that previews
  open in a Nextcloud Viewer modal. No Viewer handler is registered at all
  (`src/main.ts`: "The Viewer handler path is intentionally not used"); a Files
  action opens a full page at `/apps/exelearning/view`. The README also now
  documents resource creation alongside editing.
- The Files thumbnail only uses `screenshot.png` when it really is a PNG, the
  format eXeLearning saves. Otherwise it shows the bundled image.
- Showing the thumbnail of an empty `.elpx` file no longer removes the file from
  local storage. Packages are now always opened read-only.

### Added

- Nextcloud 34 support: the supported range is now 31-34. `nextcloud:stable`
  already resolves to 34, so `make up` without an explicit `NC_VERSION` failed
  to enable the app against the previous `max-version="33"`.
- CI now covers `stable34` on PHP 8.2 and 8.4, and the informational PHP 8.5
  cell moves from `stable33` to `stable34`.

### Changed

- Rewrote the app store summary and description, and added Spanish
  translations alongside the English originals.
- Added the app store screenshot at `img/screenshot.png`. The `<screenshot>`
  URL had always pointed there, but the file never existed in the repository,
  so the store listing showed a broken image. The screenshot is excluded from
  the release tarball, since the store fetches it from GitHub.

## [4.0.6] - 2026-10-29

### Fixed

- Nextcloud 31 and 32: the "New eXeLearning resource" entry, the eXeLearning
  file actions and the click-to-preview default action were missing, because
  the app only registered them through `@nextcloud/files` v4, which only the
  NC 33 Files app reads. The app now registers through
  `@nextcloud/files-legacy` (v3) on NC 31-32 and through v4 on NC 33+.

### Changed

- Bump supported range to Nextcloud 31–33 and PHP 8.2–8.5 (was NC 29–31,
  PHP 8.1–8.3). Drops 28/29/30 — all EOL upstream. See #12.
- Build the Files-app integration against `@nextcloud/files@^4`. NC 33
  ships the v4 globals at `window._nc_files_scope.v4_0` and silently
  ignored actions registered with the v3 build.
- `Makefile` now defaults `NC_VERSION=stable` (was `nextcloud:30`).
  Override with `NC_VERSION=33 make up` to pin a major.
- Migrate frontend from Vue 2.7 to Vue 3.5 (see #13). All SFCs now use
  `defineComponent`; `beforeDestroy` is `beforeUnmount`; `::v-deep` is
  `:deep()`; the root in `view-page.ts` uses `createApp().mount()`. No
  public surface changes; tests, lint and webpack build pass on Vue 3.

### Added

- Viewer now makes the eXeLearning teacher-layer selector available by loading
  the package index with `?exe-teacher=1`. eXeLearning exports hide teacher-only
  content by default (see exelearning/exelearning#1972); since the Nextcloud
  Viewer is a personal file viewer — the person opening the package is
  effectively its author/teacher — the selector is always offered. It stays OFF
  by default; the viewer reveals it, and the package's own JS persists the
  choice and propagates the param across in-package navigation.
- CI matrix (`.github/workflows/ci.yml`) covering NC 31/32/33 × PHP
  8.2/8.3/8.4 with rotated databases (sqlite/mysql/pgsql), plus an
  experimental PHP 8.5 cell. Each cell installs the app into a real
  Nextcloud server and verifies the Service Worker route responds.
- `make ci-matrix` reproduces the matrix locally with Docker.
- README "Compatibility" table backed by the CI matrix and a CI badge.
- Initial Nextcloud app scaffold (`appinfo/info.xml`, routes, bootstrap).
- `@nextcloud/viewer` handler for `.elpx`, `.elp`, `application/zip` and
  `application/octet-stream` MIME types.
- In-browser ZIP extraction with fflate, path normalization and ZIP-bomb
  guards (`src/elpx/*`).
- Scoped Service Worker at `/apps/exelearning/runtime/` for serving extracted
  package assets without a second server round-trip.
- Sandboxed iframe renderer
  (`allow-scripts allow-same-origin allow-forms allow-popups allow-downloads`).
- Backend `PackageController`, `AssetController`, `ThumbnailController`,
  `EditorController`, `SwController`.
- `ElpxPreviewProvider` returning `screenshot.png` as the thumbnail.
- Optional editor scaffold using the upstream postMessage protocol
  (`src/editor/*`); preview works without it.
- Files-app actions: open in viewer, edit (when editor installed), download.
- Vitest unit tests for path normalization, MIME detection, package
  validation, ZIP reader, and Files MIME helpers.
- PHPUnit unit tests for `ZipEntryService::normalizeEntry` and the
  `Application` MIME constants.
- Makefile targets mirrored from `gdrive-exelearning`
  (`download-editor`, `fetch-editor-source`, `build-editor`, `clean-editor`,
  plus `build`, `dev`, `watch-js`, `lint`, `typecheck`, `test`, `clean`,
  `appstore`).

### Security

- ZIP entry paths normalized; `..`, absolute paths and NUL-tainted entries
  rejected on both the PHP and TS sides.
- Permissions re-checked in PHP for every request — Service Worker URLs are
  intercepted client-side from the same session, but server-side downloads
  enforce user, MIME and size.
- `content.xml` is never parsed by this app.
