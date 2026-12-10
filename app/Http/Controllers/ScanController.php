<?php

namespace App\Http\Controllers;

use App\Enums\OrderStatus;
use App\Enums\UnitStatus;
use App\Models\Article;
use App\Models\Order;
use App\Models\OrderUnit;
use App\Models\Unit;
use App\Services\Availability;
use App\Support\Expedition;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Salida y entrada de material escaneando los QR de las unidades.
 * Salida: pedido pagado → al terminar pasa a «Entregado».
 * Entrada: pedido entregado → al terminar pasa a «Devuelto».
 */
class ScanController extends Controller
{
    public const MODES = ['salida' => 'out', 'entrada' => 'in'];

    public function show(Order $order, string $mode)
    {
        $this->authorizeMode($order, $mode);

        return view('scan.show', ['order' => $order, 'mode' => $mode] + $this->state($order));
    }

    /** Escaneo (o código escrito a mano). Devuelve JSON con el aviso y la lista actualizada. */
    public function scan(Request $request, Order $order, string $mode): JsonResponse
    {
        $this->authorizeMode($order, $mode);
        $code = trim((string) $request->validate(['code' => ['required', 'string', 'max:500']])['code']);

        $ask = null;
        [$level, $message] = DB::transaction(function () use ($order, $mode, $code, &$ask) {
            $unit = $this->findUnit($code);
            if (! $unit) {
                // QR único de un artículo (velas, cristalería…): se pide la cantidad
                if ($article = $this->findSharedArticle($code)) {
                    $ask = $this->askData($order, $mode, $article);

                    return ['ask', "{$article->reference} {$article->name}: ".($mode === 'salida' ? 'indica cuántas salen.' : 'indica cuántas vuelven.')];
                }

                return ['error', "No se reconoce el código «{$code}»."];
            }
            $unit = Unit::whereKey($unit->id)->lockForUpdate()->first();
            $label = "{$unit->code} {$unit->article->name}";
            $existing = OrderUnit::where('order_id', $order->id)->where('unit_id', $unit->id)->first();

            return $mode === 'salida'
                ? $this->checkOut($order, $unit, $existing, $label)
                : $this->checkIn($unit, $existing, $label);
        });

        return $this->respond($order, $mode, $level, $message, $ask);
    }

    /**
     * Artículo con un solo QR: fija cuántas unidades salen (salida) o cómo vuelven
     * (entrada: bien, rotas, perdidas). Las cantidades son totales, así que se puede
     * corregir volviendo a escanear o pulsando «Cambiar».
     */
    public function bulk(Request $request, Order $order, string $mode, Article $article): JsonResponse
    {
        $this->authorizeMode($order, $mode);
        abort_unless($article->shared_qr, 404);
        $label = "{$article->reference} {$article->name}";

        if ($mode === 'salida') {
            $n = (int) $request->validate(['quantity' => ['required', 'integer', 'min:0', 'max:10000']])['quantity'];
            [$level, $message] = DB::transaction(function () use ($order, $article, $n, $label) {
                $rows = $this->articleRows($order, $article)->filter->isRemovable()->sortByDesc('id')->values();
                $current = $rows->count();
                if ($n > $current) {
                    $units = Unit::where('article_id', $article->id)->where('status', UnitStatus::Available)
                        ->orderBy('code')->lockForUpdate()->limit($n - $current)->get();
                    if ($units->count() < $n - $current) {
                        return ['error', "{$label}: solo hay ".($current + $units->count()).' disponibles para salir.'];
                    }
                    foreach ($units as $unit) {
                        $this->takeOut($order, $unit);
                    }
                } else {
                    foreach ($rows->take($current - $n) as $row) {
                        $row->unit->update(['status' => UnitStatus::Available]);
                        $row->delete();
                    }
                }
                $needed = Availability::expand($order->lines()->get())[$article->id] ?? 0;
                if (! $needed) {
                    return ['warn', "{$label}: salen {$n}, pero no está en el pedido."];
                }

                return $n === $needed ? ['ok', "{$label}: salen {$n} ✓"]
                    : ['warn', "{$label}: salen {$n} y el pedido lleva {$needed}."];
            });

            return $this->respond($order, $mode, $level, $message);
        }

        if ($article->sold) {
            // Venta: solo se indica cuántas vuelven sin usar; las demás quedan vendidas
            $unused = (int) $request->validate(['unused' => ['required', 'integer', 'min:0', 'max:10000']])['unused'];
            [$level, $message] = DB::transaction(function () use ($order, $article, $unused, $label) {
                $rows = $this->articleRows($order, $article)->sortBy('id')->values();
                if ($unused > $rows->count()) {
                    return ['error', "{$label}: salieron {$rows->count()}; no pueden volver más."];
                }
                foreach ($rows as $i => $row) {
                    $this->setReturn($row, $row->unit, $i < $unused ? 'unused' : 'sold');
                }
                $sold = $rows->count() - $unused;

                return ['ok', "{$label}: {$sold} ".($sold === 1 ? 'vendida' : 'vendidas').", {$unused} ".($unused === 1 ? 'vuelve' : 'vuelven').' sin usar ✓'];
            });

            return $this->respond($order, $mode, $level, $message);
        }

        $v = $request->validate([
            'ok' => ['required', 'integer', 'min:0', 'max:10000'],
            'damaged' => ['required', 'integer', 'min:0', 'max:10000'],
            'broken' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'lost' => ['required', 'integer', 'min:0', 'max:10000'],
        ]);
        $v['broken'] ??= 0;
        [$level, $message] = DB::transaction(function () use ($order, $article, $v, $label) {
            $rows = $this->articleRows($order, $article)->sortBy('id')->values();
            $total = $rows->count();
            if ($total < $v['ok'] + $v['damaged'] + $v['broken'] + $v['lost']) {
                return ['error', "{$label}: salieron {$total}; no pueden volver más."];
            }
            $limits = ['ok' => $v['ok'], 'damaged' => $v['damaged'], 'broken' => $v['broken'], 'lost' => $v['lost']];
            foreach ($rows as $i => $row) {
                $status = null;
                $acc = 0;
                foreach ($limits as $st => $n) {
                    $acc += $n;
                    if ($i < $acc) {
                        $status = $st;
                        break;
                    }
                }
                $this->setReturn($row, $row->unit, $status);
            }
            $pending = $total - array_sum($limits);
            $text = "{$label}: {$v['ok']} bien, {$v['damaged']} a reparar, {$v['broken']} sin arreglo, {$v['lost']} ".($v['lost'] === 1 ? 'perdida' : 'perdidas');

            return $pending ? ['warn', $text.", {$pending} sin contar."] : ['ok', $text.' ✓'];
        });

        return $this->respond($order, $mode, $level, $message);
    }

    /** Cambiar a mano cómo vuelve una unidad (entrada) o quitarla de la salida. */
    public function update(Request $request, Order $order, string $mode, Unit $unit): JsonResponse
    {
        $this->authorizeMode($order, $mode);
        $row = OrderUnit::where('order_id', $order->id)->where('unit_id', $unit->id)->firstOrFail();
        $label = "{$unit->code} {$unit->article->name}";

        if ($mode === 'salida') {
            abort_unless($row->isRemovable(), 422);
            DB::transaction(function () use ($row, $unit) {
                $row->delete();
                $unit->update(['status' => UnitStatus::Available]);
            });

            return $this->respond($order, $mode, 'ok', "{$label}: quitada de la salida.");
        }

        $status = $request->validate(['status' => ['required', 'in:ok,damaged,broken,lost,pending,sold,unused']])['status'];
        DB::transaction(function () use ($row, $unit, $status) {
            $this->setReturn($row, $unit, $status === 'pending' ? null : $status);
        });
        $text = $status === 'pending' ? 'pendiente de volver' : mb_strtolower(OrderUnit::RETURN_LABELS[$status]);

        return $this->respond($order, $mode, 'ok', "{$label}: {$text}.");
    }

    /** Termina la salida o la entrada y cambia el estado del pedido. */
    public function finish(Order $order, string $mode)
    {
        $this->authorizeMode($order, $mode);
        $state = $this->state($order);

        if ($mode === 'salida') {
            if ($order->status === OrderStatus::Paid) {
                $order->update(['status' => OrderStatus::Delivered]);
            }
            $missing = collect($state['expected'])->sum(fn ($e) => max(0, $e['needed'] - $e['scanned']));
            $msg = "Salida registrada: {$state['outCount']} unidades. Pedido marcado como entregado.";

            return redirect()->route('expeditions.show', $order)->with($missing ? 'error' : 'status', $missing ? $msg." Faltan {$missing} piezas por salir." : $msg);
        }

        if ($order->status === OrderStatus::Delivered) {
            $order->update(['status' => OrderStatus::Returned]);
        }
        $pending = $state['units']->filter->isOut()->count();
        $msg = 'Entrada registrada. Pedido marcado como devuelto.';

        return redirect()->route('expeditions.show', $order)->with($pending ? 'error' : 'status', $pending ? $msg." Quedan {$pending} unidades sin volver." : $msg);
    }

    private function checkOut(Order $order, Unit $unit, ?OrderUnit $existing, string $label): array
    {
        if ($existing) {
            return ['warn', "{$label} ya estaba escaneada en esta salida."];
        }
        if ($unit->status === UnitStatus::Rented) {
            $other = OrderUnit::where('unit_id', $unit->id)->whereNull('return_status')->with('order')->first()?->order;

            return ['error', "{$label} figura fuera con otro pedido".($other ? " ({$other->number})" : '').'. Dale entrada antes.'];
        }
        if (in_array($unit->status, UnitStatus::unusable(), true)) {
            return ['error', "{$label} está «{$unit->status->label()}» y no se puede sacar."];
        }

        $this->takeOut($order, $unit);

        $expected = Availability::expand($order->lines()->get());
        $needed = $expected[$unit->article_id] ?? 0;
        $scanned = OrderUnit::where('order_id', $order->id)->whereHas('unit', fn ($q) => $q->where('article_id', $unit->article_id))->count();
        if (! $needed) {
            return ['warn', "{$label}: añadida, pero no está en el pedido."];
        }
        if ($scanned > $needed) {
            return ['warn', "{$label}: añadida, pero sobra (el pedido lleva {$needed})."];
        }

        return ['ok', "{$label} ✓ ({$scanned} de {$needed})"];
    }

    private function checkIn(Unit $unit, ?OrderUnit $existing, string $label): array
    {
        if (! $existing) {
            return ['error', "{$label} no salió con este pedido."];
        }
        if ($existing->isSold()) {
            $this->setReturn($existing, $unit, 'unused');

            return ['ok', "{$label} ✓ vuelve sin usar"];
        }
        if (! $existing->isOut()) {
            return ['warn', "{$label} ya tenía entrada (".mb_strtolower(OrderUnit::RETURN_LABELS[$existing->return_status]).').'];
        }
        $this->setReturn($existing, $unit, 'ok');

        return ['ok', "{$label} ✓ devuelta"];
    }

    /** Saca una unidad con el pedido: alquilada, o vendida si es un artículo de venta. */
    private function takeOut(Order $order, Unit $unit): void
    {
        $sold = (bool) $unit->article->sold;
        OrderUnit::create(['order_id' => $order->id, 'unit_id' => $unit->id, 'out_at' => now(), 'out_by' => auth()->id(), 'return_status' => $sold ? 'sold' : null]);
        $unit->update(['status' => $sold ? UnitStatus::Sold : UnitStatus::Rented]);
    }

    /**
     * Estado de vuelta de una unidad y su efecto en el stock. null = sigue fuera.
     * Rota que se repara → «En reparación» (ver Reparaciones); sin arreglo o perdida → «De baja».
     */
    private function setReturn(OrderUnit $row, Unit $unit, ?string $status): void
    {
        $back = $status && $status !== 'sold';
        $row->update([
            'return_status' => $status,
            'in_at' => $back ? now() : null,
            'in_by' => $back ? auth()->id() : null,
        ]);
        $unit->update(['status' => match ($status) {
            'ok', 'unused' => UnitStatus::Available,
            'sold' => UnitStatus::Sold,
            'damaged' => UnitStatus::Maintenance,
            'broken' => UnitStatus::Retired,
            'lost' => UnitStatus::Retired,
            null => UnitStatus::Rented,
        }]);
    }

    /** Busca la unidad por la URL del QR, por su token o por el código impreso (SIL-0001-003). */
    private function findUnit(string $code): ?Unit
    {
        $token = Str::contains($code, '/q/') ? Str::afterLast(rtrim(strtok($code, '?#'), '/'), '/q/') : $code;

        return Unit::with('article')->where('qr_token', $token)->first()
            ?? Unit::with('article')->where('code', strtoupper($code))->first();
    }

    /** Artículo con un solo QR, por la URL o el token del QR, o por su referencia (COP-0003). */
    private function findSharedArticle(string $code): ?Article
    {
        $token = Str::contains($code, '/q/') ? Str::afterLast(rtrim(strtok($code, '?#'), '/'), '/q/') : $code;

        return Article::where('shared_qr', true)
            ->where(fn ($q) => $q->where('qr_token', $token)->orWhere('reference', strtoupper($code)))
            ->first();
    }

    /** @return Collection<int, OrderUnit> unidades de ese artículo en el pedido */
    private function articleRows(Order $order, Article $article)
    {
        return OrderUnit::where('order_id', $order->id)
            ->whereHas('unit', fn ($q) => $q->where('article_id', $article->id))
            ->with('unit')->lockForUpdate()->get();
    }

    /** Lo que necesita el cuadro de cantidades de un artículo con un solo QR. */
    private function askData(Order $order, string $mode, Article $article): array
    {
        $rows = $this->articleRows($order, $article);

        return [
            'url' => route('scan.bulk', [$order, $mode, $article]),
            'label' => "{$article->reference} {$article->name}",
            'mode' => $mode,
            'needed' => Availability::expand($order->lines()->get())[$article->id] ?? 0,
            'out' => $rows->count(),
            'outNow' => $rows->filter->isRemovable()->count(),
            'sold' => (bool) $article->sold,
            'unused' => $rows->where('return_status', 'unused')->count(),
            'available' => Unit::where('article_id', $article->id)->where('status', UnitStatus::Available)->count(),
            'ok' => $rows->where('return_status', 'ok')->count(),
            'damaged' => $rows->where('return_status', 'damaged')->count(),
            'broken' => $rows->where('return_status', 'broken')->count(),
            'lost' => $rows->where('return_status', 'lost')->count(),
        ];
    }

    private function authorizeMode(Order $order, string $mode): void
    {
        abort_unless(isset(self::MODES[$mode]), 404);
        $allowed = $mode === 'salida'
            ? [OrderStatus::Paid, OrderStatus::Delivered]
            : [OrderStatus::Delivered, OrderStatus::Returned];
        abort_unless(in_array($order->status, $allowed, true), 403,
            $mode === 'salida' ? 'Solo se puede dar salida a un pedido pagado.' : 'Solo se puede dar entrada a un pedido entregado.');
    }

    /** Lo que lleva el pedido (en piezas físicas) frente a lo escaneado. */
    private function state(Order $order): array
    {
        $order->load('lines', 'client');
        $units = $order->units()->with('unit.article.mainPhoto', 'unit.article.officePhoto')->get();
        $expected = Availability::expand($order->lines);
        $scanned = $units->countBy(fn ($u) => $u->unit->article_id);
        $ids = array_unique(array_merge(array_keys($expected), $scanned->keys()->all()));
        // En el orden del almacén (localizador), para recorrerlo de una pasada
        $articles = Article::withTrashed()->with('mainPhoto', 'officePhoto')->whereIn('id', $ids)->orderBy('reference')->get()
            ->sort(fn (Article $x, Article $y) => Expedition::compareLocation($x->location, $y->location))->values();

        return [
            'units' => $units,
            'outCount' => $units->count(),
            'expected' => $articles->map(fn (Article $a) => [
                'article' => $a,
                'needed' => $expected[$a->id] ?? 0,
                'scanned' => $scanned[$a->id] ?? 0,
                'returned' => $units->filter(fn ($u) => $u->unit->article_id === $a->id && ! $u->isOut())->count(),
            ])->all(),
        ];
    }

    private function respond(Order $order, string $mode, string $level, string $message, ?array $ask = null): JsonResponse
    {
        return response()->json([
            'level' => $level,
            'message' => $message,
            'ask' => $ask,
            'html' => view('scan._list', ['order' => $order, 'mode' => $mode] + $this->state($order))->render(),
        ]);
    }
}
