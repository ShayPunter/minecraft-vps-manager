<script setup lang="ts">
import type { PrimitiveProps } from "reka-ui"
import type { HTMLAttributes } from "vue"
import type { ButtonVariants } from "."
import { Primitive } from "reka-ui"
import { onBeforeUpdate, onUpdated, useTemplateRef } from "vue"
import { cn } from "@/lib/utils"
import { buttonVariants } from "."

interface Props extends PrimitiveProps {
  variant?: ButtonVariants["variant"]
  size?: ButtonVariants["size"]
  class?: HTMLAttributes["class"]
}

const props = withDefaults(defineProps<Props>(), {
  as: "button",
})

// A button that's disabled while its form is being sent loses the focus. Give it back
// afterwards, unless it went somewhere else in the meantime (#6758).
const root = useTemplateRef<InstanceType<typeof Primitive>>("root")
let focused = false

const element = () => root.value?.$el as HTMLElement | null | undefined

onBeforeUpdate(() => {
  if (document.activeElement === element()) {
    focused = true
  }
})

onUpdated(() => {
  const el = element()

  if (!focused || !(el instanceof HTMLButtonElement) || el.disabled) {
    return
  }

  focused = false

  if (document.activeElement === document.body) {
    el.focus({ preventScroll: true })
  }
})
</script>

<template>
  <Primitive
    ref="root"
    data-slot="button"
    :data-variant="variant"
    :data-size="size"
    :as="as"
    :as-child="asChild"
    :class="cn(buttonVariants({ variant, size }), props.class)"
  >
    <slot />
  </Primitive>
</template>
