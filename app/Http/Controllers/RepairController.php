<?php

namespace App\Http\Controllers;

use App\Enums\UnitStatus;
use App\Models\OrderUnit;
use App\Models\Unit;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Reparaciones: las unidades «En reparación». Se apunta el coste del arreglo
 * (que se cobra al cliente en la liquidación del pedido del que volvió rota) y,
 * al terminar, se marca reparada (vuelve a «Disponible») o sin arreglo («De baja»,
 * y entonces se cobra la reposición).
 */
class RepairController extends Controller
{
    public function index()
    {
        $units = Unit::where('status', UnitStatus::Maintenance)
            ->with('article.mainPhoto', 'article.officePhoto')
            ->orderBy('code')->get();
        $origins = self::origins($units->modelKeys());

        return view('repairs.index', compact('units', 'origins'));
    }

    public function update(Request $request, Unit $unit)
    {
        abort_unless($unit->status === UnitStatus::Maintenance, 404);
        $data = $request->validate([
            'action' => ['required', 'in:cost,repaired,scrap'],
            'charge' => ['nullable', 'numeric', 'min:0', 'max:99999'],
        ], [], ['charge' => 'coste del arreglo']);
        $origin = self::origins([$unit->id])->get($unit->id);

        DB::transaction(function () use ($data, $unit, $origin) {
            if ($origin && $data['action'] !== 'scrap') {
                $origin->update(['charge' => $data['charge'] ?? null]);
            }
            if ($data['action'] === 'repaired') {
                $unit->update(['status' => UnitStatus::Available]);
                $origin?->update(['repaired_at' => now()]);
            }
            if ($data['action'] === 'scrap') {
                // Sin arreglo: se da de baja y en la liquidación se cobra la reposición
                $unit->update(['status' => UnitStatus::Retired]);
                $origin?->update(['return_status' => 'broken', 'charge' => null]);
            }
        });

        return back()->with('status', match ($data['action']) {
            'cost' => "{$unit->code}: coste del arreglo guardado.",
            'repaired' => "{$unit->code}: reparada, vuelve a estar disponible.",
            'scrap' => "{$unit->code}: sin arreglo, pasa a «De baja».".($origin ? ' Se cobrará la reposición.' : ''),
        });
    }

    /**
     * Pedido del que volvió rota cada unidad (la última salida marcada «se repara» y aún sin reparar).
     *
     * @return Collection<int, OrderUnit> unit_id => fila de order_units
     */
    private static function origins(array $unitIds)
    {
        return OrderUnit::whereIn('unit_id', $unitIds ?: [0])
            ->where('return_status', 'damaged')->whereNull('repaired_at')
            ->with('order.client')->orderBy('in_at')->get()->keyBy('unit_id');
    }
}
