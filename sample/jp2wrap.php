<?php
/*
  JPEG 2000 wrap tool (j2k codestream => jp2, or jph for an HTJ2K codestream)
  (c) 2026/11/27- yoya@awm.jp
*/

if (is_readable('vendor/autoload.php')) {
    require 'vendor/autoload.php';
} else {
    require_once 'IO/JPEG2000.php';
}

$options = getopt("f:i:a");

if ((isset($options['f']) === false) || (is_readable($options['f']) === false)) {
    fprintf(STDERR, "Usage: php jp2wrap.php -f <j2k_file> [-i <icc_file>] [-a] > <jp2_or_jph_file>\n");
    fprintf(STDERR, "    (an HTJ2K codestream is wrapped into JPH, a codestream with Part 2 extensions is not supported)\n");
    fprintf(STDERR, "    -i: embed ICC profile (default: sRGB, or greyscale for 1 or 2 components)\n");
    fprintf(STDERR, "    -a: the last component is alpha\n");
    exit(1);
}

$opts = array();
if (isset($options['i'])) {
    $opts['icc'] = file_get_contents($options['i']);
}
if (isset($options['a'])) {
    $opts['alpha'] = true;
}
try {
    echo IO_JPEG2000::buildJP2FromCodestream(file_get_contents($options['f']), $opts);
} catch (IO_JPEG2000_Exception $e) {
    fprintf(STDERR, "Error: %s\n", $e->getMessage());
    exit(1);
}

exit(0);
