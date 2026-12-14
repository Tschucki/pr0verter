<script setup>
import { reactiveOmit } from '@vueuse/core';
import { cn } from 'cn';
import { StepperTrigger, useForwardProps } from 'reka-ui';

const props = defineProps({
  asChild: { type: Boolean, required: false },
  as: { type: [String, Object, Function], required: false },
  class: {
    type: [Boolean, null, String, Object, Array],
    required: false,
    skipCheck: true,
  },
});

const delegatedProps = reactiveOmit(props, 'class');

const forwarded = useForwardProps(delegatedProps);
</script>

<template>
  <StepperTrigger
    v-bind="forwarded"
    :class="
      cn(
        'flex flex-col items-center gap-1 rounded-md p-1 text-center',
        props.class
      )
    ">
    <slot />
  </StepperTrigger>
</template>
