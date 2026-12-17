<?php

namespace App\Http\Controllers;

use App\Enums\UnitStatus;
use App\Models\Article;
use App\Models\Category;
use App\Models\Client;
use App\Services\Availability;
use App\Support\Labels;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ArticleController extends Controller
{
    public function index(Request $request)
    {
        // Para volver a la misma página, búsqueda y categoría al salir de una ficha
        session(['articles.list' => $request->fullUrl()]);
        $query = Article::query()
            ->with(['category', 'mainPhoto', 'officePhoto'])
            ->withCount([
                'units',
                'units as available_count' => fn ($q) => $q->where('status', UnitStatus::Available),
            ])
            ->when($request->q, fn ($q, $term) => $q->where(fn ($q) => $q
                ->where('name', 'like', "%{$term}%")
                ->orWhere('reference', 'like', "%{$term}%")
                ->orWhere('location', 'like', "%{$term}%")))
            ->when($request->category, fn ($q, $id) => $q->where('category_id', $id))
            // Para el repaso del almacén: artículos sueltos aún sin localizador (los combinados no lo necesitan)
            ->when($request->boolean('no_location'), fn ($q) => $q->where('is_bundle', false)
                ->where(fn ($q) => $q->whereNull('location')->orWhere('location', '')));

        if ($loc = trim((string) $request->loc)) {
            // Por localizador: en el orden del almacén (H3-1, H3-2… H10-1), no por referencia
            $all = Article::sortByLocation($query->whereNotNull('location')->get()
                ->filter(fn (Article $a) => Article::locationMatches($a->location, $loc)));
            $page = Paginator::resolveCurrentPage();
            $articles = (new LengthAwarePaginator($all->forPage($page, 25)->values(), $all->count(), 25, $page, ['path' => $request->url()]))
                ->withQueryString();
        } else {
            $articles = $query->orderBy('reference')->paginate(25)->withQueryString();
        }

        $bundleIds = $articles->getCollection()->where('is_bundle', true)->pluck('id')->all();

        return view('articles.index', [
            'articles' => $articles,
            'bundleCapacity' => $bundleIds ? Availability::forArticles($bundleIds, today(), today()) : collect(),
            'categories' => Category::orderBy('name')->get(),
            'locationOptions' => Article::locationPrefixes(),
        ]);
    }

    /** Todas las etiquetas QR de un localizador (H, H3 o H3-2) en un solo PDF para la Brother, en el orden del almacén. */
    public function locationLabelsPdf(Request $request)
    {
        $loc = trim((string) $request->loc);
        abort_if($loc === '', 404);
        $articles = Article::sortByLocation(Article::where('is_bundle', false)->whereNotNull('location')->with('units')->get()
            ->filter(fn (Article $a) => Article::locationMatches($a->location, $loc)));
        // Un solo QR: una etiqueta por artículo; si no, una por unidad (sin las de baja ni las vendidas)
        $things = $articles->flatMap(fn (Article $a) => $a->shared_qr ? [$a]
            : $a->units->reject(fn ($u) => in_array($u->status, [UnitStatus::Retired, UnitStatus::Sold], true))->sortBy('code')->each->setRelation('article', $a)->values());
        abort_if($things->isEmpty(), 404, 'No hay etiquetas en ese localizador.');

        return Labels::pdf($things)->stream('Etiquetas-'.Str::slug($loc).'.pdf');
    }

    public function create(Request $request)
    {
        $categories = Category::orderBy('name')->get();
        if ($categories->isEmpty()) {
            return redirect()->route('categories.create')->with('error', 'Crea primero una categoría.');
        }

        // Duplicar: el formulario sale relleno con los datos de otro artículo (sin unidades ni referencia)
        $source = $request->from ? Article::with('components', 'clients', 'photos')->find($request->from) : null;
        if ($source) {
            $article = $source->replicate(['reference', 'photo_path', 'office_photo_id']);
            $article->name = $source->name.' (copia)';
            $article->setRelation('components', $source->components)->setRelation('clients', $source->clients);
        }

        return view('articles.form', [
            'article' => $article ?? new Article(['category_id' => $request->category, 'active' => true, 'is_bundle' => $request->boolean('bundle')]),
            'copyFrom' => $source,
            'categories' => $categories,
            'componentOptions' => $this->componentOptions(),
            'clientOptions' => $this->clientOptions(),
        ]);
    }

    public function store(Request $request)
    {
        [$data, $components, $clients] = $this->validated($request);
        $data['reference'] = Article::nextReference(Category::findOrFail($data['category_id']));
        $article = DB::transaction(function () use ($data, $components, $clients) {
            $article = Article::create($data);
            $article->components()->sync($components);
            $article->clients()->sync($clients);

            return $article;
        });
        if ($request->boolean('copy_photos') && $source = Article::with('photos')->find($request->input('copy_from'))) {
            $this->copyPhotos($source, $article);
        }
        if ($request->hasFile('photos')) {
            try {
                ArticlePhotoController::attach($article, $request->file('photos'));
            } catch (\RuntimeException $e) {
                session()->flash('error', $e->getMessage());
            }
        }
        if (! $article->is_bundle && $units = (int) $request->input('initial_units')) {
            $article->addUnits($units, $request->input('acquired_at'));
        }

        return redirect()->route('articles.show', $article)->with('status', 'Artículo creado.');
    }

    /** Copia las fotos (archivos incluidos) de un artículo a otro, con la principal y la del backoffice. */
    private function copyPhotos(Article $from, Article $to): void
    {
        $disk = Storage::disk('public');
        foreach ($from->photos as $photo) {
            $copy = ['position' => $photo->position];
            foreach (['path', 'thumb_path'] as $field) {
                $target = "articles/{$to->id}/".basename($photo->{$field});
                if ($photo->{$field} && $disk->exists($photo->{$field}) && ($disk->exists($target) || $disk->copy($photo->{$field}, $target))) {
                    $copy[$field] = $target;
                }
            }
            if (isset($copy['path'])) {
                $new = $to->photos()->create($copy + ['thumb_path' => $copy['path']]);
                if ($from->office_photo_id === $photo->id) {
                    $to->update(['office_photo_id' => $new->id]);
                }
            }
        }
    }

    public function show(Article $article)
    {
        $article->load('category', 'units', 'photos', 'components.category', 'bundles', 'clients');

        $partIds = $article->components->pluck('id')->all();

        return view('articles.show', [
            'article' => $article,
            'today' => Availability::forArticles(array_merge([$article->id], $partIds), today(), today()),
            'statusCounts' => $article->units->countBy(fn ($u) => $u->status->value),
        ]);
    }

    public function edit(Article $article)
    {
        return view('articles.form', [
            'article' => $article->load('components', 'clients'),
            'categories' => Category::orderBy('name')->get(),
            'componentOptions' => $this->componentOptions($article),
            'clientOptions' => $this->clientOptions(),
        ]);
    }

    public function update(Request $request, Article $article)
    {
        [$data, $components, $clients] = $this->validated($request, $article);
        $added = $article->is_bundle ? 0 : (int) $request->input('add_units');
        $removed = $article->is_bundle ? 0 : (int) $request->input('remove_units');
        if ($added && $removed) {
            throw ValidationException::withMessages(['remove_units' => 'Añade o quita unidades, pero no las dos cosas a la vez.']);
        }
        // Primero las que se quitan: si no se puede, no se guarda nada
        if ($removed) {
            try {
                $article->removeUnits($removed);
            } catch (\RuntimeException $e) {
                throw ValidationException::withMessages(['remove_units' => $e->getMessage()]);
            }
        }

        DB::transaction(function () use ($article, $data, $components, $clients) {
            $article->update($data);
            $article->components()->sync($components);
            $article->clients()->sync($clients);
        });
        // Unidades nuevas desde el formulario de edición (cada una con su código y QR)
        if ($added) {
            $article->addUnits($added, $request->input('acquired_at'));
        }

        return redirect()->route('articles.show', $article)->with('status', 'Artículo actualizado.'.match (true) {
            $added > 0 => $added === 1 ? ' Se ha añadido 1 unidad.' : " Se han añadido {$added} unidades.",
            $removed > 0 => $removed === 1 ? ' Se ha quitado 1 unidad.' : " Se han quitado {$removed} unidades.",
            default => '',
        });
    }

    public function destroy(Article $article)
    {
        if ($names = $article->bundles()->pluck('name')->join(', ')) {
            return back()->with('error', "No se puede eliminar: forma parte de estos combinados: {$names}. Quítalo antes de ellos.");
        }
        $article->units()->delete();
        $article->photos()->get()->each->delete();
        $article->delete();

        return redirect(session('articles.list', route('articles.index')))->with('status', 'Artículo eliminado.');
    }

    public function addUnits(Request $request, Article $article)
    {
        abort_if($article->is_bundle, 422, 'Un producto combinado no tiene unidades propias: se añaden a sus piezas.');
        $data = $request->validate([
            'count' => ['required', 'integer', 'min:1', 'max:500'],
            'acquired_at' => ['nullable', 'date'],
        ]);
        $article->addUnits($data['count'], $data['acquired_at'] ?? null);

        return back()->with('status', "Se han añadido {$data['count']} unidades.");
    }

    /** Quita varias unidades de golpe (de baja, en reparación y disponibles; nunca alquiladas). */
    public function removeUnits(Request $request, Article $article)
    {
        abort_if($article->is_bundle, 422);
        $n = (int) $request->validate(['remove' => ['required', 'integer', 'min:1', 'max:5000']], [], ['remove' => 'unidades a quitar'])['remove'];
        try {
            $article->removeUnits($n);
        } catch (\RuntimeException $e) {
            return back()->withErrors(['remove' => $e->getMessage()])->withInput();
        }

        return back()->with('status', $n === 1 ? 'Se ha quitado 1 unidad.' : "Se han quitado {$n} unidades.");
    }

    public function labels(Request $request, Article $article)
    {
        $units = $this->labelUnits($request, $article);

        return view('articles.labels', compact('article', 'units'));
    }

    /** PDF para la Brother QL-700 (cinta continua de 62 mm): una etiqueta de 62 × 29 mm por página. */
    public function labelsPdf(Request $request, Article $article)
    {
        // Un solo QR: una única etiqueta para todo el artículo
        $things = $article->shared_qr ? [$article] : $this->labelUnits($request, $article);
        abort_if(! $article->shared_qr && $things->isEmpty(), 404, 'No hay unidades.');

        return Labels::pdf($things)->stream("Etiquetas-{$article->reference}.pdf");
    }

    private function labelUnits(Request $request, Article $article)
    {
        return $article->units()
            ->when($request->status, fn ($q, $s) => $q->where('status', $s))
            ->orderBy('code')
            ->get();
    }

    private function validated(Request $request, ?Article $article = null): array
    {
        $data = $request->validate([
            'category_id' => ['required', Rule::exists('categories', 'id')],
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:5000'],
            'dimensions' => ['nullable', 'string', 'max:255'],
            'location' => ['nullable', 'string', 'max:50'],
            'custom_prompt' => ['nullable', 'string', 'max:150'],
            'rental_price' => ['required', 'numeric', 'min:0', 'max:99999999'],
            'replacement_price' => ['required', 'numeric', 'min:0', 'max:99999999'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'photos' => $article ? ['prohibited'] : ['nullable', 'array', 'max:20'],
            'photos.*' => ['file', 'mimes:jpg,jpeg,png,webp,gif', 'max:20480'],
            'initial_units' => $article ? ['prohibited'] : ['nullable', 'integer', 'min:0', 'max:500'],
            'add_units' => $article ? ['nullable', 'integer', 'min:0', 'max:500'] : ['prohibited'],
            'remove_units' => $article ? ['nullable', 'integer', 'min:0', 'max:5000'] : ['prohibited'],
            'acquired_at' => ['nullable', 'date'],
            'components' => ['nullable', 'array', 'max:50'],
            'components.*.article_id' => ['nullable', Rule::exists('articles', 'id')->whereNull('deleted_at')],
            'components.*.quantity' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'clients' => ['nullable', 'array'],
            'clients.*' => ['integer', Rule::exists('clients', 'id')->whereNull('deleted_at')],
        ]);
        $data['active'] = $request->boolean('active');
        $data['is_bundle'] = $request->boolean('is_bundle');
        $data['shared_qr'] = ! $data['is_bundle'] && $request->boolean('shared_qr');
        $data['sold'] = ! $data['is_bundle'] && $request->boolean('sold');
        $data['customizable'] = $request->boolean('customizable');
        if (! $data['customizable']) {
            $data['custom_prompt'] = null;
        }
        $data['exclusive'] = $request->boolean('exclusive');
        $clients = $data['exclusive'] ? array_values(array_unique(array_map('intval', $data['clients'] ?? []))) : [];
        unset($data['photos'], $data['initial_units'], $data['add_units'], $data['remove_units'], $data['acquired_at'], $data['components'], $data['clients']);

        $components = [];
        if ($data['is_bundle']) {
            if ($article && $article->units()->exists()) {
                throw ValidationException::withMessages(['is_bundle' => 'Este artículo tiene unidades propias: no puede ser un combinado. Crea un artículo nuevo para el combinado.']);
            }
            if ($article && $article->bundles()->exists()) {
                throw ValidationException::withMessages(['is_bundle' => 'Este artículo forma parte de otro combinado: un combinado no puede contener otro.']);
            }
            foreach ($request->input('components', []) as $row) {
                if (! empty($row['article_id']) && ! empty($row['quantity'])) {
                    $id = (int) $row['article_id'];
                    $components[$id] = ['quantity' => ($components[$id]['quantity'] ?? 0) + (int) $row['quantity']];
                }
            }
            if (! $components) {
                throw ValidationException::withMessages(['components' => 'Añade al menos una pieza al combinado.']);
            }
            if ($article && isset($components[$article->id])) {
                throw ValidationException::withMessages(['components' => 'Un combinado no puede contenerse a sí mismo.']);
            }
            if (Article::whereIn('id', array_keys($components))->where('is_bundle', true)->exists()) {
                throw ValidationException::withMessages(['components' => 'Las piezas tienen que ser artículos sueltos, no otros combinados.']);
            }
        }

        return [$data, $components, $clients];
    }

    /** Clientes que se pueden autorizar para un artículo exclusivo. */
    private function clientOptions()
    {
        return Client::orderBy('name')->get(['id', 'name', 'trade_name']);
    }

    /** Artículos que pueden ser pieza de un combinado (sueltos, sin contar el propio). */
    private function componentOptions(?Article $article = null)
    {
        return Article::query()
            ->where('is_bundle', false)
            ->when($article, fn ($q) => $q->whereKeyNot($article->id))
            ->with('category')
            ->orderBy('reference')
            ->get(['id', 'reference', 'name', 'category_id', 'active', 'rental_price']);
    }
}
