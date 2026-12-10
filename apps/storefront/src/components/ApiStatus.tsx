'use client';

import { useQuery } from '@tanstack/react-query';

import { api, apiBaseUrl } from '@/lib/api';

const LABELS = { database: 'قاعدة البيانات', redis: 'Redis', search: 'البحث', storage: 'التخزين' } as const;

/** Phase 1 wiring check: can this app reach the API, and is the API healthy? */
export function ApiStatus() {
  const health = useQuery({ queryKey: ['health'], queryFn: api.health, refetchInterval: 15_000 });

  return (
    <section aria-labelledby="api-status" className="rounded-2xl border border-line bg-surface p-5">
      <h2 id="api-status" className="text-lg font-bold">
        حالة الخادم
      </h2>
      <p className="mt-1 text-sm text-muted" dir="ltr">
        {apiBaseUrl}
      </p>
      <div role="status" aria-live="polite" className="mt-4">
        {health.isPending && <p>جارٍ الفحص…</p>}
        {health.isError && <p className="text-danger">{health.error.message}</p>}
        {health.data && (
          <>
            <p className={health.data.status === 'ok' ? 'font-bold text-primary' : 'font-bold text-danger'}>
              {health.data.status === 'ok' ? 'كل الخدمات تعمل' : 'بعض الخدمات متوقفة'}
            </p>
            <ul className="mt-3 grid grid-cols-2 gap-2 text-sm">
              {Object.entries(health.data.checks).map(([name, check]) => (
                <li key={name} className="flex items-center justify-between rounded-lg bg-background px-3 py-2">
                  <span>{LABELS[name as keyof typeof LABELS] ?? name}</span>
                  <span className={check.status === 'up' ? 'text-primary' : 'text-danger'}>
                    {check.status === 'up' ? 'يعمل' : 'متوقف'}
                  </span>
                </li>
              ))}
            </ul>
          </>
        )}
      </div>
    </section>
  );
}
