import * as Updates from 'expo-updates';
import { useEffect, useState } from 'react';
import { AppState, StyleSheet } from 'react-native';

import { ThemedText } from '@/components/themed-text';
import { Button, Card } from '@/components/ui';
import { Spacing } from '@/constants/theme';

/**
 * Over-the-air updates (expo-updates, published with `eas update`).
 *
 * The app checks at every cold start and downloads in the background
 * (`checkAutomatically: ON_LOAD` in app.json); a downloaded update is used
 * at the next cold start. Drivers often leave the app open for days, so it
 * also checks when the app comes back to the front, at most every few
 * hours. It never restarts on its own: UpdateBanner offers a restart, so
 * nobody loses a half-filled form.
 *
 * Does nothing in development and Expo Go, and while the build has no
 * update URL (`isEnabled` is false until `eas update:configure` has run).
 */

const CHECK_EVERY_MS = 4 * 60 * 60 * 1000;

// The cold start check has just run
let lastCheck = Date.now();

const active = Updates.isEnabled && !__DEV__;

/** Mounted once, in the root layout */
export function useUpdateChecks(): void {
  useEffect(() => {
    if (!active) return;

    const subscription = AppState.addEventListener('change', (state) => {
      if (state !== 'active' || Date.now() - lastCheck < CHECK_EVERY_MS) return;
      lastCheck = Date.now();
      void downloadIfAvailable();
    });

    return () => subscription.remove();
  }, []);
}

async function downloadIfAvailable(): Promise<void> {
  try {
    const result = await Updates.checkForUpdateAsync();
    if (result.isAvailable) {
      await Updates.fetchUpdateAsync();
    }
  } catch {
    // Offline or the update server failed: the next check tries again
  }
}

/** On Home: a downloaded update, with a button to restart into it */
export function UpdateBanner() {
  const { isUpdatePending } = Updates.useUpdates();
  const [restarting, setRestarting] = useState(false);

  if (!active || !isUpdatePending) return null;

  const restart = async () => {
    setRestarting(true);
    try {
      await Updates.reloadAsync();
    } catch {
      setRestarting(false);
    }
  };

  return (
    <Card style={styles.banner}>
      <ThemedText type="smallBold">A new version of the app is ready</ThemedText>
      <ThemedText type="small" themeColor="textSecondary">
        Restart the app to use it. It takes a few seconds.
      </ThemedText>
      <Button title="Restart now" onPress={restart} loading={restarting} />
    </Card>
  );
}

/** For Profile: which JavaScript the app runs, or null in development */
export function updateLabel(): string | null {
  if (!active) return null;

  const running = Updates.isEmbeddedLaunch ? 'built-in version' : `update ${Updates.updateId?.slice(0, 8) ?? ''}`;

  return Updates.channel ? `${running} (${Updates.channel})` : running;
}

const styles = StyleSheet.create({
  banner: { gap: Spacing.two },
});
