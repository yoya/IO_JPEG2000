<?php
/*
  IO_JPEG2000_Codestream class
  (c) 2026/11/27- yoya@awm.jp
  ref) ITU-T T.800 | ISO/IEC 15444-1 Annex A (Codestream syntax)
*/

if (is_readable('vendor/autoload.php')) {
    require_once 'vendor/autoload.php';
} else {
    require_once 'IO/Bit.php';
}
require_once dirname(__FILE__).'/Exception.php';

class IO_JPEG2000_Codestream {
    var $mainHeader = array();  // markers from SOC to the first SOT
    var $tileParts = array();   // array('offset' =>, 'markers' => array(SOT, ..., SOD), 'data' => bitstream)
    var $eoc = false;           // EOC exists
    var $trailing = '';         // data after EOC (or unparsable data)
    var $warnings = array();
    var $_offset = 0;           // offset of the codestream in the parsed file

    const SOC = 0xFF4F;
    const SIZ = 0xFF51;
    const SOT = 0xFF90;
    const SOD = 0xFF93;
    const EOC = 0xFFD9;
    static $markerName = array(
        0xFF4F => 'SOC', 0xFF51 => 'SIZ', 0xFF52 => 'COD', 0xFF53 => 'COC',
        0xFF5C => 'QCD', 0xFF5D => 'QCC', 0xFF5E => 'RGN', 0xFF5F => 'POC',
        0xFF55 => 'TLM', 0xFF57 => 'PLM', 0xFF58 => 'PLT', 0xFF60 => 'PPM',
        0xFF61 => 'PPT', 0xFF63 => 'CRG', 0xFF64 => 'COM', 0xFF90 => 'SOT',
        0xFF91 => 'SOP', 0xFF92 => 'EPH', 0xFF93 => 'SOD', 0xFFD9 => 'EOC',
        0xFF50 => 'CAP', 0xFF56 => 'PRF',
        // T.814 | ISO/IEC 15444-15 (HTJ2K)
        0xFF59 => 'CPF',
        // T.801 | ISO/IEC 15444-2 (Table A.19)
        0xFF70 => 'DCO', 0xFF71 => 'VMS', 0xFF72 => 'DFS', 0xFF73 => 'ADS',
        0xFF74 => 'MCT', 0xFF75 => 'MCC', 0xFF76 => 'NLT', 0xFF77 => 'MCO',
        0xFF78 => 'CBD', 0xFF79 => 'ATK', 0xFF5A => 'QPD', 0xFF5B => 'QPC',
        0xFF95 => 'RLT',
    );
    static $progressionName = array(0 => 'LRCP', 1 => 'RLCP', 2 => 'RPCL', 3 => 'PCRL', 4 => 'CPRL');
    static $quantizationName = array(0 => 'none', 1 => 'scalar derived', 2 => 'scalar expounded');
    // Rsiz bits 0-11 (T.800 Table A.10), the others are made by profileName()
    static $profileName = array(
        0x0001 => 'Profile 0', 0x0002 => 'Profile 1', 0x0003 => '2k Digital Cinema', 0x0004 => '4k Digital Cinema',
        0x0005 => 'Scalable 2k Digital Cinema', 0x0006 => 'Scalable 4k Digital Cinema', 0x0007 => 'Long-term storage',
        0x0FFF => 'profile in PRF');
    // Rsiz bits 0-11 with bit 15 set (T.801 | ISO/IEC 15444-2 Table A.2)
    static $part2CapabilityName = array(
        0 => 'variable DC offset', 1 => 'variable scalar quantization', 2 => 'trellis coded quantization',
        3 => 'visual masking', 4 => 'single sample overlap', 5 => 'arbitrary decomposition style',
        6 => 'arbitrary transformation kernel', 7 => 'whole sample symmetric transformation kernel',
        8 => 'multiple component transformation', 9 => 'non-linear point transformation',
        10 => 'arbitrary shaped region of interest', 11 => 'precinct-dependent quantization');
    // code-block style bits 0-5 (T.800 Table A.19)
    static $codeBlockStyleName = array(0x01 => 'BYPASS', 0x02 => 'RESET', 0x04 => 'RESTART', 0x08 => 'CAUSAL',
                                       0x10 => 'ERTERM', 0x20 => 'SEGMARK');

    static function markerName($marker) {
        return isset(self::$markerName[$marker]) ? self::$markerName[$marker] : sprintf('0x%04X', $marker);
    }
    // the bit of Pcap (CAP marker) for Part $part: Pcap_i is the i-th most significant bit (T.800 A.5.2)
    static function pcapBit($part) {
        return 1 << (32 - $part);
    }
    // markers without a marker segment (no length field)
    static function hasNoSegment($marker) {
        return in_array($marker, array(self::SOC, self::SOD, self::EOC, 0xFF92), true) ||
            (($marker >= 0xFF30) && ($marker <= 0xFF3F));
    }

    /*
     * parse
     *   $offset: offset of $data in the file (for dump)
     */
    function parse($data, $offset = 0) {
        $this->_offset = $offset;
        $this->mainHeader = array();
        $this->tileParts = array();
        $this->eoc = false;
        $this->trailing = '';
        $this->warnings = array();
        $bit = new IO_Bit();
        $bit->input($data);
        $length = strlen($data);
        if (($length < 4) || ($bit->getUI16BE() !== self::SOC)) {
            throw new IO_JPEG2000_Exception("Not JPEG 2000 codestream (no SOC marker)");
        }
        $bit->setOffset(0, 0);
        // main header
        while (true) {
            list($pos, $dummy) = $bit->getOffset();
            if ($pos + 2 > $length) {
                $this->warnings[] = "codestream ends in the main header";
                return;
            }
            $marker = $bit->getUI16BE();
            if ($marker === self::SOT) {
                $bit->setOffset($pos, 0);
                break;
            }
            $bit->setOffset($pos, 0);
            if ($marker === self::EOC) {
                break;
            }
            $this->mainHeader[] = $this->parseMarker($bit);
        }
        // tile-parts
        while (true) {
            list($pos, $dummy) = $bit->getOffset();
            if ($pos + 2 > $length) {
                if ($pos < $length) {
                    $this->trailing = substr($data, $pos);
                }
                $this->warnings[] = "no EOC marker";
                return;
            }
            $marker = $bit->getUI16BE();
            if ($marker === self::EOC) {
                $this->eoc = true;
                $this->trailing = substr($data, $pos + 2);
                return;
            }
            if ($marker !== self::SOT) {
                $this->warnings[] = sprintf("unexpected marker 0x%04X at offset:%d", $marker, $offset + $pos);
                $this->trailing = substr($data, $pos);
                return;
            }
            $bit->setOffset($pos, 0);
            try {
                $this->tileParts[] = $this->parseTilePart($bit, $data);
            } catch (Exception $e) {  // IO_JPEG2000_Exception, IO_Bit_Exception
                $this->warnings[] = "tile-part at offset:".($offset + $pos)." broken (".$e->getMessage().")";
                $this->trailing = substr($data, $pos);
                return;
            }
        }
    }
    function parseMarker($bit) {
        list($pos, $dummy) = $bit->getOffset();
        $marker = $bit->getUI16BE();
        $m = array('marker' => $marker, 'name' => self::markerName($marker),
                   'offset' => $this->_offset + $pos, 'data' => null, 'fields' => null);
        if (self::hasNoSegment($marker)) {
            return $m;
        }
        $len = $bit->getUI16BE();
        if ($len < 2) {
            throw new IO_JPEG2000_Exception("{$m['name']} marker length:$len too short");
        }
        $m['data'] = $bit->getData($len - 2);
        try {
            $m['fields'] = $this->parseFields($marker, $m['data']);
        } catch (Exception $e) {
            $this->warnings[] = "{$m['name']} at offset:{$m['offset']} ".$e->getMessage();
        }
        return $m;
    }
    function parseTilePart($bit, $data) {
        list($sotPos, $dummy) = $bit->getOffset();
        $tilePart = array('offset' => $this->_offset + $sotPos, 'markers' => array(), 'data' => '');
        $sot = $this->parseMarker($bit);
        if (is_null($sot['fields'])) {
            throw new IO_JPEG2000_Exception("SOT broken");
        }
        $tilePart['markers'][] = $sot;
        while (true) {
            $m = $this->parseMarker($bit);
            $tilePart['markers'][] = $m;
            if ($m['marker'] === self::SOD) {
                break;
            }
            if ($m['marker'] === self::EOC) {
                throw new IO_JPEG2000_Exception("EOC in tile-part header");
            }
        }
        list($dataPos, $dummy) = $bit->getOffset();
        $length = strlen($data);
        $psot = $sot['fields']['Psot'];
        if ($psot === 0) {  // until EOC
            $end = (substr($data, -2) === "\xFF\xD9") ? $length - 2 : $length;
        } else {
            $end = $sotPos + $psot;
            if ($end > $length) {
                $this->warnings[] = "tile-part at offset:{$tilePart['offset']} truncated (Psot:$psot)";
                $end = $length;
            }
        }
        if ($end < $dataPos) {
            throw new IO_JPEG2000_Exception("Psot:$psot shorter than the tile-part header");
        }
        $tilePart['data'] = substr($data, $dataPos, $end - $dataPos);
        $bit->setOffset($end, 0);
        return $tilePart;
    }
    /*
     * marker segment fields (marker length excluded)
     */
    function getCsiz() {
        $siz = $this->getMarker('SIZ');
        if (is_null($siz) || is_null($siz['fields'])) {
            return 0;
        }
        return $siz['fields']['Csiz'];
    }
    function parseFields($marker, $data) {
        $bit = new IO_Bit();
        $bit->input($data);
        $compBytes = ($this->getCsiz() < 257) ? 1 : 2;
        $getComp = function() use ($bit, $compBytes) {
            return ($compBytes === 1) ? $bit->getUI8() : $bit->getUI16BE();
        };
        $f = array();
        switch (self::markerName($marker)) {
        case 'SIZ':
            foreach (array('Rsiz' => 2, 'Xsiz' => 4, 'Ysiz' => 4, 'XOsiz' => 4, 'YOsiz' => 4,
                           'XTsiz' => 4, 'YTsiz' => 4, 'XTOsiz' => 4, 'YTOsiz' => 4, 'Csiz' => 2) as $name => $size) {
                $f[$name] = ($size === 2) ? $bit->getUI16BE() : $bit->getUI32BE();
            }
            $f['Components'] = array();
            for ($i = 0; $i < $f['Csiz']; $i++) {
                $f['Components'][] = array('Ssiz' => $bit->getUI8(), 'XRsiz' => $bit->getUI8(), 'YRsiz' => $bit->getUI8());
            }
            break;
        case 'COD':
            $f['Scod'] = $bit->getUI8();
            $f['ProgressionOrder'] = $bit->getUI8();
            $f['Layers'] = $bit->getUI16BE();
            $f['MCT'] = $bit->getUI8();
            $f += $this->parseSPcod($bit, $f['Scod']);
            break;
        case 'COC':
            $f['Ccoc'] = $getComp();
            $f['Scoc'] = $bit->getUI8();
            $f += $this->parseSPcod($bit, $f['Scoc']);
            break;
        case 'QCD':
            $f += $this->parseQuantization($bit, strlen($data));
            break;
        case 'QCC':
            $f['Cqcc'] = $getComp();
            list($pos, $dummy) = $bit->getOffset();
            $f += $this->parseQuantization($bit, strlen($data) - $pos);
            break;
        case 'RGN':
            $f['Crgn'] = $getComp();
            $f['Srgn'] = $bit->getUI8();
            $f['SPrgn'] = $bit->getUI8();
            break;
        case 'POC':
            $f['Changes'] = array();
            while ($bit->hasNextData(1)) {
                $f['Changes'][] = array(
                    'RSpoc' => $bit->getUI8(), 'CSpoc' => $getComp(), 'LYEpoc' => $bit->getUI16BE(),
                    'REpoc' => $bit->getUI8(), 'CEpoc' => $getComp(), 'Ppoc' => $bit->getUI8());
            }
            break;
        case 'TLM':
            $f['Ztlm'] = $bit->getUI8();
            $f['Stlm'] = $bit->getUI8();
            $st = ($f['Stlm'] >> 4) & 3;
            $sp = ($f['Stlm'] >> 6) & 1;
            $f['TileParts'] = array();
            while ($bit->hasNextData(1)) {
                $ttlm = ($st === 0) ? null : (($st === 1) ? $bit->getUI8() : $bit->getUI16BE());
                $ptlm = $sp ? $bit->getUI32BE() : $bit->getUI16BE();
                $f['TileParts'][] = array('Ttlm' => $ttlm, 'Ptlm' => $ptlm);
            }
            break;
        case 'CRG':
            $f['Components'] = array();
            while ($bit->hasNextData(1)) {
                $f['Components'][] = array('Xcrg' => $bit->getUI16BE(), 'Ycrg' => $bit->getUI16BE());
            }
            break;
        case 'COM':
            $f['Rcom'] = $bit->getUI16BE();
            $f['Ccom'] = $bit->getData(strlen($data) - 2);
            break;
        case 'SOT':
            $f['Isot'] = $bit->getUI16BE();
            $f['Psot'] = $bit->getUI32BE();
            $f['TPsot'] = $bit->getUI8();
            $f['TNsot'] = $bit->getUI8();
            break;
        case 'CAP':
            $f['Pcap'] = $bit->getUI32BE();
            $f['Ccap'] = array();
            while ($bit->hasNextData(2)) {
                $f['Ccap'][] = $bit->getUI16BE();
            }
            break;
        case 'PRF':  // T.800 A.5.3: PRFnum = 4095 + sum(Pprf_i * 2^(16(i - 1)))
            $f['Pprf'] = array();
            while ($bit->hasNextData(2)) {
                $f['Pprf'][] = $bit->getUI16BE();
            }
            $f['PRFnum'] = self::wordsToNumber($f['Pprf'], 4095);
            break;
        case 'CPF':  // T.814 A.6: CPFnum = -1 + sum(Pcpf_i * 2^(16(i - 1)))
            $f['Pcpf'] = array();
            while ($bit->hasNextData(2)) {
                $f['Pcpf'][] = $bit->getUI16BE();
            }
            $f['CPFnum'] = self::wordsToNumber($f['Pcpf'], -1);
            break;
        default:
            return null;
        }
        if ($bit->hasNextData(1)) {
            list($pos, $dummy) = $bit->getOffset();
            throw new IO_JPEG2000_Exception("has ".(strlen($data) - $pos)." extra bytes");
        }
        return $f;
    }
    // $base + sum(words[i] * 2^(16 i)); null for more than 3 words (beyond the integer range)
    static function wordsToNumber($words, $base) {
        if (count($words) > 3) {
            return null;
        }
        $n = $base;
        foreach ($words as $i => $w) {
            $n += $w << (16 * $i);
        }
        return $n;
    }
    function parseSPcod($bit, $s) {
        $f = array(
            'Levels' => $bit->getUI8(),
            'xcb' => $bit->getUI8(),
            'ycb' => $bit->getUI8(),
            'CodeBlockStyle' => $bit->getUI8(),
            'Transformation' => $bit->getUI8(),
        );
        if ($s & 1) {  // user defined precincts
            $f['PrecinctSizes'] = array();
            // Levels with the MSB set is a DFS or ADS index (T.801 | ISO/IEC 15444-2 Table A.9), and the
            // number of levels is given elsewhere (COD, DFS, ADS): the rest of the segment are the precinct sizes
            $dfs = ($f['Levels'] & 0x80) !== 0;
            for ($i = 0; $dfs ? $bit->hasNextData(1) : ($i <= $f['Levels']); $i++) {
                $pp = $bit->getUI8();
                $f['PrecinctSizes'][] = array('PPx' => $pp & 0x0F, 'PPy' => $pp >> 4);
            }
        }
        return $f;
    }
    /*
     * Levels of SPcod / SPcoc
     *   0 - 32: number of decomposition levels
     *   0x81 - 0xFF: T.801 | ISO/IEC 15444-2 Table A.9, DFS index (main header) or ADS index (tile-part header)
     */
    static function levelsString($levels, $inTilePart = false) {
        if (($levels & 0x80) === 0) {
            return (string) $levels;
        }
        $index = $levels & 0x7F;
        return "$levels (".(($index === 0) ? 'reserved' : ($inTilePart ? 'ADS' : 'DFS')." index $index").")";
    }
    /*
     * Transformation of SPcod / SPcoc
     *   0: 9-7 irreversible, 1: 5-3 reversible (T.800 Table A.20)
     *   2 - 255: ATK index (T.801 | ISO/IEC 15444-2 Table A.10)
     */
    static function transformationName($transformation) {
        if ($transformation === 0) {
            return '9-7 irreversible';
        }
        if ($transformation === 1) {
            return '5-3 reversible';
        }
        return "ATK index $transformation";
    }
    /*
     * meaning of Rsiz ('' for 0: no restriction)
     *   T.800 Table A.10 (profiles, bit 14: CAP), T.801 | ISO/IEC 15444-2 Table A.2 (bit 15)
     */
    static function rsizString($rsiz) {
        $items = array();
        if ($rsiz & 0x8000) {
            $caps = array();
            foreach (self::$part2CapabilityName as $bit => $name) {
                if ($rsiz & (1 << $bit)) {
                    $caps[] = $name;
                }
            }
            $items[] = 'Part 2'.(count($caps) ? ': '.implode(', ', $caps) : '');
        } elseif ($rsiz & 0x3000) {
            $items[] = 'reserved';
        } elseif ($rsiz & 0x0FFF) {
            $items[] = self::profileName($rsiz & 0x0FFF);
        }
        if ($rsiz & 0x4000) {
            $items[] = 'extended capabilities in CAP';
        }
        return implode(', ', $items);
    }
    static function profileName($p) {
        if (isset(self::$profileName[$p])) {
            return self::$profileName[$p];
        }
        $kind = $p >> 8;
        $sub = ($p >> 4) & 0x0F;
        $main = $p & 0x0F;
        if ((($kind === 1) || ($kind === 2)) && ($sub === 0)) {
            return 'Broadcast Contribution '.(($kind === 1) ? 'Single Tile' : 'Multi-tile')." Mainlevel $main";
        }
        if (($p === 0x0306) || ($p === 0x0307)) {
            return "Broadcast Contribution Multi-tile Reversible Mainlevel $main";
        }
        $imf = array(4 => '2k IMF Single Tile Lossy', 5 => '4k IMF Single Tile Lossy', 6 => '8k IMF Single Tile Lossy',
                     7 => '2k IMF Single/Multi Tile Reversible', 8 => '4k IMF Single/Multi Tile Reversible',
                     9 => '8k IMF Single/Multi Tile Reversible');
        if (isset($imf[$kind])) {
            return "{$imf[$kind]} Sublevel $sub Mainlevel $main";
        }
        return 'reserved';
    }
    /*
     * CAP fields => array(part => Ccap) for each Pcap_i set (T.800 A.5.2), Ccap null if missing
     */
    static function capabilities($f) {
        $caps = array();
        $k = 0;
        for ($part = 1; $part <= 32; $part++) {
            if ($f['Pcap'] & self::pcapBit($part)) {
                $caps[$part] = isset($f['Ccap'][$k]) ? $f['Ccap'][$k] : null;
                $k++;
            }
        }
        return $caps;
    }
    /*
     * Ccap15 (T.814 | ISO/IEC 15444-15 Table A.2, A.3)
     */
    static function ccap15String($c) {
        $set = array(0 => 'HTONLY', 1 => 'reserved', 2 => 'HTDECLARED', 3 => 'MIXED');
        $p = $c & 0x1F;
        $magb = ($p === 0) ? 8 : (($p < 20) ? $p + 8 : (($p < 31) ? 4 * ($p - 19) + 27 : 74));
        return implode(' ', array($set[$c >> 14], ($c & 0x2000) ? 'MULTIHT' : 'SINGLEHT', ($c & 0x1000) ? 'RGN' : 'RGNFREE',
                                  ($c & 0x0800) ? 'HETEROGENEOUS' : 'HOMOGENEOUS', ($c & 0x0020) ? 'HTIRV' : 'HTREV',
                                  "MAGB $magb"));
    }
    static function capabilitiesString($f) {
        $items = array();
        foreach (self::capabilities($f) as $part => $ccap) {
            $items[] = "Part $part".((($part === 15) && ! is_null($ccap)) ? ' ('.self::ccap15String($ccap).')' : '');
        }
        return implode(', ', $items);
    }
    /*
     * code-block style of SPcod / SPcoc ('' for 0)
     *   bit 6 = 0: T.800 Table A.19
     *   bit 6 = 1: HT code-blocks, bit 7 = 1: HT or T.800 code-blocks (T.814 | ISO/IEC 15444-15 A.4, Table A.3, A.4)
     */
    static function codeBlockStyleString($style) {
        if (($style & 0x40) === 0) {
            $names = array();
            $bits = 0x3F;
        } elseif (($style & 0x80) === 0) {
            $names = array('HT');
            $bits = 0x08;  // CAUSAL only (Table A.3)
        } else {
            $names = array('HT or Part 1');
            $bits = 0x3A;  // RESET, CAUSAL, ERTERM, SEGMARK (Table A.4)
        }
        foreach (self::$codeBlockStyleName as $bit => $name) {
            if ($style & $bits & $bit) {
                $names[] = $name;
            }
        }
        return implode(', ', $names);
    }
    function parseQuantization($bit, $length) {
        $s = $bit->getUI8();
        $f = array('Style' => $s & 0x1F, 'GuardBits' => $s >> 5, 'StepSizes' => array());
        if ($f['Style'] === 0) {
            for ($i = 1; $i < $length; $i++) {
                $f['StepSizes'][] = array('Exponent' => $bit->getUI8() >> 3);
            }
        } else {
            for ($i = 1; $i + 1 < $length; $i += 2) {
                $v = $bit->getUI16BE();
                $f['StepSizes'][] = array('Exponent' => $v >> 11, 'Mantissa' => $v & 0x7FF);
            }
        }
        return $f;
    }

    /*
     * build marker segment data from fields (marker length excluded)
     */
    function buildFields($marker, $f) {
        $bit = new IO_Bit();
        $compBytes = ($this->getCsiz() < 257) ? 1 : 2;
        $putComp = function($v) use ($bit, $compBytes) {
            return ($compBytes === 1) ? $bit->putUI8($v) : $bit->putUI16BE($v);
        };
        $name = self::markerName($marker);
        switch ($name) {
        case 'SIZ':
            foreach (array('Rsiz' => 2, 'Xsiz' => 4, 'Ysiz' => 4, 'XOsiz' => 4, 'YOsiz' => 4,
                           'XTsiz' => 4, 'YTsiz' => 4, 'XTOsiz' => 4, 'YTOsiz' => 4) as $n => $size) {
                ($size === 2) ? $bit->putUI16BE($f[$n]) : $bit->putUI32BE($f[$n]);
            }
            $bit->putUI16BE(count($f['Components']));
            foreach ($f['Components'] as $c) {
                $bit->putUI8($c['Ssiz']);
                $bit->putUI8($c['XRsiz']);
                $bit->putUI8($c['YRsiz']);
            }
            break;
        case 'COD':
            $bit->putUI8($f['Scod']);
            $bit->putUI8($f['ProgressionOrder']);
            $bit->putUI16BE($f['Layers']);
            $bit->putUI8($f['MCT']);
            $this->buildSPcod($bit, $f, $f['Scod']);
            break;
        case 'COC':
            $putComp($f['Ccoc']);
            $bit->putUI8($f['Scoc']);
            $this->buildSPcod($bit, $f, $f['Scoc']);
            break;
        case 'QCD':
            $this->buildQuantization($bit, $f);
            break;
        case 'QCC':
            $putComp($f['Cqcc']);
            $this->buildQuantization($bit, $f);
            break;
        case 'RGN':
            $putComp($f['Crgn']);
            $bit->putUI8($f['Srgn']);
            $bit->putUI8($f['SPrgn']);
            break;
        case 'COM':
            $bit->putUI16BE($f['Rcom']);
            $bit->putData($f['Ccom']);
            break;
        case 'SOT':
            $bit->putUI16BE($f['Isot']);
            $bit->putUI32BE($f['Psot']);
            $bit->putUI8($f['TPsot']);
            $bit->putUI8($f['TNsot']);
            break;
        default:
            throw new IO_JPEG2000_Exception("can not build $name marker from fields");
        }
        return $bit->output();
    }
    function buildSPcod($bit, $f, $s) {
        $bit->putUI8($f['Levels']);
        $bit->putUI8($f['xcb']);
        $bit->putUI8($f['ycb']);
        $bit->putUI8($f['CodeBlockStyle']);
        $bit->putUI8($f['Transformation']);
        if ($s & 1) {
            foreach ($f['PrecinctSizes'] as $pp) {
                $bit->putUI8(($pp['PPy'] << 4) | $pp['PPx']);
            }
        }
    }
    function buildQuantization($bit, $f) {
        $bit->putUI8(($f['GuardBits'] << 5) | $f['Style']);
        foreach ($f['StepSizes'] as $step) {
            if ($f['Style'] === 0) {
                $bit->putUI8($step['Exponent'] << 3);
            } else {
                $bit->putUI16BE(($step['Exponent'] << 11) | $step['Mantissa']);
            }
        }
    }
    function buildMarker($m) {
        $data = pack('n', $m['marker']);
        if (self::hasNoSegment($m['marker'])) {
            return $data;
        }
        $payload = is_null($m['data']) ? $this->buildFields($m['marker'], $m['fields']) : $m['data'];
        if (strlen($payload) + 2 > 0xFFFF) {  // the length field is 16 bits
            throw new IO_JPEG2000_Exception(self::markerName($m['marker'])." marker segment length:".(strlen($payload) + 2)." longer than 65535");
        }
        return $data.pack('n', strlen($payload) + 2).$payload;
    }
    /*
     * build
     *   Psot of each tile-part is recalculated (0 is kept as 0).
     */
    function build() {
        $data = '';
        foreach ($this->mainHeader as $m) {
            $data .= $this->buildMarker($m);
        }
        foreach ($this->tileParts as $idx => $tp) {
            $body = '';
            foreach (array_slice($tp['markers'], 1) as $m) {
                $body .= $this->buildMarker($m);
            }
            $body .= $tp['data'];
            $sot = $tp['markers'][0];
            if ($sot['fields']['Psot'] !== 0) {
                $psot = 12 + strlen($body);  // SOT marker segment is 12 bytes
                if ($sot['fields']['Psot'] !== $psot) {
                    $this->tileParts[$idx]['markers'][0]['fields']['Psot'] = $psot;
                    $sot['fields']['Psot'] = $psot;
                    $sot['data'] = null;
                }
            }
            $data .= $this->buildMarker($sot).$body;
        }
        if ($this->eoc) {
            $data .= pack('n', self::EOC);
        }
        return $data.$this->trailing;
    }

    /*
     * access
     */
    function getMarker($name) {
        foreach ($this->mainHeader as $m) {
            if ($m['name'] === $name) {
                return $m;
            }
        }
        return null;
    }
    function getComments() {
        $comments = array();
        foreach ($this->mainHeader as $m) {
            if (($m['name'] === 'COM') && (! is_null($m['fields']))) {
                $comments[] = $m['fields']['Ccom'];
            }
        }
        return $comments;
    }
    /*
     * $rcom: 1 (ISO/IEC 8859-15 (Latin) text) or 0 (binary), T.800 Table A.44
     */
    function addComment($text, $rcom = 1) {
        $this->mainHeader[] = array('marker' => 0xFF64, 'name' => 'COM', 'offset' => null,
                                    'data' => null, 'fields' => array('Rcom' => $rcom, 'Ccom' => $text));
    }
    function removeComments() {
        $count = count($this->mainHeader);
        $this->mainHeader = array_values(array_filter($this->mainHeader, function($m) {
            return $m['name'] !== 'COM';
        }));
        return $count - count($this->mainHeader);
    }
    function getInfo() {
        $info = array();
        $siz = $this->getMarker('SIZ');
        if (! is_null($siz) && ! is_null($siz['fields'])) {
            $s = $siz['fields'];
            $rsiz = self::rsizString($s['Rsiz']);
            $info['Profile'] = sprintf('0x%04X', $s['Rsiz']).(($rsiz === '') ? '' : " ($rsiz)");
            $cap = $this->getMarker('CAP');
            if (! is_null($cap) && ! is_null($cap['fields'])) {
                $info['Capabilities'] = self::capabilitiesString($cap['fields']);
            }
            $info['Width'] = $s['Xsiz'] - $s['XOsiz'];
            $info['Height'] = $s['Ysiz'] - $s['YOsiz'];
            $info['Components'] = array();
            foreach ($s['Components'] as $c) {
                $info['Components'][] = array('Depth' => ($c['Ssiz'] & 0x7F) + 1,
                                              'Signed' => ($c['Ssiz'] >> 7),
                                              'XRsiz' => $c['XRsiz'], 'YRsiz' => $c['YRsiz']);
            }
            $info['TileWidth'] = $s['XTsiz'];
            $info['TileHeight'] = $s['YTsiz'];
            if (($s['XTsiz'] > 0) && ($s['YTsiz'] > 0)) {  // 0 is not allowed (T.800 Table A.9), and divides by zero
                $info['Tiles'] = (int) (ceil(($s['Xsiz'] - $s['XTOsiz']) / $s['XTsiz']) *
                                        ceil(($s['Ysiz'] - $s['YTOsiz']) / $s['YTsiz']));
            }
        }
        $cod = $this->getMarker('COD');
        if (! is_null($cod) && ! is_null($cod['fields'])) {
            $c = $cod['fields'];
            $po = $c['ProgressionOrder'];
            $info['Progression'] = isset(self::$progressionName[$po]) ? self::$progressionName[$po] : $po;
            $info['Layers'] = $c['Layers'];
            $info['MCT'] = $c['MCT'];
            $info['Levels'] = ($c['Levels'] & 0x80) ? self::levelsString($c['Levels']) : $c['Levels'];
            $info['CodeBlock'] = (1 << ($c['xcb'] + 2)).'x'.(1 << ($c['ycb'] + 2));
            if ($c['CodeBlockStyle'] !== 0) {
                $info['CodeBlockStyle'] = self::codeBlockStyleString($c['CodeBlockStyle']);
            }
            $info['Wavelet'] = self::transformationName($c['Transformation']);
            $info['SOP'] = ($c['Scod'] >> 1) & 1;
            $info['EPH'] = ($c['Scod'] >> 2) & 1;
        }
        $qcd = $this->getMarker('QCD');
        if (! is_null($qcd) && ! is_null($qcd['fields'])) {
            $style = $qcd['fields']['Style'];
            $info['Quantization'] = isset(self::$quantizationName[$style]) ? self::$quantizationName[$style] : $style;
        }
        $info['TileParts'] = count($this->tileParts);
        $comments = $this->getComments();
        if (count($comments)) {
            $info['Comments'] = $comments;
        }
        return $info;
    }

    /*
     * dump
     */
    function dump($opts = array(), $indent = '') {
        foreach ($this->mainHeader as $m) {
            $this->dumpMarker($m, $opts, $indent);
        }
        foreach ($this->tileParts as $tp) {
            echo "{$indent}Tile-part offset:{$tp['offset']}".PHP_EOL;
            foreach ($tp['markers'] as $m) {
                $this->dumpMarker($m, $opts, $indent.'    ', true);
            }
            echo "{$indent}    (bitstream ".strlen($tp['data'])." bytes)".PHP_EOL;
        }
        if ($this->eoc) {
            echo "{$indent}EOC(0xFFD9)".PHP_EOL;
        }
        if (strlen($this->trailing)) {
            echo "{$indent}(trailing ".strlen($this->trailing)." bytes)".PHP_EOL;
        }
        foreach ($this->warnings as $warning) {
            echo "{$indent}Warning: $warning".PHP_EOL;
        }
    }
    function dumpMarker($m, $opts, $indent, $inTilePart = false) {
        echo $indent.$m['name'].sprintf('(0x%04X)', $m['marker']);
        if (! is_null($m['offset'])) {
            echo " offset:{$m['offset']}";
        }
        if (! is_null($m['data'])) {
            echo " length:".(strlen($m['data']) + 2);
        }
        echo PHP_EOL;
        $f = $m['fields'];
        $in = $indent.'    ';
        if (! is_null($f)) {
            switch ($m['name']) {
            case 'SIZ':
                $rsiz = self::rsizString($f['Rsiz']);
                echo "{$in}Rsiz:".sprintf('0x%04X', $f['Rsiz']).(($rsiz === '') ? '' : " ($rsiz)");
                echo " Xsiz:{$f['Xsiz']} Ysiz:{$f['Ysiz']} XOsiz:{$f['XOsiz']} YOsiz:{$f['YOsiz']}".PHP_EOL;
                echo "{$in}XTsiz:{$f['XTsiz']} YTsiz:{$f['YTsiz']} XTOsiz:{$f['XTOsiz']} YTOsiz:{$f['YTOsiz']} Csiz:{$f['Csiz']}".PHP_EOL;
                foreach ($f['Components'] as $i => $c) {
                    echo "{$in}[$i] depth:".(($c['Ssiz'] & 0x7F) + 1).(($c['Ssiz'] & 0x80) ? ' signed' : ' unsigned');
                    echo " XRsiz:{$c['XRsiz']} YRsiz:{$c['YRsiz']}".PHP_EOL;
                }
                break;
            case 'COD':
            case 'COC':
                if ($m['name'] === 'COD') {
                    $po = $f['ProgressionOrder'];
                    echo "{$in}Scod:{$f['Scod']} (precincts:".($f['Scod'] & 1)." SOP:".(($f['Scod'] >> 1) & 1)." EPH:".(($f['Scod'] >> 2) & 1).")";
                    echo " Progression:".(isset(self::$progressionName[$po]) ? self::$progressionName[$po] : $po);
                    echo " Layers:{$f['Layers']} MCT:{$f['MCT']}".PHP_EOL;
                } else {
                    echo "{$in}Ccoc:{$f['Ccoc']} Scoc:{$f['Scoc']}".PHP_EOL;
                }
                echo "{$in}Levels:".self::levelsString($f['Levels'], $inTilePart)." CodeBlock:".(1 << ($f['xcb'] + 2))."x".(1 << ($f['ycb'] + 2));
                $style = self::codeBlockStyleString($f['CodeBlockStyle']);
                echo sprintf(" CodeBlockStyle:0x%02X", $f['CodeBlockStyle']).(($style === '') ? '' : " ($style)");
                echo " Transformation:{$f['Transformation']} (".self::transformationName($f['Transformation']).")".PHP_EOL;
                if (isset($f['PrecinctSizes'])) {
                    $sizes = array();
                    foreach ($f['PrecinctSizes'] as $pp) {
                        $sizes[] = (1 << $pp['PPx']).'x'.(1 << $pp['PPy']);
                    }
                    echo "{$in}Precincts: ".implode(' ', $sizes).PHP_EOL;
                }
                break;
            case 'QCD':
            case 'QCC':
                if ($m['name'] === 'QCC') {
                    echo "{$in}Cqcc:{$f['Cqcc']}".PHP_EOL;
                }
                $style = $f['Style'];
                echo "{$in}Style:$style (".(isset(self::$quantizationName[$style]) ? self::$quantizationName[$style] : 'unknown').") GuardBits:{$f['GuardBits']}".PHP_EOL;
                $steps = array();
                foreach ($f['StepSizes'] as $step) {
                    $steps[] = isset($step['Mantissa']) ? "{$step['Exponent']}/{$step['Mantissa']}" : $step['Exponent'];
                }
                echo "{$in}StepSizes(".(($style === 0) ? 'exponent' : 'exponent/mantissa')."): ".implode(' ', $steps).PHP_EOL;
                break;
            case 'COM':
                echo "{$in}Rcom:{$f['Rcom']} ";
                echo ($f['Rcom'] === 1) ? $f['Ccom'] : "(".strlen($f['Ccom'])." bytes)";
                echo PHP_EOL;
                break;
            case 'CAP':
                echo "{$in}Pcap:".sprintf('0x%08X', $f['Pcap']);
                foreach (self::capabilities($f) as $part => $ccap) {
                    echo " Ccap$part:".(is_null($ccap) ? '-' : sprintf('0x%04X', $ccap));
                    if (($part === 15) && ! is_null($ccap)) {
                        echo " (".self::ccap15String($ccap).")";
                    }
                }
                echo PHP_EOL;
                break;
            case 'TLM':
                echo "{$in}Ztlm:{$f['Ztlm']} Stlm:".sprintf('0x%02X', $f['Stlm']).PHP_EOL;
                foreach ($f['TileParts'] as $t) {
                    echo "{$in}Ttlm:".(is_null($t['Ttlm']) ? '-' : $t['Ttlm'])." Ptlm:{$t['Ptlm']}".PHP_EOL;
                }
                break;
            default:
                $items = array();
                foreach ($f as $k => $v) {
                    $items[] = "$k:".(is_array($v) ? json_encode($v) : $v);
                }
                echo $in.implode(' ', $items).PHP_EOL;
                break;
            }
        }
        if ((! empty($opts['hexdump'])) && (! is_null($m['data'])) && strlen($m['data'])) {
            $bit = new IO_Bit();
            $bit->input($m['data']);
            $bit->hexdump(0, strlen($m['data']));
        }
    }
}
