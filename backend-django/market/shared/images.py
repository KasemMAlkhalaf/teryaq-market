"""Public images (product photos, logos, category images): checked, then stored on the media disk
(was App\\Shared\\Support\\ImageUpload)."""
import uuid

from . import sniff
from .errors import ValidationFailed
from .storage import disk

DISK = "media"


def size(upload):
    """(width, height) like PHP's getimagesize, or None when it can't be read."""
    from PIL import Image

    try:
        upload.seek(0)
        with Image.open(upload) as im:
            w, h = im.size
        upload.seek(0)
        return w, h
    except Exception:
        upload.seek(0)
        return None


def store(upload, directory, field="image", min_side=0):
    mime = sniff.of_upload(upload)
    if mime not in sniff.IMAGES:
        raise ValidationFailed.one(field, "الصورة يجب أن تكون JPG أو PNG أو WEBP.")
    dims = size(upload)
    if dims is None:
        raise ValidationFailed.one(field, "تعذّرت قراءة الصورة.")
    width, height = dims
    if min_side > 0 and min(width, height) < min_side:
        raise ValidationFailed.one(field, f"الصورة صغيرة؛ أقل ضلع يجب أن يكون {min_side} بكسل على الأقل.")
    path = directory.strip("/") + "/" + str(uuid.uuid4()) + "." + sniff.IMAGES[mime]
    disk(DISK).put(path, upload, public=True)
    return {"path": path, "width": width, "height": height}


def url(path):
    return disk(DISK).url(path) if path else None


def delete(path):
    if path:
        disk(DISK).delete(path)
