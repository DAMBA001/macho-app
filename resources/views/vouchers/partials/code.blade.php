@can('vouchers.manage')
    <span class="font-mono font-semibold tracking-wide break-all">{{ $voucher->code }}</span>
@else
    <span class="font-mono text-slate-500" aria-label="Hidden code">{{ $voucher->maskedCode() }}</span>
@endcan
