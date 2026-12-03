# Copyright (c) 2023-present Plane Software, Inc. and contributors
# SPDX-License-Identifier: AGPL-3.0-only
# See the LICENSE file for details.

"""Check every named SMT obligation; solver errors, unknown or omitted answers fail."""
from pathlib import Path
import subprocess

for filename in ("document_routes.smt2", "attachment_candidates.smt2", "team_membership.smt2"):
    model = Path(__file__).with_name(filename)
    output = subprocess.run(["z3", str(model)], check=True, capture_output=True, text=True).stdout.splitlines()
    obligations = [line.split('"')[1] for line in model.read_text().splitlines() if line.startswith('(echo "')]
    if not obligations or len(output) != 2 * len(obligations):
        raise SystemExit(f"{filename}: unexpected solver transcript: {output!r}")
    for index, label in enumerate(obligations):
        result = output[2 * index + 1]
        if output[2 * index] != label or result != label.split()[0]:
            raise SystemExit(f"{filename}: {label}: {result}")
        print(label)
