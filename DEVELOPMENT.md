# Development guide

Reference documentation for developers working on `nextcloud-exelearning`.
For the user-facing overview and quick start, see [`README.md`](README.md).
For the rules coding agents must follow, see [`AGENTS.md`](AGENTS.md).

## Local development

```sh
composer install
npm install
npm run build      # writes js/exelearning-main.mjs + chunks
npm run typecheck
npm test
```

To work on the frontend with auto-rebuild:

```sh
npm run watch
```

To install the app into a local Nextcloud:

```sh
ln -s "$(pwd)" /path/to/nextcloud/apps/exelearning
sudo -E -u www-data php /path/to/nextcloud/occ app:enable exelearning
```

Use HTTPS in production and install the PHP ZIP extension. An editor is
optional. Replace the old app directory on upgrade to avoid mixing builds.

## Running tests

```sh
npm run typecheck
npm run lint
npm run test:coverage
vendor/bin/phpunit --configuration tests/phpunit.xml
make verify-player architecture-check architecture-test
```

Vitest and PHPUnit run without a Nextcloud server. Use a disposable Nextcloud
installation to verify routing, the Files actions and real storage permissions.

## Verifying the viewer works

1. Upload `tests/fixtures/propiedades.elpx` and the
   [Signal Studio fixture](https://github.com/ateeducacion/elpx-test-corpus/blob/fd5ac008db858b8ebf141086d8bd9f0b4149a272/corpus/valid/preview-isolation.elpx).
   Open each from Files. The Network panel should show `/content/…/index.html`
   and relative assets. The viewer should never fetch `/package/by-file-id/…`.
2. Select the content frame in DevTools. `self.origin` should be `"null"`.
   Check the same result when opening its HTML URL directly. Keep the URL
   private. Check that the theme and author indicators light up in Signal
   Studio, answer the quiz and open Streaming. Activate YouTube and press
   Play if prompted. The video should occupy its original slot.
3. Seek near the end of a large MP4. Check for HTTP 206 and a matching
   `Content-Range`. A read-only share should show the preview even with
   `mode=editor`. Revoke the share and confirm the old content URL returns 404.
4. With a matching editor, open Edit, preview a secondary page, then open
   the preview in a new tab. Check the same page, a null opener and an opaque
   content frame. Save a working copy, reopen it and confirm the previous
   revision's content URL returns 404.
5. Open a package whose `index.html` embeds another of its pages. Both should
   show. Keep the view open for over an hour and open another page of the
   resource. Then save a new version of the file elsewhere. A notice with
   Reload should appear within 15 minutes.
6. Remove the editor or use a clean install with an older one. Check that Files
   still opens the viewer, creation and editing are hidden and the editor
   iframe endpoint returns 404.

## MIME mapping

Nextcloud does not know about `application/vnd.exelearning.elpx` by default,
so existing `.elpx` uploads are usually detected as `application/zip` or
`application/octet-stream`. The viewer handler covers both, but a clean
admin install should also configure mapping:

`config/mimetypemapping.json`:

```json
{
    "elpx": ["application/vnd.exelearning.elpx", "application/zip"],
    "elp":  ["application/vnd.exelearning.elpx", "application/zip"]
}
```

Both extensions get the same vendor MIME so they share the eXeLearning
icon (and the same viewer / editor flow). Legacy `.elp` content is
detected by the editor and migrated to `.elpx` on first save — see
issue #20.

Then refresh Nextcloud's MIME caches:

```bash
sudo -E -u www-data php occ maintenance:mimetype:update-js
sudo -E -u www-data php occ maintenance:mimetype:update-db --repair-filecache
```

Do **not** edit Nextcloud core `mimetypemapping.dist.json` directly.

### Static `.elp(x)` MIME icon (recommended)

The Files list normally shows the preview provided by
`ElpxPreviewProvider` (the package's `screenshot.png`, or the bundled
fallback when there is none). For contexts that bypass `core/preview`
— sharing dialogs, breadcrumbs, the new Vue Files app's icon column —
configure the static MIME icon too:

1. Add the alias to `config/mimetypealiases.json`:

   ```json
   {
       "application/vnd.exelearning.elpx": "exelearning",
       "application/x-exelearning":        "exelearning"
   }
   ```

2. Copy this app's icon into Nextcloud core (the only directory
   `maintenance:mimetype:update-js` scans for SVGs — see the comment
   at the top of `core/js/mimetypelist.js`):

   ```bash
   sudo install -o www-data -g www-data -m 0644 \
       /var/www/nextcloud/apps/exelearning/img/filetypes/exelearning.svg \
       /var/www/nextcloud/core/img/filetypes/exelearning.svg
   ```

3. Refresh the MIME caches again:

   ```bash
   sudo -E -u www-data php occ maintenance:mimetype:update-js
   sudo -E -u www-data php occ maintenance:mimetype:update-db --repair-filecache
   ```

Step 2 is brittle because Nextcloud upgrades may replace `core/img/`;
restore the SVG after each upgrade or stage it via a theme override.
The dev stack (`make up`) does this automatically — see the
`registering .elp(x) MIME mapping + icon alias` step in the Makefile.

## Viewer integration

The Files action opens `/apps/exelearning/view`. `ViewController` resolves the
user's file and `ZipEntryService` validates its directory. A valid root page
gets a read grant. `ElpxViewer.vue` builds the content URL with Nextcloud's
router and attaches the shared external media host for the frame's lifetime.

`AssetController` resolves each request through `ViewerGrant` and reads the
exact entry from `PackageArchive`. `PackageResponse` injects the media child
into the first 8 KiB of HTML on the wire and uses `AssetResponse::plan` for
GET, HEAD, conditional reads and byte ranges. Streaming keeps the archive
open until the last chunk. Only the editor downloads the original project.

### Keeping the grant alive

The read grant lasts one hour. Replacing the iframe URL discards the
learner's progress, so a visible viewer can renew the same grant by posting
to `/view/renew` with the user's session and a CSRF token. With
[`session_keepalive`](https://docs.nextcloud.com/server/latest/admin_manual/configuration_server/config_sample_php_parameters.html#session-keepalive)
enabled, the page asks every 15 minutes. Otherwise it asks the learner to
continue during the last 15 minutes. Hidden tabs make no automatic requests.

The server checks the original user, expiry, current read access and
revision on every renewal. A lapsed grant cannot be reactivated. The
new expiry is stored in a per-grant user preference and old entries are
removed when a new grant is issued. A missing session receives 403 to
avoid a login redirect. The viewer warns on rejection or expiry and keeps
the current page open until the learner decides to reload.

### Packages on nonlocal storage

ZIP files need random access, and `getLocalFile()` downloads the whole file
when the storage is not local. The viewer keeps one copy per instance, file ID and ETag
in Nextcloud's temporary directory (`tempdirectory`), readable only by the PHP
user. A complete copy appears through an atomic rename. Grants and permissions
are still checked on every request before the copy is looked up.

The cache holds up to 1 GiB per instance on each server. The least recently used go first when a
new one needs room. Those idle for an hour go when anyone next views a package
on nonlocal storage on that server. Nextcloud's cron also deletes them, but only
if it sees the same temporary directory as the web server. It does not with a
separate cron container, systemd's `PrivateTmp` or cron on another node, where a
copy can outlive the file until that next view.
Thumbnails and packages encrypted at rest never use this shared copy and are
downloaded each time, so no plaintext stays on disk.

### Pages nested inside a package

A course can embed a website from `content/resources/`. Only HTML files
in that directory omit `frame-ancestors` and remove the PHP response's
`X-Frame-Options`. Their parent has an opaque origin. Someone with the
grant can also frame those files on another site. Their response sandbox
still applies. The course entry point and navigation pages retain the
original framing policy.

PHP cannot remove headers that the web server adds. Nextcloud's `.htaccess`
does this on Apache with `mod_headers`, and so does its nginx example. Nested
pages stay blank there until an administrator adds an exception. Include the
web root in the pattern if Nextcloud is not at the root of the site. Add the
exception in the Apache virtual host, not in `.htaccess`, which updates rewrite:

```apache
<If "%{THE_REQUEST} =~ m#^(GET|HEAD) (/index\.php)?/apps/exelearning/content/[a-zA-Z0-9_-]+/content/resources/[^? ]+\.html?([? ]|$)#i">
    Header onsuccess unset X-Frame-Options
    Header always unset X-Frame-Options
</If>
```

On nginx, define the map in the `http` block and use it in the existing
`add_header`. nginx omits a header with an empty value:

```nginx
map $request_uri $exelearning_frame_options {
    default "SAMEORIGIN";
    "~*^(/index\.php)?/apps/exelearning/content/[a-z0-9_-]+/content/resources/[^?]+\.html?(\?|$)" "";
}
# In the server block, instead of the fixed value:
add_header X-Frame-Options $exelearning_frame_options always;
```

Check the reverse proxy too. The course's `index.html` should retain
`X-Frame-Options: SAMEORIGIN`. A website under `content/resources/`
should omit that header on its HTML responses.

### Updating shared code

The PHP runtime and its license are embedded from
[exelearning-content-delivery](https://github.com/ateeducacion/exelearning-content-delivery/tree/bbf35dbbeb66c4834ebbae8dcf414d0d56bfbe1f).
With that revision checked out next to this app, verify the copy with

```sh
php ../exelearning-content-delivery/tools/embed.php ExeLearningNextcloud lib/ContentDelivery --check
```

Omit `--check` only to refresh the copy. Update the source revision above.
Copy the host, child, manifest and `verify.mjs` together from the
[reviewed eXeLearning media build](https://github.com/ateeducacion/exelearning/tree/5a3156e9d388f277a70261aeef7b05c5f9afe04f/public/app/common/exe_external_media/dist).
Update the independently reviewed build hash in `Makefile` and run
`make verify-player`. Keep the wrapper and editor on the same build.

## Thumbnails

`lib/Preview/ElpxPreviewProvider.php` extracts `screenshot.png` from the
package and returns it as a Nextcloud preview image. `content.xml` is never
parsed.

When the package has no `screenshot.png` (or it fails to decode), the
provider falls back to the bundled `img/elpx-preview-fallback.png` —
a white document silhouette with the upstream eXeLearning logo —
generated from the upstream PNG by `tools/gen-preview-fallback.py`.

The matching MIME icon for non-preview contexts lives at
`img/filetypes/exelearning.svg`. Nextcloud does not auto-discover icons
in app directories; see [Static `.elp(x)` MIME icon](#static-elpx-mime-icon-recommended)
for the admin steps that wire it up.

## Optional editor support

The Vue view imports the shared same-origin client from
`js/embedding/EmbeddingClient.js`. Copy it unchanged from
`app/embedding/` in the reviewed editor ZIP. Keep the matching CI source
revision in sync. The app builds the client into its view bundle.
Nextcloud still owns permissions, file migration, ETags and writes.


A source checkout works without `js/editor/`. To enable editing, use a trusted
static editor with `app/preview.html` and the matching external media build.
For example, to test a local ZIP from [eXeLearning PR 55](https://github.com/ateeducacion/exelearning/pull/55)
with the pinned player, host save confirmation and Ctrl/Cmd+S routed to Nextcloud, run

```sh
EDITOR_ZIP_URL=file:///absolute/path/to/exelearning-static.zip make download-editor EXELEARNING_EDITOR_REF=5a3156e9d388f277a70261aeef7b05c5f9afe04f
make check-editor
```

`make download-editor` without overrides uses the latest upstream release.
`make build-editor` builds the editor from source. Keep `js/editor/` out of Git.
The editor starts without an initial URL. Wait for `DOCUMENT_LOADED`
(the blank document may report `projectImported: false`), then send `OPEN_FILE`.
Only the matching `OPEN_FILE_SUCCESS` enables Save, Save & Close and keyboard
shortcuts. Import errors leave the original file untouched.

With editors advertising `CONFIRM_SAVE`, acknowledge the matching `SAVE_FILE`
only after Nextcloud accepts the write. A failed write leaves the draft
editable. Save & Close stays open if the editor reports newer changes.
Older compatible editors keep their existing save protocol. The host checks
for new dirty events while the write is pending.

The app checks the entry page, preview shell, media manifest and both player
files. Packaging also checks the Apache rules in `js/editor/.htaccess` against
`tools/editor.htaccess` so the editor can load its resources. Old editors including `v4.0.6` leave the installation in view-only mode.
A read-only file always opens in preview mode. The server independently checks
write permission and the revision on save.

`make package` and `make package-zip` can build viewer-only packages from a
checkout without `js/editor/`. Both reject incompatible bundles, including
those supplied by a release workflow. Wait for a compatible upstream editor
before shipping a full release. On Apache, keep the generated `.htaccess`.
On other servers deny direct access to `js/editor/` and `js/editor/index.html`
while allowing assets and `app/preview.html`. The authenticated iframe route
prepares the editor HTML.

The trusted editor exchanges messages only with its parent at the application
origin. Authoring previews use the editor's local transport, including when
detached. `EditorEmbed.vue` posts the exported bytes to `/editor/save` with
`If-Match`. A concurrent change returns HTTP 412. The app preserves the
editor's bytes and never parses `content.xml`.

## Security model

- The iframe and the HTTP sandbox on HTML allow scripts, forms and downloads
  without `allow-same-origin`. The CSP blocks form submissions and objects.
  Non-HTML responses carry a script-free sandbox even when opened directly.
  The frame, a view page that frames a course and each package page allow
  fullscreen, which a game's own fullscreen button needs. Nextcloud's default
  policy keeps fullscreen to its own origin, which an isolated frame does not
  have. The same view page lets each video provider's player start its video,
  so a game's video plays after the learner presses Start without a second
  click. The editor page allows fullscreen for the games in its own preview.
  Camera, microphone, geolocation and payment stay denied.
- A signed-in user must have read access to open the view. A frame cannot
  depend on cookies. Its encrypted bearer URL delegates read access to one
  user, file ID and ETag for up to 60 minutes after it was issued or last
  [renewed](#keeping-the-grant-alive). Every request rechecks expiry,
  the account, file visibility, permissions, size and revision. Only the
  authenticated editor can save. Public-link viewing is outside this flow.
- Anyone with the content URL can read entries in that revision, even after
  logout, until expiry or revocation. Protect access logs, redact the grant
  in diagnostics and use HTTPS. The app sets `no-referrer` and `no-store`.
  Author code can still send resource data or its own URL to external sites.
- The package limit is 250 MiB compressed, 500 MiB declared uncompressed
  and 5,000 ZIP entries. Duplicate or noncanonical paths are rejected before
  issuing a grant. The app never extracts an entry to an author-selected path.

## Known limitations

- Reload the view after the file changes, or when a notice says that the grant
  could not be renewed.
- Pages nested inside a package need a
  [web server exception](#pages-nested-inside-a-package) on Apache and nginx.
  Other files framed by a package page, such as SVG or text, stay blocked.
- The demo blueprint sets `exelearning.playground`. Chromium sends opaque
  frame navigations past the virtual server to GitHub Pages. The demo
  therefore withholds content grants and explains how to use a real server.
  Keep both sandboxes in place when retesting future Playground versions.
- A ZIP on nonlocal storage needs a [local copy](#packages-on-nonlocal-storage),
  which delays the first page.
  Stored media supports efficient seeking where PHP exposes a seekable stream.
  Deflated entries may require reading and discarding the preceding bytes.
  Memory stays bounded during delivery. Editing still loads the whole archive.
- A legacy `.elp` without an exported page needs a compatible editor to migrate.
  External media depends on provider availability and browser playback policy.
  Activity storage in the isolated viewer is temporary.

## Troubleshooting

### "The 'apps' folder is not writable"

This is a Nextcloud admin warning, not an app error. It appears when
Nextcloud has no writable directory in its `apps_paths` list, which blocks
installing or updating apps from the App Store. Two fixes:

**1. Add a writable `custom_apps` path (recommended):**

```bash
sudo -E -u www-data php occ config:system:set apps_paths 0 path     --value=/var/www/html/apps
sudo -E -u www-data php occ config:system:set apps_paths 0 url      --value=/apps
sudo -E -u www-data php occ config:system:set apps_paths 0 writable --value=false --type=boolean
sudo -E -u www-data php occ config:system:set apps_paths 1 path     --value=/var/www/html/custom_apps
sudo -E -u www-data php occ config:system:set apps_paths 1 url      --value=/custom_apps
sudo -E -u www-data php occ config:system:set apps_paths 1 writable --value=true  --type=boolean
sudo chown -R www-data:www-data /var/www/html/custom_apps
```

Adjust the absolute paths to match your install layout. The Docker
quick-start uses `/var/www/html/...`; a Debian/Ubuntu package install
typically uses `/var/www/nextcloud/...`.

**2. Or disable the App Store entirely** (read-only deploys):

```bash
sudo -E -u www-data php occ config:system:set appstoreenabled --value=false --type=boolean
```

This app does not need the App Store to run — it is shipped through the
filesystem — so disabling it is harmless.

### Editing or creation is missing

Check write access and run `make check-editor` against the installed bundle.
After replacing a partial or older editor, reload Files.

### `.elpx` opens as a generic ZIP

You skipped the MIME refresh. Re-run:

```bash
sudo -E -u www-data php occ maintenance:mimetype:update-js
sudo -E -u www-data php occ maintenance:mimetype:update-db --repair-filecache
```

Then hard-reload the Files page. The viewer also recognises `.elpx` by
extension as a fallback, so existing uploads still open even before the
MIME refresh — only the icon and the default action lookup change.

### A content request returns 404

Reopen the file from Files. Check read permission and whether its revision
changed. Proxies must preserve the grant and nested path segments.

### A page inside the resource is blank

If the browser console mentions `X-Frame-Options`, add the
[web server exception](#pages-nested-inside-a-package).

### `exelearning-main.mjs` is missing

Run `npm install && npm run build`. Preserve `js/exe_external_media/` when
copying the compiled assets.

### Tests cannot find PHPUnit

Either `composer install` (full project setup) or download a PHAR:

```bash
curl -fsSL -o /tmp/phpunit.phar https://phar.phpunit.de/phpunit-10.5.phar
php /tmp/phpunit.phar --bootstrap=tests/bootstrap-standalone.php tests/Unit
```

## Acceptance criteria

See [`AGENTS.md`](AGENTS.md) and the MVP acceptance list in the project
specification for the full checklist used during reviews.
