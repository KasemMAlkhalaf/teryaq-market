"""Every route of /api/v1, with Laravel's paths (no trailing slashes)."""
from django.urls import path

from . import cart, catalog as ct, health, identity as idn, orders as od, payments as pay, reports as rp, sellers as sl
from .shared.http import route

urlpatterns = [
    path("health", health.health),

    # identity
    path("auth/register", idn.register_view),
    path("auth/login", idn.login_view),
    path("auth/password/forgot", idn.forgot_password_view),
    path("auth/password/reset", idn.reset_password_view),
    path("auth/me", route(GET=idn.me_view, PATCH=idn.update_profile_view)),
    path("auth/logout", idn.logout_view),
    path("auth/logout-all", idn.logout_all_view),
    path("auth/password/change", idn.change_password_view),
    path("auth/phone/send-code", idn.send_phone_code_view),
    path("auth/phone/verify", idn.verify_phone_view),
    path("me/addresses", idn.addresses_view),
    path("me/addresses/<str:address>", idn.address_view),
    path("admin/roles", idn.roles_view),
    path("admin/users", idn.users_index_view),
    path("admin/users/<str:user>", idn.user_show_view),
    path("admin/users/<str:user>/suspend", idn.user_suspend_view),
    path("admin/users/<str:user>/unsuspend", idn.user_unsuspend_view),
    path("admin/users/<str:user>/roles", idn.user_grant_role_view),
    path("admin/users/<str:user>/roles/<str:role>", idn.user_revoke_role_view),
    path("admin/audit-logs", idn.audit_logs_view),

    # sellers
    path("seller/application", sl.application_view),
    path("seller/application/documents", sl.application_upload_view),
    path("seller/application/documents/<str:document>", sl.application_delete_document_view),
    path("seller/stores", sl.stores_view),
    path("seller/stores/<str:store>", sl.store_view),
    path("seller/stores/<str:store>/status", sl.stores_status_view),
    path("seller/stores/<str:store>/logo", sl.stores_logo_view),
    path("seller/stores/<str:store>/banner", sl.stores_banner_view),
    path("seller/stores/<str:store>/members", sl.members_view),
    path("seller/stores/<str:store>/members/<str:user>", sl.member_view),
    path("admin/sellers", sl.admin_sellers_index_view),
    path("admin/sellers/<str:seller>", sl.admin_seller_show_view),
    path("admin/sellers/<str:seller>/documents/<str:document>/file", sl.admin_document_file_view),
    path("admin/sellers/<str:seller>/documents/<str:document>/review", sl.admin_document_review_view),
    path("admin/sellers/<str:seller>/approve", sl.admin_seller_approve_view),
    path("admin/sellers/<str:seller>/reject", sl.admin_seller_reject_view),
    path("admin/sellers/<str:seller>/suspend", sl.admin_seller_suspend_view),
    path("admin/sellers/<str:seller>/reinstate", sl.admin_seller_reinstate_view),
    path("admin/sellers/<str:seller>/commission", sl.admin_seller_commission_view),
    path("admin/stores", sl.admin_stores_index_view),
    path("admin/stores/<str:store>", sl.admin_store_show_view),
    path("admin/stores/<str:store>/suspend", sl.admin_store_suspend_view),
    path("admin/stores/<str:store>/reinstate", sl.admin_store_reinstate_view),

    # catalog: public
    path("catalog/home", ct.home_view),
    path("catalog/search", ct.search_view),
    path("catalog/autocomplete", ct.autocomplete_view),
    path("catalog/popular-searches", ct.popular_searches_view),
    path("catalog/compare", ct.compare_view),
    path("catalog/products/<str:slug>/similar", ct.similar_view),
    path("catalog/categories", ct.categories_view),
    path("catalog/categories/<str:slug>", ct.category_view),
    path("catalog/brands", ct.brands_view),
    path("catalog/products", ct.products_view),
    path("catalog/products/<str:slug>", ct.product_view),

    # catalog: favorites
    path("me/favorites", ct.favorites_index_view),
    path("me/favorites/ids", ct.favorites_ids_view),
    path("me/favorites/<str:product>", ct.favorites_item_view),

    # catalog: the seller dashboard
    path("seller/stores/<str:store>/catalog-search", ct.catalog_search_view),
    path("seller/stores/<str:store>/products", ct.seller_products_view),
    path("seller/stores/<str:store>/products/<str:product>", ct.seller_product_view),
    path("seller/stores/<str:store>/products/<str:product>/variants", ct.seller_variants_store_view),
    path("seller/stores/<str:store>/products/<str:product>/variants/<str:variant>", ct.seller_variant_view),
    path("seller/stores/<str:store>/products/<str:product>/images", ct.seller_images_store_view),
    path("seller/stores/<str:store>/products/<str:product>/images/order", ct.seller_images_order_view),
    path("seller/stores/<str:store>/products/<str:product>/images/<str:image>", ct.seller_images_destroy_view),
    path("seller/stores/<str:store>/products/<str:product>/submit", ct.seller_products_submit_view),
    path("seller/stores/<str:store>/products/<str:product>/withdraw", ct.seller_products_withdraw_view),
    path("seller/stores/<str:store>/products/<str:product>/archive", ct.seller_products_archive_view),
    path("seller/stores/<str:store>/offers", ct.seller_offers_view),
    path("seller/stores/<str:store>/offers/<str:offer>", ct.seller_offer_view),
    path("seller/stores/<str:store>/offers/<str:offer>/status", ct.seller_offers_status_view),
    path("seller/stores/<str:store>/offers/<str:offer>/stock", ct.seller_offers_stock_view),

    # catalog: staff
    path("admin/categories", ct.admin_categories_view),
    path("admin/categories/<str:category>", ct.admin_category_view),
    path("admin/categories/<str:category>/image", ct.admin_categories_image_view),
    path("admin/categories/<str:category>/attributes", ct.admin_attributes_view),
    path("admin/attributes/<str:attribute>", ct.admin_attribute_view),
    path("admin/brands", ct.admin_brands_view),
    path("admin/brands/<str:brand>", ct.admin_brand_view),
    path("admin/brands/<str:brand>/logo", ct.admin_brands_logo_view),
    path("admin/products", ct.admin_products_index_view),
    path("admin/products/<str:product>", ct.admin_products_show_view),
    path("admin/products/<str:product>/approve", ct.admin_products_approve_view),
    path("admin/products/<str:product>/reject", ct.admin_products_reject_view),
    path("admin/products/<str:product>/take-down", ct.admin_products_take_down_view),
    path("admin/offers/<str:offer>/block", ct.admin_offers_block_view),
    path("admin/offers/<str:offer>/unblock", ct.admin_offers_unblock_view),

    # cart
    path("cart", cart.cart_view),
    path("cart/items", cart.add_view),
    path("cart/items/<str:item>", cart.item_view),

    # checkout & orders
    path("checkout", od.checkout_view),
    path("orders", od.customer_index_view),
    path("orders/<str:order>", od.customer_show_view),
    path("orders/<str:order>/cancel", od.customer_cancel_view),
    path("orders/<str:order>/confirm-receipt", od.customer_confirm_view),
    path("seller/stores/<str:store>/orders", od.seller_index_view),
    path("seller/stores/<str:store>/orders/<str:seller_order>", od.seller_show_view),
    path("seller/stores/<str:store>/orders/<str:seller_order>/status", od.seller_status_view),
    path("seller/stores/<str:store>/orders/<str:seller_order>/cancel", od.seller_cancel_view),
    path("seller/stores/<str:store>/orders/<str:seller_order>/items/<str:item>/cancel", od.seller_cancel_item_view),
    path("admin/orders", od.admin_index_view),
    path("admin/orders/<str:order>", od.admin_show_view),
    path("admin/seller-orders/<str:seller_order>/status", od.admin_seller_order_status_view),
    path("admin/coupons", od.coupons_view),
    path("admin/coupons/<str:coupon>", od.coupons_update_view),

    # payments
    path("payments/teryaq-bank/webhook", pay.webhook_view),

    # reports
    path("seller/stores/<str:store>/reports", rp.store_view),
    path("admin/reports", rp.marketplace_view),
    path("admin/queues", rp.queues_view),
]
