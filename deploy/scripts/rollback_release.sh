#!/usr/bin/env bash
set +x
set -euo pipefail
umask 077
ulimit -c 0
SEC04_SCRIPT_DIR="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd -P)"
exec /usr/bin/python3 -I -B "${SEC04_SCRIPT_DIR}/../lib/controller.py" rollback "$@"
