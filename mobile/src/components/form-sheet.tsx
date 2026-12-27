import type { ReactNode } from 'react';
import { KeyboardAvoidingView, Modal, Platform, ScrollView, StyleSheet } from 'react-native';
import { SafeAreaProvider, SafeAreaView } from 'react-native-safe-area-context';

import { ApiError } from '@/api/client';
import { ThemedText } from '@/components/themed-text';
import { ThemedView } from '@/components/themed-view';
import { Spacing } from '@/constants/theme';
import { useTheme } from '@/hooks/use-theme';

type Props = {
  title: string;
  description?: string;
  onClose: () => void;
  /** While saving, the back button / swipe doesn't close it */
  busy?: boolean;
  children: ReactNode;
};

/**
 * A short form that slides up over the screen (a page sheet on iOS, full
 * screen on Android). Render it only while open: closing unmounts it, so
 * the next open starts with an empty form.
 */
export function FormSheet({ title, description, onClose, busy = false, children }: Props) {
  return (
    <Modal
      visible
      animationType="slide"
      presentationStyle="pageSheet"
      // On Android the sheet covers the whole screen; the safe area keeps content clear of the bars
      statusBarTranslucent
      navigationBarTranslucent
      onRequestClose={() => {
        if (!busy) onClose();
      }}>
      {/* A modal is a new window: it needs its own safe-area provider */}
      <SafeAreaProvider>
        <ThemedView style={styles.fill}>
          <SafeAreaView style={styles.fill} edges={['top', 'bottom']}>
            <KeyboardAvoidingView style={styles.fill} behavior={Platform.OS === 'ios' ? 'padding' : 'height'}>
              <ScrollView contentContainerStyle={styles.content} keyboardShouldPersistTaps="handled">
                <ThemedText type="subtitle">{title}</ThemedText>
                {description ? <ThemedText themeColor="textSecondary">{description}</ThemedText> : null}
                {children}
              </ScrollView>
            </KeyboardAvoidingView>
          </SafeAreaView>
        </ThemedView>
      </SafeAreaProvider>
    </Modal>
  );
}

/**
 * The error to show above the buttons: the server's message, unless it is
 * a validation error already shown under one of the form's own fields.
 */
export function FormError({ error, fields }: { error: unknown; fields: string[] }) {
  const theme = useTheme();
  if (!error) return null;

  const apiError = error instanceof ApiError ? error : null;
  if (apiError && fields.some((field) => apiError.fieldError(field))) return null;

  const message = error instanceof Error ? error.message : 'Something went wrong. Try again.';

  return <ThemedText style={{ color: theme.danger }}>{message}</ThemedText>;
}

/** The message for one field, from a 422 */
export function fieldError(error: unknown, field: string): string | undefined {
  return error instanceof ApiError ? error.fieldError(field) : undefined;
}

/** "" or "  " → undefined, so blank optional fields are left out of the request */
export function blankToUndefined(value: string): string | undefined {
  const trimmed = value.trim();

  return trimmed === '' ? undefined : trimmed;
}

const styles = StyleSheet.create({
  fill: { flex: 1 },
  content: { padding: Spacing.four, gap: Spacing.three },
});
