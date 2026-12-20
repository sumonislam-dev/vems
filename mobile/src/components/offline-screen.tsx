import { useState } from 'react';
import { StyleSheet } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';

import { useAuth } from '@/auth/store';
import { ThemedText } from '@/components/themed-text';
import { ThemedView } from '@/components/themed-view';
import { Button } from '@/components/ui';
import { Spacing } from '@/constants/theme';

/** A saved login, but the server can't be reached at start: retry or log out */
export function OfflineScreen() {
  const restore = useAuth((state) => state.restore);
  const clearSession = useAuth((state) => state.clearSession);
  const [retrying, setRetrying] = useState(false);

  const retry = async () => {
    setRetrying(true);
    await restore();
    setRetrying(false);
  };

  return (
    <ThemedView style={styles.container}>
      <SafeAreaView style={styles.content}>
        <ThemedText type="subtitle">Can&apos;t reach VEMS</ThemedText>
        <ThemedText themeColor="textSecondary">
          Check your internet connection. You are still logged in on this phone.
        </ThemedText>
        <Button title="Try again" onPress={retry} loading={retrying} />
        <Button title="Log out" variant="secondary" onPress={() => void clearSession()} />
      </SafeAreaView>
    </ThemedView>
  );
}

const styles = StyleSheet.create({
  container: { flex: 1 },
  content: { flex: 1, justifyContent: 'center', padding: Spacing.four, gap: Spacing.three },
});
