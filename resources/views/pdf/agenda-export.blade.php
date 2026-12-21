@php
    use App\Services\AgendaExport\PosterLayout;
    use Illuminate\Support\Str;

    // Strip emoji: DejaVu has none and dompdf would print empty boxes.
    $clean = fn (string $text) => trim(preg_replace('/[\x{1F000}-\x{1FAFF}\x{2600}-\x{27BF}\x{2B00}-\x{2BFF}\x{FE00}-\x{FE0F}\x{200D}\x{20E3}\x{E0020}-\x{E007F}]/u', '', $text) ?? $text);
    $announcements ??= [];
    // Each announcement takes room from the activities: ~12mm plus its lines.
    $reserved = array_sum(array_map(fn ($a) => 14 + 5 * ceil(mb_strlen((string) $a['body']) / 95), $announcements));
    ['compact' => $compact, 'columns' => $columns] = PosterLayout::for($days, $reserved);
    $twoColumns = count($columns) > 1;
    $c = config('agenda_export.colors');
    // DejaVu is built into dompdf; only another font needs registering.
    $customFont = ! str_contains((string) config('agenda_export.fonts.regular'), 'dompdf/lib/fonts/DejaVu');
@endphp
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>{{ __('agenda_export.title') }} · {{ $clean($title) }}</title>
    <style>
        /* The bottom margin is the footer's: fixed, so it's on every page. */
        @if ($customFont)
            @font-face { font-family: "Haven"; font-weight: normal; src: url("{{ config('agenda_export.fonts.regular') }}") format("truetype"); }
            @font-face { font-family: "Haven"; font-weight: bold; src: url("{{ config('agenda_export.fonts.bold') }}") format("truetype"); }
        @endif
        @page { margin: 0 0 48mm 0; size: A4 portrait; }
        * { box-sizing: border-box; }
        body { margin: 0; padding: 0; font-family: "Haven", "DejaVu Sans", sans-serif; color: {{ $c['primary'] }}; background: {{ $c['paper'] }}; }
        .header { background: {{ $c['primary'] }}; color: {{ $c['paper'] }}; padding: 13mm 16mm 9mm; border-top: 3mm solid {{ $c['accent'] }}; }
        .kicker { color: {{ $c['accent'] }}; font-size: 11pt; font-weight: bold; letter-spacing: 2pt; text-transform: uppercase; }
        .title { font-size: 26pt; font-weight: bold; margin-top: 2mm; }
        .body { padding: 8mm 16mm 0; }
        table.columns { width: 100%; border-collapse: collapse; }
        table.columns td.column { vertical-align: top; width: 50%; }
        table.columns td.column.first { padding-right: 6mm; }
        .day { margin-bottom: {{ $compact ? '3mm' : '5mm' }}; page-break-inside: avoid; }
        .day-label { font-weight: bold; font-size: {{ $compact ? '10pt' : '13pt' }}; color: {{ $c['highlight'] }}; border-bottom: 0.4mm solid {{ $c['primary'] }}; padding-bottom: 1mm; margin-bottom: 1.5mm; }
        table.items { width: 100%; border-collapse: collapse; }
        table.items td { vertical-align: top; padding: {{ $compact ? '0.4mm' : '1.2mm' }} 0; font-size: {{ $compact ? '8.5pt' : '11pt' }}; }
        td.time { width: {{ $compact ? '13mm' : '29mm' }}; white-space: nowrap; color: {{ $c['muted'] }}; }
        .item-title { font-weight: bold; }
        .where { color: {{ $c['muted'] }}; font-size: {{ $compact ? '7.5pt' : '9pt' }}; }
        /* The page margin (the footer's) doesn't get the body's colour. */
        .background { position: fixed; top: 0; left: 0; right: 0; bottom: -48mm; background: {{ $c['paper'] }}; z-index: -1; }
        .announcement { background: {{ $c['accent'] }}; color: {{ $c['primary'] }}; padding: 4mm 5mm; margin-bottom: 5mm; page-break-inside: avoid; }
        .announcement-title { font-weight: bold; font-size: 13pt; }
        .announcement-body { font-size: 10.5pt; margin-top: 1mm; }
        .nothing { font-size: 14pt; padding-top: 10mm; }
        .footer { position: fixed; left: 16mm; right: 16mm; bottom: -40mm; height: 34mm; }
        .footer .qr { position: absolute; right: 0; bottom: 0; width: 34mm; height: 34mm; }
        .footer .text { position: absolute; left: 0; bottom: 2mm; right: 40mm; font-size: 11pt; }
        .footer .url { font-weight: bold; font-size: 13pt; margin-top: 1mm; }
    </style>
</head>
<body>
    <div class="background"></div>
    <div class="footer">
        <div class="text">
            {{ __('agenda_export.scan') }}
            <div class="url">{{ preg_replace('#^https?://#', '', $url) }}</div>
        </div>
        <img class="qr" src="{{ $qr }}" alt="">
    </div>

    <div class="header">
        <div class="kicker">{{ __('agenda_export.title') }}</div>
        <div class="title">{{ $clean($title) }}</div>
    </div>

    <div class="body">
        @foreach ($announcements as $announcement)
            <div class="announcement">
                <div class="announcement-title">{{ $clean($announcement['title']) }}</div>
                @if (filled($announcement['body']))
                    <div class="announcement-body">{{ $clean($announcement['body']) }}</div>
                @endif
            </div>
        @endforeach

        @if ($days === [])
            <div class="nothing">{{ __('agenda_export.nothing') }}</div>
        @elseif ($twoColumns)
            <table class="columns">
                <tr>
                    @foreach ($columns as $index => $column)
                        <td class="column {{ $index === 0 ? 'first' : '' }}">
                            @include('pdf.partials.agenda-export-days', ['days' => $column])
                        </td>
                    @endforeach
                </tr>
            </table>
        @else
            @include('pdf.partials.agenda-export-days', ['days' => $columns[0]])
        @endif
    </div>
</body>
</html>
