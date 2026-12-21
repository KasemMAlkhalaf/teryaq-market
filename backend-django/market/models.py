"""The marketplace's tables. The schema lives in sql/schema.sql (CHECK constraints and indexes
included); these models only map it, so they are managed=False.

Timestamps behave like Laravel's: created_at/updated_at are filled on save, in app time.
Soft-deleted rows (deleted_at set) are hidden by `objects`; `all_objects` sees them too.
"""
from decimal import Decimal  # noqa: F401  (used by generated defaults)

from django.db import models

from .shared import crypto
from .shared.clock import now


class Model(models.Model):
    """Fills created_at / updated_at like Eloquent did."""

    CREATED = True
    UPDATED = True

    class Meta:
        abstract = True
        managed = False

    def save(self, *args, **kwargs):
        t = now()
        fields = {f.attname for f in self._meta.concrete_fields}
        if self.CREATED and "created_at" in fields and self._state.adding and getattr(self, "created_at", None) is None:
            self.created_at = t
        if self.UPDATED and "updated_at" in fields:
            self.updated_at = t
            if kwargs.get("update_fields") is not None:
                kwargs["update_fields"] = list(set(kwargs["update_fields"]) | {"updated_at"})
        super().save(*args, **kwargs)

    def fresh(self):
        return type(self).all_objects.get(pk=self.pk) if hasattr(type(self), "all_objects") else type(self).objects.get(pk=self.pk)


class JSONText(models.JSONField):
    """A `json` (not jsonb) column: sent as json so the keys keep the order they were given in."""

    def get_db_prep_value(self, value, connection, prepared=False):
        if value is None:
            return None
        from psycopg.types.json import Json
        return Json(value)

    def from_db_value(self, value, expression, connection):
        if value is None or not isinstance(value, (str, bytes)):
            return value
        import json
        return json.loads(value)


class AliveManager(models.Manager):
    def get_queryset(self):
        return super().get_queryset().filter(deleted_at__isnull=True)


class SoftDeletes(models.Model):
    """Laravel's SoftDeletes: delete() stamps deleted_at, restore() clears it."""

    deleted_at = models.DateTimeField(null=True)

    objects = AliveManager()
    all_objects = models.Manager()

    class Meta:
        abstract = True
        managed = False

    def delete(self, *args, **kwargs):
        self.deleted_at = now()
        self.save()

    def force_delete(self):
        return models.Model.delete(self)

    def restore(self):
        self.deleted_at = None
        self.save()

    @property
    def trashed(self):
        return self.deleted_at is not None


# ---------------------------------------------------------------- identity

class Role(Model):
    name = models.CharField(max_length=50, unique=True)
    label_ar = models.CharField(max_length=100)
    label_en = models.CharField(max_length=100)
    created_at = models.DateTimeField(null=True)
    updated_at = models.DateTimeField(null=True)

    class Meta:
        managed = False
        db_table = "roles"


class Permission(Model):
    name = models.CharField(max_length=100, unique=True)
    label_ar = models.CharField(max_length=150)
    created_at = models.DateTimeField(null=True)
    updated_at = models.DateTimeField(null=True)

    class Meta:
        managed = False
        db_table = "permissions"


class PermissionRole(models.Model):
    pk = models.CompositePrimaryKey("role_id", "permission_id")
    role = models.ForeignKey(Role, models.CASCADE, db_column="role_id")
    permission = models.ForeignKey(Permission, models.CASCADE, db_column="permission_id")

    class Meta:
        managed = False
        db_table = "permission_role"


class User(Model):
    STATUS_ACTIVE = "active"
    STATUS_SUSPENDED = "suspended"

    name = models.CharField(max_length=100)
    phone = models.CharField(max_length=20, unique=True)
    phone_verified_at = models.DateTimeField(null=True)
    email = models.CharField(max_length=255, null=True)
    email_verified_at = models.DateTimeField(null=True)
    password = models.CharField(max_length=255)
    locale = models.CharField(max_length=5, default="ar")
    status = models.CharField(max_length=20, default="active")
    suspended_at = models.DateTimeField(null=True)
    suspension_reason = models.CharField(max_length=255, null=True)
    last_login_at = models.DateTimeField(null=True)
    remember_token = models.CharField(max_length=100, null=True)
    created_at = models.DateTimeField(null=True)
    updated_at = models.DateTimeField(null=True)

    class Meta:
        managed = False
        db_table = "users"

    # DRF treats any object with is_authenticated as a user.
    is_authenticated = True
    current_token = None  # the PersonalAccessToken of this request

    def set_password(self, plain):
        self.password = crypto.hash_password(plain)

    def is_active(self):
        return self.status == self.STATUS_ACTIVE

    def role_names(self):
        if not hasattr(self, "_roles"):
            self._roles = list(Role.objects.filter(roleuser__user_id=self.id).order_by("id").values_list("name", flat=True))
        return self._roles

    def has_role(self, *roles):
        return bool(set(self.role_names()) & set(roles))

    def has_permission(self, permission):
        if self.has_role("super_admin"):
            return True
        if not hasattr(self, "_permissions"):
            self._permissions = set(
                Permission.objects.filter(permissionrole__role__roleuser__user_id=self.id).values_list("name", flat=True)
            )
        return permission in self._permissions

    def forget_roles(self):
        for attr in ("_roles", "_permissions"):
            if hasattr(self, attr):
                delattr(self, attr)

    def assign_role(self, name):
        role = Role.objects.filter(name=name).first()
        if role is None:
            raise ValueError(f"Unknown role [{name}]. Run seed_market.")
        RoleUser.objects.get_or_create(role_id=role.id, user_id=self.id, defaults={"created_at": now()})
        self.forget_roles()

    def remove_role(self, name):
        RoleUser.objects.filter(user_id=self.id, role__name=name).delete()
        self.forget_roles()

    @property
    def seller(self):
        return Seller.objects.filter(owner_id=self.id).first()

    def tokens(self):
        return PersonalAccessToken.objects.filter(tokenable_type=PersonalAccessToken.USER_TYPE, tokenable_id=self.id)

    def suspend(self, reason=None):
        self.status = self.STATUS_SUSPENDED
        self.suspended_at = now()
        self.suspension_reason = reason
        self.save()
        self.tokens().delete()

    def unsuspend(self):
        self.status = self.STATUS_ACTIVE
        self.suspended_at = None
        self.suspension_reason = None
        self.save()


class RoleUser(models.Model):
    pk = models.CompositePrimaryKey("role_id", "user_id")
    role = models.ForeignKey(Role, models.CASCADE, db_column="role_id")
    user = models.ForeignKey(User, models.CASCADE, db_column="user_id")
    created_at = models.DateTimeField(null=True)

    class Meta:
        managed = False
        db_table = "role_user"


class PersonalAccessToken(Model):
    # Laravel's class name stays in the column so tokens issued before the move keep working.
    USER_TYPE = "App\\Modules\\Identity\\Models\\User"

    tokenable_type = models.CharField(max_length=255)
    tokenable_id = models.BigIntegerField()
    name = models.TextField()
    token = models.CharField(max_length=64, unique=True)
    abilities = models.TextField(null=True)
    last_used_at = models.DateTimeField(null=True)
    expires_at = models.DateTimeField(null=True)
    created_at = models.DateTimeField(null=True)
    updated_at = models.DateTimeField(null=True)

    class Meta:
        managed = False
        db_table = "personal_access_tokens"


class VerificationCode(Model):
    UPDATED = False
    phone = models.CharField(max_length=20)
    purpose = models.CharField(max_length=30)
    code_hash = models.CharField(max_length=64)
    attempts = models.SmallIntegerField(default=0)
    expires_at = models.DateTimeField()
    consumed_at = models.DateTimeField(null=True)
    ip_address = models.CharField(max_length=45, null=True)
    created_at = models.DateTimeField(null=True)

    class Meta:
        managed = False
        db_table = "verification_codes"


class AuditLog(Model):
    UPDATED = False
    actor = models.ForeignKey(User, models.DO_NOTHING, db_column="actor_id", null=True, related_name="+")
    action = models.CharField(max_length=80)
    subject_type = models.CharField(max_length=60, null=True)
    subject_id = models.BigIntegerField(null=True)
    properties = models.JSONField(null=True)
    ip_address = models.CharField(max_length=45, null=True)
    user_agent = models.CharField(max_length=255, null=True)
    created_at = models.DateTimeField(null=True)

    class Meta:
        managed = False
        db_table = "audit_logs"

    def save(self, *args, **kwargs):
        if not self._state.adding:
            raise RuntimeError("Audit log entries are append-only.")
        super().save(*args, **kwargs)

    def delete(self, *args, **kwargs):
        raise RuntimeError("Audit log entries are append-only.")


# ---------------------------------------------------------------- marketplace

class Brand(Model):
    name_ar = models.CharField(max_length=120)
    name_en = models.CharField(max_length=120)
    slug = models.CharField(max_length=140)
    logo_path = models.CharField(max_length=500, null=True)
    is_active = models.BooleanField(default=True)
    created_at = models.DateTimeField(null=True)
    updated_at = models.DateTimeField(null=True)
    sort_order = models.IntegerField(default=0)

    class Meta:
        managed = False
        db_table = "brands"


class CartItem(Model):
    cart = models.ForeignKey("Cart", models.DO_NOTHING, db_column="cart_id", related_name="items")
    seller_offer = models.ForeignKey("SellerOffer", models.DO_NOTHING, db_column="seller_offer_id")
    quantity = models.IntegerField()
    added_price_minor = models.BigIntegerField()
    created_at = models.DateTimeField(null=True)
    updated_at = models.DateTimeField(null=True)

    class Meta:
        managed = False
        db_table = "cart_items"


class Cart(Model):
    user = models.ForeignKey("User", models.DO_NOTHING, db_column="user_id", related_name="+")
    created_at = models.DateTimeField(null=True)
    updated_at = models.DateTimeField(null=True)

    class Meta:
        managed = False
        db_table = "carts"


class Category(Model):
    parent = models.ForeignKey("self", models.DO_NOTHING, db_column="parent_id", null=True, related_name="children")
    name_ar = models.CharField(max_length=120)
    name_en = models.CharField(max_length=120)
    slug = models.CharField(max_length=140)
    icon = models.CharField(max_length=60, null=True)
    image_path = models.CharField(max_length=500, null=True)
    depth = models.SmallIntegerField(default=0)
    path = models.CharField(max_length=500, default="/")
    sort_order = models.IntegerField(default=0)
    is_active = models.BooleanField(default=True)
    created_at = models.DateTimeField(null=True)
    updated_at = models.DateTimeField(null=True)

    class Meta:
        managed = False
        db_table = "categories"

    def save(self, *args, **kwargs):
        """Keeps path ("/1/4/9/") and depth in step, and refuses cycles (was Category::booted)."""
        adding = self._state.adding
        moved = False
        if not adding:
            old_parent = Category.objects.filter(pk=self.pk).values_list("parent_id", flat=True).first()
            moved = old_parent != self.parent_id
            if moved and self.parent_id is not None:
                parent_path = Category.objects.filter(pk=self.parent_id).values_list("path", flat=True).first() or ""
                if f"/{self.pk}/" in parent_path:
                    raise CategoryCycle("A category cannot be moved under its own subtree.")
        super().save(*args, **kwargs)
        if adding or moved:
            self.refresh_path()

    def refresh_path(self):
        """Recompute path/depth for this node, then re-root its descendants."""
        parent = Category.objects.get(pk=self.parent_id) if self.parent_id else None
        old_path = self.path
        new_path = (parent.path if parent else "/") + f"{self.pk}/"
        self.path, self.depth = new_path, (parent.depth + 1 if parent else 0)
        Category.objects.filter(pk=self.pk).update(path=self.path, depth=self.depth, updated_at=self.updated_at)
        if old_path and old_path != "/" and old_path != new_path:
            for child in Category.objects.filter(path__startswith=old_path).exclude(pk=self.pk):
                path = new_path + child.path[len(old_path):]
                Category.objects.filter(pk=child.pk).update(path=path, depth=path.count("/") - 2)

    def lineage_ids(self):
        return [int(x) for x in (self.path or "").split("/") if x]

    def lineage(self):
        """Root first, this category last: the breadcrumb."""
        ids = self.lineage_ids()
        found = {c.id: c for c in Category.objects.filter(id__in=ids)}
        return [found[i] for i in ids if i in found]


class CategoryCycle(ValueError):
    pass


class CouponRedemption(Model):
    UPDATED = False
    coupon = models.ForeignKey("Coupon", models.DO_NOTHING, db_column="coupon_id", related_name="redemptions")
    user = models.ForeignKey("User", models.DO_NOTHING, db_column="user_id")
    order = models.ForeignKey("Order", models.DO_NOTHING, db_column="order_id")
    discount_minor = models.BigIntegerField()
    created_at = models.DateTimeField(null=True)

    class Meta:
        managed = False
        db_table = "coupon_redemptions"


class Coupon(Model):
    code = models.CharField(max_length=40)
    description_ar = models.CharField(max_length=200, null=True)
    type = models.CharField(max_length=10)
    value = models.BigIntegerField()
    max_discount_minor = models.BigIntegerField(null=True)
    min_subtotal_minor = models.BigIntegerField(default=0)
    starts_at = models.DateTimeField(null=True)
    ends_at = models.DateTimeField(null=True)
    usage_limit = models.IntegerField(null=True)
    per_user_limit = models.IntegerField(default=1)
    used_count = models.IntegerField(default=0)
    is_active = models.BooleanField(default=True)
    created_at = models.DateTimeField(null=True)
    updated_at = models.DateTimeField(null=True)

    class Meta:
        managed = False
        db_table = "coupons"


class Favorite(Model):
    UPDATED = False
    user = models.ForeignKey("User", models.DO_NOTHING, db_column="user_id")
    product = models.ForeignKey("Product", models.DO_NOTHING, db_column="product_id")
    created_at = models.DateTimeField(null=True)

    class Meta:
        managed = False
        db_table = "favorites"


class Inventory(Model):
    seller_offer = models.ForeignKey("SellerOffer", models.DO_NOTHING, db_column="seller_offer_id", related_name="inventory")
    warehouse = models.ForeignKey("Warehouse", models.DO_NOTHING, db_column="warehouse_id", related_name="stock")
    quantity = models.IntegerField(default=0)
    reserved = models.IntegerField(default=0)
    low_stock_threshold = models.IntegerField(default=3)
    created_at = models.DateTimeField(null=True)
    updated_at = models.DateTimeField(null=True)

    class Meta:
        managed = False
        db_table = "inventory"


class InventoryReservation(Model):
    inventory = models.ForeignKey("Inventory", models.DO_NOTHING, db_column="inventory_id", related_name="reservations")
    order_item = models.ForeignKey("OrderItem", models.DO_NOTHING, db_column="order_item_id")
    quantity = models.IntegerField()
    status = models.CharField(max_length=20, default="active")
    created_at = models.DateTimeField(null=True)
    updated_at = models.DateTimeField(null=True)

    class Meta:
        managed = False
        db_table = "inventory_reservations"


class OrderItem(Model):
    seller_order = models.ForeignKey("SellerOrder", models.DO_NOTHING, db_column="seller_order_id", related_name="items")
    seller_offer = models.ForeignKey("SellerOffer", models.DO_NOTHING, db_column="seller_offer_id", related_name="order_items")
    product = models.ForeignKey("Product", models.DO_NOTHING, db_column="product_id")
    product_variant = models.ForeignKey("ProductVariant", models.DO_NOTHING, db_column="product_variant_id")
    name_ar = models.CharField(max_length=255)
    variant_title = models.CharField(max_length=150, null=True)
    sku = models.CharField(max_length=64)
    image_path = models.CharField(max_length=500, null=True)
    unit_price_minor = models.BigIntegerField()
    quantity = models.IntegerField()
    cancelled_quantity = models.IntegerField(default=0)
    warranty_months = models.SmallIntegerField(null=True)
    created_at = models.DateTimeField(null=True)
    updated_at = models.DateTimeField(null=True)

    class Meta:
        managed = False
        db_table = "order_items"


class OrderStatusHistory(Model):
    UPDATED = False
    order = models.ForeignKey("Order", models.DO_NOTHING, db_column="order_id", related_name="history")
    seller_order = models.ForeignKey("SellerOrder", models.DO_NOTHING, db_column="seller_order_id", null=True, related_name="history")
    from_status = models.CharField(max_length=20, null=True)
    to_status = models.CharField(max_length=20)
    actor_id = models.BigIntegerField(null=True)
    actor_type = models.CharField(max_length=20)
    note = models.CharField(max_length=500, null=True)
    created_at = models.DateTimeField(null=True)

    class Meta:
        managed = False
        db_table = "order_status_history"


class Order(Model):
    number = models.CharField(max_length=30)
    user = models.ForeignKey("User", models.DO_NOTHING, db_column="user_id", related_name="orders")
    status = models.CharField(max_length=20, default="placed")
    address = models.JSONField()
    delivery_method = models.CharField(max_length=20, default="standard")
    payment_method = models.CharField(max_length=20)
    payment_status = models.CharField(max_length=20, default="pending")
    currency = models.CharField(max_length=3)
    subtotal_minor = models.BigIntegerField()
    discount_minor = models.BigIntegerField(default=0)
    shipping_minor = models.BigIntegerField(default=0)
    total_minor = models.BigIntegerField()
    coupon = models.ForeignKey("Coupon", models.DO_NOTHING, db_column="coupon_id", null=True)
    coupon_code = models.CharField(max_length=40, null=True)
    notes = models.CharField(max_length=500, null=True)
    idempotency_key = models.CharField(max_length=80)
    placed_at = models.DateTimeField()
    created_at = models.DateTimeField(null=True)
    updated_at = models.DateTimeField(null=True)

    class Meta:
        managed = False
        db_table = "orders"


class Payment(Model):
    order = models.ForeignKey("Order", models.DO_NOTHING, db_column="order_id", related_name="payments")
    method = models.CharField(max_length=20)
    provider = models.CharField(max_length=40)
    status = models.CharField(max_length=20, default="pending")
    amount_minor = models.BigIntegerField()
    currency = models.CharField(max_length=3)
    reference = models.CharField(max_length=120, null=True)
    paid_at = models.DateTimeField(null=True)
    created_at = models.DateTimeField(null=True)
    updated_at = models.DateTimeField(null=True)
    paid_minor = models.BigIntegerField(default=0)
    refunded_minor = models.BigIntegerField(default=0)
    expires_at = models.DateTimeField(null=True)

    class Meta:
        managed = False
        db_table = "payments"


class ProductAttributeValue(Model):
    product = models.ForeignKey("Product", models.DO_NOTHING, db_column="product_id", related_name="attribute_values")
    product_attribute = models.ForeignKey("ProductAttribute", models.DO_NOTHING, db_column="product_attribute_id")
    value_text = models.CharField(max_length=500, null=True)
    value_number = models.DecimalField(max_digits=16, decimal_places=4, null=True)
    value_boolean = models.BooleanField(null=True)
    created_at = models.DateTimeField(null=True)
    updated_at = models.DateTimeField(null=True)

    class Meta:
        managed = False
        db_table = "product_attribute_values"


class ProductAttribute(Model):
    category = models.ForeignKey("Category", models.DO_NOTHING, db_column="category_id", null=True, related_name="attributes")
    code = models.CharField(max_length=60)
    name_ar = models.CharField(max_length=120)
    name_en = models.CharField(max_length=120)
    type = models.CharField(max_length=20)
    unit = models.CharField(max_length=20, null=True)
    options = models.JSONField(null=True)
    is_filterable = models.BooleanField(default=False)
    is_comparable = models.BooleanField(default=True)
    better = models.CharField(max_length=10, null=True)
    sort_order = models.IntegerField(default=0)
    created_at = models.DateTimeField(null=True)
    updated_at = models.DateTimeField(null=True)
    is_required = models.BooleanField(default=False)

    class Meta:
        managed = False
        db_table = "product_attributes"


class ProductImage(Model):
    product = models.ForeignKey("Product", models.DO_NOTHING, db_column="product_id", related_name="images")
    product_variant = models.ForeignKey("ProductVariant", models.DO_NOTHING, db_column="product_variant_id", null=True)
    disk = models.CharField(max_length=30)
    path = models.CharField(max_length=500)
    alt_ar = models.CharField(max_length=255, null=True)
    sort_order = models.IntegerField(default=0)
    created_at = models.DateTimeField(null=True)
    updated_at = models.DateTimeField(null=True)
    width = models.IntegerField(null=True)
    height = models.IntegerField(null=True)

    class Meta:
        managed = False
        db_table = "product_images"


class ProductVariant(Model):
    product = models.ForeignKey("Product", models.DO_NOTHING, db_column="product_id", related_name="variants")
    sku = models.CharField(max_length=64)
    title_ar = models.CharField(max_length=150, null=True)
    title_en = models.CharField(max_length=150, null=True)
    options = JSONText(default=dict)
    barcode = models.CharField(max_length=64, null=True)
    weight_grams = models.IntegerField(null=True)
    is_default = models.BooleanField(default=False)
    is_active = models.BooleanField(default=True)
    created_at = models.DateTimeField(null=True)
    updated_at = models.DateTimeField(null=True)

    class Meta:
        managed = False
        db_table = "product_variants"


class Product(SoftDeletes, Model):
    category = models.ForeignKey("Category", models.DO_NOTHING, db_column="category_id", related_name="products")
    brand = models.ForeignKey("Brand", models.DO_NOTHING, db_column="brand_id", null=True, related_name="products")
    name_ar = models.CharField(max_length=255)
    name_en = models.CharField(max_length=255, null=True)
    slug = models.CharField(max_length=280)
    description_ar = models.TextField(null=True)
    description_en = models.TextField(null=True)
    status = models.CharField(max_length=20, default="draft")
    created_by_seller = models.ForeignKey("Seller", models.DO_NOTHING, db_column="created_by_seller_id", null=True, related_name="created_products")
    rejection_reason = models.TextField(null=True)
    created_at = models.DateTimeField(null=True)
    updated_at = models.DateTimeField(null=True)
    submitted_at = models.DateTimeField(null=True)
    reviewed_by = models.BigIntegerField(null=True)
    reviewed_at = models.DateTimeField(null=True)
    published_at = models.DateTimeField(null=True)

    class Meta:
        managed = False
        db_table = "products"


class SearchQuery(Model):
    query = models.CharField(max_length=100)
    hits = models.IntegerField(default=0)
    last_results = models.IntegerField(default=0)
    last_searched_at = models.DateTimeField(null=True)
    created_at = models.DateTimeField(null=True)
    updated_at = models.DateTimeField(null=True)

    class Meta:
        managed = False
        db_table = "search_queries"


class SellerDocument(Model):
    seller = models.ForeignKey("Seller", models.DO_NOTHING, db_column="seller_id", related_name="documents")
    type = models.CharField(max_length=40)
    disk = models.CharField(max_length=30)
    path = models.CharField(max_length=500)
    original_name = models.CharField(max_length=255)
    mime_type = models.CharField(max_length=100)
    size_bytes = models.IntegerField()
    status = models.CharField(max_length=20, default="pending")
    review_note = models.TextField(null=True)
    reviewed_by = models.BigIntegerField(null=True)
    reviewed_at = models.DateTimeField(null=True)
    created_at = models.DateTimeField(null=True)
    updated_at = models.DateTimeField(null=True)

    class Meta:
        managed = False
        db_table = "seller_documents"


class SellerOffer(SoftDeletes, Model):
    store = models.ForeignKey("Store", models.DO_NOTHING, db_column="store_id", related_name="offers")
    product_variant = models.ForeignKey("ProductVariant", models.DO_NOTHING, db_column="product_variant_id", related_name="offers")
    seller_sku = models.CharField(max_length=64, null=True)
    price_minor = models.BigIntegerField()
    compare_at_price_minor = models.BigIntegerField(null=True)
    currency = models.CharField(max_length=3, default="SYP")
    condition = models.CharField(max_length=20, default="new")
    warranty_months = models.SmallIntegerField(null=True)
    warranty_note = models.CharField(max_length=300, null=True)
    handling_days = models.SmallIntegerField(default=1)
    status = models.CharField(max_length=20, default="active")
    created_at = models.DateTimeField(null=True)
    updated_at = models.DateTimeField(null=True)

    class Meta:
        managed = False
        db_table = "seller_offers"


class SellerOrder(Model):
    order = models.ForeignKey("Order", models.DO_NOTHING, db_column="order_id", related_name="seller_orders")
    store = models.ForeignKey("Store", models.DO_NOTHING, db_column="store_id", related_name="seller_orders")
    seller = models.ForeignKey("Seller", models.DO_NOTHING, db_column="seller_id", related_name="seller_orders")
    number = models.CharField(max_length=34)
    status = models.CharField(max_length=20, default="pending")
    subtotal_minor = models.BigIntegerField()
    discount_minor = models.BigIntegerField(default=0)
    shipping_minor = models.BigIntegerField(default=0)
    total_minor = models.BigIntegerField()
    commission_bp = models.SmallIntegerField()
    commission_minor = models.BigIntegerField()
    seller_payable_minor = models.BigIntegerField()
    estimated_delivery_date = models.DateField(null=True)
    cancel_reason = models.CharField(max_length=500, null=True)
    cancelled_by = models.CharField(max_length=20, null=True)
    confirmed_at = models.DateTimeField(null=True)
    shipped_at = models.DateTimeField(null=True)
    delivered_at = models.DateTimeField(null=True)
    completed_at = models.DateTimeField(null=True)
    cancelled_at = models.DateTimeField(null=True)
    created_at = models.DateTimeField(null=True)
    updated_at = models.DateTimeField(null=True)

    class Meta:
        managed = False
        db_table = "seller_orders"


class Seller(SoftDeletes, Model):
    owner = models.ForeignKey("User", models.DO_NOTHING, db_column="owner_id", related_name="sellers")
    type = models.CharField(max_length=20)
    legal_name = models.CharField(max_length=200)
    commercial_register_no = models.CharField(max_length=50, null=True)
    tax_number = models.CharField(max_length=50, null=True)
    contact_phone = models.CharField(max_length=20)
    contact_email = models.CharField(max_length=255, null=True)
    city = models.CharField(max_length=100)
    address = models.CharField(max_length=300)
    status = models.CharField(max_length=20, default="pending")
    commission_rate_bp = models.SmallIntegerField(null=True)
    rejection_reason = models.TextField(null=True)
    reviewed_by = models.BigIntegerField(null=True)
    reviewed_at = models.DateTimeField(null=True)
    created_at = models.DateTimeField(null=True)
    updated_at = models.DateTimeField(null=True)
    suspension_reason = models.TextField(null=True)

    class Meta:
        managed = False
        db_table = "sellers"


class StoreUser(Model):
    store = models.ForeignKey("Store", models.DO_NOTHING, db_column="store_id", related_name="members")
    user = models.ForeignKey("User", models.DO_NOTHING, db_column="user_id", related_name="store_memberships")
    role = models.CharField(max_length=20)
    permissions = models.JSONField(null=True)
    created_at = models.DateTimeField(null=True)
    updated_at = models.DateTimeField(null=True)

    class Meta:
        managed = False
        db_table = "store_users"


class Store(SoftDeletes, Model):
    seller = models.ForeignKey("Seller", models.DO_NOTHING, db_column="seller_id", related_name="stores")
    name = models.CharField(max_length=150)
    slug = models.CharField(max_length=170)
    description = models.TextField(null=True)
    logo_path = models.CharField(max_length=500, null=True)
    banner_path = models.CharField(max_length=500, null=True)
    phone = models.CharField(max_length=20, null=True)
    city = models.CharField(max_length=100)
    address = models.CharField(max_length=300, null=True)
    lat = models.DecimalField(max_digits=10, decimal_places=7, null=True)
    lng = models.DecimalField(max_digits=10, decimal_places=7, null=True)
    return_policy = models.TextField(null=True)
    status = models.CharField(max_length=20, default="inactive")
    rating_avg = models.DecimalField(max_digits=3, decimal_places=2, default=Decimal("0"))
    rating_count = models.IntegerField(default=0)
    created_at = models.DateTimeField(null=True)
    updated_at = models.DateTimeField(null=True)
    suspension_reason = models.TextField(null=True)

    class Meta:
        managed = False
        db_table = "stores"


class UserAddress(Model):
    user = models.ForeignKey("User", models.DO_NOTHING, db_column="user_id", related_name="addresses")
    label = models.CharField(max_length=40, null=True)
    recipient_name = models.CharField(max_length=100)
    phone = models.CharField(max_length=20)
    city = models.CharField(max_length=100)
    area = models.CharField(max_length=120)
    street = models.CharField(max_length=200, null=True)
    building = models.CharField(max_length=120, null=True)
    details = models.CharField(max_length=300, null=True)
    lat = models.DecimalField(max_digits=10, decimal_places=7, null=True)
    lng = models.DecimalField(max_digits=10, decimal_places=7, null=True)
    is_default = models.BooleanField(default=False)
    created_at = models.DateTimeField(null=True)
    updated_at = models.DateTimeField(null=True)

    class Meta:
        managed = False
        db_table = "user_addresses"


class Warehouse(Model):
    store = models.ForeignKey("Store", models.DO_NOTHING, db_column="store_id", null=True, related_name="warehouses")
    code = models.CharField(max_length=40)
    name = models.CharField(max_length=150)
    city = models.CharField(max_length=100)
    address = models.CharField(max_length=300, null=True)
    lat = models.DecimalField(max_digits=10, decimal_places=7, null=True)
    lng = models.DecimalField(max_digits=10, decimal_places=7, null=True)
    is_active = models.BooleanField(default=True)
    created_at = models.DateTimeField(null=True)
    updated_at = models.DateTimeField(null=True)

    class Meta:
        managed = False
        db_table = "warehouses"

