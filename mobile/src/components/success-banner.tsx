import { useEffect } from 'react';
import { AccessibilityInfo, Pressable, StyleSheet } from 'react-native';
import Animated, { FadeInUp, FadeOutUp } from 'react-native-reanimated';

import { ThemedText } from '@/components/themed-text';
import { Spacing } from '@/constants/theme';
import { useTheme } from '@/hooks/use-theme';

const SHOW_FOR_MS = 4000;

/**
 * A green confirmation over the top of the screen ("Trip completed at
 * 14:32"). It hides itself after a few seconds, or on tap. Give it a new
 * `key` for each message so the timer starts again.
 */
export function SuccessBanner({ message, onHide }: { message: string; onHide: () => void }) {
  const theme = useTheme();

  useEffect(() => {
    AccessibilityInfo.announceForAccessibility(message);
    const timer = setTimeout(onHide, SHOW_FOR_MS);

    return () => clearTimeout(timer);
  }, [message, onHide]);

  return (
    <Animated.View entering={FadeInUp} exiting={FadeOutUp} style={styles.wrapper} pointerEvents="box-none">
      <Pressable
        accessibilityRole="alert"
        accessibilityLiveRegion="polite"
        accessibilityHint="Tap to close"
        onPress={onHide}
        style={[styles.banner, { backgroundColor: theme.successBackground, borderColor: theme.success }]}>
        <ThemedText type="smallBold" style={{ color: theme.success }}>
          ✓ {message}
        </ThemedText>
      </Pressable>
    </Animated.View>
  );
}

const styles = StyleSheet.create({
  wrapper: {
    position: 'absolute',
    top: Spacing.two,
    left: Spacing.three,
    right: Spacing.three,
    zIndex: 10,
  },
  banner: {
    borderWidth: 1,
    borderRadius: Spacing.three,
    paddingVertical: Spacing.three,
    paddingHorizontal: Spacing.three,
    // a soft shadow so it reads as floating over the content
    boxShadow: '0 2px 8px rgba(0, 0, 0, 0.15)',
  },
});
