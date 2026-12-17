{{-- The compact layout's tabs for the workspace the current page is in (App\Filament\Support\Workspaces). --}}
@if ($workspace && count($workspace['tabs']) > 1)
    <nav class="haven-workspace" aria-label="{{ $workspace['label'] }}">
        <span class="haven-workspace-label">{{ $workspace['label'] }}</span>
        <ul class="haven-workspace-tabs">
            @foreach ($workspace['tabs'] as $tab)
                <li>
                    <a
                        href="{{ $tab['url'] }}"
                        @class(['haven-workspace-tab', 'is-active' => $tab['active']])
                        @if ($tab['active']) aria-current="page" @endif
                    >
                        {{ $tab['label'] }}
                        @if ($tab['badge'])
                            <span class="haven-workspace-badge">{{ $tab['badge'] }}</span>
                        @endif
                    </a>
                </li>
            @endforeach
        </ul>
    </nav>
@endif
