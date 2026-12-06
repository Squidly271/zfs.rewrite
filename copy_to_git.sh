#!/usr/bin/env bash
# Pull the live ZFS Rewrite plugin from Unraid over SSH into source/.
#
# SSH target resolution (the hostname is not tracked):
#   1. UNRAID_HOST, if set
#   2. ./.unraid-host at the repo root (one line, user@host)
#
# The Unraid key is used when UNRAID_SSH_KEY is set, or when
# ~/.ssh/id_unraid_baseline exists.
set -euo pipefail

ROOT="$(cd "$(dirname "$0")" && pwd)"
HOST_FILE="$ROOT/.unraid-host"
REMOTE_SRC="/usr/local/emhttp/plugins/zfs.rewrite"
LOCAL_DST="$ROOT/source/zfs.rewrite/usr/local/emhttp/plugins/zfs.rewrite"

if [ -n "${UNRAID_HOST:-}" ]; then
	:
elif [ -r "$HOST_FILE" ]; then
	UNRAID_HOST="$(sed -n '/^[[:space:]]*#/d; /^[[:space:]]*$/d; p; q' "$HOST_FILE" | tr -d '[:space:]')"
fi

if [ -z "${UNRAID_HOST:-}" ]; then
	cat >&2 <<-EOMSG
		No Unraid host configured.

		Set it one of two ways:
		  - export UNRAID_HOST=user@host
		  - echo user@host > $HOST_FILE
	EOMSG
	exit 1
fi

SSH_OPTS=(-o BatchMode=yes)
if [ -n "${UNRAID_SSH_KEY:-}" ]; then
	SSH_OPTS+=(-i "$UNRAID_SSH_KEY" -o IdentitiesOnly=yes)
elif [ -r "$HOME/.ssh/id_unraid_baseline" ]; then
	SSH_OPTS+=(-i "$HOME/.ssh/id_unraid_baseline" -o IdentitiesOnly=yes)
fi

echo "==> Pulling $UNRAID_HOST:$REMOTE_SRC -> source/"
rm -rf "$LOCAL_DST"
mkdir -p "$(dirname "$LOCAL_DST")"
scp -rq "${SSH_OPTS[@]}" "$UNRAID_HOST:$REMOTE_SRC" "$(dirname "$LOCAL_DST")/"

echo "==> Pruning macOS metadata"
find "$LOCAL_DST" -name ".DS_Store" -delete
find "$LOCAL_DST" -name "._*" -delete

# The installer lives in plugins/, not in the package tree.
rm -f "$LOCAL_DST/zfs.rewrite.plg"

echo "==> Normalizing permissions to 0755"
chmod -R 0755 "$LOCAL_DST"

echo "==> Done. Source tree updated at:"
echo "    $LOCAL_DST"
