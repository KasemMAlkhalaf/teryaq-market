'use client';

import type { ReportPeriod } from '@teryaq/shared-types';
import { ColumnChart } from '@teryaq/dashboard-kit/chart';
import { compactSyp, percent, syp } from '@teryaq/dashboard-kit/format';
import { ButtonLink, Card, DataTable, ErrorBox, Loading, PageHeader, Stat, Tabs, useApi } from '@teryaq/dashboard-kit/ui';
import { useQuery } from '@tanstack/react-query';
import { useState } from 'react';

import { useCurrentStore, useStore } from '@/lib/store';

const PERIODS: { value: ReportPeriod; label: string }[] = [
  { value: '7d', label: 'آخر 7 أيام' },
  { value: '30d', label: 'آخر 30 يوماً' },
  { value: '90d', label: 'آخر 90 يوماً' },
];

/** Spec §8 overview: orders, revenue, pending/completed/cancelled, low stock, best sellers. */
export default function OverviewPage() {
  const api = useApi();
  const store = useCurrentStore();
  const { can } = useStore();
  const [period, setPeriod] = useState<ReportPeriod>('30d');
  const report = useQuery({
    queryKey: ['report', store.id, period],
    queryFn: () => api.reports.store(store.id, period),
    enabled: can('reports.view'),
  });

  if (!can('reports.view')) {
    return (
      <>
        <PageHeader title={`أهلاً في ${store.name}`} subtitle={`دورك: ${store.my_role_label ?? ''}`} />
        <Card><p>استخدم القائمة للوصول إلى المهام المسموحة لك في هذا المتجر.</p></Card>
      </>
    );
  }

  return (
    <>
      <PageHeader
        title="نظرة عامة"
        subtitle={store.status !== 'active' ? `حالة المتجر: ${store.status_label}` : undefined}
        actions={can('orders.process') ? <ButtonLink href="/orders">الطلبات الجديدة</ButtonLink> : undefined}
      />
      <Tabs value={period} options={PERIODS} onChange={setPeriod} />
      {report.isPending ? (
        <Loading />
      ) : report.isError ? (
        <ErrorBox error={report.error} retry={() => report.refetch()} />
      ) : (
        <div className="flex flex-col gap-4">
          <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
            <Stat label="الطلبات" value={report.data.orders} hint={`${report.data.pending} بانتظار تأكيدك`} tone={report.data.pending > 0 ? 'warn' : undefined} />
            <Stat label="المبيعات" value={syp(report.data.gross_sales_minor)} hint="كل الطلبات غير الملغاة" />
            <Stat label="الإيرادات" value={syp(report.data.revenue_minor)} hint="الطلبات المسلَّمة" />
            <Stat label="متوسط الطلب" value={syp(report.data.average_order_minor)} hint={`نسبة الإلغاء ${percent(report.data.cancellation_rate)}`} />
            {report.data.finance && (
              <>
                <Stat label="عمولة ترياق" value={syp(report.data.finance.commission_minor)} hint="على الطلبات المسلَّمة" />
                <Stat label="مستحقاتك" value={syp(report.data.finance.payable_minor)} hint="المسلَّم بعد العمولة + التوصيل" />
              </>
            )}
            <Stat label="مكتملة" value={(report.data.by_status.completed ?? 0) + (report.data.by_status.delivered ?? 0)} />
            <Stat label="ملغاة" value={report.data.by_status.cancelled ?? 0} />
          </div>

          <Card>
            <ColumnChart
              title="المبيعات اليومية (ل.س)"
              points={report.data.series.map((p) => ({ label: p.date, value: p.gross_minor }))}
              format={syp}
              axisFormat={compactSyp}
            />
          </Card>
          <Card>
            <ColumnChart title="عدد الطلبات اليومي" points={report.data.series.map((p) => ({ label: p.date, value: p.orders }))} format={(v) => `${v} طلب`} axisFormat={(v) => String(v)} height={140} />
          </Card>

          <div className="grid gap-4 lg:grid-cols-2">
            <Card title="الأكثر مبيعاً">
              <DataTable
                rows={report.data.best_sellers}
                rowKey={(r) => r.product_id}
                empty="لا مبيعات في هذه الفترة."
                columns={[
                  { header: 'المنتج', cell: (r) => r.name_ar },
                  { header: 'القطع', cell: (r) => r.units },
                  { header: 'المبيعات', cell: (r) => syp(r.gross_minor) },
                ]}
              />
            </Card>
            <Card title="مخزون منخفض" actions={can('inventory.manage') ? <ButtonLink href="/offers?low_stock=1" variant="secondary">إدارة المخزون</ButtonLink> : undefined}>
              <DataTable
                rows={report.data.low_stock}
                rowKey={(r) => r.offer_id}
                empty="كل المنتجات فوق حد التنبيه."
                columns={[
                  { header: 'المنتج', cell: (r) => `${r.name_ar}${r.variant ? ` · ${r.variant}` : ''}` },
                  { header: 'المتوفر', cell: (r) => <span className={r.available <= 0 ? 'font-bold text-danger' : ''}>{r.available}</span> },
                  { header: 'حد التنبيه', cell: (r) => r.threshold },
                ]}
              />
            </Card>
          </div>
        </div>
      )}
    </>
  );
}
