"""db:seed: roles and permissions everywhere; the fictional demo marketplace outside production; then the search index."""
from django.conf import settings
from django.core.management.base import BaseCommand

from market import seed


class Command(BaseCommand):
    help = "Roles and permissions; the demo marketplace outside production (or with --demo); then the search index."

    def add_arguments(self, parser):
        parser.add_argument("--essentials", action="store_true", help="Only roles and permissions.")
        parser.add_argument("--demo", action="store_true", help="Demo data even in production.")

    def handle(self, *args, **opts):
        seed.essentials()
        if opts["demo"] or (not opts["essentials"] and settings.APP_ENV != "production"):
            from market import demo
            demo.run()
        try:
            from market import search
            count = search.rebuild()
            self.stdout.write(f"Search index rebuilt: {count} products.")
        except Exception as e:  # noqa: BLE001 - search being down never fails the seed
            self.stderr.write("Search index not rebuilt (Meilisearch unreachable?). Run `python manage.py search_reindex` later. " + str(e))
        self.stdout.write("seeded")
