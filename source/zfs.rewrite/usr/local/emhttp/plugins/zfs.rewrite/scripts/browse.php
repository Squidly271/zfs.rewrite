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
 * Print one folder row for the Unraid file tree.
 *
 * The link rel ends in a slash because the file tree uses that to load the children.
 *
 * @param string $path Directory the row opens.
 * @param string $label Text shown for the row.
 * @return void
 */
function zr_browse_row(string $path, string $label): void
{
    $rel = htmlspecialchars(rtrim($path, '/') . '/', ENT_QUOTES, 'UTF-8');
    $text = htmlspecialchars($label, ENT_QUOTES, 'UTF-8');
    echo '<li class="directory collapsed"><a href="#" rel="' . $rel . '">' . $text . '</a></li>';
}

/**
 * List the folders the custom-path picker may open.
 *
 * POST dir is the folder to list. The picker root lists ZFS volumes only.
 * A folder is listed only when zr_browse_dir() accepts it, so /mnt/user, array disks, and anything outside the volumes never appear.
 * The body is the HTML list the Unraid file tree expects.
 */

header('Content-Type: text/html; charset=utf-8');
$requested = $_POST['dir'] ?? '/mnt';
$dir = zr_browse_dir(is_string($requested) ? $requested : '/mnt');
echo '<ul class="jqueryFileTree">';
if ($dir === null) {
    echo '<li>' . htmlspecialchars('That folder is not on a ZFS volume.', ENT_QUOTES, 'UTF-8') . '</li>';
    echo '</ul>';
    return;
}
$showParent = (($_POST['show_parent'] ?? '') === 'true');
if ($showParent && $dir !== '/mnt') {
    $parent = dirname($dir);
    if (zr_browse_dir($parent) === null) {
        $parent = '/mnt';
    }
    zr_browse_row($parent, '..');
}
if ($dir === '/mnt') {
    foreach (zr_zfs_volumes() as $volume) {
        zr_browse_row($volume, $volume);
    }
    echo '</ul>';
    return;
}
$names = scandir($dir, SCANDIR_SORT_NONE);
if ($names === false) {
    $names = [];
}
$dirs = [];
foreach ($names as $name) {
    if ($name === '.' || $name === '..') {
        continue;
    }
    $full = $dir . '/' . $name;
    if (zr_browse_dir($full) === null) {
        continue;
    }
    $dirs[] = $name;
}
natcasesort($dirs);
foreach ($dirs as $name) {
    zr_browse_row($dir . '/' . $name, $name);
}
echo '</ul>';
