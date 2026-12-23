# Teryaq Market · ترياق ماركت

**A multi-vendor marketplace for Syria: a customer app, a seller dashboard and an admin dashboard, Arabic first.**

🔗 **Live demo:** Customer app [market.kasemalkhalaf.org](https://market.kasemalkhalaf.org) · Seller dashboard [seller.kasemalkhalaf.org](https://seller.kasemalkhalaf.org) · Admin [market-admin.kasemalkhalaf.org](https://market-admin.kasemalkhalaf.org) · Demo accounts: [teryaq.kasemalkhalaf.org](https://teryaq.kasemalkhalaf.org)

![Teryaq Market](docs/screenshots/overview.jpg)

- **Customers:** smart search, categories and filters, cart, one checkout split into one order per store, discount codes, cash on delivery or payment with the Teryaq Bank wallet, order tracking.
- **Sellers:** apply to sell, open a store, add products with variants and photos, manage stock and orders (confirm → prepare → ship → deliver), team roles and sales charts.
- **Admins:** seller applications, product review, orders, users, categories, discount codes, marketplace numbers and an audit log.

Built with Django, PostgreSQL, Meilisearch, Flutter and Next.js. The backend was first written in Laravel (kept under the `laravel-final` tag); the Django version keeps the same API and runs the live demo.

Part of the Teryaq platform: [Maps](https://github.com/KasemMAlkhalaf/teryaq-maps) · [Bank](https://github.com/KasemMAlkhalaf/teryaq-bank)
