<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Setting extends Model
{
    protected $primaryKey = 'key';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['key', 'value'];

    /**
     * Ajustes editables desde la app. Los valores por defecto son provisionales
     * hasta que se fijen las cifras definitivas (ver decisiones.md).
     */
    public const DEFINITIONS = [
        'transport_price_per_km' => ['label' => 'Transporte: precio por km', 'unit' => '€/km', 'default' => '0.60', 'type' => 'number',
            'hint' => 'Se aplica a 2 trayectos (ida y vuelta) × km × nº de camiones.'],
        'transport_minimum' => ['label' => 'Transporte: importe mínimo', 'unit' => '€', 'default' => '95', 'type' => 'number',
            'hint' => 'Si el cálculo sale por debajo, se cobra este importe.'],
        'deposit_percent' => ['label' => 'Reserva/fianza', 'unit' => '% del material', 'default' => '25', 'type' => 'number',
            'hint' => 'Sobre el material a precio de tarifa (sin la comisión del profesional), sin IVA. Se paga al confirmar, se devuelve tras el evento descontando roturas o pérdidas y se pierde si el cliente cancela.'],
        'final_payment_days' => ['label' => 'Pago de la proforma', 'unit' => 'días antes del evento', 'default' => '7', 'type' => 'number',
            'hint' => 'Plazo para pagar la proforma entera después de la reserva/fianza. Si se pasa, el pedido sale en rojo en Inicio y llega un aviso.'],
        'single_payment_days' => ['label' => 'Pago único si faltan menos de', 'unit' => 'días', 'default' => '10', 'type' => 'number',
            'hint' => 'Si el evento es antes, se paga todo junto (proforma + reserva/fianza) al confirmar.'],
        'minimum_material' => ['label' => 'Pedido mínimo en material', 'unit' => '€', 'default' => '1000', 'type' => 'number',
            'hint' => 'A precio de tarifa, sin IVA. En la web no se puede enviar un pedido por debajo; en el backoffice solo se avisa.'],
        'prereservation_days' => ['label' => 'Duración de la pre-reserva', 'unit' => 'días', 'default' => '3', 'type' => 'number',
            'hint' => 'Si no se cobra la reserva/fianza en este plazo, el pedido caduca y el material se libera.'],
        'vat_rate' => ['label' => 'IVA', 'unit' => '%', 'default' => '21', 'type' => 'number', 'hint' => null],
        'withholding_rate' => ['label' => 'Retención (IRPF)', 'unit' => '%', 'default' => '7', 'type' => 'number',
            'hint' => 'Solo a clientes «Empresa o profesional» (a los particulares no se les aplica), sobre la base imponible (material con descuento + transporte + montaje). No afecta a la fianza ni a la proforma para el cliente final. Se aplica a los pedidos nuevos.'],
        'company_name' => ['label' => 'Proforma: titular / razón social', 'unit' => null, 'default' => null, 'type' => 'text', 'hint' => null],
        'company_tax_id' => ['label' => 'Proforma: CIF / NIF', 'unit' => null, 'default' => null, 'type' => 'text', 'hint' => null],
        'company_address' => ['label' => 'Proforma: dirección fiscal', 'unit' => null, 'default' => 'C/ Driza, 13 · 29006 Málaga', 'type' => 'text', 'hint' => null],
        'company_phone' => ['label' => 'Proforma: teléfono', 'unit' => null, 'default' => null, 'type' => 'text', 'hint' => null],
        'company_email' => ['label' => 'Proforma: email', 'unit' => null, 'default' => 'gestion@vivalavirgen.net', 'type' => 'text', 'hint' => null],
        'company_iban' => ['label' => 'Proforma: IBAN para transferencias', 'unit' => null, 'default' => null, 'type' => 'text', 'hint' => 'Si lo dejas vacío, la proforma no muestra el bloque de pago.'],
        'company_bank' => ['label' => 'Proforma: banco', 'unit' => null, 'default' => null, 'type' => 'text', 'hint' => 'Nombre del banco de la cuenta (p. ej. ING). Sale junto al IBAN.'],
        'company_bizum' => ['label' => 'Proforma: Bizum', 'unit' => null, 'default' => null, 'type' => 'text', 'hint' => 'Teléfono para pagar por Bizum. Si lo dejas vacío, no se muestra.'],
        'proforma_terms' => ['label' => 'Proforma: condiciones generales', 'unit' => null, 'type' => 'textarea', 'hint' => 'Van en una página aparte de la proforma, seguidas de la aceptación y firma del cliente. Los datos de pago no hace falta escribirlos aquí: salen del IBAN, banco y Bizum.',
            'default' => "El material queda reservado hasta la fecha de validez indicada. El pedido se confirma con el pago.\nLa fianza se devuelve tras revisar el material a su regreso. Las piezas dañadas o no devueltas se facturan a su precio de reposición.\n[Texto provisional: revisar condiciones de pago y cancelación]"],
        'hero_title' => ['label' => 'Web: frase de portada', 'unit' => null, 'default' => 'Momentos que se quedan', 'type' => 'text', 'allow_empty' => true, 'hint' => 'Texto grande sobre la foto de la portada. Déjalo vacío para que solo se vea la foto.'],
        'hero_image' => ['label' => 'Web: foto de portada', 'unit' => null, 'default' => null, 'type' => 'image',
            'hint' => 'Foto horizontal de un montaje, lo más grande posible (se reduce a 2400 px).'],
        'notify_email' => ['label' => 'Email para avisos de la web', 'unit' => null, 'default' => 'gestion@vivalavirgen.net', 'type' => 'text',
            'hint' => 'Aquí llegan los avisos de nuevos registros y pedidos hechos por los clientes.'],
        'base_address' => ['label' => 'Dirección de la base', 'unit' => null, 'default' => 'Calle Driza, 13, 29006 Málaga', 'type' => 'text',
            'hint' => 'Punto de salida para calcular los km.'],
    ];

    private static ?array $cache = null;

    public static function get(string $key): ?string
    {
        self::$cache ??= static::query()->pluck('value', 'key')->all();

        return self::$cache[$key] ?? self::DEFINITIONS[$key]['default'] ?? null;
    }

    public static function number(string $key): float
    {
        return (float) static::get($key);
    }

    public static function put(string $key, ?string $value): void
    {
        static::updateOrCreate(['key' => $key], ['value' => $value]);
        self::$cache = null;
    }

    public static function flushCache(): void
    {
        self::$cache = null;
    }
}
