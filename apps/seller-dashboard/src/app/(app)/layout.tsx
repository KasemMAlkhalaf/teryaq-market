'use client';

import { Shell, useSession } from '@teryaq/dashboard-kit/shell';
import { Loading, Select } from '@teryaq/dashboard-kit/ui';
import { usePathname } from 'next/navigation';
import type { ReactNode } from 'react';

import { StoreProvider, useStore } from '@/lib/store';
import { ApplyPage } from '@/components/apply';

export default function AppLayout({ children }: { children: ReactNode }) {
  return (
    <StoreProvider>
      <Frame>{children}</Frame>
    </StoreProvider>
  );
}

function Frame({ children }: { children: ReactNode }) {
  const { stores, store, setStoreId, can, loading } = useStore();
  const session = useSession();
  const pathname = usePathname();
  const isSeller = session.data?.roles?.includes('seller') ?? false;

  const nav = !isSeller || stores.length === 0
    ? [{ href: '/apply', label: isSeller ? 'افتح متجرك' : 'طلب البيع' }]
    : [
        { href: '/', label: 'نظرة عامة' },
        ...(can('products.manage') ? [{ href: '/products', label: 'المنتجات' }] : []),
        ...(can('products.manage') || can('inventory.manage') ? [{ href: '/offers', label: 'الأسعار والمخزون' }] : []),
        ...(can('orders.process') ? [{ href: '/orders', label: 'الطلبات' }] : []),
        ...(can('staff.manage') ? [{ href: '/team', label: 'الموظفون' }] : []),
        ...(can('store.edit') ? [{ href: '/settings', label: 'إعدادات المتجر' }] : []),
      ];

  const picker = stores.length > 1 && store ? (
    <label className="flex items-center gap-2 text-sm">
      <span className="hidden sm:inline">المتجر:</span>
      <Select value={store.id} onChange={(e) => setStoreId(Number(e.target.value))} className="max-w-[220px]">
        {stores.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}
      </Select>
    </label>
  ) : store ? <p className="truncate font-bold">{store.name}</p> : null;

  return (
    <Shell appName="لوحة البائع" nav={nav} top={picker}>
      {session.data && loading ? <Loading /> : !store && pathname !== '/apply' ? <ApplyPage /> : children}
    </Shell>
  );
}
