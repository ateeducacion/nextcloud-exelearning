/**
 * Loads `.elpx` bytes for the current Nextcloud user. The backend
 * `PackageController` enforces permission and size checks; this module is
 * just the HTTP client.
 */

import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'

export interface LoadElpxOptions {
	fileId?: number
	path?: string
}

export interface LoadedElpx {
	bytes: ArrayBuffer
	filename: string
	etag?: string
}

/**
 * Fetches the raw `.elpx` bytes for the current Nextcloud user via
 * `PackageController`. One of `fileId` or `path` is required; everything
 * else (etag, filename) is best-effort metadata extracted from the
 * response headers.
 * @param options Lookup options — fileId or path.
 */
export async function loadElpx(options: LoadElpxOptions): Promise<LoadedElpx> {
	if (options.fileId === undefined && (options.path === undefined || options.path === '')) {
		throw new Error('Either fileId or path is required to load an .elpx package.')
	}

	const url = options.fileId !== undefined
		? generateUrl('/apps/exelearning/package/by-file-id/{fileId}', { fileId: options.fileId })
		: generateUrl('/apps/exelearning/package/by-path')

	const response = await axios.get<ArrayBuffer>(url, {
		responseType: 'arraybuffer',
		...(options.path !== undefined ? { params: { path: options.path } } : {}),
	})

	const disposition = response.headers['content-disposition']
	const filename = parseFilename(typeof disposition === 'string' ? disposition : null)
		?? deriveFilename(options.path, options.fileId)

	const etagHeader = response.headers.etag
	return {
		bytes: response.data,
		filename,
		...(typeof etagHeader === 'string' ? { etag: etagHeader } : {}),
	}
}

/**
 * Extracts the filename from a `Content-Disposition` header, preferring the
 * RFC 5987 (`filename*=UTF-8''…`) form over the legacy `filename="…"`.
 * @param header Raw `Content-Disposition` value, or `null` if absent.
 */
function parseFilename(header: string | null): string | null {
	if (!header) return null
	const match = header.match(/filename\*=UTF-8''([^;]+)/i) ?? header.match(/filename="?([^";]+)"?/i)
	if (!match) return null
	try {
		return decodeURIComponent(match[1])
	} catch {
		return match[1]
	}
}

/**
 * Last-resort filename used when the server omitted `Content-Disposition`.
 * Tries the basename of `path` first, then a `package-<id>.elpx` synthesised
 * from `fileId`, then a generic placeholder.
 * @param path Original Nextcloud path requested by the caller, if any.
 * @param fileId Numeric file id used for the `by-file-id` lookup, if any.
 */
function deriveFilename(path?: string, fileId?: number): string {
	if (path) {
		const slash = path.lastIndexOf('/')
		return slash >= 0 ? path.slice(slash + 1) : path
	}
	if (fileId !== undefined) {
		return `package-${fileId}.elpx`
	}
	return 'package.elpx'
}
