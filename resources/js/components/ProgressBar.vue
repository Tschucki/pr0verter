<script setup>
import { computed } from 'vue';
import { cn } from '@/lib/utils.js';

const props = defineProps({
  // 0–100, null für „läuft, Dauer unbekannt“.
  value: {
    type: Number,
    default: null,
  },
  label: {
    type: String,
    required: true,
  },
  // Vorlesetext statt der bloßen Zahl, z. B. „45 %, noch 0:10“.
  valueText: {
    type: String,
    default: null,
  },
  class: {
    type: String,
    default: '',
  },
});

const indeterminate = computed(() => props.value === null);
const width = computed(() =>
  indeterminate.value ? '33%' : `${Math.min(100, Math.max(0, props.value))}%`
);
</script>

<template>
  <div
    role="progressbar"
    :aria-label="label"
    aria-valuemin="0"
    aria-valuemax="100"
    :aria-valuenow="indeterminate ? undefined : Math.floor(value)"
    :aria-valuetext="valueText ?? undefined"
    :aria-busy="indeterminate ? 'true' : undefined"
    :class="
      cn(
        'bg-muted relative h-2 w-full overflow-hidden rounded-full',
        props.class
      )
    ">
    <div
      :class="
        cn(
          'bg-primary h-full rounded-full transition-[width] duration-700 ease-out',
          indeterminate && 'animate-pulse'
        )
      "
      :style="{ width }" />
  </div>
</template>
