IO_JPEG2000
===========

Japanese version: [README.md](README.md)

A PHP library for interpreting and editing JPEG 2000 JP2 files and codestreams (J2K). It requires IO_Bit.
It reads the JP2 boxes and the markers and tile-parts of the codestream, dumps them, changes values, and builds the file again.
It summarizes the image, extracts and replaces the ICC profile, edits comments (COM), extracts the codestream and wraps a codestream into JP2 (JPH for an HTJ2K codestream).
It does not decode the image data (wavelet, entropy coding).
Not limited in use, free to copy and modify under the MIT license.

# License

MIT License

# Install

```
% composer require yoya/io_jpeg2000
```

# Usage

The examples below use the files in `test/`.

- jp2info.php (summary: size, colour space, components, tiles, decomposition levels, layers, progression order, wavelet, quantization, comments)

```
% php vendor/yoya/io_jpeg2000/sample/jp2info.php rgb.jp2
Format: JP2
Compatibility: jp2 
ColourSpace: sRGB
Profile: 0x0000
Width: 64
Height: 48
Component[0]: depth:16 subsampling:1x1
Component[1]: depth:16 subsampling:1x1
Component[2]: depth:16 subsampling:1x1
TileWidth: 64
TileHeight: 48
Tiles: 1
Progression: LRCP
Layers: 1
MCT: 1
Levels: 5
CodeBlock: 64x64
Wavelet: 5-3 reversible
SOP: 0
EPH: 0
Quantization: none
TileParts: 1
Comment: Created by OpenJPEG version 2.5.4
```

- jp2dump.php (dump of the boxes and markers. `-h` adds a hex dump of the contents, `-v` prints the xml box)

```
% php vendor/yoya/io_jpeg2000/sample/jp2dump.php -f rgb.jp2
Box:jP   offset:0 length:12
    Signature:0x0D0A870A
Box:ftyp offset:12 length:20
    BR:jp2  MinV:0 CL:jp2 
Box:jp2h offset:32 length:45
    Box:ihdr offset:40 length:22
        HEIGHT:48 WIDTH:64 NC:3 BPC:15(16) C:7 UnkC:0 IPR:0
    Box:colr offset:62 length:15
        METH:1 PREC:0 APPROX:0 EnumCS:16(sRGB)
Box:jp2c offset:77 length:3154
    SOC(0xFF4F) offset:85
    SIZ(0xFF51) offset:87 length:47
        Rsiz:0x0000 Xsiz:64 Ysiz:48 XOsiz:0 YOsiz:0
        XTsiz:64 YTsiz:48 XTOsiz:0 YTOsiz:0 Csiz:3
        [0] depth:16 unsigned XRsiz:1 YRsiz:1
        [1] depth:16 unsigned XRsiz:1 YRsiz:1
        [2] depth:16 unsigned XRsiz:1 YRsiz:1
    COD(0xFF52) offset:136 length:12
        Scod:0 (precincts:0 SOP:0 EPH:0) Progression:LRCP Layers:1 MCT:1
        Levels:5 CodeBlock:64x64 CodeBlockStyle:0x00 Transformation:1 (5-3 reversible)
(omit)
```

- jp2colr.php (replace the colour space with an ICC profile `-i` or an enumerated colour space `-e`)

```
% php vendor/yoya/io_jpeg2000/sample/jp2colr.php -f rgb.jp2 -i sRGB.icc > icc.jp2
% php vendor/yoya/io_jpeg2000/sample/jp2colr.php -f icc.jp2 -e 16 > srgb.jp2
```

- jp2extract.php (extract the codestream `-c` or the ICC profile `-i`)

```
% php vendor/yoya/io_jpeg2000/sample/jp2extract.php -f rgb.jp2 -c > rgb.j2k
% php vendor/yoya/io_jpeg2000/sample/jp2extract.php -f icc.jp2 -i > out.icc
```

- jp2wrap.php (wrap a codestream into JP2, an HTJ2K codestream into JPH. ICC profile `-i`, the last component is alpha `-a`)

```
% php vendor/yoya/io_jpeg2000/sample/jp2wrap.php -f rgb.j2k > rgb.jp2
```

- jp2comment.php (list comments, delete `-d`, add `-a`)

```
% php vendor/yoya/io_jpeg2000/sample/jp2comment.php -f tiled.jp2
IO_JPEG2000 test
% php vendor/yoya/io_jpeg2000/sample/jp2comment.php -f tiled.jp2 -d -a 'new comment' > out.jp2
```

- jp2rebuild.php (parse and build. Without edits, the output is byte-identical to the input)

```
% php vendor/yoya/io_jpeg2000/sample/jp2rebuild.php tiled.jp2 > out.jp2
```

- Usage from PHP (print the size and replace the ICC profile)

```php
<?php
require 'vendor/autoload.php';

$jp2 = new IO_JPEG2000();
$jp2->parse(file_get_contents('rgb.jp2'));
$info = $jp2->getInfo();
echo "{$info['Width']}x{$info['Height']} {$info['ColourSpace']}".PHP_EOL;
$jp2->setICCProfile(file_get_contents('sRGB.icc'));
$jp2->getCodestream()->removeComments();
file_put_contents('out.jp2', $jp2->build());
```

```
% php size.php
64x48 sRGB
```

# Design

| Class | Role |
|---|---|
| `IO_JPEG2000` | The whole file. parse / build / dump of the JP2 box tree (`boxes`) or a raw codestream (`codestream`), summary, colour space replacement, wrapping into JP2 / JPH |
| `IO_JPEG2000_Box` | One box. It has the parsed contents `fields` and the original bytes `data`, the children (`boxes`) for a superbox, and the codestream (`codestream`) for jp2c |
| `IO_JPEG2000_Codestream` | A codestream. Main header markers (`mainHeader`), tile-parts (`tileParts`), EOC |
| `IO_Bit` (separate package) | Byte and bit level reading and writing |

- Input that begins with the JP2 signature is read as JP2 (JPX), and input that begins with the SOC and SIZ markers as a codestream.
- The boxes jP, ftyp, ihdr, bpcc, colr, pclr, cmap, cdef, resc, resd, xml, uuid, ulst and url are interpreted. colr is read for METH 1 (with the EP of CIELab and CIEJab), 2, 3 and 5 (a colourspace given by Rec. ITU-T H.273 code points, JPH and JPX). jp2h, res, uinf and the JPX boxes jpch, jplh, cgrp, ftbl, asoc, comp, drep, jclx, j2cx and grp are read as superboxes. XLBox (64-bit length) and LBox 0 (to the end of file) are handled.
- The markers SIZ, COD, COC, QCD, QCC, RGN, POC, TLM, CRG, COM, SOT, CAP and PRF, and CPF of HTJ2K (ISO/IEC 15444-15), are interpreted. COD and COC also read the DFS / ADS index (in the decomposition levels field) and the ATK index (in the transformation field) of ISO/IEC 15444-2. dump and getInfo also show the meaning of Rsiz, CAP (Ccap15 of HTJ2K) and the code-block style (HT code-blocks). The others (PLT, PLM, PPT, PPM, the markers of ISO/IEC 15444-2, ...) are kept as bytes. The bitstream of tile-parts is not interpreted.
- build writes the `data` of a box or marker as is if it remains, and builds from `fields` only those whose `data` is set to `null` (the same idea as the tags of IO_ICC). Psot of each tile-part is updated to the written length (0 is kept as 0).
- A truncated file is read as far as possible, and recorded in `warnings`.

# Known limitations

- The image data is not decoded or encoded.
- The boxes that can be built from `fields` are jP, ftyp, ihdr, bpcc, colr, cdef, resc, resd, xml, uuid and url, and the markers are SIZ, COD, COC, QCD, QCC, RGN, COM and SOT. Keep `data` for the others.
- When a tile-part header changes and its length changes, the lengths in the TLM marker are not updated.
- `setICCProfile()` writes METH 2 (the restricted ICC of JP2). It does not check that the profile meets the restriction (grey, or three-component matrix-based).
- Multiple codestreams, fragment tables and so on of JPX are only read and written as boxes. `getCodestream()` returns the first jp2c.
- `buildJP2FromCodestream()` does not wrap a codestream that uses ISO/IEC 15444-2 extensions: it needs a JPX file with a reader requirements box, and it throws.

# Test

```
% php -d include_path=.:../IO_Bit tests/run.php
```

IO_Bit is loaded from `vendor/` (after composer install) or include_path.
It also checks that the files in `test/` are byte-identical after parse → build.

# Reference

- ITU-T T.800 | ISO/IEC 15444-1 JPEG 2000 image coding system: Core coding system
  - https://www.itu.int/rec/T-REC-T.800
- ITU-T T.801 | ISO/IEC 15444-2 JPEG 2000 image coding system: Extensions
  - https://www.itu.int/rec/T-REC-T.801
- ITU-T T.814 | ISO/IEC 15444-15 High-Throughput JPEG 2000 (HTJ2K)
  - https://www.itu.int/rec/T-REC-T.814
- ITU-T H.273 Coding-independent code points for video signal type identification (colr METH 5)
  - https://www.itu.int/rec/T-REC-H.273
- OpenJPEG
  - https://www.openjpeg.org/

## How IO_Bit is used

The lengths and values of boxes and markers are read with the big-endian methods (`getUI16BE()`, `getUI32BE()`, and `getUI64BE()` for XLBox).
build makes the contents of each box and marker with the put methods of `IO_Bit`.

[IO_Bit Wiki](https://github.com/yoya/IO_Bit/wiki)
