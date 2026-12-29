"""Authenticated CMS envelope for an approved, isolated rehearsal. No database access."""

import argparse
import hashlib
import hmac
import os
from pathlib import Path
import re
import stat
import subprocess
import sys


def windows_private(path):
    if os.name != "nt":
        return
    from windows_acl import check_private
    check_private(path)


def digest(stream):
    value = hashlib.sha256()
    for block in iter(lambda: stream.read(1024 * 1024), b""):
        value.update(block)
    return value.hexdigest()


def checked_file(path, expected):
    if not re.fullmatch(r"[0-9a-f]{64}", expected):
        raise ValueError("invalid digest")
    with Path(path).open("rb") as stream:
        if not hmac.compare_digest(digest(stream), expected):
            raise ValueError("digest mismatch")


def private_parent(path):
    parent = Path(path).absolute().parent
    if parent.resolve() != parent or not parent.is_dir():
        raise ValueError("invalid destination")
    info = parent.stat()
    if os.name == "posix" and (info.st_uid != os.getuid() or stat.S_IMODE(info.st_mode) & 0o077):
        raise ValueError("destination must be private")
    windows_private(parent)


def seal(args):
    checked_file(args.certificate, args.certificate_sha256)
    private_parent(args.output)
    flags = os.O_WRONLY | os.O_CREAT | os.O_EXCL | getattr(os, "O_NOFOLLOW", 0)
    fd = os.open(args.output, flags, 0o600)
    try:
        with os.fdopen(fd, "wb") as output:
            command = [args.openssl, "cms", "-encrypt", "-binary", "-aes-256-gcm", "-stream",
                       "-outform", "DER", "-recip", args.certificate,
                       "-keyopt", "rsa_padding_mode:oaep"]
            result = subprocess.run(command, stdin=sys.stdin.buffer, stdout=output, stderr=subprocess.DEVNULL)
            if result.returncode or output.tell() == 0:
                raise ValueError("encryption failed")
            output.flush()
            os.fsync(output.fileno())
    except BaseException:
        Path(args.output).unlink(missing_ok=True)
        raise


def open_envelope(args):
    if args.action == "open" and sys.stdout.isatty():
        raise ValueError("refusing plaintext on terminal")
    checked_file(args.certificate, args.certificate_sha256)
    if not re.fullmatch(r"[0-9a-f]{64}", args.sha256):
        raise ValueError("invalid digest")
    windows_private(args.key)
    if args.key_pass_file:
        windows_private(args.key_pass_file)
    command = [args.openssl, "cms", "-decrypt", "-binary", "-inform", "DER",
               "-recip", args.certificate, "-inkey", args.key]
    if args.key_pass_file:
        command += ["-passin", "file:" + args.key_pass_file]
    else:
        # Synthetic fixtures only. An operator must provide a protected passphrase file for real keys.
        if not args.synthetic:
            raise ValueError("protected key passphrase required")
        command += ["-passin", "pass:"]
    with Path(args.input).open("rb") as source:
        if not hmac.compare_digest(digest(source), args.sha256):
            raise ValueError("digest mismatch")
        source.seek(0)
        # CMS can emit plaintext before the authentication tag is checked. Authenticate first.
        if subprocess.run(command, stdin=source, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL).returncode:
            raise ValueError("authentication failed")
        if args.action == "check":
            return
        source.seek(0)
        if subprocess.run(command, stdin=source, stdout=sys.stdout.buffer, stderr=subprocess.DEVNULL).returncode:
            raise ValueError("decryption failed")


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--openssl", default="openssl")
    commands = parser.add_subparsers(dest="action", required=True)
    for name in ("seal", "open", "check"):
        command = commands.add_parser(name)
        command.add_argument("--certificate", required=True)
        command.add_argument("--certificate-sha256", required=True)
    commands.choices["seal"].add_argument("--output", required=True)
    for name in ("open", "check"):
        opening = commands.choices[name]
        opening.add_argument("--input", required=True)
        opening.add_argument("--sha256", required=True)
        opening.add_argument("--key", required=True)
        opening.add_argument("--key-pass-file")
        opening.add_argument("--synthetic", action="store_true")
    args = parser.parse_args()
    try:
        seal(args) if args.action == "seal" else open_envelope(args)
    except (OSError, ValueError, subprocess.SubprocessError):
        print("Envelope operation failed; details withheld.", file=sys.stderr)
        return 1
    return 0


if __name__ == "__main__":
    sys.exit(main())
