import { useRef, useState } from 'react';
import { KeyboardAvoidingView, Platform, ScrollView, StyleSheet, type TextInputInstance } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';

import { ApiError } from '@/api/client';
import { useAuth } from '@/auth/store';
import { ThemedText } from '@/components/themed-text';
import { ThemedView } from '@/components/themed-view';
import { Button, TextField } from '@/components/ui';
import { Spacing } from '@/constants/theme';
import { useTheme } from '@/hooks/use-theme';

/** Log in with the same username (or email) and password as the website */
export default function SignInScreen() {
  const signIn = useAuth((state) => state.signIn);
  const theme = useTheme();
  const passwordRef = useRef<TextInputInstance>(null);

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
            <ThemedText type="subtitle">VEMS</ThemedText>
            <ThemedText themeColor="textSecondary">Log in with your VEMS username or email.</ThemedText>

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
          </ScrollView>
        </KeyboardAvoidingView>
      </SafeAreaView>
    </ThemedView>
  );
}

const styles = StyleSheet.create({
  container: { flex: 1 },
  content: { flexGrow: 1, justifyContent: 'center', padding: Spacing.four, gap: Spacing.three },
});
