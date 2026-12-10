import { Stack } from 'expo-router';

import { Colors, FontFamily } from '@/constants/theme';

export default function PlansStackLayout() {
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
      <Stack.Screen name="index" options={{ title: 'Plany akwarium' }} />
      <Stack.Screen name="[id]/index" options={{ title: 'Szczegóły planu' }} />
      <Stack.Screen name="[id]/simulate" options={{ title: 'Symulacja obsady' }} />
      <Stack.Screen name="[id]/shopping-list" options={{ title: 'Lista zakupów planu' }} />
    </Stack>
  );
}
