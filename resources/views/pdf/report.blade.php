@extends('pdf.layout')

@section('heading')
    <h1>{{ $title }}</h1>
    @if($subtitle)<div class="muted">{{ $subtitle }}</div>@endif
    <div class="muted">{{ count($rows) }} {{ count($rows) === 1 ? 'row' : 'rows' }}</div>
@endsection

@section('content')
    @if($summary)
        <table style="margin-top: 5mm;">
            <tr>
                @foreach($summary as $label => $value)
                    <td class="box" style="width: {{ floor(100 / count($summary)) }}%;">
                        <div class="muted">{{ $label }}</div>
                        <strong style="font-size: 11pt;">{{ $value }}</strong>
                    </td>
                @endforeach
            </tr>
        </table>
    @endif

    <table class="grid" style="margin-top: 5mm;">
        <thead>
            <tr>
                @foreach($header as $i => $label)
                    <th @class(['num' => in_array($i, $numeric, true)])>{{ $label }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @forelse($rows as $row)
                <tr>
                    @foreach($row as $i => $value)
                        <td @class(['num' => in_array($i, $numeric, true)])>{{ $value }}</td>
                    @endforeach
                </tr>
            @empty
                <tr><td colspan="{{ count($header) }}" class="muted">No records for this period.</td></tr>
            @endforelse
            @if($totals)
                <tr>
                    @foreach($totals as $i => $value)
                        <td @class(['num' => in_array($i, $numeric, true)]) style="font-weight: bold; border-top: 0.4mm solid #142D36;">{{ $value }}</td>
                    @endforeach
                </tr>
            @endif
        </tbody>
    </table>
    @if($truncated)
        <p class="muted" style="margin-top: 3mm;">Showing the first {{ count($rows) }} rows. Download Excel for the full list.</p>
    @endif
@endsection
