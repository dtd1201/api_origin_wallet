#!/usr/bin/env bash
set +x
set -euo pipefail
umask 077
ulimit -c 0
SEC06_SCRIPT_DIR="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd -P)"
exec /usr/bin/python3 -I -B "${SEC06_SCRIPT_DIR}/../lib/simple_workflow.py" "$@"
