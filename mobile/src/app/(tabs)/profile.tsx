import * as Application from 'expo-application';
import { useState } from 'react';
import { Alert, ScrollView, StyleSheet, View } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';

import { useAuth } from '@/auth/store';
import { ThemedText } from '@/components/themed-text';
import { ThemedView } from '@/components/themed-view';
import { Button, Card } from '@/components/ui';
import { Spacing } from '@/constants/theme';
import { humanize } from '@/lib/format';
import { turnOnPush, usePushStatus, type PushStatus } from '@/push/push';
import { usePassengerQueue } from '@/queue/passenger-queue';
import { serverLabel, useServer } from '@/server/server';
import { updateLabel } from '@/updates/app-updates';

const PUSH_TEXT: Record<PushStatus, string> = {
  on: 'On. You get trip and complaint updates on this phone.',
  undetermined: 'Off. Turn them on to hear about approvals, vehicles and cancellations.',
  denied: 'Off. Turn them on in the phone settings for VEMS.',
  error: "Couldn't turn them on. The app tries again the next time it opens.",
  unconfigured: 'Not set up in this build of the app yet.',
  unavailable: 'Only in the installed app, not in Expo Go.',
};

/** Push notifications on this phone, with a way to turn them on */
function PushCard() {
  const { status } = usePushStatus();
  const [busy, setBusy] = useState(false);
  const canTurnOn = status === 'undetermined' || status === 'denied';

  return (
    <Card>
      <ThemedText type="smallBold">Notifications on this phone</ThemedText>
      <ThemedText type="small" themeColor="textSecondary">
        {PUSH_TEXT[status]}
      </ThemedText>
      {canTurnOn ? (
        <Button
          title={status === 'denied' ? 'Open settings' : 'Turn on'}
          variant="secondary"
          loading={busy}
          onPress={async () => {
            setBusy(true);
            await turnOnPush();
            setBusy(false);
          }}
        />
      ) : null}
    </Card>
  );
}

/** Who is logged in, notifications on this phone, and log out */
export default function ProfileScreen() {
  const user = useAuth((state) => state.user);
  const roles = useAuth((state) => state.roles);
  const signOut = useAuth((state) => state.signOut);
  const server = useServer((state) => state.url);
  const [signingOut, setSigningOut] = useState(false);
  const unsynced = usePassengerQueue((state) => state.items.filter((item) => item.userId === user?.id).length);

  const confirmSignOut = () =>
    Alert.alert(
      'Log out?',
      unsynced > 0
        ? `${unsynced === 1 ? '1 passenger update has' : `${unsynced} passenger updates have`} not been sent yet (no connection) and will be lost. You will need your password to log in again.`
        : 'You will need your password to log in again.',
      [
        { text: 'Cancel', style: 'cancel' },
        {
          text: 'Log out',
          style: 'destructive',
          onPress: async () => {
            setSigningOut(true);
            await signOut();
          },
        },
      ],
    );

  const rows: [string, string | null | undefined][] = [
    ['Employee ID', user?.employee_id],
    ['Username', user?.username],
    ['Email', user?.email],
    ['Designation', user?.designation],
    ['Department', user?.department?.name],
    ['Phone', user?.official_phone],
    ['Roles', roles.map(humanize).join(', ')],
  ];

  return (
    <ThemedView style={styles.container}>
      <SafeAreaView style={styles.container} edges={['top']}>
        <ScrollView contentContainerStyle={styles.content}>
          <ThemedText type="subtitle">{user?.name}</ThemedText>
          <Card>
            {rows
              .filter(([, value]) => value)
              .map(([label, value]) => (
                <View key={label} style={styles.row}>
                  <ThemedText type="small" themeColor="textSecondary">
                    {label}
                  </ThemedText>
                  <ThemedText>{value}</ThemedText>
                </View>
              ))}
          </Card>
          <PushCard />
          <Button title="Log out" variant="danger" onPress={confirmSignOut} loading={signingOut} />
          <ThemedText type="small" themeColor="textSecondary" style={styles.footer}>
            {['VEMS ' + (Application.nativeApplicationVersion ?? 'dev'), updateLabel(), serverLabel(server)]
              .filter(Boolean)
              .join(' · ')}
          </ThemedText>
        </ScrollView>
      </SafeAreaView>
    </ThemedView>
  );
}

const styles = StyleSheet.create({
  container: { flex: 1 },
  content: { padding: Spacing.three, gap: Spacing.three },
  row: { gap: Spacing.half },
  footer: { textAlign: 'center' },
});
