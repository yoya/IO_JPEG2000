<?php

/*
  IO_JPEG2000 class - v1.0.0
  (c) 2026/11/27- yoya@awm.jp
  ref) ITU-T T.800 | ISO/IEC 15444-1 (JPEG 2000 core coding system)
 */

require_once dirname(__FILE__).'/JPEG2000/Box.php';
require_once dirname(__FILE__).'/JPEG2000/Codestream.php';

class IO_JPEG2000 {
    var $_jp2data = null;
    var $boxes = null;       // JP2 file format: top level boxes (null for a raw codestream)
    var $codestream = null;  // raw codestream (J2K): IO_JPEG2000_Codestream
    var $warnings = array();
    const JP2_SIGNATURE = "\x00\x00\x00\x0CjP  \x0D\x0A\x87\x0A";
    const CODESTREAM_SIGNATURE = "\xFF\x4F\xFF\x51";  // SOC, SIZ

    /*
     * parse JP2 (JPX) file or raw codestream (J2K, J2C)
     */
    function parse($jp2data) {
        $this->_jp2data = $jp2data;
        $this->boxes = null;
        $this->codestream = null;
        $this->warnings = array();
        if (substr($jp2data, 0, 12) === self::JP2_SIGNATURE) {
            $bit = new IO_Bit();
            $bit->input($jp2data);
            $this->boxes = $this->parseBoxes($bit, strlen($jp2data), '');
        } elseif (substr($jp2data, 0, 4) === self::CODESTREAM_SIGNATURE) {
            $this->codestream = new IO_JPEG2000_Codestream();
            $this->codestream->parse($jp2data);
        } else {
            throw new IO_JPEG2000_Exception("Not JPEG 2000 file (neither JP2 signature nor SOC marker)");
        }
    }
    function isJP2() {
        return ! is_null($this->boxes);
    }
    function parseBoxes($bit, $end, $parentType) {
        $boxes = array();
        while (true) {
            list($offset, $dummy) = $bit->getOffset();
            if ($offset >= $end) {
                break;
            }
            try {
                $boxes[] = $this->parseBox($bit, $end);
            } catch (Exception $e) {  // IO_JPEG2000_Exception, IO_Bit_Exception
                $where = ($parentType === '') ? 'top level' : $parentType;
                $this->warnings[] = "stop parsing $where at offset:$offset (".$e->getMessage().")";
                $bit->setOffset($end, 0);
                break;
            }
        }
        return $boxes;
    }
    function parseBox($bit, $end) {
        list($offset, $dummy) = $bit->getOffset();
        $lbox = $bit->getUI32BE();
        $type = $bit->getData(4);
        $box = new IO_JPEG2000_Box($type);
        $box->offset = $offset;
        if ($lbox === 1) {
            $length = $bit->getUI64BE();
            $box->headerLength = 16;
        } else {
            $length = $lbox;
            $box->headerLength = 8;
            if ($lbox === 0) {
                $box->lboxZero = true;
                $length = $end - $offset;
            }
        }
        if ($length < $box->headerLength) {
            throw new IO_JPEG2000_Exception("$type box length:$length too short");
        }
        if ($offset + $length > $end) {
            $this->warnings[] = "$type box at offset:$offset truncated (length:$length > ".($end - $offset).")";
            $box->truncated = true;
            $length = $end - $offset;
        }
        $box->length = $length;
        $contentOffset = $offset + $box->headerLength;
        $contentEnd = $offset + $length;
        if (IO_JPEG2000_Box::isSuperBox($type)) {
            $box->boxes = $this->parseBoxes($bit, $contentEnd, $type);
        } else {
            $box->data = $bit->getData($contentEnd - $contentOffset);
            if ($type === 'jp2c') {
                $box->codestream = new IO_JPEG2000_Codestream();
                try {
                    $box->codestream->parse($box->data, $contentOffset);
                } catch (Exception $e) {
                    $this->warnings[] = "jp2c box at offset:$offset ".$e->getMessage();
                    $box->codestream = null;
                }
            } else {
                try {
                    $box->fields = IO_JPEG2000_Box::parseContent($type, $box->data);
                } catch (Exception $e) {
                    $this->warnings[] = "$type box at offset:$offset ".$e->getMessage();
                }
            }
        }
        $bit->setOffset($contentEnd, 0);
        return $box;
    }

    /*
     * tree access
     *   $path: box types separated with '/' (ex. 'jp2h/colr')
     */
    function findAll($path) {
        if (! $this->isJP2()) {
            return array();
        }
        $root = new IO_JPEG2000_Box('jp2h');  // dummy superbox
        $root->boxes = $this->boxes;
        return $root->findAll($path);
    }
    function find($path) {
        $found = $this->findAll($path);
        return count($found) ? $found[0] : null;
    }
    /*
     * return IO_JPEG2000_Codestream (the first one for JP2) or null
     */
    function getCodestream() {
        if (! $this->isJP2()) {
            return $this->codestream;
        }
        foreach ($this->findAll('jp2c') as $box) {
            if (! is_null($box->codestream)) {
                return $box->codestream;
            }
        }
        return null;
    }
    function getICCProfile() {
        foreach ($this->findAll('jp2h/colr') as $colr) {
            if (isset($colr->fields['ICC'])) {
                return $colr->fields['ICC'];
            }
        }
        return null;
    }
    /*
     * replace the first colr box with an ICC profile.
     *   $meth: 2 (restricted ICC, JP2) or 3 (any ICC, JPX)
     */
    function setICCProfile($icc, $meth = 2) {
        $this->setColr(array('METH' => $meth, 'PREC' => 0, 'APPROX' => 0, 'ICC' => $icc));
    }
    /*
     * replace the first colr box with an enumerated colour space (ex. 16: sRGB, 17: greyscale)
     */
    function setEnumColourSpace($enumCS) {
        $this->setColr(array('METH' => 1, 'PREC' => 0, 'APPROX' => 0, 'EnumCS' => $enumCS));
    }
    function setColr($fields) {
        $jp2h = $this->find('jp2h');
        if (is_null($jp2h)) {
            throw new IO_JPEG2000_Exception("no jp2h box");
        }
        $colr = $jp2h->find('colr');
        if (is_null($colr)) {
            $colr = new IO_JPEG2000_Box('colr');
            $jp2h->boxes[] = $colr;
        }
        $colr->fields = $fields;
        $colr->data = null;
    }
    /*
     * summary of the image
     */
    function getInfo() {
        $info = array('Format' => 'J2K (codestream)');
        if ($this->isJP2()) {
            $ftyp = $this->find('ftyp');
            $br = (is_null($ftyp) || is_null($ftyp->fields)) ? '' : trim($ftyp->fields['BR']);
            $info['Format'] = ($br === 'jpx') ? 'JPX' : (($br === 'jph') ? 'JPH' : 'JP2');
            if (! is_null($ftyp) && ! is_null($ftyp->fields)) {
                $info['Compatibility'] = implode(',', $ftyp->fields['CL']);
            }
            $colr = $this->find('jp2h/colr');
            if (! is_null($colr) && ! is_null($colr->fields)) {
                $f = $colr->fields;
                if (isset($f['EnumCS'])) {
                    $cs = $f['EnumCS'];
                    $info['ColourSpace'] = isset(IO_JPEG2000_Box::$enumCSName[$cs]) ? IO_JPEG2000_Box::$enumCSName[$cs] : "EnumCS:$cs";
                } elseif (isset($f['COLPRIMS'])) {
                    $info['ColourSpace'] = 'H.273 '.IO_JPEG2000_Box::h273String($f);
                } elseif (isset($f['ICC'])) {
                    $info['ColourSpace'] = 'ICC';
                    $info['ICCProfile'] = strlen($f['ICC']).' bytes';
                } else {
                    $info['ColourSpace'] = "METH:{$f['METH']}";
                }
            }
            if (! is_null($this->find('jp2h/pclr'))) {
                $info['Palette'] = $this->find('jp2h/pclr')->fields['NE'].' entries';
            }
            $cdef = $this->find('jp2h/cdef');
            if (! is_null($cdef) && ! is_null($cdef->fields)) {
                foreach ($cdef->fields['Channels'] as $c) {
                    if (($c['Typ'] === 1) || ($c['Typ'] === 2)) {
                        $info['Alpha'] = IO_JPEG2000_Box::$channelTypeName[$c['Typ']];
                    }
                }
            }
            foreach (array('jp2h/res /resc' => 'CaptureResolution', 'jp2h/res /resd' => 'DisplayResolution') as $path => $name) {
                $res = $this->find($path);
                if (! is_null($res) && ! is_null($res->fields)) {
                    $dpi = $res->resolutionDPI();
                    if (! is_null($dpi)) {
                        $info[$name] = sprintf('%.2fx%.2f dpi', $dpi['Horizontal'], $dpi['Vertical']);
                    }
                }
            }
            $others = array();
            foreach ($this->boxes as $box) {
                if (! in_array($box->type, array('jP  ', 'ftyp', 'jp2h', 'jp2c'), true)) {
                    $others[] = $box->type;
                }
            }
            if (count($others)) {
                $info['OtherBoxes'] = implode(',', $others);
            }
        }
        $codestream = $this->getCodestream();
        if (! is_null($codestream)) {
            $info += $codestream->getInfo();
        }
        return $info;
    }

    /*
     * dump
     *   opts: hexdump => dump box contents and marker segments in hex
     */
    function dump($opts = array()) {
        if (! $this->isJP2()) {
            $this->codestream->dump($opts);
        } else {
            foreach ($this->boxes as $box) {
                $this->dumpBox($box, $opts, '');
            }
        }
        foreach ($this->warnings as $warning) {
            echo "Warning: $warning".PHP_EOL;
        }
    }
    function dumpBox($box, $opts, $indent) {
        echo "{$indent}Box:{$box->type}";
        if (! is_null($box->offset)) {
            echo " offset:{$box->offset} length:{$box->length}";
            echo ($box->headerLength === 16) ? " (XLBox)" : "";
            echo $box->lboxZero ? " (LBox:0)" : "";
            echo $box->truncated ? " (truncated)" : "";
        }
        echo PHP_EOL;
        $in = $indent.'    ';
        if (! is_null($box->boxes)) {
            foreach ($box->boxes as $child) {
                $this->dumpBox($child, $opts, $in);
            }
            return;
        }
        if ($box->type === 'jp2c') {
            if (! is_null($box->codestream)) {
                $box->codestream->dump($opts, $in);
            }
            return;
        }
        if (! is_null($box->fields)) {
            echo $in.$box->fieldsString().PHP_EOL;
            if (($box->type === 'xml ') && (! empty($opts['verbose']))) {
                echo $box->fields['XML'].PHP_EOL;
            }
        }
        if ((! empty($opts['hexdump'])) && (! is_null($box->data)) && strlen($box->data)) {
            $bit = new IO_Bit();
            $bit->input($box->data);
            $bit->hexdump(0, strlen($box->data));
        }
    }

    /*
     * build
     *   jp2c box contents are built from the codestream (Psot recalculated).
     */
    function build() {
        if (! $this->isJP2()) {
            return $this->codestream->build();
        }
        return $this->buildBoxes($this->boxes, true);
    }
    function buildBoxes($boxes, $isTop) {
        $data = '';
        $last = count($boxes) - 1;
        foreach ($boxes as $idx => $box) {
            $data .= $this->buildBox($box, $isTop && ($idx === $last));
        }
        return $data;
    }
    function buildBox($box, $isLast) {
        if (! is_null($box->boxes)) {
            $content = $this->buildBoxes($box->boxes, false);
        } elseif (($box->type === 'jp2c') && (! is_null($box->codestream))) {
            $content = $box->codestream->build();
        } else {
            $content = $box->buildContent();
        }
        $length = 8 + strlen($content);
        if ($box->lboxZero && $isLast) {
            return pack('N', 0).$box->type.$content;
        }
        if (($box->headerLength === 16) || ($length > 0xFFFFFFFF)) {
            $length += 8;
            return pack('N', 1).$box->type.pack('NN', $length >> 32, $length & 0xFFFFFFFF).$content;
        }
        return pack('N', $length).$box->type.$content;
    }
    /*
     * wrap a raw codestream into a JP2 file
     *   (a JPH file for an HTJ2K codestream: ITU-T T.814 | ISO/IEC 15444-15 Annex D)
     *   opts: icc   => ICC profile (default: enumerated sRGB, or greyscale for 1 or 2 components)
     *         alpha => true: the last component is opacity (cdef box)
     */
    static function buildJP2FromCodestream($codestreamData, $opts = array()) {
        $codestream = new IO_JPEG2000_Codestream();
        $codestream->parse($codestreamData);
        $siz = $codestream->getMarker('SIZ');
        if (is_null($siz) || is_null($siz['fields'])) {
            throw new IO_JPEG2000_Exception("no SIZ marker");
        }
        $s = $siz['fields'];
        $brand = self::fileBrandForCodestream($codestream);
        $nc = $s['Csiz'];
        $ssiz = array();
        foreach ($s['Components'] as $c) {
            $ssiz[] = $c['Ssiz'];
        }
        $same = (count(array_unique($ssiz)) === 1);
        $jp2h = new IO_JPEG2000_Box('jp2h');
        $jp2h->boxes[] = new IO_JPEG2000_Box('ihdr', array(
            'HEIGHT' => $s['Ysiz'] - $s['YOsiz'], 'WIDTH' => $s['Xsiz'] - $s['XOsiz'],
            'NC' => $nc, 'BPC' => $same ? $ssiz[0] : 0xFF, 'C' => 7, 'UnkC' => 0, 'IPR' => 0));
        if (! $same) {
            $jp2h->boxes[] = new IO_JPEG2000_Box('bpcc', array('BPC' => $ssiz));
        }
        if (isset($opts['icc'])) {
            $colr = array('METH' => 2, 'PREC' => 0, 'APPROX' => 0, 'ICC' => $opts['icc']);
        } else {
            $colr = array('METH' => 1, 'PREC' => 0, 'APPROX' => 0, 'EnumCS' => ($nc <= 2) ? 17 : 16);
        }
        $jp2h->boxes[] = new IO_JPEG2000_Box('colr', $colr);
        if (! empty($opts['alpha'])) {
            $channels = array();
            for ($i = 0; $i < $nc - 1; $i++) {
                $channels[] = array('Cn' => $i, 'Typ' => 0, 'Asoc' => $i + 1);
            }
            $channels[] = array('Cn' => $nc - 1, 'Typ' => 1, 'Asoc' => 0);
            $jp2h->boxes[] = new IO_JPEG2000_Box('cdef', array('Channels' => $channels));
        }
        $jp2c = new IO_JPEG2000_Box('jp2c');
        $jp2c->codestream = $codestream;
        $jp2 = new IO_JPEG2000();
        $jp2->boxes = array(
            new IO_JPEG2000_Box('jP  ', array('Signature' => 0x0D0A870A)),
            new IO_JPEG2000_Box('ftyp', array('BR' => $brand, 'MinV' => 0, 'CL' => array($brand))),
            $jp2h,
            $jp2c,
        );
        return $jp2->build();
    }
    /*
     * brand of the file that can hold the codestream
     *   'jp2 ': the codestream needs only ITU-T T.800 | ISO/IEC 15444-1
     *   'jph ': HTJ2K (Pcap15 of the CAP marker, T.814 Annex D.3)
     *   a codestream with ISO/IEC 15444-2 extensions needs a JPX file (with a reader requirements box),
     *   which is not written here: exception
     */
    static function fileBrandForCodestream($codestream) {
        $siz = $codestream->getMarker('SIZ');
        $rsiz = (is_null($siz) || is_null($siz['fields'])) ? 0 : $siz['fields']['Rsiz'];
        $cap = $codestream->getMarker('CAP');
        $pcap = (is_null($cap) || is_null($cap['fields'])) ? 0 : $cap['fields']['Pcap'];
        if (($rsiz & 0x8000) || ($pcap & IO_JPEG2000_Codestream::pcapBit(2))) {
            throw new IO_JPEG2000_Exception(sprintf("the codestream uses ISO/IEC 15444-2 extensions (Rsiz:0x%04X Pcap:0x%08X): ".
                                                    "it needs a JPX file, which is not supported", $rsiz, $pcap));
        }
        if ($pcap & IO_JPEG2000_Codestream::pcapBit(15)) {
            return 'jph ';
        }
        return 'jp2 ';
    }
}
