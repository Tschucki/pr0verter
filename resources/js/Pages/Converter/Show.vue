<script setup>
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { Switch } from '@/components/ui/switch';
import {
  Select,
  SelectContent,
  SelectItem,
  SelectTrigger,
  SelectValue,
} from '@/components/ui/select';
import {
  NumberField,
  NumberFieldContent,
  NumberFieldDecrement,
  NumberFieldIncrement,
  NumberFieldInput,
} from '@/components/ui/number-field';
import {
  FileVideo,
  Loader2,
  Plus,
  RotateCcw,
  Trash2,
  Upload,
} from '@lucide/vue';
import { Card } from '@/components/ui/card';
import { useForm } from 'vee-validate';
import { Head, useForm as useInertiaForm } from '@inertiajs/vue3';
import { toTypedSchema } from '@/lib/zodTypedSchema.js';
import * as z from 'zod';

import {
  FormControl,
  FormDescription,
  FormField,
  FormItem,
  FormLabel,
  FormMessage,
} from '@/components/ui/form';
import { Label } from '@/components/ui/label/index.js';
import { Button } from '@/components/ui/button/index.js';
import { useDropZone } from '@vueuse/core';
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { Input } from '@/components/ui/input/index.js';
import { toast } from 'vue-sonner';
import TrimPreview from '@/components/TrimPreview.vue';
import { parseTrimTime } from '@/lib/trimTime.js';
import { useLinkPreview } from '@/lib/useLinkPreview.js';

const props = defineProps({
  playbackSpeed: {
    type: Object,
    default: () => ({ maxDuration: 600, min: 0.5, max: 4 }),
  },
});

const maxDurationLabel = computed(() => {
  const minutes = props.playbackSpeed.maxDuration / 60;
  return Number.isInteger(minutes)
    ? `${minutes} Minuten`
    : `${props.playbackSpeed.maxDuration} Sekunden`;
});

const formatDuration = (seconds) => {
  const minutes = Math.floor(seconds / 60);
  const rest = String(seconds % 60).padStart(2, '0');
  return `${minutes}:${rest}`;
};

const formatFactor = (factor) =>
  factor.toLocaleString('de-DE', { maximumFractionDigits: 2 });

// Eine Einstellung je Zeile: Text links, Bedienelement rechts (mobil darunter).
const row =
  'flex w-full flex-col items-start justify-between gap-4 px-5 py-4 sm:px-6 lg:flex-row lg:items-center';
const rowText = 'max-w-prose space-y-1';
const control = 'flex w-full flex-row items-center gap-x-2 lg:w-auto';

const dropZoneRef = ref();

const onDrop = (inputFile) => {
  if (inputFile.length === 0) {
    return;
  }

  form.setValues({
    file: inputFile[0],
  });
};

const sizeOfFile = (file) => {
  return file.size / 1024 / 1024;
};

const { isOverDropZone } = useDropZone(dropZoneRef, {
  onDrop,
  multiple: false,
  preventDefaultForUnhandled: false,
});

const formSchema = toTypedSchema(
  z.object({
    file: z.any().optional(),
    url: z.url('Keine valide URL').nullish().default(null),
    audio: z.boolean().default(true),
    audioQuality: z
      .number()
      .min(0.01)
      .max(1.0, 'Die Zahl muss zwischen 1 und 100 liegen.')
      .nonnegative()
      .default(1.0),
    trimStart: z.string().nullish(),
    trimEnd: z.string().nullish(),
    segments: z.array(z.any()).optional(), // Zod Form sucks
    maxSize: z.number().min(1).max(2000).default(2000),
    encodingMode: z.enum(['fast', 'best']).default('fast'),
    speedMode: z.enum(['none', 'fit', 'manual']).default('none'),
    targetDuration: z
      .string()
      .regex(
        /^\s*\d+([:.,]\d{1,2}){0,2}\s*$/,
        'Angabe in Sekunden oder als M:SS, z. B. 5:00'
      )
      .default(formatDuration(props.playbackSpeed.maxDuration)),
    playbackSpeed: z
      .number()
      .min(
        props.playbackSpeed.min,
        `Mindestens ${formatFactor(props.playbackSpeed.min)}-fach`
      )
      .max(
        props.playbackSpeed.max,
        `Höchstens ${formatFactor(props.playbackSpeed.max)}-fach`
      )
      .default(1.0),
    autoCrop: z.boolean().default(false),
    watermark: z.boolean().default(false),
    audio_only: z.boolean().default(false),
    rawDownload: z.boolean().default(false),
    subtitleMode: z.enum(['none', 'soft', 'burn']).default('none'),
  })
);

const form = useForm({
  validationSchema: formSchema,
  name: 'converterSettings',
  validateOnMount: true,
});

const inertiaForm = useInertiaForm({
  file: null,
  url: null,
  audio: null,
  audioQuality: null,
  trimStart: null,
  trimEnd: null,
  segments: [],
  maxSize: null,
  encodingMode: 'fast',
  speedMode: 'none',
  playbackSpeed: null,
  targetDuration: null,
  autoCrop: null,
  watermark: null,
  audio_only: false,
  rawDownload: false,
  subtitleMode: 'none',
});

// Segmente ersetzen Start und Ende, bei „Nur Audio“ gibt es keine Segmente.
const usesSegments = computed(
  () => inertiaForm.segments.length > 0 && form.values.audio_only === false
);

const filePreviewSrc = ref(null);
const releaseFilePreview = () => {
  if (filePreviewSrc.value) {
    URL.revokeObjectURL(filePreviewSrc.value);
    filePreviewSrc.value = null;
  }
};
watch(
  () => form.values.file,
  (file) => {
    releaseFilePreview();
    if (file instanceof File) {
      filePreviewSrc.value = URL.createObjectURL(file);
    }
  }
);
onBeforeUnmount(releaseFilePreview);

const linkPreview = useLinkPreview();
const {
  status: linkPreviewStatus,
  message: linkPreviewMessage,
  src: linkPreviewSrc,
} = linkPreview;
watch(() => form.values.url, linkPreview.reset);

const hasUsableUrl = computed(
  () => z.url().safeParse(form.values.url).success === true
);
// Die Datei hat Vorrang, wie beim Konvertieren.
const previewSrc = computed(() => filePreviewSrc.value ?? linkPreviewSrc.value);

const trimErrors = (values) => {
  if (values.rawDownload || usesSegments.value) {
    return {};
  }

  const errors = {};
  const start = values.trimStart ? parseTrimTime(values.trimStart) : 0;
  const end = values.trimEnd ? parseTrimTime(values.trimEnd) : Infinity;

  if (start === null) {
    errors.trimStart = 'Angabe in Sekunden oder als M:SS, z. B. 1:51';
  }
  if (end === null) {
    errors.trimEnd = 'Angabe in Sekunden oder als M:SS, z. B. 1:51';
  } else if (start !== null && end <= start) {
    errors.trimEnd = 'Der Endzeitpunkt muss nach dem Startzeitpunkt liegen.';
  }

  return errors;
};

const onSubmit = form.handleSubmit(async (values) => {
  if (inertiaForm.processing) {
    return;
  }

  const invalidTimes = trimErrors(values);
  if (Object.keys(invalidTimes).length > 0) {
    form.setErrors(invalidTimes);
    toast.error('Start oder Ende stimmt nicht', {
      description: Object.values(invalidTimes)[0],
    });
    return;
  }

  inertiaForm.file = values.file;
  inertiaForm.url = values.url;
  inertiaForm.rawDownload = values.rawDownload;

  if (values.rawDownload) {
    // Rohdatei: keine Mediaoperations, keine Größenbegrenzung.
    inertiaForm.audio = true;
    inertiaForm.audioQuality = 1.0;
    inertiaForm.trimStart = null;
    inertiaForm.trimEnd = null;
    inertiaForm.maxSize = null;
    inertiaForm.autoCrop = false;
    inertiaForm.watermark = false;
    inertiaForm.audio_only = false;
    inertiaForm.subtitleMode = 'none';
    inertiaForm.segments = [];
    inertiaForm.encodingMode = 'fast';
    inertiaForm.speedMode = 'none';
    inertiaForm.playbackSpeed = null;
    inertiaForm.targetDuration = null;
  } else {
    inertiaForm.audio = values.audio;
    inertiaForm.audioQuality = values.audioQuality;
    // Ausgeblendete Zeiten nicht mitschicken: Der Server würde sie prüfen.
    inertiaForm.trimStart = usesSegments.value ? null : values.trimStart;
    inertiaForm.trimEnd = usesSegments.value ? null : values.trimEnd;
    inertiaForm.maxSize = values.maxSize;
    inertiaForm.autoCrop = values.autoCrop;
    inertiaForm.watermark = values.watermark;
    inertiaForm.audio_only = values.audio_only;
    inertiaForm.subtitleMode = values.subtitleMode;
    inertiaForm.encodingMode = values.encodingMode;
    inertiaForm.speedMode = values.audio_only ? 'none' : values.speedMode;
    inertiaForm.playbackSpeed =
      inertiaForm.speedMode === 'manual' ? values.playbackSpeed : null;
    inertiaForm.targetDuration =
      inertiaForm.speedMode === 'fit' ? values.targetDuration : null;
  }

  if (!values.file && !values.url) {
    form.setErrors({
      file: 'Bitte wähle eine Datei aus oder gib eine URL ein',
      url: 'Bitte wähle eine Datei aus oder gib eine URL ein',
    });
    toast.error('Fehlende Datei', {
      description: 'Lade eine Datei hoch oder gib eine URL ein',
    });

    return;
  }

  let submitPromise = () =>
    new Promise((resolve, reject) => {
      // eslint-disable-next-line no-undef
      inertiaForm.post(route('converter.start'), {
        preserverState: true,
        preserveScroll: true,
        onSuccess: (data) => {
          resolve(data);
        },
        onError: (error) => {
          form.setErrors(error);
          reject(error);
        },
      });
    });

  toast.promise(submitPromise, {
    loading: computed(() => {
      if (inertiaForm.file && inertiaForm.processing) {
        return (
          'Datei wird hochgeladen (' +
          inertiaForm.progress?.percentage +
          '%) und Konvertierung gestartet'
        );
      }
      return 'Konvertierung wird gestartet';
    }),
    success: 'Konvertierung erfolgreich gestartet',
    error: 'Fehler beim Starten der Konvertierung',
  });
});

const resetAudioQuality = () => {
  form.setValues({
    audioQuality: 1.0,
  });
};

const resetPlaybackSpeed = () => {
  form.setValues({
    playbackSpeed: 1.0,
  });
};

const removeFile = () => {
  form.resetField('file');
};
</script>

<template>
  <Head>
    <title>Pr0verter - Converter für das pr0gramm</title>
    <meta
      name="description"
      content="Der pr0verter ist ein Converter für das pr0gramm. Hier kannst Videos konvertieren." />
  </Head>
  <form class="grid w-full items-start gap-6" @submit.prevent="onSubmit">
    <div class="space-y-2">
      <h1
        class="text-3xl font-semibold tracking-tight text-balance md:text-4xl">
        Video konvertieren
      </h1>
      <p class="text-muted-foreground text-base text-pretty">
        Link einfügen oder Datei hochladen, Einstellungen wählen, fertig. Das
        Ergebnis passt direkt aufs pr0gramm.
      </p>
    </div>

    <Card class="gap-0 py-0">
      <div class="border-b px-5 py-4 sm:px-6">
        <h2 class="text-base font-semibold tracking-tight">Quelle</h2>
        <p class="text-muted-foreground mt-1 text-sm">Woher kommt das Video?</p>
      </div>
      <Tabs class="w-full gap-4 p-5 sm:p-6" default-value="download">
        <TabsList class="w-full">
          <TabsTrigger class="download-tab-trigger" value="download">
            Link
          </TabsTrigger>
          <TabsTrigger value="upload">Datei hochladen</TabsTrigger>
        </TabsList>
        <TabsContent value="download">
          <FormField v-slot="{ value, handleChange }" name="url">
            <div class="space-y-2">
              <Label for="url">URL</Label>
              <Input
                id="url"
                name="url"
                inputmode="url"
                autocomplete="url"
                placeholder="https://…"
                :model-value="value"
                class="w-full"
                @update:model-value="handleChange" />
              <p class="text-muted-foreground text-sm">
                Kann alles sein. YouTube, einfache Datei oder sonst was.
              </p>
            </div>
            <FormMessage class="mt-2" />
          </FormField>
        </TabsContent>
        <TabsContent value="upload">
          <FormField v-slot="{ handleChange, handleBlur }" name="file">
            <FormItem
              ref="dropZoneRef"
              :class="{
                'border-primary bg-primary/5': isOverDropZone,
                'border-dashed': !form.values.file,
              }"
              class="has-[input:focus-visible]:ring-ring hover:bg-muted/30 relative flex min-h-56 items-center justify-center rounded-xl border-2 transition-colors has-[input:focus-visible]:ring-3">
              <label
                :class="{
                  'absolute inset-0': !form.values.file,
                  hidden: form.values.file,
                }"
                class="h-full w-full cursor-pointer rounded-xl"
                for="file-input"></label>
              <div
                v-show="!form.values.file"
                class="pointer-events-none mx-auto flex max-w-[420px] flex-col items-center justify-center px-4 py-8 text-center">
                <div
                  class="bg-muted text-muted-foreground flex size-12 items-center justify-center rounded-full">
                  <Upload class="size-5" aria-hidden="true" />
                </div>
                <h3 class="mt-4 text-base font-semibold">
                  {{
                    isOverDropZone
                      ? 'Lass die Maus los'
                      : 'Datei hierher ziehen oder auswählen'
                  }}
                </h3>
                <p class="text-muted-foreground mt-1 text-sm">
                  Der Upload beginnt erst beim Starten der Konvertierung.
                </p>
              </div>
              <div
                v-if="form.values.file"
                class="flex w-full items-center gap-4 self-stretch p-4">
                <div
                  class="bg-primary/10 text-primary flex size-12 shrink-0 items-center justify-center rounded-lg">
                  <FileVideo class="size-6" aria-hidden="true" />
                </div>
                <div class="min-w-0 flex-1 space-y-0.5">
                  <FormLabel class="sr-only">Datei für den Upload</FormLabel>
                  <p class="truncate text-sm font-medium">
                    {{ form.values.file.name }}
                  </p>
                  <FormDescription>
                    {{ sizeOfFile(form.values.file).toFixed(2) }} MB · wird beim
                    Starten hochgeladen
                  </FormDescription>
                  <FormMessage />
                </div>
                <Button
                  type="button"
                  variant="ghost"
                  size="icon"
                  class="text-muted-foreground hover:text-foreground"
                  aria-label="Datei entfernen"
                  @click="removeFile">
                  <Trash2 aria-hidden="true" />
                </Button>
              </div>
              <FormControl>
                <Input
                  id="file-input"
                  accept="video/*"
                  class="sr-only"
                  type="file"
                  @blur="handleBlur"
                  @change="handleChange" />
              </FormControl>
            </FormItem>
            <FormMessage class="mt-2" />
          </FormField>
        </TabsContent>
      </Tabs>
    </Card>

    <Card class="gap-0 py-0">
      <div class="border-b px-5 py-4 sm:px-6">
        <h2 class="text-base font-semibold tracking-tight">Ausgabe</h2>
        <p class="text-muted-foreground mt-1 text-sm">
          Format, Ton und Dateigröße.
        </p>
      </div>
      <div>
        <FormField v-slot="{ value, handleChange }" name="rawDownload">
          <label class="block cursor-pointer" for="rawDownload">
            <FormItem :class="row">
              <div :class="rowText">
                <FormLabel>Rohdatei herunterladen</FormLabel>
                <FormDescription>
                  Lädt die Datei unverändert herunter. Keine Konvertierung,
                  keine pr0gramm-Anpassungen und keine Größenbegrenzung. Alle
                  weiteren Einstellungen entfallen.
                </FormDescription>
                <FormMessage />
              </div>
              <FormControl>
                <Switch
                  id="rawDownload"
                  :model-value="value"
                  @update:model-value="handleChange" />
              </FormControl>
            </FormItem>
          </label>
        </FormField>
        <div
          v-show="form.values.rawDownload === false"
          class="divide-y border-t">
          <FormField v-slot="{ value, handleChange }" name="audio_only">
            <label class="block cursor-pointer" for="audio_only">
              <FormItem :class="row">
                <div :class="rowText">
                  <FormLabel>Nur Audio</FormLabel>
                  <FormDescription>
                    Lädt nur die Audiospur als MP3-Datei herunter. Ideal für
                    Musik oder Podcasts ohne unnötige Videodaten.
                  </FormDescription>
                  <FormMessage />
                </div>
                <FormControl>
                  <Switch
                    id="audio_only"
                    :model-value="value"
                    @update:model-value="handleChange" />
                </FormControl>
              </FormItem>
            </label>
          </FormField>
          <FormField
            v-if="form.values.audio_only === false"
            v-slot="{ value, handleChange }"
            name="audio">
            <label class="block cursor-pointer" for="audio">
              <FormItem :class="row">
                <div :class="rowText">
                  <FormLabel>Audio</FormLabel>
                  <FormDescription> Audiospur beibehalten. </FormDescription>
                  <FormMessage />
                </div>
                <FormControl>
                  <Switch
                    id="audio"
                    :model-value="value"
                    @update:model-value="handleChange" />
                </FormControl>
              </FormItem>
            </label>
          </FormField>
          <FormField
            v-if="
              form.values.audio === true && form.values.audio_only === false
            "
            v-slot="{ value, handleChange }"
            name="audioQuality">
            <label class="block" for="audioQuality">
              <FormItem :class="row">
                <div :class="rowText">
                  <FormLabel>Audioqualität</FormLabel>
                  <FormDescription> Qualität der Audiospur. </FormDescription>
                  <FormMessage />
                </div>
                <FormControl>
                  <div :class="control">
                    <Button
                      type="button"
                      variant="ghost"
                      size="icon"
                      class="text-muted-foreground hover:text-foreground"
                      aria-label="Audioqualität auf 100 % zurücksetzen"
                      @click="resetAudioQuality">
                      <RotateCcw aria-hidden="true" />
                    </Button>
                    <NumberField
                      id="audioQuality"
                      class="w-full lg:w-40"
                      :default-value="1.0"
                      :format-options="{
                        style: 'percent',
                      }"
                      :max="1.0"
                      :min="0.01"
                      :model-value="value"
                      :step="0.01"
                      @update:model-value="handleChange">
                      <NumberFieldContent>
                        <NumberFieldDecrement />
                        <NumberFieldInput />
                        <NumberFieldIncrement />
                      </NumberFieldContent>
                    </NumberField>
                  </div>
                </FormControl>
              </FormItem>
            </label>
          </FormField>
          <FormField
            v-if="form.values.audio_only === false"
            v-slot="{ value, handleChange }"
            name="encodingMode">
            <label class="block" for="encodingMode">
              <FormItem :class="row">
                <div :class="rowText">
                  <FormLabel>Modus</FormLabel>
                  <FormDescription>
                    „Schnell“ reicht fast immer. „Beste Qualität“ dauert länger
                    und macht größere Dateien.
                  </FormDescription>
                  <FormMessage />
                </div>
                <FormControl>
                  <div :class="control">
                    <Select
                      :model-value="value"
                      @update:model-value="handleChange">
                      <SelectTrigger id="encodingMode" class="w-full lg:w-52">
                        <SelectValue placeholder="Schnell" />
                      </SelectTrigger>
                      <SelectContent>
                        <SelectItem value="fast">Schnell</SelectItem>
                        <SelectItem value="best">Beste Qualität</SelectItem>
                      </SelectContent>
                    </Select>
                  </div>
                </FormControl>
              </FormItem>
            </label>
          </FormField>
          <FormField
            v-if="form.values.audio_only === false"
            v-slot="{ value, handleChange }"
            name="maxSize">
            <label class="block" for="maxSize">
              <FormItem :class="row">
                <div :class="rowText">
                  <FormLabel>Maximale Dateigröße</FormLabel>
                  <FormDescription>
                    Wie viel MB soll die Datei höchstens haben?
                  </FormDescription>
                  <FormMessage />
                </div>
                <FormControl>
                  <div :class="control">
                    <NumberField
                      id="maxSize"
                      class="w-full lg:w-40"
                      :default-value="2000"
                      :max="2000"
                      :model-value="value"
                      :step="1"
                      locale="de-DE"
                      @update:model-value="handleChange">
                      <NumberFieldContent>
                        <NumberFieldInput />
                      </NumberFieldContent>
                    </NumberField>
                    <span class="text-muted-foreground text-sm">MB</span>
                  </div>
                </FormControl>
              </FormItem>
            </label>
          </FormField>
        </div>
      </div>
    </Card>

    <Card
      v-show="
        form.values.rawDownload === false && form.values.audio_only === false
      "
      class="gap-0 py-0">
      <div class="border-b px-5 py-4 sm:px-6">
        <h2 class="text-base font-semibold tracking-tight">Bild</h2>
        <p class="text-muted-foreground mt-1 text-sm">
          Zuschnitt, Wasserzeichen und Untertitel.
        </p>
      </div>
      <div class="divide-y">
        <FormField
          v-if="form.values.audio_only === false"
          v-slot="{ value, handleChange }"
          name="autoCrop">
          <label class="block cursor-pointer" for="autoCrop">
            <FormItem :class="row">
              <div :class="rowText">
                <FormLabel>Automatisch zuschneiden</FormLabel>
                <FormDescription>
                  Cropt deinen Unrat automatisch. Nutzt Bewegungsvektoren des
                  Decoders, um den Videobereich zu erkennen. Dauert etwas länger
                  und ist nicht immer perfekt.
                </FormDescription>
                <FormMessage />
              </div>
              <FormControl>
                <Switch
                  id="autoCrop"
                  :model-value="value"
                  @update:model-value="handleChange" />
              </FormControl>
            </FormItem>
          </label>
        </FormField>
        <FormField
          v-if="form.values.audio_only === false"
          v-slot="{ value, handleChange }"
          name="watermark">
          <label class="block cursor-pointer" for="watermark">
            <FormItem :class="row">
              <div :class="rowText">
                <FormLabel>Wasserzeichen</FormLabel>
                <FormDescription>
                  Fügt ein pr0gramm-Wasserzeichen hinzu, 50 Pixel in der unteren
                  rechten Ecke.
                </FormDescription>
                <FormMessage />
              </div>
              <FormControl>
                <Switch
                  id="watermark"
                  :model-value="value"
                  @update:model-value="handleChange" />
              </FormControl>
            </FormItem>
          </label>
        </FormField>
        <FormField
          v-if="form.values.audio_only === false"
          v-slot="{ value, handleChange }"
          name="subtitleMode">
          <label class="block" for="subtitleMode">
            <FormItem :class="row">
              <div :class="rowText">
                <FormLabel>Untertitel</FormLabel>
                <FormDescription>
                  Holt verfügbare Untertitel (Deutsch oder Englisch) von der
                  Quelle. „Zuschaltbar“ lässt sich im Player ein- und
                  ausblenden, „Immer sichtbar“ bleibt fest im Bild.
                </FormDescription>
                <FormMessage />
              </div>
              <FormControl>
                <div :class="control">
                  <Select
                    :model-value="value"
                    @update:model-value="handleChange">
                    <SelectTrigger id="subtitleMode" class="w-full lg:w-52">
                      <SelectValue placeholder="Keine" />
                    </SelectTrigger>
                    <SelectContent>
                      <SelectItem value="none">Keine</SelectItem>
                      <SelectItem value="soft">Zuschaltbar</SelectItem>
                      <SelectItem value="burn">Immer sichtbar</SelectItem>
                    </SelectContent>
                  </Select>
                </div>
              </FormControl>
            </FormItem>
          </label>
        </FormField>
      </div>
    </Card>

    <Card v-show="form.values.rawDownload === false" class="gap-0 py-0">
      <div class="border-b px-5 py-4 sm:px-6">
        <h2 class="text-base font-semibold tracking-tight">
          {{ form.values.audio_only ? 'Schnitt' : 'Schnitt & Tempo' }}
        </h2>
        <p class="text-muted-foreground mt-1 text-sm">
          {{
            form.values.audio_only
              ? 'Nur einen Teil als MP3 behalten.'
              : 'Nur einen Teil behalten oder die Geschwindigkeit ändern.'
          }}
        </p>
      </div>
      <div class="divide-y">
        <div class="px-5 py-4 sm:px-6">
          <TrimPreview
            v-if="previewSrc"
            :src="previewSrc"
            :can-add-segment="
              form.values.audio_only === false &&
              inertiaForm.segments.length < 20
            "
            :start="form.values.trimStart ?? ''"
            :end="form.values.trimEnd ?? ''"
            @add-segment="(segment) => inertiaForm.segments.push(segment)"
            @update:start="(time) => form.setFieldValue('trimStart', time)"
            @update:end="(time) => form.setFieldValue('trimEnd', time)" />
          <div
            v-else
            class="flex w-full flex-col items-start justify-between gap-4 lg:flex-row lg:items-center">
            <div :class="rowText">
              <p class="text-sm font-medium">Im Video schneiden</p>
              <p class="text-muted-foreground text-sm" role="status">
                <template v-if="linkPreviewStatus === 'failed'">
                  {{ linkPreviewMessage }}
                </template>
                <template v-else-if="linkPreviewStatus === 'loading'">
                  Eine kleine Version des Videos wird geladen. Das kann bei
                  langen Videos etwas dauern.
                </template>
                <template v-else-if="hasUsableUrl">
                  Lädt eine kleine Version des Videos, in der du Start und Ende
                  auswählst.
                </template>
                <template v-else>
                  Füge oben einen Link ein oder wähle eine Datei aus.
                </template>
              </p>
            </div>
            <Button
              v-if="hasUsableUrl"
              id="loadPreviewButton"
              class="w-full lg:w-auto"
              type="button"
              variant="outline"
              :disabled="linkPreviewStatus === 'loading'"
              @click="linkPreview.load(form.values.url)">
              <Loader2
                v-if="linkPreviewStatus === 'loading'"
                class="animate-spin"
                aria-hidden="true" />
              {{
                linkPreviewStatus === 'loading'
                  ? 'Wird geladen …'
                  : 'Vorschau laden'
              }}
            </Button>
          </div>
        </div>
        <FormField v-slot="{ value, handleChange }" name="trimStart">
          <label v-show="!usesSegments" class="block" for="trimStart">
            <FormItem :class="row">
              <div :class="rowText">
                <FormLabel>Startzeitpunkt</FormLabel>
                <FormDescription>
                  Leer lassen, um von Anfang an zu konvertieren. In Sekunden
                  oder als HH:MM:SS, z. B. 111 ≙ 1:51 ≙ 0:01:51.
                </FormDescription>
                <FormMessage />
              </div>
              <FormControl>
                <div :class="control">
                  <Input
                    id="trimStart"
                    class="w-full lg:w-40"
                    :model-value="value"
                    @update:model-value="handleChange" />
                </div>
              </FormControl>
            </FormItem>
          </label>
        </FormField>
        <FormField v-slot="{ value, handleChange }" name="trimEnd">
          <label v-show="!usesSegments" class="block" for="trimEnd">
            <FormItem :class="row">
              <div :class="rowText">
                <FormLabel>Endzeitpunkt</FormLabel>
                <FormDescription>
                  Leer lassen, um bis zum Ende zu konvertieren. In Sekunden oder
                  als HH:MM:SS, z. B. 111 ≙ 1:51 ≙ 0:01:51.
                </FormDescription>
                <FormMessage />
              </div>
              <FormControl>
                <div :class="control">
                  <Input
                    id="trimEnd"
                    class="w-full lg:w-40"
                    :model-value="value"
                    @update:model-value="handleChange" />
                </div>
              </FormControl>
            </FormItem>
          </label>
        </FormField>
        <FormField
          v-if="form.values.audio_only === false"
          v-slot="{ value, handleChange }"
          name="speedMode">
          <label class="block" for="speedMode">
            <FormItem :class="row">
              <div :class="rowText">
                <FormLabel>Wiedergabegeschwindigkeit</FormLabel>
                <FormDescription>
                  „An Zieldauer anpassen“ beschleunigt längere Videos so, dass
                  sie genau hineinpassen. Gezählt wird nur der Teil zwischen
                  Start- und Endzeitpunkt bzw. die Segmente. Kürzere Videos
                  bleiben unverändert, höchstens
                  {{ formatFactor(playbackSpeed.max) }}-fach.
                </FormDescription>
                <FormMessage />
              </div>
              <FormControl>
                <div :class="control">
                  <Select
                    :model-value="value"
                    @update:model-value="handleChange">
                    <SelectTrigger id="speedMode" class="w-full lg:w-52">
                      <SelectValue placeholder="Normal" />
                    </SelectTrigger>
                    <SelectContent>
                      <SelectItem value="none">Normal</SelectItem>
                      <SelectItem value="fit">An Zieldauer anpassen</SelectItem>
                      <SelectItem value="manual">Manuell</SelectItem>
                    </SelectContent>
                  </Select>
                </div>
              </FormControl>
            </FormItem>
          </label>
        </FormField>
        <FormField
          v-if="
            form.values.audio_only === false && form.values.speedMode === 'fit'
          "
          v-slot="{ value, handleChange }"
          name="targetDuration">
          <label class="block" for="targetDuration">
            <FormItem :class="row">
              <div :class="rowText">
                <FormLabel>Zieldauer</FormLabel>
                <FormDescription>
                  So lang soll das Video höchstens werden, maximal
                  {{ maxDurationLabel }}. In Sekunden oder als M:SS, z. B. 300 ≙
                  5:00.
                </FormDescription>
                <FormMessage />
              </div>
              <FormControl>
                <div :class="control">
                  <Input
                    id="targetDuration"
                    class="w-full lg:w-40"
                    :model-value="value"
                    @update:model-value="handleChange" />
                </div>
              </FormControl>
            </FormItem>
          </label>
        </FormField>
        <FormField
          v-if="
            form.values.audio_only === false &&
            form.values.speedMode === 'manual'
          "
          v-slot="{ value, handleChange }"
          name="playbackSpeed">
          <label class="block" for="playbackSpeed">
            <FormItem :class="row">
              <div :class="rowText">
                <FormLabel>Geschwindigkeitsfaktor</FormLabel>
                <FormDescription>
                  1 ist normal, 2 doppelt so schnell, 0,5 halb so schnell.
                  Erlaubt:
                  {{ formatFactor(playbackSpeed.min) }} bis
                  {{ formatFactor(playbackSpeed.max) }}. Der Ton wird ohne
                  Mickymaus-Effekt angepasst.
                </FormDescription>
                <FormMessage />
              </div>
              <FormControl>
                <div :class="control">
                  <Button
                    type="button"
                    variant="ghost"
                    size="icon"
                    class="text-muted-foreground hover:text-foreground"
                    aria-label="Geschwindigkeit auf normal zurücksetzen"
                    @click="resetPlaybackSpeed">
                    <RotateCcw aria-hidden="true" />
                  </Button>
                  <NumberField
                    id="playbackSpeed"
                    class="w-full lg:w-40"
                    :default-value="1.0"
                    :format-options="{
                      minimumFractionDigits: 1,
                      maximumFractionDigits: 2,
                    }"
                    :max="playbackSpeed.max"
                    :min="playbackSpeed.min"
                    :model-value="value"
                    :step="0.05"
                    locale="de-DE"
                    @update:model-value="handleChange">
                    <NumberFieldContent>
                      <NumberFieldDecrement />
                      <NumberFieldInput />
                      <NumberFieldIncrement />
                    </NumberFieldContent>
                  </NumberField>
                </div>
              </FormControl>
            </FormItem>
          </label>
        </FormField>
        <FormField v-if="form.values.audio_only === false" name="segments">
          <FormItem class="gap-4 px-5 py-4 sm:px-6">
            <div
              class="flex w-full flex-col items-start justify-between gap-4 lg:flex-row lg:items-center">
              <div :class="rowText">
                <FormLabel>Video-Segmente</FormLabel>
                <FormDescription>
                  Mehrere Abschnitte behalten und aneinanderhängen. Ersetzt
                  Start- und Endzeitpunkt.
                </FormDescription>
              </div>
              <Button
                class="w-full lg:w-auto"
                type="button"
                variant="outline"
                @click="inertiaForm.segments.push({ start: 0, duration: 1 })">
                <Plus aria-hidden="true" />
                Segment hinzufügen
              </Button>
            </div>

            <div
              v-for="(segment, index) in inertiaForm.segments"
              :key="index"
              class="bg-muted/40 w-full rounded-lg border p-4">
              <div class="flex items-center justify-between gap-4">
                <p class="text-sm font-medium">Segment {{ index + 1 }}</p>
                <Button
                  type="button"
                  variant="ghost"
                  size="icon-sm"
                  class="text-muted-foreground hover:text-destructive"
                  :aria-label="`Segment ${index + 1} entfernen`"
                  @click="inertiaForm.segments.splice(index, 1)">
                  <Trash2 aria-hidden="true" />
                </Button>
              </div>

              <div class="mt-3 grid w-full grid-cols-1 gap-4 md:grid-cols-2">
                <div class="flex flex-col gap-2">
                  <Label :for="`segment-${index}-start`"
                    >Start (Sekunden)</Label
                  >
                  <NumberField
                    :id="`segment-${index}-start`"
                    :model-value="segment.start"
                    :min="0"
                    :step="0.1"
                    @update:model-value="
                      (val) => (inertiaForm.segments[index].start = val)
                    ">
                    <NumberFieldContent>
                      <NumberFieldInput />
                    </NumberFieldContent>
                  </NumberField>
                </div>

                <div class="flex flex-col gap-2">
                  <Label :for="`segment-${index}-duration`"
                    >Dauer (Sekunden)</Label
                  >
                  <NumberField
                    :id="`segment-${index}-duration`"
                    :model-value="segment.duration"
                    :min="0.1"
                    :step="0.1"
                    @update:model-value="
                      (val) => (inertiaForm.segments[index].duration = val)
                    ">
                    <NumberFieldContent>
                      <NumberFieldInput />
                    </NumberFieldContent>
                  </NumberField>
                </div>
              </div>
            </div>
          </FormItem>
        </FormField>
      </div>
    </Card>

    <div class="space-y-4">
      <Button
        id="startConversionButton"
        type="submit"
        size="lg"
        class="h-11 w-full text-base"
        :disabled="inertiaForm.processing">
        Konvertieren
      </Button>
      <p class="text-muted-foreground text-center text-sm text-pretty">
        Alle Daten werden zum Ende der Session nach 2 Stunden vom Server
        gelöscht. Metadaten werden anonymisiert für die Statistik gespeichert.
        Bei Problemen oder Fragen schreib mir auf pr0gramm:
        <a
          class="text-foreground underline underline-offset-4"
          target="_blank"
          rel="noopener"
          href="https://pr0gramm.com/inbox/messages/PimmelmannJones"
          >PimmelmannJones</a
        >.
      </p>
    </div>
  </form>
</template>
