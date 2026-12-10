'use client';

import type { ProductStatus } from '@teryaq/shared-types';
import { date } from '@teryaq/dashboard-kit/format';
import { Card, DataTable, ErrorBox, Input, Loading, PageHeader, Pagination, StatusBadge, Tabs, useApi } from '@teryaq/dashboard-kit/ui';
import { useQuery } from '@tanstack/react-query';
import { useRouter } from 'next/navigation';
import { useState } from 'react';

const STATUSES: { value: '' | ProductStatus; label: string }[] = [
  { value: 'pending_review', label: 'بانتظار المراجعة' },
  { value: 'active', label: 'منشورة' },
  { value: 'rejected', label: 'مرفوضة' },
  { value: 'archived', label: 'مؤرشفة' },
  { value: '', label: 'الكل' },
];

export default function ModerationPage() {
  const api = useApi();
  const router = useRouter();
  const [status, setStatus] = useState<'' | ProductStatus>('pending_review');
  const [search, setSearch] = useState('');
  const [page, setPage] = useState(1);
  const products = useQuery({
    queryKey: ['admin-products', status, search, page],
    queryFn: () => api.admin.products({ status: status || undefined, search: search || undefined, page }),
  });

  return (
    <>
      <PageHeader title="مراجعة المنتجات" subtitle="المنتج لا يظهر للزبائن حتى يُقبل. تأكد من الصور والمواصفات وعدم التكرار مع منتج موجود." />
      <Tabs value={status} options={STATUSES} onChange={(s) => { setStatus(s); setPage(1); }} />
      <Card>
        <div className="mb-3 max-w-xs">
          <Input type="search" aria-label="بحث" placeholder="اسم المنتج" value={search} onChange={(e) => { setSearch(e.target.value); setPage(1); }} />
        </div>
        {products.isPending ? <Loading /> : products.isError ? <ErrorBox error={products.error} retry={() => products.refetch()} /> : (
          <>
            <DataTable
              rows={products.data.data}
              rowKey={(p) => p.id}
              onRowClick={(p) => router.push(`/products/${p.id}`)}
              empty="لا منتجات بانتظار المراجعة."
              columns={[
                {
                  header: 'المنتج',
                  cell: (p) => (
                    <div className="flex items-center gap-3">
                      {p.image_url ? <img src={p.image_url} alt="" className="size-10 rounded-lg object-cover" /> : <span className="size-10 rounded-lg bg-background" />}
                      <p className="font-semibold">{p.name_ar}</p>
                    </div>
                  ),
                },
                { header: 'الماركة', cell: (p) => p.brand?.name_ar ?? '—' },
                { header: 'أُرسل', cell: (p) => date((p as { submitted_at?: string | null }).submitted_at) },
                { header: 'الحالة', cell: (p) => <StatusBadge status={p.status} label={p.status_label} /> },
              ]}
            />
            <Pagination page={products.data.meta.page} lastPage={products.data.meta.last_page} onChange={setPage} />
          </>
        )}
      </Card>
    </>
  );
}
