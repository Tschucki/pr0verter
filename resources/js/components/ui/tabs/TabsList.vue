<script setup>
import { reactiveOmit } from '@vueuse/core';
import { cn } from 'cn';
import { TabsList } from 'reka-ui';
import { tabsListVariants } from '.';

const props = defineProps({
  loop: { type: Boolean, required: false },
  asChild: { type: Boolean, required: false },
  as: { type: [String, Object, Function], required: false },
  class: {
    type: [Boolean, null, String, Object, Array],
    required: false,
    skipCheck: true,
  },
  variant: { type: null, required: false, default: 'default' },
});

const delegatedProps = reactiveOmit(props, 'class', 'variant');
</script>

<template>
  <TabsList
    data-slot="tabs-list"
    :data-variant="variant"
    v-bind="delegatedProps"
    :class="cn(tabsListVariants({ variant }), props.class)">
    <slot />
  </TabsList>
</template>
