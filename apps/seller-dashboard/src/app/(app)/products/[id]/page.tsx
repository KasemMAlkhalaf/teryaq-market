'use client';

import type { Product } from '@teryaq/shared-types';
import { date } from '@teryaq/dashboard-kit/format';
import {
  Button,
  Card,
  DataTable,
  ErrorBox,
  Field,
  Input,
  Loading,
  Notice,
  PageHeader,
  Select,
  StatusBadge,
  Textarea,
  errorMessage,
  fieldError,
  useApi,
  useToast,
} from '@teryaq/dashboard-kit/ui';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useParams } from 'next/navigation';
import { useState } from 'react';

import { SpecInputs, useBrands, useCategoryAttributes, type SpecValues } from '@/components/catalog-inputs';
import { useCurrentStore } from '@/lib/store';

export default function ProductPage() {
  const api = useApi();
  const store = useCurrentStore();
  const { id } = useParams<{ id: string }>();
  const product = useQuery({ queryKey: ['product', store.id, id], queryFn: () => api.seller.product(store.id, Number(id)) });

  if (product.isPending) return <Loading />;
  if (product.isError) return <ErrorBox error={product.error} retry={() => product.refetch()} />;
  return <Editor key={product.data.id} product={product.data} />;
}

function Editor({ product }: { product: Product }) {
  const api = useApi();
  const store = useCurrentStore();
  const toast = useToast();
  const queryClient = useQueryClient();
  const brands = useBrands();
  const attributes = useCategoryAttributes(product.category.slug);
  const refresh = (p: Product) => queryClient.setQueryData(['product', store.id, String(p.id)], p);
  const run = <T,>(fn: () => Promise<T>, ok: string) =>
    fn().then((p) => { refresh(p as Product); toast(ok); queryClient.invalidateQueries({ queryKey: ['products'] }); }).catch((e) => toast(errorMessage(e), 'error'));

  const [nameAr, setNameAr] = useState(product.name_ar);
  const [nameEn, setNameEn] = useState(product.name_en ?? '');
  const [description, setDescription] = useState(product.description_ar ?? '');
  const [brandId, setBrandId] = useState(product.brand?.id);
  const [specs, setSpecs] = useState<SpecValues>(Object.fromEntries(product.specs.map((s) => [s.code, s.value])));
  const save = useMutation({
    mutationFn: () => api.seller.updateProduct(store.id, product.id, {
      name_ar: nameAr,
      name_en: nameEn || null,
      description_ar: description || null,
      brand_id: brandId ?? null,
      attributes: Object.fromEntries((attributes.data ?? []).map((a) => [a.code, specs[a.code] ?? null])),
    }),
    onSuccess: (p) => { refresh(p); toast(p.status === 'draft' && product.status === 'active' ? 'حُفظ. أُعيد المنتج للمسودة؛ أرسله للمراجعة لينشر من جديد.' : 'حُفظت التعديلات'); },
  });

  const [file, setFile] = useState<File | null>(null);
  const [newVariant, setNewVariant] = useState('');
  const locked = product.status === 'pending_review';

  return (
    <>
      <PageHeader
        title={product.name_ar}
        subtitle={<>القسم: {product.category.breadcrumb.map((b) => b.name_ar).join(' ‹ ')} · <StatusBadge status={product.status} label={product.status_label} /></>}
        actions={
          <>
            {(product.status === 'draft' || product.status === 'rejected' || product.status === 'archived') && (
              <Button onClick={() => run(() => api.seller.submitProduct(store.id, product.id), 'أُرسل للمراجعة')}>إرسال للمراجعة</Button>
            )}
            {product.status === 'pending_review' && (
              <Button variant="secondary" onClick={() => run(() => api.seller.withdrawProduct(store.id, product.id), 'سُحب من المراجعة')}>سحب من المراجعة</Button>
            )}
            {product.status !== 'archived' && product.status !== 'pending_review' && (
              <Button variant="secondary" onClick={() => run(() => api.seller.archiveProduct(store.id, product.id), 'أُرشف المنتج')}>أرشفة</Button>
            )}
          </>
        }
      />
      <div className="flex flex-col gap-4">
        {product.status === 'rejected' && <Notice tone="red">رُفض المنتج: {product.rejection_reason}. عدّله ثم أرسله مجدداً.</Notice>}
        {locked && <Notice>المنتج قيد المراجعة منذ {date(product.submitted_at)}. اسحبه من المراجعة إن أردت تعديله.</Notice>}
        {product.status === 'active' && <Notice>المنتج منشور. أي تعديل (تفاصيل، صور، أنواع) يعيده مسودة ويخفيه عن الزبائن حتى ترسله للمراجعة ويُقبل.</Notice>}

        <Card title="الصور" actions={<span className="text-xs text-muted">JPG أو PNG أو WEBP، ضلع 300 بكسل على الأقل، حتى 10 صور</span>}>
          <div className="flex flex-wrap gap-3">
            {product.images.map((img) => (
              <figure key={img.id} className="relative">
                <img src={img.url} alt={img.alt} className="size-28 rounded-xl border border-line object-cover" />
                {!locked && (
                  <button type="button" aria-label="حذف الصورة" className="absolute end-1 top-1 rounded-lg bg-surface/90 px-2 text-sm text-danger" onClick={() => run(() => api.seller.deleteImage(store.id, product.id, img.id), 'حُذفت الصورة')}>×</button>
                )}
              </figure>
            ))}
            {product.images.length === 0 && <p className="text-sm text-muted">لا صور بعد؛ صورة واحدة على الأقل مطلوبة قبل المراجعة.</p>}
          </div>
          {!locked && (
            <form className="mt-3 flex flex-wrap items-end gap-2" onSubmit={(e) => { e.preventDefault(); if (file) run(() => api.seller.addImage(store.id, product.id, file, file.name), 'أُضيفت الصورة').then(() => setFile(null)); }}>
              <Input type="file" accept="image/jpeg,image/png,image/webp" aria-label="صورة" className="max-w-xs pt-1.5" onChange={(e) => setFile(e.target.files?.[0] ?? null)} />
              <Button type="submit" variant="secondary" disabled={!file}>رفع الصورة</Button>
            </form>
          )}
        </Card>

        <form onSubmit={(e) => { e.preventDefault(); save.mutate(); }} className="flex flex-col gap-4">
          <Card title="التفاصيل">
            {save.isError && <Notice tone="red">{errorMessage(save.error)}</Notice>}
            <fieldset disabled={locked} className="mt-2 grid gap-3 sm:grid-cols-2">
              <Field label="الاسم بالعربية" error={fieldError(save.error, 'name_ar')}>{(id) => <Input id={id} value={nameAr} onChange={(e) => setNameAr(e.target.value)} required />}</Field>
              <Field label="الاسم بالإنجليزية">{(id) => <Input id={id} dir="ltr" value={nameEn} onChange={(e) => setNameEn(e.target.value)} />}</Field>
              <Field label="الماركة">{(id) => (
                <Select id={id} value={brandId ?? ''} onChange={(e) => setBrandId(Number(e.target.value) || undefined)}>
                  <option value="">بدون ماركة</option>
                  {brands.data?.map((b) => <option key={b.id} value={b.id}>{b.name_ar}</option>)}
                </Select>
              )}</Field>
              <div className="sm:col-span-2"><Field label="الوصف">{(id) => <Textarea id={id} rows={4} value={description} onChange={(e) => setDescription(e.target.value)} />}</Field></div>
            </fieldset>
          </Card>
          <Card title="المواصفات">
            <fieldset disabled={locked}>
              <SpecInputs attributes={attributes.data ?? []} values={specs} onChange={setSpecs} errors={(c) => fieldError(save.error, c)} />
            </fieldset>
          </Card>
          {!locked && <div><Button type="submit" loading={save.isPending}>حفظ التعديلات</Button></div>}
        </form>

        <Card title="الأنواع">
          <DataTable
            rows={product.variants}
            rowKey={(v) => v.id}
            columns={[
              { header: 'النوع', cell: (v) => v.title_ar ?? 'أساسي' },
              { header: 'SKU', cell: (v) => <span dir="ltr">{v.sku}</span> },
              { header: 'الحالة', cell: (v) => (v.is_default ? 'الأساسي' : v.is_active ? 'فعّال' : 'متوقف') },
              {
                header: '',
                cell: (v) => !locked && !v.is_default && (
                  <div className="flex gap-1">
                    <Button size="sm" variant="ghost" onClick={() => run(() => api.seller.updateVariant(store.id, product.id, v.id, { is_default: true }), 'صار النوع الأساسي')}>اجعله الأساسي</Button>
                    <Button size="sm" variant="ghost" onClick={() => run(() => api.seller.updateVariant(store.id, product.id, v.id, { is_active: !v.is_active }), v.is_active ? 'أُوقف النوع' : 'فُعّل النوع')}>{v.is_active ? 'إيقاف' : 'تفعيل'}</Button>
                    <Button size="sm" variant="ghost" onClick={() => run(() => api.seller.deleteVariant(store.id, product.id, v.id), 'حُذف النوع')}>حذف</Button>
                  </div>
                ),
              },
            ]}
          />
          {!locked && (
            <form className="mt-3 flex flex-wrap items-end gap-2" onSubmit={(e) => {
              e.preventDefault();
              const names = product.option_names;
              const parts = newVariant.split(/[·,،]/).map((s) => s.trim());
              const options = Object.fromEntries(names.map((n, i) => [n, parts[i] ?? '']).filter(([, v]) => v));
              run(() => api.seller.addVariant(store.id, product.id, { title_ar: newVariant, options }), 'أُضيف النوع').then(() => setNewVariant(''));
            }}>
              <Field label={`نوع جديد${product.option_names.length ? ` (${product.option_names.join(' · ')})` : ''}`} hint="افصل القيم بنقطة «·» أو فاصلة، بنفس ترتيب الخيارات">{(id) => (
                <Input id={id} value={newVariant} onChange={(e) => setNewVariant(e.target.value)} placeholder="256GB · أزرق" className="w-64" />
              )}</Field>
              <Button type="submit" variant="secondary" disabled={!newVariant.trim()}>إضافة</Button>
            </form>
          )}
        </Card>
      </div>
    </>
  );
}
