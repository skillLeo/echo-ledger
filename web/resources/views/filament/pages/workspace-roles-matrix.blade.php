{{-- Workspace → What each role may do (since v1.6, P2.5): the four roles of a workspace; nobody sees another person's recordings unless shared. In the console's language. --}}
@php
    $cell = 'padding:.5rem .75rem;border-top:1px solid var(--border);';
    $head = 'padding:.5rem .75rem;text-align:center;font-weight:600';
    $roles = ['owner' => __('Owner'), 'admin' => __('Admin'), 'member' => __('Member'), 'viewer' => __('Viewer')];
@endphp
<x-filament::section :heading="__('What each role may do')" :description="__('Each person\'s recordings and projects are theirs alone, owners and admins included, until they share them.')" collapsible collapsed data-workspace-roles>
    <div style="overflow-x:auto" tabindex="0" role="region" aria-label="{{ __('What each role may do') }}">
        <table style="width:100%;font-size:.875rem;border-collapse:collapse">
            <thead>
                <tr>
                    <th style="padding:.5rem .75rem;text-align:start;font-weight:500">{{ __('workspace_context.roles_may') }}</th>
                    @foreach ($roles as $key => $label)
                        <th style="{{ $head }}">{{ $label }}@if ($mine === $key)<div style="font-weight:400;font-size:.75rem">{{ __('workspace_context.roles_you') }}</div>@endif</th>
                    @endforeach
                </tr>
            </thead>
            <tbody>
                @foreach ($rows as $label => $values)
                    <tr>
                        <td style="{{ $cell }}">{{ __($label) }}</td>
                        @foreach ($values as $value)
                            <td style="{{ $cell }}text-align:center">
                                @if ($value === 'yes')
                                    <input type="checkbox" checked disabled aria-label="{{ __(':label: yes', ['label' => __($label)]) }}" style="width:1.1rem;height:1.1rem">
                                @elseif ($value === 'no')
                                    <input type="checkbox" disabled aria-label="{{ __(':label: no', ['label' => __($label)]) }}" style="width:1.1rem;height:1.1rem">
                                @else
                                    <span style="font-size:.8125rem;color:var(--text-muted)">{{ __($value) }}</span>
                                @endif
                            </td>
                        @endforeach
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</x-filament::section>
