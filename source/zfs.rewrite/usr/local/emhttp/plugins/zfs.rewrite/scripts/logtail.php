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

/**
 * Answer a log request.
 *
 * This plugin does not keep a log. The body is one plain-text line saying so.
 */
header('Content-Type: text/plain; charset=utf-8');
echo "A log is not kept.\n";