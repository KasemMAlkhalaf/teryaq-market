'use client';

import type { ReportPeriod } from '@teryaq/shared-types';
import { ColumnChart } from '@teryaq/dashboard-kit/chart';
import { compactSyp, syp } from '@teryaq/dashboard-kit/format';
import { Card, DataTable, ErrorBox, Loading, PageHeader, Stat, Tabs, useApi } from '@teryaq/dashboard-kit/ui';
import { useQuery } from '@tanstack/react-query';
import Link from 'next/link';
import { useState } from 'react';

import { useCan } from '@/lib/can';

const PERIODS: { value: ReportPeriod; label: string }[] = [
  { value: '7d', label: 'آخر 7 أيام' },
  { value: '30d', label: 'آخر 30 يوماً' },
  { value: '90d', label: 'آخر 90 يوماً' },
];

/** Spec §9: what's waiting, then the marketplace's numbers (finance.view). */
export default function HomePage() {
  const api = useApi();
  const can = useCan();
  const [period, setPeriod] = useState<ReportPeriod>('30d');
  const queues = useQuery({ queryKey: ['queues'], queryFn: () => api.reports.queues(), enabled: can('users.view') });
  const report = useQuery({ queryKey: ['marketplace', period], queryFn: () => api.reports.marketplace(period), enabled: can('finance.view') });
  const q = queues.data;

  return (
    <>
      <PageHeader title="الرئيسية" subtitle="ما ينتظر المراجعة، وأرقام السوق." />
      {q && (
        <div className="mb-6 grid grid-cols-2 gap-3 lg:grid-cols-6">
          <QueueStat href="/sellers" show={can('sellers.review')} label="طلبات بيع جديدة" value={q.pending_sellers} />
          <QueueStat href="/products" show={can('products.moderate')} label="منتجات للمراجعة" value={q.pending_products} />
          <QueueStat href="/orders" show={can('orders.view_all')} label="طلبات مفتوحة" value={q.open_orders} />
          <QueueStat href="/orders" show={can('orders.view_all')} label="متأخرة بالتأكيد" hint="تنتظر المتجر أكثر من يوم" value={q.late_orders} />
          <Stat label="متاجر فعّالة" value={q.stores} />
          <Stat label="الزبائن" value={q.customers} />
        </div>
      )}
      {queues.isError && <ErrorBox error={queues.error} retry={() => queues.refetch()} />}

      {can('finance.view') && (
        <>
          <Tabs value={period} options={PERIODS} onChange={setPeriod} />
          {report.isPending ? <Loading /> : report.isError ? <ErrorBox error={report.error} retry={() => report.refetch()} /> : (
            <div className="flex flex-col gap-4">
              <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                <Stat label="إجمالي المبيعات (GMV)" value={syp(report.data.gmv_minor)} hint={`${report.data.orders} طلب متجر غير ملغى`} />
                <Stat label="المسلَّم" value={syp(report.data.delivered_sales_minor)} />
                <Stat label="العمولات" value={syp(report.data.commission_minor)} hint="على الطلبات المسلَّمة" />
                <Stat label="إيراد المنصة" value={syp(report.data.marketplace_revenue_minor)} hint="العمولات ناقص الخصومات" />
                <Stat label="مستحقات البائعين" value={syp(report.data.seller_payables_minor)} />
                <Stat label="الخصومات" value={syp(report.data.discounts_minor)} />
                <Stat label="رسوم التوصيل" value={syp(report.data.shipping_minor)} />
                <Stat label="زبائن جدد" value={report.data.new_customers} />
              </div>
              <Card>
                <ColumnChart title="المبيعات اليومية في السوق (ل.س)" points={report.data.series.map((p) => ({ label: p.date, value: p.gross_minor }))} format={syp} axisFormat={compactSyp} />
              </Card>
              <Card>
                <ColumnChart title="الطلبات اليومية" points={report.data.series.map((p) => ({ label: p.date, value: p.orders }))} format={(v) => `${v} طلب`} axisFormat={(v) => String(v)} height={140} />
              </Card>
              <div className="grid gap-4 lg:grid-cols-2">
                <Card title="أكثر المتاجر مبيعاً">
                  <DataTable
                    rows={report.data.top_stores}
                    rowKey={(r) => r.store_id}
                    empty="لا مبيعات في هذه الفترة."
                    columns={[
                      { header: 'المتجر', cell: (r) => r.name ?? `#${r.store_id}` },
                      { header: 'الطلبات', cell: (r) => r.orders },
                      { header: 'المبيعات', cell: (r) => syp(r.gross_minor) },
                    ]}
                  />
                </Card>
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
              </div>
              <p className="text-xs text-muted">المرتجعات: 0 (الاسترجاع المالي يأتي مع بوابات الدفع في مرحلة لاحقة).</p>
            </div>
          )}
        </>
      )}
    </>
  );
}

function QueueStat({ href, show, label, hint, value }: { href: string; show: boolean; label: string; hint?: string; value: number }) {
  const stat = <Stat label={label} value={value} hint={hint} tone={value > 0 ? 'warn' : undefined} />;
  return show ? <Link href={href} className="rounded-2xl focus-visible:outline-2 focus-visible:outline-primary">{stat}</Link> : stat;
}
