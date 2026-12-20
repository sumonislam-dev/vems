/**
 * Where the VEMS API lives, from EXPO_PUBLIC_API_URL in mobile/.env
 * (see .env.example). Read with static dot notation so Expo inlines it at
 * bundle time; restart the bundler after changing it.
 */
export const API_URL = (process.env.EXPO_PUBLIC_API_URL ?? '').replace(/\/+$/, '');
