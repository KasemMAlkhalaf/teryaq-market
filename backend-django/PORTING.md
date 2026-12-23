# Teryaq Market: Laravel → Django port

Live on Django since 2026-12-21 (the Laravel code is under the git tag `laravel-final`; the old server image is tagged
`teryaq/market-api:laravel` for a rollback). Same rules as the bank port:

- Same API: paths under /api/v1, JSON shapes and key order, PHP-style numbers (whole floats as ints, `[]` for empty
  maps), error codes and Arabic messages, status codes. The Flutter app and the Next.js web apps did not change.
- Same database: market/sql/schema.sql is the live schema; models are managed=False. `python manage.py boot`
  adopts a Laravel-made database (`migrate market 0001 --fake`).
- Same tokens and passwords (Sanctum "id|secret", bcrypt), naive timestamps in APP_TIMEZONE (Asia/Damascus live).

Layout: one module per Laravel module: identity, sellers, catalog, search, inventory, cart, orders (checkout,
coupons, orders), payments (cash on delivery, Teryaq Pay, bank webhook), reports; demo.py is the demo seeder.

Commands: boot, seed_market, demo_reset (nightly, scripts/reset-demo.sh), search_reindex, orders_housekeeping,
scheduler (the worker: housekeeping hourly, reindex at 04:00).

Tests: `MEILISEARCH_HOST=http://127.0.0.1:7711 DB_PORT=5440 DB_USERNAME=postgres python manage.py test market`
(a scratch Postgres and a dev Meilisearch). Live answers were compared with the Laravel server on a copy of its
database; the only differences left are row orders Postgres leaves undefined (equal timestamps, GROUP BY).
