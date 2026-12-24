#!/usr/bin/env bash
set +x
set -euo pipefail
umask 077
ulimit -c 0
SEC05_SCRIPT_DIR="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd -P)"
exec /usr/bin/python3 -I -B "${SEC05_SCRIPT_DIR}/../lib/operator_workflow.py" validate "$@"
