<?php

namespace App\Support;

use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;

/** SVG de un código QR listo para incrustar (etiquetas de unidades y de artículos). */
class Qr
{
    public static function svg(string $data): string
    {
        $options = new QROptions([
            'outputType' => 'svg',
            'outputBase64' => false,
            'eccLevel' => 'M',
            'addQuietzone' => true,
            'quietzoneSize' => 1,
            'svgAddXmlHeader' => false,
        ]);

        return (new QRCode($options))->render($data);
    }
}
