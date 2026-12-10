'use client';

import type { OrderItem, StoreOrder } from '@teryaq/shared-types';
import { dateTime, percent, phone, syp } from '@teryaq/dashboard-kit/format';
import {
  Button,
  Card,
  DataTable,
  Dialog,
  ErrorBox,
  Field,
  Input,
  Loading,
  Notice,
  PageHeader,
  ReasonDialog,
  StatusBadge,
  Textarea,
  errorMessage,
  useApi,
  useToast,
} from '@teryaq/dashboard-kit/ui';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useParams } from 'next/navigation';
import { useState } from 'react';

import { useCurrentStore, useStore } from '@/lib/store';

const BY: Record<string, string> = { customer: 'الزبون', seller: 'المتجر', admin: 'الإدارة', system: 'النظام' };

export default function StoreOrderPage() {
  const api = useApi();
  const store = useCurrentStore();
  const { can } = useStore();
  const toast = useToast();
  const queryClient = useQueryClient();
  const { id } = useParams<{ id: string }>();
  const key = ['store-order', store.id, id];
  const order = useQuery({ queryKey: key, queryFn: () => api.storeOrders.get(store.id, Number(id)) });
  const [cancelling, setCancelling] = useState(false);
  const [itemToCancel, setItemToCancel] = useState<OrderItem | null>(null);
  const [next, setNext] = useState<StoreOrder['next_statuses'][number] | null>(null);

  if (order.isPending) return <Loading />;
  if (order.isError) return <ErrorBox error={order.error} retry={() => order.refetch()} />;
  const o = order.data;
  const updated = (fresh: StoreOrder, message: string) => {
    queryClient.setQueryData(key, fresh);
    queryClient.invalidateQueries({ queryKey: ['store-orders', store.id] });
    toast(message);
  };
  const forward = o.next_statuses.filter((s) => s.value !== 'cancelled');
  const canCancel = o.next_statuses.some((s) => s.value === 'cancelled');
  const editableItems = o.status === 'pending' || o.status === 'confirmed' || o.status === 'processing';

  return (
    <>
      <PageHeader
        title={<>طلب <span dir="ltr">{o.number}</span></>}
        subtitle={<>{dateTime(o.placed_at)} · <StatusBadge status={o.status} label={o.status_label} /></>}
        actions={
          <>
            {forward.map((s) => <Button key={s.value} onClick={() => setNext(s)}>{s.label}</Button>)}
            {canCancel && <Button variant="danger" onClick={() => setCancelling(true)}>إلغاء الطلب</Button>}
          </>
        }
      />
      <div className="grid gap-4 lg:grid-cols-3">
        <div className="flex flex-col gap-4 lg:col-span-2">
          {o.status === 'cancelled' && <Notice tone="red">أُلغي الطلب: {o.cancel_reason}</Notice>}
          <Card title="القطع">
            <DataTable
              rows={o.items}
              rowKey={(i) => i.id}
              columns={[
                {
                  header: 'المنتج',
                  cell: (i) => (
                    <div className="flex items-center gap-3">
                      {i.image_url ? <img src={i.image_url} alt="" className="size-10 rounded-lg object-cover" /> : <span className="size-10 rounded-lg bg-background" />}
                      <div>
                        <p className="font-semibold">{i.name_ar}</p>
                        <p className="text-xs text-muted">{i.variant_title ?? 'أساسي'} · <span dir="ltr">{i.sku}</span></p>
                      </div>
                    </div>
                  ),
                },
                { header: 'السعر', cell: (i) => syp(i.unit_price_minor) },
                { header: 'الكمية', cell: (i) => <>{i.quantity - i.cancelled_quantity}{i.cancelled_quantity > 0 && <span className="ms-1 text-xs text-danger">(أُلغي {i.cancelled_quantity})</span>}</> },
                { header: 'المجموع', cell: (i) => syp(i.line_total_minor) },
                {
                  header: '',
                  cell: (i) => editableItems && can('orders.process') && i.quantity > i.cancelled_quantity && o.items.length > 0 && (
                    <Button size="sm" variant="ghost" onClick={() => setItemToCancel(i)}>إلغاء قطعة</Button>
                  ),
                },
              ]}
            />
            <dl className="mt-4 grid max-w-sm grid-cols-2 gap-y-1 text-sm">
              <dt className="text-muted">المجموع الفرعي</dt><dd>{syp(o.subtotal_minor)}</dd>
              {o.discount_minor > 0 && <><dt className="text-muted">الخصم</dt><dd>− {syp(o.discount_minor)}</dd></>}
              <dt className="text-muted">التوصيل</dt><dd>{syp(o.shipping_minor)}</dd>
              <dt className="font-bold">الإجمالي (يدفعه الزبون عند الاستلام)</dt><dd className="font-bold">{syp(o.total_minor)}</dd>
              {can('finance.view') && (
                <>
                  <dt className="text-muted">عمولة المنصة ({percent(o.commission_bp / 10000)})</dt><dd>− {syp(o.commission_minor)}</dd>
                  <dt className="text-muted">صافي المتجر</dt><dd>{syp(o.seller_payable_minor)}</dd>
                </>
              )}
            </dl>
          </Card>
          <Card title="سجل الحالة">
            <ol className="flex flex-col gap-3">
              {o.history.map((h, i) => (
                <li key={i} className="flex gap-3 text-sm">
                  <span className="mt-1.5 size-2 shrink-0 rounded-full bg-primary" aria-hidden />
                  <div>
                    <p><span className="font-semibold">{h.status_label}</span> · {BY[h.by]}</p>
                    <p className="text-xs text-muted">{dateTime(h.at)}{h.note && ` · ${h.note}`}</p>
                  </div>
                </li>
              ))}
            </ol>
          </Card>
        </div>
        <div className="flex flex-col gap-4">
          <Card title="الزبون">
            <p className="font-semibold">{o.customer.name}</p>
            <p dir="ltr" className="text-end text-sm">{phone(o.customer.phone)}</p>
          </Card>
          <Card title="عنوان التوصيل">
            {o.address ? (
              <div className="text-sm leading-7">
                <p>{o.address.recipient_name} · <span dir="ltr">{phone(o.address.phone)}</span></p>
                <p>{[o.address.city, o.address.area, o.address.street].filter(Boolean).join('، ')}</p>
                {o.address.details && <p className="text-muted">{o.address.details}</p>}
              </div>
            ) : '—'}
          </Card>
          <Card title="الدفع والتوصيل">
            <p className="text-sm">{o.payment_method === 'cod' ? 'الدفع عند الاستلام' : o.payment_method}</p>
            {o.estimated_delivery_date && <p className="text-sm text-muted">التسليم المتوقع: {o.estimated_delivery_date}</p>}
            {o.notes && <p className="mt-2 rounded-lg bg-background p-2 text-sm">ملاحظة الزبون: {o.notes}</p>}
          </Card>
        </div>
      </div>

      <ReasonDialog
        open={cancelling}
        onClose={() => setCancelling(false)}
        title="إلغاء الطلب"
        label="سبب الإلغاء (يراه الزبون)"
        confirmLabel="إلغاء الطلب"
        danger
        onSubmit={(reason) => api.storeOrders.cancel(store.id, o.id, reason).then((f) => updated(f, 'أُلغي الطلب وعادت الكميات للمخزون'))}
      />
      {next && <StatusDialog order={o} next={next} onClose={() => setNext(null)} onDone={(f) => updated(f, `صار الطلب: ${f.status_label}`)} />}
      {itemToCancel && <CancelItemDialog order={o} item={itemToCancel} onClose={() => setItemToCancel(null)} onDone={(f) => updated(f, 'أُلغيت القطعة وأُعيد حساب الطلب')} />}
    </>
  );
}

function StatusDialog({ order, next, onClose, onDone }: { order: StoreOrder; next: StoreOrder['next_statuses'][number]; onClose: () => void; onDone: (o: StoreOrder) => void }) {
  const api = useApi();
  const store = useCurrentStore();
  const [note, setNote] = useState('');
  const [error, setError] = useState<unknown>(null);
  const [busy, setBusy] = useState(false);
  return (
    <Dialog open onClose={onClose} title={`${next.label}؟`}>
      <form className="flex flex-col gap-3" onSubmit={(e) => {
        e.preventDefault();
        setBusy(true);
        api.storeOrders.setStatus(store.id, order.id, next.value as 'confirmed', note || undefined).then((f) => { onDone(f); onClose(); }).catch(setError).finally(() => setBusy(false));
      }}>
        {error ? <Notice tone="red">{errorMessage(error)}</Notice> : null}
        {next.value === 'delivered' && <Notice>أكّد التسليم فقط بعد أن يستلم الزبون الطلب ويدفع المبلغ.</Notice>}
        <Field label="ملاحظة (اختياري، يراها الزبون)">{(id) => <Textarea id={id} rows={2} value={note} onChange={(e) => setNote(e.target.value)} />}</Field>
        <div className="flex justify-end gap-2">
          <Button variant="secondary" onClick={onClose}>رجوع</Button>
          <Button type="submit" loading={busy}>{next.label}</Button>
        </div>
      </form>
    </Dialog>
  );
}

function CancelItemDialog({ order, item, onClose, onDone }: { order: StoreOrder; item: OrderItem; onClose: () => void; onDone: (o: StoreOrder) => void }) {
  const api = useApi();
  const store = useCurrentStore();
  const left = item.quantity - item.cancelled_quantity;
  const [quantity, setQuantity] = useState('1');
  const [reason, setReason] = useState('');
  const [error, setError] = useState<unknown>(null);
  const [busy, setBusy] = useState(false);
  return (
    <Dialog open onClose={onClose} title={`إلغاء من: ${item.name_ar}`}>
      <form className="flex flex-col gap-3" onSubmit={(e) => {
        e.preventDefault();
        setBusy(true);
        api.storeOrders.cancelItem(store.id, order.id, item.id, Number(quantity), reason).then((f) => { onDone(f); onClose(); }).catch(setError).finally(() => setBusy(false));
      }}>
        {error ? <Notice tone="red">{errorMessage(error)}</Notice> : null}
        <p className="text-sm text-muted">يُستخدم عندما لا تتوفر كل الكمية. يُعاد حساب الإجمالي والخصم، ويُبلَّغ الزبون.</p>
        <Field label={`الكمية (حتى ${left})`}>{(id) => <Input id={id} type="number" min={1} max={left} value={quantity} onChange={(e) => setQuantity(e.target.value)} required />}</Field>
        <Field label="السبب">{(id) => <Textarea id={id} rows={2} value={reason} onChange={(e) => setReason(e.target.value)} required minLength={3} />}</Field>
        <div className="flex justify-end gap-2">
          <Button variant="secondary" onClick={onClose}>رجوع</Button>
          <Button type="submit" variant="danger" loading={busy}>إلغاء الكمية</Button>
        </div>
      </form>
    </Dialog>
  );
}
