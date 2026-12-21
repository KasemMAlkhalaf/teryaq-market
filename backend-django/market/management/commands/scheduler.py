"""The worker container's loop (was `php artisan schedule:work`)."""
import logging
import time

from django.core.management import call_command
from django.core.management.base import BaseCommand
from django.db import close_old_connections

from market.shared.clock import now

log = logging.getLogger("market")


class Command(BaseCommand):
    help = "Run the scheduled jobs forever: order housekeeping hourly, the search reindex at 04:00."

    def handle(self, *args, **opts):
        last = None
        while True:
            t = now().replace(second=0)
            if t != last:
                last = t
                jobs = []
                if t.minute == 0:
                    jobs.append("orders_housekeeping")
                if t.hour == 4 and t.minute == 0:
                    jobs.append("search_reindex")
                for job in jobs:
                    try:
                        close_old_connections()
                        call_command(job)
                    except Exception:  # noqa: BLE001 - one failing job never stops the others
                        log.exception("%s failed", job)
            time.sleep(5)
