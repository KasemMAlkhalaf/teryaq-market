/**
 * The /api/v1 response contract (backend: App\Shared\Http\ApiResponse and
 * ApiExceptionRenderer). Keep in step with docs/api/openapi.yaml.
 */

export interface ApiSuccess<T, M = undefined> {
  data: T;
  meta?: M;
}

export interface PageMeta {
  page: number;
  per_page: number;
  total: number;
  last_page: number;
}

/** Stable, machine-readable error codes. Messages are Arabic and user-safe. */
export type ApiErrorCode =
  | 'validation_failed'
  | 'unauthenticated'
  | 'forbidden'
  | 'not_found'
  | 'too_many_requests'
  | 'invalid_credentials'
  | 'account_suspended'
  | 'phone_not_verified'
  | 'phone_already_verified'
  | 'code_invalid'
  | 'code_locked'
  | 'code_cooldown'
  | 'code_limit'
  | 'invalid_transition'
  | 'documents_required'
  | 'application_closed'
  | 'seller_not_approved'
  | 'store_suspended'
  | 'store_limit'
  | 'user_not_found'
  | 'already_member'
  | 'cannot_change_owner'
  | 'cannot_target_self'
  | 'role_not_assignable'
  | 'server_error'
  | 'http_error'
  | (string & {});

export interface ApiErrorBody {
  error: {
    code: ApiErrorCode;
    message: string;
    /**
     * Field name -> messages for validation errors; other errors may carry
     * values (e.g. code_cooldown: {retry_after: 42}).
     */
    details?: Record<string, string[] | string | number>;
  };
}

export type ServiceStatus = 'up' | 'down';

export interface Health {
  status: 'ok' | 'degraded';
  service: string;
  version: string;
  time: string;
  checks: Record<'database' | 'redis' | 'search' | 'storage', { status: ServiceStatus; ms: number }>;
}

export type RoleName = 'customer' | 'seller' | 'support' | 'admin' | 'super_admin';

export interface User {
  id: number;
  name: string;
  /** E.164, e.g. +963933123456 */
  phone: string;
  phone_verified: boolean;
  email: string | null;
  locale: 'ar' | 'en';
  roles?: RoleName[];
  created_at: string;
}

export interface Session {
  user: User;
  token: string;
  token_type: 'Bearer';
  expires_in_minutes: number | null;
}

export interface RegisterInput {
  name: string;
  phone: string;
  password: string;
  email?: string | null;
  locale?: 'ar' | 'en';
}

export interface LoginInput {
  phone: string;
  password: string;
}

/**
 * Money is always an integer in minor units with its currency
 * (SYP has 2 minor units: 14900000 = 149,000.00 SYP).
 */
export interface Money {
  amount_minor: number;
  currency: string;
}

// ---------------------------------------------------------------- Phase 2

/** POST auth/phone/send-code, auth/password/forgot. */
export interface CodeSent {
  data: { message: string };
  /** Local development without an SMS provider only; never in production. */
  meta?: { dev_code?: string };
}

export interface ResetPasswordInput {
  phone: string;
  code: string;
  password: string;
}

export interface AdminUser extends User {
  status: 'active' | 'suspended';
  suspended_at: string | null;
  suspension_reason: string | null;
  last_login_at: string | null;
}

export type SellerStatus = 'pending' | 'approved' | 'rejected' | 'suspended';
export type SellerType = 'individual' | 'company';
export type DocumentType = 'commercial_register' | 'id_card' | 'tax_certificate' | 'other';
export type DocumentStatus = 'pending' | 'accepted' | 'rejected';

export interface SellerApplicationInput {
  type: SellerType;
  legal_name: string;
  /** Required for companies. */
  commercial_register_no?: string | null;
  tax_number?: string | null;
  contact_phone: string;
  contact_email?: string | null;
  city: string;
  address: string;
}

/** Metadata only: the file itself is never exposed by URL. */
export interface SellerDocument {
  id: number;
  type: DocumentType;
  type_label: string;
  original_name: string;
  mime_type: string;
  size_bytes: number;
  status: DocumentStatus;
  status_label: string;
  review_note: string | null;
  reviewed_at: string | null;
  created_at: string;
}

export interface Seller extends Required<Omit<SellerApplicationInput, 'commercial_register_no' | 'tax_number' | 'contact_email'>> {
  id: number;
  type_label: string;
  commercial_register_no: string | null;
  tax_number: string | null;
  contact_email: string | null;
  status: SellerStatus;
  status_label: string;
  rejection_reason: string | null;
  suspension_reason: string | null;
  /** Effective commission in basis points (800 = 8%). */
  commission_rate_bp: number;
  reviewed_at: string | null;
  created_at: string;
  /** Reviewers only. */
  owner?: { id: number; name: string; phone: string; status: 'active' | 'suspended' };
  documents?: SellerDocument[];
  stores?: Store[];
}

export type StoreStatus = 'inactive' | 'active' | 'suspended';
export type StoreRole = 'owner' | 'manager' | 'staff';
/** Abilities an owner/manager can grant to staff. */
export type StorePermission = 'products.manage' | 'inventory.manage' | 'orders.process' | 'reports.view';

export interface StoreInput {
  name: string;
  city: string;
  description?: string | null;
  phone?: string | null;
  address?: string | null;
  lat?: number | null;
  lng?: number | null;
  return_policy?: string | null;
}

export interface Store {
  id: number;
  seller_id: number;
  name: string;
  slug: string;
  description: string | null;
  phone: string | null;
  city: string;
  address: string | null;
  lat: number | null;
  lng: number | null;
  return_policy: string | null;
  status: StoreStatus;
  status_label: string;
  suspension_reason: string | null;
  logo_url: string | null;
  banner_url: string | null;
  rating_avg: number;
  rating_count: number;
  created_at: string;
  /** Present when the store is read through the caller's membership. */
  my_role?: StoreRole;
  my_role_label?: string;
  my_permissions?: StorePermission[];
}

export interface StoreMember {
  user_id: number;
  name: string;
  phone: string;
  role: StoreRole;
  role_label: string;
  permissions: StorePermission[];
  added_at: string;
}

export interface StoreMemberInput {
  /** POST only. */
  phone?: string;
  role: 'manager' | 'staff';
  permissions?: StorePermission[];
}

export interface AuditLogEntry {
  id: number;
  /** e.g. seller.approved, store.member_added, auth.password_reset */
  action: string;
  actor: { id: number; name: string; phone: string } | null;
  subject_type: string | null;
  subject_id: number | null;
  properties: Record<string, unknown>;
  ip_address: string | null;
  user_agent: string | null;
  created_at: string;
}

// ---------------------------------------------------------------- Phase 3

export interface Category {
  id: number;
  parent_id: number | null;
  slug: string;
  name_ar: string;
  name_en: string;
  /** Material icon name, e.g. "smartphone". */
  icon: string | null;
  image_url: string | null;
  depth: number;
  sort_order: number;
  is_active: boolean;
  /** Present in the public tree (GET catalog/categories). */
  children?: Category[];
}

export interface CategoryPage extends Category {
  breadcrumb: { slug: string; name_ar: string; name_en: string }[];
  attributes: ProductAttribute[];
}

export interface Brand {
  id: number;
  slug: string;
  name_ar: string;
  name_en: string;
  logo_url: string | null;
  sort_order: number;
  is_active: boolean;
}

export type AttributeType = 'text' | 'number' | 'boolean' | 'option';

export interface ProductAttribute {
  id: number;
  category_id: number | null;
  code: string;
  name_ar: string;
  name_en: string;
  type: AttributeType;
  unit: string | null;
  options: string[] | null;
  is_filterable: boolean;
  is_comparable: boolean;
  is_required: boolean;
  /** For comparison: is a bigger number better (RAM) or worse (weight)? */
  better: 'higher' | 'lower' | null;
  sort_order: number;
}

export type ProductStatus = 'draft' | 'pending_review' | 'active' | 'rejected' | 'archived';
export type OfferStatus = 'active' | 'paused' | 'blocked';
export type OfferCondition = 'new' | 'used' | 'refurbished';

/** An offer as customers see it: no exact stock, only availability. */
export interface PublicOffer {
  id: number;
  variant_id: number;
  store: { id: number; slug: string; name: string; city: string; logo_url: string | null; rating_avg: number; rating_count: number };
  price_minor: number;
  compare_at_price_minor: number | null;
  discount_percent: number | null;
  currency: string;
  condition: OfferCondition;
  condition_label: string;
  warranty_months: number | null;
  warranty_note: string | null;
  handling_days: number;
  in_stock: boolean;
  /** Units left when 5 or fewer, else null. */
  few_left: number | null;
}

export interface ProductVariant {
  id: number;
  sku: string;
  title_ar: string | null;
  title_en: string | null;
  /** {"storage": "128GB", "color": "أسود"}, in the order the seller gave. */
  options: Record<string, string>;
  barcode: string | null;
  weight_grams: number | null;
  is_default: boolean;
  is_active: boolean;
  /** Public product page only: offers cheapest first. */
  offers: PublicOffer[] | null;
}

export interface ProductSpec {
  code: string;
  name_ar: string;
  name_en: string;
  type: AttributeType;
  unit: string | null;
  value: string | number | boolean;
  is_comparable: boolean;
  better: 'higher' | 'lower' | null;
}

export interface Product {
  id: number;
  slug: string;
  name_ar: string;
  name_en: string | null;
  description_ar: string | null;
  description_en: string | null;
  status: ProductStatus;
  status_label: string;
  category: { id: number; slug: string; name_ar: string; name_en: string; breadcrumb: { slug: string; name_ar: string; name_en: string }[] };
  brand: { id: number; slug: string; name_ar: string; name_en: string; logo_url: string | null } | null;
  images: { id: number; url: string; width: number | null; height: number | null; variant_id: number | null; alt: string }[];
  option_names: string[];
  variants: ProductVariant[];
  specs: ProductSpec[];
  published_at: string | null;
  /** Seller and admin views only. */
  rejection_reason?: string | null;
  submitted_at?: string | null;
  reviewed_at?: string | null;
  created_by_seller_id?: number | null;
  /** Admin views: the seller who created it. */
  seller?: { id: number; legal_name: string } | null;
}

/** A product card in a list. */
export interface ProductSummary {
  id: number;
  slug: string;
  name_ar: string;
  name_en: string | null;
  status: ProductStatus;
  status_label: string;
  image_url: string | null;
  brand: { slug: string; name_ar: string; name_en: string } | null;
  category_id: number;
  /** Lowest price among offers that can be bought now; null if none. */
  min_price_minor: number | null;
  compare_at_price_minor: number | null;
  currency: string;
  offers_count: number;
  in_stock: boolean;
}

export interface VariantInput {
  sku?: string | null;
  title_ar?: string | null;
  title_en?: string | null;
  options?: Record<string, string>;
  barcode?: string | null;
  weight_grams?: number | null;
}

export interface ProductInput {
  category_id: number;
  brand_id?: number | null;
  name_ar: string;
  name_en?: string | null;
  description_ar?: string | null;
  description_en?: string | null;
  /** Spec values by attribute code. */
  attributes?: Record<string, string | number | boolean | null>;
  /** Create only; the first is the default. */
  variants?: VariantInput[];
}

export interface OfferInput {
  product_variant_id?: number;
  price_minor?: number;
  compare_at_price_minor?: number | null;
  condition?: OfferCondition;
  warranty_months?: number | null;
  warranty_note?: string | null;
  handling_days?: number;
  seller_sku?: string | null;
  /** Create only: starting stock in the main warehouse. */
  quantity?: number;
  low_stock_threshold?: number;
}

/** An offer as its store sees it: exact stock and status. */
export interface SellerOffer extends Omit<PublicOffer, 'store' | 'in_stock' | 'few_left'> {
  store_id: number;
  seller_sku: string | null;
  status: OfferStatus;
  status_label: string;
  stock: { quantity: number; reserved: number; available: number; low_stock_threshold: number; is_low: boolean };
  variant: { id: number; sku: string; title_ar: string | null; options: Record<string, string>; is_active: boolean } | null;
  product: { id: number; slug: string; name_ar: string; status: ProductStatus; status_label: string; image_url: string | null } | null;
  updated_at: string;
}

// ---------------------------------------------------------------- Phase 4

export type SearchSort = 'relevance' | 'price_asc' | 'price_desc' | 'newest' | 'popular';

export interface SearchParams {
  q?: string;
  /** Category slug; includes sub-categories. */
  category?: string;
  brands?: string[];
  stores?: number[];
  /** Minor units. */
  min_price?: number;
  max_price?: number;
  in_stock?: boolean;
  sort?: SearchSort;
  page?: number;
  per_page?: number;
}

export interface SearchMeta extends PageMeta {
  /** "database" when Meilisearch was unreachable (simpler matching, no facets). */
  engine: 'meilisearch' | 'database';
  facets: {
    brands?: { slug: string; name_ar: string; count: number }[];
    stores?: { id: number; name: string; count: number }[];
    /** Children of the selected category (or the roots) that have results. */
    categories?: { slug: string; name_ar: string; count: number }[];
    in_stock?: number;
  };
}

export interface Suggestions {
  products: { slug: string; name_ar: string }[];
  categories: { slug: string; name_ar: string }[];
  brands: { slug: string; name_ar: string }[];
}

export interface HomePage {
  banners: { id: string; title_ar: string; subtitle_ar: string; category_slug: string; color: string }[];
  categories: Pick<Category, 'id' | 'slug' | 'name_ar' | 'name_en' | 'icon' | 'image_url'>[];
  daily_offers: ProductSummary[];
  featured: ProductSummary[];
  popular_stores: { id: number; slug: string; name: string; city: string; logo_url: string | null; rating_avg: number; offers_count: number }[];
  /** From the signed-in customer's favorite categories, else most offered. */
  recommended: ProductSummary[];
  popular_searches: string[];
}

export interface CompareRow {
  key: string;
  label_ar: string;
  unit: string | null;
  type: 'money' | 'number' | 'text' | 'boolean' | 'option';
  group: 'general' | 'specs';
  /** One per product, in the order requested. */
  values: (string | number | boolean | null)[];
  /** Columns with the best value; empty for a tie or an unranked row. */
  best: number[];
  differs: boolean;
}

export interface Comparison {
  products: ProductSummary[];
  rows: CompareRow[];
}

export type CartLineState = 'ok' | 'not_enough_stock' | 'out_of_stock' | 'unavailable';

export interface CartLine {
  id: number;
  offer_id: number;
  store_id: number | null;
  quantity: number;
  unit_price_minor: number | null;
  compare_at_price_minor: number | null;
  /** 0 unless the line can be bought. */
  line_total_minor: number;
  /** The price when added, if it changed since. */
  price_changed_from_minor: number | null;
  state: CartLineState;
  available_quantity: number | null;
  product: { id: number; slug: string; name_ar: string; image_url: string | null } | null;
  variant: { id: number; title_ar: string | null; options: Record<string, string> } | null;
  condition_label: string | null;
  warranty_months: number | null;
}

export interface Cart {
  groups: {
    store: { id: number; slug: string; name: string; city: string; return_policy: string | null } | null;
    items: CartLine[];
    subtotal_minor: number;
  }[];
  totals: {
    items_count: number;
    lines_count: number;
    subtotal_minor: number;
    savings_minor: number;
    /** Priced at checkout (Phase 5). */
    shipping_minor: number | null;
    currency: string;
  };
  has_problems: boolean;
  can_checkout: boolean;
}

// ---------------------------------------------------------------- Phase 5

export interface AddressInput {
  label?: string | null;
  recipient_name: string;
  phone: string;
  city: string;
  area: string;
  street?: string | null;
  building?: string | null;
  details?: string | null;
  lat?: number | null;
  lng?: number | null;
  is_default?: boolean;
}

export interface Address extends Required<Omit<AddressInput, 'is_default'>> {
  id: number;
  is_default: boolean;
  one_line: string;
}

export interface MoneyTotals {
  subtotal_minor: number;
  discount_minor: number;
  shipping_minor: number;
  total_minor: number;
  currency: string;
}

export interface CheckoutPreview {
  address: (Address & { id: number }) | null;
  groups: {
    store: { id: number; name: string; city: string };
    items: { offer_id: number; name_ar: string; variant_title: string | null; image_url: string | null; unit_price_minor: number; quantity: number }[];
    subtotal_minor: number;
    shipping_minor: number;
    discount_minor: number;
    total_minor: number;
    estimated_delivery_date: string;
  }[];
  totals: MoneyTotals;
  coupon: { code: string; description_ar: string | null } | null;
  coupon_error: string | null;
  problems: { cart_item_id: number; offer_id: number; problem: CartLineState; available: number }[];
  payment_methods: { method: string; label: string }[];
  can_place: boolean;
}

export interface PlaceOrderInput {
  address_id: number;
  payment_method: string;
  coupon_code?: string | null;
  notes?: string | null;
  /** The total the customer saw; a different server total answers 409 totals_changed. */
  expected_total_minor?: number;
}

export type OrderStatus = 'placed' | 'processing' | 'shipped' | 'delivered' | 'completed' | 'cancelled';
export type SellerOrderStatus = 'pending' | 'confirmed' | 'processing' | 'shipped' | 'delivered' | 'completed' | 'cancelled';
export type PaymentStatus = 'pending' | 'paid' | 'failed' | 'cancelled' | 'refunded';

export interface OrderItem {
  id: number;
  product_id: number;
  name_ar: string;
  variant_title: string | null;
  sku: string;
  image_url: string | null;
  unit_price_minor: number;
  quantity: number;
  cancelled_quantity: number;
  line_total_minor: number;
  warranty_months: number | null;
}

export interface SellerOrderPart {
  id: number;
  number: string;
  store: { id: number; slug: string; name: string; city: string; phone: string | null } | null;
  status: SellerOrderStatus;
  status_label: string;
  /** 0 placed, 1 confirmed/preparing, 2 on the way, 3 delivered; -1 cancelled. */
  step: number;
  estimated_delivery_date: string | null;
  cancel_reason: string | null;
  subtotal_minor: number;
  discount_minor: number;
  shipping_minor: number;
  total_minor: number;
  items: OrderItem[];
  history: { status: SellerOrderStatus; status_label: string; by: 'customer' | 'seller' | 'admin' | 'system'; note: string | null; at: string }[];
}

export interface OrderSummary {
  number: string;
  status: OrderStatus;
  status_label: string;
  placed_at: string;
  total_minor: number;
  currency: string;
  items_count: number;
  stores_count: number;
  image_url: string | null;
}

export interface Order extends OrderSummary {
  address: Omit<Address, 'id' | 'is_default' | 'one_line'>;
  payment_method: string;
  payment_status: PaymentStatus;
  payment_status_label: string;
  coupon_code: string | null;
  notes: string | null;
  totals: MoneyTotals;
  seller_orders: (SellerOrderPart & { can_cancel: boolean })[];
  can_cancel: boolean;
  can_confirm_receipt: boolean;
}

/** A store's part as the store sees it. */
export interface StoreOrder extends SellerOrderPart {
  order_number: string;
  placed_at: string;
  payment_method: string;
  customer: { name: string; phone: string };
  address: Order['address'];
  notes: string | null;
  commission_bp: number;
  commission_minor: number;
  seller_payable_minor: number;
  next_statuses: { value: SellerOrderStatus; label: string }[];
}

export interface Coupon {
  id: number;
  code: string;
  description_ar: string | null;
  type: 'percent' | 'fixed';
  /** percent: 1–90; fixed: minor units. */
  value: number;
  max_discount_minor: number | null;
  min_subtotal_minor: number;
  starts_at: string | null;
  ends_at: string | null;
  usage_limit: number | null;
  per_user_limit: number;
  used_count: number;
  is_active: boolean;
}

// ---------------------------------------------------------------- Phase 6

export type ReportPeriod = '7d' | '30d' | '90d';

export interface SeriesPoint {
  /** YYYY-MM-DD, Damascus calendar. */
  date: string;
  orders: number;
  gross_minor: number;
}

export interface BestSeller {
  product_id: number;
  name_ar: string;
  image_url: string | null;
  units: number;
  gross_minor: number;
}

/** One store. "revenue" counts delivered/completed orders; "gross sales" all non-cancelled. */
export interface StoreReport {
  period: ReportPeriod;
  from: string;
  orders: number;
  by_status: Partial<Record<SellerOrderStatus, number>>;
  pending: number;
  gross_sales_minor: number;
  revenue_minor: number;
  average_order_minor: number;
  /** 0..1 */
  cancellation_rate: number;
  /** Only for people with finance.view in the store (the owner). */
  finance: { commission_minor: number; payable_minor: number } | null;
  series: SeriesPoint[];
  best_sellers: BestSeller[];
  low_stock: { offer_id: number; name_ar: string; variant: string | null; available: number; threshold: number }[];
}

export interface MarketplaceReport {
  period: ReportPeriod;
  from: string;
  orders: number;
  by_status: Partial<Record<SellerOrderStatus, number>>;
  gmv_minor: number;
  delivered_sales_minor: number;
  discounts_minor: number;
  shipping_minor: number;
  refunds_minor: number;
  commission_minor: number;
  /** Commission on delivered orders minus the coupons the marketplace paid for. */
  marketplace_revenue_minor: number;
  seller_payables_minor: number;
  new_customers: number;
  series: SeriesPoint[];
  top_stores: { store_id: number; name: string | null; orders: number; gross_minor: number }[];
  best_sellers: BestSeller[];
}

export interface AdminQueues {
  pending_sellers: number;
  pending_products: number;
  open_orders: number;
  /** Seller orders waiting for the store's confirmation for more than a day. */
  late_orders: number;
  stores: number;
  customers: number;
}

/** An order as staff see it: the customer, and each store's money split. */
export interface AdminOrder extends Order {
  customer: { id: number; name: string; phone: string };
  seller_orders: (Order['seller_orders'][number] & { commission_minor: number; seller_payable_minor: number; cancelled_by: string | null })[];
  payments: { method: string; provider: string; status: PaymentStatus; amount_minor: number; paid_at: string | null }[];
}
