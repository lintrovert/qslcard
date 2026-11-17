<script setup lang="ts">
// Language menu (globe button) shared by the admin and visitor shells. Switching keeps everything typed on the page.
import { DropdownMenuContent, DropdownMenuItemIndicator, DropdownMenuPortal, DropdownMenuRadioGroup, DropdownMenuRadioItem, DropdownMenuRoot, DropdownMenuTrigger } from 'reka-ui'
import { Check, Globe } from 'lucide-vue-next'
import { languages, language, setLanguage, type Language } from '@/lib/i18n'
import Button from '@/components/ui/Button.vue'

const onLanguage = (code: unknown) => { if (typeof code === 'string') setLanguage(code as Language) }
</script>

<template>
  <DropdownMenuRoot>
    <DropdownMenuTrigger as-child>
      <Button id="languageToggle" variant="ghost" size="icon" aria-label="Language" title="Language"><Globe /></Button>
    </DropdownMenuTrigger>
    <DropdownMenuPortal>
      <DropdownMenuContent id="languageOptions" align="end" :side-offset="6" loop class="z-50 min-w-36 rounded-lg border bg-popover p-1 text-popover-foreground shadow-lg" aria-label="Language">
        <DropdownMenuRadioGroup :model-value="language" @update:model-value="onLanguage">
          <DropdownMenuRadioItem
            v-for="item in languages" :key="item.code" :value="item.code" :lang="item.code" :data-language="item.code"
            class="relative flex cursor-default items-center rounded-md py-1.5 pr-2 pl-8 text-sm outline-none select-none data-highlighted:bg-accent"
          >
            <DropdownMenuItemIndicator class="absolute left-2 inline-flex"><Check class="size-4" /></DropdownMenuItemIndicator>
            {{ item.label }}
          </DropdownMenuRadioItem>
        </DropdownMenuRadioGroup>
      </DropdownMenuContent>
    </DropdownMenuPortal>
  </DropdownMenuRoot>
</template>
