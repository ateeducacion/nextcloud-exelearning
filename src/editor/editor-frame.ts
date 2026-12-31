/**
 * Loads the bundled static eXeLearning editor inside an iframe and exposes a
 * narrow async API for the page-level orchestrator.
 *
 * Earlier versions injected the editor HTML via `iframe.srcdoc`, but
 * Nextcloud's parent-page CSP (`base-uri 'none'`, `script-src strict-dynamic`,
 * nonces) cascades into srcdoc iframes and blocks every inline script and
 * `<base>` the editor needs. We now load the editor through a Nextcloud
 * route ({@link EditorController::iframe}) which serves the patched HTML
 * with its own permissive CSP. The iframe gets a real document URL of its
 * own, no cascaded restrictions.
 */

import { EmbeddingClient } from '../../js/embedding/EmbeddingClient.js'

export class EditorFrame extends EmbeddingClient {

	constructor(container: HTMLElement, private readonly options: { editorIframeUrl: string }) {
		const iframe = document.createElement('iframe')
		super(iframe)
		iframe.className = 'exelearning-editor__frame'
		iframe.title = 'eXeLearning editor'
		iframe.setAttribute('allow', 'clipboard-read; clipboard-write')
		iframe.style.width = '100%'
		iframe.style.height = '100%'
		iframe.style.border = '0'
		container.replaceChildren(iframe)
	}

	async load(): Promise<void> {
		// The PHP route initializes the blank document after the first handshake.
		const ready = this.ready('DOCUMENT_LOADED')
		this.iframe.src = this.options.editorIframeUrl
		await ready
	}

	override destroy(): void {
		this.iframe?.remove()
		super.destroy()
	}

}
