'use client';

import type { SellerStatus } from '@teryaq/shared-types';
import { date, phone } from '@teryaq/dashboard-kit/format';
import { Card, DataTable, ErrorBox, Input, Loading, PageHeader, Pagination, StatusBadge, Tabs, useApi } from '@teryaq/dashboard-kit/ui';
import { useQuery } from '@tanstack/react-query';
import { useRouter } from 'next/navigation';
import { useState } from 'react';

const STATUSES: { value: '' | SellerStatus; label: string }[] = [
  { value: 'pending', label: 'بانتظار المراجعة' },
  { value: 'approved', label: 'مقبولون' },
  { value: 'rejected', label: 'مرفوضون' },
  { value: 'suspended', label: 'موقوفون' },
  { value: '', label: 'الكل' },
];

export default function SellersPage() {
  const api = useApi();
  const router = useRouter();
  const [status, setStatus] = useState<'' | SellerStatus>('pending');
  const [search, setSearch] = useState('');
  const [page, setPage] = useState(1);
  const sellers = useQuery({
    queryKey: ['admin-sellers', status, search, page],
    queryFn: () => api.admin.sellers({ status: status || undefined, search: search || undefined, page }),
  });

  return (
    <>
      <PageHeader title="البائعون" subtitle="راجع الوثائق قبل القبول. القبول يمنح صاحب الطلب دور البائع ويسمح له بفتح متجر." />
      <Tabs value={status} options={STATUSES} onChange={(s) => { setStatus(s); setPage(1); }} />
      <Card>
        <div className="mb-3 max-w-xs">
          <Input type="search" aria-label="بحث" placeholder="الاسم القانوني أو الهاتف" value={search} onChange={(e) => { setSearch(e.target.value); setPage(1); }} />
        </div>
        {sellers.isPending ? <Loading /> : sellers.isError ? <ErrorBox error={sellers.error} retry={() => sellers.refetch()} /> : (
          <>
            <DataTable
              rows={sellers.data.data}
              rowKey={(s) => s.id}
              onRowClick={(s) => router.push(`/sellers/${s.id}`)}
              empty="لا يوجد بائعون في هذه القائمة."
              columns={[
                { header: 'الاسم القانوني', cell: (s) => <><p className="font-semibold">{s.legal_name}</p><p className="text-xs text-muted">{s.type_label}</p></> },
                { header: 'المدينة', cell: (s) => s.city },
                { header: 'الهاتف', cell: (s) => <span dir="ltr">{phone(s.contact_phone)}</span> },
                { header: 'تاريخ الطلب', cell: (s) => date(s.created_at) },
                { header: 'الحالة', cell: (s) => <StatusBadge status={s.status} label={s.status_label} /> },
              ]}
            />
            <Pagination page={sellers.data.meta.page} lastPage={sellers.data.meta.last_page} onChange={setPage} />
          </>
        )}
      </Card>
    </>
  );
}
