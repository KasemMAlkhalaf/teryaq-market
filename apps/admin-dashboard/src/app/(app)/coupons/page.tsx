'use client';

import type { Coupon } from '@teryaq/shared-types';
import { date, poundsToMinor, syp } from '@teryaq/dashboard-kit/format';
import { Badge, Button, Card, DataTable, Dialog, ErrorBox, Field, Input, Loading, Notice, PageHeader, Select, errorMessage, fieldError, useApi, useToast } from '@teryaq/dashboard-kit/ui';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';

export default function CouponsPage() {
  const api = useApi();
  const toast = useToast();
  const queryClient = useQueryClient();
  const coupons = useQuery({ queryKey: ['coupons'], queryFn: () => api.admin.coupons() });
  const [editing, setEditing] = useState<Coupon | 'new' | null>(null);
  const refresh = () => queryClient.invalidateQueries({ queryKey: ['coupons'] });

  return (
    <>
      <PageHeader title="أكواد الخصم" subtitle="الخصم تتحمّله المنصة ويوزَّع على المتاجر بنسبة مشترياتها؛ لا يُنقص مستحقات البائع." actions={<Button onClick={() => setEditing('new')}>كود جديد</Button>} />
      <Card>
        {coupons.isPending ? <Loading /> : coupons.isError ? <ErrorBox error={coupons.error} retry={() => coupons.refetch()} /> : (
          <DataTable
            rows={coupons.data}
            rowKey={(c) => c.id}
            empty="لا أكواد."
            columns={[
              { header: 'الكود', cell: (c) => <><code dir="ltr" className="font-bold">{c.code}</code>{c.description_ar && <p className="text-xs text-muted">{c.description_ar}</p>}</> },
              { header: 'القيمة', cell: (c) => (c.type === 'percent' ? `${c.value}%${c.max_discount_minor ? ` حتى ${syp(c.max_discount_minor)}` : ''}` : syp(c.value)) },
              { header: 'الحد الأدنى', cell: (c) => (c.min_subtotal_minor ? syp(c.min_subtotal_minor) : '—') },
              { header: 'الاستخدام', cell: (c) => `${c.used_count}${c.usage_limit ? ` / ${c.usage_limit}` : ''}` },
              { header: 'الفترة', cell: (c) => (c.starts_at || c.ends_at ? `${c.starts_at ? date(c.starts_at) : '…'} – ${c.ends_at ? date(c.ends_at) : '…'}` : 'مفتوحة') },
              { header: 'الحالة', cell: (c) => (c.is_active ? <Badge tone="green">فعّال</Badge> : <Badge>متوقف</Badge>) },
              {
                header: '',
                cell: (c) => (
                  <div className="flex gap-1">
                    <Button size="sm" variant="ghost" onClick={() => setEditing(c)}>تعديل</Button>
                    <Button size="sm" variant="ghost" onClick={() => api.admin.updateCoupon(c.id, { is_active: !c.is_active }).then(() => { toast(c.is_active ? 'أُوقف الكود' : 'فُعّل الكود'); refresh(); }).catch((e) => toast(errorMessage(e), 'error'))}>{c.is_active ? 'إيقاف' : 'تفعيل'}</Button>
                  </div>
                ),
              },
            ]}
          />
        )}
      </Card>
      {editing && <CouponDialog coupon={editing === 'new' ? undefined : editing} onClose={() => setEditing(null)} onSaved={refresh} />}
    </>
  );
}

const minorToPounds = (v: number | null | undefined) => (v ? String(v / 100) : '');
const dayOf = (iso: string | null | undefined) => (iso ? iso.slice(0, 10) : '');

function CouponDialog({ coupon, onClose, onSaved }: { coupon?: Coupon; onClose: () => void; onSaved: () => void }) {
  const api = useApi();
  const toast = useToast();
  const [form, setForm] = useState({
    code: coupon?.code ?? '',
    description_ar: coupon?.description_ar ?? '',
    type: coupon?.type ?? ('percent' as Coupon['type']),
    value: coupon ? (coupon.type === 'percent' ? String(coupon.value) : minorToPounds(coupon.value)) : '',
    max_discount: minorToPounds(coupon?.max_discount_minor),
    min_subtotal: minorToPounds(coupon?.min_subtotal_minor),
    starts_at: dayOf(coupon?.starts_at),
    ends_at: dayOf(coupon?.ends_at),
    usage_limit: coupon?.usage_limit ? String(coupon.usage_limit) : '',
    per_user_limit: String(coupon?.per_user_limit ?? 1),
    is_active: coupon?.is_active ?? true,
  });
  const [error, setError] = useState<unknown>(null);
  const [busy, setBusy] = useState(false);
  const set = (k: keyof typeof form) => (e: { target: { value: string } }) => setForm({ ...form, [k]: e.target.value });
  const err = (n: string) => fieldError(error, n);

  const submit = () => {
    const input = {
      code: form.code.trim().toUpperCase(),
      description_ar: form.description_ar || null,
      type: form.type,
      value: form.type === 'percent' ? Number(form.value) : (poundsToMinor(form.value) ?? 0),
      max_discount_minor: form.type === 'percent' && form.max_discount ? poundsToMinor(form.max_discount) : null,
      min_subtotal_minor: form.min_subtotal ? (poundsToMinor(form.min_subtotal) ?? 0) : 0,
      starts_at: form.starts_at || null,
      ends_at: form.ends_at || null,
      usage_limit: form.usage_limit ? Number(form.usage_limit) : null,
      per_user_limit: Number(form.per_user_limit) || 1,
      is_active: form.is_active,
    };
    setBusy(true);
    (coupon ? api.admin.updateCoupon(coupon.id, input) : api.admin.createCoupon(input))
      .then(() => { toast('حُفظ الكود'); onSaved(); onClose(); })
      .catch(setError)
      .finally(() => setBusy(false));
  };

  return (
    <Dialog open onClose={onClose} title={coupon ? `تعديل ${coupon.code}` : 'كود خصم جديد'}>
      <form className="flex flex-col gap-3" onSubmit={(e) => { e.preventDefault(); submit(); }}>
        {error ? <Notice tone="red">{errorMessage(error)}</Notice> : null}
        <div className="grid grid-cols-2 gap-3">
          <Field label="الكود" error={err('code')}>{(id) => <Input id={id} dir="ltr" required value={form.code} onChange={set('code')} placeholder="EID25" />}</Field>
          <Field label="النوع">{(id) => (
            <Select id={id} value={form.type} onChange={(e) => setForm({ ...form, type: e.target.value as Coupon['type'] })}>
              <option value="percent">نسبة مئوية</option>
              <option value="fixed">مبلغ ثابت</option>
            </Select>
          )}</Field>
          <Field label={form.type === 'percent' ? 'النسبة (1–90)' : 'المبلغ (ل.س)'} error={err('value')}>{(id) => <Input id={id} inputMode="decimal" required value={form.value} onChange={set('value')} />}</Field>
          {form.type === 'percent' && <Field label="أقصى خصم (ل.س، اختياري)" error={err('max_discount_minor')}>{(id) => <Input id={id} inputMode="decimal" value={form.max_discount} onChange={set('max_discount')} />}</Field>}
          <Field label="أقل مبلغ للطلب (ل.س)" error={err('min_subtotal_minor')}>{(id) => <Input id={id} inputMode="decimal" value={form.min_subtotal} onChange={set('min_subtotal')} />}</Field>
          <Field label="يبدأ">{(id) => <Input id={id} type="date" value={form.starts_at} onChange={set('starts_at')} />}</Field>
          <Field label="ينتهي" error={err('ends_at')}>{(id) => <Input id={id} type="date" value={form.ends_at} onChange={set('ends_at')} />}</Field>
          <Field label="عدد الاستخدامات الكلي (اختياري)">{(id) => <Input id={id} inputMode="numeric" value={form.usage_limit} onChange={set('usage_limit')} />}</Field>
          <Field label="لكل زبون">{(id) => <Input id={id} inputMode="numeric" value={form.per_user_limit} onChange={set('per_user_limit')} />}</Field>
          <div className="col-span-2"><Field label="وصف (يظهر للزبون)">{(id) => <Input id={id} value={form.description_ar} onChange={set('description_ar')} />}</Field></div>
          <label className="flex items-center gap-2 text-sm"><input type="checkbox" className="size-4" checked={form.is_active} onChange={(e) => setForm({ ...form, is_active: e.target.checked })} />فعّال</label>
        </div>
        <div className="flex justify-end gap-2">
          <Button variant="secondary" onClick={onClose}>إلغاء</Button>
          <Button type="submit" loading={busy}>حفظ</Button>
        </div>
      </form>
    </Dialog>
  );
}
