<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrderLine extends Model
{
    protected $fillable = ['order_id', 'article_id', 'quantity', 'unit_price', 'custom_texts'];

    protected function casts(): array
    {
        return ['quantity' => 'integer', 'unit_price' => 'decimal:2', 'custom_texts' => 'array'];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function article(): BelongsTo
    {
        return $this->belongsTo(Article::class)->withTrashed();
    }

    /**
     * Deja los textos de un artículo personalizable en uno por unidad: recortados,
     * vacíos como null y tantos como la cantidad. null si no hay ninguno escrito.
     */
    public static function normalizeTexts(?array $texts, int $quantity): ?array
    {
        $texts = array_map(fn ($t) => trim((string) $t) ?: null, array_values($texts ?? []));
        $texts = array_pad(array_slice($texts, 0, $quantity), $quantity, null);

        return array_filter($texts) ? $texts : null;
    }

    /** Texto de cada unidad (null = sin indicar), tantos como la cantidad. */
    public function texts(): array
    {
        return array_pad(array_slice(array_values($this->custom_texts ?? []), 0, $this->quantity), $this->quantity, null);
    }

    /** Cuántas unidades están aún sin texto. */
    public function missingTexts(): int
    {
        return count(array_filter($this->texts(), fn ($t) => blank($t)));
    }

    public function total(): float
    {
        return round($this->quantity * $this->unit_price, 2);
    }
}
