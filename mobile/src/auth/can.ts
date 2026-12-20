import { useAuth } from '@/auth/store';

/**
 * The app's useCan(), like the web's: true when the user has any of the
 * given permissions. Only for showing screens and buttons; the server
 * checks every request again.
 */
export function useCan(): (permission: string | string[]) => boolean {
  const permissions = useAuth((state) => state.permissions);

  return (permission) => {
    const wanted = Array.isArray(permission) ? permission : [permission];
    return wanted.some((name) => permissions.includes(name));
  };
}
