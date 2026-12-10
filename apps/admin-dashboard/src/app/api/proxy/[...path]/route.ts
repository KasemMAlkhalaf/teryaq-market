import { createProxyHandler } from '@teryaq/dashboard-kit/server';

export const { GET, POST, PUT, PATCH, DELETE } = createProxyHandler({
  cookie: 'tm_admin_session',
  allow: ['admin/', 'catalog/', 'auth/me'],
});
