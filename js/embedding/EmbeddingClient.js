// SPDX-License-Identifier: AGPL-3.0-or-later
/** @typedef {{type: string, requestId?: string, [key: string]: unknown}} EditorMessage */

let nextId = 0;

/** @param {unknown} value @returns {value is EditorMessage} */
export function isEditorMessage(value) {
    return typeof value === 'object' && value !== null && 'type' in value && typeof value.type === 'string';
}

/** @param {unknown} value @returns {ArrayBuffer} */
export function normalizeBytes(value, error = 'The editor returned a save payload without binary bytes.') {
    if (!(value instanceof ArrayBuffer || ArrayBuffer.isView(value))) throw new Error(error);
    if (!value.byteLength) throw new Error('The editor returned an empty package.');
    if (value instanceof ArrayBuffer) return value;
    return new Uint8Array(value.buffer, value.byteOffset, value.byteLength).slice().buffer;
}

/** Host side of the trusted editor protocol. The host owns the frame and storage. */
export class EmbeddingClient {
    #handlers = new Set();
    #pending;
    #ready = false;
    #hasProject = false;
    #confirms = false;
    #changes = 0;
    #lastSave;
    #messages;
    #origin;

    /**
     * @param {HTMLIFrameElement} iframe
     * @param {{editorOrigin?: string, notReady?: string, frameMissing?: string, noBytes?: string, timeoutMs?: number}} [options]
     */
    constructor(iframe, options = {}) {
        const { editorOrigin = window.location.origin } = options;
        if (!/^https?:\/\//.test(editorOrigin) || new URL(editorOrigin).origin !== editorOrigin) {
            throw new TypeError('Expected an exact HTTP(S) editor origin.');
        }
        this.iframe = iframe;
        this.#origin = editorOrigin;
        this.#messages = options;
        window.addEventListener('message', this.#receive);
    }

    /** Subscribe before navigating the frame. An initial document can be blank.
     * @param {'EXELEARNING_READY'|'DOCUMENT_LOADED'} [stage]
     * @param {{allowBlank?: boolean}} [options] Only for creation without an initial URL.
     */
    async ready(stage = 'EXELEARNING_READY', { allowBlank = false } = {}) {
        const waitForDocument = stage === 'DOCUMENT_LOADED';
        const message = await this.#request(stage, 'DOCUMENT_LOAD_ERROR', waitForDocument ? 60000 : 30000);
        this.#ready = true;
        this.#hasProject = waitForDocument && (message.projectImported === true ||
            (allowBlank && message.projectImported === false));
        return message;
    }

    /** @param {object} data */
    configure(data) {
        this.#post({ type: 'CONFIGURE', requestId: String(++nextId), data });
    }

    /** @param {{bytes: ArrayBuffer, filename: string}} file */
    async openFile({ bytes, filename }) {
        if (!this.#ready || this.#pending) throw this.#notReady();
        this.#hasProject = false;
        this.#lastSave = null;
        await this.#request('OPEN_FILE_SUCCESS', 'OPEN_FILE_ERROR', 60000, {
            type: 'OPEN_FILE', requestId: String(++nextId), data: { bytes, filename },
        }, [bytes]);
        this.#hasProject = true;
    }

    /** Call confirm only after storage accepts the bytes. A later edit must stay dirty. */
    async requestSave() {
        if (!this.#hasProject || this.#pending) throw this.#notReady();
        const requestId = String(++nextId);
        this.#lastSave = requestId;
        const confirmSave = this.#confirms;
        const changes = this.#changes;
        const message = await this.#request('SAVE_FILE', 'REQUEST_SAVE_ERROR', 60000, {
            type: 'REQUEST_SAVE', requestId, data: { confirmSave },
        });
        return {
            bytes: normalizeBytes(message.bytes, this.#messages.noBytes),
            filename: typeof message.filename === 'string' ? message.filename : undefined,
            confirm: async () => {
                if (!this.#hasProject || this.#lastSave !== requestId) return false;
                this.#lastSave = null;
                if (confirmSave) {
                    const state = await this.#request('STATE', 'CONFIRM_SAVE_ERROR', 15000, {
                        type: 'CONFIRM_SAVE', requestId,
                    });
                    if (state.hasProject === false || state.isDirty !== false) return false;
                }
                return this.#hasProject && changes === this.#changes;
            },
        };
    }

    /** Export the loaded project for download without changing its saved revision. */
    async requestExport(format, filename) {
        if (!this.#hasProject || this.#pending) throw this.#notReady();
        const file = await this.#request('EXPORT_FILE', 'REQUEST_EXPORT_ERROR', 60000, {
            type: 'REQUEST_EXPORT', requestId: String(++nextId), data: { format, filename },
        });
        if (file.format !== undefined && file.format !== format) throw new Error('Unexpected export format.');
        return {
            bytes: normalizeBytes(file.bytes, this.#messages.noBytes),
            filename: typeof file.filename === 'string' ? file.filename : filename,
            mimeType: typeof file.mimeType === 'string' ? file.mimeType : undefined,
        };
    }

    /** @param {(message: EditorMessage) => void} handler */
    onMessage(handler) {
        this.#handlers.add(handler);
        return () => this.#handlers.delete(handler);
    }

    destroy() {
        window.removeEventListener('message', this.#receive);
        this.#handlers.clear();
        this.#ready = false;
        this.#hasProject = false;
        this.#pending?.reject(new Error('Editor closed.'));
        this.iframe = null;
    }

    #notReady() {
        return new Error(this.#messages.notReady || 'The eXeLearning editor is not ready yet.');
    }

    #post(message, transfer = []) {
        const target = this.iframe?.contentWindow;
        if (!target) throw new Error(this.#messages.frameMissing || 'The editor iframe is not available.');
        target.postMessage(message, this.#origin, transfer);
    }

    /** @returns {Promise<EditorMessage>} */
    async #request(success, failure, ms, message, transfer) {
        if (!this.iframe || this.#pending) throw this.#notReady();
        const requestId = message?.requestId;
        let timer;
        try {
            return await new Promise((resolve, reject) => {
                this.#pending = { success, failure, requestId, resolve, reject };
                timer = window.setTimeout(() => reject(new Error(
                    `Timed out waiting for the eXeLearning editor to respond to ${requestId ?? success}.`,
                )), this.#messages.timeoutMs ?? ms);
                if (message) this.#post(message, transfer);
            });
        } finally {
            window.clearTimeout(timer);
            this.#pending = null;
        }
    }

    #receive = ({ origin, source, data }) => {
        if (!source || source !== this.iframe?.contentWindow || origin !== this.#origin ||
            !isEditorMessage(data)) return;
        if (data.type === 'EXELEARNING_READY' || data.type === 'DOCUMENT_LOAD_ERROR') {
            // A navigation can reuse the same WindowProxy. Replies for the previous document are stale.
            if (this.#pending?.requestId) this.#pending.reject(this.#notReady());
            this.#ready = false;
            this.#hasProject = false;
            this.#lastSave = null;
            this.#confirms = Array.isArray(data.capabilities) && data.capabilities.includes('CONFIRM_SAVE');
        } else if (data.type === 'EXELEARNING_EVENT' && data.event === 'PROJECT_DIRTY') {
            this.#changes++;
        }
        const pending = this.#pending;
        if (pending && data.requestId === pending.requestId) {
            if (data.type === pending.success) pending.resolve(data);
            if (data.type === pending.failure) {
                const error = new Error(typeof data.error === 'string' ? data.error : data.type);
                error.name = data.type;
                pending.reject(error);
            }
        }
        for (const handler of this.#handlers) handler(data);
    };
}

/** A trusted static editor installed alongside a host that owns the file and Save controls. */
export class StaticEditorFrame extends EmbeddingClient {
    constructor(container, messages) {
        const iframe = document.createElement('iframe');
        super(iframe, messages);
        iframe.className = 'editor-frame';
        iframe.title = 'eXeLearning editor';
        iframe.setAttribute('allow', 'clipboard-read; clipboard-write');
        container.replaceChildren(iframe);
    }

    /** Only supply the installed editor index. Course documents belong in the sandboxed reader. */
    async load(indexUrl, locale) {
        const url = new URL(indexUrl, document.baseURI);
        const parentOrigin = window.location.origin;
        if (url.origin !== parentOrigin || !/^https?:$/.test(url.protocol)) throw new Error('Expected a local editor.');
        const response = await fetch(url.href, { cache: 'no-cache', redirect: 'error' });
        if (!response.ok) throw new Error(`The eXeLearning static editor is not installed at ${url.pathname}.`);

        // v4.0.6 resolves the relative MathJax URL against about:srcdoc.
        const html = (await response.text()).replace(
            "window.MATHJAX_BASE_PATH = './app/common/exe_math';",
            "window.MATHJAX_BASE_PATH = new URL('./app/common/exe_math', document.baseURI).href;",
        );
        const dom = new DOMParser().parseFromString(html, 'text/html');
        dom.querySelector('base')?.remove();
        const base = dom.createElement('base');
        const root = new URL('.', url);
        base.href = root.href;
        const hideUI = { fileMenu: true, saveButton: true, userMenu: true };
        const config = dom.createElement('script');
        const settings = { parentOrigin, trustedOrigins: [parentOrigin], basePath: root.pathname.slice(0, -1), hideUI, locale };
        config.textContent = 'window.__EXE_EMBEDDING_CONFIG__ = ' + JSON.stringify(settings).replaceAll('<', '\\u003c') + ';';
        dom.head.prepend(base, config);

        // Older editors recreate the hidden controls and handle the shortcut themselves.
        const style = dom.createElement('style');
        style.textContent = '#dropdownFile,#head-top-save-button,#head-bottom-user-logged,#exe-concurrent-users,' +
            '#mobile-navbar-button-save,#mobile-navbar-button-openuserodefiles{display:none!important}';
        dom.head.append(style);
        const shortcut = dom.createElement('script');
        shortcut.textContent = `
            if (window.tinymce) window.tinymce.documentBaseURL = document.baseURI;
            window.addEventListener('keydown', event => {
                if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 's') {
                    event.preventDefault();
                    event.stopImmediatePropagation();
                    if (!event.repeat) parent.postMessage({ type: 'REQUEST_SAVE' }, window.__EXE_EMBEDDING_CONFIG__.parentOrigin);
                }
            }, true);`;
        dom.body.append(shortcut);
        const ready = this.ready();
        this.iframe.srcdoc = '<!doctype html>\n' + dom.documentElement.outerHTML;
        await ready;
        this.configure({ hideUI });
    }

    destroy() {
        this.iframe?.remove();
        super.destroy();
    }
}
