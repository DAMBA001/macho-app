{{-- Expects $brand, $number, $subscriber, $facts, $rows, $totals and $notes. --}}
<div class="space-y-6">
    @include('invoicing.partials.brand', ['title' => 'Invoice', 'number' => $number])

    <div class="grid gap-6 sm:grid-cols-2">
        <div class="min-w-0">
            <h4 class="text-xs font-bold uppercase tracking-wide text-slate-500">Billed to</h4>
            @if ($subscriber)
                <p class="mt-1 font-bold text-slate-950 break-words">
                    @if (! $subscriber->trashed() && auth()->user()->can('subscribers.view'))
                        <a href="{{ route('subscribers.show', $subscriber) }}" class="macho-inline-link">{{ $subscriber->name }}</a>
                    @else
                        {{ $subscriber->name }}{{ $subscriber->trashed() ? ' (deleted)' : '' }}
                    @endif
                </p>
                <p class="text-sm text-slate-600">Account {{ $subscriber->account_number }}</p>
                @foreach (array_filter([$subscriber->phone, $subscriber->email, $subscriber->address]) as $line)
                    <p class="text-sm text-slate-600 break-words">{{ $line }}</p>
                @endforeach
            @else
                <p class="mt-1 text-sm text-slate-500">No subscriber linked</p>
            @endif
        </div>
        <dl class="grid grid-cols-2 gap-3 text-sm">
            @foreach ($facts as $label => $value)
                <div class="min-w-0">
                    <dt class="text-xs font-bold uppercase tracking-wide text-slate-500">{{ $label }}</dt>
                    <dd class="mt-1 text-slate-900 break-words">{{ $value }}</dd>
                </div>
            @endforeach
        </dl>
    </div>

    @if ($rows === [])
        <p class="text-sm text-slate-500">This invoice has no line items.</p>
    @else
        <div class="macho-table macho-table-stacked">
            <table class="w-full">
                <thead>
                    <tr>
                        <th>Description</th>
                        <th class="text-right">Qty</th>
                        <th class="text-right">Unit price</th>
                        <th class="text-right">Amount</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($rows as $row)
                        <tr>
                            <td data-label="Description" class="break-words">{{ $row['description'] }}</td>
                            <td data-label="Qty" class="text-right">{{ $row['quantity'] }}</td>
                            <td data-label="Unit price" class="whitespace-nowrap text-right">{{ $row['unit']->format() }}</td>
                            <td data-label="Amount" class="whitespace-nowrap text-right font-bold">{{ $row['total']->format() }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    <dl class="ml-auto w-full max-w-sm space-y-2 text-sm">
        @foreach ($totals as $label => [$amount, $strong])
            <div @class(['flex justify-between gap-4', 'border-t border-slate-200 pt-2 text-base font-black text-slate-950' => $strong, 'text-slate-600' => ! $strong])>
                <dt>{{ $label }}</dt>
                <dd class="whitespace-nowrap">{{ $amount->format() }}</dd>
            </div>
        @endforeach
    </dl>

    @if ($notes)
        <div>
            <h4 class="text-xs font-bold uppercase tracking-wide text-slate-500">Notes</h4>
            <p class="mt-2 whitespace-pre-line break-words text-sm text-slate-700">{{ $notes }}</p>
        </div>
    @endif

    @include('invoicing.partials.terms')
</div>
