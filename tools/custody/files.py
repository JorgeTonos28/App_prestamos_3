"""Safe archive extraction and keyed file inventories inside a private rehearsal directory."""

import argparse
import hashlib
import hmac
import json
import os
from pathlib import Path, PurePosixPath
import stat
import sys
import tarfile

from envelope import private_parent, windows_private


def unpack(args):
    private_parent(args.destination)
    root = Path(args.destination)
    root.mkdir(mode=0o700)  # A pre-existing destination is never reused.
    seen, total = set(), 0
    with tarfile.open(fileobj=sys.stdin.buffer, mode="r|*") as archive:
        for item in archive:
            name = PurePosixPath(item.name)
            if item.name in (".", "./") and item.isdir():
                continue
            if (name.is_absolute() or ".." in name.parts or "\\" in item.name or not name.parts
                    or any(":" in part for part in name.parts) or name.as_posix() in seen
                    or not (item.isfile() or item.isdir())):
                raise ValueError("unsafe archive")
            seen.add(name.as_posix())
            total += item.size
            if len(seen) > args.max_files or total > args.max_bytes or item.size < 0:
                raise ValueError("archive exceeds approved bounds")
            target = root.joinpath(*name.parts)
            if item.isdir():
                target.mkdir(mode=0o700, parents=True, exist_ok=True)
            else:
                target.parent.mkdir(mode=0o700, parents=True, exist_ok=True)
                with target.open("xb") as out, archive.extractfile(item) as source:
                    os.chmod(target, 0o600)
                    for block in iter(lambda: source.read(1024 * 1024), b""):
                        out.write(block)


def snapshot(args):
    private_parent(args.output)
    root = Path(args.root).resolve(strict=True)
    if not root.is_dir() or Path(args.root).absolute() != root:
        raise ValueError("invalid root")
    key_path = Path(args.key_file)
    if os.name == "posix" and (key_path.stat().st_uid != os.getuid() or key_path.stat().st_mode & 0o077):
        raise ValueError("key permissions")
    windows_private(key_path)
    key = key_path.read_bytes()
    if len(key) < 32:
        raise ValueError("key length")
    records = {}
    for directory, dirs, files in os.walk(root, followlinks=False):
        for name in dirs + files:
            path = Path(directory) / name
            mode = path.lstat().st_mode
            if stat.S_ISLNK(mode) or not (stat.S_ISDIR(mode) or stat.S_ISREG(mode)):
                raise ValueError("unexpected file type")
        for name in files:
            path = Path(directory) / name
            tag = hmac.new(key, path.relative_to(root).as_posix().encode(), hashlib.sha256).hexdigest()
            digest = hmac.new(key, digestmod=hashlib.sha256)
            with path.open("rb") as source:
                for block in iter(lambda: source.read(1024 * 1024), b""):
                    digest.update(block)
            records[tag] = {"size": path.stat().st_size, "hmac": digest.hexdigest()}
    flags = os.O_WRONLY | os.O_CREAT | os.O_EXCL | getattr(os, "O_NOFOLLOW", 0)
    with os.fdopen(os.open(args.output, flags, 0o600), "w", encoding="utf-8") as output:
        json.dump(records, output, sort_keys=True)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    sub = parser.add_subparsers(dest="action", required=True)
    unpacker = sub.add_parser("unpack")
    unpacker.add_argument("--destination", required=True)
    unpacker.add_argument("--max-bytes", required=True, type=int)
    unpacker.add_argument("--max-files", required=True, type=int)
    inventory = sub.add_parser("snapshot")
    for option in ("root", "output", "key-file"):
        inventory.add_argument("--" + option, required=True)
    args = parser.parse_args()
    try:
        unpack(args) if args.action == "unpack" else snapshot(args)
    except (OSError, ValueError, tarfile.TarError):
        print("File operation stopped; inspect the private destination.", file=sys.stderr)
        return 1
    return 0


if __name__ == "__main__":
    sys.exit(main())
