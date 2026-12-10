'use client';

import type { Store } from '@teryaq/shared-types';
import { Button, Card, Field, Input, Notice, PageHeader, StatusBadge, Textarea, errorMessage, fieldError, useApi, useToast } from '@teryaq/dashboard-kit/ui';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';

import { useCurrentStore, useStore } from '@/lib/store';

export default function SettingsPage() {
  const store = useCurrentStore();
  return <StoreSettings key={store.id} store={store} />;
}

function StoreSettings({ store }: { store: Store }) {
  const api = useApi();
  const { can } = useStore();
  const toast = useToast();
  const queryClient = useQueryClient();
  const refresh = () => queryClient.invalidateQueries({ queryKey: ['stores'] });
  const [form, setForm] = useState({
    name: store.name,
    city: store.city,
    phone: store.phone ?? '',
    address: store.address ?? '',
    description: store.description ?? '',
    return_policy: store.return_policy ?? '',
  });
  const set = (k: keyof typeof form) => (e: { target: { value: string } }) => setForm({ ...form, [k]: e.target.value });
  const save = useMutation({
    mutationFn: () => api.seller.updateStore(store.id, {
      ...form,
      phone: form.phone || null,
      address: form.address || null,
      description: form.description || null,
      return_policy: form.return_policy || null,
    }),
    onSuccess: () => { toast('حُفظت بيانات المتجر'); refresh(); },
  });
  const editable = can('store.edit');

  const upload = (kind: 'logo' | 'banner', file: File | undefined) => {
    if (!file) return;
    api.seller.uploadStoreImage(store.id, kind, file, file.name).then(() => { toast(kind === 'logo' ? 'تغيّر الشعار' : 'تغيّر الغلاف'); refresh(); }).catch((e) => toast(errorMessage(e), 'error'));
  };

  return (
    <>
      <PageHeader title="إعدادات المتجر" subtitle={<>الحالة: <StatusBadge status={store.status} label={store.status_label} /></>}
        actions={editable && store.status !== 'suspended' && (
          <Button variant="secondary" onClick={() =>
            api.seller.setStoreStatus(store.id, store.status === 'active' ? 'inactive' : 'active')
              .then(() => { toast(store.status === 'active' ? 'أُغلق المتجر مؤقتاً' : 'فُتح المتجر'); refresh(); })
              .catch((e) => toast(errorMessage(e), 'error'))
          }>{store.status === 'active' ? 'إغلاق مؤقت' : 'فتح المتجر'}</Button>
        )}
      />
      <div className="flex flex-col gap-4">
        {store.status === 'suspended' && <Notice tone="red">المتجر موقوف من الإدارة: {store.suspension_reason}</Notice>}
        {store.status === 'inactive' && <Notice>المتجر مغلق مؤقتاً: منتجاتك لا تظهر للزبائن.</Notice>}
        <Card title="الصور">
          <div className="flex flex-wrap items-start gap-6">
            <div>
              <p className="mb-2 text-sm font-semibold">الشعار</p>
              {store.logo_url ? <img src={store.logo_url} alt="الشعار" className="size-24 rounded-2xl border border-line object-cover" /> : <div className="size-24 rounded-2xl bg-background" />}
              {editable && <Input type="file" accept="image/jpeg,image/png,image/webp" aria-label="رفع شعار" className="mt-2 max-w-56 pt-1.5" onChange={(e) => upload('logo', e.target.files?.[0])} />}
            </div>
            <div className="min-w-64 flex-1">
              <p className="mb-2 text-sm font-semibold">الغلاف</p>
              {store.banner_url ? <img src={store.banner_url} alt="الغلاف" className="h-24 w-full rounded-2xl border border-line object-cover" /> : <div className="h-24 rounded-2xl bg-background" />}
              {editable && <Input type="file" accept="image/jpeg,image/png,image/webp" aria-label="رفع غلاف" className="mt-2 max-w-56 pt-1.5" onChange={(e) => upload('banner', e.target.files?.[0])} />}
            </div>
          </div>
        </Card>
        <form onSubmit={(e) => { e.preventDefault(); save.mutate(); }}>
          <Card title="البيانات">
            {save.isError && <Notice tone="red">{errorMessage(save.error)}</Notice>}
            <fieldset disabled={!editable} className="mt-2 grid gap-3 sm:grid-cols-2">
              <Field label="اسم المتجر" error={fieldError(save.error, 'name')}>{(id) => <Input id={id} value={form.name} onChange={set('name')} required />}</Field>
              <Field label="المدينة" error={fieldError(save.error, 'city')}>{(id) => <Input id={id} value={form.city} onChange={set('city')} required />}</Field>
              <Field label="هاتف المتجر" error={fieldError(save.error, 'phone')}>{(id) => <Input id={id} dir="ltr" inputMode="tel" value={form.phone} onChange={set('phone')} />}</Field>
              <Field label="العنوان">{(id) => <Input id={id} value={form.address} onChange={set('address')} />}</Field>
              <div className="sm:col-span-2"><Field label="نبذة">{(id) => <Textarea id={id} rows={3} value={form.description} onChange={set('description')} />}</Field></div>
              <div className="sm:col-span-2"><Field label="سياسة الإرجاع">{(id) => <Textarea id={id} rows={3} value={form.return_policy} onChange={set('return_policy')} />}</Field></div>
            </fieldset>
            {editable && <div className="mt-4"><Button type="submit" loading={save.isPending}>حفظ</Button></div>}
          </Card>
        </form>
      </div>
    </>
  );
}
