'use client';

import type { OrderStatus } from '@teryaq/shared-types';
import { dateTime, phone, syp } from '@teryaq/dashboard-kit/format';
import { Card, DataTable, ErrorBox, Input, Loading, PageHeader, Pagination, StatusBadge, Tabs, useApi } from '@teryaq/dashboard-kit/ui';
import { useQuery } from '@tanstack/react-query';
import { useRouter } from 'next/navigation';
import { useState } from 'react';

const STATUSES: { value: '' | OrderStatus; label: string }[] = [
  { value: '', label: 'الكل' },
  { value: 'placed', label: 'جديدة' },
  { value: 'processing', label: 'قيد التنفيذ' },
  { value: 'shipped', label: 'مع التوصيل' },
  { value: 'delivered', label: 'مسلَّمة' },
  { value: 'completed', label: 'مكتملة' },
  { value: 'cancelled', label: 'ملغاة' },
];

export default function AdminOrdersPage() {
  const api = useApi();
  const router = useRouter();
  const [status, setStatus] = useState<'' | OrderStatus>('');
  const [search, setSearch] = useState('');
  const [page, setPage] = useState(1);
  const orders = useQuery({
    queryKey: ['admin-orders', status, search, page],
    queryFn: () => api.admin.orders({ status: status || undefined, search: search || undefined, page }),
  });

  return (
    <>
      <PageHeader title="الطلبات" subtitle="كل طلبات السوق. الطلب الواحد قد يضم عدة متاجر، ولكل متجر حالته." />
      <Tabs value={status} options={STATUSES} onChange={(s) => { setStatus(s); setPage(1); }} />
      <Card>
        <div className="mb-3 max-w-xs">
          <Input type="search" aria-label="بحث" placeholder="رقم الطلب أو هاتف الزبون" value={search} onChange={(e) => { setSearch(e.target.value); setPage(1); }} />
        </div>
        {orders.isPending ? <Loading /> : orders.isError ? <ErrorBox error={orders.error} retry={() => orders.refetch()} /> : (
          <>
            <DataTable
              rows={orders.data.data}
              rowKey={(o) => o.number}
              onRowClick={(o) => router.push(`/orders/${encodeURIComponent(o.number)}`)}
              empty="لا طلبات."
              columns={[
                { header: 'رقم الطلب', cell: (o) => <span dir="ltr" className="whitespace-nowrap font-semibold">{o.number}</span> },
                { header: 'التاريخ', cell: (o) => <span className="whitespace-nowrap">{dateTime(o.placed_at)}</span> },
                { header: 'الزبون', cell: (o) => <>{o.customer.name}<p dir="ltr" className="text-end text-xs text-muted">{phone(o.customer.phone)}</p></> },
                { header: 'المتاجر', cell: (o) => o.stores_count },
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
