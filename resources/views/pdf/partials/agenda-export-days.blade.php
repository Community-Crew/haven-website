@foreach ($days as $day)
    <div class="day">
        <div class="day-label">{{ $clean($day['label']) }}</div>
        <table class="items">
            @foreach ($day['items'] as $item)
                <tr>
                    @if ($compact)
                        <td class="time">{{ Str::before($item['time'], '–') }}</td>
                        <td>
                            <span class="item-title">{{ Str::limit($clean($item['title']), $twoColumns ? 34 : 70) }}</span>
                            @if ($item['where'])
                                <span class="where">· {{ $item['where'] }}</span>
                            @endif
                        </td>
                    @else
                        <td class="time">{{ $item['time'] }}</td>
                        <td>
                            <span class="item-title">{{ $clean($item['title']) }}</span>
                            @if ($item['where'])
                                <br><span class="where">{{ $item['where'] }}</span>
                            @endif
                        </td>
                    @endif
                </tr>
            @endforeach
        </table>
    </div>
@endforeach
