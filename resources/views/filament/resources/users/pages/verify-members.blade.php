@php
    $membership = $this->getMembership();
    $queue = $this->getQueue();
    $incomplete = $this->getIncomplete();
    $user = $membership?->user;
    $age = $this->getAge();
    $canDecide = $this->canDecide();
@endphp

<x-filament-panels::page>
    {{-- Filament's precompiled Tailwind only has its own utilities, so the
        layout lives here (same approach as Tiedr). Colors follow the panel
        theme through Filament's CSS variables. --}}
    <style>
        .vm { --vm-border: var(--gray-200); --vm-muted: var(--gray-500); --vm-surface: #fff; --vm-subtle: var(--gray-50); --vm-strong: var(--gray-950); }
        html.dark .vm { --vm-border: rgba(255, 255, 255, 0.1); --vm-muted: var(--gray-400); --vm-surface: var(--gray-900); --vm-subtle: rgba(255, 255, 255, 0.03); --vm-strong: #fff; }

        .vm__layout { display: grid; gap: 1.5rem; align-items: start; }
        @media (min-width: 1024px) { .vm__layout { grid-template-columns: minmax(0, 1fr) 20rem; } }

        .vm__panel { background: var(--vm-surface); border: 1px solid var(--vm-border); border-radius: 0.75rem; padding: 1.25rem; }
        .vm__panel + .vm__panel { margin-top: 1rem; }
        .vm__panel-title { font-size: 0.75rem; font-weight: 600; text-transform: uppercase; letter-spacing: 0.05em; color: var(--vm-muted); margin-bottom: 0.75rem;
            display: flex; justify-content: space-between; }

        .vm__id { position: relative; overflow: hidden; border-radius: 1rem; padding: 1.5rem; color: #fff;
            background: linear-gradient(135deg, var(--primary-600) 0%, var(--primary-800) 100%); box-shadow: 0 10px 30px -12px rgba(0, 0, 0, 0.35); }
        .vm__id::after { content: ''; position: absolute; right: -4rem; top: -4rem; width: 14rem; height: 14rem; border-radius: 999px; background: rgba(255, 255, 255, 0.08); }
        .vm__id-label { font-size: 0.7rem; text-transform: uppercase; letter-spacing: 0.08em; opacity: 0.75; }
        .vm__id-name { font-size: 1.875rem; font-weight: 700; line-height: 1.15; margin: 0.125rem 0 1rem; letter-spacing: -0.01em; overflow-wrap: anywhere; }
        .vm__id-row { display: flex; flex-wrap: wrap; gap: 1.5rem 2.5rem; }
        .vm__id-value { font-size: 1.375rem; font-weight: 600; font-variant-numeric: tabular-nums; }
        .vm__id-value small { font-size: 0.875rem; font-weight: 400; opacity: 0.8; margin-left: 0.375rem; }
        .vm__id-tag { position: absolute; top: 1.25rem; right: 1.25rem; z-index: 1; font-size: 0.75rem; font-weight: 600; padding: 0.25rem 0.625rem; border-radius: 999px; background: rgba(255, 255, 255, 0.18); }

        .vm__facts { display: grid; grid-template-columns: max-content 1fr; gap: 0.5rem 1.25rem; font-size: 0.875rem; margin-top: 1.25rem; }
        .vm__facts dt { color: var(--vm-muted); }
        .vm__facts dd { color: var(--vm-strong); overflow-wrap: anywhere; }

        .vm__buttons { display: flex; flex-wrap: wrap; gap: 0.75rem; margin-top: 1.5rem; align-items: center; }
        .vm__buttons-end { margin-left: auto; }

        .vm__list { display: flex; flex-direction: column; gap: 0.25rem; }
        .vm__item { display: flex; justify-content: space-between; align-items: baseline; gap: 0.75rem; width: 100%; text-align: left; padding: 0.5rem 0.625rem;
            border-radius: 0.5rem; font-size: 0.875rem; color: var(--vm-strong); }
        .vm__item:hover { background: var(--vm-subtle); }
        .vm__item.is-current { background: var(--primary-50); color: var(--primary-700); font-weight: 600; }
        html.dark .vm__item.is-current { background: rgba(255, 255, 255, 0.06); color: var(--primary-400); }
        .vm__item small { color: var(--vm-muted); font-weight: 400; white-space: nowrap; }
        .vm__item-missing { display: block; font-size: 0.75rem; color: var(--vm-muted); font-weight: 400; }

        .vm__notice { padding: 0.875rem 1rem; border-radius: 0.5rem; font-size: 0.875rem; margin-top: 1.25rem; background: var(--vm-subtle); border: 1px solid var(--vm-border); color: var(--vm-strong); }
        .vm__notice--warn { background: var(--warning-50); border-color: var(--warning-200); color: var(--warning-800); }
        html.dark .vm__notice--warn { background: rgba(245, 158, 11, 0.1); border-color: rgba(245, 158, 11, 0.3); color: var(--warning-300); }

        .vm__chip { display: inline-flex; align-items: baseline; gap: 0.375rem; padding: 0.375rem 0.875rem; border-radius: 999px; font-size: 0.875rem; color: var(--vm-muted);
            background: var(--vm-surface); border: 1px solid var(--vm-border); margin: 0 0.5rem 1.5rem 0; }
        .vm__chip strong { font-size: 1rem; color: var(--vm-strong); font-variant-numeric: tabular-nums; }
    </style>

    <div class="vm">
        <div>
            <span class="vm__chip"><strong>{{ $queue->count() }}</strong> waiting for the board</span>
            @if ($this->verifiedCount > 0)
                <span class="vm__chip"><strong>{{ $this->verifiedCount }}</strong> approved this session</span>
            @endif
        </div>

        <div class="vm__layout">
            <div>
                @if (! $membership)
                    <section class="vm__panel">
                        <x-filament::empty-state
                            icon="heroicon-o-identification"
                            heading="Nobody to verify"
                            :description="count($skipped) > 0
                                ? 'You put '.count($skipped).' aside for later - pick them from the list.'
                                : 'Every finished application has been checked.'"
                        />
                    </section>
                @else
                    <section class="vm__panel" wire:key="membership-{{ $membership->id }}">
                        <div class="vm__id">
                            @if ($user->moved_out_at)
                                <span class="vm__id-tag">Former resident</span>
                            @endif
                            <div class="vm__id-label">Name</div>
                            <div class="vm__id-name">{{ $user->name }}</div>
                            <div class="vm__id-row">
                                <div>
                                    <div class="vm__id-label">Date of birth</div>
                                    <div class="vm__id-value">
                                        {{ $user->birth_date ? \Illuminate\Support\Carbon::parse($user->birth_date)->format('d-m-Y') : '-' }}
                                        @if ($age !== null)<small>{{ $age }} years</small>@endif
                                    </div>
                                </div>
                                <div>
                                    <div class="vm__id-label">{{ $user->moved_out_at ? 'Address' : 'Lives at' }}</div>
                                    <div class="vm__id-value" style="font-size: 1.125rem">
                                        {{ $user->moved_out_at ? (\App\Support\PostalAddress::format($user->postal_address) ?? '-') : ($user->unit?->name ?? '-') }}
                                    </div>
                                </div>
                            </div>
                        </div>

                        <dl class="vm__facts">
                            <dt>Phone</dt>
                            <dd>{{ $user->phone ?? '-' }}</dd>
                            <dt>Email</dt>
                            <dd>{{ $user->email }}</dd>
                            <dt>Applied</dt>
                            <dd>{{ $membership->documents_accepted_at?->format('d-m-Y H:i') ?? 'Not yet' }}{{ $membership->documents_accepted_at ? ' · accepted statutes and house rules' : '' }}</dd>
                            <dt>Account</dt>
                            <dd><x-filament::link :href="\App\Filament\Resources\Users\UserResource::getUrl('view', ['record' => $user])">Open profile</x-filament::link></dd>
                        </dl>

                        @if ($age !== null && $age < 18)
                            <div class="vm__notice vm__notice--warn">Under 18 - check the statutes allow this before approving.</div>
                        @endif

                        @if ($canDecide)
                            <div style="margin-top: 1.5rem">
                                {{ $this->form }}
                            </div>
                        @elseif ($membership->status !== \App\Enums\MembershipStatus::PENDING)
                            <div class="vm__notice">
                                Already {{ strtolower($membership->status->getLabel()) }}{{ $membership->memberType ? ' as '.$membership->memberType->name : '' }}.
                                @if ($membership->identityVerifiedBy)
                                    ID checked by {{ $membership->identityVerifiedBy->name }} on {{ $membership->identity_verified_at->format('d-m-Y') }}.
                                @endif
                            </div>
                        @elseif ($membership->user_id === auth()->id())
                            <div class="vm__notice vm__notice--warn">This is your own application - another board member has to check it.</div>
                        @else
                            <div class="vm__notice vm__notice--warn">Not ready yet. They still need to: {{ collect($incomplete)->firstWhere('membership.id', $membership->id)['missing'] ?? 'finish their application' }}.</div>
                        @endif

                        <div class="vm__buttons">
                            {{-- Rendering an action directly skips its visible(), so filter here. --}}
                            @if ($this->approveAction->isVisible())
                                {{ $this->approveAction }}
                            @endif
                            @if ($this->rejectAction->isVisible())
                                {{ $this->rejectAction }}
                            @endif
                            @if ($this->skipAction->isVisible())
                                <span class="vm__buttons-end">{{ $this->skipAction }}</span>
                            @endif
                        </div>
                    </section>
                @endif
            </div>

            <aside>
                <section class="vm__panel">
                    <div class="vm__panel-title"><span>Ready to verify</span><span>{{ $queue->count() }}</span></div>
                    @if ($queue->isEmpty())
                        <p style="font-size: 0.875rem; color: var(--vm-muted)">Nobody is waiting.</p>
                    @else
                        <div class="vm__list">
                            @foreach ($queue as $item)
                                <button type="button" wire:click="pick({{ $item->id }})" @class(['vm__item', 'is-current' => $item->id === $membership?->id])>
                                    <span>{{ $item->user->name }}@if (in_array($item->id, $skipped)) <small>· later</small>@endif</span>
                                    <small>{{ $item->documents_accepted_at->diffForHumans(short: true) }}</small>
                                </button>
                            @endforeach
                        </div>
                    @endif
                </section>

                @if ($incomplete->isNotEmpty())
                    <section class="vm__panel">
                        <div class="vm__panel-title"><span>Still filling in</span><span>{{ $incomplete->count() }}</span></div>
                        <div class="vm__list">
                            @foreach ($incomplete as $item)
                                <div class="vm__item" style="display: block">
                                    {{ $item['membership']->user->name }}
                                    <span class="vm__item-missing">Missing: {{ $item['missing'] }}</span>
                                </div>
                            @endforeach
                        </div>
                    </section>
                @endif
            </aside>
        </div>
    </div>
</x-filament-panels::page>
