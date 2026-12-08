#!/bin/bash

##################################
#                                #
# ZFS Rewrite                    #
# Copyright 2026 Andrew Zawadzki #
#                                #
# Licenced under GPLv2           #
#                                #
##################################
set -euo pipefail
# Record this process id, then replace the process with the rewrite script.
# The pid file is /tmp/zfs.rewrite/zfsrewrite.pid. exec keeps that pid.
DATA="/tmp/zfs.rewrite"
mkdir -p "$DATA"
echo $$ > "$DATA/zfsrewrite.pid"
PHP=/usr/bin/php
if [[ ! -x "$PHP" ]]; then
  PHP=php
fi
exec "$PHP" /usr/local/emhttp/plugins/zfs.rewrite/scripts/zfs-rewrite.php "$@"
