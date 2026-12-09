import { useRouter } from 'expo-router';
import { ScrollView, StyleSheet, Text, View } from 'react-native';

import { EmptyTabState, LinkButton } from '@/components/ui';
import { Colors, FontFamily, Radius, Spacing } from '@/constants/theme';
import { useSession } from '@/state/session';

const PLANNED_TASKS = ['Dobierz ryby', 'Zapisz pomiar', 'Sprawdź zapas', 'Utwórz plan'];

export default function AsystentScreen() {
  const router = useRouter();
  const { isGuest } = useSession();

  return (
    <ScrollView contentContainerStyle={styles.content}>
      <View style={styles.container}>
        <EmptyTabState
          title="Asystent"
          description="Zadawaj pytania o dobór obsady, zgodność gatunków, pomiary wody i zapasy. Wszystkie odpowiedzi opierają się na zweryfikowanej bazie wiedzy Aikwarium.">
          <View style={styles.tasksList}>
            {PLANNED_TASKS.map((task) => (
              <View key={task} style={styles.taskBadge}>
                <Text style={styles.taskBadgeText}>{task}</Text>
              </View>
            ))}
          </View>
          <Text style={styles.note}>
            Funkcje Asystenta pojawią się w kolejnym etapie aplikacji.
          </Text>
          {isGuest ? (
            <View style={styles.guestHint}>
              <Text style={styles.guestHintText}>
                Asystent będzie dostępny po założeniu bezpłatnego konta Free.
              </Text>
              <LinkButton
                label="Załóż konto"
                onPress={() => router.push('/(auth)/register')}
              />
            </View>
          ) : null}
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
  tasksList: {
    flexDirection: 'row',
    flexWrap: 'wrap',
    gap: Spacing.sm,
    marginTop: Spacing.xs,
  },
  taskBadge: {
    backgroundColor: Colors.surfaceSubtle,
    borderWidth: 1,
    borderColor: Colors.border,
    borderRadius: Radius.control,
    paddingVertical: Spacing.sm,
    paddingHorizontal: Spacing.md,
  },
  taskBadgeText: {
    color: Colors.text,
    fontSize: 14,
    fontWeight: '500',
    fontFamily: FontFamily,
  },
  note: {
    color: Colors.textMuted,
    fontSize: 13,
    lineHeight: 18,
    fontFamily: FontFamily,
    marginTop: Spacing.xs,
  },
  guestHint: {
    marginTop: Spacing.sm,
    paddingTop: Spacing.md,
    borderTopWidth: 1,
    borderTopColor: Colors.border,
    gap: Spacing.xs,
    alignItems: 'flex-start',
  },
  guestHintText: {
    color: Colors.textMuted,
    fontSize: 14,
    lineHeight: 20,
    fontFamily: FontFamily,
  },
});
