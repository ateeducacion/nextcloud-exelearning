import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'

vi.mock('@nextcloud/l10n', () => ({ translate: (_app: string, text: string) => text }))
vi.mock('@nextcloud/router', () => ({
	generateUrl: (path: string, params: Record<string, string>) => '/cloud' + path.replace(/\{(\w+)\}/g, (_group, key) => params[key]),
}))

const { default: ElpxViewer } = await import('../../src/viewer/ElpxViewer.vue')
const detach = vi.fn()
const attach = vi.fn(() => ({ detach }))
const props = { entry: 'index.html', grant: 'a-read-grant', filename: 'Signal.elpx', canMigrate: true }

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
