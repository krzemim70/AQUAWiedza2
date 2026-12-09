import { useRouter } from 'expo-router';
import { ScrollView, StyleSheet, Text, View } from 'react-native';

import { EmptyTabState, GuestAccountCard } from '@/components/ui';
import { Colors, FontFamily, Spacing } from '@/constants/theme';
import { useSession } from '@/state/session';

export default function ZapasyScreen() {
  const router = useRouter();
  const { isGuest } = useSession();

  return (
    <ScrollView contentContainerStyle={styles.content}>
      <View style={styles.container}>
        {isGuest ? (
          <GuestAccountCard
            onRegister={() => router.push('/(auth)/register')}
            onLogin={() => router.push('/(auth)/login')}
          />
        ) : null}

        <EmptyTabState
          title="Moje zapasy"
          description="Brak zapisanych zapasów. Zeskanuj pokarm, nawóz lub uzdatniacz, aby śledzić stan opakowań i przypomnienia o kończącym się produkcie.">
          <Text style={styles.note}>
            Skaner kodów EAN i lista zapasów pojawią się w kolejnym etapie aplikacji.
          </Text>
        </EmptyTabState>
      </View>
    </ScrollView>
  );
}

const styles = StyleSheet.create({
  content: {
    flexGrow: 1,
    padding: Spacing.lg,
  },
  container: {
    width: '100%',
    maxWidth: 640,
    alignSelf: 'center',
    gap: Spacing.lg,
  },
  note: {
    color: Colors.textMuted,
    fontSize: 13,
    lineHeight: 18,
    fontFamily: FontFamily,
    marginTop: Spacing.xs,
  },
});
