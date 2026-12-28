import { QueryClientProvider } from '@tanstack/react-query';
import { DarkTheme, DefaultTheme, SplashScreen, Stack, ThemeProvider } from 'expo-router';
import { useEffect } from 'react';
import { useColorScheme } from 'react-native';

import { queryClient } from '@/api/query-client';
import { useAuth } from '@/auth/store';
import { OfflineScreen } from '@/components/offline-screen';
import { usePushNotifications } from '@/push/use-push';
import { useQueueSync } from '@/queue/use-queue-sync';
import { useUpdateChecks } from '@/updates/app-updates';

SplashScreen.preventAutoHideAsync();

export default function RootLayout() {
  const colorScheme = useColorScheme();

  return (
    <QueryClientProvider client={queryClient}>
      <ThemeProvider value={colorScheme === 'dark' ? DarkTheme : DefaultTheme}>
        <RootNavigator />
      </ThemeProvider>
    </QueryClientProvider>
  );
}

/**
 * The login gate: the tabs exist only while signed in, the sign-in screen
 * only while signed out (Expo Router protected routes).
 */
function RootNavigator() {
  const status = useAuth((state) => state.status);
  const restore = useAuth((state) => state.restore);
  const userId = useAuth((state) => state.user?.id);

  // Send passenger check-ins saved while offline, whenever possible
  useQueueSync(status === 'signedIn' ? userId : undefined);
  // Register for pushes and open a tapped push's screen (not in Expo Go)
  usePushNotifications(status === 'signedIn' ? userId : undefined);
  // Download over-the-air updates when the app comes back (not in development)
  useUpdateChecks();

  useEffect(() => {
    void restore();
  }, [restore]);

  useEffect(() => {
    if (status !== 'loading') {
      SplashScreen.hide();
    }
  }, [status]);

  if (status === 'loading') {
    return null;
  }

  if (status === 'offline') {
    return <OfflineScreen />;
  }

  return (
    <Stack screenOptions={{ headerShown: false }}>
      <Stack.Protected guard={status === 'signedIn'}>
        <Stack.Screen name="(tabs)" />
        {/* Pushed over the tabs, with a back button; the screen sets its title */}
        <Stack.Screen name="trips/[id]" options={{ headerShown: true, title: 'Trip', headerBackTitle: 'Back' }} />
        <Stack.Screen name="trips/new" options={{ headerShown: true, title: 'Request a trip', headerBackTitle: 'Back' }} />
        <Stack.Screen name="trips/[id]/map" options={{ headerShown: true, title: 'Vehicle', headerBackTitle: 'Back' }} />
        <Stack.Screen name="complaints/new" options={{ headerShown: true, title: 'Report or give feedback', headerBackTitle: 'Back' }} />
        <Stack.Screen name="complaints/[id]" options={{ headerShown: true, title: 'Complaint', headerBackTitle: 'Back' }} />
        <Stack.Screen name="approvals" options={{ headerShown: true, title: 'Awaiting your approval', headerBackTitle: 'Back' }} />
      </Stack.Protected>
      <Stack.Protected guard={status === 'signedOut'}>
        <Stack.Screen name="sign-in" />
      </Stack.Protected>
    </Stack>
  );
}
