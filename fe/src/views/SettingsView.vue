<script setup lang="ts">
import {
  computed,
  nextTick,
  onBeforeUnmount,
  onMounted,
  ref,
  shallowRef,
  useTemplateRef,
  watch,
} from 'vue'
import { useRouter } from 'vue-router'
import { useIntervalFn, useNow, useOnline } from '@vueuse/core'
import SettingStepper from '@/components/SettingStepper.vue'
import { checkAgent, LOW_SHEETS, powerKiosk, type PowerAction } from '@/lib/agent'
import {
  chooseDslr,
  DslrCamera,
  listCameras,
  listDslrs,
  type ExposureSetting,
  type ExposureSettingName,
} from '@/lib/camera'
import { canRecordClips } from '@/lib/clip'
import { useDeviceStore } from '@/stores/device'
import { useFramesStore } from '@/stores/frames'
import { useSettingsStore } from '@/stores/settings'
import { useShortCodesStore } from '@/stores/shortCodes'
import { useUploadsStore } from '@/stores/uploads'

const router = useRouter()
const framesStore = useFramesStore()
const settingsStore = useSettingsStore()
const shortCodesStore = useShortCodesStore()
const uploadsStore = useUploadsStore()
const deviceStore = useDeviceStore()
const isOnline = useOnline()
const now = useNow({ scheduler: (tick) => useIntervalFn(tick, 1000) })

const cameras = ref<MediaDeviceInfo[]>([])
const isClipRecordingSupported = canRecordClips()
const cameraError = ref<string | null>(null)
const dslrs = ref<string[]>([])
const dslrStatus = ref<{ isReady: boolean; message: string } | null>(null)
const isStartingDslr = ref(false)
const dslrPreview = shallowRef<DslrCamera | null>(null)
const dslrVideo = useTemplateRef('dslrVideo')
const exposureSettings = ref<ExposureSetting[]>([])
const isChangingExposure = ref(false)
const printerStatus = ref<{ isReady: boolean; message: string; sheetsLeft: number | null } | null>(
  null,
)
const isTestingPrinter = ref(false)
const powerAction = ref<PowerAction | null>(null)
const powerError = ref<string | null>(null)
const isRetryingUploads = ref(false)

const lastUpdatedAt = new Date(__BUILD_TIME__).toLocaleString(undefined, {
  dateStyle: 'medium',
  timeStyle: 'short',
})

const waitingSessions = computed(() => {
  const count = uploadsStore.pendingCount

  return `${count} ${count === 1 ? 'session is' : 'sessions are'} saved on this kiosk, waiting to upload.`
})

const nextRetryLabel = computed(() => {
  if (isRetryingUploads.value || uploadsStore.nextRetryAt === null) {
    return 'Retrying…'
  }

  const seconds = Math.max(0, Math.ceil((uploadsStore.nextRetryAt - now.value.getTime()) / 1000))

  return seconds < 60
    ? `Retrying automatically in ${seconds}s.`
    : `Retrying automatically in ${Math.ceil(seconds / 60)} min.`
})

async function retryUploads() {
  isRetryingUploads.value = true

  try {
    await uploadsStore.retryNow()
  } finally {
    isRetryingUploads.value = false
  }
}

const cameraSources = [
  { value: 'webcam', label: 'Webcam' },
  { value: 'dslr', label: 'DSLR' },
  { value: 'upload', label: 'File' },
] as const

const themes = [
  { value: 'dark', label: 'Dark' },
  { value: 'light', label: 'Light' },
] as const

const MIN_COUNTDOWN = 1
const MAX_COUNTDOWN = 10

const countdownSeconds = computed({
  get: () => settingsStore.settings.countdownSeconds,
  set: (seconds: number) => {
    settingsStore.settings.countdownSeconds = Math.min(
      MAX_COUNTDOWN,
      Math.max(MIN_COUNTDOWN, Math.round(seconds) || 3),
    )
  },
})

const exposureAbbreviations: Record<ExposureSettingName, string> = {
  iso: 'ISO',
  shutterspeed: 'SS',
  whitebalance: 'WB',
}

function errorMessage(error: unknown): string {
  return error instanceof Error ? error.message : String(error)
}

function positionOf(frameId: number): number | null {
  const index = settingsStore.settings.enabledFrameIds.indexOf(frameId)

  return index === -1 ? null : index + 1
}

async function loadCameras() {
  try {
    cameras.value = await listCameras()
  } catch (error) {
    cameraError.value = errorMessage(error)
  }
}

async function loadDslrs() {
  try {
    dslrs.value = await listDslrs()
  } catch (error) {
    dslrStatus.value = { isReady: false, message: errorMessage(error) }
  }
}

/** Closing Chrome's device list without picking a camera is not worth reporting. */
async function chooseCamera() {
  dslrStatus.value = null

  try {
    await chooseDslr()
  } catch (error) {
    if (!(error instanceof DOMException && error.name === 'NotFoundError')) {
      dslrStatus.value = { isReady: false, message: errorMessage(error) }
    }
  }

  await loadDslrs()
}

/** Show the DSLR's live view with its exposure settings, to check the camera and set it up. */
async function startDslrPreview() {
  isStartingDslr.value = true
  dslrStatus.value = null

  const camera = new DslrCamera()

  try {
    const stream = await camera.start()

    dslrPreview.value = camera
    await nextTick()

    if (dslrVideo.value) {
      dslrVideo.value.srcObject = stream
    }

    exposureSettings.value = await camera.exposureSettings()
  } catch (error) {
    camera.stop()
    dslrPreview.value = null
    dslrStatus.value = {
      isReady: false,
      message: `Could not start the camera. ${errorMessage(error)}`,
    }
  } finally {
    isStartingDslr.value = false
  }
}

function stopDslrPreview() {
  dslrPreview.value?.stop()
  dslrPreview.value = null
  exposureSettings.value = []
}

/** The choice one notch along the camera's list, or null at its end. */
function exposureStep(setting: ExposureSetting, direction: -1 | 1): string | null {
  const index = setting.choices.indexOf(setting.value)

  return setting.choices[index === -1 ? 0 : index + direction] ?? null
}

async function changeExposure(name: ExposureSettingName, value: string) {
  if (!dslrPreview.value) {
    return
  }

  isChangingExposure.value = true
  dslrStatus.value = null

  try {
    exposureSettings.value = await dslrPreview.value.setExposureSetting(name, value)
  } catch (error) {
    dslrStatus.value = {
      isReady: false,
      message: `The camera did not take that setting. ${errorMessage(error)}`,
    }
  } finally {
    isChangingExposure.value = false
  }
}

async function testPrinter() {
  isTestingPrinter.value = true
  printerStatus.value = null

  try {
    const health = await checkAgent(settingsStore.settings.agentUrl)

    printerStatus.value = {
      isReady: health.ok,
      message: health.ok
        ? `${health.printer} is ready.`
        : `${health.printer} is not ready. ${health.status}`,
      sheetsLeft: health.sheets_left,
    }
  } catch (error) {
    printerStatus.value = {
      isReady: false,
      message: `Could not reach the print agent. ${errorMessage(error)}`,
      sheetsLeft: null,
    }
  } finally {
    isTestingPrinter.value = false
  }
}

const powerPrompts: Record<PowerAction, string> = {
  poweroff: 'Turn off the kiosk?',
  reboot: 'Restart the kiosk?',
}

async function power(action: PowerAction) {
  if (!window.confirm(powerPrompts[action])) {
    return
  }

  powerAction.value = action
  powerError.value = null

  try {
    await powerKiosk(settingsStore.settings.agentUrl, action)
  } catch (error) {
    powerAction.value = null
    powerError.value = `Could not ${action === 'poweroff' ? 'turn off' : 'restart'} the kiosk. ${errorMessage(error)}`
  }
}

function launch() {
  void deviceStore.requestPersistentStorage()
  void shortCodesStore.topUp().catch(() => {})
  void router.push({ name: 'frames' })
}

watch(
  () => settingsStore.settings.cameraSource,
  (source) => {
    if (source !== 'dslr') {
      stopDslrPreview()
    }
  },
)

onBeforeUnmount(stopDslrPreview)

onMounted(() => {
  void deviceStore.requestPersistentStorage()
  void framesStore.sync().catch(() => {})
  void loadCameras()
  void loadDslrs()
  void testPrinter()
})
</script>

<template>
  <main class="mx-auto max-w-4xl space-y-6 px-6 py-10 select-text">
    <header class="flex items-center justify-between gap-4">
      <div>
        <p class="text-lg font-semibold tracking-wide">pictory.photo</p>
        <h1 class="text-neutral-400">Kiosk settings</h1>
      </div>

      <div class="flex items-center gap-3">
        <button
          v-if="deviceStore.installPrompt"
          type="button"
          class="rounded-lg bg-neutral-800 px-6 py-3 font-semibold"
          @click="deviceStore.install()"
        >
          Install kiosk app
        </button>
        <button
          type="button"
          class="rounded-lg bg-neutral-50 px-6 py-3 font-semibold text-neutral-950 disabled:opacity-40"
          :disabled="framesStore.enabledFrames.length === 0"
          @click="launch"
        >
          Launch
        </button>
      </div>
    </header>

    <section class="space-y-4 rounded-lg bg-neutral-900 p-6">
      <div class="flex items-baseline justify-between gap-4">
        <h2 class="font-semibold">Frames</h2>
        <p class="text-sm text-neutral-400">
          <template v-if="framesStore.isSyncing">Syncing…</template>
          <template v-else-if="framesStore.syncError"
            >Using cached frames. {{ framesStore.syncError }}</template
          >
        </p>
      </div>

      <p v-if="framesStore.frames.length === 0" class="text-neutral-400">
        No frames yet. Add them in the admin panel under Frames.
      </p>

      <div class="grid grid-cols-3 gap-4 sm:grid-cols-5">
        <button
          v-for="frame in framesStore.frames"
          :key="frame.id"
          type="button"
          class="relative rounded-lg p-1 ring-2 transition"
          :class="positionOf(frame.id) ? 'ring-neutral-50' : 'opacity-50 ring-transparent'"
          @click="settingsStore.toggleFrame(frame.id)"
        >
          <img
            :src="framesStore.image(frame.id)?.url"
            :alt="`Frame ${frame.id}`"
            class="w-full rounded bg-white"
            draggable="false"
          />
          <span
            v-if="positionOf(frame.id)"
            class="absolute top-2 left-2 flex size-7 items-center justify-center rounded-full bg-neutral-50 text-sm font-semibold text-neutral-950"
          >
            {{ positionOf(frame.id) }}
          </span>
          <span
            v-if="frame.cut"
            class="absolute top-2 right-2 rounded bg-neutral-950/80 px-2 text-xs"
            >Cut</span
          >
        </button>
      </div>
    </section>

    <section class="space-y-4 rounded-lg bg-neutral-900 p-6">
      <div class="flex items-center justify-between gap-4">
        <h2 class="font-semibold">Camera</h2>

        <div class="flex rounded-lg bg-neutral-800 p-1">
          <button
            v-for="source in cameraSources"
            :key="source.value"
            type="button"
            class="rounded-md px-6 py-2 transition"
            :class="
              settingsStore.settings.cameraSource === source.value
                ? 'bg-neutral-600 font-semibold'
                : 'text-neutral-400'
            "
            @click="settingsStore.settings.cameraSource = source.value"
          >
            {{ source.label }}
          </button>
        </div>
      </div>

      <div v-if="settingsStore.settings.cameraSource === 'webcam'" class="space-y-1">
        <select
          aria-label="Device"
          v-model="settingsStore.settings.cameraDeviceId"
          class="w-full rounded bg-neutral-800 px-3 py-2"
        >
          <option value="">Default camera</option>
          <option v-for="camera in cameras" :key="camera.deviceId" :value="camera.deviceId">
            {{ camera.label || camera.deviceId }}
          </option>
        </select>
        <p v-if="cameraError" class="text-sm text-red-400">{{ cameraError }}</p>
      </div>

      <div v-else-if="settingsStore.settings.cameraSource === 'dslr'" class="space-y-2">
        <div class="flex gap-3">
          <p class="min-w-0 flex-1 truncate rounded bg-neutral-800 px-3 py-2">
            {{ dslrs.length > 0 ? dslrs.join(', ') : 'No allowed camera is connected' }}
          </p>
          <button type="button" class="rounded bg-neutral-700 px-4 py-2" @click="chooseCamera">
            Choose
          </button>
          <button
            v-if="dslrPreview"
            type="button"
            class="rounded bg-neutral-700 px-4 py-2"
            @click="stopDslrPreview"
          >
            Stop preview
          </button>
          <button
            v-else
            type="button"
            class="rounded bg-neutral-700 px-4 py-2 disabled:opacity-40"
            :disabled="isStartingDslr"
            @click="startDslrPreview"
          >
            {{ isStartingDslr ? 'Starting…' : 'Start preview' }}
          </button>
        </div>
        <p
          v-if="dslrStatus"
          class="text-sm"
          :class="dslrStatus.isReady ? 'text-green-400' : 'text-red-400'"
        >
          {{ dslrStatus.message }}
        </p>

        <div v-if="dslrPreview" class="flex flex-wrap items-center gap-4">
          <video
            ref="dslrVideo"
            autoplay
            muted
            playsinline
            class="w-56 rounded bg-black"
            :class="{
              '-scale-x-100': settingsStore.settings.mirrorPreview,
              'rotate-180': settingsStore.settings.rotateLiveView,
            }"
          />

          <div class="space-y-2">
            <p v-if="exposureSettings.length === 0" class="text-sm text-neutral-400">
              Reading the camera's settings…
            </p>
            <div
              v-for="setting in exposureSettings"
              :key="setting.name"
              class="flex items-center gap-3"
            >
              <abbr
                :title="setting.label"
                class="w-8 shrink-0 text-sm text-neutral-400 no-underline"
              >
                {{ exposureAbbreviations[setting.name] }}
              </abbr>
              <SettingStepper
                class="w-44"
                :label="setting.label"
                :value="setting.value"
                :can-step-back="
                  !setting.isReadonly && !isChangingExposure && !!exposureStep(setting, -1)
                "
                :can-step-forward="
                  !setting.isReadonly && !isChangingExposure && !!exposureStep(setting, 1)
                "
                :is-dimmed="setting.isReadonly"
                @back="changeExposure(setting.name, exposureStep(setting, -1)!)"
                @forward="changeExposure(setting.name, exposureStep(setting, 1)!)"
              />
            </div>
            <p
              v-if="exposureSettings.some((setting) => setting.isReadonly)"
              class="text-xs text-neutral-500"
            >
              Dimmed settings are locked by the mode dial. Set it to M to change them.
            </p>
          </div>
        </div>
      </div>

      <p v-if="settingsStore.settings.cameraSource === 'upload'" class="text-sm text-neutral-400">
        The operator picks a photo file for each slot. Photos are cropped to fit like camera shots,
        are not mirrored, and have no recorded clips.
      </p>

      <template v-else>
        <div class="flex flex-wrap items-center gap-x-6 gap-y-2">
          <label class="flex items-center gap-2">
            <input v-model="settingsStore.settings.mirrorPreview" type="checkbox" class="size-5" />
            <span>Mirror</span>
          </label>
          <label
            v-if="settingsStore.settings.cameraSource === 'dslr'"
            class="flex items-center gap-2"
          >
            <input v-model="settingsStore.settings.rotateLiveView" type="checkbox" class="size-5" />
            <span>Rotate 180°</span>
          </label>
          <label class="flex items-center gap-2">
            <input v-model="settingsStore.settings.recordClips" type="checkbox" class="size-5" />
            <span>Record clip</span>
          </label>
          <div class="flex items-center gap-2">
            <span>Countdown</span>
            <SettingStepper
              class="w-28"
              label="Countdown"
              :value="`${countdownSeconds}s`"
              :can-step-back="countdownSeconds > MIN_COUNTDOWN"
              :can-step-forward="countdownSeconds < MAX_COUNTDOWN"
              @back="countdownSeconds--"
              @forward="countdownSeconds++"
            />
          </div>
        </div>
        <p
          v-if="settingsStore.settings.recordClips && !isClipRecordingSupported"
          class="text-sm text-red-400"
        >
          This browser cannot record AV1 video, so no clips are made.
        </p>
      </template>
    </section>

    <section class="flex items-center justify-between gap-4 rounded-lg bg-neutral-900 p-6">
      <h2 class="font-semibold">Theme</h2>

      <div class="flex rounded-lg bg-neutral-800 p-1">
        <button
          v-for="theme in themes"
          :key="theme.value"
          type="button"
          class="rounded-md px-6 py-2 transition"
          :class="
            settingsStore.settings.theme === theme.value
              ? 'bg-neutral-600 font-semibold'
              : 'text-neutral-400'
          "
          @click="settingsStore.settings.theme = theme.value"
        >
          {{ theme.label }}
        </button>
      </div>
    </section>

    <section class="space-y-4 rounded-lg bg-neutral-900 p-6">
      <h2 class="font-semibold">Printer</h2>

      <label class="block space-y-1">
        <span class="text-sm text-neutral-400">Print agent URL</span>
        <div class="flex gap-3">
          <input
            v-model.trim="settingsStore.settings.agentUrl"
            type="url"
            class="min-w-0 flex-1 rounded bg-neutral-800 px-3 py-2"
          />
          <button
            type="button"
            class="rounded bg-neutral-700 px-4 py-2 disabled:opacity-40"
            :disabled="isTestingPrinter"
            @click="testPrinter"
          >
            {{ isTestingPrinter ? 'Testing…' : 'Test printer' }}
          </button>
        </div>
      </label>

      <template v-if="printerStatus">
        <p class="text-sm" :class="printerStatus.isReady ? 'text-green-400' : 'text-red-400'">
          {{ printerStatus.message }}
        </p>
        <p
          class="text-sm tabular-nums"
          :class="
            printerStatus.sheetsLeft !== null && printerStatus.sheetsLeft < LOW_SHEETS
              ? 'text-amber-400'
              : 'text-neutral-400'
          "
        >
          Sheets left: {{ printerStatus.sheetsLeft ?? 'unknown' }}
        </p>
      </template>

      <div class="flex gap-3">
        <button
          type="button"
          class="rounded bg-neutral-700 px-4 py-2 disabled:opacity-40"
          :disabled="powerAction !== null"
          @click="power('reboot')"
        >
          Restart kiosk
        </button>
        <button
          type="button"
          class="rounded bg-red-800 px-4 py-2 disabled:opacity-40"
          :disabled="powerAction !== null"
          @click="power('poweroff')"
        >
          Turn off kiosk
        </button>
      </div>
      <p v-if="powerError" class="text-sm text-red-400">{{ powerError }}</p>
    </section>

    <section class="grid grid-cols-3 gap-4 rounded-lg bg-neutral-900 p-6 text-center">
      <div>
        <p class="text-2xl font-semibold" :class="isOnline ? 'text-green-400' : 'text-red-400'">
          {{ isOnline ? 'Online' : 'Offline' }}
        </p>
        <p class="text-sm text-neutral-400">Connection</p>
      </div>
      <div>
        <p class="text-2xl font-semibold">{{ shortCodesStore.pool.length }}</p>
        <p class="text-sm text-neutral-400">QR codes in reserve</p>
      </div>
      <div>
        <p
          class="text-2xl font-semibold"
          :class="deviceStore.isStoragePersistent ? 'text-green-400' : 'text-amber-400'"
        >
          {{ deviceStore.isStoragePersistent ? 'Protected' : 'Not protected' }}
        </p>
        <p class="text-sm text-neutral-400">Storage</p>
      </div>
      <p v-if="!deviceStore.isStoragePersistent" class="col-span-3 text-sm text-amber-300/80">
        Chrome may clear the print history and pending uploads when the disk runs low. Install the
        kiosk app to keep them.
      </p>
    </section>

    <div
      v-if="uploadsStore.lastError"
      class="flex items-start justify-between gap-4 rounded-lg border border-red-500/40 bg-red-950/60 p-4"
    >
      <div class="space-y-1">
        <h3 class="font-semibold text-red-300">Uploads are failing</h3>
        <p class="text-red-100">{{ uploadsStore.lastError }}</p>
        <p class="text-sm text-red-300/80">{{ waitingSessions }} {{ nextRetryLabel }}</p>
      </div>

      <button
        type="button"
        class="shrink-0 rounded bg-red-700 px-4 py-2 font-semibold disabled:opacity-40"
        :disabled="isRetryingUploads"
        @click="retryUploads"
      >
        Retry now
      </button>
    </div>

    <p class="text-center text-sm text-neutral-500">Last updated {{ lastUpdatedAt }}</p>

    <div
      v-if="powerAction"
      class="fixed inset-0 z-50 flex items-center justify-center bg-neutral-950 text-2xl font-semibold"
    >
      {{ powerAction === 'poweroff' ? 'Shutting down…' : 'Restarting…' }}
    </div>
  </main>
</template>
