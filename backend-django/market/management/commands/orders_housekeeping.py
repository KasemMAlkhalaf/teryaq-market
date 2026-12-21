from django.core.management.base import BaseCommand

from market import orders


class Command(BaseCommand):
    help = "Cancel orders a store never confirmed and complete old deliveries."

    def handle(self, *args, **opts):
        self.stdout.write(f"Expired: {orders.expire_unconfirmed()}, completed: {orders.auto_complete()}")
