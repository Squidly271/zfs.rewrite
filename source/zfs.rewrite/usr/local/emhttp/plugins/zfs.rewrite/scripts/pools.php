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

require_once dirname(__DIR__) . '/include/common.php';

/**
 * Return one snapshot of every pool.
 *
 * GET has no arguments. The body is the pool name, allocated space, free space, and fragmentation. The page asks for this when Pool Information opens. Later messages do not refresh it.
 */
header('Content-Type: application/json; charset=utf-8');
echo json_encode(['ok' => true, 'pools' => zr_pool_rows()], JSON_UNESCAPED_SLASHES);
