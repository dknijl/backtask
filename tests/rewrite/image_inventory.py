# Copyright (c) 2023-present Plane Software, Inc. and contributors
# SPDX-License-Identifier: AGPL-3.0-only

"""List executable files and links in each layer and the final root of a docker save archive."""

import argparse
import hashlib
import json
from pathlib import PurePosixPath
import tarfile


def digest(stream):
    result = hashlib.sha256()
    for block in iter(lambda: stream.read(65536), b""):
        result.update(block)
    return result.hexdigest()


def layer_inventory(stream, current):
    entries = {}
    removals = set()
    opaque = set()
    replaced = set()
    with tarfile.open(fileobj=stream, mode="r|*") as layer:
        for member in layer:
            path = PurePosixPath(member.name)
            if path.name == ".wh..wh..opq":
                opaque.add(str(path.parent))
                continue
            if path.name.startswith(".wh."):
                removals.add(str(path.with_name(path.name[4:])))
                continue
            name = str(path)
            replaced.add(name)
            entries.pop(name, None)
            if member.issym() or member.islnk():
                entries[name] = {"kind": "symlink" if member.issym() else "hardlink", "target": member.linkname}
            elif member.isfile() and member.mode & 0o111:
                entries[name] = {"kind": "file", "mode": oct(member.mode), "sha256": digest(layer.extractfile(member))}

    for name in list(current):
        parents = {str(parent) for parent in PurePosixPath(name).parents}
        if name in replaced or name in removals or parents.intersection(removals | opaque):
            del current[name]
    current.update(entries)
    return entries


def image_inventory(path):
    with tarfile.open(path) as archive:
        [manifest] = json.load(archive.extractfile("manifest.json"))
        config = json.load(archive.extractfile(manifest["Config"]))
        current = {}
        layers = []
        for blob in manifest["Layers"]:
            entries = layer_inventory(archive.extractfile(blob), current)
            layers.append({"blob": blob, "entries": entries})
        return {"tags": manifest["RepoTags"], "config": manifest["Config"], "architecture": config["architecture"],
                "os": config["os"], "layers": layers, "filesystem": current}


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("image")
    parser.add_argument("output")
    args = parser.parse_args()
    with open(args.output, "w", encoding="utf-8") as destination:
        json.dump(image_inventory(args.image), destination, ensure_ascii=False)
