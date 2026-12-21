"""Laravel's `media` (public) and `private` disks: S3-compatible buckets (SeaweedFS on the server).

    disk("media").put("products/1/x.jpg", upload, public=True)
    disk("media").url(path)

With FAKE_STORAGE set (always in tests) a local folder stands in, like Storage::fake().
"""
import shutil
from pathlib import Path

from django.conf import settings

BUCKETS = {"media": "media_bucket", "private": "private_bucket"}


def _bytes(content):
    if isinstance(content, (bytes, bytearray)):
        return bytes(content)
    if isinstance(content, str):
        return content.encode("utf-8")
    if hasattr(content, "chunks"):
        content.seek(0)
        return b"".join(content.chunks())
    content.seek(0)
    return content.read()


class FakeDisk:
    def __init__(self, name):
        self.name = name
        self.root = Path(settings.FAKE_STORAGE) / name

    def _p(self, path):
        return self.root / path.lstrip("/")

    def put(self, path, content, public=False):
        p = self._p(path)
        p.parent.mkdir(parents=True, exist_ok=True)
        p.write_bytes(_bytes(content))
        return path

    def get(self, path):
        p = self._p(path)
        return p.read_bytes() if p.is_file() else None

    def read_stream(self, path):
        p = self._p(path)
        return p.open("rb") if p.is_file() else None

    def exists(self, path):
        return self._p(path).is_file()

    def delete(self, path):
        p = self._p(path)
        if p.is_file():
            p.unlink()
        return True

    def directory_exists(self, path="/"):
        return True

    def url(self, path):
        return "/storage/" + path.lstrip("/")

    def wipe(self):
        shutil.rmtree(self.root, ignore_errors=True)


class S3Disk:
    def __init__(self, name):
        self.name = name
        cfg = settings.S3
        self.bucket = cfg[BUCKETS[name]]
        self.base_url = cfg.get("url") if name == "media" else None
        self._client = None

    @property
    def client(self):
        if self._client is None:
            import boto3
            from botocore.config import Config

            cfg = settings.S3
            self._client = boto3.client(
                "s3",
                aws_access_key_id=cfg["key"],
                aws_secret_access_key=cfg["secret"],
                region_name=cfg["region"],
                endpoint_url=cfg["endpoint"] or None,
                config=Config(s3={"addressing_style": "path" if cfg["path_style"] else "auto"},
                              connect_timeout=5, read_timeout=30, retries={"max_attempts": 2}),
            )
        return self._client

    def put(self, path, content, public=False):
        import mimetypes

        extra = {"ContentType": mimetypes.guess_type(path)[0] or "application/octet-stream"}
        if public:
            extra["ACL"] = "public-read"
        self.client.put_object(Bucket=self.bucket, Key=path.lstrip("/"), Body=_bytes(content), **extra)
        return path

    def get(self, path):
        from botocore.exceptions import ClientError

        try:
            return self.client.get_object(Bucket=self.bucket, Key=path.lstrip("/"))["Body"].read()
        except ClientError:
            return None

    def read_stream(self, path):
        from botocore.exceptions import ClientError

        try:
            return self.client.get_object(Bucket=self.bucket, Key=path.lstrip("/"))["Body"]
        except ClientError:
            return None

    def exists(self, path):
        from botocore.exceptions import ClientError

        try:
            self.client.head_object(Bucket=self.bucket, Key=path.lstrip("/"))
            return True
        except ClientError:
            return False

    def delete(self, path):
        self.client.delete_object(Bucket=self.bucket, Key=path.lstrip("/"))
        return True

    def directory_exists(self, path="/"):
        self.client.list_objects_v2(Bucket=self.bucket, MaxKeys=1)
        return True

    def url(self, path):
        path = path.lstrip("/")
        if self.base_url:
            return self.base_url.rstrip("/") + "/" + path
        endpoint = (settings.S3["endpoint"] or "").rstrip("/")
        return f"{endpoint}/{self.bucket}/{path}"


_disks = {}


def disk(name):
    key = (name, settings.FAKE_STORAGE)
    if key not in _disks:
        _disks[key] = FakeDisk(name) if settings.FAKE_STORAGE else S3Disk(name)
    return _disks[key]
