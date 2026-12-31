<script setup>
import { computed } from 'vue';
import { Head, Link } from '@inertiajs/vue3';
import { ExternalLink } from '@lucide/vue';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';

const props = defineProps({
  url: {
    type: String,
    required: true,
  },
});

// Vom Browser gelesen, damit hier genau die Adresse steht, die er öffnet:
// Umlaut- und kyrillische Domains erscheinen als "xn--…" statt als Kopie
// einer bekannten Seite.
const target = computed(() => new URL(props.url));
</script>

<template>
  <Head>
    <title>Du verlässt pr0verter</title>
  </Head>
  <div class="mx-auto w-full max-w-lg py-8">
    <Card class="gap-6 px-6">
      <div class="space-y-1.5">
        <h1 class="text-2xl font-semibold tracking-tight">
          Du verlässt pr0verter
        </h1>
        <p class="text-muted-foreground text-sm">
          Die konvertierte Datei wurde gelöscht. Wer den Link geteilt hat, hat
          diese Quelle angegeben:
        </p>
      </div>
      <div class="bg-muted/30 space-y-1 rounded-lg border px-4 py-3">
        <p id="source-host" class="font-semibold wrap-anywhere">
          {{ target.host }}
        </p>
        <p class="text-muted-foreground text-sm wrap-anywhere">
          {{ target.href }}
        </p>
      </div>
      <p class="text-muted-foreground text-sm">
        Wir haben die Seite nicht geprüft, ihr Inhalt kann sich geändert haben.
        Gib dort keine Passwörter ein, wenn du ihr nicht vertraust.
      </p>
      <div class="grid grid-cols-1 gap-2 sm:grid-cols-2">
        <Button as-child variant="outline">
          <Link :href="route('home')">Zu pr0verter</Link>
        </Button>
        <Button as-child>
          <a
            id="source-link"
            :href="target.href"
            rel="noopener noreferrer nofollow ugc">
            <ExternalLink aria-hidden="true" />
            Quelle öffnen
          </a>
        </Button>
      </div>
    </Card>
  </div>
</template>
