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

import {
	isEditorMessage,
	normalizeBytes,
	type EditorMessage,
	type OpenFileRequestData,
	type SaveFileResponse,
} from './editor-messages'

type MessageHandler = (message: EditorMessage) => void

export interface EditorFrameOptions {
	editorIframeUrl: string
}

export interface OpenFileOptions {
	bytes: ArrayBuffer
	filename: string
}

export interface SavedFile {
	confirm: () => Promise<boolean>
	bytes: ArrayBuffer
	filename?: string
}

export class EditorFrame {

	private readonly iframe: HTMLIFrameElement
	private readonly handlers = new Set<MessageHandler>()
	private readonly options: EditorFrameOptions
	private requestCounter = 0
	private confirmsSave = false
	private changes = 0
	private state: 'loading' | 'blank' | 'open' = 'loading'

	constructor(container: HTMLElement, options: EditorFrameOptions) {
		this.options = options
		this.iframe = document.createElement('iframe')
		this.iframe.className = 'exelearning-editor__frame'
		this.iframe.title = 'eXeLearning editor'
		this.iframe.setAttribute('allow', 'clipboard-read; clipboard-write')
		this.iframe.style.width = '100%'
		this.iframe.style.height = '100%'
		this.iframe.style.border = '0'
		container.replaceChildren(this.iframe)
		window.addEventListener('message', this.handleMessage)
	}

	async load(): Promise<void> {
		// EXELEARNING_READY announces the listener before the document exists.
		this.state = 'loading'
		const ready = this.waitForReply('DOCUMENT_LOADED', 'DOCUMENT_LOAD_ERROR')
		this.iframe.src = this.options.editorIframeUrl
		await ready
		this.state = 'blank'
	}

	async openFile(file: OpenFileOptions): Promise<void> {
		if (this.state === 'loading') throw new Error('The eXeLearning editor is not ready yet.')
		this.state = 'loading'
		const requestId = this.nextRequestId('open')
		try {
			this.post(
				{
					type: 'OPEN_FILE',
					requestId,
					data: { bytes: file.bytes, filename: file.filename } satisfies OpenFileRequestData,
				},
				[file.bytes],
			)
			await this.waitForReply('OPEN_FILE_SUCCESS', 'OPEN_FILE_ERROR', requestId)
			this.state = 'open'
		} catch (error) {
			this.state = 'blank'
			throw error
		}
	}

	async requestSave(): Promise<SavedFile> {
		if (this.state !== 'open') throw new Error('The eXeLearning editor is not ready yet.')
		const requestId = this.nextRequestId('save')
		const changes = this.changes
		this.post({ type: 'REQUEST_SAVE', requestId, data: { confirmSave: this.confirmsSave } })
		const message = await this.waitForReply('SAVE_FILE', 'REQUEST_SAVE_ERROR', requestId) as unknown as SaveFileResponse
		const result: SavedFile = {
			bytes: normalizeBytes(message.bytes),
			confirm: async () => {
				if (this.confirmsSave) {
					this.post({ type: 'CONFIRM_SAVE', requestId })
					const state = await this.waitForReply('STATE', 'CONFIRM_SAVE_ERROR', requestId)
					if (state.isDirty !== false) return false
				}
				return this.changes === changes
			},
		}
		if (!result.bytes.byteLength) throw new Error('The editor returned an empty package.')
		if (typeof message.filename === 'string') {
			result.filename = message.filename
		}
		return result
	}

	onMessage(handler: MessageHandler): () => void {
		this.handlers.add(handler)
		return () => {
			this.handlers.delete(handler)
		}
	}

	destroy(): void {
		window.removeEventListener('message', this.handleMessage)
		this.state = 'loading'
		this.handlers.clear()
		this.iframe.remove()
	}

	private nextRequestId(prefix: string): string {
		this.requestCounter += 1
		return `nextcloud-exelearning-${prefix}-${this.requestCounter}`
	}

	private post(message: EditorMessage, transfer: Transferable[] = []): void {
		const target = this.iframe.contentWindow
		if (!target) {
			throw new Error('The editor iframe is not available.')
		}
		target.postMessage(message, window.location.origin, transfer)
	}

	private waitForReply(success: string, failure: string, requestId?: string): Promise<EditorMessage> {
		return new Promise((resolve, reject) => {
			const timeout = window.setTimeout(() => {
				unsubscribe()
				reject(new Error(`Timed out waiting for the eXeLearning editor to respond to ${requestId ?? success}.`))
			}, 60_000)
			const unsubscribe = this.onMessage((message) => {
				if (message.requestId !== requestId || (message.type !== success && message.type !== failure)) return
				window.clearTimeout(timeout)
				unsubscribe()
				if (message.type === success) {
					resolve(message)
				} else {
					const errorMessage = typeof message.error === 'string' ? message.error : message.type
					reject(new Error(`The eXeLearning editor reported an error: ${errorMessage}`))
				}
			})
		})
	}

	private readonly handleMessage = (event: MessageEvent<unknown>): void => {
		if (event.origin !== window.location.origin || event.source !== this.iframe.contentWindow || !isEditorMessage(event.data)) {
			return
		}
		if (event.data.type === 'EXELEARNING_READY') {
			const capabilities = event.data.capabilities
			this.confirmsSave = Array.isArray(capabilities) && capabilities.includes('CONFIRM_SAVE')
		} else if (event.data.type === 'EXELEARNING_EVENT' && event.data.event === 'PROJECT_DIRTY') {
			this.changes++
		}
		for (const handler of this.handlers) {
			handler(event.data)
		}
	}

}
