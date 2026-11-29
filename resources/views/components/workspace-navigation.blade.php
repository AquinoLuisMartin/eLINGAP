@props(['section', 'active' => null])
@php
    $items = match ($section) {
        'messaging' => [['Broadcasts', 'sms.blasts.create', 'sms.blasts.*'], ['Individual messages', 'sms.messages.index', 'sms.messages.*'], ['Templates', 'sms.templates.index', 'sms.templates.*']],
        'payouts' => [['Payout Schedules', 'payout-schedules.index', 'payout-schedules.index'], ['Payout Processing', 'payout-schedules.processing', 'payout-schedules.processing'], ['Payout History', 'payout-schedules.history', 'payout-schedules.history']],
        default => [],
    };
@endphp
<nav aria-label="{{ ucfirst($section) }} navigation" class="workspace-navigation flex">
    @foreach ($items as [$label, $route, $pattern])
        <a href="{{ route($route) }}" @if($active ? $active === $route : request()->routeIs($pattern)) aria-current="page" @endif class="inline-flex shrink-0 items-center text-sm">{{ $label }}</a>
    @endforeach
</nav>
