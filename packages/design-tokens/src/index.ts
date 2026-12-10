/**
 * Teryaq Market brand tokens (spec §7). The web apps use the same values as
 * CSS variables (tokens.css); keep the two files in step.
 */
export const colors = {
  primary: '#087F5B',
  primaryDark: '#064E3B',
  accent: '#10B981',
  background: '#F8FAFC',
  surface: '#FFFFFF',
  text: '#111827',
  textMuted: '#6B7280',
  border: '#E5E7EB',
  danger: '#DC2626',
  warning: '#D97706',
} as const;

export const radii = { sm: 8, md: 12, lg: 16, pill: 999 } as const;

export const spacing = { xs: 4, sm: 8, md: 12, lg: 16, xl: 24, xxl: 32 } as const;

/** Arabic-first font; Latin falls back to the system UI font. */
export const fontFamily = 'Cairo';

export type ColorName = keyof typeof colors;
