import { useState } from 'react';
import { Modal, StyleSheet, Text, View } from 'react-native';

import { Banner, PrimaryButton, SecondaryButton } from '@/components/ui';
import { Colors, FontFamily, Radius, Spacing } from '@/constants/theme';
import { ApiRequestError } from '@/lib/api';
import { mapAccountLevel, PRO_BENEFITS, trialButtonLabel } from '@/lib/proLevel';
import { useSession } from '@/state/session';

/** Jedno wspólne okno dla każdego błędu limitu Free, pokazuje komunikat z API. */
export function LimitSheet() {
  const { limitNotice, dismissLimitNotice, startProTrial, state } = useSession();
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  if (!limitNotice) {
    return null;
  }
  const level = mapAccountLevel(state.user);

  async function start() {
    setBusy(true);
    setError(null);
    try {
      await startProTrial();
    } catch (e) {
      setError(e instanceof ApiRequestError ? e.message : 'Brak połączenia');
    } finally {
      setBusy(false);
    }
  }

  return (
    <Modal transparent animationType="fade" onRequestClose={dismissLimitNotice}>
      <View style={styles.backdrop}>
        <View style={styles.sheet}>
          <Text style={styles.title}>
            {limitNotice.readOnly ? 'Pozycja tylko do odczytu' : 'Limit konta Free'}
          </Text>
          <Text style={styles.text}>{limitNotice.message}</Text>
          {level.kind === 'free' ? (
            <View style={styles.list}>
              <Text style={styles.listTitle}>Pro daje:</Text>
              {PRO_BENEFITS.map((item) => (
                <Text key={item} style={styles.text}>
                  {`• ${item}`}
                </Text>
              ))}
            </View>
          ) : null}
          {error ? <Banner variant="error" message={error} /> : null}
          {level.canStartTrial ? (
            <PrimaryButton
              label={trialButtonLabel(level.trialDays)}
              loading={busy}
              onPress={() => {
                void start();
              }}
            />
          ) : null}
          <SecondaryButton label="Zamknij" onPress={dismissLimitNotice} />
        </View>
      </View>
    </Modal>
  );
}

const styles = StyleSheet.create({
  backdrop: {
    flex: 1,
    backgroundColor: 'rgba(0,0,0,0.4)',
    justifyContent: 'flex-end',
  },
  sheet: {
    backgroundColor: Colors.surface,
    borderTopLeftRadius: Radius.card,
    borderTopRightRadius: Radius.card,
    padding: Spacing.lg,
    gap: Spacing.md,
  },
  title: {
    color: Colors.text,
    fontSize: 18,
    lineHeight: 24,
    fontWeight: '600',
    fontFamily: FontFamily,
  },
  text: {
    color: Colors.textMuted,
    fontSize: 15,
    lineHeight: 22,
    fontFamily: FontFamily,
  },
  list: { gap: Spacing.xs },
  listTitle: {
    color: Colors.text,
    fontSize: 15,
    fontWeight: '600',
    fontFamily: FontFamily,
  },
});
