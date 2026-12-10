import { strict as assert } from 'node:assert';
import { afterEach, test } from 'node:test';

import { createProxyHandler, createSessionHandlers } from './server.ts';

const realFetch = globalThis.fetch;
afterEach(() => {
  globalThis.fetch = realFetch;
});

function stubApi(respond: (url: string, init?: RequestInit) => Response) {
  const calls: { url: string; init?: RequestInit }[] = [];
  globalThis.fetch = (async (url: string, init?: RequestInit) => {
    calls.push({ url, init });
    return respond(url, init);
  }) as typeof fetch;
  return calls;
}

const params = (...path: string[]) => ({ params: Promise.resolve({ path }) });

test('sign-in keeps the token in an httpOnly, strict cookie, never in the body', async () => {
  stubApi(() => Response.json({ data: { user: { id: 1, name: 'مدير', phone: '+963999000001', roles: ['admin'] }, token: 'secret-token', expires_in_minutes: 60 } }));
  const { POST } = createSessionHandlers({ cookie: 'tm_admin', allowedRoles: ['admin'] });

  const res = await POST(new Request('http://localhost:3002/api/session', {
    method: 'POST',
    headers: { origin: 'http://localhost:3002', host: 'localhost:3002', 'content-type': 'application/json' },
    body: JSON.stringify({ phone: '0999000001', password: 'x' }),
  }));

  assert.equal(res.status, 200);
  const cookie = res.headers.get('set-cookie') ?? '';
  assert.match(cookie, /^tm_admin=secret-token;/);
  assert.match(cookie, /HttpOnly/);
  assert.match(cookie, /SameSite=Strict/);
  assert.match(cookie, /Max-Age=3600/);
  assert.doesNotMatch(await res.text(), /secret-token/);
});

test('accounts without the right role are refused and their token revoked', async () => {
  const calls = stubApi((url) => url.endsWith('/auth/login')
    ? Response.json({ data: { user: { id: 2, name: 'زبون', phone: '+963933', roles: ['customer'] }, token: 't', expires_in_minutes: 60 } })
    : new Response(null, { status: 204 }));
  const { POST } = createSessionHandlers({ cookie: 'tm_admin', allowedRoles: ['admin', 'support'] });

  const res = await POST(new Request('http://localhost:3002/api/session', {
    method: 'POST',
    headers: { origin: 'http://localhost:3002', host: 'localhost:3002' },
    body: '{}',
  }));

  assert.equal(res.status, 403);
  assert.equal(res.headers.get('set-cookie'), null);
  assert.ok(calls.some((c) => c.url.endsWith('/auth/logout')));
});

test('the proxy adds the token, keeps to its prefixes and refuses cross-site writes', async () => {
  const calls = stubApi(() => Response.json({ data: [] }));
  const { GET, POST } = createProxyHandler({ cookie: 'tm_seller', allow: ['seller/', 'catalog/'] });
  const cookie = { cookie: 'tm_seller=tok-1' };

  const ok = await GET(new Request('http://localhost:3001/api/proxy/seller/stores?x=1', { headers: cookie }), params('seller', 'stores'));
  assert.equal(ok.status, 200);
  assert.equal(calls[0]?.url.endsWith('/seller/stores?x=1'), true);
  assert.equal((calls[0]?.init?.headers as Record<string, string>).Authorization, 'Bearer tok-1');

  const outside = await GET(new Request('http://localhost:3001/api/proxy/admin/users', { headers: cookie }), params('admin', 'users'));
  assert.equal(outside.status, 404);

  const crossSite = await POST(new Request('http://localhost:3001/api/proxy/seller/stores', {
    method: 'POST',
    headers: { ...cookie, origin: 'https://evil.example', host: 'localhost:3001' },
    body: '{}',
  }), params('seller', 'stores'));
  assert.equal(crossSite.status, 403);
  assert.equal(calls.length, 1, 'nothing forwarded for refused calls');
});

test('a 401 from the API clears the dashboard cookie', async () => {
  stubApi(() => Response.json({ error: { code: 'unauthenticated' } }, { status: 401 }));
  const { GET } = createProxyHandler({ cookie: 'tm_seller', allow: ['seller/'] });

  const res = await GET(new Request('http://localhost:3001/api/proxy/seller/stores', { headers: { cookie: 'tm_seller=old' } }), params('seller', 'stores'));

  assert.equal(res.status, 401);
  assert.match(res.headers.get('set-cookie') ?? '', /tm_seller=; .*Max-Age=0/);
});
