<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { Play, Plus } from '@lucide/vue';
import { Button } from '@/components/ui/button';
import { Slider } from '@/components/ui/slider';
import { formatTrimTime, parseTrimTime } from '@/lib/trimTime.js';

const props = defineProps({
  src: { type: String, required: true },
  canAddSegment: { type: Boolean, default: false },
});

const emit = defineEmits(['add-segment']);

// Texte wie in den Feldern darunter; leer heißt Anfang bzw. Ende des Videos.
const start = defineModel('start', { type: String, default: '' });
const end = defineModel('end', { type: String, default: '' });

const STEP = 0.1;

const video = ref(null);
const duration = ref(null);
const isUnplayable = ref(false);
let stopAt = null;

watch(
  () => props.src,
  () => {
    duration.value = null;
    isUnplayable.value = false;
    stopAt = null;
  }
);

// Abgerundet, damit der rechte Regler das Ende genau erreicht.
const max = computed(() => Math.floor((duration.value ?? 0) * 10) / 10);

const range = computed(() => {
  const from = Math.min(parseTrimTime(start.value) ?? 0, max.value);
  const to = Math.min(parseTrimTime(end.value) ?? max.value, max.value);
  return [from, Math.max(from, to)];
});

const thumbProps = computed(() => [
  {
    'aria-label': 'Startzeitpunkt',
    'aria-valuetext': formatTrimTime(range.value[0]),
  },
  {
    'aria-label': 'Endzeitpunkt',
    'aria-valuetext': formatTrimTime(range.value[1]),
  },
]);

const onLoadedMetadata = () => {
  // Manche Aufnahmen nennen keine Länge, dann gibt es nur die Knöpfe.
  duration.value = Number.isFinite(video.value.duration)
    ? video.value.duration
    : null;
};

const seek = (seconds) => {
  stopAt = null;
  video.value.pause();
  video.value.currentTime = seconds;
};

const setStart = (seconds) => {
  start.value = seconds > 0 ? formatTrimTime(seconds) : '';
};

const setEnd = (seconds) => {
  end.value =
    duration.value === null || seconds < max.value
      ? formatTrimTime(seconds)
      : '';
};

const onSlide = ([from, to]) => {
  const [previousFrom, previousTo] = range.value;

  if (Math.abs(from - previousFrom) >= STEP / 2) {
    setStart(from);
    seek(from);
  }
  if (Math.abs(to - previousTo) >= STEP / 2) {
    setEnd(to);
    seek(to);
  }
};

// Ein Start hinter dem Ende (oder umgekehrt) hebt die andere Grenze auf.
const startHere = () => {
  const now = video.value.currentTime;
  const to = parseTrimTime(end.value);
  setStart(now);
  if (to !== null && to <= now) {
    end.value = '';
  }
};

const endHere = () => {
  const now = video.value.currentTime;
  const from = parseTrimTime(start.value);
  setEnd(now);
  if (from !== null && from >= now) {
    start.value = '';
  }
};

// Eine Nachkommastelle, sonst wird aus 0,1 + 0,2 eine lange Zahl.
const addSegment = () => {
  const [from, to] = range.value;
  emit('add-segment', {
    start: Number(from.toFixed(1)),
    duration: Number((to - from).toFixed(1)),
  });
};

const playSelection = async () => {
  seek(range.value[0]);
  stopAt = duration.value === null ? parseTrimTime(end.value) : range.value[1];
  try {
    await video.value.play();
  } catch {
    // Vom Browser oder durch erneutes Springen unterbrochen.
  }
};

const onTimeUpdate = () => {
  if (stopAt !== null && video.value.currentTime >= stopAt) {
    stopAt = null;
    video.value.pause();
  }
};

onBeforeUnmount(() => video.value?.pause());
</script>

<template>
  <p v-if="isUnplayable" class="text-muted-foreground text-sm" role="status">
    Dein Browser kann dieses Format nicht abspielen. Trag die Zeiten unten ein,
    konvertieren lässt es sich trotzdem.
  </p>
  <div v-else id="trim-preview" class="w-full space-y-3">
    <video
      ref="video"
      :src="src"
      class="bg-muted max-h-96 min-h-12 w-full rounded-lg object-contain"
      aria-label="Vorschau des Videos"
      controls
      playsinline
      preload="metadata"
      @loadedmetadata="onLoadedMetadata"
      @timeupdate="onTimeUpdate"
      @error="isUnplayable = true" />
    <Slider
      v-if="duration !== null"
      :model-value="range"
      :min="0"
      :max="max"
      :step="STEP"
      :min-steps-between-thumbs="1"
      :thumb-props="thumbProps"
      @update:model-value="onSlide" />
    <div
      class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
      <p
        v-if="duration !== null"
        id="trim-selection"
        class="text-sm tabular-nums">
        {{ formatTrimTime(range[0]) }} – {{ formatTrimTime(range[1]) }}
        <span class="text-muted-foreground">
          · Länge {{ formatTrimTime(range[1] - range[0]) }}
        </span>
      </p>
      <div class="flex flex-wrap gap-2">
        <Button type="button" variant="outline" size="sm" @click="startHere">
          Start hier
        </Button>
        <Button type="button" variant="outline" size="sm" @click="endHere">
          Ende hier
        </Button>
        <Button
          type="button"
          variant="outline"
          size="sm"
          @click="playSelection">
          <Play aria-hidden="true" />
          Auswahl abspielen
        </Button>
        <Button
          v-if="canAddSegment && duration !== null"
          type="button"
          variant="outline"
          size="sm"
          :disabled="range[1] - range[0] < STEP"
          @click="addSegment">
          <Plus aria-hidden="true" />
          Als Segment
        </Button>
      </div>
    </div>
  </div>
</template>
