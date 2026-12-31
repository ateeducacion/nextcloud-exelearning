---
id: ADR-165-01
title: "Let only the editor's preview worker register inside the embedded editor"
status: Superseded
date: 2026-12-01
tracking_issue: 165
deciders:
  - "@erseco"
reviewers:
  - "@erseco"
related:
  prs: [165]
  changes: []
  adrs: []
supersedes: []
superseded_by: [ADR-1-01]
ai_assistance:
  tool: "Claude Code"
  model: "claude-opus-5-5"
---

# ADR-165-01: Let only the editor's preview worker register inside the embedded editor

## Context

`EditorHtmlService::prepare()` injects a resilience script into the static
editor's `index.html`. That script replaced `navigator.serviceWorker.register`
with a stub that resolved a fake registration. The editor serves its new-tab
(Fullscreen) preview only through its preview Service Worker
(`js/editor/preview-sw.js`, scope `…/js/editor/viewer/`), so the stub left that
button dead (exelearning/exelearning#2776).

The static editor can register two workers:

- `preview-sw.js`, from `App.registerPreviewServiceWorker()` on every boot. A
  rejected registration is caught and the editor falls back to `blob:`
  previews (`app.bundle.js`, editor v4.0.6).
- `service-worker.js`, the offline PWA worker, from the editor's `index.html`
  whenever `(display-mode: standalone)` matches, which inside an iframe follows
  the top-level window. Its rejection is caught too.

The app's own package runtime worker (`sw.js`, registered by
`src/elpx/service-worker-client.ts` with the runtime scope) is registered from
the Files/viewer page, not from the editor document, and is not affected.

## Problem

Which Service Worker registrations may the embedded editor make?

## Decision drivers

- The Fullscreen preview must work.
- The editor's offline PWA worker has no purpose inside Nextcloud and would
  pre-cache several MB of editor assets when Nextcloud runs as an installed app.
- Keep the editor's own `blob:` fallback where registration fails.

## Options considered

1. Keep stubbing every registration: no Fullscreen preview (the bug).
2. Leave `register` untouched: Fullscreen works, but the PWA worker can install.
3. Pass only `preview-sw.js` through and reject every other script.

## Evidence

- `js/editor/app/app.bundle.js` (editor v4.0.6): `registerPreviewServiceWorker()`
  catches registration errors, sets `_previewSwUnavailable` and returns `null`.
- `js/editor/index.html` (v4.0.6): the PWA registration ends in `.catch(...)`.
- `tests/Unit/Service/EditorHtmlServiceTest.php`.

## Decision

We will use option 3: the resilience script resolves the script URL against
`document.baseURI`, forwards a path ending in `/preview-sw.js` to the real
`register()` and rejects everything else.

## Consequences

### Positive

- Fullscreen preview works once the bundled editor includes
  exelearning/exelearning#2771 (base path of the new tab).
- No offline PWA worker under `js/editor/`.

### Negative

- The Fullscreen tab renders package HTML and JavaScript as a top-level page
  on the Nextcloud origin, served by the editor's worker, without the app's
  package CSP, and its `window.opener` is the editor window. The inline
  preview already ran the same content on the same origin in a `blob:` iframe,
  so this weakens defence in depth rather than adding a privilege. Published
  packages keep using the app's own runtime worker and sandbox.

### Neutral

- The editor's preview worker keeps one content map per worker, so two editor
  tabs with the preview open can show each other's project after a refresh.
  This is an upstream editor limitation shared by every embedder.

## Risks

- An editor release that renames `preview-sw.js` would lose Fullscreen; the
  editor still falls back to `blob:` previews.

## Validation

- `EditorHtmlServiceTest` checks that `preview-sw.js` is forwarded to the
  original `register()`, that other scripts are rejected and that no fake
  registration is resolved.

## Follow-up work

- Bump the bundled editor to a release that includes exelearning/exelearning#2771.
- Upstream: separate preview content per project in `preview-sw.js`, and
  consider a CSP for the new tab.

## References

- exelearning/exelearning#2776, exelearning/exelearning#2771
