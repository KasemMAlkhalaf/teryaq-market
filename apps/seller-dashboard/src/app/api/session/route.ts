import { createSessionHandlers } from '@teryaq/dashboard-kit/server';

// Any account may sign in: customers come here to apply to sell. What they
// can do inside is decided by the API (seller role, store membership).
export const { GET, POST, DELETE } = createSessionHandlers({ cookie: 'tm_seller_session', allowedRoles: null });
