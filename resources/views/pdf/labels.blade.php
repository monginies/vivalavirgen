<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<style>
    @page { margin: 0; }
    * { margin: 0; padding: 0; }
    body { font-family: "DejaVu Sans", sans-serif; color: #000; }
    .label { position: relative; width: 62mm; height: 30mm; overflow: hidden; page-break-after: always; }
    .label:last-child { page-break-after: auto; }
    .qr { position: absolute; left: 2mm; top: 2mm; width: 26mm; height: 26mm; }
    .txt { position: absolute; left: 30mm; right: 2.5mm; top: 3mm; height: 20mm; }
    .code { font-family: "DejaVu Sans Mono", monospace; font-weight: bold; font-size: 10pt; letter-spacing: -0.2pt; }
    .name { font-size: 7.5pt; line-height: 1.2; margin-top: 1.5mm; max-height: 13.5mm; overflow: hidden; }
    .brand { position: absolute; left: 30mm; top: 24.5mm; font-family: "DejaVu Serif", serif; font-size: 6.5pt; color: #444; }
</style>
</head>
<body>
@foreach ($units as $u)
    <div class="label">
        <img class="qr" src="data:image/svg+xml;base64,{{ base64_encode($u->qrSvg()) }}" alt="">
        <div class="txt">
            <div class="code">{{ $u->code }}</div>
            <div class="name">{{ \Illuminate\Support\Str::limit($u->article->name, 60) }}</div>
        </div>
        <div class="brand">Viva la Virgen</div>
    </div>
@endforeach
</body>
</html>
