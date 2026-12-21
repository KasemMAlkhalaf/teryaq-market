"""Seeders (were database/seeders): roles and permissions everywhere, the demo marketplace elsewhere."""
from django.db import transaction

from .identity import PERMISSIONS, ROLE_LABELS, ROLE_PERMISSIONS
from .models import Permission, PermissionRole, Role


@transaction.atomic
def essentials():
    """RolesAndPermissionsSeeder: syncs roles and permissions to the code. Safe to run any time."""
    for name, label in PERMISSIONS.items():
        p = Permission.objects.filter(name=name).first() or Permission(name=name)
        p.label_ar = label
        p.save()
    Permission.objects.exclude(name__in=list(PERMISSIONS)).delete()
    ids = dict(Permission.objects.values_list("name", "id"))
    for role_name, perms in ROLE_PERMISSIONS.items():
        ar, en = ROLE_LABELS[role_name]
        role = Role.objects.filter(name=role_name).first() or Role(name=role_name)
        role.label_ar, role.label_en = ar, en
        role.save()
        wanted = {ids[p] for p in perms}
        PermissionRole.objects.filter(role_id=role.id).exclude(permission_id__in=wanted).delete()
        have = set(PermissionRole.objects.filter(role_id=role.id).values_list("permission_id", flat=True))
        PermissionRole.objects.bulk_create([PermissionRole(role_id=role.id, permission_id=i) for i in sorted(wanted - have)])
