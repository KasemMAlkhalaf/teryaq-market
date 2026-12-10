'use client';

import type { AdminUser, RoleName } from '@teryaq/shared-types';
import { date, dateTime, phone } from '@teryaq/dashboard-kit/format';
import { Badge, Button, Card, DataTable, Dialog, ErrorBox, Input, Loading, Notice, PageHeader, Pagination, ReasonDialog, Select, StatusBadge, errorMessage, useApi, useToast } from '@teryaq/dashboard-kit/ui';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';

import { useCan } from '@/lib/can';

const ROLES: { value: RoleName; label: string }[] = [
  { value: 'customer', label: 'زبون' },
  { value: 'seller', label: 'بائع' },
  { value: 'support', label: 'دعم فني' },
  { value: 'admin', label: 'مدير' },
  { value: 'super_admin', label: 'مدير عام' },
];
const roleLabel = (r: RoleName) => ROLES.find((x) => x.value === r)?.label ?? r;

export default function UsersPage() {
  const api = useApi();
  const can = useCan();
  const toast = useToast();
  const queryClient = useQueryClient();
  const [search, setSearch] = useState('');
  const [role, setRole] = useState<'' | RoleName>('');
  const [status, setStatus] = useState<'' | 'active' | 'suspended'>('');
  const [page, setPage] = useState(1);
  const [suspending, setSuspending] = useState<AdminUser | null>(null);
  const [rolesFor, setRolesFor] = useState<AdminUser | null>(null);
  const users = useQuery({
    queryKey: ['admin-users', search, role, status, page],
    queryFn: () => api.admin.users({ search: search || undefined, role: role || undefined, status: status || undefined, page }),
  });
  const refresh = () => queryClient.invalidateQueries({ queryKey: ['admin-users'] });
  const manage = can('users.manage');

  return (
    <>
      <PageHeader title="المستخدمون" subtitle="الإيقاف يُخرج المستخدم من كل أجهزته فوراً. لا يمكنك إيقاف نفسك أو من هو أعلى منك." />
      <Card>
        <div className="mb-3 flex flex-wrap gap-2">
          <Input type="search" aria-label="بحث" placeholder="الاسم أو الهاتف" className="max-w-xs" value={search} onChange={(e) => { setSearch(e.target.value); setPage(1); }} />
          <Select aria-label="الدور" className="max-w-40" value={role} onChange={(e) => { setRole(e.target.value as RoleName | ''); setPage(1); }}>
            <option value="">كل الأدوار</option>
            {ROLES.map((r) => <option key={r.value} value={r.value}>{r.label}</option>)}
          </Select>
          <Select aria-label="الحالة" className="max-w-40" value={status} onChange={(e) => { setStatus(e.target.value as '' | 'active' | 'suspended'); setPage(1); }}>
            <option value="">كل الحالات</option>
            <option value="active">فعّال</option>
            <option value="suspended">موقوف</option>
          </Select>
        </div>
        {users.isPending ? <Loading /> : users.isError ? <ErrorBox error={users.error} retry={() => users.refetch()} /> : (
          <>
            <DataTable
              rows={users.data.data}
              rowKey={(u) => u.id}
              empty="لا مستخدمين."
              columns={[
                { header: 'الاسم', cell: (u) => <><p className="font-semibold">{u.name}</p>{u.suspension_reason && <p className="text-xs text-danger">{u.suspension_reason}</p>}</> },
                { header: 'الهاتف', cell: (u) => <span dir="ltr">{phone(u.phone)}</span> },
                { header: 'الأدوار', cell: (u) => <div className="flex flex-wrap gap-1">{(u.roles ?? []).map((r) => <Badge key={r} tone={r === 'customer' ? 'gray' : 'green'}>{roleLabel(r)}</Badge>)}</div> },
                { header: 'آخر دخول', cell: (u) => (u.last_login_at ? dateTime(u.last_login_at) : '—') },
                { header: 'التسجيل', cell: (u) => date(u.created_at) },
                { header: 'الحالة', cell: (u) => <StatusBadge status={u.status} label={u.status === 'active' ? 'فعّال' : 'موقوف'} /> },
                {
                  header: '',
                  cell: (u) => manage && (
                    <div className="flex gap-1">
                      <Button size="sm" variant="ghost" onClick={() => setRolesFor(u)}>الأدوار</Button>
                      {u.status === 'active'
                        ? <Button size="sm" variant="ghost" onClick={() => setSuspending(u)}>إيقاف</Button>
                        : <Button size="sm" variant="ghost" onClick={() => api.admin.unsuspendUser(u.id).then(() => { toast('أُعيد تفعيل الحساب'); refresh(); }).catch((e) => toast(errorMessage(e), 'error'))}>تفعيل</Button>}
                    </div>
                  ),
                },
              ]}
            />
            <Pagination page={users.data.meta.page} lastPage={users.data.meta.last_page} onChange={setPage} />
          </>
        )}
      </Card>
      <ReasonDialog open={!!suspending} onClose={() => setSuspending(null)} title={`إيقاف ${suspending?.name ?? ''}`} confirmLabel="إيقاف الحساب" danger
        onSubmit={(r) => api.admin.suspendUser(suspending!.id, r).then(() => { toast('أُوقف الحساب'); refresh(); })} />
      {rolesFor && <RolesDialog user={rolesFor} onClose={() => setRolesFor(null)} onChanged={(u) => { setRolesFor(u); refresh(); }} />}
    </>
  );
}

function RolesDialog({ user, onClose, onChanged }: { user: AdminUser; onClose: () => void; onChanged: (u: AdminUser) => void }) {
  const api = useApi();
  const [error, setError] = useState<unknown>(null);
  const has = (r: RoleName) => (user.roles ?? []).includes(r);
  // seller comes with an approved application, not by hand.
  const grantable = ROLES.filter((r) => r.value !== 'seller' && r.value !== 'customer');
  const change = (r: RoleName) => {
    setError(null);
    (has(r) ? api.admin.revokeRole(user.id, r) : api.admin.grantRole(user.id, r)).then(onChanged).catch(setError);
  };
  return (
    <Dialog open onClose={onClose} title={`أدوار ${user.name}`}>
      <div className="flex flex-col gap-3">
        {error ? <Notice tone="red">{errorMessage(error)}</Notice> : null}
        <p className="text-sm text-muted">دور البائع يُمنح بقبول طلب البيع. منح الأدوار الإدارية متاح للمدير العام فقط، ويُسجَّل.</p>
        {grantable.map((r) => (
          <div key={r.value} className="flex items-center justify-between rounded-xl bg-background p-2">
            <span className="font-semibold">{r.label}</span>
            <Button size="sm" variant={has(r.value) ? 'secondary' : 'primary'} onClick={() => change(r.value)}>{has(r.value) ? 'سحب' : 'منح'}</Button>
          </div>
        ))}
        <div className="flex justify-end"><Button variant="secondary" onClick={onClose}>إغلاق</Button></div>
      </div>
    </Dialog>
  );
}
