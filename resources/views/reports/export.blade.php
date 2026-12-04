<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>{{ $title }} | SysBase</title>
    <style>
        @page { margin: 30px 32px 45px; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 9px; color: #203b49; }
        .header { border-bottom: 3px solid #ff812c; padding-bottom: 12px; margin-bottom: 18px; }
        .brand { color: #d65c0b; font-size: 12px; font-weight: bold; letter-spacing: 1px; }
        h1 { font-size: 23px; margin: 7px 0; }
        h2 { font-size: 13px; margin: 18px 0 8px; }
        .meta { color: #46596b; line-height: 1.65; }
        table { width: 100%; border-collapse: collapse; table-layout: fixed; }
        .summary td { border: 1px solid #dce4eb; background: #f5f7fa; padding: 10px; }
        .summary strong { display: block; font-size: 20px; color: #203b49; margin-top: 4px; }
        .data th { background: #203b49; color: white; padding: 8px 6px; text-align: left; }
        .data td { padding: 7px 6px; border-bottom: 1px solid #dce4eb; vertical-align: top; word-wrap: break-word; }
        .data tr:nth-child(even) { background: #f5f7fa; }
        thead { display: table-header-group; }
        tr { page-break-inside: avoid; }
        .footer { position: fixed; bottom: -24px; left: 0; right: 0; border-top: 1px solid #dce4eb; padding-top: 7px; color: #64748b; }
        .empty { text-align: center; padding: 20px !important; }
    </style>
</head>
<body>
    <div class="footer">SysBase | Documento de uso interno de {{ $organization }}</div>
    <div class="header">
        <div class="brand">SYSBASE / REPORTES</div>
        <h1>{{ $title }}</h1>
        <div class="meta"><strong>Organización:</strong> {{ $organization }}<br>
            <strong>Fecha de emisión:</strong> {{ $issuedAt }}<br>
            <strong>Emitido por:</strong> {{ $issuedBy }}</div>
    </div>
    <h2>Resumen de totales</h2>
    <table class="summary"><tr>
        @foreach ($summary as $label => $total)
            <td>{{ $label }}<strong>{{ $total }}</strong></td>
        @endforeach
    </tr></table>
    <h2>Detalle de registros</h2>
    <table class="data">
        <thead><tr>@foreach ($headers as $header)<th>{{ $header }}</th>@endforeach</tr></thead>
        <tbody>
            @forelse ($rows as $row)
                <tr>@foreach ($row as $value)<td>{{ $value }}</td>@endforeach</tr>
            @empty
                <tr><td colspan="{{ count($headers) }}" class="empty">No hay registros para este reporte.</td></tr>
            @endforelse
        </tbody>
    </table>
</body>
</html>
