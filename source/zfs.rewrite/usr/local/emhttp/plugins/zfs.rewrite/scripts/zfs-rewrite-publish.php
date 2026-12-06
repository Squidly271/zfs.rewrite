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
