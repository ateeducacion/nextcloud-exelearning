<template>
	<div class="exelearning-viewer">
		<div v-if="lapsed" class="exelearning-viewer__lapsed" role="alert">
			<p>
				{{ t('exelearning', 'Nextcloud could not keep this preview active. Pages and media may stop loading. Reloading starts the resource from the beginning.') }}
			</p>
			<button type="button" class="exelearning-viewer__legacy-action" @click="reload">
				{{ t('exelearning', 'Reload') }}
			</button>
		</div>
		<div v-else-if="promptRenewal" class="exelearning-viewer__lapsed" role="status">
			<p>{{ t('exelearning', 'Preview access will expire soon. Continue to keep your current position.') }}</p>
			<button type="button" class="exelearning-viewer__legacy-action" @click="renew">
				{{ t('exelearning', 'Continue preview') }}
			</button>
		</div>
		<div class="exelearning-viewer__frame-slot">
			<iframe v-if="src"
				ref="frame"
				class="exelearning-viewer__iframe"
				:src="src"
				:title="filename"
				sandbox="allow-scripts allow-forms allow-downloads"
				referrerpolicy="no-referrer"
				allowfullscreen />
			<div v-else-if="entry === 'legacy'" class="exelearning-viewer__legacy">
				<h2>{{ t('exelearning', 'Older eXeLearning package') }}</h2>
				<p>
					{{ t('exelearning', 'This file was created with an older version of eXeLearning and cannot be previewed directly.') }}
				</p>
				<p v-if="canMigrate">
					{{ t('exelearning', 'Open it in the editor to migrate it — when you save it will be stored as a modern .elpx package.') }}
				</p>
				<button v-if="canMigrate"
					type="button"
					class="exelearning-viewer__legacy-action"
					@click="$emit('migrate-in-editor')">
					{{ t('exelearning', 'Open in eXeLearning editor') }}
				</button>
				<p v-else class="exelearning-viewer__legacy-readonly">
					{{ t('exelearning', 'Open and save the original file in a compatible eXeLearning editor to migrate it.') }}
				</p>
			</div>
			<ViewerError v-else-if="entry === 'playground'"
				:title="t('exelearning', 'Interactive preview needs a Nextcloud server')"
				:message="t('exelearning', 'Nextcloud Playground runs in your browser and cannot serve this resource inside an isolated frame. Open the file on a Nextcloud server with the eXeLearning app to play it.')" />
			<ViewerError v-else
				:title="t('exelearning', 'This eXeLearning package cannot be opened.')"
				:message="t('exelearning', 'Check that the archive contains a valid index.html or index.htm and fits the size limits.')" />
		</div>
	</div>
</template>

<script lang="ts" setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import axios, { isAxiosError } from '@nextcloud/axios'
import { translate as t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'

import ViewerError from './ViewerError.vue'

const props = defineProps<{
	entry: string | null
	grant: string | null
	grantLifetime: number
	autoRenew: boolean
	filename: string
	canMigrate: boolean
}>()
defineEmits<{ 'migrate-in-editor': [] }>()

const frame = ref<HTMLIFrameElement>()
const src = computed(() => {
	if (!props.grant || (props.entry !== 'index.html' && props.entry !== 'index.htm')) return ''
	return generateUrl('/apps/exelearning/content/{grant}/{entry}?exe-teacher=1', {
		grant: props.grant,
		entry: props.entry,
	})
})

interface Player {
	detach: () => void
}

declare global {
	interface Window {
		exeExternalMediaHost: {
			attach: (element: HTMLIFrameElement, options: { inline: boolean, policy: { strict: boolean } }) => Player
		}
	}
}

/*
 * A new URL would reload the frame and lose the learner's progress, so this
 * page asks for more time for the grant the frame already has.
 */
const lapsed = ref(false)
const promptRenewal = ref(false)
let renewedAt = Date.now()
let renewing = false
let timer: number | undefined

/** Never turn a background tab into a session heartbeat. */
function checkGrant(): void {
	if (document.hidden || renewing) return
	// Timers can be suspended while the computer sleeps.
	const age = Math.abs(Date.now() - renewedAt) / 1000
	if (age >= props.grantLifetime) {
		stopRenewing()
		lapsed.value = true
	} else if (!props.autoRenew) {
		promptRenewal.value = age >= props.grantLifetime * 0.75
	} else if (age >= props.grantLifetime / 4) {
		void renew()
	}
}

/** Extend the current grant without navigating the course. */
async function renew(): Promise<void> {
	if (renewing) return
	renewing = true
	const now = Date.now()
	try {
		const { data } = await axios.post(generateUrl('/apps/exelearning/view/renew'), { grant: props.grant }, { timeout: 30_000 })
		// A redirect, to a second factor for example, ends in a page with status 200.
		if (data?.renewed !== true) throw new Error('Not renewed')
		renewedAt = now
		promptRenewal.value = false
	} catch (error) {
		const status = isAxiosError(error) ? error.response?.status : undefined
		if (status === 401 || status === 403) {
			stopRenewing()
			lapsed.value = true
		}
	} finally {
		renewing = false
	}
}

/** Stop asking: the viewer closed or Nextcloud refused. */
function stopRenewing(): void {
	window.clearInterval(timer)
	document.removeEventListener('visibilitychange', checkGrant)
}

/** Request a fresh grant along with the page. */
function reload(): void {
	window.location.reload()
}

let player: Player | undefined
onMounted(() => {
	if (frame.value) {
		player = window.exeExternalMediaHost.attach(frame.value, { inline: true, policy: { strict: true } })
		timer = window.setInterval(checkGrant, 30_000)
		document.addEventListener('visibilitychange', checkGrant)
	}
})
onBeforeUnmount(() => {
	player?.detach()
	stopRenewing()
})
</script>

<style>
.exelearning-viewer {
	display: flex;
	flex-direction: column;
	width: 100%;
	height: 100%;
	min-height: 60vh;
	background: var(--color-main-background, #fff);
}
.exelearning-viewer__lapsed {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 0.5rem 1rem;
	padding: 0.5rem 1rem;
	border-bottom: 1px solid var(--color-border, #ddd);
	color: var(--color-main-text, #222);
}
.exelearning-viewer__frame-slot {
	flex: 1;
	position: relative;
	display: flex;
	overflow: hidden;
}
.exelearning-viewer__iframe {
	flex: 1;
	width: 100%;
	height: 100%;
	border: 0;
	background: #fff;
}
.exelearning-viewer__legacy {
	margin: auto;
	max-width: 32rem;
	padding: 2rem;
	text-align: center;
	color: var(--color-text-light, #222);
}
.exelearning-viewer__legacy h2 {
	margin: 0 0 0.75rem;
	font-size: 1.25rem;
}
.exelearning-viewer__legacy p {
	margin: 0 0 1rem;
	line-height: 1.4;
}
.exelearning-viewer__legacy-action {
	margin-top: 0.5rem;
	padding: 0.5rem 1.1rem;
	border: 1px solid var(--color-primary-element, #0a629a);
	background: var(--color-primary-element, #0a629a);
	color: var(--color-primary-element-text, #fff);
	border-radius: 999px;
	cursor: pointer;
	font: inherit;
}
.exelearning-viewer__legacy-action:hover {
	filter: brightness(1.05);
}
.exelearning-viewer__legacy-readonly {
	margin-top: 0.5rem;
	color: var(--color-text-maxcontrast, #777);
	font-size: 0.95rem;
}
</style>
