from django.core.management.base import BaseCommand

from market import search


class Command(BaseCommand):
    help = "Rebuild the Meilisearch product index from the database (safe to run any time)."

    def handle(self, *args, **opts):
        count = search.rebuild()
        self.stdout.write(f"Indexed {count} active products.")
