/**
 * File actions registered with Nextcloud Files for `.elpx` packages.
 *
 *   - `exelearning-view`  — default action; opens the full-page preview
 *                            (renders the package's index.html with an Edit
 *                            button in the toolbar).
 *   - `exelearning-edit`  — kebab item that jumps straight to the eXeLearning
 *                            editor for the file.
 *   - `exelearning-download` — kebab item that triggers a download via the
 *                            node's WebDAV `source` URL.
 *
 * Written against `@nextcloud/files@^4` (NC 33+ scope `v4_0`). NC 31-32 read
 * only the v3 registry, so there the same actions are adapted and registered
 * through `@nextcloud/files-legacy` (see ./files-api.ts).
 */

import {
	type ActionContext,
	type ActionContextSingle,
	DefaultType,
	Permission,
	type IFileAction,
	type Node,
	registerFileAction,
} from '@nextcloud/files'
import {
	FileAction as LegacyFileAction,
	type FileActionData as LegacyFileActionData,
	registerFileAction as registerLegacyFileAction,
} from '@nextcloud/files-legacy'
import { generateUrl } from '@nextcloud/router'
import { translate as t } from '@nextcloud/l10n'

import { usesLegacyFilesApi } from './files-api'
import { hasElpxExtension, isElpxFile } from './mime'

const APP_ID = 'exelearning'

interface NodeShape {
	mime?: string
	basename?: string
	displayName?: string
	source?: string
	fileid?: number
	path?: string
	permissions?: number
}

/**
 *
 */
function eyeIconSvgInline(): string {
	return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="currentColor"><path d="M12,9A3,3 0 0,0 9,12A3,3 0 0,0 12,15A3,3 0 0,0 15,12A3,3 0 0,0 12,9M12,17A5,5 0 0,1 7,12A5,5 0 0,1 12,7A5,5 0 0,1 17,12A5,5 0 0,1 12,17M12,4.5C7,4.5 2.73,7.61 1,12C2.73,16.39 7,19.5 12,19.5C17,19.5 21.27,16.39 23,12C21.27,7.61 17,4.5 12,4.5Z"/></svg>'
}

/**
 *
 */
function pencilIconSvgInline(): string {
	return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="currentColor"><path d="M20.71 7.04c.39-.39.39-1.04 0-1.41l-2.34-2.34c-.37-.39-1.02-.39-1.41 0l-1.84 1.83 3.75 3.75M3 17.25V21h3.75L17.81 9.93l-3.75-3.75L3 17.25z"/></svg>'
}

/**
 *
 */
function downloadIconSvgInline(): string {
	return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="currentColor"><path d="M5,20H19V18H5M19,9H15V3H9V9H5L12,16L19,9Z"/></svg>'
}

/**
 * Adapter that lets {@link isElpxFile} (which works on a structural shape)
 * accept a `@nextcloud/files` `Node` directly.
 * @param node Files-app node passed by the FileAction `enabled` callback.
 */
function isElpxNode(node: Node): boolean {
	return isElpxFile(node as unknown as NodeShape)
}

// Default action — clicking a .elpx in Files opens our view page, which
// renders the package's internal HTML and exposes an Edit button.
const viewAction: IFileAction = {
	id: 'exelearning-view',
	displayName: () => t(APP_ID, 'Open eXeLearning preview'),
	iconSvgInline: () => eyeIconSvgInline(),
	default: DefaultType.DEFAULT,
	enabled: ({ nodes }) => nodes.length === 1 && isElpxNode(nodes[0] as Node),
	async exec({ nodes }) {
		const file = nodes[0]
		const fileId = (file as unknown as NodeShape).fileid ?? file.fileid
		const url = generateUrl('/apps/exelearning/view?fileId={fileId}', {
			fileId: String(fileId ?? ''),
		})
		window.open(url, '_self')
		return null
	},
}

// Kebab item — jump straight to the editor without going through the
// preview.
const editAction: IFileAction = {
	id: 'exelearning-edit',
	displayName: () => t(APP_ID, 'Edit with eXeLearning'),
	iconSvgInline: () => pencilIconSvgInline(),
	enabled: ({ nodes }) => nodes.length === 1 && isElpxNode(nodes[0] as Node)
		&& Boolean(nodes[0].permissions & Permission.UPDATE),
	async exec({ nodes }) {
		const file = nodes[0]
		const fileId = (file as unknown as NodeShape).fileid ?? file.fileid
		const url = generateUrl('/apps/exelearning/view?fileId={fileId}&mode=editor', {
			fileId: String(fileId ?? ''),
		})
		window.open(url, '_self')
		return null
	},
}

// Lets users open a non-.elp(x) zip with the eXeLearning viewer (e.g.
// after `unzip` produced a folder they want to repack and previewed,
// or when a `.elpx` was renamed to `.zip`). Hidden for files we already
// claim by default and for things that aren't zips at all so the menu
// doesn't get crowded.
const openAsExeLearningAction: IFileAction = {
	id: 'exelearning-open-as',
	displayName: () => t(APP_ID, 'Open as eXeLearning'),
	iconSvgInline: () => eyeIconSvgInline(),
	enabled: ({ nodes }) => {
		if (nodes.length !== 1) return false
		const node = nodes[0] as Node
		const shape = node as unknown as NodeShape
		// Skip if our default action already handles it.
		if (isElpxNode(node)) return false
		const name = (shape.basename ?? shape.displayName ?? '').toLowerCase()
		const mime = (shape.mime ?? '').toLowerCase()
		return name.endsWith('.zip') || mime === 'application/zip'
	},
	async exec({ nodes }) {
		const file = nodes[0]
		const fileId = (file as unknown as NodeShape).fileid ?? file.fileid
		const url = generateUrl('/apps/exelearning/view?fileId={fileId}', {
			fileId: String(fileId ?? ''),
		})
		window.open(url, '_self')
		return null
	},
}

const downloadAction: IFileAction = {
	id: 'exelearning-download',
	displayName: () => t(APP_ID, 'Download .elpx'),
	iconSvgInline: () => downloadIconSvgInline(),
	enabled: ({ nodes }) => {
		if (nodes.length !== 1) return false
		const node = nodes[0] as unknown as NodeShape
		return hasElpxExtension(node.basename ?? '')
	},
	async exec({ nodes }) {
		const node = nodes[0] as unknown as NodeShape
		const a = document.createElement('a')
		a.href = node.source ?? '#'
		a.download = node.basename ?? 'package.elpx'
		document.body.appendChild(a)
		a.click()
		a.remove()
		return null
	},
}

const actions: IFileAction[] = [
	viewAction, // default — opens /apps/exelearning/view
	editAction, // kebab  — opens /apps/exelearning/view?mode=editor
	downloadAction, // kebab  — native download
	openAsExeLearningAction, // kebab on plain .zip
]

/**
 * Adapts a v4 action to the v3 API: v3 calls back with positional
 * `(nodes, view)` / `(node, view, dir)`, v4 with one context object.
 * Our callbacks only read `nodes`.
 * @param action v4 action definition.
 */
export function toLegacyFileAction(action: IFileAction): LegacyFileAction {
	const context = (nodes: unknown[], view: unknown) => ({ nodes, view }) as unknown as ActionContext
	return new LegacyFileAction({
		id: action.id,
		// Same string values ('default' / 'hidden'); v3 types them as an enum.
		default: action.default as LegacyFileActionData['default'],
		displayName: (nodes, view) => action.displayName(context(nodes, view)),
		iconSvgInline: (nodes, view) => action.iconSvgInline(context(nodes, view)),
		enabled: (nodes, view) => action.enabled?.(context(nodes, view)) ?? true,
		exec: (node, view) => action.exec(context([node], view) as ActionContextSingle),
	})
}

/**
 * Registers the actions through the Files API the running server reads.
 * @param editorAvailable Whether the bundled editor supports isolated previews.
 */
export function registerFileActions(editorAvailable: boolean): void {
	const legacy = usesLegacyFilesApi()
	for (const action of actions) {
		if (action === editAction && !editorAvailable) continue
		if (legacy) {
			registerLegacyFileAction(toLegacyFileAction(action))
		} else {
			registerFileAction(action)
		}
	}
}
