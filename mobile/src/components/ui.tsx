import { SymbolView } from 'expo-symbols';
import type { ReactNode } from 'react';
import {
  ActivityIndicator,
  Pressable,
  StyleSheet,
  Text,
  TextInput,
  View,
  type KeyboardTypeOptions,
  type TextInputProps,
} from 'react-native';

import { Colors, FontFamily, Radius, Spacing, TouchTarget } from '@/constants/theme';

type ButtonProps = {
  label: string;
  onPress: () => void;
  loading?: boolean;
  accessibilityLabel?: string;
};

export function PrimaryButton({ label, onPress, loading = false, accessibilityLabel }: ButtonProps) {
  return (
    <Pressable
      accessibilityRole="button"
      accessibilityLabel={accessibilityLabel ?? label}
      accessibilityState={{ busy: loading }}
      onPress={() => {
        if (!loading) {
          onPress();
        }
      }}
      style={({ pressed }) => [
        styles.buttonBase,
        styles.primaryButton,
        pressed && !loading && styles.primaryButtonPressed,
      ]}>
      {loading ? <ActivityIndicator size="small" color={Colors.white} /> : null}
      <Text style={styles.primaryButtonText}>{label}</Text>
    </Pressable>
  );
}

export function SecondaryButton({
  label,
  onPress,
  loading = false,
  accessibilityLabel,
}: ButtonProps) {
  return (
    <Pressable
      accessibilityRole="button"
      accessibilityLabel={accessibilityLabel ?? label}
      accessibilityState={{ busy: loading }}
      onPress={() => {
        if (!loading) {
          onPress();
        }
      }}
      style={({ pressed }) => [
        styles.buttonBase,
        styles.secondaryButton,
        pressed && !loading && styles.secondaryButtonPressed,
      ]}>
      {loading ? <ActivityIndicator size="small" color={Colors.text} /> : null}
      <Text style={styles.secondaryButtonText}>{label}</Text>
    </Pressable>
  );
}

export function DestructiveButton({
  label,
  onPress,
  loading = false,
  variant = 'solid',
  accessibilityLabel,
}: ButtonProps & { variant?: 'solid' | 'outline' }) {
  const isSolid = variant === 'solid';

  return (
    <Pressable
      accessibilityRole="button"
      accessibilityLabel={accessibilityLabel ?? label}
      accessibilityState={{ busy: loading }}
      onPress={() => {
        if (!loading) {
          onPress();
        }
      }}
      style={({ pressed }) => [
        styles.buttonBase,
        isSolid ? styles.destructiveSolid : styles.destructiveOutline,
        pressed && !loading && (isSolid ? styles.destructiveSolidPressed : styles.destructiveOutlinePressed),
      ]}>
      {loading ? (
        <ActivityIndicator size="small" color={isSolid ? Colors.white : Colors.danger} />
      ) : null}
      <Text style={isSolid ? styles.destructiveSolidText : styles.destructiveOutlineText}>
        {label}
      </Text>
    </Pressable>
  );
}

export function LinkButton({
  label,
  onPress,
}: {
  label: string;
  onPress: () => void;
}) {
  return (
    <Pressable
      accessibilityRole="link"
      onPress={onPress}
      style={({ pressed }) => [styles.linkButton, pressed && styles.pressedOpacity]}>
      <Text style={styles.linkButtonText}>{label}</Text>
    </Pressable>
  );
}

type TextFieldProps = {
  label: string;
  value: string;
  onChangeText: (text: string) => void;
  placeholder?: string;
  hint?: string;
  error?: string | null;
  secureTextEntry?: boolean;
  keyboardType?: KeyboardTypeOptions;
  autoCapitalize?: TextInputProps['autoCapitalize'];
  autoComplete?: TextInputProps['autoComplete'];
  textContentType?: TextInputProps['textContentType'];
  returnKeyType?: TextInputProps['returnKeyType'];
  onSubmitEditing?: () => void;
  multiline?: boolean;
  numberOfLines?: number;
};

export function TextField({
  label,
  value,
  onChangeText,
  placeholder,
  hint,
  error,
  secureTextEntry,
  keyboardType,
  autoCapitalize = 'sentences',
  autoComplete,
  textContentType,
  returnKeyType,
  onSubmitEditing,
  multiline,
  numberOfLines,
}: TextFieldProps) {
  return (
    <View style={styles.fieldGroup}>
      <Text style={styles.fieldLabel}>{label}</Text>
      <TextInput
        value={value}
        onChangeText={onChangeText}
        placeholder={placeholder}
        placeholderTextColor={Colors.textMuted}
        secureTextEntry={secureTextEntry}
        keyboardType={keyboardType}
        autoCapitalize={autoCapitalize}
        autoComplete={autoComplete}
        textContentType={textContentType}
        returnKeyType={returnKeyType}
        onSubmitEditing={onSubmitEditing}
        multiline={multiline}
        numberOfLines={numberOfLines}
        textAlignVertical={multiline ? 'top' : 'center'}
        style={[
          styles.input,
          multiline ? styles.inputMultiline : null,
          error ? styles.inputError : null,
        ]}
      />
      {hint && !error ? <Text style={styles.fieldHint}>{hint}</Text> : null}
      {error ? (
        <View style={styles.fieldErrorRow}>
          <SymbolView
            name={{ ios: 'exclamationmark.circle', android: 'error_outline', web: 'error_outline' }}
            size={16}
            tintColor={Colors.danger}
          />
          <Text style={styles.fieldErrorText}>{error}</Text>
        </View>
      ) : null}
    </View>
  );
}

type CheckboxFieldProps = {
  checked: boolean;
  onToggle: () => void;
  label: string;
  linkLabel?: string;
  onLinkPress?: () => void;
  error?: string | null;
};

export function CheckboxField({
  checked,
  onToggle,
  label,
  linkLabel,
  onLinkPress,
  error,
}: CheckboxFieldProps) {
  return (
    <View style={styles.checkboxWrapper}>
      <View style={styles.checkboxRow}>
        <Pressable
          accessibilityRole="checkbox"
          accessibilityState={{ checked }}
          accessibilityLabel={label}
          onPress={onToggle}
          style={styles.checkboxHitArea}>
          <View style={[styles.checkboxBox, checked && styles.checkboxBoxChecked]}>
            {checked ? (
              <SymbolView
                name={{ ios: 'checkmark', android: 'check', web: 'check' }}
                size={14}
                tintColor={Colors.white}
              />
            ) : null}
          </View>
        </Pressable>
        <View style={styles.checkboxLabelColumn}>
          <Pressable onPress={onToggle} style={styles.checkboxTextTap}>
            <Text style={styles.checkboxLabel}>{label}</Text>
          </Pressable>
          {linkLabel && onLinkPress ? (
            <Pressable
              accessibilityRole="link"
              onPress={onLinkPress}
              style={({ pressed }) => [styles.inlineLinkTap, pressed && styles.pressedOpacity]}>
              <Text style={styles.inlineLinkText}>{linkLabel}</Text>
            </Pressable>
          ) : null}
        </View>
      </View>
      {error ? (
        <View style={styles.fieldErrorRow}>
          <SymbolView
            name={{ ios: 'exclamationmark.circle', android: 'error_outline', web: 'error_outline' }}
            size={16}
            tintColor={Colors.danger}
          />
          <Text style={styles.fieldErrorText}>{error}</Text>
        </View>
      ) : null}
    </View>
  );
}

type BannerVariant = 'error' | 'success' | 'info' | 'warning';

const BANNER_COLORS: Record<
  BannerVariant,
  {
    bg: string;
    border: string;
    text: string;
    ios: 'exclamationmark.circle' | 'checkmark.circle' | 'info.circle';
    android: 'error_outline' | 'check_circle' | 'info' | 'warning';
  }
> = {
  error: {
    bg: Colors.dangerBg,
    border: Colors.dangerBorder,
    text: Colors.danger,
    ios: 'exclamationmark.circle',
    android: 'error_outline',
  },
  success: {
    bg: Colors.successBg,
    border: Colors.successBorder,
    text: Colors.success,
    ios: 'checkmark.circle',
    android: 'check_circle',
  },
  info: {
    bg: Colors.infoBg,
    border: Colors.infoBorder,
    text: Colors.info,
    ios: 'info.circle',
    android: 'info',
  },
  warning: {
    bg: Colors.warningBg,
    border: Colors.warningBorder,
    text: Colors.warning,
    ios: 'exclamationmark.circle',
    android: 'warning',
  },
};

export function Banner({ variant, message }: { variant: BannerVariant; message: string }) {
  const palette = BANNER_COLORS[variant];

  return (
    <View
      accessibilityRole="alert"
      style={[
        styles.banner,
        {
          backgroundColor: palette.bg,
          borderColor: palette.border,
        },
      ]}>
      <SymbolView
        name={{ ios: palette.ios, android: palette.android, web: palette.android }}
        size={18}
        tintColor={palette.text}
        style={styles.bannerIcon}
      />
      <Text style={[styles.bannerText, { color: palette.text }]}>{message}</Text>
    </View>
  );
}

export function GuestAccountCard({
  onRegister,
  onLogin,
}: {
  onRegister: () => void;
  onLogin: () => void;
}) {
  return (
    <View style={styles.guestCard}>
      <Text style={styles.guestCardTitle}>
        Załóż konto, żeby zapisać akwarium i dostać prognozę zapasów
      </Text>
      <Text style={styles.guestCardBody}>
        Bezpłatne konto Free pozwala zapisać zbiornik, wpisywać pomiary wody i kontrolować zapasy na
        jednym koncie.
      </Text>
      <View style={styles.guestCardActions}>
        <PrimaryButton label="Załóż konto" onPress={onRegister} />
        <LinkButton label="Masz już konto? Zaloguj się" onPress={onLogin} />
      </View>
    </View>
  );
}

export function EmptyTabState({
  title,
  description,
  children,
}: {
  title: string;
  description: string;
  children?: ReactNode;
}) {
  return (
    <View style={styles.emptyCard}>
      <Text style={styles.emptyTitle}>{title}</Text>
      <Text style={styles.emptyDescription}>{description}</Text>
      {children}
    </View>
  );
}

const styles = StyleSheet.create({
  buttonBase: {
    minHeight: TouchTarget.button,
    borderRadius: Radius.control,
    paddingHorizontal: Spacing.lg,
    flexDirection: 'row',
    alignItems: 'center',
    justifyContent: 'center',
    gap: Spacing.sm,
  },
  primaryButton: {
    backgroundColor: Colors.accent,
  },
  primaryButtonPressed: {
    backgroundColor: Colors.accentPressed,
  },
  primaryButtonText: {
    color: Colors.white,
    fontSize: 16,
    fontWeight: '600',
    fontFamily: FontFamily,
  },
  secondaryButton: {
    backgroundColor: Colors.surface,
    borderWidth: 1,
    borderColor: Colors.inputBorder,
  },
  secondaryButtonPressed: {
    backgroundColor: Colors.surfaceSubtle,
  },
  secondaryButtonText: {
    color: Colors.text,
    fontSize: 16,
    fontWeight: '500',
    fontFamily: FontFamily,
  },
  destructiveSolid: {
    backgroundColor: Colors.danger,
  },
  destructiveSolidPressed: {
    backgroundColor: Colors.dangerPressed,
  },
  destructiveSolidText: {
    color: Colors.white,
    fontSize: 16,
    fontWeight: '600',
    fontFamily: FontFamily,
  },
  destructiveOutline: {
    backgroundColor: Colors.surface,
    borderWidth: 1,
    borderColor: Colors.danger,
  },
  destructiveOutlinePressed: {
    backgroundColor: Colors.dangerBg,
  },
  destructiveOutlineText: {
    color: Colors.danger,
    fontSize: 16,
    fontWeight: '500',
    fontFamily: FontFamily,
  },
  linkButton: {
    minHeight: TouchTarget.min,
    justifyContent: 'center',
    alignItems: 'center',
    paddingHorizontal: Spacing.sm,
  },
  linkButtonText: {
    color: Colors.accent,
    fontSize: 15,
    fontWeight: '500',
    textDecorationLine: 'underline',
    fontFamily: FontFamily,
  },
  pressedOpacity: {
    opacity: 0.7,
  },
  fieldGroup: {
    gap: Spacing.xs,
  },
  fieldLabel: {
    color: Colors.text,
    fontSize: 14,
    fontWeight: '500',
    fontFamily: FontFamily,
  },
  input: {
    minHeight: TouchTarget.button,
    borderWidth: 1,
    borderColor: Colors.inputBorder,
    borderRadius: Radius.control,
    backgroundColor: Colors.surface,
    paddingHorizontal: Spacing.md,
    fontSize: 16,
    color: Colors.text,
    fontFamily: FontFamily,
  },
  inputMultiline: {
    minHeight: 112,
    paddingVertical: Spacing.sm,
  },
  inputError: {
    borderColor: Colors.danger,
  },
  fieldHint: {
    color: Colors.textMuted,
    fontSize: 13,
    lineHeight: 18,
    fontFamily: FontFamily,
  },
  fieldErrorRow: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: Spacing.xs,
    marginTop: 2,
  },
  fieldErrorText: {
    flex: 1,
    color: Colors.danger,
    fontSize: 13,
    lineHeight: 18,
    fontFamily: FontFamily,
  },
  checkboxWrapper: {
    gap: Spacing.xs,
  },
  checkboxRow: {
    flexDirection: 'row',
    alignItems: 'flex-start',
  },
  checkboxHitArea: {
    minWidth: TouchTarget.min,
    minHeight: TouchTarget.min,
    justifyContent: 'center',
    alignItems: 'flex-start',
    paddingTop: 2,
  },
  checkboxBox: {
    width: 22,
    height: 22,
    borderRadius: 4,
    borderWidth: 1.5,
    borderColor: Colors.inputBorder,
    backgroundColor: Colors.surface,
    justifyContent: 'center',
    alignItems: 'center',
  },
  checkboxBoxChecked: {
    backgroundColor: Colors.accent,
    borderColor: Colors.accent,
  },
  checkboxLabelColumn: {
    flex: 1,
    paddingTop: 10,
    gap: Spacing.xs,
  },
  checkboxTextTap: {
    minHeight: 24,
    justifyContent: 'center',
  },
  checkboxLabel: {
    color: Colors.text,
    fontSize: 15,
    lineHeight: 22,
    fontFamily: FontFamily,
  },
  inlineLinkTap: {
    minHeight: TouchTarget.min,
    justifyContent: 'center',
    alignSelf: 'flex-start',
  },
  inlineLinkText: {
    color: Colors.accent,
    fontSize: 14,
    fontWeight: '500',
    textDecorationLine: 'underline',
    fontFamily: FontFamily,
  },
  banner: {
    flexDirection: 'row',
    alignItems: 'flex-start',
    gap: Spacing.sm,
    padding: Spacing.md,
    borderRadius: Radius.card,
    borderWidth: 1,
  },
  bannerIcon: {
    marginTop: 2,
  },
  bannerText: {
    flex: 1,
    fontSize: 14,
    lineHeight: 20,
    fontFamily: FontFamily,
  },
  guestCard: {
    backgroundColor: Colors.surface,
    borderWidth: 1,
    borderColor: Colors.border,
    borderRadius: Radius.card,
    padding: Spacing.lg,
    gap: Spacing.md,
  },
  guestCardTitle: {
    color: Colors.text,
    fontSize: 18,
    lineHeight: 24,
    fontWeight: '600',
    fontFamily: FontFamily,
  },
  guestCardBody: {
    color: Colors.textMuted,
    fontSize: 15,
    lineHeight: 22,
    fontFamily: FontFamily,
  },
  guestCardActions: {
    gap: Spacing.sm,
    marginTop: Spacing.xs,
  },
  emptyCard: {
    backgroundColor: Colors.surface,
    borderWidth: 1,
    borderColor: Colors.border,
    borderRadius: Radius.card,
    padding: Spacing.lg,
    gap: Spacing.sm,
  },
  emptyTitle: {
    color: Colors.text,
    fontSize: 18,
    lineHeight: 24,
    fontWeight: '600',
    fontFamily: FontFamily,
  },
  emptyDescription: {
    color: Colors.textMuted,
    fontSize: 15,
    lineHeight: 22,
    fontFamily: FontFamily,
  },
});
