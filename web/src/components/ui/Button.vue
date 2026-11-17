<script setup lang="ts">
import { computed } from 'vue'
import { cva, type VariantProps } from 'class-variance-authority'
import { cn } from '@/lib/utils'

const button = cva(
  'inline-flex shrink-0 items-center justify-center gap-2 whitespace-nowrap rounded-md text-sm font-medium transition-colors outline-none focus-visible:ring-[3px] focus-visible:ring-ring disabled:pointer-events-none disabled:opacity-50 [&_svg]:size-4 [&_svg]:shrink-0',
  {
    variants: {
      variant: {
        default: 'bg-primary text-primary-foreground shadow-sm hover:bg-primary/90',
        destructive: 'bg-destructive text-white shadow-sm hover:bg-destructive/90',
        outline: 'border bg-card shadow-xs hover:bg-accent hover:text-accent-foreground',
        secondary: 'bg-secondary text-secondary-foreground hover:bg-secondary/80',
        ghost: 'hover:bg-accent hover:text-accent-foreground',
        link: 'text-primary underline-offset-4 hover:underline',
      },
      size: { default: 'h-10 rounded-lg px-4', sm: 'h-8 px-3 text-[13px]', lg: 'h-11 rounded-lg px-6', icon: 'size-10 rounded-lg' },
    },
    defaultVariants: { variant: 'default', size: 'default' },
  },
)
type Variants = VariantProps<typeof button>
const props = withDefaults(defineProps<{ variant?: Variants['variant']; size?: Variants['size']; as?: string; type?: string; class?: string }>(), { as: 'button', type: 'button' })
const classes = computed(() => cn(button({ variant: props.variant, size: props.size }), props.class))
</script>

<template>
  <component :is="as" :type="as === 'button' ? type : undefined" :class="classes"><slot /></component>
</template>
