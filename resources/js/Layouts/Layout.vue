<script setup>
import {
  NavigationMenu,
  NavigationMenuItem,
  NavigationMenuLink,
  NavigationMenuList,
  navigationMenuTriggerStyle,
} from '@/components/ui/navigation-menu';
import { Toaster } from '@/components/ui/sonner';
import { toast } from 'vue-sonner';
import { Link, router, usePage } from '@inertiajs/vue3';
import { onBeforeUnmount, onMounted, ref, watch } from 'vue';
import pr0verterLogo from '../../assets/pr0verter.png';
import { Button } from '@/components/ui/button/index.js';
import { Menu, Sparkles, X } from '@lucide/vue';
import {
  Alert,
  AlertDescription,
  AlertTitle,
} from '@/components/ui/alert/index.js';
import 'vue-sonner/style.css';

const page = usePage();
const sessionChannel = page.props.session.channel;
const version = ref(page.props.github_version || '');

// Eine Liste für Desktop und Mobil, damit Reihenfolge und Ziele gleich bleiben.
const navItems = [
  { label: 'Converter', route: 'home' },
  { label: 'Konvertierungen', route: 'conversions.list' },
  { label: 'Statistik', route: 'stats' },
];
const discordPath =
  'M13.545 2.907a13.2 13.2 0 0 0-3.257-1.011.05.05 0 0 0-.052.025c-.141.25-.297.577-.406.833a12.2 12.2 0 0 0-3.658 0 8 8 0 0 0-.412-.833.05.05 0 0 0-.052-.025c-1.125.194-2.22.534-3.257 1.011a.04.04 0 0 0-.021.018C.356 6.024-.213 9.047.066 12.032q.003.022.021.037a13.3 13.3 0 0 0 3.995 2.02.05.05 0 0 0 .056-.019q.463-.63.818-1.329a.05.05 0 0 0-.01-.059l-.018-.011a9 9 0 0 1-1.248-.595.05.05 0 0 1-.02-.066l.015-.019q.127-.095.248-.195a.05.05 0 0 1 .051-.007c2.619 1.196 5.454 1.196 8.041 0a.05.05 0 0 1 .053.007q.121.1.248.195a.05.05 0 0 1-.004.085 8 8 0 0 1-1.249.594.05.05 0 0 0-.03.03.05.05 0 0 0 .003.041c.24.465.515.909.817 1.329a.05.05 0 0 0 .056.019 13.2 13.2 0 0 0 4.001-2.02.05.05 0 0 0 .021-.037c.334-3.451-.559-6.449-2.366-9.106a.03.03 0 0 0-.02-.019m-8.198 7.307c-.789 0-1.438-.724-1.438-1.612s.637-1.613 1.438-1.613c.807 0 1.45.73 1.438 1.613 0 .888-.637 1.612-1.438 1.612m5.316 0c-.788 0-1.438-.724-1.438-1.612s.637-1.613 1.438-1.613c.807 0 1.451.73 1.438 1.613 0 .888-.631 1.612-1.438 1.612';
const githubPath =
  'M8 0C3.58 0 0 3.58 0 8c0 3.54 2.29 6.53 5.47 7.59.4.07.55-.17.55-.38 0-.19-.01-.82-.01-1.49-2.01.37-2.53-.49-2.69-.94-.09-.23-.48-.94-.82-1.13-.28-.15-.68-.52-.01-.53.63-.01 1.08.58 1.23.82.72 1.21 1.87.87 2.33.66.07-.52.28-.87.51-1.07-1.78-.2-3.64-.89-3.64-3.95 0-.87.31-1.59.82-2.15-.08-.2-.36-1.02.08-2.12 0 0 .67-.21 2.2.82.64-.18 1.32-.27 2-.27s1.36.09 2 .27c1.53-1.04 2.2-.82 2.2-.82.44 1.1.16 1.92.08 2.12.51.56.82 1.27.82 2.15 0 3.07-1.87 3.75-3.65 3.95.29.25.54.73.54 1.48 0 1.07-.01 1.93-.01 2.2 0 .21.15.46.55.38A8.01 8.01 0 0 0 16 8c0-4.42-3.58-8-8-8';
const externalItems = [
  {
    label: 'GitHub',
    href: 'https://github.com/Tschucki/pr0verter',
    path: githubPath,
  },
  {
    label: 'Discord',
    href: 'https://discord.gg/gubnTf4mMK',
    path: discordPath,
  },
];
// page.url macht die Prüfung reaktiv, der Layout-Rahmen bleibt beim
// Seitenwechsel stehen.
// eslint-disable-next-line no-undef
const isCurrent = (name) => Boolean(page.url) && route().current(name);
const navLinkClass =
  'text-muted-foreground hover:text-foreground aria-[current=page]:bg-muted aria-[current=page]:text-foreground';

const ALERT_DISMISS_KEY = 'pr0verter.dismissedAlerts';
const releaseNotes = [
  {
    id: 'subtitles-thumbnails-2026-04',
    variant: 'default',
    title: 'Neu: Untertitel & Vorschaubilder',
    description:
      'Ihr könnt jetzt Untertitel direkt ins Video rendern. Natürlich nur, wenn das Video auch welche hinterlegt hat. Außerdem ziehe ich jetzt auch das Thumbnail vom Video, um es in der Übersicht darzustellen.',
  },
];
const alerts = ref([]);

const loadDismissedAlerts = () => {
  try {
    const raw = localStorage.getItem(ALERT_DISMISS_KEY);
    return raw ? JSON.parse(raw) : [];
  } catch {
    return [];
  }
};

const dismissAlert = (id) => {
  const dismissed = loadDismissedAlerts();
  if (!dismissed.includes(id)) {
    dismissed.push(id);
    localStorage.setItem(ALERT_DISMISS_KEY, JSON.stringify(dismissed));
  }
  alerts.value = alerts.value.filter((alert) => alert.id !== id);
};

const onListPage = () => page.component === 'Converter/List';
const progressToastId = (conversionId) =>
  conversionId ? `conversion-progress-${conversionId}` : undefined;
// Konvertierungen, deren Ergebnis schon gemeldet wurde.
const endedConversions = new Set();

onMounted(() => {
  const dismissed = loadDismissedAlerts();
  alerts.value = releaseNotes.filter((alert) => !dismissed.includes(alert.id));

  // eslint-disable-next-line no-undef
  Echo?.channel(sessionChannel)
    .listen('FileUploadFailed', () => {
      toast.error('Datei konnte nicht hochgeladen werden');
    })
    .listen('FileUploadSuccessful', () => {
      toast.success('Datei erfolgreich hochgeladen');
    })
    .listen('PreviousFilesDeleted', () => {
      toast.info('Zuvor bestehende Dateien wurden gelöscht');
    })
    .listen('ConversionFinished', (event) => {
      // Ersetzt den Fortschritts-Toast derselben Konvertierung.
      if (event.conversionId) {
        endedConversions.add(event.conversionId);
      }
      toast.success('Konvertierung erfolgreich abgeschlossen', {
        id: progressToastId(event.conversionId),
        action: onListPage()
          ? undefined
          : {
              label: 'Ansehen',
              // eslint-disable-next-line no-undef
              onClick: () => router.visit(route('conversions.list')),
            },
      });
    })
    .listen('ConversionFailed', (event) => {
      endedConversions.add(event.conversionId);
      toast.error('Konvertierung fehlgeschlagen', {
        id: progressToastId(event.conversionId),
        description: event.message ?? undefined,
      });
    })
    .listen('ConversionProgressEvent', (event) => {
      // Die Liste zeigt den Fortschritt selbst; verspätete Events nach dem
      // Ende würden den Abschluss-Toast überschreiben.
      if (onListPage() || endedConversions.has(event.conversionId)) {
        return;
      }
      // Ein Toast je Konvertierung, der sich aktualisiert, statt eines neuen
      // Toasts pro Prozentschritt.
      toast.info(`Konvertierung läuft: ${event.percentage} %`, {
        id: progressToastId(event.conversionId),
      });
    });
});

const menuVisible = ref(false);

// Nach einem Seitenwechsel ist das mobile Menü wieder zu.
watch(
  () => page.url,
  () => {
    menuVisible.value = false;
  }
);

onBeforeUnmount(() => {
  // eslint-disable-next-line no-undef
  Echo?.leaveChannel(sessionChannel);
});

const logout = async () => {
  // eslint-disable-next-line no-undef
  await router.post(route('auth.logout'));
};
</script>

<template>
  <div class="flex min-h-dvh flex-col">
    <header
      class="bg-background/80 supports-[backdrop-filter]:bg-background/65 sticky top-0 z-30 border-b backdrop-blur-lg">
      <NavigationMenu
        :viewport="false"
        class="mx-auto flex h-14 w-full max-w-4xl flex-none items-center justify-between gap-4 px-4">
        <Link
          :href="route('home')"
          class="flex items-center gap-2.5 rounded-md pointer-coarse:min-h-11">
          <img :src="pr0verterLogo" alt="" class="size-7 object-contain" />
          <span class="text-base font-semibold tracking-tight">pr0verter</span>
        </Link>
        <NavigationMenuList class="hidden items-center gap-1 md:flex">
          <NavigationMenuItem v-for="item in navItems" :key="item.route">
            <NavigationMenuLink
              as-child
              :active="isCurrent(item.route)"
              :class="[navigationMenuTriggerStyle(), navLinkClass, 'px-3']">
              <Link :href="route(item.route)">{{ item.label }}</Link>
            </NavigationMenuLink>
          </NavigationMenuItem>
          <li aria-hidden="true" class="bg-border mx-2 h-5 w-px"></li>
          <NavigationMenuItem v-for="item in externalItems" :key="item.href">
            <NavigationMenuLink
              target="_blank"
              rel="noopener"
              :href="item.href"
              :aria-label="item.label"
              :class="[navigationMenuTriggerStyle(), navLinkClass, 'px-2.5']">
              <svg
                aria-hidden="true"
                xmlns="http://www.w3.org/2000/svg"
                fill="currentColor"
                class="size-[18px]"
                viewBox="0 0 16 16">
                <path :d="item.path"></path>
              </svg>
            </NavigationMenuLink>
          </NavigationMenuItem>
          <NavigationMenuItem v-if="$page.props.user !== null">
            <NavigationMenuLink
              as="button"
              type="button"
              :class="[navigationMenuTriggerStyle(), navLinkClass, 'px-3']"
              @click="logout">
              Logout
            </NavigationMenuLink>
          </NavigationMenuItem>
        </NavigationMenuList>
        <Button
          class="md:hidden"
          variant="ghost"
          size="icon"
          :aria-expanded="menuVisible"
          aria-controls="mobile-navigation"
          :aria-label="menuVisible ? 'Menü schließen' : 'Menü öffnen'"
          @click.prevent="menuVisible = !menuVisible">
          <X v-if="menuVisible" aria-hidden="true" />
          <Menu v-else aria-hidden="true" />
        </Button>
      </NavigationMenu>
      <NavigationMenu
        v-if="menuVisible"
        id="mobile-navigation"
        :viewport="false"
        class="mx-auto block w-full max-w-4xl px-4 pb-3 md:hidden [&>div]:w-full">
        <NavigationMenuList class="w-full flex-col items-stretch gap-1">
          <NavigationMenuItem v-for="item in navItems" :key="item.route">
            <NavigationMenuLink
              as-child
              :active="isCurrent(item.route)"
              :class="[
                navigationMenuTriggerStyle(),
                navLinkClass,
                'w-full! justify-start!',
              ]">
              <Link :href="route(item.route)">{{ item.label }}</Link>
            </NavigationMenuLink>
          </NavigationMenuItem>
          <NavigationMenuItem v-for="item in externalItems" :key="item.href">
            <NavigationMenuLink
              target="_blank"
              rel="noopener"
              :href="item.href"
              :class="[
                navigationMenuTriggerStyle(),
                navLinkClass,
                'w-full! justify-start! gap-2',
              ]">
              <svg
                aria-hidden="true"
                xmlns="http://www.w3.org/2000/svg"
                fill="currentColor"
                class="size-[18px]"
                viewBox="0 0 16 16">
                <path :d="item.path"></path>
              </svg>
              {{ item.label }}
            </NavigationMenuLink>
          </NavigationMenuItem>
          <NavigationMenuItem v-if="$page.props.user !== null">
            <NavigationMenuLink
              as="button"
              type="button"
              :class="[
                navigationMenuTriggerStyle(),
                navLinkClass,
                'w-full! justify-start!',
              ]"
              @click="logout">
              Logout
            </NavigationMenuLink>
          </NavigationMenuItem>
        </NavigationMenuList>
      </NavigationMenu>
    </header>
    <main class="mx-auto w-full max-w-4xl flex-1 px-4 py-8 md:py-12">
      <Alert
        v-for="alert in alerts.filter((a) => a.title && a.description)"
        :key="alert.id"
        class="bg-card mb-8 pr-12 pointer-coarse:pr-14"
        :variant="alert.variant || 'default'">
        <Sparkles class="text-primary" aria-hidden="true" />
        <AlertTitle>{{ alert.title }}</AlertTitle>
        <AlertDescription>
          {{ alert.description }}
          <template v-if="alert.button">
            <Button as-child class="mt-3 w-full">
              <a :href="alert.button.link" target="_blank" rel="noopener">
                {{ alert.button.text }}
              </a>
            </Button>
          </template>
        </AlertDescription>
        <Button
          :aria-label="`Hinweis „${alert.title}“ ausblenden`"
          class="text-muted-foreground hover:text-foreground absolute top-1.5 right-1.5"
          size="icon-sm"
          variant="ghost"
          @click="dismissAlert(alert.id)">
          <X aria-hidden="true" />
        </Button>
      </Alert>
      <slot />
    </main>
    <footer class="border-t">
      <div
        class="mx-auto flex max-w-4xl flex-col items-center gap-6 px-4 py-8 md:flex-row md:justify-between">
        <div class="flex items-center gap-2.5">
          <img :src="pr0verterLogo" alt="" class="size-6 object-contain" />
          <p class="text-sm font-semibold tracking-tight">pr0verter</p>
          <span
            v-if="version"
            class="text-muted-foreground bg-muted rounded-full px-2 py-0.5 font-mono text-xs">
            {{ version }}
          </span>
        </div>
        <nav aria-label="Rechtliches">
          <ul
            class="text-muted-foreground flex flex-wrap items-center justify-center gap-x-1 text-sm">
            <li>
              <Link
                class="hover:text-foreground inline-flex items-center rounded-md px-2 py-1 pointer-coarse:min-h-11"
                :href="route('legal-notice')">
                Impressum
              </Link>
            </li>
            <li>
              <Link
                class="hover:text-foreground inline-flex items-center rounded-md px-2 py-1 pointer-coarse:min-h-11"
                :href="route('privacy-policy')">
                Datenschutz
              </Link>
            </li>
            <li>
              <a
                class="hover:text-foreground inline-flex items-center rounded-md px-2 py-1 pointer-coarse:min-h-11"
                target="_blank"
                rel="noopener"
                href="https://pr0gramm.com/inbox/messages/PimmelmannJones">
                Feedback senden
              </a>
            </li>
            <li class="px-2">© {{ new Date().getFullYear() }}</li>
          </ul>
        </nav>
      </div>
    </footer>
  </div>
  <Toaster rich-colors theme="dark" position="bottom-right" />
</template>
