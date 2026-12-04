@props(['label', 'value', 'icon'])

<div {{ $attributes->class('grid min-w-0 content-start gap-2 rounded-lg border border-[var(--line)] bg-[var(--white)] p-3 sm:p-4') }}>
    <dt class="flex items-start gap-2 text-sm font-medium text-[var(--muted)]">
        <x-admin.icon :name="$icon" class="mt-0.5 shrink-0" />
        {{ $label }}
    </dt>
    <dd class="text-2xl leading-none font-semibold tracking-tight tabular-nums wrap-anywhere sm:text-[2rem]">
        {{ number_format($value) }}
    </dd>
</div>
