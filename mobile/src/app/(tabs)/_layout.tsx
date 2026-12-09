import { Tabs } from 'expo-router/js-tabs';
import { SymbolView } from 'expo-symbols';

import { Colors, FontFamily } from '@/constants/theme';

export default function TabsLayout() {
  return (
    <Tabs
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
        headerShadowVisible: false,
        sceneStyle: {
          backgroundColor: Colors.bg,
        },
        tabBarActiveTintColor: Colors.accent,
        tabBarInactiveTintColor: Colors.textMuted,
        tabBarStyle: {
          backgroundColor: Colors.surface,
          borderTopColor: Colors.border,
          borderTopWidth: 1,
          minHeight: 60,
        },
        tabBarLabelStyle: {
          fontSize: 12,
          fontWeight: '500',
          fontFamily: FontFamily,
        },
      }}>
      <Tabs.Screen
        name="pulpit"
        options={{
          title: 'Pulpit',
          tabBarLabel: 'Pulpit',
          tabBarIcon: ({ color, focused }) => (
            <SymbolView
              name={{
                ios: focused ? 'house.fill' : 'house',
                android: 'home',
                web: 'home',
              }}
              size={22}
              tintColor={color}
            />
          ),
        }}
      />
      <Tabs.Screen
        name="zbiorniki"
        options={{
          title: 'Zbiorniki',
          tabBarLabel: 'Zbiorniki',
          tabBarIcon: ({ color, focused }) => (
            <SymbolView
              name={{
                ios: focused ? 'fish.circle.fill' : 'fish.circle',
                android: 'water_drop',
                web: 'water_drop',
              }}
              size={22}
              tintColor={color}
            />
          ),
        }}
      />
      <Tabs.Screen
        name="zapasy"
        options={{
          title: 'Zapasy',
          tabBarLabel: 'Zapasy',
          tabBarIcon: ({ color, focused }) => (
            <SymbolView
              name={{
                ios: focused ? 'archivebox.fill' : 'archivebox',
                android: 'inventory_2',
                web: 'inventory_2',
              }}
              size={22}
              tintColor={color}
            />
          ),
        }}
      />
      <Tabs.Screen
        name="asystent"
        options={{
          title: 'Asystent',
          tabBarLabel: 'Asystent',
          tabBarIcon: ({ color, focused }) => (
            <SymbolView
              name={{
                ios: focused ? 'message.fill' : 'message',
                android: 'chat',
                web: 'chat',
              }}
              size={22}
              tintColor={color}
            />
          ),
        }}
      />
      <Tabs.Screen
        name="konto"
        options={{
          title: 'Konto',
          tabBarLabel: 'Konto',
          tabBarIcon: ({ color, focused }) => (
            <SymbolView
              name={{
                ios: focused ? 'person.crop.circle.fill' : 'person.crop.circle',
                android: 'account_circle',
                web: 'account_circle',
              }}
              size={22}
              tintColor={color}
            />
          ),
        }}
      />
    </Tabs>
  );
}
