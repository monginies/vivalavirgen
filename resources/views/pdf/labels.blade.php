<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<style>
    @page { margin: 0; }
    * { margin: 0; padding: 0; }
    body { font-family: "DejaVu Sans", sans-serif; color: #000; }
    .label { position: relative; width: 62mm; height: 29mm; overflow: hidden; page-break-after: always; }
    .label:last-child { page-break-after: auto; }
    /* La QL-700 no imprime en el borde: todo queda a 3 mm o más de cada lado */
    .qr { position: absolute; left: 3.5mm; top: 3mm; width: 23mm; height: 23mm; }
    .txt { position: absolute; left: 29.5mm; right: 3.5mm; top: 3.2mm; height: 18.8mm; }
    .code { font-family: "DejaVu Sans Mono", monospace; font-weight: bold; font-size: 10pt; letter-spacing: -0.2pt; }
    .name { font-size: 7pt; line-height: 1.15; margin-top: 1mm; max-height: 10.6mm; overflow: hidden; } /* 3 líneas */
    /* Localizador destacado: negro con letra blanca (en su lugar, si no hay, «Viva la Virgen») */
    .loc { position: absolute; left: 29.5mm; top: 20.9mm; max-width: 29mm; overflow: hidden; white-space: nowrap; background: #000; color: #fff; font-weight: bold; font-size: 9.5pt; line-height: 1; padding: 0.5mm 1.6mm; border-radius: 0.8mm; }
    .brand { position: absolute; left: 29.5mm; top: 22.6mm; font-family: "DejaVu Serif", serif; font-size: 6.5pt; color: #444; }
</style>
</head>
<body>
@foreach ($items as $it)
    <div class="label">
        <img class="qr" src="data:image/svg+xml;base64,{{ base64_encode($it['svg']) }}" alt="">
        <div class="txt">
            <div class="code">{{ $it['code'] }}</div>
            <div class="name">{{ \Illuminate\Support\Str::limit($it['name'], 54) }}</div>
        </div>
        @if (! empty($it['location']))
            <div class="loc">{{ $it['location'] }}</div>
        @else
            <div class="brand">Viva la Virgen</div>
        @endif
    </div>
@endforeach
</body>
</html>
