import { api } from '@/api/client';
import type { LoginResponse, Profile } from '@/api/types';

export function login(login: string, password: string, deviceName: string): Promise<LoginResponse> {
  return api('/auth/login', { method: 'POST', body: { login, password, device_name: deviceName } });
}

export function me(): Promise<Profile> {
  return api('/auth/me');
}

export function logout(): Promise<void> {
  return api('/auth/logout', { method: 'POST' });
}
