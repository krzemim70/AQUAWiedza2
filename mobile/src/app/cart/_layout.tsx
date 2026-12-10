import { Stack } from 'expo-router';

import { Colors, FontFamily } from '@/constants/theme';

export default function CartStackLayout() {
  return (
    <Stack
      screenOptions={{
        headerStyle: {
          backgroundColor: Colors.surface,
        },
        headerTitleStyle: {
          color: Colors.text,
          fontSize: 18,
          fontWeight: '600',
          fontFamily: FontFamily,
        },
        headerTintColor: Colors.accent,
        headerShadowVisible: false,
        contentStyle: {
          backgroundColor: Colors.bg,
        },
      }}>
      <Stack.Screen name="index" options={{ title: 'Koszyk' }} />
      <Stack.Screen name="accept-prices" options={{ title: 'Zmiana cen w koszyku' }} />
    </Stack>
  );
}
