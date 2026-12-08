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
 * Return the JSON status for one page load.
 *
 * GET root is the path selected on that tab. An empty root uses the saved path
 * for pool health. The body is zr_status().
 */
header('Content-Type: application/json; charset=utf-8');
echo json_encode(zr_status((string)($_GET['root'] ?? '')), JSON_UNESCAPED_SLASHES);
