<script setup>
import { Button } from '@/components/ui/button';
import { Badge } from '@/components/ui/badge';

import { Card } from '@/components/ui/card';
import { Switch } from '@/components/ui/switch';
import { cn } from '@/lib/utils.js';
import {
  Stepper,
  StepperDescription,
  StepperItem,
  StepperSeparator,
  StepperTitle,
} from '@/components/ui/stepper';
import {
  Captions,
  CaptionsOff,
  Check,
  Dot,
  Download,
  Film,
  Link as LinkIcon,
  Loader,
  Loader2,
  Music,
  Plus,
  StopCircle,
  X,
} from '@lucide/vue';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { Head, Link, usePage } from '@inertiajs/vue3';
import { toast } from 'vue-sonner';
import ProgressBar from '@/components/ProgressBar.vue';
import {
  DOWNLOAD_STAGES,
  formatEta,
  formatPercentage,
  formatSeconds,
  isActive,
  mergeDownloadProgress,
  mergeEncodingProgress,
  parsePercentage,
} from '@/lib/liveProgress.js';

const props = defineProps({
  conversions: {
    type: Array,
    required: true,
  },
});

const pageProps = usePage().props;
const sessionChannel = pageProps.session.channel;

// Übernimmt den zuletzt gespeicherten Fortschritt vom Server, damit ein
// laufender Schritt nach dem Neuladen nicht leer ist.
const withLiveProgress = (conversion, previous = null) => {
  const live = conversion.live_progress ?? {};
  let downloadProgressEvent = previous?.downloadProgressEvent ?? null;
  let progressEvent = previous?.progressEvent ?? null;

  if (live.download) {
    downloadProgressEvent = mergeDownloadProgress(
      downloadProgressEvent,
      live.download
    );
  }
  if (live.encoding) {
    progressEvent = mergeEncodingProgress(progressEvent, live.encoding);
  }

  return { ...previous, ...conversion, downloadProgressEvent, progressEvent };
};

const allConversions = ref(props.conversions.map((c) => withLiveProgress(c)));

const patchConversion = (id, patch) => {
  allConversions.value = allConversions.value.map((conversion) =>
    conversion.id === id ? { ...conversion, ...patch(conversion) } : conversion
  );
};

const onEncodingProgress = (event) => {
  patchConversion(event.conversionId, (conversion) =>
    // Verspätete Events nach dem Ende würden den Abschluss überschreiben.
    isActive(conversion)
      ? {
          progressEvent: mergeEncodingProgress(conversion.progressEvent, event),
        }
      : {}
  );
};

const onDownloadProgress = (event) => {
  patchConversion(event.conversionId, (conversion) =>
    isActive(conversion)
      ? {
          downloadProgressEvent: mergeDownloadProgress(
            conversion.downloadProgressEvent,
            event
          ),
        }
      : {}
  );
};

const onConversionUpdated = (event) => {
  const conversion = event.conversion;
  if (!conversion?.id) {
    return;
  }
  if (!allConversions.value.some((c) => c.id === conversion.id)) {
    // Neu gestartet, z. B. in einem anderen Tab derselben Sitzung.
    allConversions.value = [
      ...allConversions.value,
      withLiveProgress(conversion),
    ];
    return;
  }
  patchConversion(conversion.id, (previous) =>
    withLiveProgress(conversion, previous)
  );
};

// Während der Tab im Hintergrund lag oder die Verbindung weg war, können
// Events verloren gegangen sein: dann einmal den aktuellen Stand holen.
const resync = async () => {
  try {
    // eslint-disable-next-line no-undef
    const response = await axios.post(route('conversions.my'));
    const known = new Map(allConversions.value.map((c) => [c.id, c]));
    allConversions.value = response.data.map((conversion) =>
      withLiveProgress(conversion, known.get(conversion.id) ?? null)
    );
  } catch {
    // Beim nächsten Event oder Tabwechsel wird es erneut versucht.
  }
};

const onVisibilityChange = () => {
  if (document.visibilityState === 'visible') {
    resync();
  }
};

let hasConnected = false;
const onConnected = () => {
  // Das erste "connected" ist der normale Seitenaufbau, erst danach ist es
  // ein Wiederverbinden.
  if (hasConnected) {
    resync();
  }
  hasConnected = true;
};

const encodingText = (event) => {
  const parts = [formatPercentage(event.percentage)];
  if (
    event.percentage < 100 &&
    event.remaining !== null &&
    event.remaining < 2
  ) {
    parts.push('gleich fertig');
  } else if (event.percentage < 100 && event.remaining !== null) {
    parts.push(`noch ca. ${formatSeconds(event.remaining)}`);
  }
  return parts.join(' · ');
};

const downloadPercentage = (event) =>
  event?.stage === 'downloading' ? parsePercentage(event.percentage) : null;

const downloadText = (event) => {
  if (event.stage !== 'downloading') {
    return DOWNLOAD_STAGES[event.stage] ?? DOWNLOAD_STAGES.downloading;
  }
  const parts = [];
  if (event.part > 1) {
    parts.push(`Teil ${event.part}`);
  }
  const percentage = parsePercentage(event.percentage);
  if (percentage !== null) {
    parts.push(formatPercentage(percentage));
  }
  parts.push(formatSpeed(event.speedInMegabytes));
  const eta = formatEta(event.eta);
  if (eta) {
    parts.push(`noch ${eta}`);
  }
  return parts.join(' · ');
};

// Fortschritt im Tab-Titel, damit man ihn auch aus einem anderen Tab sieht.
const pageTitle = computed(() => {
  const running = allConversions.value.find(
    (c) =>
      (c.status === 'processing' && c.progressEvent) ||
      (c.status === 'downloading' &&
        downloadPercentage(c.downloadProgressEvent) !== null)
  );
  const base = 'Pr0verter - Deine Konvertierungen';
  if (!running) {
    return base;
  }
  const percentage =
    running.status === 'processing'
      ? running.progressEvent.percentage
      : downloadPercentage(running.downloadProgressEvent);
  return `${formatPercentage(percentage)} · ${base}`;
});

const togglePublic = async (conversion) => {
  let togglePromise = () =>
    new Promise((resolve, reject) => {
      // eslint-disable-next-line no-undef
      axios.patch(route('conversions.toggle-public', conversion.id)).then(
        (response) => {
          conversion.public = response.data.public;
          conversion.redirects_to_source = response.data.redirects_to_source;
          if (conversion.public) {
            navigator.clipboard.writeText(
              // eslint-disable-next-line no-undef
              route('conversions.download', conversion.id)
            );
            toast.info('Öffentlicher Link in die Zwischenablage kopiert');
          }
          resolve(response.data);
        },
        (error) => {
          reject(error);
        }
      );
    });

  toast.promise(togglePromise, {
    loading: 'Öffentlicher Link wird aktualisiert',
    success: 'Öffentlicher Link erfolgreich aktualisiert',
    error: 'Fehler beim Aktualisieren des öffentlichen Links',
  });
};

const updateSourceRedirect = (conversion, allowed) => {
  // eslint-disable-next-line no-undef
  const url = route('conversions.source-redirect', conversion.id);
  const request = async () => {
    // eslint-disable-next-line no-undef
    const { data } = await axios.patch(url, { allowed });
    conversion.redirects_to_source = data.redirects_to_source;
    return data;
  };

  toast.promise(request, {
    loading: 'Verweis wird aktualisiert',
    success: (data) =>
      data.redirects_to_source
        ? 'Verweis auf die Quelle erlaubt'
        : 'Verweis auf die Quelle ausgeschaltet',
    error: 'Fehler beim Aktualisieren des Verweises',
  });
};

const cancelConversion = async (conversion) => {
  let togglePromise = () =>
    new Promise((resolve, reject) => {
      // eslint-disable-next-line no-undef
      axios.patch(route('conversions.cancel', conversion.id)).then(
        (response) => {
          conversion.status = response.data.status;
          resolve(response.data);
        },
        (error) => {
          reject(error);
        }
      );
    });

  toast.promise(togglePromise, {
    loading: 'Konvertierung wird abgebrochen',
    success: 'Konvertierung abgebrochen',
    error: 'Fehler beim Abbrechen des Konvertierung',
  });
};

const megabytesFormatter = new Intl.NumberFormat('de-DE', {
  minimumFractionDigits: 2,
  maximumFractionDigits: 2,
});

const formatSpeed = (speedInMegabytes) =>
  speedInMegabytes === null || speedInMegabytes === undefined
    ? 'wird ermittelt …'
    : `${megabytesFormatter.format(speedInMegabytes)} MB/s`;

const subtitleTooltip = (status) => {
  switch (status) {
    case 'embedded':
      return 'Untertitel zuschaltbar (im Player ein-/ausblendbar)';
    case 'burnt':
      return 'Untertitel immer sichtbar (fest im Bild)';
    case 'unavailable':
      return 'Keine Untertitel gefunden';
    default:
      return '';
  }
};

// Vorlesetext zum Schritt-Symbol: Haken, Kreuz und Spinner nicht nur visuell.
const stepState = (step) => {
  if (step.completed) {
    return 'Erledigt';
  }
  if (step.current_step) {
    return 'Läuft';
  }
  return step.completed === false && step.current_step === false
    ? 'Nicht ausgeführt'
    : 'Ausstehend';
};

// Schritt-Symbol: runder Punkt, immer 32 px (kein Bedienelement, daher
// keine 44-px-Regel).
const stepIconClass = (step) =>
  cn(
    'relative z-10 flex size-8 shrink-0 items-center justify-center rounded-full border [&_svg]:size-4',
    step.completed && 'bg-primary text-primary-foreground border-primary',
    !step.completed &&
      step.current_step &&
      'border-primary text-primary bg-primary/10',
    !step.completed &&
      !step.current_step &&
      'border-input text-muted-foreground bg-card',
    step.current_step === false && 'opacity-60'
  );

const visibleSteps = (conversion) =>
  conversion.progress.filter((step) => step.visible);

const formatQualityTier = (tier) => {
  const tiers = {
    ultra_hd: '4K Ultra HD (2160p)',
    full_hd: 'Full HD (1080p)',
    hd: 'HD (720p)',
    sd: 'SD (480p)',
    low_res: 'Low Resolution (360p)',
  };
  return tiers[tier] || tier;
};

const getQualityTierVariant = (tier) => {
  const variants = {
    ultra_hd: 'secondary',
    full_hd: 'secondary',
    hd: 'secondary',
    sd: 'secondary',
    low_res: 'outline',
  };
  return variants[tier] || 'outline';
};

onMounted(() => {
  // eslint-disable-next-line no-undef
  Echo?.channel(sessionChannel)
    .listen('ConversionProgressEvent', onEncodingProgress)
    .listen('DownloadProgress', onDownloadProgress)
    .listen('ConversionUpdated', onConversionUpdated);

  // eslint-disable-next-line no-undef
  Echo?.connector?.pusher?.connection.bind('connected', onConnected);
  hasConnected =
    // eslint-disable-next-line no-undef
    Echo?.connector?.pusher?.connection.state === 'connected';
  document.addEventListener('visibilitychange', onVisibilityChange);
});

onBeforeUnmount(() => {
  // Das Layout bleibt im Kanal; ohne das hier sammeln sich bei jedem Besuch
  // der Seite weitere Listener an.
  // eslint-disable-next-line no-undef
  Echo?.channel(sessionChannel)
    .stopListening('ConversionProgressEvent', onEncodingProgress)
    .stopListening('DownloadProgress', onDownloadProgress)
    .stopListening('ConversionUpdated', onConversionUpdated);
  // eslint-disable-next-line no-undef
  Echo?.connector?.pusher?.connection.unbind('connected', onConnected);
  document.removeEventListener('visibilitychange', onVisibilityChange);
});
</script>

<template>
  <Head>
    <title>{{ pageTitle }}</title>
    <meta
      name="description"
      content="Der pr0verter ist ein Converter für das pr0gramm. Hier kannst Videos konvertieren." />
  </Head>
  <div class="grid w-full items-start gap-6">
    <div
      class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
      <div class="space-y-2">
        <h1 class="text-3xl font-semibold tracking-tight md:text-4xl">
          Meine Konvertierungen
        </h1>
        <p class="text-muted-foreground text-base">
          Fortschritt, Downloads und öffentliche Links deiner Sitzung.
        </p>
      </div>
      <Button
        v-if="allConversions.length > 0"
        as-child
        variant="outline"
        class="shrink-0">
        <Link :href="route('home')">
          <Plus aria-hidden="true" />
          Neue Konvertierung
        </Link>
      </Button>
    </div>

    <Card
      v-for="conversion in allConversions"
      :key="conversion.id"
      class="gap-0 py-0">
      <div class="flex flex-col gap-5 p-5 sm:flex-row sm:p-6">
        <div
          class="bg-muted relative aspect-video w-full shrink-0 overflow-hidden rounded-lg sm:w-44">
          <img
            v-if="conversion.thumbnail_path"
            :src="`${route('conversions.thumbnail', conversion.id)}?v=${conversion.updated_at}`"
            :alt="`Vorschau für ${conversion.file?.filename ?? 'Konvertierung'}`"
            class="absolute inset-0 h-full w-full object-contain"
            loading="lazy" />
          <div v-else class="flex h-full w-full items-center justify-center">
            <Music
              v-if="conversion.audio_only"
              aria-hidden="true"
              class="text-muted-foreground size-6" />
            <Film
              v-else
              aria-hidden="true"
              class="text-muted-foreground size-6" />
          </div>
        </div>
        <div class="min-w-0 flex-1 space-y-1.5">
          <h2 class="truncate text-base font-semibold tracking-tight">
            {{ conversion.file?.filename ?? 'Noch nicht vorhanden' }}
          </h2>
          <p
            v-if="conversion.file?.created_at_diff"
            class="text-muted-foreground text-sm">
            Hochgeladen {{ conversion.file.created_at_diff }}
          </p>
          <div
            v-if="
              conversion.quality_tier ||
              (conversion.status === 'finished' && conversion.subtitle_status)
            "
            class="flex flex-wrap items-center gap-2 pt-1">
            <Badge
              v-if="conversion.quality_tier"
              :variant="getQualityTierVariant(conversion.quality_tier)">
              {{ formatQualityTier(conversion.quality_tier) }}
            </Badge>
            <span
              v-if="
                conversion.status === 'finished' && conversion.subtitle_status
              "
              class="inline-flex items-center"
              role="img"
              :aria-label="subtitleTooltip(conversion.subtitle_status)"
              :title="subtitleTooltip(conversion.subtitle_status)">
              <Captions
                v-if="
                  conversion.subtitle_status === 'embedded' ||
                  conversion.subtitle_status === 'burnt'
                "
                :class="[
                  'size-4',
                  conversion.subtitle_status === 'burnt'
                    ? 'text-foreground'
                    : 'text-muted-foreground',
                ]" />
              <CaptionsOff
                v-else-if="conversion.subtitle_status === 'unavailable'"
                class="text-muted-foreground size-4" />
            </span>
          </div>
        </div>
      </div>

      <div class="border-t px-5 py-5 sm:px-6">
        <Stepper class="flex w-full flex-col gap-6" orientation="vertical">
          <StepperItem
            v-for="(step, index) in visibleSteps(conversion)"
            :key="step.order"
            :step="step.order"
            class="relative flex w-full items-start gap-4">
            <StepperSeparator
              v-if="index < visibleSteps(conversion).length - 1"
              :class="[step.completed ? 'bg-primary' : 'bg-border']"
              class="absolute top-9 -bottom-5 left-[15px] block h-auto w-0.5 shrink-0 rounded-full" />

            <div aria-hidden="true" :class="stepIconClass(step)">
              <Check v-if="step.completed" />
              <X
                v-else-if="
                  step.completed === false && step.current_step === false
                " />
              <Loader
                v-else-if="step.current_step && step.completed === false"
                class="animate-spin" />
              <Dot v-else />
            </div>

            <div class="flex min-w-0 flex-1 flex-col gap-0.5 pt-1">
              <StepperTitle
                as="h3"
                :class="[step.current_step && 'text-primary']"
                class="text-sm font-medium whitespace-normal transition-colors">
                <span class="sr-only">{{ stepState(step) }}: </span>
                {{ step.title }}
              </StepperTitle>
              <StepperDescription
                class="text-muted-foreground text-sm transition-colors">
                {{ step.description }}
                <strong
                  v-if="step.status === 'failed' && conversion.error_message"
                  class="text-destructive mt-1 block font-medium">
                  {{ conversion.error_message }}
                </strong>
              </StepperDescription>
              <div
                v-if="
                  step.status === 'processing' &&
                  step.current_step &&
                  !step.completed
                "
                class="mt-2 grid w-full max-w-md gap-1.5">
                <ProgressBar
                  :value="conversion.progressEvent?.percentage ?? null"
                  label="Fortschritt der Konvertierung"
                  :value-text="
                    conversion.progressEvent
                      ? encodingText(conversion.progressEvent)
                      : 'Wird gestartet'
                  " />
                <p class="text-muted-foreground text-sm tabular-nums">
                  {{
                    conversion.progressEvent
                      ? encodingText(conversion.progressEvent)
                      : 'Wird gestartet …'
                  }}
                </p>
              </div>
              <div
                v-if="
                  step.status === 'downloading' &&
                  step.current_step &&
                  !step.completed
                "
                class="mt-2 grid w-full max-w-md gap-1.5">
                <ProgressBar
                  :value="downloadPercentage(conversion.downloadProgressEvent)"
                  label="Fortschritt des Downloads"
                  :value-text="
                    conversion.downloadProgressEvent
                      ? downloadText(conversion.downloadProgressEvent)
                      : 'Wird gestartet'
                  " />
                <p class="text-muted-foreground text-sm tabular-nums">
                  {{
                    conversion.downloadProgressEvent
                      ? downloadText(conversion.downloadProgressEvent)
                      : 'Wird gestartet …'
                  }}
                </p>
              </div>
            </div>
          </StepperItem>
        </Stepper>
      </div>

      <div class="bg-muted/30 space-y-4 border-t px-5 py-5 sm:px-6">
        <div class="grid grid-cols-1 gap-2 sm:grid-cols-3">
          <Button v-if="conversion.downloadable" as-child>
            <a
              id="download-button"
              :href="route('conversions.download', conversion.id)"
              target="_blank">
              <Download aria-hidden="true" />
              Herunterladen
            </a>
          </Button>
          <Button
            v-else-if="isActive(conversion)"
            id="download-button"
            disabled>
            <Loader2 class="animate-spin" aria-hidden="true" />
            Wird vorbereitet …
          </Button>
          <Button v-else id="download-button" disabled>
            <Download aria-hidden="true" />
            Keine Datei
          </Button>
          <Button
            :disabled="!conversion.downloadable"
            variant="outline"
            @click="togglePublic(conversion)">
            <LinkIcon aria-hidden="true" />
            {{
              conversion.public === false ? 'Link teilen' : 'Link deaktivieren'
            }}
          </Button>
          <Button
            id="cancel-conversion-button"
            :disabled="!isActive(conversion)"
            variant="outline"
            @click="cancelConversion(conversion)">
            <StopCircle aria-hidden="true" />
            Abbrechen
          </Button>
        </div>
        <p class="text-muted-foreground text-sm">
          „Link teilen“ macht die Datei öffentlich und kopiert den Link. Den
          kannst du direkt beim Upload auf pr0gramm eingeben.
          <a
            target="_blank"
            rel="noopener"
            href="https://pr0gramm.com/upload"
            class="text-foreground font-medium underline underline-offset-4"
            >Direkt zum Upload</a
          >
        </p>
        <label
          v-if="conversion.url && conversion.downloadable"
          class="flex cursor-pointer items-start justify-between gap-4 border-t pt-4"
          :for="`source-redirect-${conversion.id}`">
          <span class="min-w-0 space-y-1 text-sm">
            <span class="block font-medium">
              Nach dem Löschen auf die Quelle verweisen
            </span>
            <span class="text-muted-foreground block">
              Wir löschen die Datei nach gut zwei Stunden, danach läuft dein
              Link ins Leere. Mit dieser Option zeigt er dann eine Hinweisseite
              mit dem Weg zu
              <span class="text-foreground wrap-anywhere">{{
                conversion.url
              }}</span>. Die Adresse sieht jeder, der den Link hat: Lass die
              Option bei privaten Quellen aus. Nach dem Löschen kannst du sie
              nicht mehr selbst ändern.
            </span>
          </span>
          <Switch
            :id="`source-redirect-${conversion.id}`"
            class="mt-0.5"
            :model-value="conversion.redirects_to_source"
            @update:model-value="
              (allowed) => updateSourceRedirect(conversion, allowed)
            " />
        </label>
      </div>
    </Card>

    <Card
      v-if="allConversions.length === 0"
      class="items-center gap-4 border border-dashed px-6 py-14 text-center shadow-none ring-0">
      <div
        class="bg-muted text-muted-foreground flex size-12 items-center justify-center rounded-full">
        <Film class="size-5" aria-hidden="true" />
      </div>
      <div class="space-y-1">
        <h2 class="text-lg font-semibold tracking-tight">
          Noch keine Konvertierungen
        </h2>
        <p class="text-muted-foreground text-sm">
          Starte eine Konvertierung, dann siehst du hier ihren Fortschritt.
        </p>
      </div>
      <Button as-child>
        <Link :href="route('home')">Neue Konvertierung starten</Link>
      </Button>
    </Card>
  </div>
</template>
