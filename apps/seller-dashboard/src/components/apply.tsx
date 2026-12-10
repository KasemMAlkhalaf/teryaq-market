'use client';

import type { DocumentType, Seller, SellerApplicationInput } from '@teryaq/shared-types';
import { useSession } from '@teryaq/dashboard-kit/shell';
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
  errorMessage,
  fieldError,
  useApi,
  useToast,
} from '@teryaq/dashboard-kit/ui';
import { date } from '@teryaq/dashboard-kit/format';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';

const DOC_TYPES: { value: DocumentType; label: string }[] = [
  { value: 'commercial_register', label: 'السجل التجاري' },
  { value: 'id_card', label: 'الهوية الشخصية' },
  { value: 'tax_certificate', label: 'شهادة ضريبية' },
  { value: 'other', label: 'وثيقة أخرى' },
];

/**
 * Becoming a seller: the application (business details + documents), its
 * review status, and, once approved, opening the first store.
 */
export function ApplyPage() {
  const api = useApi();
  const session = useSession();
  const application = useQuery({ queryKey: ['application'], queryFn: () => api.seller.application() });

  if (application.isPending) return <Loading />;
  if (application.isError) return <ErrorBox error={application.error} retry={() => application.refetch()} />;
  const seller = application.data;

  return (
    <div className="flex flex-col gap-4">
      <PageHeader title="البيع على ترياق ماركت" subtitle="قدّم بيانات نشاطك ووثائقه؛ نراجعها ونردّ عليك هنا." />
      {seller && <Status seller={seller} />}
      {seller?.status === 'approved' ? (
        <OpenStore />
      ) : (
        <>
          {(!seller || seller.status === 'pending' || seller.status === 'rejected') && (
            <ApplicationForm seller={seller} phoneVerified={(session.data as { phone_verified?: boolean } | null)?.phone_verified !== false} />
          )}
          {seller && (seller.status === 'pending' || seller.status === 'rejected') && <Documents seller={seller} />}
        </>
      )}
    </div>
  );
}

function Status({ seller }: { seller: Seller }) {
  return (
    <Card>
      <div className="flex flex-wrap items-center gap-3">
        <span className="font-bold">حالة الطلب:</span>
        <StatusBadge status={seller.status} label={seller.status_label} />
        <span className="text-sm text-muted">قُدّم بتاريخ {date(seller.created_at)}</span>
      </div>
      {seller.status === 'pending' && <p className="mt-2 text-sm text-muted">طلبك قيد المراجعة. يمكنك تعديل البيانات أو إضافة وثائق حتى يُراجَع.</p>}
      {seller.status === 'rejected' && <Notice tone="red">سبب الرفض: {seller.rejection_reason}. صحّح البيانات أو الوثائق ثم أعد الإرسال.</Notice>}
      {seller.status === 'suspended' && <Notice tone="red">حساب البائع موقوف: {seller.suspension_reason}</Notice>}
    </Card>
  );
}

function ApplicationForm({ seller, phoneVerified }: { seller: Seller | null; phoneVerified: boolean }) {
  const api = useApi();
  const toast = useToast();
  const queryClient = useQueryClient();
  const [form, setForm] = useState<SellerApplicationInput>({
    type: seller?.type ?? 'individual',
    legal_name: seller?.legal_name ?? '',
    commercial_register_no: seller?.commercial_register_no ?? '',
    tax_number: seller?.tax_number ?? '',
    contact_phone: seller?.contact_phone ?? '',
    contact_email: seller?.contact_email ?? '',
    city: seller?.city ?? '',
    address: seller?.address ?? '',
  });
  const save = useMutation({
    mutationFn: () => api.seller.submitApplication(form),
    onSuccess: () => {
      toast(seller?.status === 'rejected' ? 'أُعيد إرسال الطلب للمراجعة' : 'حُفظ الطلب');
      queryClient.invalidateQueries({ queryKey: ['application'] });
    },
  });
  const set = (key: keyof SellerApplicationInput) => (e: { target: { value: string } }) => setForm({ ...form, [key]: e.target.value });

  return (
    <Card title={seller ? 'بيانات النشاط' : 'طلب البيع'}>
      {!phoneVerified && <Notice>أكّد رقم موبايلك من تطبيق ترياق ماركت أولاً.</Notice>}
      <form
        className="mt-2 grid gap-3 sm:grid-cols-2"
        onSubmit={(e) => {
          e.preventDefault();
          save.mutate();
        }}
      >
        {save.isError && !fieldError(save.error, 'legal_name') && <div className="sm:col-span-2"><Notice tone="red">{errorMessage(save.error)}</Notice></div>}
        <Field label="نوع النشاط">{(id) => (
          <Select id={id} value={form.type} onChange={set('type')}>
            <option value="individual">فرد</option>
            <option value="company">شركة</option>
          </Select>
        )}</Field>
        <Field label="الاسم القانوني" error={fieldError(save.error, 'legal_name')}>{(id) => <Input id={id} value={form.legal_name} onChange={set('legal_name')} required />}</Field>
        <Field label="رقم السجل التجاري" hint={form.type === 'company' ? 'مطلوب للشركات' : 'اختياري'} error={fieldError(save.error, 'commercial_register_no')}>{(id) => <Input id={id} value={form.commercial_register_no ?? ''} onChange={set('commercial_register_no')} />}</Field>
        <Field label="الرقم الضريبي (اختياري)">{(id) => <Input id={id} value={form.tax_number ?? ''} onChange={set('tax_number')} />}</Field>
        <Field label="هاتف التواصل" error={fieldError(save.error, 'contact_phone')}>{(id) => <Input id={id} dir="ltr" value={form.contact_phone} onChange={set('contact_phone')} required />}</Field>
        <Field label="البريد (اختياري)" error={fieldError(save.error, 'contact_email')}>{(id) => <Input id={id} dir="ltr" type="email" value={form.contact_email ?? ''} onChange={set('contact_email')} />}</Field>
        <Field label="المدينة" error={fieldError(save.error, 'city')}>{(id) => <Input id={id} value={form.city} onChange={set('city')} required />}</Field>
        <Field label="العنوان" error={fieldError(save.error, 'address')}>{(id) => <Input id={id} value={form.address} onChange={set('address')} required />}</Field>
        <div className="sm:col-span-2">
          <Button type="submit" loading={save.isPending}>{!seller ? 'إرسال الطلب' : seller.status === 'rejected' ? 'إعادة الإرسال للمراجعة' : 'حفظ التعديلات'}</Button>
        </div>
      </form>
    </Card>
  );
}

function Documents({ seller }: { seller: Seller }) {
  const api = useApi();
  const toast = useToast();
  const queryClient = useQueryClient();
  const [type, setType] = useState<DocumentType>('commercial_register');
  const [file, setFile] = useState<File | null>(null);
  const upload = useMutation({
    mutationFn: () => api.seller.uploadDocument(type, file!, file!.name),
    onSuccess: () => {
      toast('رُفعت الوثيقة');
      setFile(null);
      queryClient.invalidateQueries({ queryKey: ['application'] });
    },
  });
  const remove = useMutation({
    mutationFn: (id: number) => api.seller.deleteDocument(id),
    onSuccess: () => queryClient.invalidateQueries({ queryKey: ['application'] }),
    onError: (e) => toast(errorMessage(e), 'error'),
  });

  return (
    <Card title="وثائق التحقق" actions={<span className="text-xs text-muted">تُحفظ بشكل خاص ولا يراها إلا فريق المراجعة.</span>}>
      <DataTable
        rows={seller.documents ?? []}
        rowKey={(d) => d.id}
        empty="لم تُرفع وثائق بعد. ارفع وثيقة واحدة على الأقل."
        columns={[
          { header: 'النوع', cell: (d) => d.type_label },
          { header: 'الملف', cell: (d) => d.original_name },
          { header: 'الحالة', cell: (d) => <StatusBadge status={d.status} label={d.status_label} /> },
          { header: 'ملاحظة', cell: (d) => d.review_note ?? '—' },
          { header: '', cell: (d) => d.status !== 'accepted' && <Button size="sm" variant="ghost" onClick={() => remove.mutate(d.id)}>حذف</Button> },
        ]}
      />
      <form
        className="mt-4 flex flex-wrap items-end gap-3"
        onSubmit={(e) => {
          e.preventDefault();
          if (file) upload.mutate();
        }}
      >
        <Field label="نوع الوثيقة">{(id) => (
          <Select id={id} value={type} onChange={(e) => setType(e.target.value as DocumentType)}>
            {DOC_TYPES.map((d) => <option key={d.value} value={d.value}>{d.label}</option>)}
          </Select>
        )}</Field>
        <Field label="الملف (PDF أو صورة، حتى 10 ميغابايت)" error={upload.isError ? errorMessage(upload.error) : undefined}>{(id) => (
          <Input id={id} type="file" accept=".pdf,.jpg,.jpeg,.png" onChange={(e) => setFile(e.target.files?.[0] ?? null)} className="pt-1.5" />
        )}</Field>
        <Button type="submit" disabled={!file} loading={upload.isPending}>رفع</Button>
      </form>
    </Card>
  );
}

function OpenStore() {
  const api = useApi();
  const toast = useToast();
  const queryClient = useQueryClient();
  const [name, setName] = useState('');
  const [city, setCity] = useState('');
  const create = useMutation({
    mutationFn: () => api.seller.createStore({ name, city }),
    onSuccess: async () => {
      toast('افتُتح متجرك!');
      await queryClient.invalidateQueries({ queryKey: ['session'] });
      await queryClient.invalidateQueries({ queryKey: ['stores'] });
      location.href = '/';
    },
  });
  return (
    <Card title="افتح متجرك الأول">
      <p className="mb-3 text-sm text-muted">قُبل طلبك. اختر اسماً لمتجرك ومدينته، ثم أضف منتجاتك وأسعارك.</p>
      <form className="flex flex-wrap items-end gap-3" onSubmit={(e) => { e.preventDefault(); create.mutate(); }}>
        <Field label="اسم المتجر" error={fieldError(create.error, 'name')}>{(id) => <Input id={id} value={name} onChange={(e) => setName(e.target.value)} required />}</Field>
        <Field label="المدينة" error={fieldError(create.error, 'city')}>{(id) => <Input id={id} value={city} onChange={(e) => setCity(e.target.value)} required />}</Field>
        <Button type="submit" loading={create.isPending}>افتح المتجر</Button>
      </form>
      {create.isError && !fieldError(create.error, 'name') && <div className="mt-3"><Notice tone="red">{errorMessage(create.error)}</Notice></div>}
    </Card>
  );
}
