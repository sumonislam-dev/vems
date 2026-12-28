import { NativeTabs } from 'expo-router/native-tabs';

import { useUnreadCount } from '@/api/endpoints/notifications';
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
  const seesNotifications = can('view-notifications');
  const unread = useUnreadCount(seesNotifications).data ?? 0;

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

      <NativeTabs.Trigger name="notifications" hidden={!seesNotifications}>
        <NativeTabs.Trigger.Label>Notifications</NativeTabs.Trigger.Label>
        <NativeTabs.Trigger.Icon sf="bell" md="notifications" />
        {/* With any text expo-router ignores hidden: no text at 0 */}
        <NativeTabs.Trigger.Badge hidden={unread === 0}>
          {unread === 0 ? undefined : unread > 99 ? '99+' : String(unread)}
        </NativeTabs.Trigger.Badge>
      </NativeTabs.Trigger>

      <NativeTabs.Trigger name="profile">
        <NativeTabs.Trigger.Label>Profile</NativeTabs.Trigger.Label>
        <NativeTabs.Trigger.Icon sf="person.crop.circle" md="account_circle" />
      </NativeTabs.Trigger>
    </NativeTabs>
  );
}
