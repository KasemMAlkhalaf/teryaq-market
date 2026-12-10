'use client';

import type { AttributeType, Brand, Category, ProductAttribute } from '@teryaq/shared-types';
import { Badge, Button, Card, DataTable, Dialog, ErrorBox, Field, Input, Loading, Notice, PageHeader, Select, Tabs, errorMessage, fieldError, useApi, useToast } from '@teryaq/dashboard-kit/ui';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';

type Tab = 'categories' | 'brands';

export default function CatalogPage() {
  const [tab, setTab] = useState<Tab>('categories');
  return (
    <>
      <PageHeader title="الأقسام والماركات" subtitle="شجرة الأقسام ومواصفات كل قسم (تُورَّث للأقسام الفرعية)، والماركات." />
      <Tabs value={tab} options={[{ value: 'categories', label: 'الأقسام والمواصفات' }, { value: 'brands', label: 'الماركات' }]} onChange={setTab} />
      {tab === 'categories' ? <Categories /> : <Brands />}
    </>
  );
}

/** Runs a write, shows a toast, refreshes; returns the error for forms. */
function useRunner(keys: unknown[][]) {
  const toast = useToast();
  const queryClient = useQueryClient();
  return <T,>(fn: () => Promise<T>, ok: string) =>
    fn().then((r) => { toast(ok); keys.forEach((k) => queryClient.invalidateQueries({ queryKey: k })); return r; });
}

function Categories() {
  const api = useApi();
  const toast = useToast();
  const categories = useQuery({ queryKey: ['admin-categories'], queryFn: () => api.admin.categories() });
  const [selected, setSelected] = useState<Category | null>(null);
  const [editing, setEditing] = useState<Category | 'new' | null>(null);
  const run = useRunner([['admin-categories'], ['categories-tree']]);

  if (categories.isPending) return <Loading />;
  if (categories.isError) return <ErrorBox error={categories.error} retry={() => categories.refetch()} />;

  return (
    <div className="grid gap-4 lg:grid-cols-2">
      <Card title="الأقسام" actions={<Button size="sm" onClick={() => setEditing('new')}>قسم جديد</Button>}>
        <DataTable
          rows={categories.data}
          rowKey={(c) => c.id}
          onRowClick={setSelected}
          columns={[
            { header: 'القسم', cell: (c) => <span style={{ paddingInlineStart: c.depth * 20 }} className={selected?.id === c.id ? 'font-bold text-primary' : c.depth === 0 ? 'font-semibold' : ''}>{c.name_ar}</span> },
            { header: 'الحالة', cell: (c) => (c.is_active ? '' : <Badge>مخفي</Badge>) },
            {
              header: '',
              cell: (c) => (
                <div className="flex gap-1" onClick={(e) => e.stopPropagation()}>
                  <Button size="sm" variant="ghost" onClick={() => setEditing(c)}>تعديل</Button>
                  <Button size="sm" variant="ghost" onClick={() => {
                    if (!confirm(`حذف قسم «${c.name_ar}»؟ لا يمكن حذف قسم فيه منتجات أو أقسام فرعية.`)) return;
                    run(() => api.admin.deleteCategory(c.id), 'حُذف القسم').catch((e) => toast(errorMessage(e), 'error'));
                  }}>حذف</Button>
                </div>
              ),
            },
          ]}
        />
      </Card>
      {selected ? <Attributes category={selected} /> : <Card><p className="text-sm text-muted">اختر قسماً لعرض مواصفاته.</p></Card>}
      {editing && <CategoryDialog category={editing === 'new' ? undefined : editing} all={categories.data} onClose={() => setEditing(null)} run={run} />}
    </div>
  );
}

function CategoryDialog({ category, all, onClose, run }: { category?: Category; all: Category[]; onClose: () => void; run: ReturnType<typeof useRunner> }) {
  const api = useApi();
  const [form, setForm] = useState({
    name_ar: category?.name_ar ?? '',
    name_en: category?.name_en ?? '',
    parent_id: category?.parent_id ? String(category.parent_id) : '',
    icon: category?.icon ?? '',
    sort_order: String(category?.sort_order ?? 0),
    is_active: category?.is_active ?? true,
  });
  const [error, setError] = useState<unknown>(null);
  const [busy, setBusy] = useState(false);
  const input = { name_ar: form.name_ar, name_en: form.name_en, parent_id: form.parent_id ? Number(form.parent_id) : null, icon: form.icon || null, sort_order: Number(form.sort_order) || 0, is_active: form.is_active };
  return (
    <Dialog open onClose={onClose} title={category ? `تعديل: ${category.name_ar}` : 'قسم جديد'}>
      <form className="flex flex-col gap-3" onSubmit={(e) => {
        e.preventDefault();
        setBusy(true);
        run(() => (category ? api.admin.updateCategory(category.id, input) : api.admin.createCategory(input)), 'حُفظ القسم').then(onClose).catch(setError).finally(() => setBusy(false));
      }}>
        {error ? <Notice tone="red">{errorMessage(error)}</Notice> : null}
        <div className="grid grid-cols-2 gap-3">
          <Field label="الاسم بالعربية" error={fieldError(error, 'name_ar')}>{(id) => <Input id={id} required value={form.name_ar} onChange={(e) => setForm({ ...form, name_ar: e.target.value })} />}</Field>
          <Field label="الاسم بالإنجليزية" error={fieldError(error, 'name_en')}>{(id) => <Input id={id} dir="ltr" required value={form.name_en} onChange={(e) => setForm({ ...form, name_en: e.target.value })} />}</Field>
          <Field label="القسم الأب" error={fieldError(error, 'parent_id')}>{(id) => (
            <Select id={id} value={form.parent_id} onChange={(e) => setForm({ ...form, parent_id: e.target.value })}>
              <option value="">رئيسي</option>
              {all.filter((c) => c.id !== category?.id && c.depth < 2).map((c) => <option key={c.id} value={c.id}>{`${'— '.repeat(c.depth)}${c.name_ar}`}</option>)}
            </Select>
          )}</Field>
          <Field label="الأيقونة" hint="اسم أيقونة Material، مثل smartphone">{(id) => <Input id={id} dir="ltr" value={form.icon} onChange={(e) => setForm({ ...form, icon: e.target.value })} />}</Field>
          <Field label="الترتيب">{(id) => <Input id={id} inputMode="numeric" value={form.sort_order} onChange={(e) => setForm({ ...form, sort_order: e.target.value })} />}</Field>
          <label className="mt-6 flex items-center gap-2 text-sm"><input type="checkbox" className="size-4" checked={form.is_active} onChange={(e) => setForm({ ...form, is_active: e.target.checked })} />ظاهر للزبائن</label>
        </div>
        <div className="flex justify-end gap-2">
          <Button variant="secondary" onClick={onClose}>إلغاء</Button>
          <Button type="submit" loading={busy}>حفظ</Button>
        </div>
      </form>
    </Dialog>
  );
}

const TYPES: { value: AttributeType; label: string }[] = [
  { value: 'text', label: 'نص' },
  { value: 'number', label: 'رقم' },
  { value: 'boolean', label: 'نعم/لا' },
  { value: 'option', label: 'قائمة خيارات' },
];

function Attributes({ category }: { category: Category }) {
  const api = useApi();
  const toast = useToast();
  const attributes = useQuery({ queryKey: ['admin-attributes', category.id], queryFn: () => api.admin.categoryAttributes(category.id) });
  const run = useRunner([['admin-attributes', category.id], ['category']]);
  const [editing, setEditing] = useState<ProductAttribute | 'new' | null>(null);

  return (
    <Card title={`مواصفات: ${category.name_ar}`} actions={<Button size="sm" onClick={() => setEditing('new')}>مواصفة جديدة</Button>}>
      {attributes.isPending ? <Loading /> : attributes.isError ? <ErrorBox error={attributes.error} /> : (
        <DataTable
          rows={attributes.data}
          rowKey={(a) => a.id}
          empty="لا مواصفات خاصة بهذا القسم."
          columns={[
            { header: 'المواصفة', cell: (a) => <><p className="font-semibold">{a.name_ar}{a.unit && ` (${a.unit})`}</p><code dir="ltr" className="text-xs text-muted">{a.code}</code>{a.category_id !== category.id && <p className="text-xs text-muted">موروثة من قسم أعلى</p>}</> },
            { header: 'النوع', cell: (a) => TYPES.find((t) => t.value === a.type)?.label },
            { header: 'الخصائص', cell: (a) => <div className="flex flex-wrap gap-1">{a.is_required && <Badge tone="amber">إلزامية</Badge>}{a.is_filterable && <Badge>فلتر</Badge>}{a.is_comparable && <Badge>مقارنة</Badge>}</div> },
            {
              header: '',
              cell: (a) => a.category_id === category.id && (
                <div className="flex gap-1">
                  <Button size="sm" variant="ghost" onClick={() => setEditing(a)}>تعديل</Button>
                  <Button size="sm" variant="ghost" onClick={() => {
                    if (!confirm(`حذف «${a.name_ar}»؟ تُحذف قيمها من المنتجات.`)) return;
                    run(() => api.admin.deleteAttribute(a.id), 'حُذفت المواصفة').catch((e) => toast(errorMessage(e), 'error'));
                  }}>حذف</Button>
                </div>
              ),
            },
          ]}
        />
      )}
      {editing && <AttributeDialog category={category} attribute={editing === 'new' ? undefined : editing} onClose={() => setEditing(null)} run={run} />}
    </Card>
  );
}

function AttributeDialog({ category, attribute, onClose, run }: { category: Category; attribute?: ProductAttribute; onClose: () => void; run: ReturnType<typeof useRunner> }) {
  const api = useApi();
  const [form, setForm] = useState({
    code: attribute?.code ?? '',
    name_ar: attribute?.name_ar ?? '',
    name_en: attribute?.name_en ?? '',
    type: attribute?.type ?? ('text' as AttributeType),
    unit: attribute?.unit ?? '',
    options: (attribute?.options ?? []).join('، '),
    is_filterable: attribute?.is_filterable ?? false,
    is_comparable: attribute?.is_comparable ?? true,
    is_required: attribute?.is_required ?? false,
    better: attribute?.better ?? '',
    sort_order: String(attribute?.sort_order ?? 0),
  });
  const [error, setError] = useState<unknown>(null);
  const [busy, setBusy] = useState(false);
  const flag = (k: 'is_filterable' | 'is_comparable' | 'is_required', label: string) => (
    <label className="flex items-center gap-2 text-sm"><input type="checkbox" className="size-4" checked={form[k]} onChange={(e) => setForm({ ...form, [k]: e.target.checked })} />{label}</label>
  );
  const common = {
    name_ar: form.name_ar,
    name_en: form.name_en,
    unit: form.unit || null,
    options: form.type === 'option' ? form.options.split(/[,،\n]/).map((s) => s.trim()).filter(Boolean) : null,
    is_filterable: form.is_filterable,
    is_comparable: form.is_comparable,
    is_required: form.is_required,
    better: (form.type === 'number' && form.better ? form.better : null) as ProductAttribute['better'],
    sort_order: Number(form.sort_order) || 0,
  };

  return (
    <Dialog open onClose={onClose} title={attribute ? `تعديل: ${attribute.name_ar}` : `مواصفة جديدة في ${category.name_ar}`}>
      <form className="flex flex-col gap-3" onSubmit={(e) => {
        e.preventDefault();
        setBusy(true);
        run(() => (attribute ? api.admin.updateAttribute(attribute.id, common) : api.admin.createAttribute(category.id, { ...common, code: form.code, type: form.type })), 'حُفظت المواصفة')
          .then(onClose).catch(setError).finally(() => setBusy(false));
      }}>
        {error ? <Notice tone="red">{errorMessage(error)}</Notice> : null}
        <div className="grid grid-cols-2 gap-3">
          <Field label="الاسم بالعربية" error={fieldError(error, 'name_ar')}>{(id) => <Input id={id} required value={form.name_ar} onChange={(e) => setForm({ ...form, name_ar: e.target.value })} />}</Field>
          <Field label="الاسم بالإنجليزية" error={fieldError(error, 'name_en')}>{(id) => <Input id={id} dir="ltr" required value={form.name_en} onChange={(e) => setForm({ ...form, name_en: e.target.value })} />}</Field>
          <Field label="الرمز" hint={attribute ? 'لا يتغيّر بعد الإنشاء' : 'مثل battery_mah'} error={fieldError(error, 'code')}>{(id) => <Input id={id} dir="ltr" required disabled={!!attribute} value={form.code} onChange={(e) => setForm({ ...form, code: e.target.value })} />}</Field>
          <Field label="النوع">{(id) => (
            <Select id={id} disabled={!!attribute} value={form.type} onChange={(e) => setForm({ ...form, type: e.target.value as AttributeType })}>
              {TYPES.map((t) => <option key={t.value} value={t.value}>{t.label}</option>)}
            </Select>
          )}</Field>
          <Field label="الوحدة (اختياري)">{(id) => <Input id={id} value={form.unit} onChange={(e) => setForm({ ...form, unit: e.target.value })} placeholder="GB" />}</Field>
          <Field label="الترتيب">{(id) => <Input id={id} inputMode="numeric" value={form.sort_order} onChange={(e) => setForm({ ...form, sort_order: e.target.value })} />}</Field>
          {form.type === 'option' && <div className="col-span-2"><Field label="الخيارات (افصل بفاصلة)" error={fieldError(error, 'options')}>{(id) => <Input id={id} value={form.options} onChange={(e) => setForm({ ...form, options: e.target.value })} />}</Field></div>}
          {form.type === 'number' && (
            <Field label="في المقارنة، الأفضل">{(id) => (
              <Select id={id} value={form.better} onChange={(e) => setForm({ ...form, better: e.target.value })}>
                <option value="">لا يُقارن</option>
                <option value="higher">الأكبر (مثل الذاكرة)</option>
                <option value="lower">الأصغر (مثل الوزن)</option>
              </Select>
            )}</Field>
          )}
        </div>
        <div className="flex flex-wrap gap-4">{flag('is_required', 'إلزامية')}{flag('is_filterable', 'فلتر في البحث')}{flag('is_comparable', 'تظهر في المقارنة')}</div>
        <div className="flex justify-end gap-2">
          <Button variant="secondary" onClick={onClose}>إلغاء</Button>
          <Button type="submit" loading={busy}>حفظ</Button>
        </div>
      </form>
    </Dialog>
  );
}

function Brands() {
  const api = useApi();
  const toast = useToast();
  const brands = useQuery({ queryKey: ['admin-brands'], queryFn: () => api.admin.brands() });
  const run = useRunner([['admin-brands'], ['brands']]);
  const [editing, setEditing] = useState<Brand | 'new' | null>(null);

  return (
    <Card actions={<Button size="sm" onClick={() => setEditing('new')}>ماركة جديدة</Button>} title="الماركات">
      {brands.isPending ? <Loading /> : brands.isError ? <ErrorBox error={brands.error} retry={() => brands.refetch()} /> : (
        <DataTable
          rows={brands.data}
          rowKey={(b) => b.id}
          columns={[
            { header: 'الماركة', cell: (b) => <div className="flex items-center gap-2">{b.logo_url ? <img src={b.logo_url} alt="" className="size-8 rounded object-contain" /> : null}<span className="font-semibold">{b.name_ar}</span> <span dir="ltr" className="text-xs text-muted">{b.name_en}</span></div> },
            { header: 'الحالة', cell: (b) => (b.is_active ? '' : <Badge>مخفية</Badge>) },
            {
              header: '',
              cell: (b) => (
                <div className="flex gap-1">
                  <Button size="sm" variant="ghost" onClick={() => setEditing(b)}>تعديل</Button>
                  <Button size="sm" variant="ghost" onClick={() => {
                    if (!confirm(`حذف «${b.name_ar}»؟`)) return;
                    run(() => api.admin.deleteBrand(b.id), 'حُذفت الماركة').catch((e) => toast(errorMessage(e), 'error'));
                  }}>حذف</Button>
                </div>
              ),
            },
          ]}
        />
      )}
      {editing && <BrandDialog brand={editing === 'new' ? undefined : editing} onClose={() => setEditing(null)} run={run} />}
    </Card>
  );
}

function BrandDialog({ brand, onClose, run }: { brand?: Brand; onClose: () => void; run: ReturnType<typeof useRunner> }) {
  const api = useApi();
  const [form, setForm] = useState({ name_ar: brand?.name_ar ?? '', name_en: brand?.name_en ?? '', sort_order: String(brand?.sort_order ?? 0), is_active: brand?.is_active ?? true });
  const [error, setError] = useState<unknown>(null);
  const [busy, setBusy] = useState(false);
  const input = { ...form, sort_order: Number(form.sort_order) || 0 };
  return (
    <Dialog open onClose={onClose} title={brand ? `تعديل: ${brand.name_ar}` : 'ماركة جديدة'}>
      <form className="flex flex-col gap-3" onSubmit={(e) => {
        e.preventDefault();
        setBusy(true);
        run(() => (brand ? api.admin.updateBrand(brand.id, input) : api.admin.createBrand(input)), 'حُفظت الماركة').then(onClose).catch(setError).finally(() => setBusy(false));
      }}>
        {error ? <Notice tone="red">{errorMessage(error)}</Notice> : null}
        <div className="grid grid-cols-2 gap-3">
          <Field label="الاسم بالعربية" error={fieldError(error, 'name_ar')}>{(id) => <Input id={id} required value={form.name_ar} onChange={(e) => setForm({ ...form, name_ar: e.target.value })} />}</Field>
          <Field label="الاسم بالإنجليزية" error={fieldError(error, 'name_en')}>{(id) => <Input id={id} dir="ltr" required value={form.name_en} onChange={(e) => setForm({ ...form, name_en: e.target.value })} />}</Field>
          <Field label="الترتيب">{(id) => <Input id={id} inputMode="numeric" value={form.sort_order} onChange={(e) => setForm({ ...form, sort_order: e.target.value })} />}</Field>
          <label className="mt-6 flex items-center gap-2 text-sm"><input type="checkbox" className="size-4" checked={form.is_active} onChange={(e) => setForm({ ...form, is_active: e.target.checked })} />ظاهرة</label>
        </div>
        <div className="flex justify-end gap-2">
          <Button variant="secondary" onClick={onClose}>إلغاء</Button>
          <Button type="submit" loading={busy}>حفظ</Button>
        </div>
      </form>
    </Dialog>
  );
}
