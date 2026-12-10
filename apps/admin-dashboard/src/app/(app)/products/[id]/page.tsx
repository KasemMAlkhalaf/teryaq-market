'use client';

import { dateTime } from '@teryaq/dashboard-kit/format';
import { Button, Card, DataTable, ErrorBox, Loading, Notice, PageHeader, ReasonDialog, StatusBadge, errorMessage, useApi, useToast } from '@teryaq/dashboard-kit/ui';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useParams } from 'next/navigation';
import { useState } from 'react';

export default function ReviewProductPage() {
  const api = useApi();
  const toast = useToast();
  const queryClient = useQueryClient();
  const { id } = useParams<{ id: string }>();
  const key = ['admin-product', id];
  const product = useQuery({ queryKey: key, queryFn: () => api.admin.product(Number(id)) });
  const [dialog, setDialog] = useState<'reject' | 'take-down' | null>(null);

  if (product.isPending) return <Loading />;
  if (product.isError) return <ErrorBox error={product.error} retry={() => product.refetch()} />;
  const p = product.data;
  const done = (message: string) => (fresh: typeof p) => {
    queryClient.setQueryData(key, fresh);
    queryClient.invalidateQueries({ queryKey: ['admin-products'] });
    queryClient.invalidateQueries({ queryKey: ['queues'] });
    toast(message);
  };

  return (
    <>
      <PageHeader
        title={p.name_ar}
        subtitle={<>{p.category.breadcrumb.map((b) => b.name_ar).join(' ‹ ')} · <StatusBadge status={p.status} label={p.status_label} />{p.seller && <> · البائع: {p.seller.legal_name}</>}</>}
        actions={
          <>
            {p.status === 'pending_review' && <Button onClick={() => api.admin.approveProduct(p.id).then(done('قُبل المنتج ونُشر')).catch((e) => toast(errorMessage(e), 'error'))}>قبول ونشر</Button>}
            {p.status === 'pending_review' && <Button variant="danger" onClick={() => setDialog('reject')}>رفض</Button>}
            {p.status === 'active' && <Button variant="danger" onClick={() => setDialog('take-down')}>إيقاف النشر</Button>}
          </>
        }
      />
      <div className="grid gap-4 lg:grid-cols-3">
        <div className="flex flex-col gap-4 lg:col-span-2">
          {p.status === 'rejected' && p.rejection_reason && <Notice tone="red">سبب الرفض: {p.rejection_reason}</Notice>}
          <Card title="الصور">
            <div className="flex flex-wrap gap-3">
              {p.images.map((img) => (
                <a key={img.id} href={img.url} target="_blank" rel="noreferrer"><img src={img.url} alt={img.alt} className="size-32 rounded-xl border border-line object-cover" /></a>
              ))}
              {p.images.length === 0 && <p className="text-sm text-danger">لا صور.</p>}
            </div>
          </Card>
          <Card title="الوصف">
            <p className="whitespace-pre-line text-sm leading-7">{p.description_ar || '—'}</p>
          </Card>
          <Card title="الأنواع">
            <DataTable
              rows={p.variants}
              rowKey={(v) => v.id}
              columns={[
                { header: 'النوع', cell: (v) => v.title_ar ?? 'أساسي' },
                { header: 'SKU', cell: (v) => <span dir="ltr">{v.sku}</span> },
                { header: '', cell: (v) => (v.is_default ? 'الأساسي' : v.is_active ? '' : 'متوقف') },
              ]}
            />
          </Card>
        </div>
        <div className="flex flex-col gap-4">
          <Card title="التفاصيل">
            <dl className="grid grid-cols-[auto_1fr] gap-x-3 gap-y-1.5 text-sm">
              <dt className="text-muted">الاسم الإنجليزي</dt><dd dir="ltr" className="text-end">{p.name_en ?? '—'}</dd>
              <dt className="text-muted">الماركة</dt><dd>{p.brand?.name_ar ?? '—'}</dd>
              <dt className="text-muted">أُرسل</dt><dd>{dateTime(p.submitted_at)}</dd>
              {p.reviewed_at && <><dt className="text-muted">رُوجع</dt><dd>{dateTime(p.reviewed_at)}</dd></>}
            </dl>
          </Card>
          <Card title="المواصفات">
            <dl className="grid grid-cols-[auto_1fr] gap-x-3 gap-y-1.5 text-sm">
              {p.specs.map((s) => (
                <div key={s.code} className="contents"><dt className="text-muted">{s.name_ar}</dt><dd>{typeof s.value === 'boolean' ? (s.value ? 'نعم' : 'لا') : `${s.value}${s.unit ? ` ${s.unit}` : ''}`}</dd></div>
              ))}
            </dl>
            {p.specs.length === 0 && <p className="text-sm text-muted">لا مواصفات.</p>}
          </Card>
        </div>
      </div>
      <ReasonDialog open={dialog === 'reject'} onClose={() => setDialog(null)} title="رفض المنتج" label="السبب (يراه البائع ليصحّح)" confirmLabel="رفض" danger
        onSubmit={(r) => api.admin.rejectProduct(p.id, r).then(done('رُفض المنتج'))} />
      <ReasonDialog open={dialog === 'take-down'} onClose={() => setDialog(null)} title="إيقاف نشر المنتج" label="السبب (يراه البائع)" confirmLabel="إيقاف النشر" danger
        onSubmit={(r) => api.admin.takeDownProduct(p.id, r).then(done('أُوقف نشر المنتج'))} />
    </>
  );
}
