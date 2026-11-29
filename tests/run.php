<?php
/*
 * regression tests (no dependency)
 * usage: php tests/run.php
 *   IO_Bit is loaded from vendor/ (composer install) or include_path.
 */

$root = dirname(dirname(__FILE__));
if (is_readable($root.'/vendor/autoload.php')) {
    require_once $root.'/vendor/autoload.php';
}
set_include_path($root.PATH_SEPARATOR.get_include_path());
require_once 'IO/JPEG2000.php';

$failed = 0;
$passed = 0;

function check($name, $expect, $actual) {
    global $failed, $passed;
    if ($expect === $actual) {
        $passed++;
        return;
    }
    $failed++;
    echo "FAIL: $name".PHP_EOL;
    echo "  expect: ".var_export($expect, true).PHP_EOL;
    echo "  actual: ".var_export($actual, true).PHP_EOL;
}

function marker($code, $payload) {
    return pack('nn', $code, strlen($payload) + 2).$payload;
}
function box($type, $content, $xl = false) {
    if ($xl) {
        return pack('N', 1).$type.pack('NN', 0, strlen($content) + 16).$content;
    }
    return pack('N', strlen($content) + 8).$type.$content;
}
// minimal codestream: $csiz components, 1 tile, 2 tile-parts ($psot false: Psot of the last tile-part is 0)
function codestream($csiz = 3, $psot = true) {
    $siz = pack('nNNNNNNNNn', 0, 64, 48, 0, 0, 64, 48, 0, 0, $csiz).str_repeat("\x07\x01\x01", $csiz);
    $cod = "\x01\x00\x00\x01\x01".  "\x01\x04\x04\x00\x01"."\x77\x88";  // precincts, LRCP, 1 layer, MCT, 1 level, 5-3
    $qcd = "\x40"."\x40\x48\x48\x50";  // no quantization, guard 2, 4 exponents
    $coc = (($csiz < 257) ? "\x01" : "\x01\x00")."\x00"."\x01\x04\x04\x00\x00";
    $data = "\xFF\x4F".marker(0xFF51, $siz).marker(0xFF52, $cod).marker(0xFF5C, $qcd).marker(0xFF53, $coc).
        marker(0xFF64, "\x00\x01comment");
    $tp1 = "\xFF\x93".'abcd';
    $tp2 = "\xFF\x93".'efghij';
    $data .= marker(0xFF90, pack('nNCC', 0, 12 + strlen($tp1), 0, 2)).$tp1;
    $data .= marker(0xFF90, pack('nNCC', 0, $psot ? 12 + strlen($tp2) : 0, 1, 2)).$tp2;
    return $data."\xFF\xD9";
}

/*
 * codestream
 */
$data = codestream();
$cs = new IO_JPEG2000_Codestream();
$cs->parse($data);
check('no warnings', array(), $cs->warnings);
check('main header markers', array('SOC', 'SIZ', 'COD', 'QCD', 'COC', 'COM'),
      array_map(function($m) { return $m['name']; }, $cs->mainHeader));
$siz = $cs->getMarker('SIZ')['fields'];
check('SIZ', array(64, 48, 3, 8), array($siz['Xsiz'], $siz['Ysiz'], $siz['Csiz'], ($siz['Components'][0]['Ssiz'] & 0x7F) + 1));
$cod = $cs->getMarker('COD')['fields'];
check('COD precincts', array(array('PPx' => 7, 'PPy' => 7), array('PPx' => 8, 'PPy' => 8)), $cod['PrecinctSizes']);
check('COD code-block', array(1, 4, 4, 1), array($cod['Levels'], $cod['xcb'], $cod['ycb'], $cod['Transformation']));
$qcd = $cs->getMarker('QCD')['fields'];
check('QCD', array(0, 2, array(8, 9, 9, 10)), array($qcd['Style'], $qcd['GuardBits'],
      array_map(function($s) { return $s['Exponent']; }, $qcd['StepSizes'])));
check('COM', array('comment'), $cs->getComments());
check('tile-parts', array('abcd', 'efghij'), array($cs->tileParts[0]['data'], $cs->tileParts[1]['data']));
check('EOC', true, $cs->eoc);
check('rebuild', $data, $cs->build());
// build from fields
foreach ($cs->mainHeader as $idx => $m) {
    $cs->mainHeader[$idx]['data'] = null;
}
check('rebuild from fields', $data, $cs->build());

// Psot recalculated after a tile-part header change
$cs->tileParts[0]['markers'] = array($cs->tileParts[0]['markers'][0],
    array('marker' => 0xFF64, 'name' => 'COM', 'offset' => null, 'data' => "\x00\x01xyz", 'fields' => null),
    $cs->tileParts[0]['markers'][1]);
$cs2 = new IO_JPEG2000_Codestream();
$cs2->parse($cs->build());
check('Psot recalculated', array(array(), 12 + 9 + 6, 'abcd'),
      array($cs2->warnings, $cs2->tileParts[0]['markers'][0]['fields']['Psot'], $cs2->tileParts[0]['data']));

// comments
$cs->removeComments();
$cs->addComment('new');
$cs2->parse($cs->build());
check('comment replaced', array('new'), $cs2->getComments());

// Psot 0 (the last tile-part extends to EOC)
$data = codestream(3, false);
$cs->parse($data);
check('Psot 0', array(array(), 'efghij', true), array($cs->warnings, $cs->tileParts[1]['data'], $cs->eoc));
check('Psot 0 rebuild', $data, $cs->build());

// Csiz >= 257: component index is 2 bytes
$data = codestream(300);
$cs->parse($data);
check('Csiz 300 COC', array(array(), 256), array($cs->warnings, $cs->getMarker('COC')['fields']['Ccoc']));
check('Csiz 300 rebuild', $data, $cs->build());

// truncated
$cs->parse(substr(codestream(), 0, -5));
check('truncated warnings', true, count($cs->warnings) > 0);

/*
 * JP2 boxes
 */
$ihdr = box('ihdr', pack('NNnCCCC', 48, 64, 3, 7, 7, 0, 0));
$colr = box('colr', "\x01\x00\x00".pack('N', 16));
$res = box('res ', box('resc', pack('nnnncc', 3937, 1, 3937, 1, 0, 0)));
$jp2 = IO_JPEG2000::JP2_SIGNATURE.box('ftyp', 'jp2 '.pack('N', 0).'jp2 ').box('jp2h', $ihdr.$colr.$res).
    box('xml ', '<x/>').box('jp2c', codestream());
$j = new IO_JPEG2000();
$j->parse($jp2);
check('jp2 no warnings', array(), $j->warnings);
check('jp2 boxes', array('jP  ', 'ftyp', 'jp2h', 'xml ', 'jp2c'), array_map(function($b) { return $b->type; }, $j->boxes));
check('ihdr', array(48, 64, 3), array($j->find('jp2h/ihdr')->fields['HEIGHT'], $j->find('jp2h/ihdr')->fields['WIDTH'], $j->find('jp2h/ihdr')->fields['NC']));
$info = $j->getInfo();
check('info', array('JP2', 'sRGB', 64, 48, '100.00x100.00 dpi'),
      array($info['Format'], $info['ColourSpace'], $info['Width'], $info['Height'], $info['CaptureResolution']));
check('jp2 rebuild', $jp2, $j->build());
foreach ($j->find('jp2h')->boxes as $b) {
    if (! is_null($b->fields)) {
        $b->data = null;
    }
}
check('jp2 rebuild from fields', $jp2, $j->build());

// ICC profile
$icc = str_repeat("\x01", 128);
$j->setICCProfile($icc);
$j2 = new IO_JPEG2000();
$j2->parse($j->build());
check('ICC set', array($icc, 2), array($j2->getICCProfile(), $j2->find('jp2h/colr')->fields['METH']));
$j2->setEnumColourSpace(17);
$j2->parse($j2->build());
check('enum colour space', array(null, 17), array($j2->getICCProfile(), $j2->find('jp2h/colr')->fields['EnumCS']));

// XLBox and LBox 0
$jp2 = IO_JPEG2000::JP2_SIGNATURE.box('ftyp', 'jp2 '.pack('N', 0).'jp2 ', true).box('jp2h', $ihdr.$colr).
    pack('N', 0).'jp2c'.codestream();
$j->parse($jp2);
check('XLBox, LBox 0', array(array(), 16, true), array($j->warnings, $j->boxes[1]->headerLength, $j->boxes[3]->lboxZero));
check('XLBox, LBox 0 rebuild', $jp2, $j->build());

// truncated box
$j->parse(substr($jp2, 0, 45));
check('truncated box', true, count($j->warnings) > 0);

// wrap a codestream
$j->parse(IO_JPEG2000::buildJP2FromCodestream(codestream(4), array('alpha' => true)));
$info = $j->getInfo();
check('wrap', array(array(), 'sRGB', 'opacity', 4, 7), array($j->warnings, $info['ColourSpace'], $info['Alpha'],
      $j->find('jp2h/ihdr')->fields['NC'], $j->find('jp2h/ihdr')->fields['BPC']));
check('wrap codestream', codestream(4), $j->getCodestream()->build());

// not JPEG 2000
try {
    $j->parse('GIF89a');
    check('not JPEG 2000 throws', true, false);
} catch (IO_JPEG2000_Exception $e) {
    check('not JPEG 2000 throws', true, true);
}

/*
 * test files: parse -> build is byte exact
 */
foreach (glob($root.'/test/*.{jp2,j2k}', GLOB_BRACE) as $file) {
    $data = file_get_contents($file);
    $j = new IO_JPEG2000();
    $j->parse($data);
    check(basename($file).' warnings', array(), array_merge($j->warnings, $j->getCodestream()->warnings));
    check(basename($file).' rebuild', true, $j->build() === $data);
}

/*
 * synthetic test data (tests/data, made by tests/data/make.php)
 */
function checkThrows($name, $pattern, $func) {
    try {
        $func();
        check($name, "exception matching $pattern", 'no exception');
    } catch (Exception $e) {
        check($name, 1, preg_match($pattern, get_class($e).': '.$e->getMessage()));
    }
}

// runs php with the same include_path; [exit status, stdout, stderr] (exit -1 on timeout)
function runPHP($args, $timeout = 60) {
    global $root;
    $cmd = array_merge(array(PHP_BINARY, '-d', 'include_path='.get_include_path(), '-d', 'error_reporting=E_ALL',
                             '-d', 'display_errors=stderr', '-d', 'log_errors=0'), $args);
    $proc = proc_open($cmd, array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes, $root);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    $out = $err = '';
    $start = microtime(true);
    while (true) {
        $out .= stream_get_contents($pipes[1]);
        $err .= stream_get_contents($pipes[2]);
        $status = proc_get_status($proc);
        if (! $status['running']) {
            $out .= stream_get_contents($pipes[1]);
            $err .= stream_get_contents($pipes[2]);
            proc_close($proc);
            return array($status['exitcode'], $out, $err);
        }
        if (microtime(true) - $start > $timeout) {
            proc_terminate($proc, 9);
            proc_close($proc);
            return array(-1, $out, $err."timeout");
        }
        usleep(10000);
    }
}

function parseJ2($data) {
    $j = new IO_JPEG2000();
    $j->parse($data);
    return $j;
}
// box tree as nested types
function boxTree($boxes) {
    $tree = array();
    foreach ($boxes as $box) {
        $tree[] = is_null($box->boxes) ? $box->type : array($box->type => boxTree($box->boxes));
    }
    return $tree;
}
function markerNames($markers) {
    return array_map(function ($m) { return $m['name']; }, $markers);
}
// drop data so that build() makes boxes and markers from fields (where it can)
function dropData($j) {
    $walk = function ($boxes) use (&$walk) {
        foreach ($boxes as $box) {
            if (! is_null($box->boxes)) {
                $walk($box->boxes);
            } elseif (! is_null($box->fields) && ! in_array($box->type, array('pclr', 'cmap', 'ulst'), true)) {
                $box->data = null;
            }
        }
    };
    if ($j->isJP2()) {
        $walk($j->boxes);
    }
    $cs = $j->getCodestream();
    $buildable = array('SIZ', 'COD', 'COC', 'QCD', 'QCC', 'RGN', 'COM', 'SOT');
    foreach ($cs->mainHeader as $i => $m) {
        if (in_array($m['name'], $buildable, true)) {
            $cs->mainHeader[$i]['data'] = null;
        }
    }
    foreach ($cs->tileParts as $i => $tp) {
        foreach ($tp['markers'] as $k => $m) {
            if (in_array($m['name'], $buildable, true)) {
                $cs->tileParts[$i]['markers'][$k]['data'] = null;
            }
        }
    }
}
function dumpJ2($j, $opts) {
    ob_start();
    try {
        $j->dump($opts);
        $err = null;
    } catch (Throwable $e) {
        $err = get_class($e).': '.$e->getMessage();
    }
    return array(ob_get_clean(), $err);
}

$dataDir = dirname(__FILE__).'/data';
require_once $dataDir.'/make.php';
$madeFiles = makeFiles();
foreach ($madeFiles as $name => $bytes) {
    check("data $name is made by make.php", md5($bytes), md5_file("$dataDir/$name"));
}
$names = array_keys($madeFiles);
sort($names);
check("data files", $names, array_values(array_diff(array_map('basename', glob("$dataDir/*")), array('make.php'))));
$validFiles = array('full.jp2', 'xlbox.jp2', 'raw.j2k', 'ht.jph', 'part2.jpx');

// full.jp2: boxes
$full = file_get_contents("$dataDir/full.jp2");
$j = parseJ2($full);
check("full.jp2 warnings", array(array(), array()), array($j->warnings, $j->getCodestream()->warnings));
check("full.jp2 box tree", array('jP  ', 'ftyp', array('jp2h' => array('ihdr', 'bpcc', 'colr', 'colr', 'pclr', 'cmap', 'cdef',
                                                                      array('res ' => array('resc', 'resd')))),
                                 'xml ', 'uuid', array('uinf' => array('ulst', 'url ')), 'free', 'jp2c'),
      boxTree($j->boxes));
$uuid = '0123456789abcdeffedcba9876543210';
$colrs = $j->findAll('jp2h/colr');
$icc = substr($colrs[1]->data, 3);
check("full.jp2 box fields", array(
        'jP  ' => array('Signature' => 0x0D0A870A),
        'ftyp' => array('BR' => 'jp2 ', 'MinV' => 0, 'CL' => array('jp2 ', 'jpx ')),
        'ihdr' => array('HEIGHT' => 3, 'WIDTH' => 5, 'NC' => 3, 'BPC' => 0xFF, 'C' => 7, 'UnkC' => 0, 'IPR' => 1),
        'bpcc' => array('BPC' => array(7, 7, 0x87)),
        'colr' => array(array('METH' => 1, 'PREC' => 0, 'APPROX' => 0, 'EnumCS' => 16),
                        array('METH' => 2, 'PREC' => -1, 'APPROX' => 1, 'ICC' => $icc)),
        'pclr' => array('NE' => 2, 'NPC' => 2, 'B' => array(7, 0x8F), 'Entries' => array(array(0x10, 0x1234), array(0x20, 0xFFFF))),
        'cmap' => array('Channels' => array(array('CMP' => 0, 'MTYP' => 1, 'PCOL' => 0), array('CMP' => 0, 'MTYP' => 1, 'PCOL' => 1),
                                            array('CMP' => 1, 'MTYP' => 0, 'PCOL' => 0))),
        'cdef' => array('Channels' => array(array('Cn' => 0, 'Typ' => 0, 'Asoc' => 1), array('Cn' => 1, 'Typ' => 0, 'Asoc' => 2),
                                            array('Cn' => 2, 'Typ' => 1, 'Asoc' => 0))),
        'resc' => array('VR_N' => 3937, 'VR_D' => 1, 'HR_N' => 7874, 'HR_D' => 2, 'VR_E' => 0, 'HR_E' => 0),
        'resd' => array('VR_N' => 1181, 'VR_D' => 1, 'HR_N' => 11811, 'HR_D' => 10, 'VR_E' => 1, 'HR_E' => 0),
        'xml ' => array('XML' => '<?xml version="1.0"?><x/>'),
        'uuid' => array('UUID' => $uuid, 'Data' => 'uuid data'),
        'ulst' => array('UUIDs' => array($uuid)),
        'url ' => array('VERS' => 0, 'FLAG' => 1, 'LOC' => 'http://example.com/'),
        'free' => null),
      array('jP  ' => $j->find('jP  ')->fields, 'ftyp' => $j->find('ftyp')->fields, 'ihdr' => $j->find('jp2h/ihdr')->fields,
            'bpcc' => $j->find('jp2h/bpcc')->fields, 'colr' => array($colrs[0]->fields, $colrs[1]->fields),
            'pclr' => $j->find('jp2h/pclr')->fields, 'cmap' => $j->find('jp2h/cmap')->fields, 'cdef' => $j->find('jp2h/cdef')->fields,
            'resc' => $j->find('jp2h/res /resc')->fields, 'resd' => $j->find('jp2h/res /resd')->fields,
            'xml ' => $j->find('xml ')->fields, 'uuid' => $j->find('uuid')->fields, 'ulst' => $j->find('uinf/ulst')->fields,
            'url ' => $j->find('uinf/url ')->fields, 'free' => $j->find('free')->fields));
check("full.jp2 ICC profile", array(128, 'mntr', 'RGB ', $icc), array(strlen($icc), substr($icc, 12, 4), substr($icc, 16, 4), $j->getICCProfile()));
check("full.jp2 free box data", 'unknown box', $j->find('free')->data);
$res = $j->find('jp2h/res /resd')->resolutionDPI();
check("full.jp2 resd dpi", array(11811 / 10 * 0.0254, 1181 * 10 * 0.0254), array($res['Horizontal'], $res['Vertical']));
check("full.jp2 box offsets", array(0, 12, 36, 44), array($j->boxes[0]->offset, $j->boxes[1]->offset, $j->boxes[2]->offset,
                                                         $j->find('jp2h/ihdr')->offset));
$jp2c = $j->find('jp2c');
check("full.jp2 jp2c", array(strlen($full) - strlen(fullCodestream()) - 8, strlen(fullCodestream()) + 8, fullCodestream()),
      array($jp2c->offset, $jp2c->length, $jp2c->data));

// full.jp2: codestream
$cs = $j->getCodestream();
check("codestream main header", array('SOC', 'SIZ', 'CAP', 'COD', 'COC', 'QCD', 'QCC', 'RGN', 'POC', 'TLM', 'CRG', 'PPM', '0xFF6F', 'COM', 'COM'),
      markerNames($cs->mainHeader));
$h = array();
foreach ($cs->mainHeader as $m) {
    $h[$m['name']][] = $m;
}
check("SIZ", array('Rsiz' => 0, 'Xsiz' => 5, 'Ysiz' => 3, 'XOsiz' => 0, 'YOsiz' => 0, 'XTsiz' => 3, 'YTsiz' => 3,
                   'XTOsiz' => 0, 'YTOsiz' => 0, 'Csiz' => 3,
                   'Components' => array(array('Ssiz' => 7, 'XRsiz' => 1, 'YRsiz' => 1), array('Ssiz' => 7, 'XRsiz' => 1, 'YRsiz' => 1),
                                         array('Ssiz' => 0x87, 'XRsiz' => 2, 'YRsiz' => 2))), $h['SIZ'][0]['fields']);
check("CAP", array('Pcap' => 0x00020000, 'Ccap' => array(3)), $h['CAP'][0]['fields']);
check("COD", array('Scod' => 7, 'ProgressionOrder' => 2, 'Layers' => 2, 'MCT' => 1, 'Levels' => 1, 'xcb' => 3, 'ycb' => 2,
                   'CodeBlockStyle' => 0, 'Transformation' => 1,
                   'PrecinctSizes' => array(array('PPx' => 5, 'PPy' => 6), array('PPx' => 7, 'PPy' => 8))), $h['COD'][0]['fields']);
check("COC", array('Ccoc' => 2, 'Scoc' => 0, 'Levels' => 0, 'xcb' => 4, 'ycb' => 4, 'CodeBlockStyle' => 0x40, 'Transformation' => 0),
      $h['COC'][0]['fields']);
check("QCD", array('Style' => 2, 'GuardBits' => 2, 'StepSizes' => array(array('Exponent' => 8, 'Mantissa' => 1000),
      array('Exponent' => 9, 'Mantissa' => 0), array('Exponent' => 9, 'Mantissa' => 2047), array('Exponent' => 10, 'Mantissa' => 5))),
      $h['QCD'][0]['fields']);
check("QCC", array('Cqcc' => 1, 'Style' => 0, 'GuardBits' => 1, 'StepSizes' => array(array('Exponent' => 9), array('Exponent' => 10),
      array('Exponent' => 10), array('Exponent' => 11))), $h['QCC'][0]['fields']);
check("RGN", array('Crgn' => 2, 'Srgn' => 0, 'SPrgn' => 5), $h['RGN'][0]['fields']);
check("POC", array('Changes' => array(array('RSpoc' => 0, 'CSpoc' => 0, 'LYEpoc' => 1, 'REpoc' => 2, 'CEpoc' => 3, 'Ppoc' => 1))),
      $h['POC'][0]['fields']);
$tpLengths = array();
foreach ($cs->tileParts as $i => $tp) {
    $tpLengths[] = (isset($cs->tileParts[$i + 1]) ? $cs->tileParts[$i + 1]['offset'] : $jp2c->offset + $jp2c->length - 2) - $tp['offset'];
}
check("TLM (lengths of the tile-parts)", array('Ztlm' => 0, 'Stlm' => 0x50,
      'TileParts' => array(array('Ttlm' => 0, 'Ptlm' => $tpLengths[0]), array('Ttlm' => 0, 'Ptlm' => $tpLengths[1]),
                           array('Ttlm' => 1, 'Ptlm' => $tpLengths[2]))), $h['TLM'][0]['fields']);
check("CRG", array('Components' => array(array('Xcrg' => 0, 'Ycrg' => 0), array('Xcrg' => 32768, 'Ycrg' => 0),
                                         array('Xcrg' => 0, 'Ycrg' => 32768))), $h['CRG'][0]['fields']);
check("PPM and unknown marker kept as bytes", array(array(0xFF60, "\x00rawppm", null), array(0xFF6F, "\x01\x02\x03", null)),
      array(array($h['PPM'][0]['marker'], $h['PPM'][0]['data'], $h['PPM'][0]['fields']),
            array($h['0xFF6F'][0]['marker'], $h['0xFF6F'][0]['data'], $h['0xFF6F'][0]['fields'])));
check("COM", array(array('Rcom' => 1, 'Ccom' => 'synthetic codestream'), array('Rcom' => 0, 'Ccom' => "\x01\x02\x03")),
      array($h['COM'][0]['fields'], $h['COM'][1]['fields']));
check("comments", array('synthetic codestream', "\x01\x02\x03"), $cs->getComments());
check("tile-parts", array(array('SOT', 'PLT', 'SOD'), array('SOT', 'COD', 'COM', 'SOD'), array('SOT', 'SOD')),
      array_map(function ($tp) { return markerNames($tp['markers']); }, $cs->tileParts));
check("tile-part SOT", array(array('Isot' => 0, 'Psot' => $tpLengths[0], 'TPsot' => 0, 'TNsot' => 2),
                             array('Isot' => 0, 'Psot' => $tpLengths[1], 'TPsot' => 1, 'TNsot' => 2),
                             array('Isot' => 1, 'Psot' => 0, 'TPsot' => 0, 'TNsot' => 1)),
      array_map(function ($tp) { return $tp['markers'][0]['fields']; }, $cs->tileParts));
check("tile-part data", array(dummyBitstream(9, 1), dummyBitstream(4, 2), dummyBitstream(7, 3)),
      array_map(function ($tp) { return $tp['data']; }, $cs->tileParts));
check("tile-part header markers", array("\x00\x05\x06", array('Rcom' => 1, 'Ccom' => 'tile comment'), 1),
      array($cs->tileParts[0]['markers'][1]['data'], $cs->tileParts[1]['markers'][2]['fields'],
            $cs->tileParts[1]['markers'][1]['fields']['Layers']));
check("EOC", array(true, ''), array($cs->eoc, $cs->trailing));

check("full.jp2 info", array('Format' => 'JP2', 'Compatibility' => 'jp2 ,jpx ', 'ColourSpace' => 'sRGB', 'Palette' => '2 entries',
      'Alpha' => 'opacity', 'CaptureResolution' => '100.00x100.00 dpi',
      'DisplayResolution' => sprintf('%.2fx%.2f dpi', 11811 / 10 * 0.0254, 11810 * 0.0254),
      'OtherBoxes' => 'xml ,uuid,uinf,free', 'Profile' => '0x0000',
      'Capabilities' => 'Part 15 (HTONLY SINGLEHT RGNFREE HOMOGENEOUS HTREV MAGB 11)', 'Width' => 5, 'Height' => 3,
      'Components' => array(array('Depth' => 8, 'Signed' => 0, 'XRsiz' => 1, 'YRsiz' => 1), array('Depth' => 8, 'Signed' => 0, 'XRsiz' => 1, 'YRsiz' => 1),
                            array('Depth' => 8, 'Signed' => 1, 'XRsiz' => 2, 'YRsiz' => 2)),
      'TileWidth' => 3, 'TileHeight' => 3, 'Tiles' => 2, 'Progression' => 'RPCL', 'Layers' => 2, 'MCT' => 1, 'Levels' => 1,
      'CodeBlock' => '32x16', 'Wavelet' => '5-3 reversible', 'SOP' => 1, 'EPH' => 1, 'Quantization' => 'scalar expounded',
      'TileParts' => 3, 'Comments' => array('synthetic codestream', "\x01\x02\x03")), $j->getInfo());

// xlbox.jp2, raw.j2k
$j = parseJ2(file_get_contents("$dataDir/xlbox.jp2"));
check("xlbox.jp2", array(array(), array('jP  ', 'ftyp', array('jp2h' => array('ihdr', 'colr')), 'jp2c'), array(8, 16, 16, 8),
                         array(false, false, false, true), rawCodestream()),
      array($j->warnings, boxTree($j->boxes), array_map(function ($b) { return $b->headerLength; }, $j->boxes),
            array_map(function ($b) { return $b->lboxZero; }, $j->boxes), $j->find('jp2c')->data));
$info = $j->getInfo();
check("xlbox.jp2 info", array('JP2', 'greyscale', 4, 2, 'scalar derived', 1, array('raw j2k')),
      array($info['Format'], $info['ColourSpace'], $info['Width'], $info['Height'], $info['Quantization'], $info['TileParts'], $info['Comments']));
$j = parseJ2(file_get_contents("$dataDir/raw.j2k"));
$cs = $j->getCodestream();
check("raw.j2k", array(false, array(), array('SOC', 'SIZ', 'COD', 'QCD', 'COM'), 1, true,
                       array('Style' => 1, 'GuardBits' => 1, 'StepSizes' => array(array('Exponent' => 13, 'Mantissa' => 100))),
                       array('Ssiz' => 11, 'XRsiz' => 1, 'YRsiz' => 1), dummyBitstream(11, 4)),
      array($j->isJP2(), $cs->warnings, markerNames($cs->mainHeader), count($cs->tileParts), $cs->eoc,
            $cs->getMarker('QCD')['fields'], $cs->getMarker('SIZ')['fields']['Components'][0], $cs->tileParts[0]['data']));
$info = $j->getInfo();
check("raw.j2k info", array('J2K (codestream)', 'LRCP', '9-7 irreversible', '16x16', 2, array(array('Depth' => 12, 'Signed' => 0, 'XRsiz' => 1, 'YRsiz' => 1))),
      array($info['Format'], $info['Progression'], $info['Wavelet'], $info['CodeBlock'], $info['Levels'], $info['Components']));
check("raw.j2k no boxes", array(array(), null, null), array($j->findAll('jp2h/colr'), $j->find('jp2h'), $j->getICCProfile()));

// ht.jph: JPH, colr with the parameterized colourspace (METH 5)
$j = parseJ2(file_get_contents("$dataDir/ht.jph"));
check("ht.jph", array(array(), array(), array('jP  ', 'ftyp', array('jp2h' => array('ihdr', 'colr')), 'jp2c'),
                      array('METH' => 5, 'PREC' => 0, 'APPROX' => 0, 'COLPRIMS' => 9, 'TRANSFC' => 16, 'MATCOEFFS' => 9,
                            'VIDFRNG' => 1, 'VIDFRNG_RSVD' => 0), htCodestream()),
      array($j->warnings, $j->getCodestream()->warnings, boxTree($j->boxes), $j->find('jp2h/colr')->fields, $j->find('jp2c')->data));
$info = $j->getInfo();
check("ht.jph info", array('JPH', 'jph ', 'H.273 COLPRIMS:9(BT.2020) TRANSFC:16(SMPTE ST 2084 (PQ)) MATCOEFFS:9(BT.2020 non-constant) VIDFRNG:1'),
      array($info['Format'], $info['Compatibility'], $info['ColourSpace']));
// part2.jpx: JPX superboxes (T.801 Annex M), a codestream with Part 2 extensions
$j = parseJ2(file_get_contents("$dataDir/part2.jpx"));
check("part2.jpx", array(array(), array(), array('jP  ', 'ftyp', 'rreq', array('jp2h' => array('ihdr', 'colr')), array('grp ' => array('xml ')),
                                                 array('comp' => array('copt', 'inst')), array('drep' => array('gtso')), array('jclx' => array('jlxi')),
                                                 'jp2c', array('j2cx' => array('j2ci', 'jp2c'))),
                         array('XML' => '<g/>'), part2Codestream(), rawCodestream()),
      array($j->warnings, $j->getCodestream()->warnings, boxTree($j->boxes), $j->find('grp /xml ')->fields,
            $j->getCodestream()->build(), $j->find('j2cx/jp2c')->codestream->build()));
$info = $j->getInfo();
check("part2.jpx info", array('JPX', 'rreq,grp ,comp,drep,jclx,j2cx',
                              '0x8061 (Part 2: variable DC offset, arbitrary decomposition style, arbitrary transformation kernel)', 2, 'ATK index 2'),
      array($info['Format'], $info['OtherBoxes'], $info['Profile'], $info['Levels'], $info['Wavelet']));
// EP of the enumerated method (T.801 M.11.7.4): CIELab, CIEJab
$ep = pack('N7', 100, 0, 255, 128, 255, 128, 0x00443530);
$colr = IO_JPEG2000_Box::parseContent('colr', "\x01\x00\x00".pack('N', 14).$ep);
$box = new IO_JPEG2000_Box('colr', $colr);
check("colr CIELab EP", array(array('METH' => 1, 'PREC' => 0, 'APPROX' => 0, 'EnumCS' => 14, 'EP' => $ep), "\x01\x00\x00".pack('N', 14).$ep,
                              'METH:1 PREC:0 APPROX:0 EnumCS:14(CIELab) EP:RL:100 OL:0 RA:255 OA:128 RB:255 OB:128 IL:0x00443530'),
      array($colr, $box->buildContent(), $box->fieldsString()));
$box = new IO_JPEG2000_Box('colr', IO_JPEG2000_Box::parseContent('colr', "\x01\x00\x00".pack('N', 19).pack('N6', 100, 0, 255, 128, 255, 128)));
check("colr CIEJab EP", 'METH:1 PREC:0 APPROX:0 EnumCS:19(CIEJab) EP:RJ:100 OJ:0 RA:255 OA:128 RB:255 OB:128', $box->fieldsString());
checkThrows("colr sRGB with extra bytes", '/^IO_JPEG2000_Exception: colr box has 1 extra bytes$/',
            function () { IO_JPEG2000_Box::parseContent('colr', "\x01\x00\x00".pack('N', 16)."\x00"); });
$box = new IO_JPEG2000_Box('colr', IO_JPEG2000_Box::parseContent('colr', "\x05\x00\x00".pack('nnn', 1, 13, 0)));
check("colr METH 5 of a wrong length kept as Data", 'METH:5 PREC:0 APPROX:0 Data:6 bytes', $box->fieldsString());
$box = new IO_JPEG2000_Box('colr', array('METH' => 1, 'PREC' => 0, 'APPROX' => 0, 'EnumCS' => 25));
check("colr scRGB (T.801 Table M.25)", 'METH:1 PREC:0 APPROX:0 EnumCS:25(scRGB)', $box->fieldsString());
// XTsiz 0 (not allowed, T.800 Table A.9): getInfo() has no Tiles instead of dividing by zero
$j = parseJ2(substr_replace(rawCodestream(), pack('N', 0), 2 + 4 + 2 + 16, 4));
try {
    $info = $j->getInfo();
    $err = null;
} catch (Throwable $e) {
    $info = array();
    $err = get_class($e).': '.$e->getMessage();
}
check("getInfo with XTsiz 0", array(null, 0, false), array($err, $info['TileWidth'], isset($info['Tiles'])));

// Part 2: a DFS index in Levels (T.801 Table A.9), an ATK index in Transformation (T.801 Table A.10)
$cs = new IO_JPEG2000_Codestream();
$cs->parse(part2Codestream());
$coc = $cs->getMarker('COC')['fields'];
check("Part 2 COC with a DFS index", array(array(), 0x81, array(array('PPx' => 7, 'PPy' => 7), array('PPx' => 8, 'PPy' => 8), array('PPx' => 8, 'PPy' => 8)), 2),
      array($cs->warnings, $coc['Levels'], $coc['PrecinctSizes'], $coc['Transformation']));
check("Part 2 rebuild", md5(part2Codestream()), md5($cs->build()));
foreach ($cs->mainHeader as $i => $m) {
    if (in_array($m['name'], array('COD', 'COC'), true)) {
        $cs->mainHeader[$i]['data'] = null;
    }
}
check("Part 2 rebuild from fields", md5(part2Codestream()), md5($cs->build()));
$info = $cs->getInfo();
check("Part 2 info", array(2, 'ATK index 2'), array($info['Levels'], $info['Wavelet']));
ob_start();
$cs->dump();
$out = ob_get_clean();
check("Part 2 dump", array(1, 1), array(substr_count($out, "    Levels:2 CodeBlock:64x64 CodeBlockStyle:0x00 Transformation:2 (ATK index 2)\n"),
                                        substr_count($out, "    Levels:129 (DFS index 1) CodeBlock:64x64 CodeBlockStyle:0x00 Transformation:2 (ATK index 2)\n")));
check("Part 2 marker names (T.801 Table A.19)", array(array('SOC', 'SIZ', 'DCO', 'DFS', 'ATK', 'COD', 'COC', 'QCD'), array('SOT', 'RLT', 'SOD')),
      array(markerNames($cs->mainHeader), markerNames($cs->tileParts[0]['markers'])));
// PRF (T.800 A.5.3: after SIZ, Rsiz 0x0FFF), CPF (T.814 A.6)
$data = substr_replace(substr_replace(rawCodestream(), pack('n', 0x0FFF), 6, 2), jp2Marker(0xFF56, pack('n', 1)), 2 + 2 + 41, 0);
$cs = parseJ2($data)->getCodestream();
check("PRF", array(array(), array('SOC', 'SIZ', 'PRF', 'COD', 'QCD', 'COM'), array('Pprf' => array(1), 'PRFnum' => 4096), md5($data)),
      array($cs->warnings, markerNames($cs->mainHeader), $cs->getMarker('PRF')['fields'], md5($cs->build())));
$cs = parseJ2(htCodestream())->getCodestream();
check("CPF", array(array(), array('Pcpf' => array(1), 'CPFnum' => 0)), array($cs->warnings, $cs->getMarker('CPF')['fields']));
// HTJ2K: Rsiz (T.800 Table A.10), CAP Ccap15 (T.814 Table A.2), code-block style (T.814 A.4) in dump() and getInfo()
ob_start();
$cs->dump();
$out = ob_get_clean();
foreach (array("    Rsiz:0x4000 (extended capabilities in CAP) Xsiz:8 Ysiz:4 XOsiz:0 YOsiz:0\n",
               "    Pcap:0x00020000 Ccap15:0xC023 (MIXED SINGLEHT RGNFREE HOMOGENEOUS HTIRV MAGB 11)\n",
               "    Levels:2 CodeBlock:64x64 CodeBlockStyle:0x40 (HT) Transformation:0 (9-7 irreversible)\n",
               "    Levels:2 CodeBlock:64x64 CodeBlockStyle:0xC2 (HT or Part 1, RESET) Transformation:0 (9-7 irreversible)\n",
               "    Levels:2 CodeBlock:64x64 CodeBlockStyle:0x48 (HT, CAUSAL) Transformation:0 (9-7 irreversible)\n",
               "    Pcpf:[1] CPFnum:0\n") as $line) {
    check("HTJ2K dump has ".json_encode($line), 1, substr_count($out, $line));
}
$info = $cs->getInfo();
check("HTJ2K info", array('0x4000 (extended capabilities in CAP)', 'Part 15 (MIXED SINGLEHT RGNFREE HOMOGENEOUS HTIRV MAGB 11)', 'HT'),
      array($info['Profile'], $info['Capabilities'], $info['CodeBlockStyle']));
check("rsizString", array('', 'Profile 1', '4k IMF Single Tile Lossy Sublevel 2 Mainlevel 5', 'Broadcast Contribution Multi-tile Mainlevel 3',
                          'profile in PRF', 'Part 2: variable DC offset, arbitrary decomposition style, arbitrary transformation kernel',
                          'Part 2: arbitrary decomposition style, extended capabilities in CAP', 'reserved'),
      array_map(array('IO_JPEG2000_Codestream', 'rsizString'), array(0, 2, 0x0525, 0x0203, 0x0FFF, 0x8061, 0xC020, 0x1000)));
check("capabilities", array(2 => 0x4000, 15 => 0x0025),
      IO_JPEG2000_Codestream::capabilities(array('Pcap' => 0x40020000, 'Ccap' => array(0x4000, 0x0025))));
check("ccap15String MAGB", array('HTONLY SINGLEHT RGNFREE HOMOGENEOUS HTREV MAGB 8', 'HTDECLARED MULTIHT RGN HETEROGENEOUS HTIRV MAGB 31',
                                 'HTONLY SINGLEHT RGNFREE HOMOGENEOUS HTREV MAGB 74'),
      array_map(array('IO_JPEG2000_Codestream', 'ccap15String'), array(0, 0xB834, 0x001F)));
check("codeBlockStyleString", array('', 'BYPASS, RESTART, SEGMARK', 'HT', 'HT or Part 1, RESET, CAUSAL, ERTERM, SEGMARK'),
      array_map(array('IO_JPEG2000_Codestream', 'codeBlockStyleString'), array(0, 0x25, 0x45, 0xFF)));
check("wordsToNumber", array(4095 + 2 + (3 << 16) + (4 << 32), null),
      array(IO_JPEG2000_Codestream::wordsToNumber(array(2, 3, 4), 4095), IO_JPEG2000_Codestream::wordsToNumber(array(1, 1, 1, 1), 4095)));
check("levelsString", array('5', '129 (DFS index 1)', '255 (ADS index 127)', '128 (reserved)'),
      array(IO_JPEG2000_Codestream::levelsString(5), IO_JPEG2000_Codestream::levelsString(0x81),
            IO_JPEG2000_Codestream::levelsString(0xFF, true), IO_JPEG2000_Codestream::levelsString(0x80)));

// build(): byte-identical, also when made from fields
foreach ($validFiles as $file) {
    $data = file_get_contents("$dataDir/$file");
    $j = parseJ2($data);
    check("$file build identical", md5($data), md5($j->build()));
    dropData($j);
    check("$file build from fields identical", md5($data), md5($j->build()));
}

// edit
$j = parseJ2($full);
$cs = $j->getCodestream();
check("removeComments", 2, $cs->removeComments());
$cs->addComment('added');
$cs->addComment("\x00\xFF", 0);
$cs->tileParts[0]['markers'] = array_merge(array_slice($cs->tileParts[0]['markers'], 0, 2),
    array(array('marker' => 0xFF64, 'name' => 'COM', 'offset' => null, 'data' => null, 'fields' => array('Rcom' => 1, 'Ccom' => 'tp'))),
    array_slice($cs->tileParts[0]['markers'], 2));
$j->setEnumColourSpace(17);
$j2 = parseJ2($j->build());
$cs2 = $j2->getCodestream();
check("edit comments", array('added', "\x00\xFF"), $cs2->getComments());
check("edit tile-part header (Psot follows, Psot 0 kept)", array(array('SOT', 'PLT', 'COM', 'SOD'), $tpLengths[0] + 8, $tpLengths[1], 0,
                                                                  dummyBitstream(9, 1)),
      array(markerNames($cs2->tileParts[0]['markers']), $cs2->tileParts[0]['markers'][0]['fields']['Psot'],
            $cs2->tileParts[1]['markers'][0]['fields']['Psot'], $cs2->tileParts[2]['markers'][0]['fields']['Psot'], $cs2->tileParts[0]['data']));
check("edit colr", array(array('METH' => 1, 'PREC' => 0, 'APPROX' => 0, 'EnumCS' => 17), $icc, array(), array()),
      array($j2->find('jp2h/colr')->fields, $j2->getICCProfile(), $j2->warnings, $cs2->warnings));
$newICC = str_repeat("\x02", 132);
$j2->setICCProfile($newICC, 3);
$j3 = parseJ2($j2->build());
check("edit setICCProfile", array(array('METH' => 3, 'PREC' => 0, 'APPROX' => 0, 'ICC' => $newICC), $newICC, 2),
      array($j3->find('jp2h/colr')->fields, $j3->getICCProfile(), count($j3->findAll('jp2h/colr'))));
// a marker segment is at most 65535 bytes long (16-bit length): longer ones are not written
$cs = parseJ2(rawCodestream())->getCodestream();
$cs->addComment(str_repeat('a', 65531));  // Lcom 65535
check("COM of 65535 bytes", array('raw j2k', str_repeat('a', 65531)), parseJ2($cs->build())->getCodestream()->getComments());
$cs->addComment(str_repeat('a', 65532));
checkThrows("COM longer than 65535 bytes", '/^IO_JPEG2000_Exception: COM marker segment length:65536 longer than 65535$/',
            function () use ($cs) { $cs->build(); });
$j = parseJ2(file_get_contents("$dataDir/raw.j2k"));
checkThrows("setColr without jp2h", '/^IO_JPEG2000_Exception: no jp2h box$/', function () use ($j) { $j->setEnumColourSpace(16); });
$j->getCodestream()->addComment('more');
check("raw.j2k add comment", array('raw j2k', 'more'), parseJ2($j->build())->getCodestream()->getComments());
$wrapped = IO_JPEG2000::buildJP2FromCodestream(file_get_contents("$dataDir/raw.j2k"), array('icc' => $newICC));
$j = parseJ2($wrapped);
check("buildJP2FromCodestream", array(array(), array('jP  ', 'ftyp', array('jp2h' => array('ihdr', 'colr')), 'jp2c'),
                                      array('HEIGHT' => 2, 'WIDTH' => 4, 'NC' => 1, 'BPC' => 11, 'C' => 7, 'UnkC' => 0, 'IPR' => 0),
                                      $newICC, 2, rawCodestream()),
      array($j->warnings, boxTree($j->boxes), $j->find('jp2h/ihdr')->fields, $j->getICCProfile(),
            $j->find('jp2h/colr')->fields['METH'], $j->find('jp2c')->data));
$wrapped = IO_JPEG2000::buildJP2FromCodestream(fullCodestream(), array('alpha' => true));
$j = parseJ2($wrapped);
check("buildJP2FromCodestream bpcc, alpha", array(0xFF, array(7, 7, 0x87), 16,
                                                  array(array('Cn' => 0, 'Typ' => 0, 'Asoc' => 1), array('Cn' => 1, 'Typ' => 0, 'Asoc' => 2),
                                                        array('Cn' => 2, 'Typ' => 1, 'Asoc' => 0))),
      array($j->find('jp2h/ihdr')->fields['BPC'], $j->find('jp2h/bpcc')->fields['BPC'], $j->find('jp2h/colr')->fields['EnumCS'],
            $j->find('jp2h/cdef')->fields['Channels']));
// an HTJ2K codestream goes into JPH (T.814 D.3), one with Part 2 extensions is refused (it needs JPX)
$j = parseJ2(IO_JPEG2000::buildJP2FromCodestream(htCodestream()));
check("buildJP2FromCodestream HTJ2K is JPH", array(array(), array('BR' => 'jph ', 'MinV' => 0, 'CL' => array('jph ')), 'JPH', htCodestream()),
      array($j->warnings, $j->find('ftyp')->fields, $j->getInfo()['Format'], $j->find('jp2c')->data));
checkThrows("buildJP2FromCodestream Part 2", '/^IO_JPEG2000_Exception: the codestream uses ISO\/IEC 15444-2 extensions \(Rsiz:0x8061 Pcap:0x00000000\)/',
            function () { IO_JPEG2000::buildJP2FromCodestream(part2Codestream()); });

// dump(): no warnings / notices
$warnings = array();
set_error_handler(function ($errno, $errstr, $errfile, $errline) use (&$warnings) {
    $warnings []= "$errstr ($errfile:$errline)";
    return true;
});
$dumps = array();
foreach (array_merge($validFiles, array('truncated.jp2')) as $file) {
    foreach (array(array(), array('hexdump' => true), array('verbose' => true)) as $opts) {
        list($out, $err) = dumpJ2(parseJ2(file_get_contents("$dataDir/$file")), $opts);
        $dumps[$file][json_encode($opts)] = $out;
        check("$file dump ".json_encode($opts), array(null, true), array($err, strlen($out) > 0));
    }
}
restore_error_handler();
check("dump no warnings", array(), $warnings);
$out = $dumps['full.jp2']['[]'];
foreach (array("Box:jP   offset:0 length:12\n    Signature:0x0D0A870A\n",
               "    BR:jp2  MinV:0 CL:jp2 ,jpx \n",
               "        HEIGHT:3 WIDTH:5 NC:3 BPC:255(varies) C:7 UnkC:0 IPR:1\n",
               "        BPC:7,7,135\n",
               "        METH:1 PREC:0 APPROX:0 EnumCS:16(sRGB)\n",
               "        METH:2 PREC:-1 APPROX:1 ICC:128 bytes (mntr RGB )\n",
               "        NE:2 NPC:2 B:7,143\n",
               "        (CMP:0 MTYP:1 PCOL:0) (CMP:0 MTYP:1 PCOL:1) (CMP:1 MTYP:0 PCOL:0)\n",
               "        (Cn:0 Typ:colour Asoc:1) (Cn:1 Typ:colour Asoc:2) (Cn:2 Typ:opacity Asoc:0)\n",
               "            VR:3937/1e0 HR:7874/2e0 (100.00x100.00 dpi)\n",
               "    UUID:$uuid Data:9 bytes\n",
               "        VERS:0 FLAG:1 LOC:http://example.com/\n",
               "Box:free offset:474 length:19\nBox:jp2c ",
               "        [2] depth:8 signed XRsiz:2 YRsiz:2\n",
               "        Scod:7 (precincts:1 SOP:1 EPH:1) Progression:RPCL Layers:2 MCT:1\n",
               "        Levels:1 CodeBlock:32x16 CodeBlockStyle:0x00 Transformation:1 (5-3 reversible)\n",
               "        Precincts: 32x64 128x256\n",
               "        Levels:0 CodeBlock:64x64 CodeBlockStyle:0x40 (HT) Transformation:0 (9-7 irreversible)\n",
               "        Pcap:0x00020000 Ccap15:0x0003 (HTONLY SINGLEHT RGNFREE HOMOGENEOUS HTREV MAGB 11)\n",
               "        StepSizes(exponent/mantissa): 8/1000 9/0 9/2047 10/5\n",
               "        StepSizes(exponent): 9 10 10 11\n",
               "        Ztlm:0 Stlm:0x50\n",
               "    0xFF6F(0xFF6F) offset:",
               "        Rcom:1 synthetic codestream\n",
               "        Rcom:0 (3 bytes)\n",
               "            Isot:1 Psot:0 TPsot:0 TNsot:1\n",
               "        (bitstream 7 bytes)\n    EOC(0xFFD9)\n") as $line) {
    check("full.jp2 dump has ".json_encode($line), 1, substr_count($out, $line));
}
check("ht.jph dump", 1, substr_count($dumps['ht.jph']['[]'],
      "        METH:5 PREC:0 APPROX:0 COLPRIMS:9(BT.2020) TRANSFC:16(SMPTE ST 2084 (PQ)) MATCOEFFS:9(BT.2020 non-constant) VIDFRNG:1\n"));
check("full.jp2 dump -v prints xml", 1, substr_count($dumps['full.jp2']['{"verbose":true}'], "    XML:25 bytes\n<?xml version=\"1.0\"?><x/>\n"));
check("xlbox.jp2 dump", array(1, 2, 1), array(substr_count($dumps['xlbox.jp2']['[]'], "Box:ftyp offset:12 length:28 (XLBox)\n"),
                                              substr_count($dumps['xlbox.jp2']['[]'], " (XLBox)\n"),
                                              substr_count($dumps['xlbox.jp2']['[]'], " (LBox:0)\n")));
check("raw.j2k dump", 0, strpos($dumps['raw.j2k']['[]'], "SOC(0xFF4F) offset:0\nSIZ(0xFF51) offset:2 length:41\n"));
check("hexdump", 1, preg_match('/^0x00000000 +0d 0a 87 0a +/m', $dumps['full.jp2']['{"hexdump":true}']));

// broken input
$j = parseJ2($full);
$jp2cOffset = $j->find('jp2c')->offset;
$j = parseJ2(file_get_contents("$dataDir/truncated.jp2"));
$cutAt = filesize("$dataDir/truncated.jp2");
check("truncated.jp2 warnings", array(array("jp2c box at offset:$jp2cOffset truncated (length:".(strlen(fullCodestream()) + 8)." > ".($cutAt - $jp2cOffset).")"),
                                      array("tile-part at offset:".($jp2cOffset + 8 + strpos(fullCodestream(), "\xFF\x90"))." truncated (Psot:{$tpLengths[0]})",
                                            "no EOC marker"), true),
      array($j->warnings, $j->getCodestream()->warnings, $j->find('jp2c')->truncated));
check("truncated.jp2 dump has warnings", 3, substr_count($dumps['truncated.jp2']['[]'], "Warning: "));
checkThrows("truncated.j2k", '/^IO_Bit_Exception: /', function () use ($dataDir) { parseJ2(file_get_contents("$dataDir/truncated.j2k")); });
checkThrows("not JPEG 2000", '/^IO_JPEG2000_Exception: Not JPEG 2000 file/', function () { parseJ2("GIF89a"); });
checkThrows("empty", '/^IO_JPEG2000_Exception: Not JPEG 2000 file/', function () { parseJ2(""); });
$sig = substr($full, 0, 12);
$j = parseJ2($sig.pack('N', 4).'ftyp');
check("box length too short", array("stop parsing top level at offset:12 (ftyp box length:4 too short)"), $j->warnings);
$data = $sig.jp2Box('jp2h', jp2Box('ihdr', pack('NNnCCCC', 3, 5, 3, 7, 7, 0, 0)."\0"));
$j = parseJ2($data);
check("box with extra bytes", array(array("ihdr box at offset:20 ihdr box has 1 extra bytes"), null, md5($data)),
      array($j->warnings, $j->find('jp2h/ihdr')->fields, md5($j->build())));
$raw = rawCodestream();
$sotPos = strpos($raw, "\xFF\x90");
$j = parseJ2(substr_replace($raw, pack('N', 5), $sotPos + 6, 4)); // Psot shorter than the tile-part header
check("Psot too short", array("tile-part at offset:$sotPos broken (Psot:5 shorter than the tile-part header)"), $j->getCodestream()->warnings);
$j = parseJ2($sig.jp2Box('jp2c', "\xFF\x4F\xFF\x51\x00\x01"));
check("jp2c with a broken codestream", array(array("jp2c box at offset:12 SIZ marker length:1 too short"), null),
      array($j->warnings, $j->find('jp2c')->codestream));

// every truncation of the files: no warnings, no hang; JP2 gives warnings instead of exceptions
$code = <<<'CODE'
require_once 'IO/JPEG2000.php';
set_error_handler(function ($no, $str, $file, $line) { fwrite(STDERR, "WARNING: $str ($file:$line)\n"); return true; });
$data = file_get_contents($argv[1]);
$throws = array();
for ($len = 0 ; $len < strlen($data) ; $len++) {
    $j = new IO_JPEG2000();
    try {
        $j->parse(substr($data, 0, $len));
    } catch (Exception $e) {
        $throws[] = $len;
        continue;
    }
    ob_start();
    $j->dump(array('hexdump' => true, 'verbose' => true));
    ob_end_clean();
    // getInfo() warns for a pclr box whose fields could not be read, not checked here
    $pclr = $j->find('jp2h/pclr');
    if (is_null($pclr) || ! is_null($pclr->fields)) {
        $j->getInfo();
    }
    $j->build();
}
echo "throws:".(count($throws) ? min($throws)."-".max($throws).":".count($throws) : "none")."\n";
CODE;
foreach ($validFiles as $file) {
    list($status, $out, $err) = runPHP(array('-r', $code, "$dataDir/$file"));
    check("$file truncations", array(0, '', 0), array($status, $err, substr_count($out, "WARNING")));
    if (substr($file, -4) !== '.j2k') {
        check("$file truncations throw only before the signature ends", "throws:0-11:12\n", $out);
    }
}

// sample/*.php
$v = array();
foreach ($validFiles as $file) {
    $path = "$dataDir/$file";
    foreach (array(array(), array('-h'), array('-v'), array('-h', '-v')) as $opts) {
        list($status, $out, $err) = runPHP(array_merge(array('sample/jp2dump.php', '-f', $path), $opts));
        check("jp2dump $file ".implode(' ', $opts), array(0, ''), array($status, $err));
    }
    list($status, $out, $err) = runPHP(array('sample/jp2dump.php', '-f', $path));
    check("jp2dump $file output", array(0, $dumps[$file]['[]']), array($status, $out));
    list($status, $out, $err) = runPHP(array('sample/jp2rebuild.php', $path));
    check("jp2rebuild $file", array(0, '', md5_file($path)), array($status, $err, md5($out)));
    list($status, $out, $err) = runPHP(array('sample/jp2info.php', $path));
    check("jp2info $file", array(0, ''), array($status, $err));
    $v[$file] = $out;
    list($status, $out, $err) = runPHP(array('sample/jp2comment.php', '-f', $path));
    check("jp2comment list $file", 0, $status);
    $v["comment $file"] = $out;
}
check("jp2info full.jp2", 1, substr_count($v['full.jp2'], "Format: JP2\nCompatibility: jp2 ,jpx \nColourSpace: sRGB\nPalette: 2 entries\nAlpha: opacity\n"));
check("jp2info components", 1, substr_count($v['full.jp2'], "Component[2]: depth:8 signed subsampling:2x2\n"));
check("jp2info comment", 1, substr_count($v['full.jp2'], "Comment: synthetic codestream\n"));
check("jp2info raw.j2k", 0, strpos($v['raw.j2k'], "Format: J2K (codestream)\nProfile: 0x0000\nWidth: 4\nHeight: 2\n"));
check("jp2comment list", array("synthetic codestream\n\x01\x02\x03\n", "raw j2k\n"), array($v['comment full.jp2'], $v['comment raw.j2k']));
list($status, $out, $err) = runPHP(array('sample/jp2info.php', "$dataDir/truncated.jp2"));
check("jp2info truncated.jp2", array(0, '', 3), array($status, $err, substr_count($out, "Warning: ")));
list($status, $out, $err) = runPHP(array('sample/jp2comment.php', '-f', "$dataDir/full.jp2", '-d', '-a', 'new comment'));
check("jp2comment -d -a", array(0, '', array('new comment')), array($status, $err, parseJ2($out)->getCodestream()->getComments()));
list($status, $out, $err) = runPHP(array('sample/jp2extract.php', '-f', "$dataDir/full.jp2", '-c'));
check("jp2extract -c", array(0, '', md5(fullCodestream())), array($status, $err, md5($out)));
list($status, $out, $err) = runPHP(array('sample/jp2extract.php', '-f', "$dataDir/full.jp2", '-i'));
check("jp2extract -i", array(0, '', md5($icc)), array($status, $err, md5($out)));
list($status, $out, $err) = runPHP(array('sample/jp2extract.php', '-f', "$dataDir/xlbox.jp2", '-i'));
check("jp2extract -i without ICC", array(1, "Error: no ICC profile\n"), array($status, $err));
list($status, $out, $err) = runPHP(array('sample/jp2colr.php', '-f', "$dataDir/xlbox.jp2", '-e', '18'));
check("jp2colr -e", array(0, '', array('METH' => 1, 'PREC' => 0, 'APPROX' => 0, 'EnumCS' => 18)),
      array($status, $err, parseJ2($out)->find('jp2h/colr')->fields));
$iccFile = tempnam(sys_get_temp_dir(), 'iojp2');
file_put_contents($iccFile, $newICC);
register_shutdown_function('unlink', $iccFile);
list($status, $out, $err) = runPHP(array('sample/jp2colr.php', '-f', "$dataDir/xlbox.jp2", '-i', $iccFile));
check("jp2colr -i", array(0, '', $newICC, 2), array($status, $err, parseJ2($out)->getICCProfile(), parseJ2($out)->find('jp2h/colr')->fields['METH']));
list($status, $out, $err) = runPHP(array('sample/jp2wrap.php', '-f', "$dataDir/raw.j2k"));
$j = parseJ2($out);
check("jp2wrap", array(0, '', 17, rawCodestream()), array($status, $err, $j->find('jp2h/colr')->fields['EnumCS'], $j->find('jp2c')->data));
list($status, $out, $err) = runPHP(array('sample/jp2wrap.php', '-f', "$dataDir/raw.j2k", '-i', $iccFile, '-a'));
$j = parseJ2($out);
check("jp2wrap -i -a", array(0, '', $newICC, array(array('Cn' => 0, 'Typ' => 1, 'Asoc' => 0))),
      array($status, $err, $j->getICCProfile(), $j->find('jp2h/cdef')->fields['Channels']));
$part2File = tempnam(sys_get_temp_dir(), 'iojp2');
file_put_contents($part2File, part2Codestream());
register_shutdown_function('unlink', $part2File);
list($status, $out, $err) = runPHP(array('sample/jp2wrap.php', '-f', $part2File));
check("jp2wrap Part 2 codestream", array(1, '', 1), array($status, $out, preg_match('/^Error: the codestream uses ISO\/IEC 15444-2 extensions /', $err)));
foreach (array('jp2dump.php', 'jp2colr.php', 'jp2comment.php', 'jp2extract.php', 'jp2info.php', 'jp2rebuild.php', 'jp2wrap.php') as $sample) {
    list($status, $out, $err) = runPHP(array("sample/$sample"));
    check("$sample usage", array(1, '', 1), array($status, $out, substr_count($err, "Usage: php $sample")));
}

echo "passed: $passed, failed: $failed".PHP_EOL;
exit($failed ? 1 : 0);
