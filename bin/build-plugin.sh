#!/usr/bin/env bash
# Builds a deterministic runtime-only plugin zip under build/ with a SHA-256 file.
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"

if ! command -v python3 >/dev/null 2>&1; then
    echo "python3 is required to build a deterministic zip." >&2
    exit 1
fi

php bin/build-pot.php --check

VERSION="$(php -r '$source = file_get_contents("woo-product-operations.php"); preg_match("/^\\s*\\*\\s*Version:\\s*(\\S+)/m", $source, $m); echo $m[1] ?? "";')"
if [ -z "$VERSION" ]; then
    echo "Could not read plugin version from woo-product-operations.php." >&2
    exit 1
fi

BUILD_DIR="$ROOT/build"
ZIP="$BUILD_DIR/woo-product-operations-$VERSION.zip"
CHECKSUM="$ZIP.sha256"
mkdir -p "$BUILD_DIR"

python3 - "$ROOT" "$VERSION" "$ZIP" "$CHECKSUM" <<'PY'
import hashlib
import os
import sys
import zipfile

root, version, zip_path, checksum_path = sys.argv[1:5]
slug = "woo-product-operations"

required = [
    "woo-product-operations.php",
    "uninstall.php",
    "readme.txt",
    "LICENSE",
    "languages/woo-product-operations.pot",
]
runtime_dirs = ["includes", "assets", "languages"]

for rel in required:
    if not os.path.isfile(os.path.join(root, rel)):
        raise SystemExit(f"Missing required runtime file: {rel}")

for dirname in runtime_dirs:
    if not os.path.isdir(os.path.join(root, dirname)):
        raise SystemExit(f"Missing required runtime directory: {dirname}")

files = set(required)
for dirname in runtime_dirs:
    base = os.path.join(root, dirname)
    for current, dirs, names in os.walk(base):
        dirs.sort()
        dirs[:] = [d for d in dirs if not d.startswith(".") and d != "__pycache__"]
        for name in sorted(names):
            if name.startswith(".") or name.endswith(".md"):
                continue
            full = os.path.join(current, name)
            rel = os.path.relpath(full, root).replace(os.sep, "/")
            files.add(rel)

files = sorted(files)
tmp_zip = zip_path + ".tmp"
fixed_time = (2020, 1, 1, 0, 0, 0)

with zipfile.ZipFile(tmp_zip, "w", compression=zipfile.ZIP_DEFLATED, compresslevel=9) as archive:
    for rel in files:
        full = os.path.join(root, *rel.split("/"))
        with open(full, "rb") as handle:
            data = handle.read()
        info = zipfile.ZipInfo(f"{slug}/{rel}", date_time=fixed_time)
        info.compress_type = zipfile.ZIP_DEFLATED
        info.create_system = 3
        info.external_attr = (0o100644 & 0xFFFF) << 16
        archive.writestr(info, data)

os.replace(tmp_zip, zip_path)

forbidden = ("/tests/", "/docs/", "/vendor/", "/.git/", "/build/", "/node_modules/", "/bin/", "/.github/")
with zipfile.ZipFile(zip_path, "r") as archive:
    bad = archive.testzip()
    if bad is not None:
        raise SystemExit(f"Zip integrity check failed at {bad}")
    names = archive.namelist()
    expected = [f"{slug}/{rel}" for rel in files]
    if names != expected:
        raise SystemExit("Zip entry list is not deterministic or mismatched.")
    for name in names:
        if not name.startswith(slug + "/"):
            raise SystemExit(f"Entry escaped plugin root: {name}")
        if any(part in name for part in forbidden):
            raise SystemExit(f"Development file leaked into package: {name}")
        if name.endswith((".zip", ".sha256", ".lock", ".neon", ".dist", ".md")):
            raise SystemExit(f"Build/development artifact leaked into package: {name}")

with open(zip_path, "rb") as handle:
    digest = hashlib.sha256(handle.read()).hexdigest()
with open(checksum_path, "w", encoding="utf-8", newline="\n") as handle:
    handle.write(f"{digest}  {os.path.basename(zip_path)}\n")

with open(zip_path, "rb") as handle:
    if hashlib.sha256(handle.read()).hexdigest() != digest:
        raise SystemExit("Checksum verification failed.")

print(f"Built build/{os.path.basename(zip_path)} ({len(names)} runtime files, {os.path.getsize(zip_path)} bytes)")
print(f"SHA-256: {digest}")
PY
