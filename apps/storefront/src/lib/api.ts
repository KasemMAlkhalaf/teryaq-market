import { createApiClient } from '@teryaq/api-client';

export const apiBaseUrl = process.env.NEXT_PUBLIC_API_URL ?? 'http://127.0.0.1:8100/api/v1';

/** Tokens are added in Phase 2 (httpOnly cookie via a route handler). */
export const api = createApiClient({ baseUrl: apiBaseUrl, locale: 'ar' });
