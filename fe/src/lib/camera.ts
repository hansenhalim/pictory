import type { Config, Context, Module } from 'web-gphoto2/libapi'
import { canvasToBlob } from '@/lib/render'

/** Where photos come from: a webcam, or a DSLR driven over WebUSB. */
export interface Camera {
  /** Start the camera and return the live stream to preview. */
  start(): Promise<MediaStream>
  /** Take a photo as a JPEG. */
  capture(): Promise<Blob>
  /** Hold the live view on its last frame, e.g. while a photo is shown over it. */
  pause?(): void
  resume?(): void
  stop(): void
}

/**
 * DSLR and uploaded photos are scaled down to this on their longer side, the width the webcam
 * is asked for, which keeps them well under the backend's 10 MB limit per photo.
 */
const MAX_PHOTO_SIZE = 4096

function encodePhoto(image: CanvasImageSource, width: number, height: number): Promise<Blob> {
  const canvas = Object.assign(document.createElement('canvas'), { width, height })
  const context = canvas.getContext('2d')!

  context.imageSmoothingQuality = 'high'
  context.drawImage(image, 0, 0, width, height)

  return canvasToBlob(canvas, 'image/jpeg', 0.92)
}

/** Encode a photo no larger than `MAX_PHOTO_SIZE`, and let go of the bitmap. */
async function encodeScaledPhoto(image: ImageBitmap): Promise<Blob> {
  const scale = Math.min(1, MAX_PHOTO_SIZE / Math.max(image.width, image.height))

  try {
    return await encodePhoto(
      image,
      Math.round(image.width * scale),
      Math.round(image.height * scale),
    )
  } finally {
    image.close()
  }
}

function wait(milliseconds: number) {
  return new Promise((resolve) => setTimeout(resolve, milliseconds))
}

export interface WebcamOptions {
  /** An id from `listCameras()`, or empty for the default camera. */
  deviceId: string
}

export class WebcamCamera implements Camera {
  private stream: MediaStream | null = null
  private readonly video = Object.assign(document.createElement('video'), {
    muted: true,
    playsInline: true,
  })

  constructor(private readonly options: WebcamOptions) {}

  async start(): Promise<MediaStream> {
    this.stream = await this.open(this.options.deviceId).catch((error: unknown) => {
      if (this.options.deviceId && error instanceof DOMException) {
        return this.open('')
      }

      throw error
    })

    this.video.srcObject = this.stream
    await this.video.play()

    return this.stream
  }

  async capture(): Promise<Blob> {
    const { videoWidth: width, videoHeight: height } = this.video

    return encodePhoto(this.video, width, height)
  }

  stop() {
    this.stream?.getTracks().forEach((track) => track.stop())
    this.stream = null
    this.video.srcObject = null
  }

  /** Ask for the camera's highest resolution; the browser settles on the closest it supports. */
  private open(deviceId: string): Promise<MediaStream> {
    return navigator.mediaDevices.getUserMedia({
      audio: false,
      video: {
        ...(deviceId ? { deviceId: { exact: deviceId } } : {}),
        width: { ideal: 4096 },
        height: { ideal: 2160 },
      },
    })
  }
}

/** List the connected cameras. Asks for camera permission first, since labels are hidden until then. */
export async function listCameras(): Promise<MediaDeviceInfo[]> {
  const probe = await navigator.mediaDevices.getUserMedia({ video: true })
  probe.getTracks().forEach((track) => track.stop())

  const devices = await navigator.mediaDevices.enumerateDevices()

  return devices.filter((device) => device.kind === 'videoinput')
}

/** The USB interface class and subclass of cameras speaking PTP, as web-gphoto2 asks for. */
const PTP_CAMERA_FILTER = { classCode: 6, subclassCode: 1 }

/**
 * A connection to the DSLR through its own instance of web-gphoto2's WebAssembly module,
 * used directly instead of through web-gphoto2's wrapper, which shares one instance. gPhoto2
 * cannot connect twice in one instance, and an instance that crashed (now and then it fails
 * with "memory access out of bounds") stays broken, so every connection gets a fresh one.
 */
class DslrConnection {
  isClosed = false
  private hasViewfinderSetting = true
  private queue: Promise<unknown> = Promise.resolve()
  private readonly listeners = new AbortController()

  private constructor(
    private readonly module: Module,
    private readonly context: Context,
  ) {
    navigator.usb.addEventListener('disconnect', () => this.close(), {
      signal: this.listeners.signal,
    })
  }

  static async open(): Promise<DslrConnection> {
    const { default: initModule } = await import('web-gphoto2/libapi')
    const module = await initModule()

    try {
      return new DslrConnection(module, await new module.Context())
    } catch (error) {
      terminateThreads(module)
      throw error
    }
  }

  /** gPhoto2 handles one call at a time, so calls wait for the ones before them. */
  run<T>(operation: (context: Context) => Promise<T>): Promise<T> {
    if (this.isClosed) {
      return Promise.reject(new Error('The camera was disconnected.'))
    }

    const result = this.queue.then(() => operation(this.context))

    // gPhoto2 reports its own failures as plain errors. Anything else, like a WebAssembly
    // RuntimeError, means the instance crashed.
    this.queue = result.catch((error: unknown) => {
      if (error?.constructor !== Error) {
        this.close()
      }
    })

    return result
  }

  /**
   * Switch the camera's own live view off, so it does not stay on between shoots. Only some
   * gPhoto2 drivers, e.g. Canon's and Nikon's, have a setting for it. The next live view frame
   * switches it back on.
   */
  turnOffViewfinder(): Promise<void> {
    if (!this.hasViewfinderSetting) {
      return Promise.resolve()
    }

    return this.run(async (context) => {
      const viewfinder = findConfig(await context.configToJS(), 'viewfinder')

      // Reading the whole config is slow, so a camera without the setting is not asked again.
      if (viewfinder?.type !== 'toggle' || viewfinder.readonly) {
        this.hasViewfinderSetting = false
        return
      }

      if (viewfinder.value) {
        await context.setConfigValue('viewfinder', false)
      }
    })
  }

  /** Throw the instance away. Calling into it could crash again, so it is not shut down cleanly. */
  close() {
    if (!this.isClosed) {
      this.isClosed = true
      this.listeners.abort()
      terminateThreads(this.module)
    }
  }
}

function findConfig(config: Config, name: string): Config | undefined {
  if (config.name === name) {
    return config
  }

  if (config.type === 'window' || config.type === 'section') {
    for (const child of Object.values(config.children)) {
      const found = findConfig(child, name)

      if (found) {
        return found
      }
    }
  }
}

function terminateThreads(module: Module) {
  const { PThread } = module as unknown as {
    PThread: { runningWorkers: Worker[]; unusedWorkers: Worker[] }
  }
  const workers = [...PThread.runningWorkers, ...PThread.unusedWorkers]

  workers.forEach((worker) => worker.terminate())
}

let dslrConnection: Promise<DslrConnection | null> = Promise.resolve(null)

/** The open connection to the DSLR, or a new one when there is none or it was closed. */
function connectDslr(): Promise<DslrConnection> {
  const connection = dslrConnection.then(
    (current) => (current && !current.isClosed ? current : openDslr()),
    () => openDslr(),
  )

  dslrConnection = connection

  return connection
}

async function openDslr(): Promise<DslrConnection> {
  if (!('usb' in navigator)) {
    throw new Error('This browser cannot use USB devices.')
  }

  // web-gphoto2 shares memory with its worker threads, which needs cross-origin isolation.
  if (!crossOriginIsolated) {
    throw new Error(
      'The page is not cross-origin isolated. Serve /kiosk/ with the Cross-Origin-Opener-Policy and Cross-Origin-Embedder-Policy headers.',
    )
  }

  const devices = await navigator.usb.getDevices()

  if (devices.length === 0) {
    throw new Error('No allowed camera is connected. Turn it on, or choose it in the settings.')
  }

  // Let go of the camera the way a reload would, in case a crashed instance still holds it.
  await Promise.all(devices.filter((device) => device.opened).map((device) => device.close()))

  return DslrConnection.open()
}

/**
 * A DSLR or mirrorless camera on USB, driven by gPhoto2 compiled to WebAssembly. Its live
 * view comes as separate JPEG frames, painted onto a canvas so it streams like a webcam.
 */
export class DslrCamera implements Camera {
  private readonly canvas = document.createElement('canvas')
  private readonly context = this.canvas.getContext('2d')!
  private stream: MediaStream | null = null
  private isStarted = false
  private isStopped = false
  private isPaused = false
  /** Wakes the paused live view loop. */
  private wake: (() => void) | null = null

  async start(): Promise<MediaStream> {
    this.isStarted = true

    // The first frame sizes the canvas, and fails early on cameras without live view.
    await this.showPreviewFrame()
    void this.preview()

    this.stream = this.canvas.captureStream()

    return this.stream
  }

  async capture(): Promise<Blob> {
    // Events left from the last shot can point to the file it already took and deleted, so the
    // next capture fails with "PTP Invalid Object Handle". They are cleared before each shot.
    const file = await this.call(async (camera) => {
      await camera.consumeEvents()
      return camera.captureImageAsFile()
    })
    const image = await createImageBitmap(file).catch(() => {
      throw new Error(
        `The camera sent ${file.name}, which is not a JPEG. Set it to shoot JPEG only.`,
      )
    })

    return encodeScaledPhoto(image)
  }

  /** Stops pulling live view frames over USB until `resume()`. The stream keeps the last frame. */
  pause() {
    this.isPaused = true
  }

  resume() {
    this.isPaused = false
    this.wake?.()
  }

  /** The camera's ISO, shutter speed and white balance, leaving out any it does not offer. */
  async exposureSettings(): Promise<ExposureSetting[]> {
    const config = await this.call((camera) => camera.configToJS())

    return exposureSettingsIn(config)
  }

  /** Change one exposure setting, then read them back, since the camera may land elsewhere. */
  async setExposureSetting(name: ExposureSettingName, value: string): Promise<ExposureSetting[]> {
    await this.call((camera) => camera.setConfigValue(name, value))

    return this.exposureSettings()
  }

  /** Stops the live view, leaving the camera connected for the next shoot. */
  stop() {
    this.isStopped = true
    this.wake?.()
    this.stream?.getTracks().forEach((track) => track.stop())
    this.stream = null

    if (this.isStarted) {
      // Queued after any frame still being taken. A camera that is gone has nothing to turn off.
      void dslrConnection
        .then((connection) => (connection?.isClosed ? undefined : connection?.turnOffViewfinder()))
        .catch((error: unknown) => console.error(error))
    }
  }

  /** Each call reconnects if the connection was closed, so a crash costs one frame or photo. */
  private async call<T>(operation: (context: Context) => Promise<T>): Promise<T> {
    if (!this.isStarted || this.isStopped) {
      throw new Error('The camera is not started.')
    }

    return (await connectDslr()).run(operation)
  }

  /** Paint live view frames until stopped. A frame fails now and then, e.g. while the camera is busy. */
  private async preview() {
    while (!this.isStopped) {
      if (this.isPaused) {
        await new Promise<void>((resolve) => (this.wake = resolve))
        this.wake = null
        continue
      }

      try {
        await this.showPreviewFrame()
      } catch (error) {
        if (!this.isStopped) {
          console.error(error)
          await wait(1000)
        }
      }
    }
  }

  private async showPreviewFrame() {
    const frame = await createImageBitmap(
      await this.call((camera) => camera.capturePreviewAsBlob()),
    )

    if (this.canvas.width !== frame.width || this.canvas.height !== frame.height) {
      Object.assign(this.canvas, { width: frame.width, height: frame.height })
    }

    this.context.drawImage(frame, 0, 0)
    frame.close()
  }
}

/** gPhoto2's names for the exposure settings the kiosk lets the operator change. */
export type ExposureSettingName = 'iso' | 'shutterspeed' | 'whitebalance'

export interface ExposureSetting {
  name: ExposureSettingName
  label: string
  value: string
  /** In the camera's order, which runs from one end of the dial to the other. */
  choices: string[]
  /** Set by the mode dial, e.g. shutter speed outside M and S. */
  isReadonly: boolean
}

const exposureLabels: Record<ExposureSettingName, string> = {
  iso: 'ISO',
  shutterspeed: 'Shutter speed',
  whitebalance: 'White balance',
}

function exposureSettingsIn(config: Config): ExposureSetting[] {
  const found = new Map<string, Config>()

  function collect(node: Config) {
    if (node.type === 'window' || node.type === 'section') {
      Object.values(node.children).forEach(collect)
    } else if (!found.has(node.name)) {
      found.set(node.name, node)
    }
  }

  collect(config)

  return (Object.keys(exposureLabels) as ExposureSettingName[]).flatMap((name) => {
    const node = found.get(name)

    if (!node || (node.type !== 'menu' && node.type !== 'radio')) {
      return []
    }

    // A bulb exposure lasts until it is told to end, which would hang the capture.
    const choices = node.choices.filter((choice) => choice === node.value || !/bulb/i.test(choice))

    return [
      {
        name,
        label: exposureLabels[name],
        value: node.value,
        choices,
        isReadonly: node.readonly,
      },
    ]
  })
}

/** Show Chrome's list of USB cameras, so the operator can allow the kiosk to use one. Needs a tap. */
export async function chooseDslr(): Promise<void> {
  await navigator.usb.requestDevice({ filters: [PTP_CAMERA_FILTER] })
}

/** The names of the USB cameras the operator has allowed the kiosk to use. */
export async function listDslrs(): Promise<string[]> {
  if (!('usb' in navigator)) {
    return []
  }

  const devices = await navigator.usb.getDevices()

  return devices.map((device) => device.productName || 'Unnamed camera')
}

/** A photo file the browser cannot decode, e.g. HEIC outside Safari. */
export class UnsupportedPhotoError extends Error {}

/**
 * Let the operator pick a photo file in place of shooting one, e.g. a roaming photographer's
 * shot, as a JPEG like the cameras take. Must be called from a tap, or the picker is blocked.
 *
 * @returns The photo, or null when the picker was closed without choosing one.
 */
export function pickPhoto(): Promise<Blob | null> {
  const input = Object.assign(document.createElement('input'), {
    type: 'file',
    accept: 'image/*',
  })

  const file = new Promise<File | null>((resolve) => {
    input.addEventListener('change', () => resolve(input.files?.[0] ?? null))
    input.addEventListener('cancel', () => resolve(null))
  })

  input.click()

  return file.then(async (chosen) => {
    if (!chosen) {
      return null
    }

    // Decoding applies the photo's EXIF orientation, so portraits stay upright.
    const image = await createImageBitmap(chosen).catch(() => {
      throw new UnsupportedPhotoError(`${chosen.name} is not a photo this browser can read.`)
    })

    return encodeScaledPhoto(image)
  })
}
