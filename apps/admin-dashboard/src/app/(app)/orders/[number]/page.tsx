'use client';

import type { AdminOrder, SellerOrderStatus } from '@teryaq/shared-types';
import { dateTime, phone, syp } from '@teryaq/dashboard-kit/format';
import { Button, Card, DataTable, Dialog, ErrorBox, Field, Loading, Notice, PageHeader, Select, StatusBadge, Textarea, errorMessage, useApi, useToast } from '@teryaq/dashboard-kit/ui';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useParams } from 'next/navigation';
import { useState } from 'react';

import { useCan } from '@/lib/can';

const STATUS_LABELS: Record<SellerOrderStatus, string> = {
  pending: 'بانتظار التأكيد',
  confirmed: 'مؤكد',
  processing: 'قيد التجهيز',
  shipped: 'مع التوصيل',
  delivered: 'تم التسليم',
  completed: 'مكتمل',
  cancelled: 'ملغى',
};
const PAYMENT: Record<string, string> = { pending: 'بانتظار الدفع', paid: 'مدفوع', failed: 'فشل', cancelled: 'ملغى', refunded: 'مُسترد' };
const BY: Record<string, string> = { customer: 'الزبون', seller: 'المتجر', admin: 'الإدارة', system: 'النظام' };

type Part = AdminOrder['seller_orders'][number];

export default function AdminOrderPage() {
  const api = useApi();
  const can = useCan();
  const toast = useToast();
  const queryClient = useQueryClient();
  const { number } = useParams<{ number: string }>();
  const key = ['admin-order', number];
  const order = useQuery({ queryKey: key, queryFn: () => api.admin.order(decodeURIComponent(number)) });
  const [changing, setChanging] = useState<Part | null>(null);

  if (order.isPending) return <Loading />;
  if (order.isError) return <ErrorBox error={order.error} retry={() => order.refetch()} />;
  const o = order.data;

  return (
    <>
      <PageHeader title={<>طلب <span dir="ltr">{o.number}</span></>} subtitle={<>{dateTime(o.placed_at)} · <StatusBadge status={o.status} label={o.status_label} /> · {o.payment_status_label}</>} />
      <div className="grid gap-4 lg:grid-cols-3">
        <div className="flex flex-col gap-4 lg:col-span-2">
          {o.seller_orders.map((so) => (
            <Card
              key={so.id}
              title={<>{so.store?.name ?? 'متجر محذوف'} · <span dir="ltr" className="text-sm font-normal">{so.number}</span></>}
              actions={<div className="flex items-center gap-2"><StatusBadge status={so.status} label={so.status_label} />{can('orders.manage') && !['completed', 'cancelled'].includes(so.status) && <Button size="sm" variant="secondary" onClick={() => setChanging(so)}>تغيير الحالة</Button>}</div>}
            >
              {so.status === 'cancelled' && <Notice tone="red">أُلغي ({BY[so.cancelled_by ?? ''] ?? so.cancelled_by}): {so.cancel_reason}</Notice>}
              <DataTable
                rows={so.items}
                rowKey={(i) => i.id}
                columns={[
                  { header: 'المنتج', cell: (i) => <>{i.name_ar}<p className="text-xs text-muted">{i.variant_title ?? 'أساسي'}</p></> },
                  { header: 'السعر', cell: (i) => syp(i.unit_price_minor) },
                  { header: 'الكمية', cell: (i) => <>{i.quantity - i.cancelled_quantity}{i.cancelled_quantity > 0 && <span className="ms-1 text-xs text-danger">(أُلغي {i.cancelled_quantity})</span>}</> },
                  { header: 'المجموع', cell: (i) => syp(i.line_total_minor) },
                ]}
              />
              <dl className="mt-3 grid max-w-md grid-cols-2 gap-y-1 text-sm">
                <dt className="text-muted">إجمالي المتجر</dt><dd>{syp(so.total_minor)}</dd>
                {can('finance.view') && <><dt className="text-muted">العمولة</dt><dd>{syp(so.commission_minor)}</dd><dt className="text-muted">مستحق المتجر</dt><dd>{syp(so.seller_payable_minor)}</dd></>}
              </dl>
              <details className="mt-3 text-sm">
                <summary className="cursor-pointer text-primary">سجل الحالة ({so.history.length})</summary>
                <ol className="mt-2 flex flex-col gap-1">
                  {so.history.map((h, i) => <li key={i}><span className="font-semibold">{h.status_label}</span> · {BY[h.by]} · <span className="text-muted">{dateTime(h.at)}{h.note && ` · ${h.note}`}</span></li>)}
                </ol>
              </details>
            </Card>
          ))}
        </div>
        <div className="flex flex-col gap-4">
          <Card title="الزبون">
            <p className="font-semibold">{o.customer.name}</p>
            <p dir="ltr" className="text-end text-sm">{phone(o.customer.phone)}</p>
          </Card>
          <Card title="العنوان">
            <div className="text-sm leading-7">
              <p>{o.address.recipient_name} · <span dir="ltr">{phone(o.address.phone)}</span></p>
              <p>{[o.address.city, o.address.area, o.address.street].filter(Boolean).join('، ')}</p>
              {o.address.details && <p className="text-muted">{o.address.details}</p>}
            </div>
          </Card>
          <Card title="المبالغ">
            <dl className="grid grid-cols-2 gap-y-1 text-sm">
              <dt className="text-muted">المجموع الفرعي</dt><dd>{syp(o.totals.subtotal_minor)}</dd>
              <dt className="text-muted">الخصم{o.coupon_code && ` (${o.coupon_code})`}</dt><dd>{syp(o.totals.discount_minor)}</dd>
              <dt className="text-muted">التوصيل</dt><dd>{syp(o.totals.shipping_minor)}</dd>
              <dt className="font-bold">الإجمالي</dt><dd className="font-bold">{syp(o.totals.total_minor)}</dd>
            </dl>
            {o.payments.map((p, i) => <p key={i} className="mt-2 text-xs text-muted">{p.method === 'cod' ? 'دفع عند الاستلام' : p.method} · {PAYMENT[p.status] ?? p.status} · {syp(p.amount_minor)}</p>)}
          </Card>
          {o.notes && <Card title="ملاحظة الزبون"><p className="text-sm">{o.notes}</p></Card>}
        </div>
      </div>
      {changing && (
        <StatusDialog
          part={changing}
          onClose={() => setChanging(null)}
          onSubmit={(status, note) => api.admin.setSellerOrderStatus(changing.id, status, note).then((fresh) => {
            queryClient.setQueryData(key, fresh);
            queryClient.invalidateQueries({ queryKey: ['admin-orders'] });
            toast('حُدّثت الحالة');
          })}
        />
      )}
    </>
  );
}

function StatusDialog({ part, onClose, onSubmit }: { part: Part; onClose: () => void; onSubmit: (s: SellerOrderStatus, note?: string) => Promise<unknown> }) {
  const order: SellerOrderStatus[] = ['pending', 'confirmed', 'processing', 'shipped', 'delivered', 'completed'];
  const options = [...order.slice(order.indexOf(part.status) + 1), 'cancelled' as const];
  const [status, setStatus] = useState<SellerOrderStatus>(options[0]);
  const [note, setNote] = useState('');
  const [error, setError] = useState<unknown>(null);
  const [busy, setBusy] = useState(false);
  return (
    <Dialog open onClose={onClose} title={`تغيير حالة ${part.store?.name ?? ''}`}>
      <form className="flex flex-col gap-3" onSubmit={(e) => {
        e.preventDefault();
        setBusy(true);
        onSubmit(status, note || undefined).then(onClose).catch(setError).finally(() => setBusy(false));
      }}>
        {error ? <Notice tone="red">{errorMessage(error)}</Notice> : null}
        <p className="text-sm text-muted">تدخّل الإدارة يُسجَّل باسمك ويراه الزبون والمتجر. الإلغاء يعيد الكميات للمخزون.</p>
        <Field label="الحالة الجديدة">{(id) => (
          <Select id={id} value={status} onChange={(e) => setStatus(e.target.value as SellerOrderStatus)}>
            {options.map((s) => <option key={s} value={s}>{STATUS_LABELS[s]}</option>)}
          </Select>
        )}</Field>
        <Field label={status === 'cancelled' ? 'سبب الإلغاء (مطلوب)' : 'ملاحظة (اختياري)'}>{(id) => <Textarea id={id} rows={2} value={note} onChange={(e) => setNote(e.target.value)} required={status === 'cancelled'} />}</Field>
        <div className="flex justify-end gap-2">
          <Button variant="secondary" onClick={onClose}>رجوع</Button>
          <Button type="submit" variant={status === 'cancelled' ? 'danger' : 'primary'} loading={busy}>تطبيق</Button>
        </div>
      </form>
    </Dialog>
  );
}
