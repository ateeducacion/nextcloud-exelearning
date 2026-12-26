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

/** Host side of the trusted same-origin editor protocol. The host owns the frame and storage. */
export class EmbeddingClient {
    #handlers = new Set();
    #pending;
    #ready = false;
    #imported = false;
    #confirms = false;
    #changes = 0;
    #lastSave;
    #messages;

    /**
     * @param {HTMLIFrameElement} iframe
     * @param {{notReady?: string, frameMissing?: string, noBytes?: string}} [messages]
     */
    constructor(iframe, messages = {}) {
        this.iframe = iframe;
        this.#messages = messages;
        window.addEventListener('message', this.#receive);
    }

    /** Subscribe before navigating the frame. An initial document can be blank.
     * @param {'EXELEARNING_READY'|'DOCUMENT_LOADED'} [stage]
     */
    async ready(stage = 'EXELEARNING_READY') {
        const waitForDocument = stage === 'DOCUMENT_LOADED';
        const message = await this.#request(stage, 'DOCUMENT_LOAD_ERROR', waitForDocument ? 60000 : 30000);
        this.#ready = true;
        this.#imported = waitForDocument && message.projectImported === true;
        return message;
    }

    /** @param {object} data */
    configure(data) {
        this.#post({ type: 'CONFIGURE', requestId: String(++nextId), data });
    }

    /** @param {{bytes: ArrayBuffer, filename: string}} file */
    async openFile({ bytes, filename }) {
        if (!this.#ready || this.#pending) throw this.#notReady();
        this.#imported = false;
        this.#lastSave = null;
        await this.#request('OPEN_FILE_SUCCESS', 'OPEN_FILE_ERROR', 60000, {
            type: 'OPEN_FILE', requestId: String(++nextId), data: { bytes, filename },
        }, [bytes]);
        this.#imported = true;
    }

    /** Call confirm only after storage accepts the bytes. A later edit must stay dirty. */
    async requestSave() {
        if (!this.#imported || this.#pending) throw this.#notReady();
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
                if (!this.#imported || this.#lastSave !== requestId) return false;
                this.#lastSave = null;
                if (confirmSave) {
                    const state = await this.#request('STATE', 'CONFIRM_SAVE_ERROR', 15000, {
                        type: 'CONFIRM_SAVE', requestId,
                    });
                    if (state.isDirty !== false) return false;
                }
                return this.#imported && changes === this.#changes;
            },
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
        this.#imported = false;
        this.#pending?.reject(new Error('Editor closed.'));
        this.iframe = null;
    }

    #notReady() {
        return new Error(this.#messages.notReady || 'The eXeLearning editor is not ready yet.');
    }

    #post(message, transfer = []) {
        const target = this.iframe?.contentWindow;
        if (!target) throw new Error(this.#messages.frameMissing || 'The editor iframe is not available.');
        target.postMessage(message, window.location.origin, transfer);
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
                )), ms);
                if (message) this.#post(message, transfer);
            });
        } finally {
            window.clearTimeout(timer);
            this.#pending = null;
        }
    }

    #receive = ({ origin, source, data }) => {
        if (!source || source !== this.iframe?.contentWindow || origin !== window.location.origin ||
            !isEditorMessage(data)) return;
        if (data.type === 'EXELEARNING_READY') {
            // A navigation can reuse the same WindowProxy. Replies for the previous document are stale.
            if (this.#pending?.requestId) this.#pending.reject(this.#notReady());
            this.#ready = false;
            this.#imported = false;
            this.#lastSave = null;
            this.#confirms = Array.isArray(data.capabilities) && data.capabilities.includes('CONFIRM_SAVE');
        } else if (data.type === 'EXELEARNING_EVENT' && data.event === 'PROJECT_DIRTY') {
            this.#changes++;
        }
        const pending = this.#pending;
        if (pending && data.requestId === pending.requestId) {
            if (data.type === pending.success) pending.resolve(data);
            if (data.type === pending.failure) {
                pending.reject(new Error(typeof data.error === 'string' ? data.error : data.type));
            }
        }
        for (const handler of this.#handlers) handler(data);
    };
}
