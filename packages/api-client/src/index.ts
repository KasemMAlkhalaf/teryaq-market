import type {
  AdminOrder,
  AdminUser,
  ApiErrorBody,
  ApiErrorCode,
  ApiSuccess,
  AuditLogEntry,
  Brand,
  Cart,
  Category,
  CategoryPage,
  CodeSent,
  Comparison,
  AdminQueues,
  MarketplaceReport,
  ReportPeriod,
  StoreReport,
  Address,
  AddressInput,
  CheckoutPreview,
  Coupon,
  Order,
  OrderStatus,
  OrderSummary,
  PaymentStatus,
  PlaceOrderInput,
  SellerOrderStatus,
  StoreOrder,
  HomePage,
  SearchMeta,
  SearchParams,
  Suggestions,
  OfferInput,
  Product,
  ProductAttribute,
  ProductInput,
  ProductStatus,
  ProductSummary,
  SellerOffer,
  VariantInput,
  DocumentStatus,
  DocumentType,
  Health,
  LoginInput,
  PageMeta,
  RegisterInput,
  ResetPasswordInput,
  RoleName,
  Seller,
  SellerApplicationInput,
  SellerDocument,
  SellerStatus,
  Session,
  Store,
  StoreInput,
  StoreMember,
  StoreMemberInput,
  StoreStatus,
  User,
} from '@teryaq/shared-types';

/** A failed API call, carrying the backend's code, message and details. */
export class ApiError extends Error {
  readonly status: number;
  readonly code: ApiErrorCode;
  readonly details?: Record<string, unknown>;

  constructor(status: number, code: ApiErrorCode, message: string, details?: Record<string, unknown>) {
    super(message);
    this.name = 'ApiError';
    this.status = status;
    this.code = code;
    this.details = details;
  }

  /** First message for a form field (or a detail value such as retry_after). */
  field(name: string): string | undefined {
    const value = this.details?.[name];
    if (Array.isArray(value)) return value.length ? String(value[0]) : undefined;
    return value === undefined || value === null ? undefined : String(value);
  }
}

export interface ApiClientOptions {
  /** e.g. http://127.0.0.1:8100/api/v1 */
  baseUrl: string;
  /** Returns the current bearer token (web: memory/cookie). */
  getToken?: () => string | null | undefined | Promise<string | null | undefined>;
  /** Sent as Accept-Language so validation messages match the UI. */
  locale?: 'ar' | 'en';
  fetch?: typeof fetch;
}

type Method = 'GET' | 'POST' | 'PUT' | 'PATCH' | 'DELETE';

export interface Page<T> {
  data: T[];
  meta: PageMeta;
}

type QueryValue = string | number | boolean | null | undefined;
type Query = Record<string, QueryValue | readonly (string | number)[]>;

/** Arrays become `key[]=a&key[]=b` (what Laravel reads as a list); true becomes 1. */
function withQuery(path: string, query?: object): string {
  const params = new URLSearchParams();
  for (const [key, value] of Object.entries((query ?? {}) as Query)) {
    if (Array.isArray(value)) {
      for (const item of value) params.append(`${key}[]`, String(item));
    } else if (value === true) {
      params.set(key, '1');
    } else if (value !== undefined && value !== null && value !== '' && value !== false) {
      params.set(key, String(value));
    }
  }
  const qs = params.toString();
  return qs ? `${path}?${qs}` : path;
}

export function createApiClient(options: ApiClientOptions) {
  const doFetch = options.fetch ?? globalThis.fetch.bind(globalThis);
  const base = options.baseUrl.replace(/\/+$/, '');

  /** The raw call: JSON (or multipart for FormData) in, the Response out; errors become ApiError. */
  async function send(method: Method, path: string, body?: unknown, extraHeaders: Record<string, string> = {}): Promise<Response> {
    const headers: Record<string, string> = {
      Accept: 'application/json',
      'Accept-Language': options.locale ?? 'ar',
    };
    const isForm = typeof FormData !== 'undefined' && body instanceof FormData;
    if (body !== undefined && !isForm) headers['Content-Type'] = 'application/json';
    const token = await options.getToken?.();
    if (token) headers.Authorization = `Bearer ${token}`;
    Object.assign(headers, extraHeaders);

    let response: Response;
    try {
      response = await doFetch(`${base}/${path.replace(/^\/+/, '')}`, {
        method,
        headers,
        body: body === undefined ? undefined : isForm ? (body as FormData) : JSON.stringify(body),
      });
    } catch {
      throw new ApiError(0, 'network_error', 'تعذّر الاتصال بالخادم. تحقق من الإنترنت.');
    }

    if (!response.ok) {
      const json = (await response.json().catch(() => null)) as ApiErrorBody | null;
      throw new ApiError(
        response.status,
        json?.error?.code ?? 'http_error',
        json?.error?.message ?? 'تعذّر تنفيذ الطلب.',
        json?.error?.details,
      );
    }
    return response;
  }

  async function request<T>(method: Method, path: string, body?: unknown, extraHeaders?: Record<string, string>): Promise<T> {
    const response = await send(method, path, body, extraHeaders);
    if (response.status === 204) return undefined as T;
    return (await response.json()) as T;
  }

  const data = async <T>(method: Method, path: string, body?: unknown) =>
    (await request<ApiSuccess<T>>(method, path, body)).data;

  const page = <T>(path: string, query?: Query) => request<Page<T>>('GET', withQuery(path, query));

  const upload = (fields: Record<string, string>, fileField: string, file: Blob, fileName?: string) => {
    const form = new FormData();
    for (const [k, v] of Object.entries(fields)) form.set(k, v);
    form.set(fileField, file, fileName);
    return form;
  };

  return {
    request,
    /** Health is served with 503 when degraded, but still has a body. */
    health: async (): Promise<Health> => {
      try {
        return await data<Health>('GET', 'health');
      } catch (e) {
        if (e instanceof ApiError && e.status === 503) {
          const res = await doFetch(`${base}/health`, { headers: { Accept: 'application/json' } });
          return ((await res.json()) as ApiSuccess<Health>).data;
        }
        throw e;
      }
    },

    auth: {
      register: (input: RegisterInput) => data<Session>('POST', 'auth/register', input),
      login: (input: LoginInput) => data<Session>('POST', 'auth/login', input),
      me: () => data<User>('GET', 'auth/me'),
      updateProfile: (input: { name?: string; email?: string | null; locale?: 'ar' | 'en' }) =>
        data<User>('PATCH', 'auth/me', input),
      logout: () => request<void>('POST', 'auth/logout'),
      logoutAll: () => request<void>('POST', 'auth/logout-all'),
      sendPhoneCode: () => request<CodeSent>('POST', 'auth/phone/send-code'),
      verifyPhone: (code: string) => data<User>('POST', 'auth/phone/verify', { code }),
      /** Same answer whether or not the number has an account. */
      forgotPassword: (phone: string) => request<CodeSent>('POST', 'auth/password/forgot', { phone }),
      resetPassword: (input: ResetPasswordInput) => data<Session>('POST', 'auth/password/reset', input),
      changePassword: (current_password: string, password: string) =>
        data<{ message: string }>('POST', 'auth/password/change', { current_password, password }),
    },

    /** The signed-in user's own application and stores (seller dashboard). */
    seller: {
      application: () => data<Seller | null>('GET', 'seller/application'),
      submitApplication: (input: SellerApplicationInput) => data<Seller>('PUT', 'seller/application', input),
      uploadDocument: (type: DocumentType, file: Blob, fileName?: string) =>
        data<SellerDocument>('POST', 'seller/application/documents', upload({ type }, 'file', file, fileName)),
      deleteDocument: (id: number) => request<void>('DELETE', `seller/application/documents/${id}`),

      stores: () => data<Store[]>('GET', 'seller/stores'),
      createStore: (input: StoreInput) => data<Store>('POST', 'seller/stores', input),
      store: (id: number) => data<Store>('GET', `seller/stores/${id}`),
      updateStore: (id: number, input: Partial<StoreInput>) => data<Store>('PATCH', `seller/stores/${id}`, input),
      setStoreStatus: (id: number, status: 'active' | 'inactive') =>
        data<Store>('POST', `seller/stores/${id}/status`, { status }),
      uploadStoreImage: (id: number, kind: 'logo' | 'banner', image: Blob, fileName?: string) =>
        data<Store>('POST', `seller/stores/${id}/${kind}`, upload({}, 'image', image, fileName)),

      members: (storeId: number) => data<StoreMember[]>('GET', `seller/stores/${storeId}/members`),
      addMember: (storeId: number, input: StoreMemberInput & { phone: string }) =>
        data<StoreMember>('POST', `seller/stores/${storeId}/members`, input),
      updateMember: (storeId: number, userId: number, input: StoreMemberInput) =>
        data<StoreMember>('PATCH', `seller/stores/${storeId}/members/${userId}`, input),
      removeMember: (storeId: number, userId: number) =>
        request<void>('DELETE', `seller/stores/${storeId}/members/${userId}`),

      /** The seller's own catalog entries, any status. */
      products: (storeId: number, query?: { status?: ProductStatus; search?: string; page?: number; per_page?: number }) =>
        page<ProductSummary>(`seller/stores/${storeId}/products`, query),
      product: (storeId: number, id: number) => data<Product>('GET', `seller/stores/${storeId}/products/${id}`),
      createProduct: (storeId: number, input: ProductInput & { variants: VariantInput[] }) =>
        data<Product>('POST', `seller/stores/${storeId}/products`, input),
      /** Editing a published product sends it back to draft (review again). */
      updateProduct: (storeId: number, id: number, input: Partial<Omit<ProductInput, 'variants'>>) =>
        data<Product>('PATCH', `seller/stores/${storeId}/products/${id}`, input),
      addVariant: (storeId: number, id: number, input: VariantInput) =>
        data<Product>('POST', `seller/stores/${storeId}/products/${id}/variants`, input),
      updateVariant: (storeId: number, id: number, variantId: number, input: VariantInput & { is_default?: boolean; is_active?: boolean }) =>
        data<Product>('PATCH', `seller/stores/${storeId}/products/${id}/variants/${variantId}`, input),
      deleteVariant: (storeId: number, id: number, variantId: number) =>
        data<Product>('DELETE', `seller/stores/${storeId}/products/${id}/variants/${variantId}`),
      addImage: (storeId: number, id: number, image: Blob, fileName?: string, variantId?: number) =>
        data<Product>('POST', `seller/stores/${storeId}/products/${id}/images`,
          upload(variantId ? { product_variant_id: String(variantId) } : {}, 'image', image, fileName)),
      deleteImage: (storeId: number, id: number, imageId: number) =>
        data<Product>('DELETE', `seller/stores/${storeId}/products/${id}/images/${imageId}`),
      reorderImages: (storeId: number, id: number, ids: number[]) =>
        data<Product>('PUT', `seller/stores/${storeId}/products/${id}/images/order`, { ids }),
      submitProduct: (storeId: number, id: number) => data<Product>('POST', `seller/stores/${storeId}/products/${id}/submit`),
      withdrawProduct: (storeId: number, id: number) => data<Product>('POST', `seller/stores/${storeId}/products/${id}/withdraw`),
      archiveProduct: (storeId: number, id: number) => data<Product>('POST', `seller/stores/${storeId}/products/${id}/archive`),
      /** Published products to put an offer on (name, SKU or barcode). */
      catalogSearch: (storeId: number, q: string) => data<Product[]>('GET', withQuery(`seller/stores/${storeId}/catalog-search`, { q })),

      offers: (storeId: number, query?: { status?: 'active' | 'paused' | 'blocked'; low_stock?: 0 | 1; page?: number; per_page?: number }) =>
        page<SellerOffer>(`seller/stores/${storeId}/offers`, query),
      createOffer: (storeId: number, input: OfferInput & { product_variant_id: number; price_minor: number }) =>
        data<SellerOffer>('POST', `seller/stores/${storeId}/offers`, input),
      updateOffer: (storeId: number, offerId: number, input: Omit<OfferInput, 'product_variant_id' | 'quantity' | 'low_stock_threshold'>) =>
        data<SellerOffer>('PATCH', `seller/stores/${storeId}/offers/${offerId}`, input),
      setOfferStatus: (storeId: number, offerId: number, status: 'active' | 'paused') =>
        data<SellerOffer>('POST', `seller/stores/${storeId}/offers/${offerId}/status`, { status }),
      setStock: (storeId: number, offerId: number, quantity: number, low_stock_threshold?: number) =>
        data<SellerOffer>('PUT', `seller/stores/${storeId}/offers/${offerId}/stock`, { quantity, low_stock_threshold }),
      deleteOffer: (storeId: number, offerId: number) => request<void>('DELETE', `seller/stores/${storeId}/offers/${offerId}`),
    },

    /** What customers browse; no sign-in needed. */
    catalog: {
      categories: () => data<Category[]>('GET', 'catalog/categories'),
      category: (slug: string) => data<CategoryPage>('GET', `catalog/categories/${encodeURIComponent(slug)}`),
      brands: () => data<Brand[]>('GET', 'catalog/brands'),
      products: (query?: { category?: string; brand?: string; page?: number; per_page?: number }) =>
        page<ProductSummary>('catalog/products', query),
      /** Product page, plus is_favorite for a signed-in customer. */
      product: (slug: string) => data<Product & { is_favorite: boolean }>('GET', `catalog/products/${encodeURIComponent(slug)}`),
      similar: (slug: string) => data<ProductSummary[]>('GET', `catalog/products/${encodeURIComponent(slug)}/similar`),
      home: () => data<HomePage>('GET', 'catalog/home'),
      search: (params: SearchParams = {}) =>
        request<{ data: ProductSummary[]; meta: SearchMeta }>('GET', withQuery('catalog/search', params)),
      autocomplete: (q: string) => data<Suggestions>('GET', withQuery('catalog/autocomplete', { q })),
      popularSearches: () => data<string[]>('GET', 'catalog/popular-searches'),
      /** 2 to 4 product slugs. */
      compare: (slugs: string[]) => data<Comparison>('GET', withQuery('catalog/compare', { products: slugs.join(',') })),
    },

    /** The signed-in customer's favorites and cart. */
    me: {
      favorites: (query?: { page?: number; per_page?: number }) => page<ProductSummary>('me/favorites', query),
      favoriteIds: () => data<number[]>('GET', 'me/favorites/ids'),
      addFavorite: (productId: number) => data<{ product_id: number; is_favorite: boolean }>('PUT', `me/favorites/${productId}`),
      removeFavorite: (productId: number) => data<{ product_id: number; is_favorite: boolean }>('DELETE', `me/favorites/${productId}`),
    },
    cart: {
      get: () => data<Cart>('GET', 'cart'),
      add: (offerId: number, quantity = 1) => data<Cart>('POST', 'cart/items', { offer_id: offerId, quantity }),
      setQuantity: (itemId: number, quantity: number) => data<Cart>('PATCH', `cart/items/${itemId}`, { quantity }),
      remove: (itemId: number) => data<Cart>('DELETE', `cart/items/${itemId}`),
      clear: () => data<Cart>('DELETE', 'cart'),
    },

    addresses: {
      list: () => data<Address[]>('GET', 'me/addresses'),
      create: (input: AddressInput) => data<Address>('POST', 'me/addresses', input),
      update: (id: number, input: Partial<AddressInput>) => data<Address>('PATCH', `me/addresses/${id}`, input),
      remove: (id: number) => request<void>('DELETE', `me/addresses/${id}`),
    },

    checkout: {
      preview: (query?: { address_id?: number; coupon_code?: string }) => data<CheckoutPreview>('GET', withQuery('checkout', query)),
      /**
       * Places the order. Reuse the same [idempotencyKey] when retrying the
       * same attempt: the server then returns the existing order (meta.created false).
       */
      place: (input: PlaceOrderInput, idempotencyKey: string) =>
        request<{ data: Order; meta: { created: boolean } }>('POST', 'checkout', input, { 'Idempotency-Key': idempotencyKey }),
    },

    orders: {
      list: (query?: { page?: number; per_page?: number }) => page<OrderSummary>('orders', query),
      get: (number: string) => data<Order>('GET', `orders/${encodeURIComponent(number)}`),
      cancel: (number: string, reason?: string) => data<Order>('POST', `orders/${encodeURIComponent(number)}/cancel`, { reason }),
      confirmReceipt: (number: string) => data<Order>('POST', `orders/${encodeURIComponent(number)}/confirm-receipt`),
    },

    reports: {
      /** One store; money detail only for finance.view (the owner). */
      store: (storeId: number, period: ReportPeriod = '30d') => data<StoreReport>('GET', withQuery(`seller/stores/${storeId}/reports`, { period })),
      marketplace: (period: ReportPeriod = '30d') => data<MarketplaceReport>('GET', withQuery('admin/reports', { period })),
      queues: () => data<AdminQueues>('GET', 'admin/queues'),
    },

    /** A store's orders (ability orders.process). */
    storeOrders: {
      list: (storeId: number, query?: { status?: SellerOrderStatus; page?: number; per_page?: number }) =>
        request<{ data: StoreOrder[]; meta: PageMeta & { counts: Record<string, number> } }>('GET', withQuery(`seller/stores/${storeId}/orders`, query)),
      get: (storeId: number, id: number) => data<StoreOrder>('GET', `seller/stores/${storeId}/orders/${id}`),
      setStatus: (storeId: number, id: number, status: 'confirmed' | 'processing' | 'shipped' | 'delivered', note?: string) =>
        data<StoreOrder>('POST', `seller/stores/${storeId}/orders/${id}/status`, { status, note }),
      cancel: (storeId: number, id: number, reason: string) => data<StoreOrder>('POST', `seller/stores/${storeId}/orders/${id}/cancel`, { reason }),
      cancelItem: (storeId: number, id: number, itemId: number, quantity: number, reason: string) =>
        data<StoreOrder>('POST', `seller/stores/${storeId}/orders/${id}/items/${itemId}/cancel`, { quantity, reason }),
    },

    /** Marketplace staff. Every call is permission-checked on the server. */
    admin: {
      users: (query?: { search?: string; role?: RoleName; status?: 'active' | 'suspended'; page?: number; per_page?: number }) =>
        page<AdminUser>('admin/users', query),
      user: (id: number) => data<AdminUser>('GET', `admin/users/${id}`),
      suspendUser: (id: number, reason: string) => data<AdminUser>('POST', `admin/users/${id}/suspend`, { reason }),
      unsuspendUser: (id: number) => data<AdminUser>('POST', `admin/users/${id}/unsuspend`),
      grantRole: (id: number, role: RoleName) => data<AdminUser>('POST', `admin/users/${id}/roles`, { role }),
      revokeRole: (id: number, role: RoleName) => data<AdminUser>('DELETE', `admin/users/${id}/roles/${role}`),

      sellers: (query?: { status?: SellerStatus; search?: string; page?: number; per_page?: number }) =>
        page<Seller>('admin/sellers', query),
      seller: (id: number) => data<Seller>('GET', `admin/sellers/${id}`),
      approveSeller: (id: number, commission_rate_bp?: number | null) =>
        data<Seller>('POST', `admin/sellers/${id}/approve`, { commission_rate_bp }),
      rejectSeller: (id: number, reason: string) => data<Seller>('POST', `admin/sellers/${id}/reject`, { reason }),
      suspendSeller: (id: number, reason: string) => data<Seller>('POST', `admin/sellers/${id}/suspend`, { reason }),
      reinstateSeller: (id: number) => data<Seller>('POST', `admin/sellers/${id}/reinstate`),
      setCommission: (id: number, commission_rate_bp: number | null) =>
        data<Seller>('PATCH', `admin/sellers/${id}/commission`, { commission_rate_bp }),
      reviewDocument: (sellerId: number, documentId: number, status: Exclude<DocumentStatus, 'pending'>, note?: string) =>
        data<SellerDocument>('POST', `admin/sellers/${sellerId}/documents/${documentId}/review`, { status, note }),
      /** The private file as a Blob (never a public URL). Each download is audited. */
      documentFile: async (sellerId: number, documentId: number) =>
        (await send('GET', `admin/sellers/${sellerId}/documents/${documentId}/file`)).blob(),

      stores: (query?: { status?: StoreStatus; seller_id?: number; search?: string; page?: number; per_page?: number }) =>
        page<Store>('admin/stores', query),
      suspendStore: (id: number, reason: string) => data<Store>('POST', `admin/stores/${id}/suspend`, { reason }),
      reinstateStore: (id: number) => data<Store>('POST', `admin/stores/${id}/reinstate`),

      auditLogs: (query?: { action?: string; actor_id?: number; subject_type?: string; subject_id?: number; from?: string; to?: string; page?: number; per_page?: number }) =>
        page<AuditLogEntry>('admin/audit-logs', query),

      // Catalog (catalog.manage)
      categories: () => data<Category[]>('GET', 'admin/categories'),
      createCategory: (input: { name_ar: string; name_en: string; parent_id?: number | null; slug?: string; icon?: string | null; sort_order?: number; is_active?: boolean }) =>
        data<Category>('POST', 'admin/categories', input),
      updateCategory: (id: number, input: Partial<{ name_ar: string; name_en: string; parent_id: number | null; icon: string | null; sort_order: number; is_active: boolean }>) =>
        data<Category>('PATCH', `admin/categories/${id}`, input),
      deleteCategory: (id: number) => request<void>('DELETE', `admin/categories/${id}`),
      categoryAttributes: (categoryId: number) => data<ProductAttribute[]>('GET', `admin/categories/${categoryId}/attributes`),
      createAttribute: (categoryId: number, input: Omit<ProductAttribute, 'id' | 'category_id'>) =>
        data<ProductAttribute>('POST', `admin/categories/${categoryId}/attributes`, input),
      updateAttribute: (id: number, input: Partial<Omit<ProductAttribute, 'id' | 'category_id' | 'code' | 'type'>>) =>
        data<ProductAttribute>('PATCH', `admin/attributes/${id}`, input),
      deleteAttribute: (id: number) => request<void>('DELETE', `admin/attributes/${id}`),
      brands: () => data<Brand[]>('GET', 'admin/brands'),
      createBrand: (input: { name_ar: string; name_en: string; slug?: string; sort_order?: number; is_active?: boolean }) =>
        data<Brand>('POST', 'admin/brands', input),
      updateBrand: (id: number, input: Partial<{ name_ar: string; name_en: string; sort_order: number; is_active: boolean }>) =>
        data<Brand>('PATCH', `admin/brands/${id}`, input),
      deleteBrand: (id: number) => request<void>('DELETE', `admin/brands/${id}`),

      // Moderation (products.moderate)
      products: (query?: { status?: ProductStatus; seller_id?: number; category_id?: number; search?: string; page?: number; per_page?: number }) =>
        page<ProductSummary>('admin/products', query),
      product: (id: number) => data<Product>('GET', `admin/products/${id}`),
      approveProduct: (id: number) => data<Product>('POST', `admin/products/${id}/approve`),
      rejectProduct: (id: number, reason: string) => data<Product>('POST', `admin/products/${id}/reject`, { reason }),
      takeDownProduct: (id: number, reason: string) => data<Product>('POST', `admin/products/${id}/take-down`, { reason }),
      blockOffer: (id: number, reason: string) => data<SellerOffer>('POST', `admin/offers/${id}/block`, { reason }),
      unblockOffer: (id: number) => data<SellerOffer>('POST', `admin/offers/${id}/unblock`),

      // Orders (orders.view_all, orders.manage) and coupons (promotions.manage)
      orders: (query?: { status?: OrderStatus; search?: string; store_id?: number; page?: number; per_page?: number }) =>
        page<OrderSummary & { customer: { id: number; name: string; phone: string }; payment_status: PaymentStatus }>('admin/orders', query),
      order: (number: string) => data<AdminOrder>('GET', `admin/orders/${encodeURIComponent(number)}`),
      setSellerOrderStatus: (sellerOrderId: number, status: SellerOrderStatus, note?: string) =>
        data<AdminOrder>('POST', `admin/seller-orders/${sellerOrderId}/status`, { status, note }),
      coupons: () => data<Coupon[]>('GET', 'admin/coupons'),
      createCoupon: (input: Omit<Coupon, 'id' | 'used_count'>) => data<Coupon>('POST', 'admin/coupons', input),
      updateCoupon: (id: number, input: Partial<Omit<Coupon, 'id' | 'used_count'>>) => data<Coupon>('PATCH', `admin/coupons/${id}`, input),
    },
  };
}

export type ApiClient = ReturnType<typeof createApiClient>;
