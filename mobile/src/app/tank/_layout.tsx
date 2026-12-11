import { Stack } from 'expo-router';

import { Colors, FontFamily } from '@/constants/theme';

export default function TankStackLayout() {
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
      <Stack.Screen name="[id]/index" options={{ title: 'Zbiornik' }} />
      <Stack.Screen name="[id]/measure" options={{ title: 'Szybki pomiar' }} />
      <Stack.Screen name="[id]/journal" options={{ title: 'Dziennik zbiornika' }} />
    </Stack>
  );
}
