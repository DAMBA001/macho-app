@use('App\Services\Subscribers\SubscriberDiscount')
@php
    $discountErrors = $errors->getBag('discount');
    $canDiscount = auth()->user()->can('subscribers.update') && auth()->user()->can('invoices.manage');
    $discountLabel = SubscriberDiscount::label($subscriber, $currency);
    $discountValue = fn (string $field, $default = '') => $discountErrors->any() && is_scalar($old = old($field)) ? $old : ($discountErrors->any() ? '' : $default);
    $discountType = $discountValue('discount_type', $subscriber->hasDiscount() ? $subscriber->discount_type : SubscriberDiscount::PERCENT) ?: SubscriberDiscount::PERCENT;
    $endsOn = $subscriber->discount_ends_at?->setTimezone($timezone);
@endphp

@if ($canDiscount || $discountLabel !== null)
    <x-ui.card title="Discount" subtitle="Taken off payments and renewal invoices for this subscriber">
        @if ($discountLabel !== null)
            <p class="text-sm text-slate-900">
                <span class="font-semibold">{{ $discountLabel }}</span>
                @if ($endsOn)
                    · {{ $subscriber->hasActiveDiscount() ? 'until' : 'ended' }} {{ $endsOn->format('j M Y') }}
                @else
                    · no end date
                @endif
            </p>
        @else
            <p class="text-sm text-slate-500">No discount is set.</p>
        @endif

        @if ($canDiscount)
            <form method="POST" action="{{ route('subscribers.discount', $subscriber) }}" class="mt-4 space-y-4 border-t border-slate-100 pt-4" x-data="{ type: @js($discountType) }">
                @csrf
                @method('PUT')
                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-1">
                    <div>
                        <x-input-label for="discount_type" value="Type" />
                        <select id="discount_type" name="discount_type" x-model="type" class="mt-1 block w-full" required>
                            <option value="percent" @selected($discountType === 'percent')>Percentage</option>
                            <option value="fixed" @selected($discountType === 'fixed')>Fixed amount</option>
                        </select>
                    </div>
                    <div>
                        <x-input-label for="discount_amount">Discount (<span x-text="type === 'fixed' ? @js($currency) : '%'">{{ $discountType === 'fixed' ? $currency : '%' }}</span>)</x-input-label>
                        <x-text-input id="discount_amount" name="discount_amount" type="text" inputmode="decimal" class="mt-1 block w-full"
                            :value="$discountValue('discount_amount', SubscriberDiscount::input($subscriber, $currency))" required />
                    </div>
                </div>
                <x-input-error :messages="array_merge($discountErrors->get('discount_type'), $discountErrors->get('discount_amount'))" />
                <div>
                    <x-input-label for="discount_ends_on" value="End date (optional)" />
                    <x-text-input id="discount_ends_on" name="discount_ends_on" type="date" class="mt-1 block w-full"
                        :value="$discountValue('discount_ends_on', $subscriber->hasActiveDiscount() ? $endsOn?->format('Y-m-d') : '')" />
                    <p class="macho-form-help">Applies through the end of this day in {{ $timezone }}. Leave empty to keep it until removed.</p>
                    <x-input-error :messages="$discountErrors->get('discount_ends_on')" class="mt-2" />
                </div>
                <x-primary-button>Save discount</x-primary-button>
            </form>

            @if ($discountLabel !== null)
                <form method="POST" action="{{ route('subscribers.discount.remove', $subscriber) }}" class="mt-3">
                    @csrf
                    @method('DELETE')
                    <button type="submit" class="text-sm font-bold text-red-700 hover:text-red-900">Remove discount</button>
                </form>
            @endif
        @endif
    </x-ui.card>
@endif
