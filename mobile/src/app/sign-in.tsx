import { useRef, useState } from 'react';
import {
  KeyboardAvoidingView,
  Platform,
  Pressable,
  ScrollView,
  StyleSheet,
  View,
  type TextInputInstance,
} from 'react-native';
import { Image } from 'expo-image';
import { SafeAreaView } from 'react-native-safe-area-context';

import { ApiError } from '@/api/client';
import { useAuth } from '@/auth/store';
import { ServerForm } from '@/components/server-form';
import { ThemedText } from '@/components/themed-text';
import { ThemedView } from '@/components/themed-view';
import { Button, Card, TextField } from '@/components/ui';
import { Spacing } from '@/constants/theme';
import { useColorScheme } from '@/hooks/use-color-scheme';
import { useTheme } from '@/hooks/use-theme';
import { serverLabel, useServer } from '@/server/server';

/**
 * Log in with the same username (or email) and password as the website. The
 * server comes first: release builds have it built in, and "Change" (or no
 * server at all) shows the server form instead of the login form. The RSC
 * logo sits above both.
 */
export default function SignInScreen() {
  const signIn = useAuth((state) => state.signIn);
  const theme = useTheme();
  const dark = useColorScheme() === 'dark';
  const passwordRef = useRef<TextInputInstance>(null);
  const server = useServer((state) => state.url);
  const [changingServer, setChangingServer] = useState(false);

  const [login, setLogin] = useState('');
  const [password, setPassword] = useState('');
  const [submitting, setSubmitting] = useState(false);
  const [error, setError] = useState<ApiError | null>(null);

  const submit = async () => {
    setSubmitting(true);
    setError(null);
    try {
      await signIn(login, password);
      // The protected routes switch to the tabs on their own
    } catch (e) {
      setError(e instanceof ApiError ? e : new ApiError('Something went wrong. Try again.', 0));
      setSubmitting(false);
    }
  };

  // Wrong password, inactive account and lockout all come back on "login"
  const loginError = error?.fieldError('login');
  const otherError = error && !loginError && !error.fieldError('password') ? error.message : undefined;

  return (
    <ThemedView style={styles.container}>
      <SafeAreaView style={styles.container}>
        <KeyboardAvoidingView style={styles.container} behavior={Platform.OS === 'ios' ? 'padding' : undefined}>
          <ScrollView contentContainerStyle={styles.content} keyboardShouldPersistTaps="handled">
            <View style={styles.header}>
              <Image
                source={dark ? require('@/assets/images/rsc-logo-dark.png') : require('@/assets/images/rsc-logo.png')}
                style={styles.logo}
                contentFit="contain"
                accessibilityLabel="RSC, RMG Sustainability Council"
              />
              <ThemedText type="smallBold" themeColor="textSecondary" style={styles.appName}>
                VEHICLE MANAGEMENT SYSTEM
              </ThemedText>
            </View>

            <Card style={[styles.card, { borderColor: theme.border }]}>
              {!server || changingServer ? (
                <ServerForm
                  onDone={() => {
                    setChangingServer(false);
                    setError(null);
                  }}
                  onCancel={server ? () => setChangingServer(false) : undefined}
                />
              ) : (
                <>
                  <View style={styles.intro}>
                    <ThemedText style={styles.heading}>Log in</ThemedText>
                    <ThemedText themeColor="textSecondary">Use your VEMS username or email and password.</ThemedText>
                  </View>

                  <TextField
                    label="Username or email"
                    value={login}
                    onChangeText={setLogin}
                    autoCapitalize="none"
                    autoCorrect={false}
                    autoComplete="username"
                    textContentType="username"
                    returnKeyType="next"
                    onSubmitEditing={() => passwordRef.current?.focus()}
                    error={loginError}
                  />
                  <TextField
                    ref={passwordRef}
                    label="Password"
                    value={password}
                    onChangeText={setPassword}
                    secureTextEntry
                    autoComplete="password"
                    textContentType="password"
                    returnKeyType="go"
                    onSubmitEditing={submit}
                    error={error?.fieldError('password')}
                  />

                  {otherError ? <ThemedText style={{ color: theme.danger }}>{otherError}</ThemedText> : null}

                  <Button title="Log in" onPress={submit} loading={submitting} disabled={!login || !password} />
                </>
              )}
            </Card>

            {server && !changingServer ? (
              <View style={styles.server}>
                <ThemedText type="small" themeColor="textSecondary" style={styles.serverName} numberOfLines={1}>
                  Server: {serverLabel(server)}
                </ThemedText>
                <Pressable
                  onPress={() => setChangingServer(true)}
                  hitSlop={12}
                  accessibilityRole="button"
                  accessibilityLabel="Change server">
                  <ThemedText type="smallBold" style={{ color: theme.primary }}>
                    Change
                  </ThemedText>
                </Pressable>
              </View>
            ) : null}
          </ScrollView>
        </KeyboardAvoidingView>
      </SafeAreaView>
    </ThemedView>
  );
}

const styles = StyleSheet.create({
  container: { flex: 1 },
  content: {
    flexGrow: 1,
    justifyContent: 'center',
    width: '100%',
    maxWidth: 440,
    alignSelf: 'center',
    padding: Spacing.four,
    gap: Spacing.four,
  },
  header: { alignItems: 'center', gap: Spacing.three },
  logo: { width: '80%', maxWidth: 280, aspectRatio: 1200 / 244 },
  appName: { letterSpacing: 2 },
  card: { padding: Spacing.four, gap: Spacing.three, borderWidth: StyleSheet.hairlineWidth },
  intro: { gap: Spacing.one },
  heading: { fontSize: 24, lineHeight: 32, fontWeight: 700 },
  server: { flexDirection: 'row', alignItems: 'center', justifyContent: 'center', gap: Spacing.two },
  serverName: { flexShrink: 1 },
});
