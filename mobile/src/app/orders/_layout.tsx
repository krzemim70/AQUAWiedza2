import { Stack } from 'expo-router';

import { Colors, FontFamily } from '@/constants/theme';

export default function OrdersStackLayout() {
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
      <Stack.Screen name="index" options={{ title: 'Moje zamówienia' }} />
      <Stack.Screen name="[id]" options={{ title: 'Szczegóły zamówienia' }} />
    </Stack>
  );
}
