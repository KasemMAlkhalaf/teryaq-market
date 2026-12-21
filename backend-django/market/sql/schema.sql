CREATE FUNCTION public.audit_logs_append_only() RETURNS trigger
    LANGUAGE plpgsql
    AS $$
BEGIN
    RAISE EXCEPTION 'audit_logs is append-only (% refused)', TG_OP;
END;
$$;

CREATE TABLE public.audit_logs (
    id bigint NOT NULL,
    actor_id bigint,
    action character varying(80) NOT NULL,
    subject_type character varying(60),
    subject_id bigint,
    properties jsonb,
    ip_address character varying(45),
    user_agent character varying(255),
    created_at timestamp(0) without time zone DEFAULT CURRENT_TIMESTAMP NOT NULL
);

CREATE SEQUENCE public.audit_logs_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.audit_logs_id_seq OWNED BY public.audit_logs.id;

CREATE TABLE public.brands (
    id bigint NOT NULL,
    name_ar character varying(120) NOT NULL,
    name_en character varying(120) NOT NULL,
    slug character varying(140) NOT NULL,
    logo_path character varying(500),
    is_active boolean DEFAULT true NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    sort_order integer DEFAULT 0 NOT NULL
);

CREATE SEQUENCE public.brands_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.brands_id_seq OWNED BY public.brands.id;

CREATE TABLE public.cart_items (
    id bigint NOT NULL,
    cart_id bigint NOT NULL,
    seller_offer_id bigint NOT NULL,
    quantity integer NOT NULL,
    added_price_minor bigint NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    CONSTRAINT cart_items_price_check CHECK ((added_price_minor > 0)),
    CONSTRAINT cart_items_quantity_check CHECK (((quantity >= 1) AND (quantity <= 100)))
);

CREATE SEQUENCE public.cart_items_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.cart_items_id_seq OWNED BY public.cart_items.id;

CREATE TABLE public.carts (
    id bigint NOT NULL,
    user_id bigint NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone
);

CREATE SEQUENCE public.carts_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.carts_id_seq OWNED BY public.carts.id;

CREATE TABLE public.categories (
    id bigint NOT NULL,
    parent_id bigint,
    name_ar character varying(120) NOT NULL,
    name_en character varying(120) NOT NULL,
    slug character varying(140) NOT NULL,
    icon character varying(60),
    image_path character varying(500),
    depth smallint DEFAULT '0'::smallint NOT NULL,
    path character varying(500) DEFAULT '/'::character varying NOT NULL,
    sort_order integer DEFAULT 0 NOT NULL,
    is_active boolean DEFAULT true NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    CONSTRAINT categories_not_own_parent CHECK (((parent_id IS NULL) OR (parent_id <> id)))
);

CREATE SEQUENCE public.categories_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.categories_id_seq OWNED BY public.categories.id;

CREATE TABLE public.coupon_redemptions (
    id bigint NOT NULL,
    coupon_id bigint NOT NULL,
    user_id bigint NOT NULL,
    order_id bigint NOT NULL,
    discount_minor bigint NOT NULL,
    created_at timestamp(0) without time zone DEFAULT CURRENT_TIMESTAMP NOT NULL
);

CREATE SEQUENCE public.coupon_redemptions_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.coupon_redemptions_id_seq OWNED BY public.coupon_redemptions.id;

CREATE TABLE public.coupons (
    id bigint NOT NULL,
    code character varying(40) NOT NULL,
    description_ar character varying(200),
    type character varying(10) NOT NULL,
    value bigint NOT NULL,
    max_discount_minor bigint,
    min_subtotal_minor bigint DEFAULT '0'::bigint NOT NULL,
    starts_at timestamp(0) without time zone,
    ends_at timestamp(0) without time zone,
    usage_limit integer,
    per_user_limit integer DEFAULT 1 NOT NULL,
    used_count integer DEFAULT 0 NOT NULL,
    is_active boolean DEFAULT true NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    CONSTRAINT coupons_type_check CHECK (((type)::text = ANY (ARRAY[('percent'::character varying)::text, ('fixed'::character varying)::text]))),
    CONSTRAINT coupons_value_check CHECK (((value > 0) AND (((type)::text <> 'percent'::text) OR (value <= 90))))
);

CREATE SEQUENCE public.coupons_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.coupons_id_seq OWNED BY public.coupons.id;

CREATE SEQUENCE public.failed_jobs_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

CREATE TABLE public.favorites (
    id bigint NOT NULL,
    user_id bigint NOT NULL,
    product_id bigint NOT NULL,
    created_at timestamp(0) without time zone DEFAULT CURRENT_TIMESTAMP NOT NULL
);

CREATE SEQUENCE public.favorites_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.favorites_id_seq OWNED BY public.favorites.id;

CREATE TABLE public.inventory (
    id bigint NOT NULL,
    seller_offer_id bigint NOT NULL,
    warehouse_id bigint NOT NULL,
    quantity integer DEFAULT 0 NOT NULL,
    reserved integer DEFAULT 0 NOT NULL,
    low_stock_threshold integer DEFAULT 3 NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    CONSTRAINT inventory_quantity_check CHECK ((quantity >= 0)),
    CONSTRAINT inventory_reserved_check CHECK (((reserved >= 0) AND (reserved <= quantity))),
    CONSTRAINT inventory_threshold_check CHECK ((low_stock_threshold >= 0))
);

CREATE SEQUENCE public.inventory_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.inventory_id_seq OWNED BY public.inventory.id;

CREATE TABLE public.inventory_reservations (
    id bigint NOT NULL,
    inventory_id bigint NOT NULL,
    order_item_id bigint NOT NULL,
    quantity integer NOT NULL,
    status character varying(20) DEFAULT 'active'::character varying NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    CONSTRAINT inventory_reservations_check CHECK ((quantity > 0)),
    CONSTRAINT inventory_reservations_status_check CHECK (((status)::text = ANY (ARRAY[('active'::character varying)::text, ('consumed'::character varying)::text, ('released'::character varying)::text])))
);

CREATE SEQUENCE public.inventory_reservations_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.inventory_reservations_id_seq OWNED BY public.inventory_reservations.id;

CREATE SEQUENCE public.jobs_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

CREATE SEQUENCE public.migrations_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

CREATE TABLE public.order_items (
    id bigint NOT NULL,
    seller_order_id bigint NOT NULL,
    seller_offer_id bigint NOT NULL,
    product_id bigint NOT NULL,
    product_variant_id bigint NOT NULL,
    name_ar character varying(255) NOT NULL,
    variant_title character varying(150),
    sku character varying(64) NOT NULL,
    image_path character varying(500),
    unit_price_minor bigint NOT NULL,
    quantity integer NOT NULL,
    cancelled_quantity integer DEFAULT 0 NOT NULL,
    warranty_months smallint,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    CONSTRAINT order_items_quantity_check CHECK (((quantity > 0) AND (cancelled_quantity <= quantity) AND (unit_price_minor > 0)))
);

CREATE SEQUENCE public.order_items_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.order_items_id_seq OWNED BY public.order_items.id;

CREATE TABLE public.order_status_history (
    id bigint NOT NULL,
    order_id bigint NOT NULL,
    seller_order_id bigint,
    from_status character varying(20),
    to_status character varying(20) NOT NULL,
    actor_id bigint,
    actor_type character varying(20) NOT NULL,
    note character varying(500),
    created_at timestamp(0) without time zone DEFAULT CURRENT_TIMESTAMP NOT NULL
);

CREATE SEQUENCE public.order_status_history_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.order_status_history_id_seq OWNED BY public.order_status_history.id;

CREATE TABLE public.orders (
    id bigint NOT NULL,
    number character varying(30) NOT NULL,
    user_id bigint NOT NULL,
    status character varying(20) DEFAULT 'placed'::character varying NOT NULL,
    address jsonb NOT NULL,
    delivery_method character varying(20) DEFAULT 'standard'::character varying NOT NULL,
    payment_method character varying(20) NOT NULL,
    payment_status character varying(20) DEFAULT 'pending'::character varying NOT NULL,
    currency character(3) NOT NULL,
    subtotal_minor bigint NOT NULL,
    discount_minor bigint DEFAULT '0'::bigint NOT NULL,
    shipping_minor bigint DEFAULT '0'::bigint NOT NULL,
    total_minor bigint NOT NULL,
    coupon_id bigint,
    coupon_code character varying(40),
    notes character varying(500),
    idempotency_key character varying(80) NOT NULL,
    placed_at timestamp(0) without time zone NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    CONSTRAINT orders_payment_status_check CHECK (((payment_status)::text = ANY (ARRAY[('pending'::character varying)::text, ('paid'::character varying)::text, ('failed'::character varying)::text, ('cancelled'::character varying)::text, ('refunded'::character varying)::text]))),
    CONSTRAINT orders_status_check CHECK (((status)::text = ANY (ARRAY[('placed'::character varying)::text, ('processing'::character varying)::text, ('shipped'::character varying)::text, ('delivered'::character varying)::text, ('completed'::character varying)::text, ('cancelled'::character varying)::text]))),
    CONSTRAINT orders_totals_check CHECK (((subtotal_minor >= 0) AND (discount_minor >= 0) AND (shipping_minor >= 0) AND (total_minor = ((subtotal_minor - discount_minor) + shipping_minor))))
);

CREATE SEQUENCE public.orders_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.orders_id_seq OWNED BY public.orders.id;

CREATE TABLE public.payments (
    id bigint NOT NULL,
    order_id bigint NOT NULL,
    method character varying(20) NOT NULL,
    provider character varying(40) NOT NULL,
    status character varying(20) DEFAULT 'pending'::character varying NOT NULL,
    amount_minor bigint NOT NULL,
    currency character(3) NOT NULL,
    reference character varying(120),
    paid_at timestamp(0) without time zone,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    paid_minor bigint DEFAULT '0'::bigint NOT NULL,
    refunded_minor bigint DEFAULT '0'::bigint NOT NULL,
    expires_at timestamp(0) without time zone,
    CONSTRAINT payments_status_check CHECK (((status)::text = ANY (ARRAY[('pending'::character varying)::text, ('paid'::character varying)::text, ('failed'::character varying)::text, ('cancelled'::character varying)::text, ('refunded'::character varying)::text])))
);

CREATE SEQUENCE public.payments_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.payments_id_seq OWNED BY public.payments.id;

CREATE TABLE public.permission_role (
    role_id bigint NOT NULL,
    permission_id bigint NOT NULL
);

CREATE TABLE public.permissions (
    id bigint NOT NULL,
    name character varying(100) NOT NULL,
    label_ar character varying(150) NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone
);

CREATE SEQUENCE public.permissions_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.permissions_id_seq OWNED BY public.permissions.id;

CREATE TABLE public.personal_access_tokens (
    id bigint NOT NULL,
    tokenable_type character varying(255) NOT NULL,
    tokenable_id bigint NOT NULL,
    name text NOT NULL,
    token character varying(64) NOT NULL,
    abilities text,
    last_used_at timestamp(0) without time zone,
    expires_at timestamp(0) without time zone,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone
);

CREATE SEQUENCE public.personal_access_tokens_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.personal_access_tokens_id_seq OWNED BY public.personal_access_tokens.id;

CREATE TABLE public.product_attribute_values (
    id bigint NOT NULL,
    product_id bigint NOT NULL,
    product_attribute_id bigint NOT NULL,
    value_text character varying(500),
    value_number numeric(16,4),
    value_boolean boolean,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone
);

CREATE SEQUENCE public.product_attribute_values_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.product_attribute_values_id_seq OWNED BY public.product_attribute_values.id;

CREATE TABLE public.product_attributes (
    id bigint NOT NULL,
    category_id bigint,
    code character varying(60) NOT NULL,
    name_ar character varying(120) NOT NULL,
    name_en character varying(120) NOT NULL,
    type character varying(20) NOT NULL,
    unit character varying(20),
    options jsonb,
    is_filterable boolean DEFAULT false NOT NULL,
    is_comparable boolean DEFAULT true NOT NULL,
    better character varying(10),
    sort_order integer DEFAULT 0 NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    is_required boolean DEFAULT false NOT NULL,
    CONSTRAINT product_attributes_better_check CHECK (((better IS NULL) OR ((better)::text = ANY (ARRAY[('higher'::character varying)::text, ('lower'::character varying)::text])))),
    CONSTRAINT product_attributes_type_check CHECK (((type)::text = ANY (ARRAY[('text'::character varying)::text, ('number'::character varying)::text, ('boolean'::character varying)::text, ('option'::character varying)::text])))
);

CREATE SEQUENCE public.product_attributes_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.product_attributes_id_seq OWNED BY public.product_attributes.id;

CREATE TABLE public.product_images (
    id bigint NOT NULL,
    product_id bigint NOT NULL,
    product_variant_id bigint,
    disk character varying(30) NOT NULL,
    path character varying(500) NOT NULL,
    alt_ar character varying(255),
    sort_order integer DEFAULT 0 NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    width integer,
    height integer
);

CREATE SEQUENCE public.product_images_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.product_images_id_seq OWNED BY public.product_images.id;

CREATE TABLE public.product_variants (
    id bigint NOT NULL,
    product_id bigint NOT NULL,
    sku character varying(64) NOT NULL,
    title_ar character varying(150),
    title_en character varying(150),
    options json DEFAULT '{}'::json NOT NULL,
    barcode character varying(64),
    weight_grams integer,
    is_default boolean DEFAULT false NOT NULL,
    is_active boolean DEFAULT true NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone
);

CREATE SEQUENCE public.product_variants_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.product_variants_id_seq OWNED BY public.product_variants.id;

CREATE TABLE public.products (
    id bigint NOT NULL,
    category_id bigint NOT NULL,
    brand_id bigint,
    name_ar character varying(255) NOT NULL,
    name_en character varying(255),
    slug character varying(280) NOT NULL,
    description_ar text,
    description_en text,
    status character varying(20) DEFAULT 'draft'::character varying NOT NULL,
    created_by_seller_id bigint,
    rejection_reason text,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    deleted_at timestamp(0) without time zone,
    submitted_at timestamp(0) without time zone,
    reviewed_by bigint,
    reviewed_at timestamp(0) without time zone,
    published_at timestamp(0) without time zone,
    CONSTRAINT products_status_check CHECK (((status)::text = ANY (ARRAY[('draft'::character varying)::text, ('pending_review'::character varying)::text, ('active'::character varying)::text, ('rejected'::character varying)::text, ('archived'::character varying)::text])))
);

CREATE SEQUENCE public.products_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.products_id_seq OWNED BY public.products.id;

CREATE TABLE public.role_user (
    role_id bigint NOT NULL,
    user_id bigint NOT NULL,
    created_at timestamp(0) without time zone
);

CREATE TABLE public.roles (
    id bigint NOT NULL,
    name character varying(50) NOT NULL,
    label_ar character varying(100) NOT NULL,
    label_en character varying(100) NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone
);

CREATE SEQUENCE public.roles_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.roles_id_seq OWNED BY public.roles.id;

CREATE TABLE public.search_queries (
    id bigint NOT NULL,
    query character varying(100) NOT NULL,
    hits integer DEFAULT 0 NOT NULL,
    last_results integer DEFAULT 0 NOT NULL,
    last_searched_at timestamp(0) without time zone,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone
);

CREATE SEQUENCE public.search_queries_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.search_queries_id_seq OWNED BY public.search_queries.id;

CREATE TABLE public.seller_documents (
    id bigint NOT NULL,
    seller_id bigint NOT NULL,
    type character varying(40) NOT NULL,
    disk character varying(30) NOT NULL,
    path character varying(500) NOT NULL,
    original_name character varying(255) NOT NULL,
    mime_type character varying(100) NOT NULL,
    size_bytes integer NOT NULL,
    status character varying(20) DEFAULT 'pending'::character varying NOT NULL,
    review_note text,
    reviewed_by bigint,
    reviewed_at timestamp(0) without time zone,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    CONSTRAINT seller_documents_status_check CHECK (((status)::text = ANY (ARRAY[('pending'::character varying)::text, ('accepted'::character varying)::text, ('rejected'::character varying)::text]))),
    CONSTRAINT seller_documents_type_check CHECK (((type)::text = ANY (ARRAY[('commercial_register'::character varying)::text, ('id_card'::character varying)::text, ('tax_certificate'::character varying)::text, ('other'::character varying)::text])))
);

CREATE SEQUENCE public.seller_documents_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.seller_documents_id_seq OWNED BY public.seller_documents.id;

CREATE TABLE public.seller_offers (
    id bigint NOT NULL,
    store_id bigint NOT NULL,
    product_variant_id bigint NOT NULL,
    seller_sku character varying(64),
    price_minor bigint NOT NULL,
    compare_at_price_minor bigint,
    currency character(3) DEFAULT 'SYP'::bpchar NOT NULL,
    condition character varying(20) DEFAULT 'new'::character varying NOT NULL,
    warranty_months smallint,
    warranty_note character varying(300),
    handling_days smallint DEFAULT '1'::smallint NOT NULL,
    status character varying(20) DEFAULT 'active'::character varying NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    deleted_at timestamp(0) without time zone,
    CONSTRAINT seller_offers_compare_check CHECK (((compare_at_price_minor IS NULL) OR (compare_at_price_minor > price_minor))),
    CONSTRAINT seller_offers_condition_check CHECK (((condition)::text = ANY (ARRAY[('new'::character varying)::text, ('used'::character varying)::text, ('refurbished'::character varying)::text]))),
    CONSTRAINT seller_offers_handling_check CHECK (((handling_days >= 0) AND (handling_days <= 60))),
    CONSTRAINT seller_offers_price_check CHECK ((price_minor > 0)),
    CONSTRAINT seller_offers_status_check CHECK (((status)::text = ANY (ARRAY[('active'::character varying)::text, ('paused'::character varying)::text, ('blocked'::character varying)::text]))),
    CONSTRAINT seller_offers_warranty_check CHECK (((warranty_months IS NULL) OR (warranty_months <= 120)))
);

CREATE SEQUENCE public.seller_offers_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.seller_offers_id_seq OWNED BY public.seller_offers.id;

CREATE TABLE public.seller_orders (
    id bigint NOT NULL,
    order_id bigint NOT NULL,
    store_id bigint NOT NULL,
    seller_id bigint NOT NULL,
    number character varying(34) NOT NULL,
    status character varying(20) DEFAULT 'pending'::character varying NOT NULL,
    subtotal_minor bigint NOT NULL,
    discount_minor bigint DEFAULT '0'::bigint NOT NULL,
    shipping_minor bigint DEFAULT '0'::bigint NOT NULL,
    total_minor bigint NOT NULL,
    commission_bp smallint NOT NULL,
    commission_minor bigint NOT NULL,
    seller_payable_minor bigint NOT NULL,
    estimated_delivery_date date,
    cancel_reason character varying(500),
    cancelled_by character varying(20),
    confirmed_at timestamp(0) without time zone,
    shipped_at timestamp(0) without time zone,
    delivered_at timestamp(0) without time zone,
    completed_at timestamp(0) without time zone,
    cancelled_at timestamp(0) without time zone,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    CONSTRAINT seller_orders_status_check CHECK (((status)::text = ANY (ARRAY[('pending'::character varying)::text, ('confirmed'::character varying)::text, ('processing'::character varying)::text, ('shipped'::character varying)::text, ('delivered'::character varying)::text, ('completed'::character varying)::text, ('cancelled'::character varying)::text]))),
    CONSTRAINT seller_orders_totals_check CHECK (((total_minor = ((subtotal_minor - discount_minor) + shipping_minor)) AND (discount_minor <= subtotal_minor)))
);

CREATE SEQUENCE public.seller_orders_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.seller_orders_id_seq OWNED BY public.seller_orders.id;

CREATE TABLE public.sellers (
    id bigint NOT NULL,
    owner_id bigint NOT NULL,
    type character varying(20) NOT NULL,
    legal_name character varying(200) NOT NULL,
    commercial_register_no character varying(50),
    tax_number character varying(50),
    contact_phone character varying(20) NOT NULL,
    contact_email character varying(255),
    city character varying(100) NOT NULL,
    address character varying(300) NOT NULL,
    status character varying(20) DEFAULT 'pending'::character varying NOT NULL,
    commission_rate_bp smallint,
    rejection_reason text,
    reviewed_by bigint,
    reviewed_at timestamp(0) without time zone,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    deleted_at timestamp(0) without time zone,
    suspension_reason text,
    CONSTRAINT sellers_commission_check CHECK (((commission_rate_bp IS NULL) OR (commission_rate_bp <= 10000))),
    CONSTRAINT sellers_status_check CHECK (((status)::text = ANY (ARRAY[('pending'::character varying)::text, ('approved'::character varying)::text, ('rejected'::character varying)::text, ('suspended'::character varying)::text]))),
    CONSTRAINT sellers_type_check CHECK (((type)::text = ANY (ARRAY[('individual'::character varying)::text, ('company'::character varying)::text])))
);

CREATE SEQUENCE public.sellers_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.sellers_id_seq OWNED BY public.sellers.id;

CREATE TABLE public.store_users (
    id bigint NOT NULL,
    store_id bigint NOT NULL,
    user_id bigint NOT NULL,
    role character varying(20) NOT NULL,
    permissions jsonb,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    CONSTRAINT store_users_role_check CHECK (((role)::text = ANY (ARRAY[('owner'::character varying)::text, ('manager'::character varying)::text, ('staff'::character varying)::text])))
);

CREATE SEQUENCE public.store_users_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.store_users_id_seq OWNED BY public.store_users.id;

CREATE TABLE public.stores (
    id bigint NOT NULL,
    seller_id bigint NOT NULL,
    name character varying(150) NOT NULL,
    slug character varying(170) NOT NULL,
    description text,
    logo_path character varying(500),
    banner_path character varying(500),
    phone character varying(20),
    city character varying(100) NOT NULL,
    address character varying(300),
    lat numeric(10,7),
    lng numeric(10,7),
    return_policy text,
    status character varying(20) DEFAULT 'inactive'::character varying NOT NULL,
    rating_avg numeric(3,2) DEFAULT '0'::numeric NOT NULL,
    rating_count integer DEFAULT 0 NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    deleted_at timestamp(0) without time zone,
    suspension_reason text,
    CONSTRAINT stores_status_check CHECK (((status)::text = ANY (ARRAY[('inactive'::character varying)::text, ('active'::character varying)::text, ('suspended'::character varying)::text])))
);

CREATE SEQUENCE public.stores_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.stores_id_seq OWNED BY public.stores.id;

CREATE TABLE public.user_addresses (
    id bigint NOT NULL,
    user_id bigint NOT NULL,
    label character varying(40),
    recipient_name character varying(100) NOT NULL,
    phone character varying(20) NOT NULL,
    city character varying(100) NOT NULL,
    area character varying(120) NOT NULL,
    street character varying(200),
    building character varying(120),
    details character varying(300),
    lat numeric(10,7),
    lng numeric(10,7),
    is_default boolean DEFAULT false NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone
);

CREATE SEQUENCE public.user_addresses_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.user_addresses_id_seq OWNED BY public.user_addresses.id;

CREATE TABLE public.users (
    id bigint NOT NULL,
    name character varying(100) NOT NULL,
    phone character varying(20) NOT NULL,
    phone_verified_at timestamp(0) without time zone,
    email character varying(255),
    email_verified_at timestamp(0) without time zone,
    password character varying(255) NOT NULL,
    locale character varying(5) DEFAULT 'ar'::character varying NOT NULL,
    status character varying(20) DEFAULT 'active'::character varying NOT NULL,
    suspended_at timestamp(0) without time zone,
    suspension_reason character varying(255),
    last_login_at timestamp(0) without time zone,
    remember_token character varying(100),
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    CONSTRAINT users_locale_check CHECK (((locale)::text = ANY (ARRAY[('ar'::character varying)::text, ('en'::character varying)::text]))),
    CONSTRAINT users_status_check CHECK (((status)::text = ANY (ARRAY[('active'::character varying)::text, ('suspended'::character varying)::text])))
);

CREATE SEQUENCE public.users_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.users_id_seq OWNED BY public.users.id;

CREATE TABLE public.verification_codes (
    id bigint NOT NULL,
    phone character varying(20) NOT NULL,
    purpose character varying(30) NOT NULL,
    code_hash character varying(64) NOT NULL,
    attempts smallint DEFAULT '0'::smallint NOT NULL,
    expires_at timestamp(0) without time zone NOT NULL,
    consumed_at timestamp(0) without time zone,
    ip_address character varying(45),
    created_at timestamp(0) without time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    CONSTRAINT verification_codes_purpose_check CHECK (((purpose)::text = ANY (ARRAY[('phone_verification'::character varying)::text, ('password_reset'::character varying)::text])))
);

CREATE SEQUENCE public.verification_codes_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.verification_codes_id_seq OWNED BY public.verification_codes.id;

CREATE TABLE public.warehouses (
    id bigint NOT NULL,
    store_id bigint,
    code character varying(40) NOT NULL,
    name character varying(150) NOT NULL,
    city character varying(100) NOT NULL,
    address character varying(300),
    lat numeric(10,7),
    lng numeric(10,7),
    is_active boolean DEFAULT true NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone
);

CREATE SEQUENCE public.warehouses_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.warehouses_id_seq OWNED BY public.warehouses.id;

ALTER TABLE ONLY public.audit_logs ALTER COLUMN id SET DEFAULT nextval('public.audit_logs_id_seq'::regclass);

ALTER TABLE ONLY public.brands ALTER COLUMN id SET DEFAULT nextval('public.brands_id_seq'::regclass);

ALTER TABLE ONLY public.cart_items ALTER COLUMN id SET DEFAULT nextval('public.cart_items_id_seq'::regclass);

ALTER TABLE ONLY public.carts ALTER COLUMN id SET DEFAULT nextval('public.carts_id_seq'::regclass);

ALTER TABLE ONLY public.categories ALTER COLUMN id SET DEFAULT nextval('public.categories_id_seq'::regclass);

ALTER TABLE ONLY public.coupon_redemptions ALTER COLUMN id SET DEFAULT nextval('public.coupon_redemptions_id_seq'::regclass);

ALTER TABLE ONLY public.coupons ALTER COLUMN id SET DEFAULT nextval('public.coupons_id_seq'::regclass);

ALTER TABLE ONLY public.favorites ALTER COLUMN id SET DEFAULT nextval('public.favorites_id_seq'::regclass);

ALTER TABLE ONLY public.inventory ALTER COLUMN id SET DEFAULT nextval('public.inventory_id_seq'::regclass);

ALTER TABLE ONLY public.inventory_reservations ALTER COLUMN id SET DEFAULT nextval('public.inventory_reservations_id_seq'::regclass);

ALTER TABLE ONLY public.order_items ALTER COLUMN id SET DEFAULT nextval('public.order_items_id_seq'::regclass);

ALTER TABLE ONLY public.order_status_history ALTER COLUMN id SET DEFAULT nextval('public.order_status_history_id_seq'::regclass);

ALTER TABLE ONLY public.orders ALTER COLUMN id SET DEFAULT nextval('public.orders_id_seq'::regclass);

ALTER TABLE ONLY public.payments ALTER COLUMN id SET DEFAULT nextval('public.payments_id_seq'::regclass);

ALTER TABLE ONLY public.permissions ALTER COLUMN id SET DEFAULT nextval('public.permissions_id_seq'::regclass);

ALTER TABLE ONLY public.personal_access_tokens ALTER COLUMN id SET DEFAULT nextval('public.personal_access_tokens_id_seq'::regclass);

ALTER TABLE ONLY public.product_attribute_values ALTER COLUMN id SET DEFAULT nextval('public.product_attribute_values_id_seq'::regclass);

ALTER TABLE ONLY public.product_attributes ALTER COLUMN id SET DEFAULT nextval('public.product_attributes_id_seq'::regclass);

ALTER TABLE ONLY public.product_images ALTER COLUMN id SET DEFAULT nextval('public.product_images_id_seq'::regclass);

ALTER TABLE ONLY public.product_variants ALTER COLUMN id SET DEFAULT nextval('public.product_variants_id_seq'::regclass);

ALTER TABLE ONLY public.products ALTER COLUMN id SET DEFAULT nextval('public.products_id_seq'::regclass);

ALTER TABLE ONLY public.roles ALTER COLUMN id SET DEFAULT nextval('public.roles_id_seq'::regclass);

ALTER TABLE ONLY public.search_queries ALTER COLUMN id SET DEFAULT nextval('public.search_queries_id_seq'::regclass);

ALTER TABLE ONLY public.seller_documents ALTER COLUMN id SET DEFAULT nextval('public.seller_documents_id_seq'::regclass);

ALTER TABLE ONLY public.seller_offers ALTER COLUMN id SET DEFAULT nextval('public.seller_offers_id_seq'::regclass);

ALTER TABLE ONLY public.seller_orders ALTER COLUMN id SET DEFAULT nextval('public.seller_orders_id_seq'::regclass);

ALTER TABLE ONLY public.sellers ALTER COLUMN id SET DEFAULT nextval('public.sellers_id_seq'::regclass);

ALTER TABLE ONLY public.store_users ALTER COLUMN id SET DEFAULT nextval('public.store_users_id_seq'::regclass);

ALTER TABLE ONLY public.stores ALTER COLUMN id SET DEFAULT nextval('public.stores_id_seq'::regclass);

ALTER TABLE ONLY public.user_addresses ALTER COLUMN id SET DEFAULT nextval('public.user_addresses_id_seq'::regclass);

ALTER TABLE ONLY public.users ALTER COLUMN id SET DEFAULT nextval('public.users_id_seq'::regclass);

ALTER TABLE ONLY public.verification_codes ALTER COLUMN id SET DEFAULT nextval('public.verification_codes_id_seq'::regclass);

ALTER TABLE ONLY public.warehouses ALTER COLUMN id SET DEFAULT nextval('public.warehouses_id_seq'::regclass);

ALTER TABLE ONLY public.audit_logs
    ADD CONSTRAINT audit_logs_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.brands
    ADD CONSTRAINT brands_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.brands
    ADD CONSTRAINT brands_slug_unique UNIQUE (slug);

ALTER TABLE ONLY public.cart_items
    ADD CONSTRAINT cart_items_cart_id_seller_offer_id_unique UNIQUE (cart_id, seller_offer_id);

ALTER TABLE ONLY public.cart_items
    ADD CONSTRAINT cart_items_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.carts
    ADD CONSTRAINT carts_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.carts
    ADD CONSTRAINT carts_user_id_unique UNIQUE (user_id);

ALTER TABLE ONLY public.categories
    ADD CONSTRAINT categories_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.categories
    ADD CONSTRAINT categories_slug_unique UNIQUE (slug);

ALTER TABLE ONLY public.coupon_redemptions
    ADD CONSTRAINT coupon_redemptions_order_id_unique UNIQUE (order_id);

ALTER TABLE ONLY public.coupon_redemptions
    ADD CONSTRAINT coupon_redemptions_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.coupons
    ADD CONSTRAINT coupons_code_unique UNIQUE (code);

ALTER TABLE ONLY public.coupons
    ADD CONSTRAINT coupons_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.favorites
    ADD CONSTRAINT favorites_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.favorites
    ADD CONSTRAINT favorites_user_id_product_id_unique UNIQUE (user_id, product_id);

ALTER TABLE ONLY public.inventory
    ADD CONSTRAINT inventory_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.inventory_reservations
    ADD CONSTRAINT inventory_reservations_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.inventory
    ADD CONSTRAINT inventory_seller_offer_id_warehouse_id_unique UNIQUE (seller_offer_id, warehouse_id);

ALTER TABLE ONLY public.order_items
    ADD CONSTRAINT order_items_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.order_status_history
    ADD CONSTRAINT order_status_history_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.orders
    ADD CONSTRAINT orders_number_unique UNIQUE (number);

ALTER TABLE ONLY public.orders
    ADD CONSTRAINT orders_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.orders
    ADD CONSTRAINT orders_user_id_idempotency_key_unique UNIQUE (user_id, idempotency_key);

ALTER TABLE ONLY public.payments
    ADD CONSTRAINT payments_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.permission_role
    ADD CONSTRAINT permission_role_pkey PRIMARY KEY (role_id, permission_id);

ALTER TABLE ONLY public.permissions
    ADD CONSTRAINT permissions_name_unique UNIQUE (name);

ALTER TABLE ONLY public.permissions
    ADD CONSTRAINT permissions_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.personal_access_tokens
    ADD CONSTRAINT personal_access_tokens_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.personal_access_tokens
    ADD CONSTRAINT personal_access_tokens_token_unique UNIQUE (token);

ALTER TABLE ONLY public.product_attribute_values
    ADD CONSTRAINT product_attribute_values_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.product_attribute_values
    ADD CONSTRAINT product_attribute_values_product_id_product_attribute_id_unique UNIQUE (product_id, product_attribute_id);

ALTER TABLE ONLY public.product_attributes
    ADD CONSTRAINT product_attributes_category_id_code_unique UNIQUE (category_id, code);

ALTER TABLE ONLY public.product_attributes
    ADD CONSTRAINT product_attributes_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.product_images
    ADD CONSTRAINT product_images_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.product_variants
    ADD CONSTRAINT product_variants_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.product_variants
    ADD CONSTRAINT product_variants_sku_unique UNIQUE (sku);

ALTER TABLE ONLY public.products
    ADD CONSTRAINT products_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.products
    ADD CONSTRAINT products_slug_unique UNIQUE (slug);

ALTER TABLE ONLY public.role_user
    ADD CONSTRAINT role_user_pkey PRIMARY KEY (role_id, user_id);

ALTER TABLE ONLY public.roles
    ADD CONSTRAINT roles_name_unique UNIQUE (name);

ALTER TABLE ONLY public.roles
    ADD CONSTRAINT roles_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.search_queries
    ADD CONSTRAINT search_queries_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.search_queries
    ADD CONSTRAINT search_queries_query_unique UNIQUE (query);

ALTER TABLE ONLY public.seller_documents
    ADD CONSTRAINT seller_documents_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.seller_offers
    ADD CONSTRAINT seller_offers_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.seller_offers
    ADD CONSTRAINT seller_offers_store_id_product_variant_id_unique UNIQUE (store_id, product_variant_id);

ALTER TABLE ONLY public.seller_orders
    ADD CONSTRAINT seller_orders_number_unique UNIQUE (number);

ALTER TABLE ONLY public.seller_orders
    ADD CONSTRAINT seller_orders_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.sellers
    ADD CONSTRAINT sellers_owner_id_unique UNIQUE (owner_id);

ALTER TABLE ONLY public.sellers
    ADD CONSTRAINT sellers_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.store_users
    ADD CONSTRAINT store_users_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.store_users
    ADD CONSTRAINT store_users_store_id_user_id_unique UNIQUE (store_id, user_id);

ALTER TABLE ONLY public.stores
    ADD CONSTRAINT stores_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.stores
    ADD CONSTRAINT stores_slug_unique UNIQUE (slug);

ALTER TABLE ONLY public.user_addresses
    ADD CONSTRAINT user_addresses_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.users
    ADD CONSTRAINT users_email_unique UNIQUE (email);

ALTER TABLE ONLY public.users
    ADD CONSTRAINT users_phone_unique UNIQUE (phone);

ALTER TABLE ONLY public.users
    ADD CONSTRAINT users_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.verification_codes
    ADD CONSTRAINT verification_codes_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.warehouses
    ADD CONSTRAINT warehouses_code_unique UNIQUE (code);

ALTER TABLE ONLY public.warehouses
    ADD CONSTRAINT warehouses_pkey PRIMARY KEY (id);

CREATE INDEX audit_logs_action_index ON public.audit_logs USING btree (action);

CREATE INDEX audit_logs_actor_id_created_at_index ON public.audit_logs USING btree (actor_id, created_at);

CREATE INDEX audit_logs_created_at_index ON public.audit_logs USING btree (created_at);

CREATE INDEX audit_logs_subject_type_subject_id_index ON public.audit_logs USING btree (subject_type, subject_id);

CREATE INDEX categories_parent_id_sort_order_index ON public.categories USING btree (parent_id, sort_order);

CREATE INDEX categories_path_index ON public.categories USING btree (path);

CREATE INDEX coupon_redemptions_coupon_id_user_id_index ON public.coupon_redemptions USING btree (coupon_id, user_id);

CREATE INDEX favorites_product_id_index ON public.favorites USING btree (product_id);

CREATE INDEX inventory_reservations_inventory_id_status_index ON public.inventory_reservations USING btree (inventory_id, status);

CREATE INDEX inventory_reservations_order_item_id_status_index ON public.inventory_reservations USING btree (order_item_id, status);

CREATE INDEX inventory_warehouse_id_index ON public.inventory USING btree (warehouse_id);

CREATE INDEX order_items_seller_order_id_index ON public.order_items USING btree (seller_order_id);

CREATE INDEX order_status_history_order_id_created_at_index ON public.order_status_history USING btree (order_id, created_at);

CREATE INDEX orders_status_placed_at_index ON public.orders USING btree (status, placed_at);

CREATE INDEX orders_user_id_placed_at_index ON public.orders USING btree (user_id, placed_at);

CREATE INDEX payments_order_id_index ON public.payments USING btree (order_id);

CREATE INDEX payments_provider_reference_index ON public.payments USING btree (provider, reference);

CREATE INDEX personal_access_tokens_expires_at_index ON public.personal_access_tokens USING btree (expires_at);

CREATE INDEX personal_access_tokens_tokenable_type_tokenable_id_index ON public.personal_access_tokens USING btree (tokenable_type, tokenable_id);

CREATE INDEX product_attribute_values_product_attribute_id_value_number_inde ON public.product_attribute_values USING btree (product_attribute_id, value_number);

CREATE INDEX product_images_product_id_sort_order_index ON public.product_images USING btree (product_id, sort_order);

CREATE INDEX product_variants_barcode_index ON public.product_variants USING btree (barcode);

CREATE UNIQUE INDEX product_variants_one_default ON public.product_variants USING btree (product_id) WHERE is_default;

CREATE INDEX product_variants_product_id_is_active_index ON public.product_variants USING btree (product_id, is_active);

CREATE INDEX products_category_id_status_index ON public.products USING btree (category_id, status);

CREATE INDEX products_created_by_seller_id_status_index ON public.products USING btree (created_by_seller_id, status);

CREATE INDEX products_status_created_at_index ON public.products USING btree (status, created_at);

CREATE INDEX role_user_user_id_index ON public.role_user USING btree (user_id);

CREATE INDEX search_queries_last_searched_at_index ON public.search_queries USING btree (last_searched_at);

CREATE INDEX seller_offers_product_variant_id_status_price_minor_index ON public.seller_offers USING btree (product_variant_id, status, price_minor);

CREATE INDEX seller_orders_order_id_index ON public.seller_orders USING btree (order_id);

CREATE INDEX seller_orders_store_id_status_created_at_index ON public.seller_orders USING btree (store_id, status, created_at);

CREATE INDEX sellers_status_index ON public.sellers USING btree (status);

CREATE INDEX store_users_user_id_index ON public.store_users USING btree (user_id);

CREATE INDEX stores_status_index ON public.stores USING btree (status);

CREATE UNIQUE INDEX user_addresses_one_default ON public.user_addresses USING btree (user_id) WHERE is_default;

CREATE INDEX user_addresses_user_id_index ON public.user_addresses USING btree (user_id);

CREATE INDEX users_status_index ON public.users USING btree (status);

CREATE INDEX verification_codes_phone_purpose_created_at_index ON public.verification_codes USING btree (phone, purpose, created_at);

CREATE TRIGGER audit_logs_append_only BEFORE DELETE OR UPDATE ON public.audit_logs FOR EACH ROW EXECUTE FUNCTION public.audit_logs_append_only();

ALTER TABLE ONLY public.audit_logs
    ADD CONSTRAINT audit_logs_actor_id_foreign FOREIGN KEY (actor_id) REFERENCES public.users(id);

ALTER TABLE ONLY public.cart_items
    ADD CONSTRAINT cart_items_cart_id_foreign FOREIGN KEY (cart_id) REFERENCES public.carts(id) ON DELETE CASCADE;

ALTER TABLE ONLY public.cart_items
    ADD CONSTRAINT cart_items_seller_offer_id_foreign FOREIGN KEY (seller_offer_id) REFERENCES public.seller_offers(id) ON DELETE CASCADE;

ALTER TABLE ONLY public.carts
    ADD CONSTRAINT carts_user_id_foreign FOREIGN KEY (user_id) REFERENCES public.users(id) ON DELETE CASCADE;

ALTER TABLE ONLY public.categories
    ADD CONSTRAINT categories_parent_id_foreign FOREIGN KEY (parent_id) REFERENCES public.categories(id) ON DELETE RESTRICT;

ALTER TABLE ONLY public.coupon_redemptions
    ADD CONSTRAINT coupon_redemptions_coupon_id_foreign FOREIGN KEY (coupon_id) REFERENCES public.coupons(id) ON DELETE CASCADE;

ALTER TABLE ONLY public.coupon_redemptions
    ADD CONSTRAINT coupon_redemptions_order_id_foreign FOREIGN KEY (order_id) REFERENCES public.orders(id) ON DELETE CASCADE;

ALTER TABLE ONLY public.coupon_redemptions
    ADD CONSTRAINT coupon_redemptions_user_id_foreign FOREIGN KEY (user_id) REFERENCES public.users(id) ON DELETE CASCADE;

ALTER TABLE ONLY public.favorites
    ADD CONSTRAINT favorites_product_id_foreign FOREIGN KEY (product_id) REFERENCES public.products(id) ON DELETE CASCADE;

ALTER TABLE ONLY public.favorites
    ADD CONSTRAINT favorites_user_id_foreign FOREIGN KEY (user_id) REFERENCES public.users(id) ON DELETE CASCADE;

ALTER TABLE ONLY public.inventory_reservations
    ADD CONSTRAINT inventory_reservations_inventory_id_foreign FOREIGN KEY (inventory_id) REFERENCES public.inventory(id) ON DELETE RESTRICT;

ALTER TABLE ONLY public.inventory_reservations
    ADD CONSTRAINT inventory_reservations_order_item_id_foreign FOREIGN KEY (order_item_id) REFERENCES public.order_items(id) ON DELETE CASCADE;

ALTER TABLE ONLY public.inventory
    ADD CONSTRAINT inventory_seller_offer_id_foreign FOREIGN KEY (seller_offer_id) REFERENCES public.seller_offers(id) ON DELETE CASCADE;

ALTER TABLE ONLY public.inventory
    ADD CONSTRAINT inventory_warehouse_id_foreign FOREIGN KEY (warehouse_id) REFERENCES public.warehouses(id) ON DELETE RESTRICT;

ALTER TABLE ONLY public.order_items
    ADD CONSTRAINT order_items_product_id_foreign FOREIGN KEY (product_id) REFERENCES public.products(id) ON DELETE RESTRICT;

ALTER TABLE ONLY public.order_items
    ADD CONSTRAINT order_items_product_variant_id_foreign FOREIGN KEY (product_variant_id) REFERENCES public.product_variants(id) ON DELETE RESTRICT;

ALTER TABLE ONLY public.order_items
    ADD CONSTRAINT order_items_seller_offer_id_foreign FOREIGN KEY (seller_offer_id) REFERENCES public.seller_offers(id) ON DELETE RESTRICT;

ALTER TABLE ONLY public.order_items
    ADD CONSTRAINT order_items_seller_order_id_foreign FOREIGN KEY (seller_order_id) REFERENCES public.seller_orders(id) ON DELETE CASCADE;

ALTER TABLE ONLY public.order_status_history
    ADD CONSTRAINT order_status_history_actor_id_foreign FOREIGN KEY (actor_id) REFERENCES public.users(id) ON DELETE SET NULL;

ALTER TABLE ONLY public.order_status_history
    ADD CONSTRAINT order_status_history_order_id_foreign FOREIGN KEY (order_id) REFERENCES public.orders(id) ON DELETE CASCADE;

ALTER TABLE ONLY public.order_status_history
    ADD CONSTRAINT order_status_history_seller_order_id_foreign FOREIGN KEY (seller_order_id) REFERENCES public.seller_orders(id) ON DELETE CASCADE;

ALTER TABLE ONLY public.orders
    ADD CONSTRAINT orders_coupon_id_foreign FOREIGN KEY (coupon_id) REFERENCES public.coupons(id) ON DELETE SET NULL;

ALTER TABLE ONLY public.orders
    ADD CONSTRAINT orders_user_id_foreign FOREIGN KEY (user_id) REFERENCES public.users(id) ON DELETE RESTRICT;

ALTER TABLE ONLY public.payments
    ADD CONSTRAINT payments_order_id_foreign FOREIGN KEY (order_id) REFERENCES public.orders(id) ON DELETE CASCADE;

ALTER TABLE ONLY public.permission_role
    ADD CONSTRAINT permission_role_permission_id_foreign FOREIGN KEY (permission_id) REFERENCES public.permissions(id) ON DELETE CASCADE;

ALTER TABLE ONLY public.permission_role
    ADD CONSTRAINT permission_role_role_id_foreign FOREIGN KEY (role_id) REFERENCES public.roles(id) ON DELETE CASCADE;

ALTER TABLE ONLY public.product_attribute_values
    ADD CONSTRAINT product_attribute_values_product_attribute_id_foreign FOREIGN KEY (product_attribute_id) REFERENCES public.product_attributes(id) ON DELETE CASCADE;

ALTER TABLE ONLY public.product_attribute_values
    ADD CONSTRAINT product_attribute_values_product_id_foreign FOREIGN KEY (product_id) REFERENCES public.products(id) ON DELETE CASCADE;

ALTER TABLE ONLY public.product_attributes
    ADD CONSTRAINT product_attributes_category_id_foreign FOREIGN KEY (category_id) REFERENCES public.categories(id) ON DELETE CASCADE;

ALTER TABLE ONLY public.product_images
    ADD CONSTRAINT product_images_product_id_foreign FOREIGN KEY (product_id) REFERENCES public.products(id) ON DELETE CASCADE;

ALTER TABLE ONLY public.product_images
    ADD CONSTRAINT product_images_product_variant_id_foreign FOREIGN KEY (product_variant_id) REFERENCES public.product_variants(id) ON DELETE CASCADE;

ALTER TABLE ONLY public.product_variants
    ADD CONSTRAINT product_variants_product_id_foreign FOREIGN KEY (product_id) REFERENCES public.products(id) ON DELETE CASCADE;

ALTER TABLE ONLY public.products
    ADD CONSTRAINT products_brand_id_foreign FOREIGN KEY (brand_id) REFERENCES public.brands(id) ON DELETE SET NULL;

ALTER TABLE ONLY public.products
    ADD CONSTRAINT products_category_id_foreign FOREIGN KEY (category_id) REFERENCES public.categories(id) ON DELETE RESTRICT;

ALTER TABLE ONLY public.products
    ADD CONSTRAINT products_created_by_seller_id_foreign FOREIGN KEY (created_by_seller_id) REFERENCES public.sellers(id) ON DELETE SET NULL;

ALTER TABLE ONLY public.products
    ADD CONSTRAINT products_reviewed_by_foreign FOREIGN KEY (reviewed_by) REFERENCES public.users(id) ON DELETE SET NULL;

ALTER TABLE ONLY public.role_user
    ADD CONSTRAINT role_user_role_id_foreign FOREIGN KEY (role_id) REFERENCES public.roles(id) ON DELETE CASCADE;

ALTER TABLE ONLY public.role_user
    ADD CONSTRAINT role_user_user_id_foreign FOREIGN KEY (user_id) REFERENCES public.users(id) ON DELETE CASCADE;

ALTER TABLE ONLY public.seller_documents
    ADD CONSTRAINT seller_documents_reviewed_by_foreign FOREIGN KEY (reviewed_by) REFERENCES public.users(id) ON DELETE SET NULL;

ALTER TABLE ONLY public.seller_documents
    ADD CONSTRAINT seller_documents_seller_id_foreign FOREIGN KEY (seller_id) REFERENCES public.sellers(id) ON DELETE CASCADE;

ALTER TABLE ONLY public.seller_offers
    ADD CONSTRAINT seller_offers_product_variant_id_foreign FOREIGN KEY (product_variant_id) REFERENCES public.product_variants(id) ON DELETE RESTRICT;

ALTER TABLE ONLY public.seller_offers
    ADD CONSTRAINT seller_offers_store_id_foreign FOREIGN KEY (store_id) REFERENCES public.stores(id) ON DELETE RESTRICT;

ALTER TABLE ONLY public.seller_orders
    ADD CONSTRAINT seller_orders_order_id_foreign FOREIGN KEY (order_id) REFERENCES public.orders(id) ON DELETE CASCADE;

ALTER TABLE ONLY public.seller_orders
    ADD CONSTRAINT seller_orders_seller_id_foreign FOREIGN KEY (seller_id) REFERENCES public.sellers(id) ON DELETE RESTRICT;

ALTER TABLE ONLY public.seller_orders
    ADD CONSTRAINT seller_orders_store_id_foreign FOREIGN KEY (store_id) REFERENCES public.stores(id) ON DELETE RESTRICT;

ALTER TABLE ONLY public.sellers
    ADD CONSTRAINT sellers_owner_id_foreign FOREIGN KEY (owner_id) REFERENCES public.users(id) ON DELETE RESTRICT;

ALTER TABLE ONLY public.sellers
    ADD CONSTRAINT sellers_reviewed_by_foreign FOREIGN KEY (reviewed_by) REFERENCES public.users(id) ON DELETE SET NULL;

ALTER TABLE ONLY public.store_users
    ADD CONSTRAINT store_users_store_id_foreign FOREIGN KEY (store_id) REFERENCES public.stores(id) ON DELETE CASCADE;

ALTER TABLE ONLY public.store_users
    ADD CONSTRAINT store_users_user_id_foreign FOREIGN KEY (user_id) REFERENCES public.users(id) ON DELETE CASCADE;

ALTER TABLE ONLY public.stores
    ADD CONSTRAINT stores_seller_id_foreign FOREIGN KEY (seller_id) REFERENCES public.sellers(id) ON DELETE RESTRICT;

ALTER TABLE ONLY public.user_addresses
    ADD CONSTRAINT user_addresses_user_id_foreign FOREIGN KEY (user_id) REFERENCES public.users(id) ON DELETE CASCADE;

ALTER TABLE ONLY public.warehouses
    ADD CONSTRAINT warehouses_store_id_foreign FOREIGN KEY (store_id) REFERENCES public.stores(id) ON DELETE RESTRICT;
