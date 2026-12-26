import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'

vi.mock('@nextcloud/l10n', () => ({ translate: (_app: string, text: string) => text }))
vi.mock('@nextcloud/router', () => ({
	generateUrl: (path: string, params: Record<string, string>) => '/cloud' + path.replace(/\{(\w+)\}/g, (_group, key) => params[key]),
}))

const post = vi.fn<(url: string, body: unknown) => Promise<unknown>>()
vi.mock('@nextcloud/axios', () => ({
	default: { post: (url: string, body: unknown) => post(url, body) },
	isAxiosError: (error: unknown) => error instanceof Error && 'response' in error,
}))

const { default: ElpxViewer } = await import('../../src/viewer/ElpxViewer.vue')
const detach = vi.fn()
const attach = vi.fn(() => ({ detach }))
const props = { entry: 'index.html', grant: 'a-read-grant', grantLifetime: 3600, autoRenew: true, filename: 'Signal.elpx', canMigrate: true }

beforeEach(() => {
	vi.stubGlobal('exeExternalMediaHost', { attach })
})

afterEach(() => {
	vi.unstubAllGlobals()
	vi.clearAllMocks()
})

describe('ElpxViewer', () => {
	it.each(['index.html', 'index.htm'])('loads %s directly and releases its inline player', (entry) => {
		const viewer = mount(ElpxViewer, { props: { ...props, entry } })
		const frame = viewer.get('iframe')
		expect(frame.attributes('src')).toBe('/cloud/apps/exelearning/content/a-read-grant/' + entry + '?exe-teacher=1')
		expect(frame.attributes('title')).toBe(props.filename)
		expect(frame.attributes('sandbox')).toBe('allow-scripts allow-forms allow-downloads')
		expect(frame.attributes('referrerpolicy')).toBe('no-referrer')
		// allowfullscreen reaches the isolated course by itself. Chrome warns when allow names fullscreen beside it.
		expect(frame.attributes()).toHaveProperty('allowfullscreen')
		expect(frame.attributes()).not.toHaveProperty('allow')
		expect(frame.attributes()).not.toHaveProperty('srcdoc')
		expect(attach).toHaveBeenCalledOnce()
		expect(attach).toHaveBeenCalledWith(frame.element, { inline: true, policy: { strict: true } })
		viewer.unmount()
		expect(detach).toHaveBeenCalledOnce()
	})

	it.each([{ grant: null }, { entry: null }, { entry: 'other.html' }])('never substitutes an unisolated viewer for %j', (invalid) => {
		const viewer = mount(ElpxViewer, { props: { ...props, ...invalid } })
		expect(viewer.find('iframe').exists()).toBe(false)
		expect(viewer.get('[role="alert"]').text()).toContain('cannot be opened')
		viewer.unmount()
		expect(attach).not.toHaveBeenCalled()
		expect(detach).not.toHaveBeenCalled()
	})

	it('explains the Playground limit without opening a frame', () => {
		const viewer = mount(ElpxViewer, { props: { ...props, entry: 'playground', grant: null } })
		expect(viewer.get('[role="alert"]').text()).toContain('Nextcloud Playground')
		expect(viewer.find('iframe').exists()).toBe(false)
		expect(attach).not.toHaveBeenCalled()
		viewer.unmount()
	})

	it('offers migration only for a writable legacy file with the editor available', async () => {
		const viewer = mount(ElpxViewer, { props: { ...props, entry: 'legacy', grant: null } })
		expect(viewer.find('iframe').exists()).toBe(false)
		await viewer.get('button').trigger('click')
		expect(viewer.emitted('migrate-in-editor')).toHaveLength(1)
		await viewer.setProps({ canMigrate: false })
		expect(viewer.find('button').exists()).toBe(false)
		expect(viewer.text()).toContain('compatible eXeLearning editor')
		viewer.unmount()
		expect(attach).not.toHaveBeenCalled()
	})
})

describe('ElpxViewer read grant', () => {
	const minutes = (count: number) => vi.advanceTimersByTimeAsync(count * 60_000)
	const refused = (status: number) => Object.assign(new Error('refused'), { response: { status } })

	beforeEach(() => {
		vi.useFakeTimers()
		post.mockReset()
		post.mockResolvedValue({ data: { renewed: true } })
	})
	afterEach(() => {
		vi.useRealTimers()
	})

	it('extends the same grant while open, without touching the frame, and stops when closed', async () => {
		const viewer = mount(ElpxViewer, { props })
		const src = viewer.get('iframe').attributes('src')
		await minutes(14)
		expect(post).not.toHaveBeenCalled()
		await minutes(180)
		expect(post).toHaveBeenCalledWith('/cloud/apps/exelearning/view/renew', { grant: 'a-read-grant' })
		expect(post.mock.calls.length).toBeGreaterThanOrEqual(11)
		expect(post.mock.calls.length).toBeLessThanOrEqual(13)
		expect(viewer.get('iframe').attributes('src')).toBe(src)
		expect(viewer.find('[role="alert"]').exists()).toBe(false)
		viewer.unmount()
		post.mockClear()
		await minutes(60)
		document.dispatchEvent(new Event('visibilitychange'))
		expect(post).not.toHaveBeenCalled()
	})

	it('does not make automatic requests when the administrator disables session keepalive', async () => {
		const viewer = mount(ElpxViewer, { props: { ...props, autoRenew: false } })
		await minutes(46)
		expect(post).not.toHaveBeenCalled()
		await viewer.get('[role="status"] button').trigger('click')
		await flushPromises()
		expect(post).toHaveBeenCalledOnce()
		expect(viewer.find('[role="status"]').exists()).toBe(false)
		await minutes(61)
		expect(post).toHaveBeenCalledOnce()
		expect(viewer.find('[role="alert"]').exists()).toBe(true)
		viewer.unmount()
	})

	it('does not make requests from a hidden tab or reactivate an expired grant', async () => {
		const hidden = vi.spyOn(document, 'hidden', 'get').mockReturnValue(true)
		const viewer = mount(ElpxViewer, { props })
		await minutes(62)
		hidden.mockRestore()
		document.dispatchEvent(new Event('visibilitychange'))
		await flushPromises()
		expect(post).not.toHaveBeenCalled()
		expect(viewer.find('[role="alert"]').exists()).toBe(true)
		viewer.unmount()
	})

	it('renews at once when the page comes back from sleep', async () => {
		const viewer = mount(ElpxViewer, { props })
		vi.setSystemTime(Date.now() + 30 * 60_000)
		document.dispatchEvent(new Event('visibilitychange'))
		await flushPromises()
		expect(post).toHaveBeenCalledOnce()
		viewer.unmount()
	})

	it.each([401, 403])('offers to reload when Nextcloud answers %i, and does not ask again', async (status) => {
		const reload = vi.fn()
		vi.stubGlobal('location', { ...window.location, reload })
		post.mockRejectedValue(refused(status))
		const viewer = mount(ElpxViewer, { props })
		await minutes(16)
		expect(viewer.find('iframe').exists()).toBe(true)
		await viewer.get('[role="alert"] button').trigger('click')
		expect(reload).toHaveBeenCalledOnce()
		await minutes(60)
		expect(post).toHaveBeenCalledOnce()
		viewer.unmount()
	})

	it('keeps trying through an outage and warns only once the grant has run out', async () => {
		post.mockRejectedValue(new Error('Network Error'))
		const viewer = mount(ElpxViewer, { props })
		await minutes(59)
		expect(post.mock.calls.length).toBeGreaterThan(1)
		expect(viewer.find('[role="alert"]').exists()).toBe(false)
		await minutes(2)
		expect(viewer.find('[role="alert"]').exists()).toBe(true)
		const calls = post.mock.calls.length
		await minutes(1)
		expect(post).toHaveBeenCalledTimes(calls)
		expect(viewer.find('iframe').exists()).toBe(true)
		viewer.unmount()
	})

	it('does not take the page a redirect leads to for a renewal', async () => {
		post.mockResolvedValue({ data: '<!DOCTYPE html>' })
		const viewer = mount(ElpxViewer, { props })
		await minutes(61)
		expect(viewer.find('[role="alert"]').exists()).toBe(true)
		viewer.unmount()
	})

	it('has nothing to renew without a frame', async () => {
		const viewer = mount(ElpxViewer, { props: { ...props, entry: 'playground', grant: null } })
		await minutes(120)
		expect(post).not.toHaveBeenCalled()
		viewer.unmount()
	})
})
