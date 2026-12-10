'use client';

import type { RoleName } from '@teryaq/shared-types';
import { Shell, useSession } from '@teryaq/dashboard-kit/shell';
import { useApi } from '@teryaq/dashboard-kit/ui';
import { useQuery } from '@tanstack/react-query';
import type { ReactNode } from 'react';

import { permissionsFor } from '@/lib/permissions';

export default function AppLayout({ children }: { children: ReactNode }) {
  const api = useApi();
  const session = useSession();
  const can = permissionsFor(session.data?.roles as RoleName[] | undefined);
  // Waiting counts on the menu, for whoever may open those queues.
  const queues = useQuery({
    queryKey: ['queues'],
    queryFn: () => api.reports.queues(),
    enabled: can('users.view'),
    refetchInterval: 120_000,
  });
  const q = queues.data;

  const nav = [
    { href: '/', label: 'الرئيسية' },
    ...(can('sellers.review') ? [{ href: '/sellers', label: 'طلبات البائعين', badge: q?.pending_sellers }] : []),
    ...(can('stores.manage') ? [{ href: '/stores', label: 'المتاجر' }] : []),
    ...(can('products.moderate') ? [{ href: '/products', label: 'مراجعة المنتجات', badge: q?.pending_products }] : []),
    ...(can('orders.view_all') ? [{ href: '/orders', label: 'الطلبات', badge: q?.late_orders }] : []),
    ...(can('users.view') ? [{ href: '/users', label: 'المستخدمون' }] : []),
    ...(can('catalog.manage') ? [{ href: '/catalog', label: 'الأقسام والماركات' }] : []),
    ...(can('promotions.manage') ? [{ href: '/coupons', label: 'أكواد الخصم' }] : []),
    ...(can('audit.view') ? [{ href: '/audit', label: 'سجل العمليات' }] : []),
  ];

  return (
    <Shell appName="لوحة الإدارة" nav={nav} top={<p className="font-bold">ترياق ماركت</p>}>
      {children}
    </Shell>
  );
}
