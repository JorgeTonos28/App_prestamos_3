"""Build local staging images from exact Git commits. Never pushes or deploys."""

import argparse
from pathlib import Path
import re
import subprocess
import tarfile
import tempfile


def run(*args, **kwargs):
    return subprocess.run(args, check=True, **kwargs)


def source_archive(repo, sha, expected, dest):
    if not re.fullmatch(r"[0-9a-f]{40}", sha):
        raise ValueError("A full commit SHA is required")
    origin = run("git", "-C", str(repo), "remote", "get-url", "origin", capture_output=True, text=True).stdout.strip()
    if origin not in (f"https://github.com/JorgeTonos28/{expected}.git",
                      f"https://github.com/JorgeTonos28/{expected}",
                      f"git@github.com:JorgeTonos28/{expected}.git"):
        raise ValueError("Unexpected repository origin")
    actual = run("git", "-C", str(repo), "rev-parse", f"{sha}^{{commit}}", capture_output=True, text=True).stdout.strip()
    if actual != sha:
        raise ValueError("Commit mismatch")
    archive = dest.parent / (dest.name + ".tar")
    run("git", "-C", str(repo), "archive", "--format=tar", f"--output={archive}", sha)
    dest.mkdir()
    with tarfile.open(archive) as source:
        source.extractall(dest, filter="data")
    archive.unlink()


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    for kind in ("core", "presto"):
        parser.add_argument(f"--{kind}-repo", required=True, type=Path)
        parser.add_argument(f"--{kind}-sha", required=True)
    args = parser.parse_args()
    dockerfile = Path(__file__).resolve().with_name("Dockerfile")
    with tempfile.TemporaryDirectory(prefix="caona-staging-build-") as temp:
        for kind, repo_name in (("core", "caonalabs_web_portal"), ("presto", "App_prestamos_3")):
            sha = getattr(args, kind + "_sha")
            context = Path(temp) / kind
            source_archive(getattr(args, kind + "_repo"), sha, repo_name, context)
            run("docker", "build", "--platform", "linux/amd64", "--file", str(dockerfile),
                "--build-arg", f"APP_KIND={kind}", "--build-arg", f"SOURCE_SHA={sha}",
                "--tag", f"caona-staging/{kind}:{sha}", str(context))
            image_id = run("docker", "image", "inspect", "--format", "{{.Id}}",
                           f"caona-staging/{kind}:{sha}", capture_output=True, text=True).stdout.strip()
            print(f"Built local {kind} image {image_id} for {sha}", flush=True)


if __name__ == "__main__":
    main()
