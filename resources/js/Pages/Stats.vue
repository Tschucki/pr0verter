<script setup>
import { Head } from '@inertiajs/vue3';
import { Card } from '@/components/ui/card/index.js';

defineProps({
  stats: {
    type: Array,
    required: true,
  },
});
</script>

<template>
  <Head>
    <title>Pr0verter - Statistik</title>
    <meta
      name="description"
      content="Der pr0verter ist ein Converter für das pr0gramm. Hier kannst Videos konvertieren." />
  </Head>
  <div class="grid w-full items-start gap-8">
    <div class="space-y-2">
      <h1 class="text-3xl font-semibold tracking-tight md:text-4xl">
        Statistik
      </h1>
      <p class="text-muted-foreground text-base">
        Was über den pr0verter bisher gelaufen ist.
      </p>
    </div>

    <dl v-if="stats" class="grid grid-cols-1 gap-4 sm:grid-cols-2">
      <Card v-for="(stat, idx) in stats" :key="idx" class="gap-2 px-6">
        <dt class="text-muted-foreground text-sm font-medium">
          {{ stat.title }}
        </dt>
        <dd class="text-3xl font-semibold tracking-tight tabular-nums">
          {{ stat.value }}
        </dd>
      </Card>
    </dl>

    <div class="text-muted-foreground space-y-2 text-sm">
      <p>Folgende Domains fungieren als Synonyme für youtube.com:</p>
      <ul class="flex flex-wrap gap-2">
        <li
          v-for="domain in [
            'www.youtube.com',
            'youtu.be',
            'm.youtube.com',
            'music.youtube.com',
            'youtube-nocookie.com',
          ]"
          :key="domain"
          class="bg-muted text-foreground rounded-md px-2 py-1 font-mono text-xs">
          {{ domain }}
        </li>
      </ul>
    </div>
  </div>
</template>
