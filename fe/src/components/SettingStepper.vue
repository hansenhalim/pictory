<script setup lang="ts">
/**
 * A compact ‹ value › control for the operator's settings, stepping one notch per tap. Give it a
 * width that fits its longest value.
 */
defineProps<{
  /** Names the buttons for screen readers, e.g. "Next Shutter speed". */
  label: string
  value: string
  canStepBack: boolean
  canStepForward: boolean
  isDimmed?: boolean
}>()

defineEmits<{ back: []; forward: [] }>()
</script>

<template>
  <div
    class="flex shrink-0 items-stretch overflow-hidden rounded bg-neutral-800"
    :class="{ 'opacity-50': isDimmed }"
  >
    <button
      type="button"
      :aria-label="`Previous ${label}`"
      class="w-10 bg-neutral-700 text-lg disabled:text-neutral-500"
      :disabled="!canStepBack"
      @click="$emit('back')"
    >
      ‹
    </button>
    <p class="min-w-0 flex-1 truncate px-2 py-1.5 text-center text-sm tabular-nums">
      {{ value }}
    </p>
    <button
      type="button"
      :aria-label="`Next ${label}`"
      class="w-10 bg-neutral-700 text-lg disabled:text-neutral-500"
      :disabled="!canStepForward"
      @click="$emit('forward')"
    >
      ›
    </button>
  </div>
</template>
