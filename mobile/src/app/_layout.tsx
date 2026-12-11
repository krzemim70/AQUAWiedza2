import { Stack, useRootNavigationState, useRouter, useSegments } from 'expo-router';
import * as SplashScreen from 'expo-splash-screen';
import { StatusBar } from 'expo-status-bar';
import { SymbolView } from 'expo-symbols';
import { useEffect } from 'react';
import { ActivityIndicator, StyleSheet, Text, View } from 'react-native';
import { SafeAreaProvider, SafeAreaView } from 'react-native-safe-area-context';

import { LimitSheet } from '@/components/limitSheet';
import { PrimaryButton, SecondaryButton } from '@/components/ui';
import { Colors, FontFamily, Spacing } from '@/constants/theme';
import { SessionProvider, useSession } from '@/state/session';
import { resolveNavigationTarget } from '@/state/sessionLogic';

void SplashScreen.preventAutoHideAsync();

function BlockingScreen({
  title,
  description,
  detail,
  actionLabel,
  onAction,
  secondaryActionLabel,
  onSecondaryAction,
}: {
  title: string;
  description: string;
  detail?: string;
  actionLabel?: string;
  onAction?: () => void;
  secondaryActionLabel?: string;
  onSecondaryAction?: () => void;
}) {
  return (
    <SafeAreaView style={styles.gateContainer}>
      <View style={styles.gateContent}>
        <SymbolView
          name={{ ios: 'exclamationmark.circle', android: 'error_outline', web: 'error_outline' }}
          size={40}
          tintColor={Colors.accent}
        />
        <Text style={styles.gateTitle}>{title}</Text>
        <Text style={styles.gateDescription}>{description}</Text>
        {detail ? <Text style={styles.gateDetail}>{detail}</Text> : null}
        {actionLabel && onAction ? (
          <View style={styles.gateAction}>
            <PrimaryButton label={actionLabel} onPress={onAction} />
          </View>
        ) : null}
        {secondaryActionLabel && onSecondaryAction ? (
          <View style={styles.gateAction}>
            <SecondaryButton label={secondaryActionLabel} onPress={onSecondaryAction} />
          </View>
        ) : null}
      </View>
    </SafeAreaView>
  );
}

function RootNavigator() {
  const { state, appVersion, kbBundle, retryBootstrap, enterGuestMode } = useSession();
  const router = useRouter();
  const segments = useSegments();
  const rootNavigationState = useRootNavigationState();

  useEffect(() => {
    if (state.status !== 'loading') {
      void SplashScreen.hideAsync();
    }
  }, [state.status]);

  useEffect(() => {
    if (!rootNavigationState?.key) {
      return;
    }
    const target = resolveNavigationTarget(state.status, segments as readonly string[]);
    if (target) {
      router.replace(target);
    }
  }, [rootNavigationState?.key, state.status, segments, router]);

  if (state.status === 'loading') {
    return (
      <SafeAreaView style={styles.gateContainer}>
        <View style={styles.gateContent}>
          <ActivityIndicator size="large" color={Colors.accent} />
          <Text style={styles.gateDescription}>Sprawdzanie połączenia…</Text>
        </View>
      </SafeAreaView>
    );
  }

  if (state.status === 'blocked_disabled') {
    return (
      <BlockingScreen
        title="Aplikacja jest chwilowo niedostępna"
        description="API aplikacji mobilnej Aikwarium jest obecnie wyłączone. Spróbuj ponownie później."
        actionLabel="Spróbuj ponownie"
        onAction={() => {
          void retryBootstrap();
        }}
      />
    );
  }

  if (state.status === 'blocked_outdated') {
    const minVersion = state.bootstrap?.min_app_version ?? 'brak danych';
    return (
      <BlockingScreen
        title="Wymagana aktualizacja aplikacji"
        description="Zainstalowana wersja aplikacji nie jest już obsługiwana. Zaktualizuj Aikwarium, aby kontynuować."
        detail={`Twoja wersja: ${appVersion}. Wymagana wersja: co najmniej ${minVersion}.`}
      />
    );
  }

  if (state.status === 'bootstrap_error') {
    return (
      <BlockingScreen
        title={state.errorMessage ?? 'Brak połączenia'}
        description="Nie udało się połączyć z serwerem Aikwarium. Sprawdź połączenie z internetem i spróbuj ponownie."
        actionLabel="Spróbuj ponownie"
        onAction={() => {
          void retryBootstrap();
        }}
        secondaryActionLabel={kbBundle ? 'Przeglądaj katalog offline' : undefined}
        onSecondaryAction={kbBundle ? enterGuestMode : undefined}
      />
    );
  }

  const toolHeaderOptions = {
    headerShown: true,
    headerStyle: { backgroundColor: Colors.surface },
    headerTitleStyle: {
      color: Colors.text,
      fontSize: 18,
      fontWeight: '600' as const,
      fontFamily: FontFamily,
    },
    headerTintColor: Colors.accent,
    headerShadowVisible: false,
  };

  return (
    <Stack
      screenOptions={{
        headerShown: false,
        contentStyle: { backgroundColor: Colors.bg },
      }}>
      <Stack.Screen name="index" />
      <Stack.Screen name="(auth)" />
      <Stack.Screen name="(tabs)" />
      <Stack.Screen name="tank" />
      <Stack.Screen name="catalog" />
      <Stack.Screen name="plans" />
      <Stack.Screen name="cart" />
      <Stack.Screen name="orders" />
      <Stack.Screen
        name="watches"
        options={{
          ...toolHeaderOptions,
          title: 'Obserwowane',
        }}
      />
      <Stack.Screen
        name="calendar"
        options={{
          ...toolHeaderOptions,
          title: 'Kalendarz przypomnień',
        }}
      />
      <Stack.Screen
        name="notifications"
        options={{
          ...toolHeaderOptions,
          title: 'Preferencje powiadomień',
        }}
      />
      <Stack.Screen
        name="scanner"
        options={{
          ...toolHeaderOptions,
          title: 'Skanuj produkt',
        }}
      />
      <Stack.Screen
        name="advisor"
        options={{
          ...toolHeaderOptions,
          title: 'Doradca obsady',
        }}
      />
      <Stack.Screen
        name="calculators"
        options={{
          ...toolHeaderOptions,
          title: 'Kalkulatory',
        }}
      />
    </Stack>
  );
}

export default function RootLayout() {
  return (
    <SafeAreaProvider>
      <StatusBar style="dark" />
      <SessionProvider>
        <RootNavigator />
        <LimitSheet />
      </SessionProvider>
    </SafeAreaProvider>
  );
}

const styles = StyleSheet.create({
  gateContainer: {
    flex: 1,
    backgroundColor: Colors.bg,
    justifyContent: 'center',
    padding: Spacing.xl,
  },
  gateContent: {
    alignItems: 'center',
    gap: Spacing.md,
    maxWidth: 420,
    width: '100%',
    alignSelf: 'center',
  },
  gateTitle: {
    color: Colors.text,
    fontSize: 22,
    lineHeight: 28,
    fontWeight: '600',
    textAlign: 'center',
    fontFamily: FontFamily,
  },
  gateDescription: {
    color: Colors.textMuted,
    fontSize: 15,
    lineHeight: 22,
    textAlign: 'center',
    fontFamily: FontFamily,
  },
  gateDetail: {
    color: Colors.text,
    fontSize: 14,
    lineHeight: 20,
    textAlign: 'center',
    fontVariant: ['tabular-nums'],
    fontFamily: FontFamily,
  },
  gateAction: {
    width: '100%',
    marginTop: Spacing.sm,
  },
});
