import { StyleSheet, Text, View } from 'react-native';

import { Colors, FontFamily, Radius, Spacing } from '@/constants/theme';
import { encodeEan13Barcode } from '@/lib/ean13';

type BarSegment = {
  isDark: boolean;
  widthUnits: number;
  isGuard: boolean;
};

function buildSegments(modules: string): BarSegment[] {
  const segments: BarSegment[] = [];
  for (let i = 0; i < modules.length; i += 1) {
    const isDark = modules[i] === '1';
    const isGuard = i < 3 || (i >= 45 && i < 50) || i >= 92;
    const prev = segments[segments.length - 1];
    if (prev && prev.isDark === isDark && prev.isGuard === isGuard) {
      prev.widthUnits += 1;
    } else {
      segments.push({ isDark, widthUnits: 1, isGuard });
    }
  }
  return segments;
}

export function Ean13Barcode({ code }: { code?: string | null }) {
  const encoded = encodeEan13Barcode(code);

  if (!encoded) {
    return <Text style={styles.missingText}>Kod kreskowy EAN-13: brak danych</Text>;
  }

  const segments = buildSegments(encoded.modules);

  return (
    <View
      style={styles.wrapper}
      accessible
      accessibilityLabel={`Kod kreskowy EAN-13: ${encoded.code}`}>
      <View style={styles.barsRow}>
        {segments.map((segment, index) => (
          <View
            key={index}
            style={[
              styles.segment,
              {
                flex: segment.widthUnits,
                height: segment.isGuard ? 82 : 72,
                backgroundColor: segment.isDark ? '#000000' : '#ffffff',
              },
            ]}
          />
        ))}
      </View>
      <Text style={styles.digitsText} selectable>
        {encoded.formattedDigits}
      </Text>
    </View>
  );
}

const styles = StyleSheet.create({
  wrapper: {
    backgroundColor: Colors.white,
    borderWidth: 1,
    borderColor: Colors.border,
    borderRadius: Radius.control,
    paddingHorizontal: Spacing.lg,
    paddingVertical: Spacing.md,
    alignItems: 'center',
    gap: Spacing.sm,
  },
  barsRow: {
    width: '100%',
    maxWidth: 290,
    height: 82,
    flexDirection: 'row',
    alignItems: 'flex-start',
    backgroundColor: Colors.white,
  },
  segment: {
    minWidth: 1,
  },
  digitsText: {
    color: '#000000',
    fontSize: 16,
    fontWeight: '600',
    letterSpacing: 1.5,
    fontVariant: ['tabular-nums'],
    fontFamily: FontFamily,
  },
  missingText: {
    color: Colors.textMuted,
    fontSize: 14,
    lineHeight: 20,
    fontFamily: FontFamily,
  },
});
