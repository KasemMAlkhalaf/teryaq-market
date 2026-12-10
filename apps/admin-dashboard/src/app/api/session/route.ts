import { createSessionHandlers } from '@teryaq/dashboard-kit/server';

// Staff only. A customer or seller who tries is told so and their token is
// revoked; the API still checks each permission on every call.
export const { GET, POST, DELETE } = createSessionHandlers({
  cookie: 'tm_admin_session',
  allowedRoles: ['support', 'admin', 'super_admin'],
  deniedMessage: 'هذه اللوحة لفريق ترياق ماركت فقط.',
});
