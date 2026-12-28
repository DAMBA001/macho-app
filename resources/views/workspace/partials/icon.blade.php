@php
    $workspaceIcons = [
        'subscribers' => 'M12 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8Zm0 2c-4 0-8 2-8 5v1h16v-1c0-3-4-5-8-5Z',
        'packages' => 'M12 2 3 7v10l9 5 9-5V7l-9-5Zm0 2.3L18.5 8 12 11.7 5.5 8 12 4.3ZM5 9.7l6 3.4v6.2l-6-3.4V9.7Zm8 9.6v-6.2l6-3.4v6.2l-6 3.4Z',
        'settings' => 'M19.4 13a7.6 7.6 0 0 0 0-2l2-1.6-2-3.4-2.4 1a7.4 7.4 0 0 0-1.7-1L15 3.5h-4l-.4 2.5a7.4 7.4 0 0 0-1.7 1l-2.4-1-2 3.4 2 1.6a7.6 7.6 0 0 0 0 2l-2 1.6 2 3.4 2.4-1a7.4 7.4 0 0 0 1.7 1l.4 2.5h4l.4-2.5a7.4 7.4 0 0 0 1.7-1l2.4 1 2-3.4-2.1-1.6ZM13 15a3 3 0 1 1 0-6 3 3 0 0 1 0 6Z',
        'activity' => 'M3 5h18v2H3V5Zm0 6h12v2H3v-2Zm0 6h18v2H3v-2Z',
        'profile' => 'M12 2a10 10 0 1 0 0 20 10 10 0 0 0 0-20Zm0 4a3 3 0 1 1 0 6 3 3 0 0 1 0-6Zm0 14a8 8 0 0 1-6-2.7c.1-2 4-3.1 6-3.1s5.9 1.1 6 3.1A8 8 0 0 1 12 20Z',
        'logout' => 'M10 3H4v18h6v-2H6V5h4V3Zm6 4-1.4 1.4 2.6 2.6H9v2h8.2l-2.6 2.6L16 17l5-5-5-5Z',
    ];
    $iconClass = $class ?? 'h-5 w-5 shrink-0';
@endphp
@if (isset($workspaceIcons[$name]))
    <svg class="{{ $iconClass }}" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="{{ $workspaceIcons[$name] }}" /></svg>
@else
    <x-ui.icon :name="$name" :class="$iconClass" />
@endif
