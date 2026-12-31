import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { StaticEditorFrame } from '../../js/embedding/EmbeddingClient.js'
import { EditorFrame } from '../../src/editor/editor-frame'

let container: HTMLElement
let frame: EditorFrame

function iframeWindow(host = container): Window {
	const iframe = host.querySelector('iframe')
	if (!iframe?.contentWindow) throw new Error('iframe not attached')
	return iframe.contentWindow
}

/** Delivers a message to the page as if the editor iframe had posted it. */
function fromEditor(data: unknown, source: Window | null = iframeWindow()): void {
	window.dispatchEvent(new MessageEvent('message', { data, source, origin: window.location.origin }))
}

/** Captures what the page posts into the editor iframe. */
function spyOnPosts(host = container) {
	return vi.spyOn(iframeWindow(host), 'postMessage').mockImplementation(() => undefined)
}

async function readyFrame(capabilities: string[] = []): Promise<void> {
	const loading = frame.load()
	fromEditor({ type: 'EXELEARNING_READY', capabilities })
	fromEditor({ type: 'DOCUMENT_LOADED', projectImported: false })
	await loading
}

async function openedFrame(capabilities: string[] = []): Promise<void> {
	await readyFrame(capabilities)
	const posts = spyOnPosts()
	const opening = frame.openFile({ bytes: new ArrayBuffer(4), filename: 'lesson.elpx' })
	const { requestId } = posts.mock.calls[0][0] as { requestId: string }
	fromEditor({ type: 'OPEN_FILE_SUCCESS', requestId })
	await opening
	posts.mockRestore()
}

beforeEach(() => {
	container = document.createElement('div')
	document.body.appendChild(container)
	frame = new EditorFrame(container, { editorIframeUrl: 'about:blank' })
})

afterEach(() => {
	frame.destroy()
	container.remove()
	vi.useRealTimers()
})

describe('EditorFrame', () => {
	it('keeps the routed editor independent of a static editor on the same origin', async () => {
		await openedFrame()
		const host = document.createElement('div')
		document.body.appendChild(host)
		const other = new StaticEditorFrame(host)
		const fetch = vi.spyOn(window, 'fetch').mockResolvedValue(new Response('<html><body></body></html>'))
		try {
			await expect(other.load('https://other.invalid/', 'en')).rejects.toThrow('local editor')
			expect(fetch).not.toHaveBeenCalled()
			const loading = other.load('/static/index.html', 'en')
			await vi.waitFor(() => expect(other.iframe.srcdoc).toContain('"basePath":"/static"'))
			const config = spyOnPosts(host)
			fromEditor({ type: 'EXELEARNING_READY' }, iframeWindow(host))
			await loading
			expect(config).toHaveBeenCalledWith(expect.objectContaining({ type: 'CONFIGURE' }), window.location.origin, [])
			expect(frame.iframe.srcdoc).toBeFalsy()
			const posts = spyOnPosts()
			const saving = frame.requestSave()
			const { requestId } = posts.mock.calls[0][0] as { requestId: string }
			fromEditor({ type: 'SAVE_FILE', requestId, bytes: new Uint8Array([9]) }, iframeWindow(host))
			fromEditor({ type: 'SAVE_FILE', requestId, bytes: new Uint8Array([1]) })
			expect(new Uint8Array((await saving).bytes)).toEqual(new Uint8Array([1]))
		} finally {
			fetch.mockRestore()
			other.destroy()
			host.remove()
		}
	})

	it('keeps an export separate from Save and rejects a different format', async () => {
		await openedFrame()
		const posts = spyOnPosts()
		const first = frame.requestExport('html5', 'lesson.zip')
		await expect(frame.requestSave()).rejects.toThrow('not ready')
		const { requestId } = posts.mock.calls[0][0] as { requestId: string }
		fromEditor({ type: 'EXPORT_FILE', requestId, format: 'elpx', bytes: new ArrayBuffer(1) })
		await expect(first).rejects.toThrow('format')
		const retry = frame.requestExport('html5', 'lesson.zip')
		const id = (posts.mock.calls[1][0] as { requestId: string }).requestId
		fromEditor({ type: 'EXPORT_FILE', requestId: id, format: 'html5', bytes: new ArrayBuffer(2) })
		await expect(retry).resolves.toMatchObject({ filename: 'lesson.zip', bytes: new ArrayBuffer(2) })
	})

	it('refuses to talk to the editor before it reports ready', async () => {
		await expect(frame.requestSave()).rejects.toThrow('not ready')
	})

	it('ignores messages that do not come from its own iframe', async () => {
		vi.useFakeTimers()
		const loading = frame.load()
		fromEditor({ type: 'EXELEARNING_READY' })
		fromEditor({ type: 'DOCUMENT_LOADED' }, window)
		window.dispatchEvent(new MessageEvent('message', {
			data: { type: 'DOCUMENT_LOADED' }, source: iframeWindow(), origin: 'null',
		}))
		vi.advanceTimersByTime(60_000)

		await expect(loading).rejects.toThrow('Timed out waiting for the eXeLearning editor to respond to DOCUMENT_LOADED')
	})

	it('resolves a save only with the reply to its own request id', async () => {
		await openedFrame()
		const posts = spyOnPosts()

		const saving = frame.requestSave()
		const requestId = (posts.mock.calls[0][0] as { requestId: string }).requestId
		fromEditor({ type: 'SAVE_FILE', requestId: 'someone-else', bytes: new Uint8Array([9]) })
		fromEditor({ type: 'SAVE_FILE', requestId, bytes: new Uint8Array([1, 2]), filename: 'a.elpx' })

		const saved = await saving
		expect(new Uint8Array(saved.bytes)).toEqual(new Uint8Array([1, 2]))
		expect(saved.filename).toBe('a.elpx')
	})

	it('only acknowledges a stored save and reports later edits from its matching state', async () => {
		await openedFrame(['CONFIRM_SAVE'])
		const posts = spyOnPosts()
		const saving = frame.requestSave()
		const { requestId } = posts.mock.calls[0][0] as { requestId: string }
		expect(posts.mock.calls[0][0]).toMatchObject({ data: { confirmSave: true } })
		fromEditor({ type: 'SAVE_FILE', requestId, bytes: new Uint8Array([1]) })
		const saved = await saving
		expect(posts).toHaveBeenCalledTimes(1)
		const clean = saved.confirm()
		expect(posts.mock.calls[1][0]).toEqual({ type: 'CONFIRM_SAVE', requestId })
		fromEditor({ type: 'STATE', requestId: 'stale', isDirty: false })
		fromEditor({ type: 'STATE', requestId, isDirty: true })
		expect(await clean).toBe(false)
	})

	it('keeps edits after delivery visible on editors without save confirmation', async () => {
		await openedFrame()
		const posts = spyOnPosts()
		const saving = frame.requestSave()
		const { requestId } = posts.mock.calls[0][0] as { requestId: string }
		fromEditor({ type: 'SAVE_FILE', requestId, bytes: new Uint8Array([1]) })
		const saved = await saving
		fromEditor({ type: 'EXELEARNING_EVENT', event: 'PROJECT_DIRTY' })
		expect(await saved.confirm()).toBe(false)
		expect(posts).toHaveBeenCalledTimes(1)
	})

	it('rejects a save when the editor reports an error', async () => {
		await openedFrame()
		const posts = spyOnPosts()

		const saving = frame.requestSave()
		const requestId = (posts.mock.calls[0][0] as { requestId: string }).requestId
		fromEditor({ type: 'REQUEST_SAVE_ERROR', requestId, error: 'disk full' })

		await expect(saving).rejects.toThrow('disk full')
	})

	it('rejects a failed document load immediately, even after the initial handshake', async () => {
		const loading = frame.load()
		fromEditor({ type: 'EXELEARNING_READY' })
		await expect(frame.openFile({ bytes: new ArrayBuffer(1), filename: 'lesson.elpx' })).rejects.toThrow('not ready')
		fromEditor({ type: 'DOCUMENT_LOAD_ERROR', error: 'Import cancelled' })
		await expect(loading).rejects.toThrow('Import cancelled')
		await expect(frame.requestSave()).rejects.toThrow('not ready')
	})

	it('refuses to upload an empty export', async () => {
		await openedFrame()
		const posts = spyOnPosts()
		const saving = frame.requestSave()
		const requestId = (posts.mock.calls[0][0] as { requestId: string }).requestId
		fromEditor({ type: 'SAVE_FILE', requestId, bytes: new ArrayBuffer(0) })
		await expect(saving).rejects.toThrow('empty package')
	})

	it('transfers the package bytes when opening a file', async () => {
		await readyFrame()
		const posts = spyOnPosts()
		const bytes = new ArrayBuffer(4)

		await expect(frame.requestSave()).rejects.toThrow('not ready')
		const opening = frame.openFile({ bytes, filename: 'lesson.elpx' })
		fromEditor({ type: 'OPEN_FILE_SUCCESS', requestId: 'stale' })
		await expect(frame.requestSave()).rejects.toThrow('not ready')
		expect(posts).toHaveBeenCalledTimes(1)
		const [message, , transfer] = posts.mock.calls[0] as unknown as [{ requestId: string }, string, Transferable[]]
		expect(transfer).toEqual([bytes])
		fromEditor({ type: 'OPEN_FILE_SUCCESS', requestId: message.requestId })

		await expect(opening).resolves.toBeUndefined()
	})

	it('rejects late bytes from an earlier save and keeps the editor usable', async () => {
		await openedFrame(['CONFIRM_SAVE'])
		const posts = spyOnPosts()
		vi.useFakeTimers()
		const first = frame.requestSave()
		const stale = (posts.mock.calls[0][0] as { requestId: string }).requestId
		vi.advanceTimersByTime(60_000)
		await expect(first).rejects.toThrow('Timed out')
		const retry = frame.requestSave()
		const current = (posts.mock.calls[1][0] as { requestId: string }).requestId
		fromEditor({ type: 'SAVE_FILE', requestId: stale, bytes: new ArrayBuffer(4) })
		fromEditor({ type: 'SAVE_FILE', requestId: current, bytes: new ArrayBuffer(8) })
		const stored = await retry
		expect(stored.bytes.byteLength).toBe(8)
		const confirm = stored.confirm()
		vi.advanceTimersByTime(15_000)
		await expect(confirm).rejects.toThrow('Timed out')
		expect(posts).toHaveBeenCalledTimes(3)
	})

	it('reports an error type without a message and a detached iframe', async () => {
		await readyFrame()
		const posts = spyOnPosts()

		const opening = frame.openFile({ bytes: new ArrayBuffer(1), filename: 'x.elpx' })
		const requestId = (posts.mock.calls[0][0] as { requestId: string }).requestId
		fromEditor({ type: 'OPEN_FILE_ERROR', requestId })
		await expect(opening).rejects.toThrow('OPEN_FILE_ERROR')

		await expect(frame.requestSave()).rejects.toThrow('not ready')
		const retry = frame.openFile({ bytes: new ArrayBuffer(1), filename: 'x.elpx' })
		fromEditor({ type: 'OPEN_FILE_SUCCESS', requestId: (posts.mock.calls[1][0] as { requestId: string }).requestId })
		await retry
		container.querySelector('iframe')?.remove()
		vi.useFakeTimers()
		await expect(frame.requestSave()).rejects.toThrow('not available')
		await expect(frame.openFile({ bytes: new ArrayBuffer(1), filename: 'x.elpx' })).rejects.toThrow('not available')
		expect(vi.getTimerCount()).toBe(0)
	})

	it('forwards unsolicited editor messages to subscribers until they unsubscribe', () => {
		const seen: string[] = []
		const unsubscribe = frame.onMessage((message) => seen.push(message.type))

		fromEditor({ type: 'REQUEST_SAVE' })
		unsubscribe()
		fromEditor({ type: 'REQUEST_SAVE' })
		fromEditor('not an editor message')

		expect(seen).toEqual(['REQUEST_SAVE'])
	})
})
