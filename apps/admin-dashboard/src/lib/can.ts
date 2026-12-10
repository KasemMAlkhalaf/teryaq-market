'use client';

import type { RoleName } from '@teryaq/shared-types';
import { useSession } from '@teryaq/dashboard-kit/shell';

import { permissionsFor } from './permissions';

export function useCan() {
  const session = useSession();
  return permissionsFor(session.data?.roles as RoleName[] | undefined);
}
