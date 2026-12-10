'use client';

import type { Seller, SellerDocument } from '@teryaq/shared-types';
import { date, dateTime, percent, phone } from '@teryaq/dashboard-kit/format';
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
  errorMessage,
  useApi,
  useToast,
} from '@teryaq/dashboard-kit/ui';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useParams } from 'next/navigation';
import { useState } from 'react';

type Action = 'reject' | 'suspend' | 'approve' | 'commission' | null;

export default function SellerPage() {
  const api = useApi();
  const toast = useToast();
  const queryClient = useQueryClient();
  const { id } = useParams<{ id: string }>();
  const key = ['admin-seller', id];
  const seller = useQuery({ queryKey: key, queryFn: () => api.admin.seller(Number(id)) });
  const [action, setAction] = useState<Action>(null);
  const [rejectingDoc, setRejectingDoc] = useState<SellerDocument | null>(null);

  if (seller.isPending) return <Loading />;
  if (seller.isError) return <ErrorBox error={seller.error} retry={() => seller.refetch()} />;
  const s = seller.data;
  const done = (fresh: Seller, message: string) => {
    queryClient.setQueryData(key, { ...s, ...fresh });
    queryClient.invalidateQueries({ queryKey: ['admin-sellers'] });
    queryClient.invalidateQueries({ queryKey: ['queues'] });
    toast(message);
  };
  const reviewDoc = (d: SellerDocument, status: 'accepted' | 'rejected', note?: string) =>
    api.admin.reviewDocument(s.id, d.id, status, note).then(() => { seller.refetch(); toast(status === 'accepted' ? 'قُبلت الوثيقة' : 'رُفضت الوثيقة'); });

  /** Private file: fetched through the session, shown from memory, never a public link. */
  const openDoc = async (d: SellerDocument) => {
    try {
      const blob = await api.admin.documentFile(s.id, d.id);
      const url = URL.createObjectURL(blob);
      window.open(url, '_blank', 'noopener');
      setTimeout(() => URL.revokeObjectURL(url), 60_000);
    } catch (e) {
      toast(errorMessage(e), 'error');
    }
  };

  const docs = s.documents ?? [];
  const pendingDocs = docs.filter((d) => d.status === 'pending').length;

  return (
    <>
      <PageHeader
        title={s.legal_name}
        subtitle={<>{s.type_label} · <StatusBadge status={s.status} label={s.status_label} /> · طلب بتاريخ {date(s.created_at)}</>}
        actions={
          <>
            {(s.status === 'pending' || s.status === 'rejected') && <Button onClick={() => setAction('approve')}>قبول</Button>}
            {s.status === 'pending' && <Button variant="danger" onClick={() => setAction('reject')}>رفض</Button>}
            {s.status === 'approved' && <Button variant="secondary" onClick={() => setAction('commission')}>العمولة</Button>}
            {s.status === 'approved' && <Button variant="danger" onClick={() => setAction('suspend')}>إيقاف</Button>}
            {s.status === 'suspended' && (
              <Button onClick={() => api.admin.reinstateSeller(s.id).then((f) => done(f, 'أُعيد تفعيل البائع')).catch((e) => toast(errorMessage(e), 'error'))}>إعادة التفعيل</Button>
            )}
          </>
        }
      />
      <div className="grid gap-4 lg:grid-cols-3">
        <div className="flex flex-col gap-4 lg:col-span-2">
          {s.rejection_reason && s.status === 'rejected' && <Notice tone="red">سبب الرفض: {s.rejection_reason}</Notice>}
          {s.suspension_reason && s.status === 'suspended' && <Notice tone="red">سبب الإيقاف: {s.suspension_reason}</Notice>}
          {s.status === 'pending' && pendingDocs > 0 && <Notice>{pendingDocs} وثيقة لم تُراجع بعد.</Notice>}
          <Card title="الوثائق" actions={<span className="text-xs text-muted">خاصة؛ كل فتح يُسجَّل في سجل العمليات</span>}>
            <DataTable
              rows={docs}
              rowKey={(d) => d.id}
              empty="لم يرفع البائع وثائق."
              columns={[
                { header: 'النوع', cell: (d) => d.type_label },
                { header: 'الملف', cell: (d) => <span className="text-xs" dir="ltr">{d.original_name} · {Math.round(d.size_bytes / 1024)} KB</span> },
                { header: 'الحالة', cell: (d) => <><StatusBadge status={d.status} label={d.status_label} />{d.review_note && <p className="text-xs text-muted">{d.review_note}</p>}</> },
                {
                  header: '',
                  cell: (d) => (
                    <div className="flex gap-1">
                      <Button size="sm" variant="ghost" onClick={() => openDoc(d)}>فتح</Button>
                      {d.status !== 'accepted' && <Button size="sm" variant="ghost" onClick={() => reviewDoc(d, 'accepted').catch((e) => toast(errorMessage(e), 'error'))}>قبول</Button>}
                      {d.status !== 'rejected' && <Button size="sm" variant="ghost" onClick={() => setRejectingDoc(d)}>رفض</Button>}
                    </div>
                  ),
                },
              ]}
            />
          </Card>
          {(s.stores ?? []).length > 0 && (
            <Card title="المتاجر">
              <DataTable
                rows={s.stores!}
                rowKey={(st) => st.id}
                columns={[
                  { header: 'المتجر', cell: (st) => st.name },
                  { header: 'المدينة', cell: (st) => st.city },
                  { header: 'الحالة', cell: (st) => <StatusBadge status={st.status} label={st.status_label} /> },
                ]}
              />
            </Card>
          )}
        </div>
        <div className="flex flex-col gap-4">
          <Card title="البيانات">
            <dl className="grid grid-cols-[auto_1fr] gap-x-3 gap-y-1.5 text-sm">
              <dt className="text-muted">السجل التجاري</dt><dd>{s.commercial_register_no ?? '—'}</dd>
              <dt className="text-muted">الرقم الضريبي</dt><dd>{s.tax_number ?? '—'}</dd>
              <dt className="text-muted">الهاتف</dt><dd dir="ltr" className="text-end">{phone(s.contact_phone)}</dd>
              <dt className="text-muted">البريد</dt><dd dir="ltr" className="text-end">{s.contact_email ?? '—'}</dd>
              <dt className="text-muted">العنوان</dt><dd>{s.city}، {s.address}</dd>
              <dt className="text-muted">العمولة</dt><dd>{percent(s.commission_rate_bp / 10000)}</dd>
              {s.reviewed_at && <><dt className="text-muted">آخر مراجعة</dt><dd>{dateTime(s.reviewed_at)}</dd></>}
            </dl>
          </Card>
          {s.owner && (
            <Card title="صاحب الحساب">
              <p className="font-semibold">{s.owner.name}</p>
              <p dir="ltr" className="text-end text-sm">{phone(s.owner.phone)}</p>
              {s.owner.status === 'suspended' && <p className="text-sm text-danger">الحساب موقوف</p>}
            </Card>
          )}
        </div>
      </div>

      <ReasonDialog open={action === 'reject'} onClose={() => setAction(null)} title="رفض الطلب" label="السبب (يراه البائع)" confirmLabel="رفض" danger
        onSubmit={(r) => api.admin.rejectSeller(s.id, r).then((f) => done(f, 'رُفض الطلب'))} />
      <ReasonDialog open={action === 'suspend'} onClose={() => setAction(null)} title="إيقاف البائع" label="السبب (يراه البائع؛ تُخفى متاجره)" confirmLabel="إيقاف" danger
        onSubmit={(r) => api.admin.suspendSeller(s.id, r).then((f) => done(f, 'أُوقف البائع'))} />
      {(action === 'approve' || action === 'commission') && (
        <CommissionDialog
          seller={s}
          approving={action === 'approve'}
          onClose={() => setAction(null)}
          onSubmit={(bp) => (action === 'approve' ? api.admin.approveSeller(s.id, bp) : api.admin.setCommission(s.id, bp)).then((f) => done(f, action === 'approve' ? 'قُبل البائع' : 'حُدّثت العمولة'))}
        />
      )}
      <ReasonDialog open={!!rejectingDoc} onClose={() => setRejectingDoc(null)} title={`رفض وثيقة: ${rejectingDoc?.type_label ?? ''}`} label="ما المطلوب تصحيحه؟" confirmLabel="رفض الوثيقة" danger
        onSubmit={(note) => reviewDoc(rejectingDoc!, 'rejected', note)} />
    </>
  );
}

function CommissionDialog({ seller, approving, onClose, onSubmit }: { seller: Seller; approving: boolean; onClose: () => void; onSubmit: (bp: number | null) => Promise<unknown> }) {
  const [value, setValue] = useState('');
  const [error, setError] = useState<unknown>(null);
  const [busy, setBusy] = useState(false);
  return (
    <Dialog open onClose={onClose} title={approving ? 'قبول البائع' : 'عمولة البائع'}>
      <form className="flex flex-col gap-3" onSubmit={(e) => {
        e.preventDefault();
        setBusy(true);
        onSubmit(value.trim() === '' ? null : Math.round(Number(value) * 100)).then(onClose).catch(setError).finally(() => setBusy(false));
      }}>
        {error ? <Notice tone="red">{errorMessage(error)}</Notice> : null}
        <p className="text-sm text-muted">العمولة الحالية: {percent(seller.commission_rate_bp / 10000)}. اترك الحقل فارغاً للعمولة الافتراضية للمنصة.</p>
        <Field label="نسبة عمولة خاصة (%)">{(id) => <Input id={id} inputMode="decimal" value={value} onChange={(e) => setValue(e.target.value)} placeholder="8" />}</Field>
        <div className="flex justify-end gap-2">
          <Button variant="secondary" onClick={onClose}>رجوع</Button>
          <Button type="submit" loading={busy}>{approving ? 'قبول' : 'حفظ'}</Button>
        </div>
      </form>
    </Dialog>
  );
}
