'use client';

import { ApiError } from '@teryaq/api-client';
import { QueryCache, QueryClient, QueryClientProvider, useQuery, useQueryClient } from '@tanstack/react-query';
import Link from 'next/link';
import { usePathname, useRouter, useSearchParams } from 'next/navigation';
import { Suspense, useEffect, useState, type ReactNode } from 'react';

import { phone } from './format.ts';
import { ApiProvider, Button, Field, Input, Loading, Notice, ToastProvider } from './ui.tsx';

export interface SessionUser {
  id: number;
  name: string;
  phone: string;
  roles?: string[];
}

/** Query client, API client and toasts. A 401 anywhere sends the user to sign in. */
export function DashboardProviders({ children }: { children: ReactNode }) {
  const [client] = useState(
    () =>
      new QueryClient({
        queryCache: new QueryCache({
          onError: (error) => {
            if (error instanceof ApiError && error.status === 401 && !location.pathname.startsWith('/login')) {
              location.href = `/login?next=${encodeURIComponent(location.pathname)}`;
            }
          },
        }),
        defaultOptions: {
          queries: { staleTime: 15_000, retry: (count, e) => !(e instanceof ApiError && e.status < 500) && count < 2 },
        },
      }),
  );
  return (
    <QueryClientProvider client={client}>
      <ApiProvider>
        <ToastProvider>{children}</ToastProvider>
      </ApiProvider>
    </QueryClientProvider>
  );
}

export function useSession() {
  return useQuery({
    queryKey: ['session'],
    queryFn: async (): Promise<SessionUser | null> => {
      const res = await fetch('/api/session', { cache: 'no-store' });
      return ((await res.json()) as { user: SessionUser | null }).user;
    },
    staleTime: 60_000,
  });
}

export interface NavItem {
  href: string;
  label: string;
  badge?: number;
}

/**
 * Sidebar (on the right, RTL) + top bar. Signed-out visitors are sent to
 * /login. On phones the sidebar folds into a menu button.
 */
export function Shell({ appName, nav, children, top }: { appName: string; nav: NavItem[]; children: ReactNode; top?: ReactNode }) {
  const session = useSession();
  const router = useRouter();
  const pathname = usePathname();
  const queryClient = useQueryClient();
  const [open, setOpen] = useState(false);
  const signedOut = !session.isPending && !session.data;

  useEffect(() => {
    if (signedOut) router.replace(`/login?next=${encodeURIComponent(pathname)}`);
  }, [signedOut, router, pathname]);

  if (!session.data) return <Loading />;
  const user = session.data;

  async function signOut() {
    await fetch('/api/session', { method: 'DELETE' });
    queryClient.clear();
    router.replace('/login');
  }

  const isActive = (href: string) => (href === '/' ? pathname === '/' : pathname.startsWith(href));

  return (
    <div className="min-h-dvh lg:grid lg:grid-cols-[240px_1fr]">
      <aside className={`${open ? 'block' : 'hidden'} border-line bg-surface lg:block lg:min-h-dvh lg:border-e`}>
        <div className="hidden items-center gap-2 border-b border-line p-4 lg:flex">
          <span className="grid size-9 place-items-center rounded-xl bg-primary font-extrabold text-white">ت</span>
          <div>
            <p className="font-extrabold">ترياق ماركت</p>
            <p className="text-xs text-muted">{appName}</p>
          </div>
        </div>
        <nav aria-label="القائمة" className="flex flex-col gap-1 p-3">
          {nav.map((item) => (
            <Link
              key={item.href}
              href={item.href}
              onClick={() => setOpen(false)}
              aria-current={isActive(item.href) ? 'page' : undefined}
              className={`flex items-center justify-between rounded-xl px-3 py-2 font-semibold ${isActive(item.href) ? 'bg-primary text-white' : 'hover:bg-background'}`}
            >
              {item.label}
              {!!item.badge && <span className={`rounded-lg px-2 text-xs ${isActive(item.href) ? 'bg-white/20' : 'bg-amber-100 text-amber-900'}`}>{item.badge}</span>}
            </Link>
          ))}
        </nav>
      </aside>
      <div className="min-w-0">
        <header className="sticky top-0 z-10 flex items-center gap-3 border-b border-line bg-surface/95 px-4 py-3 backdrop-blur">
          <button type="button" className="rounded-lg border border-line px-3 py-1.5 lg:hidden" aria-expanded={open} onClick={() => setOpen(!open)}>
            القائمة
          </button>
          <div className="min-w-0 flex-1">{top}</div>
          <div className="hidden text-end text-sm sm:block">
            <p className="font-semibold">{user.name}</p>
            <p className="text-xs text-muted" dir="ltr">{phone(user.phone)}</p>
          </div>
          <Button variant="secondary" size="sm" onClick={signOut}>خروج</Button>
        </header>
        <main className="mx-auto max-w-6xl p-4 lg:p-6">{children}</main>
      </div>
    </div>
  );
}

/** The sign-in page body. */
export function LoginForm({ appName, hint }: { appName: string; hint?: ReactNode }) {
  return (
    <Suspense fallback={<Loading />}>
      <LoginInner appName={appName} hint={hint} />
    </Suspense>
  );
}

function LoginInner({ appName, hint }: { appName: string; hint?: ReactNode }) {
  const router = useRouter();
  const params = useSearchParams();
  const queryClient = useQueryClient();
  const [phoneValue, setPhone] = useState('');
  const [password, setPassword] = useState('');
  const [error, setError] = useState<string>();
  const [busy, setBusy] = useState(false);

  async function submit(e: React.FormEvent) {
    e.preventDefault();
    setBusy(true);
    setError(undefined);
    try {
      const res = await fetch('/api/session', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ phone: phoneValue, password }),
      });
      const body = (await res.json()) as { user?: SessionUser; error?: { message: string } };
      if (!res.ok || !body.user) {
        setError(body.error?.message ?? 'تعذّر تسجيل الدخول.');
        return;
      }
      queryClient.setQueryData(['session'], body.user);
      const next = params.get('next');
      // Only same-site paths: no open redirect.
      router.replace(next && next.startsWith('/') && !next.startsWith('//') ? next : '/');
    } finally {
      setBusy(false);
    }
  }

  return (
    <main className="grid min-h-dvh place-items-center p-4">
      <form onSubmit={submit} className="w-full max-w-sm rounded-2xl border border-line bg-surface p-6">
        <span className="mx-auto mb-3 grid size-12 place-items-center rounded-2xl bg-primary text-xl font-extrabold text-white">ت</span>
        <h1 className="text-center text-2xl font-extrabold">ترياق ماركت</h1>
        <p className="mb-5 text-center text-muted">{appName}</p>
        <div className="flex flex-col gap-3">
          {error && <Notice tone="red">{error}</Notice>}
          <Field label="رقم الموبايل">{(id) => <Input id={id} dir="ltr" inputMode="tel" autoComplete="username" value={phoneValue} onChange={(e) => setPhone(e.target.value)} placeholder="09XX XXX XXX" required />}</Field>
          <Field label="كلمة المرور">{(id) => <Input id={id} dir="ltr" type="password" autoComplete="current-password" value={password} onChange={(e) => setPassword(e.target.value)} required />}</Field>
          <Button type="submit" loading={busy} className="mt-2">دخول</Button>
          {hint && <div className="text-center text-xs text-muted">{hint}</div>}
        </div>
      </form>
    </main>
  );
}
