import { NativeTabs } from 'expo-router/native-tabs';

import { useCan } from '@/auth/can';
import { useTheme } from '@/hooks/use-theme';

/**
 * The tabs, by permission. They mount only after login, when the
 * permissions are known, so a tab never appears or disappears while shown.
 * Android allows at most 5 tabs.
 */
export default function TabsLayout() {
  const can = useCan();
  const theme = useTheme();

  return (
    <NativeTabs
      backgroundColor={theme.background}
      indicatorColor={theme.backgroundElement}
      // Android hides unselected labels from 4 tabs on; icons alone are hard to tell apart
      labelVisibilityMode="labeled"
      labelStyle={{ selected: { color: theme.text } }}>
      <NativeTabs.Trigger name="index">
        <NativeTabs.Trigger.Label>Home</NativeTabs.Trigger.Label>
        <NativeTabs.Trigger.Icon sf="house" md="home" />
      </NativeTabs.Trigger>

      <NativeTabs.Trigger name="trips" hidden={!can(['view-trips', 'view-own-trips'])}>
        <NativeTabs.Trigger.Label>Trips</NativeTabs.Trigger.Label>
        <NativeTabs.Trigger.Icon sf="car" md="directions_car" />
      </NativeTabs.Trigger>

      <NativeTabs.Trigger
        name="complaints"
        hidden={!can(['create-complaints', 'view-own-complaints', 'view-complaints'])}>
        <NativeTabs.Trigger.Label>Complaints</NativeTabs.Trigger.Label>
        <NativeTabs.Trigger.Icon sf="exclamationmark.bubble" md="feedback" />
      </NativeTabs.Trigger>

      <NativeTabs.Trigger name="profile">
        <NativeTabs.Trigger.Label>Profile</NativeTabs.Trigger.Label>
        <NativeTabs.Trigger.Icon sf="person.crop.circle" md="account_circle" />
      </NativeTabs.Trigger>
    </NativeTabs>
  );
}
