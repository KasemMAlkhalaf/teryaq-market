'use client';

import type { SellerOrderStatus } from '@teryaq/shared-types';
import { dateTime, syp } from '@teryaq/dashboard-kit/format';
import { Card, DataTable, ErrorBox, Loading, PageHeader, Pagination, StatusBadge, Tabs, useApi } from '@teryaq/dashboard-kit/ui';
import { useQuery } from '@tanstack/react-query';
import { useRouter } from 'next/navigation';
import { useState } from 'react';

import { useCurrentStore } from '@/lib/store';

const STATUSES: { value: '' | SellerOrderStatus; label: string }[] = [
  { value: '', label: 'الكل' },
  { value: 'pending', label: 'جديدة' },
  { value: 'confirmed', label: 'مؤكدة' },
  { value: 'processing', label: 'قيد التجهيز' },
  { value: 'shipped', label: 'مع التوصيل' },
  { value: 'delivered', label: 'تم التسليم' },
  { value: 'completed', label: 'مكتملة' },
  { value: 'cancelled', label: 'ملغاة' },
];

export default function OrdersPage() {
  const api = useApi();
  const store = useCurrentStore();
  const router = useRouter();
  const [status, setStatus] = useState<'' | SellerOrderStatus>('pending');
  const [page, setPage] = useState(1);
  const orders = useQuery({
    queryKey: ['store-orders', store.id, status, page],
    queryFn: () => api.storeOrders.list(store.id, { status: status || undefined, page }),
    refetchInterval: 60_000,
  });
  const counts = orders.data?.meta.counts ?? {};
  const total = Object.values(counts).reduce((a, b) => a + Number(b), 0);

  return (
    <>
      <PageHeader title="الطلبات" subtitle="أكّد الطلب الجديد بسرعة؛ الطلب غير المؤكد خلال 48 ساعة يُلغى تلقائياً وتعود الكمية للمخزون." />
      <Tabs
        value={status}
        options={STATUSES.map((s) => ({ ...s, count: orders.data ? (s.value ? Number(counts[s.value] ?? 0) : total) : undefined }))}
        onChange={(s) => { setStatus(s); setPage(1); }}
      />
      <Card>
        {orders.isPending ? (
          <Loading />
        ) : orders.isError ? (
          <ErrorBox error={orders.error} retry={() => orders.refetch()} />
        ) : (
          <>
            <DataTable
              rows={orders.data.data}
              rowKey={(o) => o.id}
              onRowClick={(o) => router.push(`/orders/${o.id}`)}
              empty="لا طلبات هنا."
              columns={[
                { header: 'رقم الطلب', cell: (o) => <span dir="ltr" className="whitespace-nowrap font-semibold">{o.number}</span> },
                { header: 'التاريخ', cell: (o) => <span className="whitespace-nowrap">{dateTime(o.placed_at)}</span> },
                { header: 'الزبون', cell: (o) => <>{o.customer.name}<p className="text-xs text-muted">{o.address?.city}</p></> },
                { header: 'القطع', cell: (o) => o.items.reduce((n, i) => n + i.quantity - i.cancelled_quantity, 0) },
                { header: 'الإجمالي', cell: (o) => syp(o.total_minor) },
                { header: 'الحالة', cell: (o) => <StatusBadge status={o.status} label={o.status_label} /> },
              ]}
            />
            <Pagination page={orders.data.meta.page} lastPage={orders.data.meta.last_page} onChange={setPage} />
          </>
        )}
      </Card>
    </>
  );
}
