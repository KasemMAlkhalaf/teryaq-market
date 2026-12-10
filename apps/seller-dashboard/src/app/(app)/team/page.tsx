'use client';

import type { StoreMember, StorePermission } from '@teryaq/shared-types';
import { date, phone } from '@teryaq/dashboard-kit/format';
import { Badge, Button, Card, DataTable, Dialog, ErrorBox, Field, Input, Loading, Notice, PageHeader, Select, errorMessage, fieldError, useApi, useToast } from '@teryaq/dashboard-kit/ui';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';

import { useCurrentStore } from '@/lib/store';

const PERMISSIONS: { value: StorePermission; label: string }[] = [
  { value: 'products.manage', label: 'المنتجات والأسعار' },
  { value: 'inventory.manage', label: 'الكميات' },
  { value: 'orders.process', label: 'تنفيذ الطلبات' },
  { value: 'reports.view', label: 'التقارير' },
];

export default function TeamPage() {
  const api = useApi();
  const store = useCurrentStore();
  const toast = useToast();
  const queryClient = useQueryClient();
  const members = useQuery({ queryKey: ['members', store.id], queryFn: () => api.seller.members(store.id) });
  const [editing, setEditing] = useState<StoreMember | 'new' | null>(null);
  const refresh = () => queryClient.invalidateQueries({ queryKey: ['members', store.id] });

  return (
    <>
      <PageHeader
        title="فريق المتجر"
        subtitle="أضف موظفيك بأرقام هواتفهم (يجب أن يكون لهم حساب). المدير يدير كل شيء عدا الأرقام المالية؛ الموظف يرى ما تسمح له به فقط."
        actions={<Button onClick={() => setEditing('new')}>إضافة عضو</Button>}
      />
      <Card>
        {members.isPending ? <Loading /> : members.isError ? <ErrorBox error={members.error} retry={() => members.refetch()} /> : (
          <DataTable
            rows={members.data}
            rowKey={(m) => m.user_id}
            columns={[
              { header: 'الاسم', cell: (m) => <span className="font-semibold">{m.name}</span> },
              { header: 'الهاتف', cell: (m) => <span dir="ltr">{phone(m.phone)}</span> },
              { header: 'الدور', cell: (m) => <Badge tone={m.role === 'owner' ? 'green' : 'gray'}>{m.role_label}</Badge> },
              { header: 'الصلاحيات', cell: (m) => (m.role === 'staff' ? m.permissions.map((p) => PERMISSIONS.find((x) => x.value === p)?.label).join('، ') || '—' : 'كل الصلاحيات') },
              { header: 'منذ', cell: (m) => date(m.added_at) },
              {
                header: '',
                cell: (m) => m.role !== 'owner' && (
                  <div className="flex gap-1">
                    <Button size="sm" variant="ghost" onClick={() => setEditing(m)}>تعديل</Button>
                    <Button size="sm" variant="ghost" onClick={() => {
                      if (!confirm(`إزالة ${m.name} من المتجر؟`)) return;
                      api.seller.removeMember(store.id, m.user_id).then(() => { toast('أُزيل العضو'); refresh(); }).catch((e) => toast(errorMessage(e), 'error'));
                    }}>إزالة</Button>
                  </div>
                ),
              },
            ]}
          />
        )}
      </Card>
      {editing && <MemberDialog member={editing === 'new' ? undefined : editing} onClose={() => setEditing(null)} onSaved={refresh} />}
    </>
  );
}

function MemberDialog({ member, onClose, onSaved }: { member?: StoreMember; onClose: () => void; onSaved: () => void }) {
  const api = useApi();
  const store = useCurrentStore();
  const toast = useToast();
  const [phoneNo, setPhoneNo] = useState('');
  const [role, setRole] = useState<'manager' | 'staff'>(member?.role === 'manager' ? 'manager' : 'staff');
  const [permissions, setPermissions] = useState<StorePermission[]>(member?.permissions ?? ['orders.process']);
  const save = useMutation({
    mutationFn: () => {
      const input = { role, permissions: role === 'staff' ? permissions : [] };
      return member ? api.seller.updateMember(store.id, member.user_id, input) : api.seller.addMember(store.id, { ...input, phone: phoneNo });
    },
    onSuccess: () => { toast(member ? 'حُفظ' : 'أُضيف العضو'); onSaved(); onClose(); },
  });

  return (
    <Dialog open onClose={onClose} title={member ? `تعديل: ${member.name}` : 'إضافة عضو'}>
      <form className="flex flex-col gap-3" onSubmit={(e) => { e.preventDefault(); save.mutate(); }}>
        {save.isError && <Notice tone="red">{errorMessage(save.error)}</Notice>}
        {!member && <Field label="رقم الهاتف" error={fieldError(save.error, 'phone')}>{(id) => <Input id={id} dir="ltr" inputMode="tel" placeholder="09xxxxxxxx" value={phoneNo} onChange={(e) => setPhoneNo(e.target.value)} required />}</Field>}
        <Field label="الدور">{(id) => (
          <Select id={id} value={role} onChange={(e) => setRole(e.target.value as 'manager' | 'staff')}>
            <option value="staff">موظف</option>
            <option value="manager">مدير</option>
          </Select>
        )}</Field>
        {role === 'staff' && (
          <fieldset>
            <legend className="mb-1 text-sm font-semibold">الصلاحيات</legend>
            {PERMISSIONS.map((p) => (
              <label key={p.value} className="flex items-center gap-2 py-1 text-sm">
                <input type="checkbox" className="size-4 accent-[var(--color-primary)]" checked={permissions.includes(p.value)} onChange={(e) => setPermissions(e.target.checked ? [...permissions, p.value] : permissions.filter((x) => x !== p.value))} />
                {p.label}
              </label>
            ))}
          </fieldset>
        )}
        <div className="flex justify-end gap-2">
          <Button variant="secondary" onClick={onClose}>إلغاء</Button>
          <Button type="submit" loading={save.isPending}>حفظ</Button>
        </div>
      </form>
    </Dialog>
  );
}
