import { strict as assert } from 'node:assert';
import { test } from 'node:test';

import { ApiError, createApiClient } from './index.ts';

function fakeFetch(status: number, body: unknown, seen?: { url?: string; init?: RequestInit }) {
  return (async (url: string, init?: RequestInit) => {
    if (seen) Object.assign(seen, { url, init });
    return new Response(body === null ? null : JSON.stringify(body), { status });
  }) as unknown as typeof fetch;
}

test('sends the bearer token and unwraps data', async () => {
  const seen: { url?: string; init?: RequestInit } = {};
  const api = createApiClient({
    baseUrl: 'http://api.test/api/v1/',
    getToken: () => 'abc',
    fetch: fakeFetch(200, { data: { id: 1, name: 'سارة' } }, seen),
  });

  const me = await api.auth.me();

  assert.equal(me.name, 'سارة');
  assert.equal(seen.url, 'http://api.test/api/v1/auth/me');
  assert.equal((seen.init?.headers as Record<string, string>).Authorization, 'Bearer abc');
});

test('turns the error shape into ApiError with field messages', async () => {
  const api = createApiClient({
    baseUrl: 'http://api.test/api/v1',
    fetch: fakeFetch(422, {
      error: { code: 'validation_failed', message: 'البيانات المدخلة غير صحيحة.', details: { phone: ['هذا الرقم مسجّل مسبقاً.'] } },
    }),
  });

  await assert.rejects(api.auth.register({ name: 'x', phone: '0933', password: 'p' }), (e: unknown) => {
    assert.ok(e instanceof ApiError);
    assert.equal(e.status, 422);
    assert.equal(e.code, 'validation_failed');
    assert.equal(e.field('phone'), 'هذا الرقم مسجّل مسبقاً.');
    return true;
  });
});

test('network failures become a friendly ApiError', async () => {
  const api = createApiClient({
    baseUrl: 'http://api.test',
    fetch: (async () => {
      throw new TypeError('fetch failed');
    }) as unknown as typeof fetch,
  });

  await assert.rejects(api.health(), (e: unknown) => e instanceof ApiError && e.code === 'network_error');
});

test('logout handles 204 No Content', async () => {
  const api = createApiClient({ baseUrl: 'http://api.test', fetch: fakeFetch(204, null) });
  assert.equal(await api.auth.logout(), undefined);
});

test('non-list error details (retry_after) are readable through field()', async () => {
  const api = createApiClient({
    baseUrl: 'http://api.test/api/v1',
    fetch: fakeFetch(429, { error: { code: 'code_cooldown', message: 'انتظر', details: { retry_after: 42 } } }),
  });

  await assert.rejects(api.auth.sendPhoneCode(), (e: unknown) => {
    assert.ok(e instanceof ApiError);
    assert.equal(e.code, 'code_cooldown');
    assert.equal(e.field('retry_after'), '42');
    return true;
  });
});

test('list endpoints build the query string and keep the page meta', async () => {
  const seen: { url?: string; init?: RequestInit } = {};
  const api = createApiClient({
    baseUrl: 'http://api.test/api/v1',
    fetch: fakeFetch(200, { data: [{ id: 7 }], meta: { page: 1, per_page: 25, total: 1, last_page: 1 } }, seen),
  });

  const result = await api.admin.sellers({ status: 'pending', search: 'شركة', page: undefined });

  assert.equal(seen.url, 'http://api.test/api/v1/admin/sellers?status=pending&search=%D8%B4%D8%B1%D9%83%D8%A9');
  assert.equal(result.meta.total, 1);
  assert.equal(result.data[0]?.id, 7);
});

test('document uploads are multipart, not JSON', async () => {
  const seen: { url?: string; init?: RequestInit } = {};
  const api = createApiClient({
    baseUrl: 'http://api.test/api/v1',
    fetch: fakeFetch(201, { data: { id: 1, type: 'id_card' } }, seen),
  });

  await api.seller.uploadDocument('id_card', new Blob(['%PDF-1.4'], { type: 'application/pdf' }), 'id.pdf');

  assert.ok(seen.init?.body instanceof FormData);
  assert.equal((seen.init?.body as FormData).get('type'), 'id_card');
  assert.equal((seen.init?.headers as Record<string, string>)['Content-Type'], undefined, 'the browser sets the multipart boundary');
});

test('search sends lists as key[] and booleans as 1', async () => {
  const seen: { url?: string; init?: RequestInit } = {};
  const api = createApiClient({
    baseUrl: 'http://api.test/api/v1',
    fetch: fakeFetch(200, { data: [], meta: { page: 1, per_page: 20, total: 0, last_page: 1, engine: 'meilisearch', facets: {} } }, seen),
  });

  await api.catalog.search({ q: 'نوفا', brands: ['nova', 'sham-tech'], in_stock: true, sort: 'price_asc' });

  const url = new URL(seen.url!);
  assert.deepEqual(url.searchParams.getAll('brands[]'), ['nova', 'sham-tech']);
  assert.equal(url.searchParams.get('in_stock'), '1');
  assert.equal(url.searchParams.get('q'), 'نوفا');
});

test('placing an order sends the idempotency key header', async () => {
  const seen: { url?: string; init?: RequestInit } = {};
  const api = createApiClient({
    baseUrl: 'http://api.test/api/v1',
    getToken: () => 't',
    fetch: fakeFetch(201, { data: { number: 'TM-261116-ABCDEF' }, meta: { created: true } }, seen),
  });

  const result = await api.checkout.place({ address_id: 1, payment_method: 'cod', expected_total_minor: 100 }, 'key-12345678');

  assert.equal(result.meta.created, true);
  assert.equal((seen.init?.headers as Record<string, string>)['Idempotency-Key'], 'key-12345678');
  assert.equal(seen.url, 'http://api.test/api/v1/checkout');
});
