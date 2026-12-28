import { useEffect, useState } from 'react';
import { Alert, BackHandler, StyleSheet, View } from 'react-native';

import { ApiError } from '@/api/client';
import { checkServer } from '@/api/endpoints/server';
import { queryClient } from '@/api/query-client';
import { ThemedText } from '@/components/themed-text';
import { Button, TextField } from '@/components/ui';
import { Spacing } from '@/constants/theme';
import { clearQueue, usePassengerQueue } from '@/queue/passenger-queue';
import { BUILT_IN_SERVER, normalizeServer, saveServer, serverLabel, useServer } from '@/server/server';

type Props = {
  /** The server is saved (or unchanged) */
  onDone: () => void;
  /** Back to the login form; left out when no server is set yet */
  onCancel?: () => void;
};

/**
 * The VEMS server address, on the login screen: shown when the app has none,
 * or after "Change". The address is checked (GET /api/v1/ping) before it is
 * saved.
 */
export function ServerForm({ onDone, onCancel }: Props) {
  const current = useServer((state) => state.url);
  const [value, setValue] = useState(current ? serverLabel(current) : '');
  const [checking, setChecking] = useState(false);
  const [error, setError] = useState<string | null>(null);

  // Android's back button goes back to the login form, not out of the app
  useEffect(() => {
    if (!onCancel) return;
    const subscription = BackHandler.addEventListener('hardwareBackPress', () => {
      onCancel();
      return true;
    });

    return () => subscription.remove();
  }, [onCancel]);

  const connect = async () => {
    const result = normalizeServer(value);
    if ('error' in result) {
      setError(result.error);
      return;
    }
    if (result.url === current) {
      onDone();
      return;
    }

    setChecking(true);
    setError(null);
    try {
      await checkServer(result.url);
    } catch (e) {
      setError(e instanceof ApiError ? e.message : 'Something went wrong. Try again.');
      setChecking(false);
      return;
    }
    setChecking(false);

    if (!(await confirmDroppingQueue())) return;

    // Nothing from the old server may reach the new one
    clearQueue();
    queryClient.clear();
    saveServer(result.url);
    onDone();
  };

  return (
    <View style={styles.form}>
      <View style={styles.intro}>
        <ThemedText style={styles.heading}>Connect to VEMS</ThemedText>
        <ThemedText themeColor="textSecondary">
          Enter your VEMS server address. Your transport office can tell you what it is.
        </ThemedText>
      </View>

      <TextField
        label="Server address"
        value={value}
        onChangeText={(text) => {
          setValue(text);
          setError(null);
        }}
        placeholder="vems.rsc-bd.org"
        autoCapitalize="none"
        autoCorrect={false}
        keyboardType="url"
        returnKeyType="go"
        onSubmitEditing={connect}
        error={error ?? undefined}
      />

      <Button title="Connect" onPress={connect} loading={checking} disabled={!value.trim()} />
      {BUILT_IN_SERVER && current !== BUILT_IN_SERVER ? (
        <Button
          title={`Use ${serverLabel(BUILT_IN_SERVER)}`}
          variant="secondary"
          onPress={() => {
            setValue(serverLabel(BUILT_IN_SERVER));
            setError(null);
          }}
        />
      ) : null}
      {onCancel ? <Button title="Cancel" variant="secondary" onPress={onCancel} /> : null}
      {__DEV__ ? (
        <ThemedText type="small" themeColor="textSecondary">
          Development: type http:// in front of a local address, for example http://192.168.0.10:8000.
        </ThemedText>
      ) : null}
    </View>
  );
}

/** Check-ins saved offline for the old server are dropped: ask first */
function confirmDroppingQueue(): Promise<boolean> {
  const waiting = usePassengerQueue.getState().items.length;
  if (waiting === 0) return Promise.resolve(true);

  return new Promise((resolve) => {
    Alert.alert(
      'Change server?',
      `${waiting === 1 ? '1 passenger action was' : `${waiting} passenger actions were`} not sent to the old server. They will be dropped.`,
      [
        { text: 'Cancel', style: 'cancel', onPress: () => resolve(false) },
        { text: 'Change server', style: 'destructive', onPress: () => resolve(true) },
      ],
      { cancelable: true, onDismiss: () => resolve(false) },
    );
  });
}

const styles = StyleSheet.create({
  form: { gap: Spacing.three },
  intro: { gap: Spacing.one },
  heading: { fontSize: 24, lineHeight: 32, fontWeight: 700 },
});
