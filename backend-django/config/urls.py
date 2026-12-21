from django.urls import include, path

from market import health

urlpatterns = [
    path("up", health.up),
    path("api/v1/", include("market.urls")),
]


def handler404(request, exception=None):
    from market.shared.errors import NotFound, render_error
    return render_error(NotFound())


def handler500(request):
    from market.shared.errors import render_error
    return render_error(RuntimeError("server error"))
