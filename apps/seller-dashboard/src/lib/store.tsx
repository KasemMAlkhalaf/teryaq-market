'use client';

import type { Store, StorePermission } from '@teryaq/shared-types';
import { useApi } from '@teryaq/dashboard-kit/ui';
import { useQuery } from '@tanstack/react-query';
import { createContext, useContext, useEffect, useState, type ReactNode } from 'react';

/** What a store role may do (mirrors StoreRole::can() on the server, which decides). */
export type Ability = 'store.edit' | 'staff.manage' | StorePermission | 'finance.view';

interface StoreContextValue {
  stores: Store[];
  store: Store | null;
  setStoreId: (id: number) => void;
  can: (ability: Ability) => boolean;
  loading: boolean;
}

const StoreContext = createContext<StoreContextValue | null>(null);
const KEY = 'teryaq-seller-store';

export function StoreProvider({ children }: { children: ReactNode }) {
  const api = useApi();
  const stores = useQuery({ queryKey: ['stores'], queryFn: () => api.seller.stores(), retry: false });
  const [storeId, setStoreId] = useState<number | null>(null);

  useEffect(() => {
    try {
      const saved = Number(localStorage.getItem(KEY));
      if (saved) setStoreId(saved);
    } catch {
      // Private mode: just use the first store.
    }
  }, []);

  const list = stores.data ?? [];
  const store = list.find((s) => s.id === storeId) ?? list[0] ?? null;

  const can = (ability: Ability) => {
    if (!store) return false;
    switch (store.my_role) {
      case 'owner':
        return true;
      case 'manager':
        return ability !== 'finance.view';
      default:
        return (store.my_permissions ?? []).includes(ability as StorePermission);
    }
  };

  return (
    <StoreContext.Provider
      value={{
        stores: list,
        store,
        loading: stores.isPending,
        can,
        setStoreId: (id) => {
          setStoreId(id);
          try {
            localStorage.setItem(KEY, String(id));
          } catch {
            // Not remembered; fine.
          }
        },
      }}
    >
      {children}
    </StoreContext.Provider>
  );
}

export function useStore(): StoreContextValue {
  const value = useContext(StoreContext);
  if (!value) throw new Error('useStore() outside <StoreProvider>');
  return value;
}

/** The current store, for pages that only make sense with one. */
export function useCurrentStore(): Store {
  const { store } = useStore();
  if (!store) throw new Error('No current store');
  return store;
}
