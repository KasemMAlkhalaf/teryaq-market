'use client';

import { dateTime, phone } from '@teryaq/dashboard-kit/format';
import { Card, DataTable, ErrorBox, Input, Loading, PageHeader, Pagination, useApi } from '@teryaq/dashboard-kit/ui';
import { useQuery } from '@tanstack/react-query';
import { useState } from 'react';

export default function AuditPage() {
  const api = useApi();
  const [action, setAction] = useState('');
  const [from, setFrom] = useState('');
  const [to, setTo] = useState('');
  const [page, setPage] = useState(1);
  const logs = useQuery({
    queryKey: ['audit', action, from, to, page],
    queryFn: () => api.admin.auditLogs({ action: action || undefined, from: from || undefined, to: to || undefined, page }),
  });

  return (
    <>
      <PageHeader title="سجل العمليات" subtitle="كل عملية حساسة: الدخول، تغيير الصلاحيات، قبول البائعين، فتح الوثائق، تدخل الإدارة بالطلبات." />
      <Card>
        <div className="mb-3 flex flex-wrap items-end gap-2">
          <Input aria-label="العملية" dir="ltr" placeholder="seller.approved" className="max-w-56" value={action} onChange={(e) => { setAction(e.target.value); setPage(1); }} />
          <label className="text-sm">من <Input type="date" className="max-w-44" value={from} onChange={(e) => { setFrom(e.target.value); setPage(1); }} /></label>
          <label className="text-sm">إلى <Input type="date" className="max-w-44" value={to} onChange={(e) => { setTo(e.target.value); setPage(1); }} /></label>
        </div>
        {logs.isPending ? <Loading /> : logs.isError ? <ErrorBox error={logs.error} retry={() => logs.refetch()} /> : (
          <>
            <DataTable
              rows={logs.data.data}
              rowKey={(l) => l.id}
              empty="لا عمليات مطابقة."
              columns={[
                { header: 'الوقت', cell: (l) => <span className="whitespace-nowrap">{dateTime(l.created_at)}</span> },
                { header: 'العملية', cell: (l) => <code dir="ltr" className="text-xs">{l.action}</code> },
                { header: 'المنفّذ', cell: (l) => (l.actor ? <>{l.actor.name}<p dir="ltr" className="text-end text-xs text-muted">{phone(l.actor.phone)}</p></> : 'النظام') },
                { header: 'العنصر', cell: (l) => (l.subject_type ? <span dir="ltr" className="text-xs">{l.subject_type.split('\\').pop()} #{l.subject_id}</span> : '—') },
                {
                  header: 'التفاصيل',
                  cell: (l) => Object.keys(l.properties).length > 0 && (
                    <details>
                      <summary className="cursor-pointer text-xs text-primary">عرض</summary>
                      <pre dir="ltr" className="mt-1 max-w-md overflow-auto rounded-lg bg-background p-2 text-start text-xs">{JSON.stringify(l.properties, null, 2)}</pre>
                    </details>
                  ),
                },
                { header: 'العنوان', cell: (l) => <span dir="ltr" className="text-xs text-muted">{l.ip_address ?? ''}</span> },
              ]}
            />
            <Pagination page={logs.data.meta.page} lastPage={logs.data.meta.last_page} onChange={setPage} />
          </>
        )}
      </Card>
    </>
  );
}
