IO_JPEG2000
===========

English version: [README.en.md](README.en.md)

JPEG 2000 の JP2 ファイルとコードストリーム (J2K) を解釈・編集する為の PHP ライブラリです。IO_Bit が必要です。
JP2 のボックスとコードストリームのマーカー・タイルパートを読み込み、ダンプ、値の書き換えをして、ファイルを作り直せます。
画像の要約、ICC プロファイルの取り出しと差し替え、コメント (COM) の編集、コードストリームの取り出しと JP2 (HTJ2K のコードストリームの場合は JPH) への包み直しができます。
画像データの復号 (ウェーブレット・エントロピー符号) はしません。
利用に制限はかけません。コピーも改変もご自由にどうぞ。MIT ライセンスにしました。

# License

MIT License

# Install

```
% composer require yoya/io_jpeg2000
```

# Usage

以下の例では `test/` にあるファイルを使っています。

- jp2info.php (要約。サイズ、色空間、コンポーネント、タイル、分解レベル、レイヤ、プログレッション順、ウェーブレット、量子化、コメント)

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

- jp2dump.php (ボックスとマーカーのダンプ。`-h` で中身の 16 進ダンプ、`-v` で xml ボックスの中身)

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

- jp2colr.php (色空間の差し替え。ICC プロファイル `-i` か、列挙型の色空間 `-e`)

```
% php vendor/yoya/io_jpeg2000/sample/jp2colr.php -f rgb.jp2 -i sRGB.icc > icc.jp2
% php vendor/yoya/io_jpeg2000/sample/jp2colr.php -f icc.jp2 -e 16 > srgb.jp2
```

- jp2extract.php (コードストリーム `-c` か ICC プロファイル `-i` の取り出し)

```
% php vendor/yoya/io_jpeg2000/sample/jp2extract.php -f rgb.jp2 -c > rgb.j2k
% php vendor/yoya/io_jpeg2000/sample/jp2extract.php -f icc.jp2 -i > out.icc
```

- jp2wrap.php (コードストリームを JP2 に包む。HTJ2K のコードストリームは JPH に包む。ICC プロファイル `-i`、最後のコンポーネントをアルファにする `-a`)

```
% php vendor/yoya/io_jpeg2000/sample/jp2wrap.php -f rgb.j2k > rgb.jp2
```

- jp2comment.php (コメントの一覧、削除 `-d`、追加 `-a`)

```
% php vendor/yoya/io_jpeg2000/sample/jp2comment.php -f tiled.jp2
IO_JPEG2000 test
% php vendor/yoya/io_jpeg2000/sample/jp2comment.php -f tiled.jp2 -d -a 'new comment' > out.jp2
```

- jp2rebuild.php (parse して build。編集しなければ元と同じバイト列になる)

```
% php vendor/yoya/io_jpeg2000/sample/jp2rebuild.php tiled.jp2 > out.jp2
```

- PHP から使う例 (サイズの表示と、ICC プロファイルの差し替え)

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

# 設計概要

| クラス | 役割 |
|---|---|
| `IO_JPEG2000` | ファイル全体。JP2 のボックス木 (`boxes`) か、生のコードストリーム (`codestream`) の parse / build / dump、要約、色空間の差し替え、JP2 / JPH への包み直し |
| `IO_JPEG2000_Box` | ボックス 1 個。中身を解釈した `fields` と元のバイト列 `data`、スーパーボックスなら子 (`boxes`)、jp2c ならコードストリーム (`codestream`) を持つ |
| `IO_JPEG2000_Codestream` | コードストリーム。メインヘッダのマーカー (`mainHeader`)、タイルパート (`tileParts`)、EOC |
| `IO_Bit` (別パッケージ) | バイト・ビット単位の読み書き |

- 入力の先頭が JP2 のシグネチャなら JP2 (JPX) として、SOC と SIZ マーカーならコードストリームとして読みます。
- ボックスは jP, ftyp, ihdr, bpcc, colr, pclr, cmap, cdef, resc, resd, xml, uuid, ulst, url を解釈します。colr は METH 1 (CIELab と CIEJab の EP を含む)、2、3、5 (Rec. ITU-T H.273 のコードポイントで指定する色空間。JPH と JPX) を解釈します。jp2h, res, uinf と、JPX の jpch, jplh, cgrp, ftbl, asoc, comp, drep, jclx, j2cx, grp はスーパーボックスとして中を読みます。XLBox (64 ビット長) と LBox 0 (ファイル末尾まで) も扱います。
- マーカーは SIZ, COD, COC, QCD, QCC, RGN, POC, TLM, CRG, COM, SOT, CAP, PRF と、HTJ2K (ISO/IEC 15444-15) の CPF を解釈します。COD と COC は、ISO/IEC 15444-2 の DFS・ADS インデックス (分解レベル数フィールド) と ATK インデックス (変換フィールド) も解釈します。dump と getInfo は Rsiz、CAP (HTJ2K の Ccap15)、コードブロックスタイル (HT コードブロック) の意味も表示します。それ以外 (PLT, PLM, PPT, PPM や ISO/IEC 15444-2 のマーカーなど) はバイト列のまま持ちます。タイルパートのビットストリームは解釈しません。
- build は、ボックスやマーカーの `data` が残っていればそのまま書き、`data` を `null` にしたものだけ `fields` から作り直します (IO_ICC のタグと同じ考え方)。タイルパートの Psot は書き出す長さに合わせて直します (0 は 0 のまま)。
- 途中で切れたファイルは、読めたところまでを木にし、`warnings` に記録します。

# 既知の制限

- 画像データの復号・符号化はしません。
- `fields` から作り直せるボックスは jP, ftyp, ihdr, bpcc, colr, cdef, resc, resd, xml, uuid, url、マーカーは SIZ, COD, COC, QCD, QCC, RGN, COM, SOT です。それ以外は `data` を残したまま扱ってください。
- タイルパートのヘッダを変えて長さが変わっても、TLM マーカーの長さは直しません。
- `setICCProfile()` は METH 2 (JP2 の制限付き ICC) で書きます。プロファイルがその制限 (グレーか、3 成分の行列・TRC 型) に合うかは確かめません。
- JPX の複数コードストリームやフラグメント表などは、ボックスとして読み書きするだけです。`getCodestream()` は最初の jp2c を返します。
- ISO/IEC 15444-2 の拡張を使うコードストリームは `buildJP2FromCodestream()` で包めません (JPX ファイルと reader requirements ボックスが必要なため、例外になります)。

# Test

```
% php -d include_path=.:../IO_Bit tests/run.php
```

IO_Bit は `vendor/` (composer install した場合) か include_path から読みます。
`test/` のファイルが parse → build で元と同じになることも確かめます。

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

## IO_Bit の利用箇所

ボックスとマーカーの長さ・値はビッグエンディアンのメソッド (`getUI16BE()`, `getUI32BE()`, XLBox は `getUI64BE()`) で読みます。
build は `IO_Bit` の put 系メソッドで各ボックス・マーカーの中身を作ります。

[IO_Bit Wiki](https://github.com/yoya/IO_Bit/wiki)
