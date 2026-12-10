'use client';

import type { OfferCondition, Product, SellerOffer } from '@teryaq/shared-types';
import { poundsToMinor, syp } from '@teryaq/dashboard-kit/format';
import {
  Badge,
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
  Pagination,
  Select,
  StatusBadge,
  Tabs,
  errorMessage,
  fieldError,
  useApi,
  useToast,
} from '@teryaq/dashboard-kit/ui';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useEffect, useState } from 'react';

import { useCurrentStore, useStore } from '@/lib/store';

type Filter = 'all' | 'active' | 'paused' | 'blocked' | 'low';

const FILTERS: { value: Filter; label: string }[] = [
  { value: 'all', label: 'الكل' },
  { value: 'active', label: 'معروضة' },
  { value: 'paused', label: 'متوقفة' },
  { value: 'low', label: 'مخزون منخفض' },
  { value: 'blocked', label: 'محجوبة من الإدارة' },
];

const CONDITIONS: { value: OfferCondition; label: string }[] = [
  { value: 'new', label: 'جديد' },
  { value: 'used', label: 'مستعمل' },
  { value: 'refurbished', label: 'مجدّد' },
];

/** Your price and stock on catalog products. */
export default function OffersPage() {
  const api = useApi();
  const store = useCurrentStore();
  const { can } = useStore();
  const toast = useToast();
  const queryClient = useQueryClient();
  const [filter, setFilter] = useState<Filter>('all');
  const [page, setPage] = useState(1);
  const [editing, setEditing] = useState<SellerOffer | null>(null);
  const [stocking, setStocking] = useState<SellerOffer | null>(null);
  const [adding, setAdding] = useState(false);

  // The overview links here with ?low_stock=1.
  useEffect(() => {
    if (new URLSearchParams(window.location.search).get('low_stock') === '1') setFilter('low');
  }, []);

  const offers = useQuery({
    queryKey: ['offers', store.id, filter, page],
    queryFn: () =>
      api.seller.offers(store.id, {
        status: filter === 'all' || filter === 'low' ? undefined : filter,
        low_stock: filter === 'low' ? 1 : undefined,
        page,
      }),
  });
  const refresh = () => queryClient.invalidateQueries({ queryKey: ['offers', store.id] });

  const toggle = (o: SellerOffer) =>
    api.seller
      .setOfferStatus(store.id, o.id, o.status === 'active' ? 'paused' : 'active')
      .then(() => { toast(o.status === 'active' ? 'أُوقف العرض' : 'صار العرض معروضاً'); refresh(); })
      .catch((e) => toast(errorMessage(e), 'error'));

  const canPrice = can('products.manage');
  const canStock = can('inventory.manage');

  return (
    <>
      <PageHeader
        title="الأسعار والمخزون"
        subtitle="عرضك على كل منتج: السعر والحالة والكمية. الزبون يرى الكمية المتاحة فقط (المخزون ناقص المحجوز لطلبات قيد التنفيذ)."
        actions={canPrice && <Button onClick={() => setAdding(true)}>إضافة عرض</Button>}
      />
      <Tabs value={filter} options={FILTERS} onChange={(f) => { setFilter(f); setPage(1); }} />
      <Card>
        {offers.isPending ? (
          <Loading />
        ) : offers.isError ? (
          <ErrorBox error={offers.error} retry={() => offers.refetch()} />
        ) : (
          <>
            <DataTable
              rows={offers.data.data}
              rowKey={(o) => o.id}
              empty="لا عروض هنا."
              columns={[
                {
                  header: 'المنتج',
                  cell: (o) => (
                    <div className="flex items-center gap-3">
                      {o.product?.image_url ? <img src={o.product.image_url} alt="" className="size-10 rounded-lg object-cover" /> : <span className="size-10 rounded-lg bg-background" />}
                      <div>
                        <p className="font-semibold">{o.product?.name_ar}</p>
                        <p className="text-xs text-muted">{o.variant?.title_ar ?? 'أساسي'} · {o.condition_label}</p>
                      </div>
                    </div>
                  ),
                },
                {
                  header: 'السعر',
                  cell: (o) => (
                    <div>
                      <p className="font-semibold">{syp(o.price_minor)}</p>
                      {o.compare_at_price_minor && <p className="text-xs text-muted line-through">{syp(o.compare_at_price_minor)}</p>}
                    </div>
                  ),
                },
                {
                  header: 'المتاح',
                  cell: (o) => (
                    <div className="flex items-center gap-2">
                      <span className="font-semibold">{o.stock.available}</span>
                      {o.stock.reserved > 0 && <span className="text-xs text-muted">({o.stock.reserved} محجوز)</span>}
                      {o.stock.is_low && <Badge tone="amber">منخفض</Badge>}
                    </div>
                  ),
                },
                { header: 'الحالة', cell: (o) => <StatusBadge status={o.status} label={o.status_label} /> },
                {
                  header: '',
                  cell: (o) => (
                    <div className="flex flex-wrap gap-1">
                      {canStock && <Button size="sm" variant="ghost" onClick={() => setStocking(o)}>الكمية</Button>}
                      {canPrice && o.status !== 'blocked' && <Button size="sm" variant="ghost" onClick={() => setEditing(o)}>تعديل</Button>}
                      {canPrice && o.status !== 'blocked' && <Button size="sm" variant="ghost" onClick={() => toggle(o)}>{o.status === 'active' ? 'إيقاف' : 'عرض'}</Button>}
                    </div>
                  ),
                },
              ]}
            />
            <Pagination page={offers.data.meta.page} lastPage={offers.data.meta.last_page} onChange={setPage} />
          </>
        )}
      </Card>

      {editing && <OfferDialog offer={editing} onClose={() => setEditing(null)} onSaved={refresh} />}
      {stocking && <StockDialog offer={stocking} onClose={() => setStocking(null)} onSaved={refresh} />}
      {adding && <OfferDialog onClose={() => setAdding(false)} onSaved={refresh} />}
    </>
  );
}

/** Create (pick a catalog product and form first) or edit an offer's terms. */
function OfferDialog({ offer, onClose, onSaved }: { offer?: SellerOffer; onClose: () => void; onSaved: () => void }) {
  const api = useApi();
  const store = useCurrentStore();
  const toast = useToast();
  const [q, setQ] = useState('');
  const [product, setProduct] = useState<Product | null>(null);
  const [variantId, setVariantId] = useState<number>();
  const [price, setPrice] = useState(offer ? String(offer.price_minor / 100) : '');
  const [compareAt, setCompareAt] = useState(offer?.compare_at_price_minor ? String(offer.compare_at_price_minor / 100) : '');
  const [condition, setCondition] = useState<OfferCondition>(offer?.condition ?? 'new');
  const [warranty, setWarranty] = useState(offer?.warranty_months ? String(offer.warranty_months) : '');
  const [handling, setHandling] = useState(String(offer?.handling_days ?? 1));
  const [sku, setSku] = useState(offer?.seller_sku ?? '');
  const [quantity, setQuantity] = useState('0');

  const results = useQuery({
    queryKey: ['catalog-search', store.id, q],
    queryFn: () => api.seller.catalogSearch(store.id, q),
    enabled: !offer && q.trim().length >= 2,
  });

  const save = useMutation({
    mutationFn: () => {
      const terms = {
        // Unreadable input goes as 0 so the server answers with a field error.
        price_minor: poundsToMinor(price) ?? 0,
        compare_at_price_minor: compareAt ? (poundsToMinor(compareAt) ?? 0) : null,
        condition,
        warranty_months: warranty ? Number(warranty) : null,
        handling_days: Number(handling) || 1,
        seller_sku: sku || null,
      };
      return offer
        ? api.seller.updateOffer(store.id, offer.id, terms)
        : api.seller.createOffer(store.id, { ...terms, product_variant_id: variantId!, quantity: Number(quantity) || 0 });
    },
    onSuccess: () => { toast(offer ? 'حُفظ العرض' : 'أُضيف العرض'); onSaved(); onClose(); },
  });
  const err = (n: string) => fieldError(save.error, n);

  return (
    <Dialog open onClose={onClose} title={offer ? `تعديل العرض: ${offer.product?.name_ar ?? ''}` : 'إضافة عرض على منتج'}>
      <form className="flex flex-col gap-3" onSubmit={(e) => { e.preventDefault(); save.mutate(); }}>
        {save.isError && <Notice tone="red">{errorMessage(save.error)}</Notice>}
        {!offer && !product && (
          <>
            <Field label="ابحث عن المنتج في الكتالوج" hint="منتجات منشورة أو منتجاتك أنت">{(id) => <Input id={id} type="search" value={q} onChange={(e) => setQ(e.target.value)} autoFocus />}</Field>
            {results.isFetching && <Loading />}
            <ul className="max-h-64 overflow-auto">
              {results.data?.map((p) => (
                <li key={p.id}>
                  <button type="button" className="flex w-full items-center gap-3 rounded-xl p-2 text-start hover:bg-background" onClick={() => { setProduct(p); setVariantId(p.variants.find((v) => v.is_default)?.id ?? p.variants[0]?.id); }}>
                    {p.images[0] ? <img src={p.images[0].url} alt="" className="size-10 rounded-lg object-cover" /> : <span className="size-10 rounded-lg bg-background" />}
                    <span><span className="font-semibold">{p.name_ar}</span> <span className="text-xs text-muted">{p.status_label}</span></span>
                  </button>
                </li>
              ))}
              {results.data?.length === 0 && <li className="p-2 text-sm text-muted">لا نتائج. يمكنك إنشاء المنتج من صفحة «المنتجات».</li>}
            </ul>
          </>
        )}
        {(offer || product) && (
          <>
            {product && (
              <div className="flex items-center justify-between rounded-xl bg-background p-2 text-sm">
                <span className="font-semibold">{product.name_ar}</span>
                <Button size="sm" variant="ghost" onClick={() => setProduct(null)}>تغيير</Button>
              </div>
            )}
            {product && product.variants.length > 1 && (
              <Field label="النوع" error={err('product_variant_id')}>{(id) => (
                <Select id={id} value={variantId} onChange={(e) => setVariantId(Number(e.target.value))}>
                  {product.variants.filter((v) => v.is_active).map((v) => <option key={v.id} value={v.id}>{v.title_ar ?? 'أساسي'}</option>)}
                </Select>
              )}</Field>
            )}
            {product && err('product_variant_id') && product.variants.length <= 1 && <Notice tone="red">{err('product_variant_id')}</Notice>}
            <div className="grid grid-cols-2 gap-3">
              <Field label="السعر (ل.س)" error={err('price_minor')}>{(id) => <Input id={id} inputMode="decimal" required value={price} onChange={(e) => setPrice(e.target.value)} />}</Field>
              <Field label="السعر قبل الخصم (اختياري)" error={err('compare_at_price_minor')}>{(id) => <Input id={id} inputMode="decimal" value={compareAt} onChange={(e) => setCompareAt(e.target.value)} />}</Field>
              <Field label="الحالة">{(id) => (
                <Select id={id} value={condition} onChange={(e) => setCondition(e.target.value as OfferCondition)}>
                  {CONDITIONS.map((c) => <option key={c.value} value={c.value}>{c.label}</option>)}
                </Select>
              )}</Field>
              <Field label="الكفالة (أشهر)" error={err('warranty_months')}>{(id) => <Input id={id} inputMode="numeric" value={warranty} onChange={(e) => setWarranty(e.target.value)} />}</Field>
              <Field label="أيام التجهيز" error={err('handling_days')}>{(id) => <Input id={id} inputMode="numeric" value={handling} onChange={(e) => setHandling(e.target.value)} />}</Field>
              <Field label="رمزك الداخلي (اختياري)">{(id) => <Input id={id} dir="ltr" value={sku} onChange={(e) => setSku(e.target.value)} />}</Field>
              {!offer && <Field label="الكمية الأولية" error={err('quantity')}>{(id) => <Input id={id} inputMode="numeric" value={quantity} onChange={(e) => setQuantity(e.target.value)} />}</Field>}
            </div>
            <div className="flex justify-end gap-2">
              <Button variant="secondary" onClick={onClose}>إلغاء</Button>
              <Button type="submit" loading={save.isPending} disabled={!price || (!offer && !variantId)}>حفظ</Button>
            </div>
          </>
        )}
      </form>
    </Dialog>
  );
}

function StockDialog({ offer, onClose, onSaved }: { offer: SellerOffer; onClose: () => void; onSaved: () => void }) {
  const api = useApi();
  const store = useCurrentStore();
  const toast = useToast();
  const [quantity, setQuantity] = useState(String(offer.stock.quantity));
  const [threshold, setThreshold] = useState(String(offer.stock.low_stock_threshold));
  const save = useMutation({
    mutationFn: () => api.seller.setStock(store.id, offer.id, Number(quantity), Number(threshold)),
    onSuccess: () => { toast('حُدّثت الكمية'); onSaved(); onClose(); },
  });
  return (
    <Dialog open onClose={onClose} title={`الكمية: ${offer.product?.name_ar ?? ''}`}>
      <form className="flex flex-col gap-3" onSubmit={(e) => { e.preventDefault(); save.mutate(); }}>
        {save.isError && <Notice tone="red">{errorMessage(save.error)}</Notice>}
        <p className="text-sm text-muted">محجوز حالياً لطلبات قيد التنفيذ: {offer.stock.reserved}. لا يمكن أن تقل الكمية عن المحجوز.</p>
        <div className="grid grid-cols-2 gap-3">
          <Field label="الكمية في المستودع" error={fieldError(save.error, 'quantity')}>{(id) => <Input id={id} inputMode="numeric" value={quantity} onChange={(e) => setQuantity(e.target.value)} required />}</Field>
          <Field label="نبّهني عندما يصل المتاح إلى" error={fieldError(save.error, 'low_stock_threshold')}>{(id) => <Input id={id} inputMode="numeric" value={threshold} onChange={(e) => setThreshold(e.target.value)} />}</Field>
        </div>
        <div className="flex justify-end gap-2">
          <Button variant="secondary" onClick={onClose}>إلغاء</Button>
          <Button type="submit" loading={save.isPending}>حفظ</Button>
        </div>
      </form>
    </Dialog>
  );
}
