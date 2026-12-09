import { Platform } from 'react-native';

export const Colors = {
  bg: '#f8f9fa',
  surface: '#ffffff',
  surfaceSubtle: '#f3f4f6',
  border: '#e5e7eb',
  inputBorder: '#9ca3af',
  text: '#111827',
  textMuted: '#4b5563',
  accent: '#176b68',
  accentPressed: '#115250',
  accentSoftBg: '#eef6f5',
  accentSoftBorder: '#b8dad8',
  danger: '#b91c1c',
  dangerPressed: '#991b1b',
  dangerBg: '#fef2f2',
  dangerBorder: '#fecaca',
  success: '#15803d',
  successBg: '#f0fdf4',
  successBorder: '#bbf7d0',
  warning: '#92400e',
  warningBg: '#fffbeb',
  warningBorder: '#fde68a',
  info: '#1e40af',
  infoBg: '#eff6ff',
  infoBorder: '#bfdbfe',
  white: '#ffffff',
} as const;

export const Spacing = {
  xs: 4,
  sm: 8,
  md: 12,
  lg: 16,
  xl: 24,
  xxl: 32,
} as const;

export const Radius = {
  control: 6,
  card: 8,
} as const;

export const TouchTarget = {
  min: 44,
  button: 48,
} as const;

export const FontFamily = Platform.select({
  web: 'Inter, system-ui, -apple-system, sans-serif',
  default: undefined,
});
