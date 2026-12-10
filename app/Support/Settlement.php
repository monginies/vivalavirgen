<?php

namespace App\Support;

use App\Models\Order;
use App\Models\OrderUnit;
use App\Models\Setting;
use Barryvdh\DomPDF\Facade\Pdf;

/**
 * Liquidación de la fianza al volver el material: lo perdido y lo roto sin arreglo
 * se cobran a precio de reposición; lo que se repara, al coste del arreglo apuntado
 * (order_units.charge). Se descuenta de la fianza. La factura se hace aparte (Holded).
 */
class Settlement
{
    public const REASONS = [
        'damaged' => 'Rota, se repara (coste del arreglo)',
        'broken' => 'Rota sin arreglo (reposición)',
        'lost' => 'Perdida (reposición)',
    ];

    /**
     * @return array{groups: array, subtotal: float, vat_rate: float, vat: float, total: float, deposit: float, refund: float, due: float, pending: int}
     */
    public static function for(Order $order): array
    {
        $rows = $order->units()->with('unit.article')->whereIn('return_status', array_keys(self::REASONS))->get();
        $groups = [];
        foreach ($rows as $r) {
            $a = $r->unit->article;
            // Con un solo QR las unidades no se distinguen: se agrupan por artículo y motivo
            $key = $a->shared_qr ? "a{$a->id}-{$r->return_status}" : "u{$r->unit_id}";
            $groups[$key] ??= ['key' => $key, 'article' => $a, 'status' => $r->return_status, 'code' => $a->shared_qr ? null : $r->unit->code, 'ids' => [], 'prices' => []];
            $groups[$key]['ids'][] = $r->id;
            $groups[$key]['prices'][] = self::price($r);
        }
        foreach ($groups as &$g) {
            $known = array_filter($g['prices'], fn ($p) => $p !== null);
            $g['qty'] = count($g['prices']);
            $g['pending'] = $g['qty'] - count($known);
            $g['uniform'] = count(array_unique(array_map(fn ($p) => $p === null ? 'x' : (string) $p, $g['prices']))) === 1;
            $g['unit_price'] = $g['uniform'] ? ($g['prices'][0] ?? null) : null;
            $g['amount'] = round(array_sum($known), 2);
        }
        unset($g);
        $groups = collect($groups)->sortBy(fn ($g) => [$g['article']->reference, $g['code'] ?? '', $g['status']])->values()->all();

        $subtotal = round(array_sum(array_column($groups, 'amount')), 2);
        $vatRate = $order->settlement_vat ? (float) $order->vat_rate : 0.0;
        $vat = round($subtotal * $vatRate / 100, 2);
        $total = round($subtotal + $vat, 2);
        $deposit = (float) $order->deposit_amount;

        return [
            'groups' => $groups,
            'subtotal' => $subtotal,
            'vat_rate' => $vatRate,
            'vat' => $vat,
            'total' => $total,
            'deposit' => $deposit,
            'refund' => round(max(0, $deposit - $total), 2),
            'due' => round(max(0, $total - $deposit), 2),
            'pending' => array_sum(array_column($groups, 'pending')),
        ];
    }

    /** Lo que se cobra por una unidad: lo apuntado; si no, la reposición (sin arreglo o perdida); null = arreglo sin valorar. */
    public static function price(OrderUnit $r): ?float
    {
        if ($r->charge !== null) {
            return (float) $r->charge;
        }

        return $r->return_status === 'damaged' ? null : (float) $r->unit->article->replacement_price;
    }

    /** Guarda los precios por grupo (vacío = el de por defecto). */
    public static function saveCharges(Order $order, array $charges): void
    {
        foreach (self::for($order)['groups'] as $g) {
            if (! array_key_exists($g['key'], $charges)) {
                continue;
            }
            $value = $charges[$g['key']];
            OrderUnit::whereIn('id', $g['ids'])->update(['charge' => $value === null || $value === '' ? null : round((float) $value, 2)]);
        }
    }

    public static function filename(Order $order): string
    {
        return "Liquidacion-{$order->number}.pdf";
    }

    public static function pdf(Order $order): \Barryvdh\DomPDF\PDF
    {
        $order->loadMissing('client', 'venue');

        return Pdf::loadView('pdf.settlement', [
            'order' => $order,
            's' => self::for($order),
            'company' => collect(['name', 'tax_id', 'address', 'phone', 'email', 'iban', 'bank', 'bizum'])
                ->mapWithKeys(fn ($k) => [$k => Setting::get('company_'.$k)])->all(),
        ])->setPaper('a4')->setOption('isFontSubsettingEnabled', true);
    }
}
