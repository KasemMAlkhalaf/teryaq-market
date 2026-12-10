/**
 * The dashboards' backend-for-frontend, as Next.js route handlers.
 *
 * The API token never reaches browser JavaScript: the session handler signs
 * in against the API and keeps the token in an httpOnly, SameSite=Strict
 * cookie; the proxy handler forwards calls to the API with that token. An
 * XSS bug in a page can therefore not steal a staff member's token, and other
 * sites can't make the browser call the API on their behalf (the cookie is
 * strict and writes must come from the same origin).
 */

const API_URL = (process.env.API_URL ?? process.env.NEXT_PUBLIC_API_URL ?? 'http://127.0.0.1:8100/api/v1').replace(/\/+$/, '');

export interface SessionConfig {
  /** Cookie name; different per app (cookies are not separated by port). */
  cookie: string;
  /** Roles allowed to sign in; null = any account. */
  allowedRoles: string[] | null;
  /** Message when the account has none of [allowedRoles]. */
  deniedMessage?: string;
}

interface ApiUser {
  id: number;
  name: string;
  phone: string;
  roles?: string[];
}

function json(body: unknown, status = 200, headers: Record<string, string> = {}): Response {
  return new Response(JSON.stringify(body), {
    status,
    headers: { 'Content-Type': 'application/json; charset=utf-8', 'Cache-Control': 'no-store', ...headers },
  });
}

function readCookie(request: Request, name: string): string | undefined {
  const header = request.headers.get('cookie') ?? '';
  for (const part of header.split(';')) {
    const [key, ...rest] = part.trim().split('=');
    if (key === name) return decodeURIComponent(rest.join('='));
  }
  return undefined;
}

function setCookie(name: string, value: string, maxAgeSeconds: number): string {
  const secure = process.env.NODE_ENV === 'production' ? '; Secure' : '';
  return `${name}=${encodeURIComponent(value)}; Path=/; HttpOnly; SameSite=Strict; Max-Age=${maxAgeSeconds}${secure}`;
}

/** Writes must come from this app's own pages (defence in depth with SameSite). */
function sameOrigin(request: Request): boolean {
  const origin = request.headers.get('origin');
  const host = request.headers.get('host');
  if (!origin) {
    return request.headers.get('sec-fetch-site') === 'same-origin';
  }
  try {
    return new URL(origin).host === host;
  } catch {
    return false;
  }
}

/** GET (who am I), POST (sign in), DELETE (sign out) for /api/session. */
export function createSessionHandlers(config: SessionConfig) {
  const allowed = (user: ApiUser) =>
    config.allowedRoles === null || (user.roles ?? []).some((r) => config.allowedRoles!.includes(r));

  async function GET(request: Request): Promise<Response> {
    const token = readCookie(request, config.cookie);
    if (!token) return json({ user: null });
    const res = await fetch(`${API_URL}/auth/me`, { headers: { Accept: 'application/json', Authorization: `Bearer ${token}` }, cache: 'no-store' });
    if (!res.ok) return json({ user: null }, 200, { 'Set-Cookie': setCookie(config.cookie, '', 0) });
    const user = ((await res.json()) as { data: ApiUser }).data;
    return json({ user: allowed(user) ? user : null });
  }

  async function POST(request: Request): Promise<Response> {
    if (!sameOrigin(request)) return json({ error: { code: 'forbidden', message: 'طلب غير مسموح.' } }, 403);
    let body: { phone?: string; password?: string };
    try {
      body = await request.json();
    } catch {
      return json({ error: { code: 'validation_failed', message: 'البيانات المدخلة غير صحيحة.' } }, 422);
    }
    const res = await fetch(`${API_URL}/auth/login`, {
      method: 'POST',
      headers: {
        Accept: 'application/json',
        'Content-Type': 'application/json',
        'User-Agent': 'teryaq-dashboard',
        // The API rate-limits sign-in per client address.
        'X-Forwarded-For': request.headers.get('x-forwarded-for') ?? '',
      },
      body: JSON.stringify({ phone: body.phone ?? '', password: body.password ?? '' }),
    });
    const data = (await res.json().catch(() => null)) as
      | { data?: { user: ApiUser; token: string; expires_in_minutes: number | null }; error?: unknown }
      | null;
    if (!res.ok || !data?.data) return json(data ?? { error: { code: 'http_error', message: 'تعذّر تسجيل الدخول.' } }, res.status || 500);

    const { user, token, expires_in_minutes } = data.data;
    if (!allowed(user)) {
      // Don't keep a token the dashboard won't use.
      await fetch(`${API_URL}/auth/logout`, { method: 'POST', headers: { Accept: 'application/json', Authorization: `Bearer ${token}` } }).catch(() => {});
      return json({ error: { code: 'forbidden', message: config.deniedMessage ?? 'ليس لديك صلاحية لهذه اللوحة.' } }, 403);
    }
    const maxAge = (expires_in_minutes ?? 60 * 24 * 30) * 60;
    return json({ user }, 200, { 'Set-Cookie': setCookie(config.cookie, token, maxAge) });
  }

  async function DELETE(request: Request): Promise<Response> {
    const token = readCookie(request, config.cookie);
    if (token) {
      await fetch(`${API_URL}/auth/logout`, { method: 'POST', headers: { Accept: 'application/json', Authorization: `Bearer ${token}` } }).catch(() => {});
    }
    return json({ user: null }, 200, { 'Set-Cookie': setCookie(config.cookie, '', 0) });
  }

  return { GET, POST, DELETE };
}

export interface ProxyConfig {
  cookie: string;
  /** API path prefixes this dashboard may reach (the API checks permissions anyway). */
  allow: string[];
}

const FORWARDED_REQUEST_HEADERS = ['content-type', 'idempotency-key', 'accept-language'];
const FORWARDED_RESPONSE_HEADERS = ['content-type', 'content-disposition', 'retry-after', 'cache-control', 'x-content-type-options', 'content-security-policy'];

/** /api/proxy/[...path] → the API, with the session token attached. */
export function createProxyHandler(config: ProxyConfig) {
  async function handler(request: Request, context: { params: Promise<{ path: string[] }> }): Promise<Response> {
    const { path } = await context.params;
    const target = path.map(encodeURIComponent).join('/');
    if (path.some((p) => p === '..' || p === '.') || !config.allow.some((prefix) => target === prefix || target.startsWith(prefix))) {
      return json({ error: { code: 'not_found', message: 'العنصر المطلوب غير موجود.' } }, 404);
    }
    if (request.method !== 'GET' && request.method !== 'HEAD' && !sameOrigin(request)) {
      return json({ error: { code: 'forbidden', message: 'طلب غير مسموح.' } }, 403);
    }

    const headers: Record<string, string> = { Accept: 'application/json', 'Accept-Language': 'ar' };
    for (const name of FORWARDED_REQUEST_HEADERS) {
      const value = request.headers.get(name);
      if (value) headers[name] = value;
    }
    const token = readCookie(request, config.cookie);
    if (token) headers.Authorization = `Bearer ${token}`;

    const search = new URL(request.url).search;
    const upstream = await fetch(`${API_URL}/${target}${search}`, {
      method: request.method,
      headers,
      body: request.method === 'GET' || request.method === 'HEAD' ? undefined : await request.arrayBuffer(),
      redirect: 'manual',
      cache: 'no-store',
    });

    const out = new Headers({ 'Cache-Control': 'no-store' });
    for (const name of FORWARDED_RESPONSE_HEADERS) {
      const value = upstream.headers.get(name);
      if (value) out.set(name, value);
    }
    // An expired or revoked token ends the dashboard session too.
    if (upstream.status === 401) out.append('Set-Cookie', setCookie(config.cookie, '', 0));

    return new Response(upstream.status === 204 ? null : upstream.body, { status: upstream.status, headers: out });
  }

  return { GET: handler, POST: handler, PUT: handler, PATCH: handler, DELETE: handler };
}
