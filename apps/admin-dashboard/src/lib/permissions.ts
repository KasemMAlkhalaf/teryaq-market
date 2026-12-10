import type { RoleName } from '@teryaq/shared-types';

export type Permission =
  | 'users.view'
  | 'users.manage'
  | 'sellers.review'
  | 'stores.manage'
  | 'catalog.manage'
  | 'products.moderate'
  | 'orders.view_all'
  | 'orders.manage'
  | 'finance.view'
  | 'settings.manage'
  | 'audit.view'
  | 'support.handle'
  | 'promotions.manage';

const ADMIN: Permission[] = [
  'users.view', 'users.manage', 'sellers.review', 'stores.manage', 'catalog.manage', 'products.moderate',
  'orders.view_all', 'orders.manage', 'finance.view', 'audit.view', 'support.handle', 'promotions.manage',
];

/**
 * Mirrors Permissions::byRole() on the server, only to decide what the
 * menu shows. The API checks the permission on every request either way.
 */
const BY_ROLE: Partial<Record<RoleName, Permission[] | 'all'>> = {
  support: ['users.view', 'orders.view_all', 'support.handle'],
  admin: ADMIN,
  super_admin: 'all',
};

export function permissionsFor(roles: RoleName[] | undefined): (p: Permission) => boolean {
  const sets = (roles ?? []).map((r) => BY_ROLE[r]).filter(Boolean);
  return (p) => sets.some((s) => s === 'all' || s!.includes(p));
}
