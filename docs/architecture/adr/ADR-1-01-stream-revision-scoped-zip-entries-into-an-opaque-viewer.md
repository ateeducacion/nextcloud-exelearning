---
id: ADR-1-01
title: "Stream revision-scoped ZIP entries into an opaque viewer"
status: Proposed
date: 2026-12-19
tracking_issue: 1
deciders:
  - "Nextcloud app maintainers"
reviewers: []
related:
  prs: [1]
  changes: []
  adrs: [ADR-96-01]
supersedes: [ADR-165-01]
superseded_by: []
ai_assistance:
  tool: "Codex"
  model: "GPT-6"
---

# ADR-1-01: Stream revision-scoped ZIP entries into an opaque viewer

## Context

The Files viewer downloaded and expanded a whole package into a worker.
The worker held state for relative URLs, while the editor used a separate
registration workaround to open authoring previews in new tabs. These
paths have different inputs. Files can read the stored revision. The editor
alone has the user's unsaved changes.

## Problem

How can a course execute its theme and activity scripts, load relative
assets and seek in a large video without acquiring the Nextcloud origin?

## Decision drivers

- Keep read access subject to the Nextcloud account and current file permissions.
- Preserve the original ZIP and support installations without an editor.
- Keep the same isolation on direct navigation and in the embedded viewer.
- Avoid a second upload or a server-side copy of unsaved authoring previews.

## Options considered

- The previous browser worker needed a complete package before showing the
  first page. It also tied the browsing session to worker state.
- The [earlier proposal](https://github.com/exelearning/nextcloud-exelearning/pull/68)
  added temporary preview storage to the server. An editor with local
  previews can already display and detach unsaved content.
- Streaming the stored revision makes the requested data explicit and lets
  Nextcloud recheck permission on each read. It requires a way to authorize
  opaque frames independently of session cookies.

## Evidence

On a disposable Nextcloud 33 installation, Chromium, Firefox and WebKit
requested byte ranges and resumed playback near the end of a 211,390,440-byte
MP4. A read-only share served the same entry before revocation and returned
404 afterwards. See the [reproduction steps](../../../DEVELOPMENT.md#verifying-the-viewer-works).

## Decision

Use an encrypted read grant bound to the account, file ID, ETag and expiry.
Issue it only for an authorized and validated ZIP. While the view page is visible
it can extend an active grant through the user's session, because a new URL would
reload the frame and lose activity state. The new expiry is a user preference,
so the app still needs no table. Resolve the grant through the
user's folder on every request. Use the shared HTTP response planner and
stream through Nextcloud's output callback. Keep the iframe and HTTP sandbox
without `allow-same-origin`. Only the trusted host creates supported external
players. Pass the original project to a compatible editor through the
authenticated editor flow. The editor owns local previews and their tabs.

## Consequences

### Positive

- The viewer needs neither a client-side ZIP reader nor a worker registration.
- Revocation and revision changes invalidate subsequent entry requests.
- The editor remains optional and uses the same media build.

### Negative

- Each asset requires a server request. Nonlocal storage requires a private,
  bounded copy per revision in the temporary directory. Seeking in compressed
  entries can require sequential decompression.
- With session keepalive a visible page writes a user preference every
  15 minutes. Otherwise renewal requires a click. An expired grant requires
  a reload.
- HTML pages under `content/resources/` need a web server exception wherever the server
  itself sends `X-Frame-Options`, because no value admits an opaque parent.

### Neutral

Saving remains a separate, authenticated operation that preserves the exported bytes. The path
rule from ADR-96-01 now has one implementation in PHP.

## Risks

The grant is a bearer credential for the contents of the current revision.
Logout alone does not revoke it. An author script can disclose its URL.
Use HTTPS, redact request paths and keep the grant out of referrers and caches.
The sandbox isolates the host, while external media still permits outbound traffic.

## Validation

Run `ViewerGrantTest`, `AssetControllerTest`, `ZipEntryServiceTest` and the
Vitest viewer and editor suites. Exercise Files, sharing, playback, detached
previews and save/reopen on a real server. Both package formats must retain
the complete editor if one is bundled.

## Follow-up work

Verify the next official editor release with `make check-editor` before
shipping an editor-enabled build.

## References

- [HTTP sandbox](https://developer.mozilla.org/en-US/docs/Web/HTTP/Reference/Headers/Content-Security-Policy/sandbox)
- [ZIP entry path decision](ADR-96-01-validate-entry-paths-instead-of-rewriting-them.md)
- [Read grant](../../../lib/Service/ViewerGrant.php) and [response](../../../lib/Service/PackageResponse.php)
- [Shared response planner](https://github.com/ateeducacion/exelearning-content-delivery/tree/bbf35dbbeb66c4834ebbae8dcf414d0d56bfbe1f)
