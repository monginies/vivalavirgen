<?php

namespace App\Support;

use App\Models\Unit;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

/**
 * Etiquetas QR para la Brother QL-700 con cinta continua de 62 mm (DK-22205):
 * una etiqueta por página de 62 × 30 mm; con el corte automático del controlador
 * (cada 1 etiqueta) la impresora corta cada página.
 */
class Labels
{
    public const WIDTH_MM = 62;

    public const HEIGHT_MM = 30;

    /** @param  Collection<int, Unit>  $units */
    public static function pdf(Collection $units): \Barryvdh\DomPDF\PDF
    {
        $mm = fn (float $v) => $v / 25.4 * 72;

        return Pdf::loadView('pdf.labels', [
            'units' => $units instanceof EloquentCollection ? $units->loadMissing('article') : $units,
        ])->setPaper([0, 0, $mm(self::WIDTH_MM), $mm(self::HEIGHT_MM)]);
    }
}
