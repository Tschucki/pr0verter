<script setup>
import { Input } from '@/components/ui/input/index.js';
import { Label } from '@/components/ui/label/index.js';
import { Head, useForm } from '@inertiajs/vue3';
import { Button } from '@/components/ui/button/index.js';
import { Card } from '@/components/ui/card/index.js';

const form = useForm({
  email: '',
  password: '',
});

const onSubmit = () => {
  // eslint-disable-next-line no-undef
  form.submit('post', route('auth.login'));
};
</script>

<template>
  <Head>
    <title>Pr0verter - Login</title>
    <meta
      name="description"
      content="Der pr0verter ist ein Converter für das pr0gramm. Hier kannst Videos konvertieren." />
  </Head>
  <div class="mx-auto w-full max-w-sm py-8">
    <Card class="gap-6 px-6">
      <div class="space-y-1.5">
        <h1 class="text-2xl font-semibold tracking-tight">Login</h1>
        <p class="text-muted-foreground text-sm">
          Mit bestehendem Account einloggen.
        </p>
      </div>
      <form class="grid gap-4" @submit.prevent="onSubmit">
        <div class="grid gap-2">
          <Label for="email">E-Mail</Label>
          <Input
            id="email"
            v-model="form.email"
            autocomplete="username"
            type="email"
            required />
        </div>
        <div class="grid gap-2">
          <Label for="password">Passwort</Label>
          <Input
            id="password"
            v-model="form.password"
            type="password"
            autocomplete="current-password"
            required />
        </div>
        <p
          v-if="form.errors.email"
          role="alert"
          class="text-destructive text-sm font-medium">
          {{ form.errors.email }}
        </p>
        <Button type="submit" class="mt-2 w-full" :disabled="form.processing">
          Login
        </Button>
      </form>
    </Card>
  </div>
</template>
