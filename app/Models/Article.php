<?php

namespace App\Models;

use App\Enums\UnitStatus;
use App\Services\Availability;
use App\Support\Expedition;
use App\Support\Qr;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class Article extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'category_id', 'is_bundle', 'shared_qr', 'sold', 'customizable', 'custom_prompt', 'exclusive', 'reference', 'name', 'description', 'dimensions', 'location',
        'rental_price', 'replacement_price', 'photo_path', 'office_photo_id', 'notes', 'active',
    ];

    protected function casts(): array
    {
        return [
            'rental_price' => 'decimal:2',
            'replacement_price' => 'decimal:2',
            'active' => 'boolean',
            'is_bundle' => 'boolean',
            'shared_qr' => 'boolean',
            'sold' => 'boolean',
            'customizable' => 'boolean',
            'exclusive' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        // Un solo QR para todas las unidades: el artículo lleva su propio token
        static::saving(function (Article $a) {
            if ($a->shared_qr && ! $a->qr_token) {
                $a->qr_token = (string) Str::uuid();
            }
        });
    }

    /** Pregunta que ve el cliente en un artículo personalizable (carteles pintados a mano…). */
    public function customPrompt(): string
    {
        return $this->custom_prompt ?: 'Texto que quieres que pintemos';
    }

    /** URL del QR del artículo (solo con shared_qr). */
    public function qrUrl(): ?string
    {
        return $this->qr_token ? route('qr.resolve', $this->qr_token) : null;
    }

    public function qrSvg(): string
    {
        return Qr::svg($this->qrUrl());
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /** Piezas de un producto combinado (pivot `quantity` = piezas por combinado). */
    public function components(): BelongsToMany
    {
        return $this->belongsToMany(Article::class, 'article_components', 'bundle_id', 'component_id')
            ->withPivot('quantity')->orderBy('reference');
    }

    /** «2 × Butaca esparto, 1 × Mesa Bea» para un combinado; null si no lo es o no tiene piezas. */
    public function componentsSummary(): ?string
    {
        if (! $this->is_bundle || $this->components->isEmpty()) {
            return null;
        }

        return $this->components->map(fn (Article $c) => "{$c->pivot->quantity} × {$c->name}")->join(', ');
    }

    /** Clientes autorizados a alquilar un artículo exclusivo. */
    public function clients(): BelongsToMany
    {
        return $this->belongsToMany(Client::class, 'article_client')->orderBy('name');
    }

    /** Combinados de los que forma parte este artículo. */
    public function bundles(): BelongsToMany
    {
        return $this->belongsToMany(Article::class, 'article_components', 'component_id', 'bundle_id')
            ->withPivot('quantity')->orderBy('reference');
    }

    public function units(): HasMany
    {
        return $this->hasMany(Unit::class)->orderBy('code');
    }

    /** Siguiente referencia libre para una categoría: SIL-0001, SIL-0002… */
    public static function nextReference(Category $category): string
    {
        $prefix = strtoupper($category->code).'-';
        $last = static::withTrashed()
            ->where('reference', 'like', $prefix.'%')
            ->pluck('reference')
            ->map(fn ($r) => (int) Str::after($r, $prefix))
            ->max() ?? 0;

        return $prefix.str_pad($last + 1, 4, '0', STR_PAD_LEFT);
    }

    /**
     * Quita $count unidades: primero las de baja, luego las de reparación y por último
     * las disponibles, de código más alto a más bajo. Nunca las alquiladas.
     *
     * @throws \RuntimeException si no se pueden quitar tantas (motivo en el mensaje)
     */
    public function removeUnits(int $count): void
    {
        DB::transaction(function () use ($count) {
            $rank = [UnitStatus::Sold->value => 0, UnitStatus::Retired->value => 0, UnitStatus::Maintenance->value => 1, UnitStatus::Available->value => 2];
            $candidates = $this->units()->reorder()->lockForUpdate()->get()
                ->reject(fn (Unit $u) => $u->status === UnitStatus::Rented)
                ->sort(fn (Unit $a, Unit $b) => [$rank[$a->status->value], strnatcmp($b->code, $a->code)] <=> [$rank[$b->status->value], 0])
                ->values();
            if ($candidates->count() < $count) {
                throw new \RuntimeException("Solo se pueden quitar {$candidates->count()}: las demás están fuera con pedidos.");
            }
            $chosen = $candidates->take($count);
            if ($problem = $this->removalProblem($chosen)) {
                throw new \RuntimeException($problem);
            }
            $chosen->each->delete();
        });
    }

    /**
     * Motivo por el que no se pueden quitar esas unidades, o null si se puede:
     * una alquilada, o que no queden suficientes para los pedidos ya reservados.
     *
     * @param  Collection<int, Unit>  $toRemove
     */
    public function removalProblem($toRemove): ?string
    {
        if ($out = $toRemove->first(fn (Unit $u) => $u->status === UnitStatus::Rented)) {
            return "{$out->code} está fuera con un pedido: dale entrada antes de quitarla.";
        }
        $usable = fn (Unit $u) => ! in_array($u->status, UnitStatus::unusable(), true);
        $after = $this->units()->get()->filter($usable)->count() - $toRemove->filter($usable)->count();
        $needed = (int) (Availability::reserved([$this->id], today(), today()->addYears(2))[$this->id] ?? 0);
        if ($after < $needed) {
            return "Los pedidos ya reservados necesitan hasta {$needed} a la vez; quitándolas quedarían {$after} utilizables.";
        }

        return null;
    }

    /** Crea $count unidades nuevas con código correlativo y token QR. */
    public function addUnits(int $count, ?string $acquiredAt = null): void
    {
        DB::transaction(function () use ($count, $acquiredAt) {
            $prefix = $this->reference.'-';
            $last = Unit::withTrashed()
                ->where('article_id', $this->id)
                ->lockForUpdate()
                ->pluck('code')
                ->map(fn ($c) => (int) Str::after($c, $prefix))
                ->max() ?? 0;

            for ($i = 1; $i <= $count; $i++) {
                $this->units()->create([
                    'code' => $prefix.str_pad($last + $i, 3, '0', STR_PAD_LEFT),
                    'qr_token' => (string) Str::uuid(),
                    'status' => UnitStatus::Available,
                    'acquired_at' => $acquiredAt,
                ]);
            }
        });
    }

    public function photos(): HasMany
    {
        return $this->hasMany(ArticlePhoto::class)->orderBy('position')->orderBy('id');
    }

    public function mainPhoto(): HasOne
    {
        return $this->hasOne(ArticlePhoto::class)->ofMany(['position' => 'min', 'id' => 'min']);
    }

    /** Búsqueda de la web: todas las palabras deben aparecer (en cualquier orden) en el nombre, la descripción, las medidas, la referencia o la categoría. */
    public function scopeSearch(Builder $query, ?string $term): Builder
    {
        $words = array_slice(array_filter(preg_split('/\s+/u', trim((string) $term))), 0, 6);
        foreach ($words as $word) {
            $like = '%'.addcslashes($word, '%_\\').'%';
            $query->where(fn ($q) => $q->where('name', 'like', $like)
                ->orWhere('description', 'like', $like)
                ->orWhere('dimensions', 'like', $like)
                ->orWhere('reference', 'like', $like)
                ->orWhereHas('category', fn ($c) => $c->where('name', 'like', $like)));
        }

        return $query;
    }

    /** Miniatura de la foto principal (listados). */
    public function photoUrl(): ?string
    {
        return $this->mainPhoto?->thumbUrl();
    }

    /** Foto destacada del backoffice, si se ha marcado una («Oficina»). */
    public function officePhoto(): BelongsTo
    {
        return $this->belongsTo(ArticlePhoto::class, 'office_photo_id');
    }

    /** Foto que se ve en el backoffice: la marcada como «Oficina» o, si no hay, la principal. */
    public function backofficePhoto(): ?ArticlePhoto
    {
        return $this->officePhoto ?? $this->mainPhoto;
    }

    /** Miniatura para los listados del backoffice. */
    public function backofficePhotoUrl(): ?string
    {
        return $this->backofficePhoto()?->thumbUrl();
    }

    /**
     * ¿Alguno de sus localizadores (separados por comas) está en $term? «H» = toda la cara H,
     * «H3» = el hueco 3 de la H (no el H30), «H3-2» = esa balda. Sin distinguir mayúsculas ni espacios.
     */
    public static function locationMatches(?string $location, string $term): bool
    {
        $term = strtoupper(preg_replace('/\s+/', '', $term));
        if ($term === '' || ! $location) {
            return false;
        }
        foreach (explode(',', $location) as $part) {
            $part = strtoupper(preg_replace('/\s+/', '', $part));
            if (! str_starts_with($part, $term)) {
                continue;
            }
            $next = substr($part, strlen($term), 1);
            // Que no corte un número o una letra por la mitad: «H3» no vale para «H30-1»
            if ($next === '' || ! (ctype_digit(substr($term, -1)) ? ctype_digit($next) : ctype_alpha($next))) {
                return true;
            }
        }

        return false;
    }

    /** Ordena por el primer localizador en el orden del almacén (H2-1, H3-1… H10-1). */
    public static function sortByLocation(Collection $articles): Collection
    {
        return $articles->sort(fn ($a, $b) => Expedition::compareLocation($a->location, $b->location) ?: strcmp($a->reference, $b->reference))->values();
    }

    /** Caras y huecos que existen (H, H3…), para sugerirlos en el filtro. */
    public static function locationPrefixes(): array
    {
        $prefixes = [];
        foreach (static::whereNotNull('location')->where('location', '<>', '')->pluck('location') as $location) {
            foreach (explode(',', $location) as $part) {
                if (preg_match('/^\s*([A-Za-z]+)(\d+)?/', $part, $m)) {
                    $prefixes[] = strtoupper($m[1]);
                    if (isset($m[2])) {
                        $prefixes[] = strtoupper($m[1]).$m[2];
                    }
                }
            }
        }
        $prefixes = array_unique($prefixes);
        natcasesort($prefixes);

        return array_values($prefixes);
    }
}
