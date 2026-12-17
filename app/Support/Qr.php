<?php

namespace App\Support;

use chillerlan\QRCode\Output\QROutputInterface;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;

/** Kode QR sebagai data-URI PNG (untuk label cetak). */
class Qr
{
    public static function dataUri(string $text, int $scale = 4): string
    {
        $options = new QROptions([
            'outputType' => QROutputInterface::GDIMAGE_PNG,
            'outputBase64' => true,
            'scale' => $scale,
            'quietzoneSize' => 1,
            'imageTransparent' => false,
        ]);

        return (new QRCode($options))->render($text);
    }
}
