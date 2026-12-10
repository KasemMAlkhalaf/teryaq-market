'use client';

import { Button, Card, Field, Input, Notice, PageHeader, Select, Textarea, errorMessage, fieldError, useApi, useToast } from '@teryaq/dashboard-kit/ui';
import { useMutation } from '@tanstack/react-query';
import { useRouter } from 'next/navigation';
import { useState } from 'react';

import { SpecInputs, useBrands, useCategoryAttributes, useFlatCategories, type SpecValues } from '@/components/catalog-inputs';
import { useCurrentStore } from '@/lib/store';

interface VariantRow {
  values: string[];
  sku: string;
}

/**
 * A new product in three parts: what it is (category, brand, names), its
 * specs, and the forms it's sold in (variants: e.g. colour × storage).
 * Photos are added on the next screen, then it's sent for review.
 */
export default function NewProductPage() {
  const api = useApi();
  const store = useCurrentStore();
  const router = useRouter();
  const toast = useToast();
  const categories = useFlatCategories();
  const brands = useBrands();

  const [categoryId, setCategoryId] = useState<number>();
  const [brandId, setBrandId] = useState<number>();
  const [nameAr, setNameAr] = useState('');
  const [nameEn, setNameEn] = useState('');
  const [description, setDescription] = useState('');
  const [specs, setSpecs] = useState<SpecValues>({});
  const [optionNames, setOptionNames] = useState<string[]>([]);
  const [variants, setVariants] = useState<VariantRow[]>([{ values: [], sku: '' }]);

  const category = categories.data?.find((c) => c.id === categoryId);
  const attributes = useCategoryAttributes(category?.slug);

  const create = useMutation({
    mutationFn: () =>
      api.seller.createProduct(store.id, {
        category_id: categoryId!,
        brand_id: brandId ?? null,
        name_ar: nameAr,
        name_en: nameEn || null,
        description_ar: description || null,
        attributes: Object.fromEntries(Object.entries(specs).filter(([, v]) => v !== null && v !== '')),
        variants: variants.map((v) => {
          const options = Object.fromEntries(optionNames.map((n, i) => [n, v.values[i] ?? '']).filter(([n, val]) => n && val));
          return { sku: v.sku || null, title_ar: Object.values(options).join(' · ') || null, options };
        }),
      }),
    onSuccess: (product) => {
      toast('أُنشئ المنتج كمسودة. أضف الصور ثم أرسله للمراجعة.');
      router.replace(`/products/${product.id}`);
    },
  });

  const err = (name: string) => fieldError(create.error, name);

  return (
    <>
      <PageHeader title="منتج جديد" subtitle="ابحث أولاً في «الأسعار والمخزون» إن كان المنتج موجوداً؛ عندها أضف سعرك عليه بدل منتج مكرّر." />
      <form
        className="flex flex-col gap-4"
        onSubmit={(e) => {
          e.preventDefault();
          create.mutate();
        }}
      >
        {create.isError && <Notice tone="red">{errorMessage(create.error)}</Notice>}
        <Card title="المنتج">
          <div className="grid gap-3 sm:grid-cols-2">
            <Field label="القسم" error={err('category_id')}>{(id) => (
              <Select id={id} required value={categoryId ?? ''} onChange={(e) => { setCategoryId(Number(e.target.value) || undefined); setSpecs({}); }}>
                <option value="">اختر القسم</option>
                {categories.data?.map((c) => <option key={c.id} value={c.id}>{c.label}</option>)}
              </Select>
            )}</Field>
            <Field label="الماركة (اختياري)" error={err('brand_id')}>{(id) => (
              <Select id={id} value={brandId ?? ''} onChange={(e) => setBrandId(Number(e.target.value) || undefined)}>
                <option value="">بدون ماركة</option>
                {brands.data?.map((b) => <option key={b.id} value={b.id}>{b.name_ar}</option>)}
              </Select>
            )}</Field>
            <Field label="الاسم بالعربية" error={err('name_ar')}>{(id) => <Input id={id} required value={nameAr} onChange={(e) => setNameAr(e.target.value)} />}</Field>
            <Field label="الاسم بالإنجليزية (يساعد البحث)">{(id) => <Input id={id} dir="ltr" value={nameEn} onChange={(e) => setNameEn(e.target.value)} />}</Field>
            <div className="sm:col-span-2">
              <Field label="الوصف">{(id) => <Textarea id={id} rows={4} value={description} onChange={(e) => setDescription(e.target.value)} />}</Field>
            </div>
          </div>
        </Card>

        {category && (
          <Card title="المواصفات">
            <SpecInputs attributes={attributes.data ?? []} values={specs} onChange={setSpecs} errors={err} />
          </Card>
        )}

        <Card title="الأنواع" actions={<span className="text-xs text-muted">مثلاً: اللون والسعة. أول نوع هو الأساسي.</span>}>
          <div className="mb-3 flex flex-wrap items-end gap-2">
            {optionNames.map((n, i) => (
              <Field key={i} label={`اسم الخيار ${i + 1}`}>{(id) => (
                <Input id={id} value={n} placeholder="اللون" onChange={(e) => setOptionNames(optionNames.map((x, j) => (j === i ? e.target.value : x)))} className="w-36" />
              )}</Field>
            ))}
            {optionNames.length < 3 && <Button variant="secondary" size="sm" onClick={() => setOptionNames([...optionNames, ''])}>+ خيار</Button>}
          </div>
          <div className="flex flex-col gap-2">
            {variants.map((v, row) => (
              <div key={row} className="flex flex-wrap items-end gap-2 rounded-xl bg-background p-2">
                <span className="w-16 text-sm font-semibold">{row === 0 ? 'الأساسي' : `نوع ${row + 1}`}</span>
                {optionNames.map((n, i) => (
                  <Field key={i} label={n || `خيار ${i + 1}`}>{(id) => (
                    <Input id={id} value={v.values[i] ?? ''} className="w-32" onChange={(e) => setVariants(variants.map((x, r) => (r === row ? { ...x, values: Object.assign([...x.values], { [i]: e.target.value }) } : x)))} />
                  )}</Field>
                ))}
                <Field label="رمز SKU (اختياري)" error={err(`variants.${row}.sku`)}>{(id) => (
                  <Input id={id} dir="ltr" value={v.sku} className="w-40" onChange={(e) => setVariants(variants.map((x, r) => (r === row ? { ...x, sku: e.target.value } : x)))} />
                )}</Field>
                {row > 0 && <Button variant="ghost" size="sm" onClick={() => setVariants(variants.filter((_, r) => r !== row))}>حذف</Button>}
              </div>
            ))}
            <div><Button variant="secondary" size="sm" onClick={() => setVariants([...variants, { values: [], sku: '' }])}>+ نوع آخر</Button></div>
          </div>
        </Card>

        <div><Button type="submit" loading={create.isPending} disabled={!categoryId || !nameAr}>حفظ كمسودة</Button></div>
      </form>
    </>
  );
}
