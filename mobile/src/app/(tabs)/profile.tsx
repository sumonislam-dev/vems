import * as Application from 'expo-application';
import { useState } from 'react';
import { Alert, ScrollView, StyleSheet, View } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';

import { useAuth } from '@/auth/store';
import { ThemedText } from '@/components/themed-text';
import { ThemedView } from '@/components/themed-view';
import { Button, Card } from '@/components/ui';
import { API_URL } from '@/config';
import { usePassengerQueue } from '@/queue/passenger-queue';
import { Spacing } from '@/constants/theme';
import { humanize } from '@/lib/format';

/** Who is logged in, and log out */
export default function ProfileScreen() {
  const user = useAuth((state) => state.user);
  const roles = useAuth((state) => state.roles);
  const signOut = useAuth((state) => state.signOut);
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
          <Button title="Log out" variant="danger" onPress={confirmSignOut} loading={signingOut} />
          <ThemedText type="small" themeColor="textSecondary" style={styles.footer}>
            VEMS {Application.nativeApplicationVersion ?? 'dev'} · {API_URL || 'no API address set'}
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
