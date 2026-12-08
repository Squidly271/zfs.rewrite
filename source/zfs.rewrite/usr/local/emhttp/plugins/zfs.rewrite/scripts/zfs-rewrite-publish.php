<?php

##################################
#                                #
# ZFS Rewrite                    #
# Copyright 2026 Andrew Zawadzki #
#                                #
# Licenced under GPLv2           #
#                                #
##################################
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$_SERVER['DOCUMENT_ROOT'] = '/usr/local/emhttp';

require_once dirname(__DIR__) . '/include/common.php';
require_once '/usr/local/emhttp/plugins/dynamix/include/publish.php';

/**
 * Publish page status on the zfsrewrite channel.
 *
 * The first message is sent before the first sleep. Each later pass waits
 * 30 seconds, checks the pid file, and publishes zr_status() for the saved root.
 * A pid file that names another process exits without deleting that pid.
 * publish() is called with a 60 second no-listener timeout. Because the check
 * happens only on publish, the process leaves about 90 to 120 seconds after
 * the last subscriber is gone.
 */
zr_publish_write_pid(getmypid());
register_shutdown_function('zr_publish_release');

while (true) {
    if (!zr_publish_claim()) {
        exit(0);
    }
    $payload = json_encode(zr_status(''), JSON_UNESCAPED_SLASHES);
    if ($payload !== false) {
        publish(ZR_PUBLISH_CHANNEL, $payload, 1, true, 60);
    }
    sleep(30);
}
