// Shared look for every text-like control: soft border, roomy padding, a clear focus ring, muted read-only state.
export const control = [
  'w-full min-w-0 rounded-lg border border-input bg-card text-sm text-foreground shadow-xs',
  'transition-[border-color,box-shadow,background-color] duration-150 outline-none',
  'placeholder:text-muted-foreground/70 hover:border-primary/40',
  'focus-visible:border-primary focus-visible:ring-4 focus-visible:ring-primary/15',
  'disabled:cursor-not-allowed disabled:opacity-55 read-only:bg-muted read-only:hover:border-input',
  'user-invalid:border-destructive user-invalid:focus-visible:ring-destructive/15',
].join(' ')
