import { SymbolView } from 'expo-symbols';
import { useState } from 'react';
import { Pressable, StyleSheet, Text, View } from 'react-native';

import { Banner } from '@/components/ui';
import { Colors, FontFamily, Radius, Spacing, TouchTarget } from '@/constants/theme';
import type {
  EvidenceItem,
  ParameterTrendItem,
  TrendPointItem,
  WaterHintProduct,
  WaterHintsReport,
} from '@/lib/api';
import {
  formatNumberPl,
  formatShortDatePl,
  formatSignedDeltaPl,
  type ReadingEntry,
} from '@/lib/aquarium';
import { displayOrMissing } from '@/lib/plan';

export function MeasurementValuesGrid({ readings }: { readings: ReadingEntry[] }) {
  if (readings.length === 0) {
    return <Text style={styles.mutedText}>brak danych</Text>;
  }

  return (
    <View style={styles.readingsGrid}>
      {readings.map((entry) => (
        <View key={entry.key} style={styles.readingTile}>
          <Text style={styles.readingLabel}>{entry.shortLabel}</Text>
          <Text style={styles.readingValue}>{entry.formattedValue}</Text>
        </View>
      ))}
    </View>
  );
}

export function EvidenceDisclosure({
  evidence,
  label = 'Dlaczego?',
}: {
  evidence: EvidenceItem[];
  label?: string;
}) {
  const [open, setOpen] = useState(false);

  if (evidence.length === 0) {
    return null;
  }

  return (
    <View style={styles.evidenceContainer}>
      <Pressable
        accessibilityRole="button"
        accessibilityState={{ expanded: open }}
        onPress={() => setOpen((prev) => !prev)}
        style={({ pressed }) => [styles.evidenceToggle, pressed && styles.pressed]}>
        <Text style={styles.evidenceToggleText}>{label}</Text>
        <SymbolView
          name={{
            ios: open ? 'chevron.up' : 'chevron.down',
            android: open ? 'expand_less' : 'expand_more',
            web: open ? 'expand_less' : 'expand_more',
          }}
          size={16}
          tintColor={Colors.accent}
        />
      </Pressable>

      {open ? (
        <View style={styles.evidenceList}>
          {evidence.map((item, idx) => (
            <View key={`${item.record_id}-${item.column}-${idx}`} style={styles.evidenceItem}>
              <Text style={styles.evidenceText}>{displayOrMissing(item.text)}</Text>
              <Text style={styles.evidenceMeta}>
                Rekord: {displayOrMissing(item.record_id)} | Partia:{' '}
                {item.batch !== null && item.batch !== undefined
                  ? String(item.batch)
                  : 'brak danych'}{' '}
                | Źródło: {displayOrMissing(item.source)}
              </Text>
            </View>
          ))}
        </View>
      ) : null}
    </View>
  );
}

function WaterHintProductBox({ product }: { product: WaterHintProduct }) {
  return (
    <View style={styles.productBox}>
      <Text style={styles.productLabel}>Warunkowy preparat z bazy wiedzy</Text>
      <Text style={styles.productName}>{displayOrMissing(product.name)}</Text>
      <Text style={styles.productMeta}>
        Źródło: {displayOrMissing(product.source_label)}
        {product.source_ref ? ` (${product.source_ref})` : ''}
      </Text>
      <EvidenceDisclosure evidence={[product.evidence]} label="Dlaczego ten preparat?" />
    </View>
  );
}

export function WaterHintsSection({
  report,
  compact = false,
}: {
  report: WaterHintsReport | null;
  compact?: boolean;
}) {
  if (!report) {
    return (
      <Text style={styles.mutedText}>
        Brak podpowiedzi wody. Zapisz pierwszy pomiar, aby porównać wyniki z obsadą zbiornika.
      </Text>
    );
  }

  const displayedHints = compact ? report.hints.slice(0, 3) : report.hints;
  const shownProductIds = new Set<string>();
  const shownBlockReasons = new Set<string>();

  for (const hint of displayedHints) {
    if (hint.product) {
      shownProductIds.add(hint.product.catalog_id);
    }
    if (hint.product_block_reason) {
      shownBlockReasons.add(hint.product_block_reason);
    }
  }

  const showTopProduct =
    report.product !== null && !shownProductIds.has(report.product.catalog_id);
  const showTopBlockReason =
    report.product_block_reason !== null &&
    report.product_block_reason.trim() !== '' &&
    !shownBlockReasons.has(report.product_block_reason);

  return (
    <View style={styles.hintsList}>
      {report.stale ? (
        <Banner
          variant="info"
          message={`Ostatni pomiar ma ${report.age_in_days} dni. Zapisz świeży odczyt, aby odświeżyć podpowiedzi.`}
        />
      ) : null}

      {displayedHints.length === 0 ? (
        <Text style={styles.mutedText}>Brak uwag dla obecnej obsady i ostatniego pomiaru.</Text>
      ) : (
        displayedHints.map((hint, idx) => (
          <View key={`${hint.parameter}-${idx}`} style={styles.hintCard}>
            <Text style={styles.hintMessage}>{hint.message}</Text>
            {hint.product ? <WaterHintProductBox product={hint.product} /> : null}
            {!hint.product && hint.product_block_reason ? (
              <Text style={styles.blockReason}>{hint.product_block_reason}</Text>
            ) : null}
            <EvidenceDisclosure evidence={hint.evidence} label="Dlaczego?" />
          </View>
        ))
      )}

      {compact && report.hints.length > displayedHints.length ? (
        <Text style={styles.mutedText}>
          Więcej podpowiedzi ({report.hints.length - displayedHints.length}) znajdziesz w szczegółach
          zbiornika.
        </Text>
      ) : null}

      {showTopProduct && report.product ? <WaterHintProductBox product={report.product} /> : null}
      {showTopBlockReason && report.product_block_reason ? (
        <Text style={styles.blockReason}>{report.product_block_reason}</Text>
      ) : null}
    </View>
  );
}

export function ProPlanCard({ title, description }: { title: string; description: string }) {
  return (
    <View style={styles.proCard}>
      <View style={styles.proHeader}>
        <Text style={styles.proTitle}>{title}</Text>
        <View style={styles.proBadge}>
          <Text style={styles.proBadgeText}>Pro</Text>
        </View>
      </View>
      <Text style={styles.proDescription}>{description}</Text>
    </View>
  );
}

export function SimpleTrendChart({ points }: { points: TrendPointItem[] }) {
  if (points.length === 0) {
    return null;
  }

  const values = points.map((p) => p.value);
  const minVal = Math.min(...values);
  const maxVal = Math.max(...values);
  const range = maxVal - minVal;

  const firstDate = formatShortDatePl(points[0]?.measured_at);
  const lastDate = formatShortDatePl(points[points.length - 1]?.measured_at);

  return (
    <View style={styles.chartWrapper}>
      <View style={styles.chartHeader}>
        <Text style={styles.chartScaleText}>Maks.: {formatNumberPl(maxVal, 3)}</Text>
        <Text style={styles.chartScaleText}>Min.: {formatNumberPl(minVal, 3)}</Text>
      </View>

      <View style={styles.chartArea}>
        {points.map((point, index) => {
          const ratio = range === 0 ? 0.55 : (point.value - minVal) / range;
          const barHeight = Math.round(14 + ratio * 76);
          return (
            <View key={`${point.measured_at ?? 'pt'}-${index}`} style={styles.chartBarSlot}>
              <View style={[styles.chartBar, { height: barHeight }]} />
            </View>
          );
        })}
      </View>

      <View style={styles.chartFooter}>
        <Text style={styles.chartAxisText}>{firstDate}</Text>
        <Text style={styles.chartAxisText}>{lastDate}</Text>
      </View>
    </View>
  );
}

export function ParameterTrendCard({ item }: { item: ParameterTrendItem }) {
  return (
    <View style={styles.trendCard}>
      <View style={styles.trendHeader}>
        <Text style={styles.trendTitle}>{item.label}</Text>
        <Text style={styles.trendPointsCount}>Pomiary: {item.point_count}</Text>
      </View>

      {item.mixed_methods ? (
        <Banner variant="warning" message="Pomiary wykonano różnymi metodami." />
      ) : null}

      {!item.enough_data ? (
        <Text style={styles.mutedText}>
          {item.status_message ?? 'Za mało pomiarów do wyznaczenia trendu.'}
        </Text>
      ) : (
        <>
          <View style={styles.trendSummaryRow}>
            <View style={styles.trendMetric}>
              <Text style={styles.trendMetricLabel}>Początek</Text>
              <Text style={styles.trendMetricValue}>{formatNumberPl(item.first_value, 3)}</Text>
            </View>
            <View style={styles.trendMetric}>
              <Text style={styles.trendMetricLabel}>Ostatni</Text>
              <Text style={styles.trendMetricValue}>{formatNumberPl(item.last_value, 3)}</Text>
            </View>
            <View style={styles.trendMetric}>
              <Text style={styles.trendMetricLabel}>Zmiana</Text>
              <Text style={styles.trendMetricValue}>{formatSignedDeltaPl(item.delta)}</Text>
            </View>
          </View>

          <SimpleTrendChart points={item.points} />
        </>
      )}
    </View>
  );
}

export type ChoiceOption<T extends string | number> = {
  value: T;
  label: string;
};

export function ChoiceChipGroup<T extends string | number>({
  options,
  selected,
  onSelect,
}: {
  options: readonly ChoiceOption<T>[];
  selected: T | null;
  onSelect: (value: T) => void;
}) {
  return (
    <View style={styles.chipsRow}>
      {options.map((option) => {
        const isSelected = selected === option.value;
        return (
          <Pressable
            key={String(option.value)}
            accessibilityRole="button"
            accessibilityState={{ selected: isSelected }}
            onPress={() => onSelect(option.value)}
            style={({ pressed }) => [
              styles.chip,
              isSelected && styles.chipSelected,
              pressed && styles.pressed,
            ]}>
            <Text style={[styles.chipText, isSelected && styles.chipTextSelected]}>
              {option.label}
            </Text>
          </Pressable>
        );
      })}
    </View>
  );
}

const styles = StyleSheet.create({
  mutedText: {
    color: Colors.textMuted,
    fontSize: 14,
    lineHeight: 20,
    fontFamily: FontFamily,
  },
  readingsGrid: {
    flexDirection: 'row',
    flexWrap: 'wrap',
    gap: Spacing.sm,
  },
  readingTile: {
    minWidth: 92,
    backgroundColor: Colors.surfaceSubtle,
    borderWidth: 1,
    borderColor: Colors.border,
    borderRadius: Radius.control,
    paddingVertical: Spacing.sm,
    paddingHorizontal: Spacing.md,
    gap: 2,
  },
  readingLabel: {
    color: Colors.textMuted,
    fontSize: 12,
    fontWeight: '500',
    fontFamily: FontFamily,
  },
  readingValue: {
    color: Colors.text,
    fontSize: 16,
    fontWeight: '600',
    fontVariant: ['tabular-nums'],
    fontFamily: FontFamily,
  },
  evidenceContainer: {
    marginTop: Spacing.xs,
  },
  evidenceToggle: {
    minHeight: TouchTarget.min,
    flexDirection: 'row',
    alignItems: 'center',
    alignSelf: 'flex-start',
    gap: Spacing.xs,
    paddingVertical: Spacing.xs,
  },
  evidenceToggleText: {
    color: Colors.accent,
    fontSize: 14,
    fontWeight: '600',
    fontFamily: FontFamily,
  },
  evidenceList: {
    backgroundColor: Colors.surfaceSubtle,
    borderWidth: 1,
    borderColor: Colors.border,
    borderRadius: Radius.control,
    padding: Spacing.md,
    gap: Spacing.sm,
  },
  evidenceItem: {
    gap: 2,
  },
  evidenceText: {
    color: Colors.text,
    fontSize: 13,
    lineHeight: 19,
    fontFamily: FontFamily,
  },
  evidenceMeta: {
    color: Colors.textMuted,
    fontSize: 12,
    lineHeight: 16,
    fontVariant: ['tabular-nums'],
    fontFamily: FontFamily,
  },
  hintsList: {
    gap: Spacing.md,
  },
  hintCard: {
    borderWidth: 1,
    borderColor: Colors.border,
    borderRadius: Radius.control,
    padding: Spacing.md,
    gap: Spacing.xs,
    backgroundColor: Colors.surface,
  },
  hintMessage: {
    color: Colors.text,
    fontSize: 15,
    lineHeight: 22,
    fontFamily: FontFamily,
  },
  productBox: {
    marginTop: Spacing.xs,
    backgroundColor: Colors.accentSoftBg,
    borderWidth: 1,
    borderColor: Colors.accentSoftBorder,
    borderRadius: Radius.control,
    padding: Spacing.md,
    gap: Spacing.xs,
  },
  productLabel: {
    color: Colors.accent,
    fontSize: 12,
    fontWeight: '600',
    fontFamily: FontFamily,
  },
  productName: {
    color: Colors.text,
    fontSize: 15,
    fontWeight: '600',
    fontFamily: FontFamily,
  },
  productMeta: {
    color: Colors.textMuted,
    fontSize: 13,
    lineHeight: 18,
    fontFamily: FontFamily,
  },
  blockReason: {
    color: Colors.textMuted,
    fontSize: 13,
    lineHeight: 18,
    fontFamily: FontFamily,
  },
  proCard: {
    backgroundColor: Colors.accentSoftBg,
    borderWidth: 1,
    borderColor: Colors.accentSoftBorder,
    borderRadius: Radius.card,
    padding: Spacing.lg,
    gap: Spacing.sm,
  },
  proHeader: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'center',
    gap: Spacing.sm,
  },
  proTitle: {
    flex: 1,
    color: Colors.text,
    fontSize: 16,
    lineHeight: 22,
    fontWeight: '600',
    fontFamily: FontFamily,
  },
  proBadge: {
    backgroundColor: Colors.accent,
    borderRadius: Radius.control,
    paddingVertical: 2,
    paddingHorizontal: Spacing.sm,
  },
  proBadgeText: {
    color: Colors.white,
    fontSize: 12,
    fontWeight: '600',
    fontFamily: FontFamily,
  },
  proDescription: {
    color: Colors.text,
    fontSize: 14,
    lineHeight: 20,
    fontFamily: FontFamily,
  },
  trendCard: {
    borderWidth: 1,
    borderColor: Colors.border,
    borderRadius: Radius.control,
    padding: Spacing.md,
    gap: Spacing.sm,
    backgroundColor: Colors.surface,
  },
  trendHeader: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'center',
    gap: Spacing.sm,
  },
  trendTitle: {
    color: Colors.text,
    fontSize: 15,
    fontWeight: '600',
    fontFamily: FontFamily,
  },
  trendPointsCount: {
    color: Colors.textMuted,
    fontSize: 13,
    fontVariant: ['tabular-nums'],
    fontFamily: FontFamily,
  },
  trendSummaryRow: {
    flexDirection: 'row',
    gap: Spacing.sm,
  },
  trendMetric: {
    flex: 1,
    backgroundColor: Colors.surfaceSubtle,
    borderRadius: Radius.control,
    padding: Spacing.sm,
    gap: 2,
  },
  trendMetricLabel: {
    color: Colors.textMuted,
    fontSize: 12,
    fontFamily: FontFamily,
  },
  trendMetricValue: {
    color: Colors.text,
    fontSize: 15,
    fontWeight: '600',
    fontVariant: ['tabular-nums'],
    fontFamily: FontFamily,
  },
  chartWrapper: {
    gap: Spacing.xs,
    marginTop: Spacing.xs,
  },
  chartHeader: {
    flexDirection: 'row',
    justifyContent: 'space-between',
  },
  chartScaleText: {
    color: Colors.textMuted,
    fontSize: 12,
    fontVariant: ['tabular-nums'],
    fontFamily: FontFamily,
  },
  chartArea: {
    height: 96,
    borderLeftWidth: 1,
    borderBottomWidth: 1,
    borderColor: Colors.border,
    paddingHorizontal: Spacing.xs,
    paddingTop: Spacing.xs,
    flexDirection: 'row',
    alignItems: 'flex-end',
    gap: 4,
    backgroundColor: Colors.surfaceSubtle,
  },
  chartBarSlot: {
    flex: 1,
    alignItems: 'center',
    justifyContent: 'flex-end',
    height: '100%',
  },
  chartBar: {
    width: '100%',
    maxWidth: 24,
    backgroundColor: Colors.accent,
    borderTopLeftRadius: 3,
    borderTopRightRadius: 3,
  },
  chartFooter: {
    flexDirection: 'row',
    justifyContent: 'space-between',
  },
  chartAxisText: {
    color: Colors.textMuted,
    fontSize: 12,
    fontVariant: ['tabular-nums'],
    fontFamily: FontFamily,
  },
  chipsRow: {
    flexDirection: 'row',
    flexWrap: 'wrap',
    gap: Spacing.sm,
  },
  chip: {
    minHeight: TouchTarget.min,
    justifyContent: 'center',
    paddingHorizontal: Spacing.md,
    paddingVertical: Spacing.sm,
    borderRadius: Radius.control,
    borderWidth: 1,
    borderColor: Colors.inputBorder,
    backgroundColor: Colors.surface,
  },
  chipSelected: {
    borderColor: Colors.accent,
    backgroundColor: Colors.accentSoftBg,
  },
  chipText: {
    color: Colors.text,
    fontSize: 14,
    fontWeight: '500',
    fontFamily: FontFamily,
  },
  chipTextSelected: {
    color: Colors.accent,
    fontWeight: '600',
  },
  pressed: {
    opacity: 0.75,
  },
});
