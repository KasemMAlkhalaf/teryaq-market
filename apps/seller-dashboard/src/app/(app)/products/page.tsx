'use client';

import type { ProductStatus } from '@teryaq/shared-types';
import { syp } from '@teryaq/dashboard-kit/format';
import { ButtonLink, Card, DataTable, ErrorBox, Input, Loading, PageHeader, Pagination, StatusBadge, Tabs, useApi } from '@teryaq/dashboard-kit/ui';
import { useQuery } from '@tanstack/react-query';
import { useRouter } from 'next/navigation';
import { useState } from 'react';

import { useCurrentStore } from '@/lib/store';

const STATUSES: { value: '' | ProductStatus; label: string }[] = [
  { value: '', label: 'الكل' },
  { value: 'draft', label: 'مسودات' },
  { value: 'pending_review', label: 'قيد المراجعة' },
  { value: 'active', label: 'منشورة' },
  { value: 'rejected', label: 'مرفوضة' },
  { value: 'archived', label: 'مؤرشفة' },
];

export default function ProductsPage() {
  const api = useApi();
  const store = useCurrentStore();
  const router = useRouter();
  const [status, setStatus] = useState<'' | ProductStatus>('');
  const [search, setSearch] = useState('');
  const [page, setPage] = useState(1);
  const products = useQuery({
    queryKey: ['products', store.id, status, search, page],
    queryFn: () => api.seller.products(store.id, { status: status || undefined, search: search || undefined, page }),
  });

  return (
    <>
      <PageHeader
        title="المنتجات"
        subtitle="منتجاتك في الكتالوج. المنتج الجديد يُراجَع قبل أن يظهر للزبائن؛ أضف سعرك وكميتك من «الأسعار والمخزون»."
        actions={<ButtonLink href="/products/new">منتج جديد</ButtonLink>}
      />
      <Tabs value={status} options={STATUSES} onChange={(s) => { setStatus(s); setPage(1); }} />
      <Card>
        <div className="mb-3 max-w-xs">
          <Input type="search" placeholder="ابحث بالاسم" value={search} onChange={(e) => { setSearch(e.target.value); setPage(1); }} aria-label="بحث" />
        </div>
        {products.isPending ? (
          <Loading />
        ) : products.isError ? (
          <ErrorBox error={products.error} retry={() => products.refetch()} />
        ) : (
          <>
            <DataTable
              rows={products.data.data}
              rowKey={(p) => p.id}
              onRowClick={(p) => router.push(`/products/${p.id}`)}
              empty="لا توجد منتجات هنا بعد."
              columns={[
                {
                  header: 'المنتج',
                  cell: (p) => (
                    <div className="flex items-center gap-3">
                      {p.image_url ? <img src={p.image_url} alt="" className="size-10 rounded-lg object-cover" /> : <span className="size-10 rounded-lg bg-background" />}
                      <div>
                        <p className="font-semibold">{p.name_ar}</p>
                        {p.status === 'rejected' && <p className="text-xs text-danger">{(p as { rejection_reason?: string }).rejection_reason}</p>}
                      </div>
                    </div>
                  ),
                },
                { header: 'الماركة', cell: (p) => p.brand?.name_ar ?? '—' },
                { header: 'أقل سعر حالي', cell: (p) => syp(p.min_price_minor) },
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
