#!/usr/bin/env sh
set -eu
python=$1
check=deployments/onlyoffice/check_markitdown.py
healthy() {
    "$python" -IB "$check" && { [ "$python" != "$PWD/.venv/bin/python" ] || [ -x .venv/bin/markitdown ]; }
}
if healthy >/dev/null 2>&1; then exit 0; fi
requirement='markitdown[pdf,docx,xlsx,pptx]==0.1.6'
if "$python" -Ic 'import os,sys,sysconfig; sys.exit(not (sys.prefix != sys.base_prefix and os.access(sysconfig.get_path("purelib"), os.W_OK)))' >/dev/null 2>&1; then
    if "$python" -m pip --version >/dev/null 2>&1; then
        "$python" -m pip install "$requirement"
        if healthy; then exit 0; fi
    fi
fi
if [ "$python" != "$PWD/.venv/bin/python" ]; then
    echo "Cannot repair the configured interpreter $python. Configure a writable virtualenv or unset PLANE_MARKITDOWN_PYTHON to use the managed .venv." >&2
    exit 1
fi
backup=
if [ -e .venv ] || [ -L .venv ]; then
    backup=$(mktemp -d "$PWD/.venv-backup.XXXXXXXX")
    mv .venv "$backup/.venv"
    echo "Preserved previous Python environment in $backup/.venv"
fi
if python3 -m venv .venv && "$python" -m pip install "$requirement" && "$python" -IB "$check"; then exit 0; fi
if [ -n "$backup" ]; then
    if [ -e .venv ]; then mv .venv "$backup/incomplete"; fi
    mv "$backup/.venv" .venv
fi
echo "MarkItDown installation failed. Check python3-venv and the pip output above." >&2
exit 1
