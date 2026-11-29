<?php
/*
 * generates the synthetic test data in this directory
 * (ITU-T T.800 | ISO/IEC 15444-1: Annex A codestream, Annex I JP2 boxes)
 * usage: php tests/data/make.php
 *   every run writes the same bytes. No library code is used.
 *   tests/run.php includes this file and compares makeFiles() with the files.
 *
 * the tile-part bitstreams are dummies (no 0xFF bytes), nothing here decodes.
 */

$dir = dirname(__FILE__);

function jp2Marker($code, $payload) {
    return pack('nn', $code, strlen($payload) + 2).$payload;
}
function jp2Box($type, $content) {
    return pack('N', strlen($content) + 8).$type.$content;
}
function dummyBitstream($size, $seed) {
    $out = '';
    for ($i = 0 ; $i < $size ; $i++) {
        $out .= chr(($seed * 17 + $i * 5) % 0xF0); // never 0xFF
    }
    return $out;
}
// tile-part: SOT (Psot = whole tile-part, or 0), header markers, SOD, bitstream
function tilePart($isot, $tpsot, $tnsot, $markers, $bitstream, $psotZero = false) {
    $body = $markers."\xFF\x93".$bitstream;
    $psot = $psotZero ? 0 : 12 + strlen($body);
    return jp2Marker(0xFF90, pack('nNCC', $isot, $psot, $tpsot, $tnsot)).$body;
}

/*
 * codestream of full.jp2: 5x3 image, 3x3 tiles (2 tiles), 3 components
 * (the 3rd: 8 bit signed, subsampled 2x2), every marker IO_JPEG2000 reads
 */
function fullCodestream() {
    $siz = pack('nNNNNNNNNn', 0, 5, 3, 0, 0, 3, 3, 0, 0, 3)."\x07\x01\x01"."\x07\x01\x01"."\x87\x02\x02";
    // Scod 7: precincts, SOP, EPH; RPCL, 2 layers, MCT; 1 level, code-block 32x16, 5-3, precincts 32x64 128x256
    $cod = "\x07\x02".pack('n', 2)."\x01"."\x01\x03\x02\x00\x01"."\x65\x87";
    $coc = "\x02"."\x00"."\x00\x04\x04\x40\x00";               // component 2: 0 levels, 64x64, style 0x40, 9-7
    $qcd = "\x42".pack('nnnn', (8 << 11) | 1000, (9 << 11) | 0, (9 << 11) | 2047, (10 << 11) | 5); // scalar expounded, guard 2
    $qcc = "\x01"."\x20"."\x48\x50\x50\x58";                   // component 1: no quantization, guard 1
    $rgn = "\x02\x00\x05";                                     // component 2, implicit, shift 5
    $poc = "\x00\x00".pack('n', 1)."\x02\x03\x01";             // RSpoc CSpoc LYEpoc REpoc CEpoc Ppoc
    $crg = pack('nnnnnn', 0, 0, 32768, 0, 0, 32768);
    $cap = pack('N', 0x00020000).pack('n', 0x0003);            // Pcap (Part 15), Ccap15
    $tp = [tilePart(0, 0, 2, jp2Marker(0xFF58, "\x00\x05\x06"), dummyBitstream(9, 1)),           // PLT (raw)
           tilePart(0, 1, 2, jp2Marker(0xFF52, "\x00\x00".pack('n', 1)."\x00"."\x00\x02\x02\x00\x01").
                             jp2Marker(0xFF64, "\x00\x01tile comment"), dummyBitstream(4, 2)),  // COD, COM
           tilePart(1, 0, 1, '', dummyBitstream(7, 3), true)];                                 // Psot 0
    // TLM: Ttlm 8 bits, Ptlm 32 bits (lengths of the tile-parts)
    $tlm = "\x00\x50".pack('CN', 0, strlen($tp[0])).pack('CN', 0, strlen($tp[1])).pack('CN', 1, strlen($tp[2]));
    return "\xFF\x4F".jp2Marker(0xFF51, $siz).jp2Marker(0xFF50, $cap).jp2Marker(0xFF52, $cod)
        .jp2Marker(0xFF53, $coc).jp2Marker(0xFF5C, $qcd).jp2Marker(0xFF5D, $qcc).jp2Marker(0xFF5E, $rgn)
        .jp2Marker(0xFF5F, $poc).jp2Marker(0xFF55, $tlm).jp2Marker(0xFF63, $crg)
        .jp2Marker(0xFF60, "\x00rawppm")                       // PPM (raw)
        .jp2Marker(0xFF6F, "\x01\x02\x03")                     // unknown marker (raw)
        .jp2Marker(0xFF64, "\x00\x01synthetic codestream")     // COM Latin (ISO/IEC 8859-15)
        .jp2Marker(0xFF64, "\x00\x00\x01\x02\x03")             // COM binary
        .implode('', $tp)."\xFF\xD9";
}

// 1 component 4x2, 1 tile, QCD scalar derived
function rawCodestream() {
    $siz = pack('nNNNNNNNNn', 0, 4, 2, 0, 0, 4, 2, 0, 0, 1)."\x0B\x01\x01"; // 12 bit
    $cod = "\x00\x00".pack('n', 1)."\x00"."\x02\x02\x02\x00\x00";           // LRCP, 2 levels, 16x16, 9-7
    $qcd = "\x21".pack('n', (13 << 11) | 100);                               // scalar derived, guard 1
    return "\xFF\x4F".jp2Marker(0xFF51, $siz).jp2Marker(0xFF52, $cod).jp2Marker(0xFF5C, $qcd)
        .jp2Marker(0xFF64, "\x00\x01raw j2k")
        .tilePart(0, 0, 1, '', dummyBitstream(11, 4))."\xFF\xD9";
}

/*
 * HTJ2K codestream (ITU-T T.814 | ISO/IEC 15444-15): 8x4, 3 components (10 bit, the 2nd and 3rd subsampled 2x1)
 * Rsiz: extended capabilities (CAP), CAP Pcap15 with Ccap15 0xC023 (MIXED, HTIRV, MAGB P=3), CPF,
 * COD HT code-blocks (0x40), COC HT or Part 1 code-blocks with RESET (0xC2), COC HT with CAUSAL (0x48)
 */
function htCodestream() {
    $siz = pack('nNNNNNNNNn', 0x4000, 8, 4, 0, 0, 8, 4, 0, 0, 3)."\x09\x01\x01"."\x09\x02\x01"."\x09\x02\x01";
    $cap = pack('N', 0x00020000).pack('n', 0xC023);
    $cpf = pack('n', 1);                                                   // CPFnum 0
    $cod = "\x00\x00".pack('n', 1)."\x00"."\x02\x04\x04\x40\x00";        // LRCP, 1 layer, 2 levels, 64x64, HT, 9-7
    $coc1 = "\x01"."\x00"."\x02\x04\x04\xC2\x00";
    $coc2 = "\x02"."\x00"."\x02\x04\x04\x48\x00";
    $qcd = "\x22".pack('n7', 0x4800, 0x5000, 0x5000, 0x5800, 0x5800, 0x5800, 0x6000); // scalar expounded, guard 1
    return "\xFF\x4F".jp2Marker(0xFF51, $siz).jp2Marker(0xFF50, $cap).jp2Marker(0xFF59, $cpf)
        .jp2Marker(0xFF52, $cod).jp2Marker(0xFF53, $coc1).jp2Marker(0xFF53, $coc2).jp2Marker(0xFF5C, $qcd)
        .jp2Marker(0xFF64, "\x00\x01HTJ2K")
        .tilePart(0, 0, 1, '', dummyBitstream(13, 5))."\xFF\xD9";
}

/*
 * codestream with ITU-T T.801 | ISO/IEC 15444-2 extensions: 8x8, 1 component
 * Rsiz 0x8061 (variable DC offset, arbitrary decomposition, arbitrary transformation kernel),
 * DCO, DFS and ATK (raw), COD with ATK index 2, COC with DFS index 1 (Levels 0x81), RLT in the tile-part header (raw)
 */
function part2Codestream() {
    $siz = pack('nNNNNNNNNn', 0x8061, 8, 8, 0, 0, 8, 8, 0, 0, 1)."\x07\x01\x01";
    $cod = "\x01\x00".pack('n', 1)."\x00"."\x02\x04\x04\x00\x02"."\x77\x88\x88"; // precincts, 2 levels, ATK index 2
    $coc = "\x00"."\x01"."\x81\x04\x04\x00\x02"."\x77\x88\x88";                  // DFS index 1: 2 levels (of COD)
    $qcd = "\x40"."\x40\x48\x48\x50\x50\x50\x58";
    return "\xFF\x4F".jp2Marker(0xFF51, $siz)
        .jp2Marker(0xFF70, "\x00\x10")                         // DCO (raw)
        .jp2Marker(0xFF72, pack('nC', 1, 2)."\x50")            // DFS (raw)
        .jp2Marker(0xFF79, pack('n', 2)."\x00\x00\x00")        // ATK (raw)
        .jp2Marker(0xFF52, $cod).jp2Marker(0xFF53, $coc).jp2Marker(0xFF5C, $qcd)
        .tilePart(0, 0, 1, jp2Marker(0xFF95, "\x00\x01\x00\x09"), dummyBitstream(9, 6))."\xFF\xD9"; // RLT (raw)
}

function makeFiles() {
    $files = [];
    $sig = "\x00\x00\x00\x0CjP  \x0D\x0A\x87\x0A";
    $ftyp = jp2Box('ftyp', 'jp2 '.pack('N', 0).'jp2 '.'jpx ');
    $icc = str_pad(pack('N', 128)."none".pack('CC', 2, 0x10)."\0\0"."mntr"."RGB "."XYZ ", 128, "\0"); // header only
    $jp2h = jp2Box('jp2h',
        jp2Box('ihdr', pack('NNnCCCC', 3, 5, 3, 0xFF, 7, 0, 1))          // BPC varies, IPR 1
        .jp2Box('bpcc', "\x07\x07\x87")
        .jp2Box('colr', "\x01\x00\x00".pack('N', 16))                     // enumerated sRGB
        .jp2Box('colr', "\x02\xFF\x01".$icc)                              // restricted ICC, PREC -1, APPROX 1
        .jp2Box('pclr', pack('nC', 2, 2)."\x07\x8F"."\x10".pack('n', 0x1234)."\x20".pack('n', 0xFFFF))
        .jp2Box('cmap', pack('nCC', 0, 1, 0).pack('nCC', 0, 1, 1).pack('nCC', 1, 0, 0))
        .jp2Box('cdef', pack('n', 3).pack('nnn', 0, 0, 1).pack('nnn', 1, 0, 2).pack('nnn', 2, 1, 0))
        .jp2Box('res ', jp2Box('resc', pack('nnnncc', 3937, 1, 7874, 2, 0, 0))     // 100 dpi
                       .jp2Box('resd', pack('nnnncc', 1181, 1, 11811, 10, 1, 0)))); // 300 dpi, 30 dpi
    $uuid = "\x01\x23\x45\x67\x89\xAB\xCD\xEF\xFE\xDC\xBA\x98\x76\x54\x32\x10";
    $files['full.jp2'] = $sig.$ftyp.$jp2h
        .jp2Box('xml ', "<?xml version=\"1.0\"?><x/>")
        .jp2Box('uuid', $uuid."uuid data")
        .jp2Box('uinf', jp2Box('ulst', pack('n', 1).$uuid).jp2Box('url ', "\x00\x00\x00\x01http://example.com/\0"))
        .jp2Box('free', "unknown box")
        .jp2Box('jp2c', fullCodestream());
    $files['raw.j2k'] = rawCodestream();
    // XLBox (64-bit length) for ftyp and jp2h, LBox 0 (to the end) for jp2c
    $xl = function ($type, $content) {
        return pack('N', 1).$type.pack('NN', 0, strlen($content) + 16).$content;
    };
    $files['xlbox.jp2'] = $sig.$xl('ftyp', 'jp2 '.pack('N', 0).'jp2 ')
        .$xl('jp2h', jp2Box('ihdr', pack('NNnCCCC', 2, 4, 1, 11, 7, 0, 0)).jp2Box('colr', "\x01\x00\x00".pack('N', 17)))
        .pack('N', 0).'jp2c'.rawCodestream();
    // cut in the bitstream of the 1st tile-part, and in the main header
    $cs = fullCodestream();
    $files['truncated.jp2'] = substr($files['full.jp2'], 0, strlen($files['full.jp2']) - strlen($cs) + strpos($cs, "\xFF\x93") + 5);
    $files['truncated.j2k'] = substr($files['raw.j2k'], 0, 30);
    // JPH (T.814 | ISO/IEC 15444-15 Annex D) with the parameterized colourspace (METH 5, Rec. ITU-T H.273:
    // BT.2020 primaries, PQ, BT.2020 non-constant luminance matrix, full range)
    $files['ht.jph'] = $sig.jp2Box('ftyp', 'jph '.pack('N', 0).'jph ')
        .jp2Box('jp2h', jp2Box('ihdr', pack('NNnCCCC', 4, 8, 3, 9, 7, 0, 0)).jp2Box('colr', "\x05\x00\x00".pack('nnnC', 9, 16, 9, 0x80)))
        .jp2Box('jp2c', htCodestream());
    // JPX (T.801 | ISO/IEC 15444-2 Annex M) with the codestream with Part 2 extensions, and the superboxes
    // grp (xml), comp (copt, inst), drep (gtso), jclx (jlxi), j2cx (j2ci, jp2c); rreq and the other boxes are raw
    $files['part2.jpx'] = $sig.jp2Box('ftyp', 'jpx '.pack('N', 0).'jpx ')
        .jp2Box('rreq', "\x01\xFF\xFF".pack('nn', 0, 0))
        .jp2Box('jp2h', jp2Box('ihdr', pack('NNnCCCC', 8, 8, 1, 7, 7, 0, 0)).jp2Box('colr', "\x01\x00\x00".pack('N', 17)))
        .jp2Box('grp ', jp2Box('xml ', '<g/>'))
        .jp2Box('comp', jp2Box('copt', pack('NNC', 8, 8, 0)).jp2Box('inst', pack('nnN', 0, 0, 0)))
        .jp2Box('drep', jp2Box('gtso', 'gtso data'))
        .jp2Box('jclx', jp2Box('jlxi', pack('nnN', 1, 0, 0)))
        .jp2Box('jp2c', part2Codestream())
        .jp2Box('j2cx', jp2Box('j2ci', pack('N', 1)).jp2Box('jp2c', rawCodestream()));
    return $files;
}

if (realpath($_SERVER['SCRIPT_FILENAME']) === realpath(__FILE__)) {
    foreach (makeFiles() as $name => $data) {
        file_put_contents("$dir/$name", $data);
    }
}
