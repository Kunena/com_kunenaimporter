<?php

/**
 * Builds the installable package of Kunena Importer: dist/pkg_kunenaimporter-<version>.zip.
 *
 * php build/build.php
 *
 * @copyright   (C) 2008 - 2026 Kunena Team. All rights reserved.
 * @license     GNU General Public License version 3 or later
 */

$root = dirname(__DIR__);
$dist = $root . '/dist';

if (!class_exists(ZipArchive::class)) {
    fwrite(STDERR, "The zip extension of PHP is needed.\n");
    exit(1);
}

$manifest = simplexml_load_file($root . '/pkg_kunenaimporter.xml');
$version  = (string) $manifest->version;

if (!is_dir($dist) && !mkdir($dist, 0755, true)) {
    fwrite(STDERR, "Cannot create {$dist}.\n");
    exit(1);
}

/**
 * Add the files of folders to a zip, with their paths from $base.
 */
function addFolder(ZipArchive $zip, string $base, string $folder): void
{
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS));

    foreach ($iterator as $file) {
        if ($file->isFile()) {
            $zip->addFile($file->getPathname(), str_replace('\\', '/', substr($file->getPathname(), strlen($base) + 1)));
        }
    }
}

function makeZip(string $file, callable $fill): void
{
    $zip = new ZipArchive();

    if ($zip->open($file, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        fwrite(STDERR, "Cannot write {$file}.\n");
        exit(1);
    }

    $fill($zip);
    $zip->close();
}

$component = $dist . '/com_kunenaimporter.zip';
$plugin    = $dist . '/plg_authentication_kunenaimporter.zip';
$system    = $dist . '/plg_system_kunenaimporter.zip';
$package   = $dist . "/pkg_kunenaimporter-{$version}.zip";

makeZip($component, function (ZipArchive $zip) use ($root) {
    $base = $root . '/com_kunenaimporter';
    $zip->addFile($base . '/kunenaimporter.xml', 'kunenaimporter.xml');
    addFolder($zip, $base, $base . '/admin');
    addFolder($zip, $base, $base . '/media');
});

makeZip($plugin, function (ZipArchive $zip) use ($root) {
    $base = $root . '/plg_authentication_kunenaimporter';
    addFolder($zip, $base, $base);
});

makeZip($system, function (ZipArchive $zip) use ($root) {
    $base = $root . '/plg_system_kunenaimporter';
    addFolder($zip, $base, $base);
});

makeZip($package, function (ZipArchive $zip) use ($root, $component, $plugin, $system) {
    $zip->addFile($root . '/pkg_kunenaimporter.xml', 'pkg_kunenaimporter.xml');
    $zip->addFile($root . '/pkg_script.php', 'pkg_script.php');
    $zip->addFile($root . '/LICENSE', 'LICENSE');
    addFolder($zip, $root, $root . '/language');
    $zip->addFile($component, 'com_kunenaimporter.zip');
    $zip->addFile($plugin, 'plg_authentication_kunenaimporter.zip');
    $zip->addFile($system, 'plg_system_kunenaimporter.zip');
});

unlink($component);
unlink($plugin);
unlink($system);

echo "Built {$package}\n";
