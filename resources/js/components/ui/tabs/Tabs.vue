<script setup>
import { reactiveOmit } from '@vueuse/core';
import { cn } from 'cn';
import { TabsRoot, useForwardPropsEmits } from 'reka-ui';

const props = defineProps({
  defaultValue: { type: [String, Number], required: false },
  orientation: { type: String, required: false },
  dir: { type: String, required: false },
  activationMode: { type: String, required: false },
  modelValue: { type: [String, Number], required: false },
  unmountOnHide: { type: Boolean, required: false },
  asChild: { type: Boolean, required: false },
  as: { type: [String, Object, Function], required: false },
  class: {
    type: [Boolean, null, String, Object, Array],
    required: false,
    skipCheck: true,
  },
});
const emits = defineEmits(['update:modelValue']);

const delegatedProps = reactiveOmit(props, 'class');
const forwarded = useForwardPropsEmits(delegatedProps, emits);
</script>

<template>
  <TabsRoot
    v-slot="slotProps"
    data-slot="tabs"
    :data-orientation="forwarded.orientation || 'horizontal'"
    v-bind="forwarded"
    :class="cn('group/tabs flex gap-2 data-horizontal:flex-col', props.class)">
    <slot v-bind="slotProps" />
  </TabsRoot>
</template>
