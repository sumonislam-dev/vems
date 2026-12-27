import type { ReactNode, Ref } from 'react';
import {
  ActivityIndicator,
  Pressable,
  StyleSheet,
  TextInput,
  View,
  type TextInputInstance,
  type TextInputProps,
  type ViewProps,
} from 'react-native';

import { ThemedText } from '@/components/themed-text';
import { Spacing } from '@/constants/theme';
import { useTheme } from '@/hooks/use-theme';

/** Shared building blocks, so every screen looks the same */

export function Card({ style, ...rest }: ViewProps) {
  const theme = useTheme();

  return <View style={[styles.card, { backgroundColor: theme.backgroundElement }, style]} {...rest} />;
}

type ButtonProps = {
  title: string;
  onPress: () => void;
  variant?: 'primary' | 'secondary' | 'danger';
  loading?: boolean;
  disabled?: boolean;
};

export function Button({ title, onPress, variant = 'primary', loading = false, disabled = false }: ButtonProps) {
  const theme = useTheme();
  const background = variant === 'primary' ? theme.primary : variant === 'danger' ? theme.danger : theme.backgroundSelected;
  const color = variant === 'secondary' ? theme.text : theme.onPrimary;

  return (
    <Pressable
      accessibilityRole="button"
      accessibilityState={{ disabled: disabled || loading, busy: loading }}
      disabled={disabled || loading}
      onPress={onPress}
      style={({ pressed }) => [
        styles.button,
        { backgroundColor: background, opacity: disabled ? 0.5 : pressed ? 0.8 : 1 },
      ]}>
      {loading ? <ActivityIndicator color={color} /> : <ThemedText style={[styles.buttonText, { color }]}>{title}</ThemedText>}
    </Pressable>
  );
}

type TextFieldProps = TextInputProps & { label: string; error?: string; ref?: Ref<TextInputInstance> };

export function TextField({ label, error, style, ref, ...rest }: TextFieldProps) {
  const theme = useTheme();

  return (
    <View style={styles.field}>
      <ThemedText type="smallBold">{label}</ThemedText>
      <TextInput
        ref={ref}
        placeholderTextColor={theme.textSecondary}
        style={[
          styles.input,
          { color: theme.text, backgroundColor: theme.background, borderColor: error ? theme.danger : theme.border },
          style,
        ]}
        {...rest}
      />
      {error ? <ThemedText type="small" style={{ color: theme.danger }}>{error}</ThemedText> : null}
    </View>
  );
}

/** A full-width message: an error with an optional retry, or an empty list */
export function Message({ text, onRetry, tone = 'info' }: { text: string; onRetry?: () => void; tone?: 'info' | 'error' }) {
  const theme = useTheme();

  return (
    <View style={styles.message}>
      <ThemedText style={{ color: tone === 'error' ? theme.danger : theme.textSecondary, textAlign: 'center' }}>
        {text}
      </ThemedText>
      {onRetry ? <Button title="Try again" variant="secondary" onPress={onRetry} /> : null}
    </View>
  );
}

export function Loading() {
  const theme = useTheme();

  return (
    <View style={styles.message}>
      <ActivityIndicator color={theme.primary} />
    </View>
  );
}

const STATUS_COLORS: Record<string, string> = {
  pending: '#B54708',
  approved: '#027A48',
  assigned: '#175CD3',
  in_progress: '#6941C6',
  completed: '#344054',
  rejected: '#B42318',
  cancelled: '#667085',
  // passenger statuses (pending and completed shared with trips)
  boarded: '#175CD3',
  no_show: '#B42318',
  // attendance day statuses
  not_checked_in: '#667085',
  checked_in: '#027A48',
  on_break: '#B54708',
  checked_out: '#344054',
  // complaint statuses
  open: '#B54708',
  in_review: '#175CD3',
  resolved: '#027A48',
  closed: '#667085',
};

export function StatusBadge({ status, label }: { status: string; label: ReactNode }) {
  const color = STATUS_COLORS[status] ?? '#667085';

  return (
    <View style={[styles.badge, { borderColor: color }]}>
      <ThemedText type="smallBold" style={{ color }}>
        {label}
      </ThemedText>
    </View>
  );
}

const styles = StyleSheet.create({
  card: {
    borderRadius: Spacing.three,
    padding: Spacing.three,
    gap: Spacing.two,
  },
  button: {
    minHeight: 48,
    borderRadius: Spacing.three,
    paddingHorizontal: Spacing.four,
    alignItems: 'center',
    justifyContent: 'center',
  },
  buttonText: {
    fontWeight: 700,
  },
  field: {
    gap: Spacing.one,
  },
  input: {
    minHeight: 48,
    borderWidth: 1,
    borderRadius: Spacing.two,
    paddingHorizontal: Spacing.three,
    fontSize: 16,
  },
  message: {
    padding: Spacing.four,
    gap: Spacing.three,
    alignItems: 'center',
  },
  badge: {
    borderWidth: 1,
    borderRadius: 999,
    paddingHorizontal: Spacing.two,
    alignSelf: 'flex-start',
  },
});
