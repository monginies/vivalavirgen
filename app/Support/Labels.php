<?php

namespace App\Support;

use App\Models\Article;
use App\Models\Unit;
use Barryvdh\DomPDF\Facade\Pdf;

/**
 * Etiquetas QR para la Brother QL-700 con cinta continua de 62 mm (DK-22205):
 * una etiqueta por página de 62 × 29 mm (el tamaño «62mm x 29mm» del controlador); con el corte automático del controlador
 * (cada 1 etiqueta) la impresora corta cada página.
 */
class Labels
{
    public const WIDTH_MM = 62;

    public const HEIGHT_MM = 29;

    /**
     * Datos de una etiqueta: una unidad, o el artículo entero si tiene un solo QR.
     *
     * @return array{code: string, name: string, location: ?string, note: ?string, svg: string}
     */
    public static function item(Unit|Article $x): array
    {
        if ($x instanceof Article) {
            $n = $x->units()->count();

            return ['code' => $x->reference, 'name' => $x->name, 'location' => $x->location, 'note' => $n ? "{$n} ".($n === 1 ? 'unidad' : 'unidades') : null, 'svg' => $x->qrSvg()];
        }

        return ['code' => $x->code, 'name' => $x->article->name, 'location' => $x->article->location, 'note' => null, 'svg' => $x->qrSvg()];
    }

    /** @param  iterable<Unit|Article>  $things */
    public static function pdf(iterable $things): \Barryvdh\DomPDF\PDF
    {
        $mm = fn (float $v) => $v / 25.4 * 72;

        return Pdf::loadView('pdf.labels', [
            'items' => collect($things)->map(fn ($x) => self::item($x))->all(),
        ])->setPaper([0, 0, $mm(self::WIDTH_MM), $mm(self::HEIGHT_MM)]);
    }
}
