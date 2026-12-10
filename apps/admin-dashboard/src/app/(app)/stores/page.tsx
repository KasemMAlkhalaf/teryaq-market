'use client';

import type { Store, StoreStatus } from '@teryaq/shared-types';
import { date } from '@teryaq/dashboard-kit/format';
import { Button, Card, DataTable, ErrorBox, Input, Loading, PageHeader, Pagination, ReasonDialog, StatusBadge, Tabs, errorMessage, useApi, useToast } from '@teryaq/dashboard-kit/ui';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';

const STATUSES: { value: '' | StoreStatus; label: string }[] = [
  { value: '', label: 'الكل' },
  { value: 'active', label: 'مفتوحة' },
  { value: 'inactive', label: 'مغلقة مؤقتاً' },
  { value: 'suspended', label: 'موقوفة' },
];

export default function StoresPage() {
  const api = useApi();
  const toast = useToast();
  const queryClient = useQueryClient();
  const [status, setStatus] = useState<'' | StoreStatus>('');
  const [search, setSearch] = useState('');
  const [page, setPage] = useState(1);
  const [suspending, setSuspending] = useState<Store | null>(null);
  const stores = useQuery({
    queryKey: ['admin-stores', status, search, page],
    queryFn: () => api.admin.stores({ status: status || undefined, search: search || undefined, page }),
  });
  const refresh = () => queryClient.invalidateQueries({ queryKey: ['admin-stores'] });

  return (
    <>
      <PageHeader title="المتاجر" subtitle="إيقاف متجر يخفي منتجاته فوراً ويمنع الطلب منه؛ الطلبات القائمة تبقى قابلة للتنفيذ." />
      <Tabs value={status} options={STATUSES} onChange={(s) => { setStatus(s); setPage(1); }} />
      <Card>
        <div className="mb-3 max-w-xs">
          <Input type="search" aria-label="بحث" placeholder="اسم المتجر" value={search} onChange={(e) => { setSearch(e.target.value); setPage(1); }} />
        </div>
        {stores.isPending ? <Loading /> : stores.isError ? <ErrorBox error={stores.error} retry={() => stores.refetch()} /> : (
          <>
            <DataTable
              rows={stores.data.data}
              rowKey={(s) => s.id}
              empty="لا متاجر."
              columns={[
                {
                  header: 'المتجر',
                  cell: (s) => (
                    <div className="flex items-center gap-3">
                      {s.logo_url ? <img src={s.logo_url} alt="" className="size-9 rounded-lg object-cover" /> : <span className="size-9 rounded-lg bg-background" />}
                      <div><p className="font-semibold">{s.name}</p>{s.suspension_reason && s.status === 'suspended' && <p className="text-xs text-danger">{s.suspension_reason}</p>}</div>
                    </div>
                  ),
                },
                { header: 'المدينة', cell: (s) => s.city },
                { header: 'التقييم', cell: (s) => (s.rating_count ? `${s.rating_avg.toFixed(1)} (${s.rating_count})` : '—') },
                { header: 'منذ', cell: (s) => date(s.created_at) },
                { header: 'الحالة', cell: (s) => <StatusBadge status={s.status} label={s.status_label} /> },
                {
                  header: '',
                  cell: (s) => s.status === 'suspended'
                    ? <Button size="sm" variant="ghost" onClick={() => api.admin.reinstateStore(s.id).then(() => { toast('أُعيد تفعيل المتجر'); refresh(); }).catch((e) => toast(errorMessage(e), 'error'))}>إعادة التفعيل</Button>
                    : <Button size="sm" variant="ghost" onClick={() => setSuspending(s)}>إيقاف</Button>,
                },
              ]}
            />
            <Pagination page={stores.data.meta.page} lastPage={stores.data.meta.last_page} onChange={setPage} />
          </>
        )}
      </Card>
      <ReasonDialog open={!!suspending} onClose={() => setSuspending(null)} title={`إيقاف ${suspending?.name ?? ''}`} label="السبب (يراه البائع)" confirmLabel="إيقاف" danger
        onSubmit={(r) => api.admin.suspendStore(suspending!.id, r).then(() => { toast('أُوقف المتجر'); refresh(); })} />
    </>
  );
}
