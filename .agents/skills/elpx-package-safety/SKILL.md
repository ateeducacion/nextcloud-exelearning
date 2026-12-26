---
name: elpx-package-safety
description: "Use when changing ZIP entry validation, read grants, streaming or the sandboxed viewer."
compatibility: "Nextcloud PHP app, ZipArchive and the shared media player."
---

# Handling eXeLearning packages

Treat package contents as untrusted. Resolve the file in the user's folder
and check read permission and size before opening it. Validate the entire ZIP
directory before issuing a `ViewerGrant`. On each read validate the requested
name through `ZipEntryService::normalizeEntry` and resolve the grant again.
Keep grants out of logs, links and diagnostic reports.

## The rule: validate, never rewrite

An entry path is accepted **only when it is already canonical**, and it is then
returned **unchanged**. Rejected outright:

- the empty string;
- any NUL byte;
- any backslash;
- any empty, `.` or `..` segment — which covers leading, doubled and trailing
  slashes as well as dot segments.

Nothing is ever repaired. `normalizeEntry(x)` is either `x` or `null`.

`ZipArchive::statName()` matches stored names byte for byte. Resolving
`a/b/../c` into `a/c` can select a different entry. Let the browser resolve
relative links in the document, then validate the path received by the route.

Full reasoning, options and evidence:
[`ADR-96-01`](../../../docs/architecture/adr/ADR-96-01-validate-entry-paths-instead-of-rewriting-them.md).

## Delivery and isolation

- Keep archive, entry count and expansion limits. Keep private temporary copies
  alive through the output callback and dispose of them afterwards. Reusable
  copies are for the viewer only, keyed by instance, file ID and ETag, mode 0600 and
  bounded. Never keep one of an encrypted file.
- Keep `frame-ancestors 'self'` on course pages. Only HTML under
  `content/resources/` may have an opaque course page as its parent.
- Do not extract entries to disk or interpret `content.xml`. Inject the media
  child only in HTML responses. Preserve every byte of the stored file.
- Keep the iframe and HTTP sandbox in sync without `allow-same-origin`.
  Direct navigation must remain isolated. Use the same non-executing policy
  for non-HTML responses, including XML and SVG.
- The editor downloads the file separately. It must not depend on the viewer
  grant. Never substitute an old editor when compatibility checks fail.

## Tests

Extend `tests/fixtures/entry-path-vectors.json` and `ZipEntryServiceTest` for
path changes. Cover grant expiry and access changes in `ViewerGrantTest`,
response headers and ranges in `AssetControllerTest`, and lifecycle and
sandbox flags in `tests/js/elpx-viewer.test.ts`. Follow the
[real-server checks](../../../DEVELOPMENT.md#verifying-the-viewer-works).
