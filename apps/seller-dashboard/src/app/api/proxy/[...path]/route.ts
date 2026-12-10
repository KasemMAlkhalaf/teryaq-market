import { createProxyHandler } from '@teryaq/dashboard-kit/server';

export const { GET, POST, PUT, PATCH, DELETE } = createProxyHandler({
  cookie: 'tm_seller_session',
  allow: ['seller/', 'catalog/', 'auth/me', 'auth/phone/'],
});
