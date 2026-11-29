<?php
/*
  IO_JPEG2000_Box class
  (c) 2026/11/27- yoya@awm.jp
  ref) ITU-T T.800 | ISO/IEC 15444-1 Annex I (JP2 file format syntax)
*/

if (is_readable('vendor/autoload.php')) {
    require_once 'vendor/autoload.php';
} else {
    require_once 'IO/Bit.php';
}
require_once dirname(__FILE__).'/Exception.php';
require_once dirname(__FILE__).'/Codestream.php';

class IO_JPEG2000_Box {
    var $type;              // 4 characters (ex. 'jp2h', 'colr')
    var $fields = null;     // parsed content
    var $data = null;       // original content (null: built from $fields)
    var $boxes = null;      // superbox children
    var $codestream = null; // jp2c: IO_JPEG2000_Codestream
    var $offset = null;     // box start offset in the parsed file
    var $length = null;     // box length read (header included)
    var $headerLength = null;
    var $lboxZero = false;  // LBox was 0 (box extends to the end of file)
    var $truncated = false;

    // T.800 Annex I, T.801 | ISO/IEC 15444-2 Annex M (comp M.11.10, drep M.11.15, jclx M.11.21, j2cx M.11.23, grp M.11.25)
    static $superBoxTypes = array('jp2h', 'res ', 'uinf', 'jpch', 'jplh', 'cgrp', 'ftbl', 'asoc',
                                  'comp', 'drep', 'jclx', 'j2cx', 'grp ');
    static $enumCSName = array(
        0 => 'bi-level', 1 => 'YCbCr(1)', 3 => 'YCbCr(2)', 4 => 'YCbCr(3)', 9 => 'PhotoYCC',
        11 => 'CMY', 12 => 'CMYK', 13 => 'YCCK', 14 => 'CIELab', 15 => 'bi-level(2)',
        16 => 'sRGB', 17 => 'greyscale', 18 => 'sYCC', 19 => 'CIEJab', 20 => 'e-sRGB',
        21 => 'ROMM-RGB', 22 => 'YPbPr(1125/60)', 23 => 'YPbPr(1250/50)', 24 => 'e-sYCC',
        25 => 'scRGB', 26 => 'scRGB grey');  // T.801 | ISO/IEC 15444-2 Table M.25
    static $channelTypeName = array(0 => 'colour', 1 => 'opacity', 2 => 'premultiplied opacity', 65535 => 'unspecified');
    // code points of Rec. ITU-T H.273 for the parameterized colourspace (colr METH 5)
    static $colourPrimariesName = array(
        1 => 'BT.709', 2 => 'unspecified', 4 => 'BT.470M', 5 => 'BT.601 625', 6 => 'BT.601 525', 7 => 'SMPTE 240M',
        8 => 'generic film', 9 => 'BT.2020', 10 => 'SMPTE ST 428-1', 11 => 'SMPTE RP 431-2', 12 => 'SMPTE EG 432-1',
        22 => 'EBU Tech. 3213-E');
    static $transferCharacteristicsName = array(
        1 => 'BT.709', 2 => 'unspecified', 4 => 'gamma 2.2', 5 => 'gamma 2.8', 6 => 'BT.601', 7 => 'SMPTE 240M',
        8 => 'linear', 9 => 'log 100:1', 10 => 'log 316:1', 11 => 'IEC 61966-2-4', 12 => 'BT.1361', 13 => 'IEC 61966-2-1',
        14 => 'BT.2020 10 bit', 15 => 'BT.2020 12 bit', 16 => 'SMPTE ST 2084 (PQ)', 17 => 'SMPTE ST 428-1',
        18 => 'ARIB STD-B67 (HLG)');
    static $matrixCoefficientsName = array(
        0 => 'identity', 1 => 'BT.709', 2 => 'unspecified', 4 => 'FCC', 5 => 'BT.601 625', 6 => 'BT.601 525',
        7 => 'SMPTE 240M', 8 => 'YCgCo', 9 => 'BT.2020 non-constant', 10 => 'BT.2020 constant', 11 => 'SMPTE ST 2085',
        12 => 'chromaticity-derived non-constant', 13 => 'chromaticity-derived constant', 14 => 'ICtCp');

    function __construct($type, $fields = null) {
        if (strlen($type) !== 4) {
            throw new IO_JPEG2000_Exception("box type must be 4 characters:$type");
        }
        $this->type = $type;
        if (self::isSuperBox($type)) {
            $this->boxes = array();
        } else {
            $this->fields = $fields;
        }
    }
    static function isSuperBox($type) {
        return in_array($type, self::$superBoxTypes, true);
    }

    /*
     * tree access
     *   $path: box types separated with '/' (ex. 'jp2h/colr')
     */
    function findAll($path) {
        $types = explode('/', $path);
        $type = array_shift($types);
        $rest = implode('/', $types);
        $found = array();
        if (is_null($this->boxes)) {
            return $found;
        }
        foreach ($this->boxes as $box) {
            if ($box->type !== $type) {
                continue;
            }
            if ($rest === '') {
                $found[] = $box;
            } else {
                $found = array_merge($found, $box->findAll($rest));
            }
        }
        return $found;
    }
    function find($path) {
        $found = $this->findAll($path);
        return count($found) ? $found[0] : null;
    }

    /*
     * content
     */
    static function parseContent($type, $data) {
        $bit = new IO_Bit();
        $bit->input($data);
        $len = strlen($data);
        $f = array();
        switch ($type) {
        case 'jP  ':
            $f['Signature'] = $bit->getUI32BE();
            break;
        case 'ftyp':
            $f['BR'] = $bit->getData(4);
            $f['MinV'] = $bit->getUI32BE();
            $f['CL'] = array();
            while ($bit->hasNextData(4)) {
                $f['CL'][] = $bit->getData(4);
            }
            break;
        case 'ihdr':
            $f['HEIGHT'] = $bit->getUI32BE();
            $f['WIDTH'] = $bit->getUI32BE();
            $f['NC'] = $bit->getUI16BE();
            $f['BPC'] = $bit->getUI8();
            $f['C'] = $bit->getUI8();
            $f['UnkC'] = $bit->getUI8();
            $f['IPR'] = $bit->getUI8();
            break;
        case 'bpcc':
            $f['BPC'] = array_values(unpack('C*', $data));
            return $f;
        case 'colr':
            $f['METH'] = $bit->getUI8();
            $f['PREC'] = $bit->getSI8();
            $f['APPROX'] = $bit->getUI8();
            if ($f['METH'] === 1) {
                $f['EnumCS'] = $bit->getUI32BE();
                // EP of CIELab (14) and CIEJab (19): T.801 | ISO/IEC 15444-2 M.11.7.4 (absent: default values)
                if ((($f['EnumCS'] === 14) || ($f['EnumCS'] === 19)) && ($len > 7)) {
                    $f['EP'] = substr($data, 7);
                    return $f;
                }
            } elseif (($f['METH'] === 2) || ($f['METH'] === 3)) {
                $f['ICC'] = substr($data, 3);
                return $f;
            } elseif (($f['METH'] === 5) && ($len === 10)) {
                // parameterized colourspace (Rec. ITU-T H.273): T.814 | ISO/IEC 15444-15 D.4.3, T.801 M.11.7.3.4
                $f['COLPRIMS'] = $bit->getUI16BE();
                $f['TRANSFC'] = $bit->getUI16BE();
                $f['MATCOEFFS'] = $bit->getUI16BE();
                $v = $bit->getUI8();
                $f['VIDFRNG'] = $v >> 7;
                $f['VIDFRNG_RSVD'] = $v & 0x7F;
            } else {
                $f['Data'] = substr($data, 3);
                return $f;
            }
            break;
        case 'pclr':
            $f['NE'] = $bit->getUI16BE();
            $f['NPC'] = $bit->getUI8();
            $f['B'] = array();
            for ($i = 0; $i < $f['NPC']; $i++) {
                $f['B'][] = $bit->getUI8();
            }
            $f['Entries'] = array();
            for ($j = 0; $j < $f['NE']; $j++) {
                $entry = array();
                foreach ($f['B'] as $b) {
                    $bytes = (int) ceil((($b & 0x7F) + 1) / 8);
                    $v = 0;
                    for ($k = 0; $k < $bytes; $k++) {
                        $v = ($v << 8) | $bit->getUI8();
                    }
                    $entry[] = $v;
                }
                $f['Entries'][] = $entry;
            }
            break;
        case 'cmap':
            $f['Channels'] = array();
            while ($bit->hasNextData(4)) {
                $f['Channels'][] = array('CMP' => $bit->getUI16BE(), 'MTYP' => $bit->getUI8(), 'PCOL' => $bit->getUI8());
            }
            break;
        case 'cdef':
            $n = $bit->getUI16BE();
            $f['Channels'] = array();
            for ($i = 0; $i < $n; $i++) {
                $f['Channels'][] = array('Cn' => $bit->getUI16BE(), 'Typ' => $bit->getUI16BE(), 'Asoc' => $bit->getUI16BE());
            }
            break;
        case 'resc':
        case 'resd':
            $f['VR_N'] = $bit->getUI16BE();
            $f['VR_D'] = $bit->getUI16BE();
            $f['HR_N'] = $bit->getUI16BE();
            $f['HR_D'] = $bit->getUI16BE();
            $f['VR_E'] = $bit->getSI8();
            $f['HR_E'] = $bit->getSI8();
            break;
        case 'xml ':
            $f['XML'] = $data;
            return $f;
        case 'uuid':
            $f['UUID'] = bin2hex($bit->getData(16));
            $f['Data'] = substr($data, 16);
            return $f;
        case 'ulst':
            $n = $bit->getUI16BE();
            $f['UUIDs'] = array();
            for ($i = 0; $i < $n; $i++) {
                $f['UUIDs'][] = bin2hex($bit->getData(16));
            }
            break;
        case 'url ':
            $f['VERS'] = $bit->getUI8();
            $f['FLAG'] = $bit->getUI24BE();
            $f['LOC'] = rtrim(substr($data, 4), "\0");
            return $f;
        default:
            return null;
        }
        if ($bit->hasNextData(1)) {
            list($pos, $dummy) = $bit->getOffset();
            throw new IO_JPEG2000_Exception("$type box has ".($len - $pos)." extra bytes");
        }
        return $f;
    }
    function buildContent() {
        if (! is_null($this->data)) {
            return $this->data;
        }
        $f = $this->fields;
        $bit = new IO_Bit();
        switch ($this->type) {
        case 'jP  ':
            $bit->putUI32BE($f['Signature']);
            break;
        case 'ftyp':
            $bit->putData($f['BR'], 4);
            $bit->putUI32BE($f['MinV']);
            foreach ($f['CL'] as $cl) {
                $bit->putData($cl, 4);
            }
            break;
        case 'ihdr':
            $bit->putUI32BE($f['HEIGHT']);
            $bit->putUI32BE($f['WIDTH']);
            $bit->putUI16BE($f['NC']);
            $bit->putUI8($f['BPC']);
            $bit->putUI8($f['C']);
            $bit->putUI8($f['UnkC']);
            $bit->putUI8($f['IPR']);
            break;
        case 'bpcc':
            foreach ($f['BPC'] as $bpc) {
                $bit->putUI8($bpc);
            }
            break;
        case 'colr':
            $bit->putUI8($f['METH']);
            $bit->putSI8($f['PREC']);
            $bit->putUI8($f['APPROX']);
            if ($f['METH'] === 1) {
                $bit->putUI32BE($f['EnumCS']);
                if (isset($f['EP'])) {
                    $bit->putData($f['EP']);
                }
            } elseif (($f['METH'] === 2) || ($f['METH'] === 3)) {
                $bit->putData($f['ICC']);
            } elseif (($f['METH'] === 5) && isset($f['COLPRIMS'])) {
                $bit->putUI16BE($f['COLPRIMS']);
                $bit->putUI16BE($f['TRANSFC']);
                $bit->putUI16BE($f['MATCOEFFS']);
                $bit->putUI8(($f['VIDFRNG'] << 7) | $f['VIDFRNG_RSVD']);
            } else {
                $bit->putData($f['Data']);
            }
            break;
        case 'cdef':
            $bit->putUI16BE(count($f['Channels']));
            foreach ($f['Channels'] as $c) {
                $bit->putUI16BE($c['Cn']);
                $bit->putUI16BE($c['Typ']);
                $bit->putUI16BE($c['Asoc']);
            }
            break;
        case 'resc':
        case 'resd':
            foreach (array('VR_N', 'VR_D', 'HR_N', 'HR_D') as $name) {
                $bit->putUI16BE($f[$name]);
            }
            $bit->putSI8($f['VR_E']);
            $bit->putSI8($f['HR_E']);
            break;
        case 'xml ':
            $bit->putData($f['XML']);
            break;
        case 'uuid':
            $bit->putData(hex2bin($f['UUID']));
            $bit->putData($f['Data']);
            break;
        case 'url ':
            $bit->putUI8($f['VERS']);
            $bit->putUI8(($f['FLAG'] >> 16) & 0xFF);
            $bit->putUI16BE($f['FLAG'] & 0xFFFF);
            $bit->putData($f['LOC']."\0");
            break;
        default:
            throw new IO_JPEG2000_Exception("can not build {$this->type} box from fields");
        }
        return $bit->output();
    }
    /*
     * colr METH 5 fields: COLPRIMS:9(BT.2020) TRANSFC:16(SMPTE ST 2084 (PQ)) MATCOEFFS:9(...) VIDFRNG:1
     */
    static function h273String($f) {
        return "COLPRIMS:".self::codeName(self::$colourPrimariesName, $f['COLPRIMS']).
            " TRANSFC:".self::codeName(self::$transferCharacteristicsName, $f['TRANSFC']).
            " MATCOEFFS:".self::codeName(self::$matrixCoefficientsName, $f['MATCOEFFS']).
            " VIDFRNG:{$f['VIDFRNG']}";
    }
    static function codeName($names, $v) {
        return isset($names[$v]) ? "$v({$names[$v]})" : (string) $v;
    }
    /*
     * EP of the enumerated method (T.801 | ISO/IEC 15444-2 Table M.30 CIELab, M.31 CIEJab)
     */
    static function epString($enumCS, $ep) {
        if (($enumCS === 14) && (strlen($ep) === 28)) {
            $v = array_values(unpack('N7', $ep));
            return vsprintf('EP:RL:%d OL:%d RA:%d OA:%d RB:%d OB:%d IL:0x%08X', $v);
        }
        if (($enumCS === 19) && (strlen($ep) === 24)) {
            $v = array_values(unpack('N6', $ep));
            return vsprintf('EP:RJ:%d OJ:%d RA:%d OA:%d RB:%d OB:%d', $v);
        }
        return "EP:".strlen($ep)." bytes";
    }
    /*
     * resolution in pixels per inch, or null
     */
    function resolutionDPI() {
        if (($this->type !== 'resc') && ($this->type !== 'resd')) {
            return null;
        }
        $f = $this->fields;
        if (! $f['VR_D'] || ! $f['HR_D']) {
            return null;
        }
        $v = $f['VR_N'] / $f['VR_D'] * pow(10, $f['VR_E']) * 0.0254;  // per meter to per inch
        $h = $f['HR_N'] / $f['HR_D'] * pow(10, $f['HR_E']) * 0.0254;
        return array('Horizontal' => $h, 'Vertical' => $v);
    }
    function fieldsString() {
        $f = $this->fields;
        switch ($this->type) {
        case 'jP  ':
            return sprintf('Signature:0x%08X', $f['Signature']);
        case 'ftyp':
            return "BR:{$f['BR']} MinV:{$f['MinV']} CL:".implode(',', $f['CL']);
        case 'ihdr':
            $bpc = ($f['BPC'] === 0xFF) ? 'varies' : ((($f['BPC'] & 0x7F) + 1).(($f['BPC'] & 0x80) ? ' signed' : ''));
            return "HEIGHT:{$f['HEIGHT']} WIDTH:{$f['WIDTH']} NC:{$f['NC']} BPC:{$f['BPC']}($bpc) C:{$f['C']} UnkC:{$f['UnkC']} IPR:{$f['IPR']}";
        case 'bpcc':
            return "BPC:".implode(',', $f['BPC']);
        case 'colr':
            $str = "METH:{$f['METH']} PREC:{$f['PREC']} APPROX:{$f['APPROX']}";
            if (isset($f['EnumCS'])) {
                $cs = $f['EnumCS'];
                $str .= " EnumCS:$cs".(isset(self::$enumCSName[$cs]) ? '('.self::$enumCSName[$cs].')' : '');
                return isset($f['EP']) ? $str.' '.self::epString($cs, $f['EP']) : $str;
            }
            if (isset($f['COLPRIMS'])) {
                return $str.' '.self::h273String($f);
            }
            if (isset($f['ICC'])) {
                $icc = $f['ICC'];
                $str .= " ICC:".strlen($icc)." bytes";
                if (strlen($icc) >= 20) {
                    $str .= " (".substr($icc, 12, 4)." ".substr($icc, 16, 4).")"; // device class, colour space
                }
                return $str;
            }
            return $str." Data:".strlen($f['Data'])." bytes";
        case 'pclr':
            return "NE:{$f['NE']} NPC:{$f['NPC']} B:".implode(',', $f['B']);
        case 'cmap':
            $items = array();
            foreach ($f['Channels'] as $c) {
                $items[] = "(CMP:{$c['CMP']} MTYP:{$c['MTYP']} PCOL:{$c['PCOL']})";
            }
            return implode(' ', $items);
        case 'cdef':
            $items = array();
            foreach ($f['Channels'] as $c) {
                $typ = isset(self::$channelTypeName[$c['Typ']]) ? self::$channelTypeName[$c['Typ']] : $c['Typ'];
                $items[] = "(Cn:{$c['Cn']} Typ:$typ Asoc:{$c['Asoc']})";
            }
            return implode(' ', $items);
        case 'resc':
        case 'resd':
            $dpi = $this->resolutionDPI();
            $str = "VR:{$f['VR_N']}/{$f['VR_D']}e{$f['VR_E']} HR:{$f['HR_N']}/{$f['HR_D']}e{$f['HR_E']}";
            if (! is_null($dpi)) {
                $str .= sprintf(" (%.2fx%.2f dpi)", $dpi['Horizontal'], $dpi['Vertical']);
            }
            return $str;
        case 'xml ':
            return "XML:".strlen($f['XML'])." bytes";
        case 'uuid':
            return "UUID:{$f['UUID']} Data:".strlen($f['Data'])." bytes";
        case 'ulst':
            return "UUIDs:".implode(',', $f['UUIDs']);
        case 'url ':
            return "VERS:{$f['VERS']} FLAG:{$f['FLAG']} LOC:{$f['LOC']}";
        }
        return '';
    }
}
