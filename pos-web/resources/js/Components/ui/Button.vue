<script setup lang="ts">
import { computed } from 'vue'
import { Link } from '@inertiajs/vue3'
import { cn } from '@/lib/utils'

const props = withDefaults(
  defineProps<{
    variant?: 'primary' | 'outline' | 'ghost' | 'danger' | 'subtle'
    size?: 'sm' | 'md' | 'icon'
    type?: 'button' | 'submit' | 'reset'
    disabled?: boolean
    as?: 'button' | 'link' | 'a'
  }>(),
  { variant: 'primary', size: 'md', type: 'button', disabled: false, as: 'button' },
)

const VARIANTS = {
  primary: 'bg-brand text-brand-ink hover:opacity-90',
  outline: 'border border-border-strong bg-surface-raised text-ink hover:bg-surface-sunken',
  ghost: 'text-ink-muted hover:bg-surface-sunken hover:text-ink',
  subtle: 'bg-brand-soft text-brand hover:opacity-90',
  danger: 'bg-danger text-white hover:opacity-90',
} as const

const SIZES = {
  sm: 'h-8 gap-1.5 px-3 text-xs',
  md: 'h-10 gap-2 px-4 text-sm',
  icon: 'size-10',
} as const

const classes = computed(() =>
  cn(
    'inline-flex shrink-0 items-center justify-center rounded-xl font-medium transition focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand',
    'disabled:pointer-events-none disabled:opacity-50',
    VARIANTS[props.variant],
    SIZES[props.size],
  ),
)
</script>

<template>
  <component
    :is="as === 'link' ? Link : as"
    v-bind="as === 'button' ? { type, disabled } : {}"
    :class="classes"
  >
    <slot />
  </component>
</template>
