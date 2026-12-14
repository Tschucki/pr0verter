<script setup>
import { reactiveOmit } from '@vueuse/core';
import { cn } from 'cn';
import { Primitive } from 'reka-ui';
import { badgeVariants } from '.';

const props = defineProps({
  asChild: { type: Boolean, required: false },
  as: { type: [String, Object, Function], required: false },
  variant: { type: null, required: false },
  class: {
    type: [Boolean, null, String, Object, Array],
    required: false,
    skipCheck: true,
  },
});

const delegatedProps = reactiveOmit(props, 'class');
</script>

<template>
  <Primitive
    data-slot="badge"
    :data-variant="variant"
    :class="cn(badgeVariants({ variant }), props.class)"
    v-bind="delegatedProps">
    <slot />
  </Primitive>
</template>
