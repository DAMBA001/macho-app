<?php

namespace App\Http\Controllers\Vouchers;

use App\Enums\MessageStatus;
use App\Enums\Permission;
use App\Enums\VoucherStatus;
use App\Http\Controllers\Controller;
use App\Models\Message;
use App\Models\Voucher;
use App\Models\VoucherBatch;
use App\Services\Vouchers\VoucherCodes;
use App\Services\Vouchers\VoucherInventory;
use App\Services\Vouchers\VoucherSms;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class VoucherController extends Controller
{
    use ResolvesVoucherWorkspace;

    public function __construct(private readonly TenantContext $tenant) {}

    public function index(Request $request): View
    {
        $account = $this->tenant->account();

        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::enum(VoucherStatus::class)],
            'package_id' => ['bail', 'nullable', 'integer', 'min:1', 'max:999999999999999999', $this->owned('packages', $account)],
            'batch_id' => ['bail', 'nullable', 'integer', 'min:1', 'max:999999999999999999', $this->owned('voucher_batches', $account)],
        ]);

        $query = Voucher::query()->with(['batch', 'package', 'subscriber']);

        if (filled($filters['status'] ?? null)) {
            $query->withStatus(VoucherStatus::from($filters['status']));
        }

        if (filled($filters['package_id'] ?? null)) {
            $query->where('package_id', $filters['package_id']);
        }

        if (filled($filters['batch_id'] ?? null)) {
            $query->where('voucher_batch_id', $filters['batch_id']);
        }

        // Codes are looked up by POST, so they never appear in URLs or access logs.
        if (filled($search = trim((string) ($filters['q'] ?? '')))) {
            $term = $this->like($search);
            $query->where(fn (Builder $query) => $query
                ->whereHas('batch', fn (Builder $batch) => $batch->whereRaw("LOWER(voucher_batches.name) LIKE ? ESCAPE '!'", [$term]))
                ->orWhereHas('subscriber', fn (Builder $subscriber) => $subscriber->where(fn (Builder $subscriber) => $subscriber
                    ->whereRaw("LOWER(subscribers.name) LIKE ? ESCAPE '!'", [$term])
                    ->orWhereRaw("LOWER(subscribers.account_number) LIKE ? ESCAPE '!'", [$term]))));
        }

        $batches = VoucherBatch::query()->latest('id')->limit(200)->get(['id', 'account_id', 'name']);

        if (filled($filters['batch_id'] ?? null) && ! $batches->contains('id', (int) $filters['batch_id'])) {
            $batches->prepend(VoucherBatch::query()->find($filters['batch_id']));
        }

        return view('vouchers.codes', [
            'vouchers' => $query->latest('id')->paginate((int) config('vouchers.per_page'))->withQueryString(),
            'filters' => $filters,
            'statuses' => VoucherStatus::cases(),
            'packages' => $this->filterPackages($account),
            'batches' => $batches,
            'timezone' => $this->timezone($account),
        ]);
    }

    public function lookup(Request $request, VoucherCodes $codes): RedirectResponse
    {
        $input = $request->input('code');
        $code = is_string($input) ? $codes->normalize($input) : null;
        $voucher = $code === null ? null : Voucher::query()->where('code', $code)->first();

        if ($voucher === null) {
            return redirect()->route('vouchers.codes')->with('error', 'No voucher has that code.');
        }

        return redirect()->route('vouchers.show', $voucher);
    }

    public function show(Request $request, Voucher $voucher, VoucherSms $sms): View
    {
        $voucher->load(['batch.creator', 'package', 'subscriber']);
        $user = $request->user();
        $canSend = $user->can(Permission::VouchersManage->value) && $user->can(Permission::MessagesSend->value);

        return view('vouchers.show', [
            'voucher' => $voucher,
            'canSend' => $canSend,
            'messages' => $canSend ? $sms->sent($voucher) : collect(),
            'submissionToken' => (string) Str::uuid(),
            'timezone' => $this->timezone($this->tenant->account()),
        ]);
    }

    public function destroy(Voucher $voucher, VoucherInventory $inventory): RedirectResponse
    {
        $inventory->deleteVoucher($voucher);

        return redirect()->route('vouchers.batches.show', $voucher->voucher_batch_id)->with('success', 'Voucher deleted.');
    }

    public function send(Request $request, Voucher $voucher, VoucherSms $sms): RedirectResponse
    {
        $data = $request->validate([
            'phone' => ['required', 'string', 'max:32'],
            'submission_token' => ['nullable', 'uuid'],
        ]);

        return $this->sent($voucher, $sms->send($voucher, $data['phone'], $data['submission_token'] ?? null));
    }

    public function resend(Request $request, Voucher $voucher, int $message, VoucherSms $sms): RedirectResponse
    {
        $data = $request->validate(['submission_token' => ['nullable', 'uuid']]);

        return $this->sent($voucher, $sms->resend($voucher, $message, $data['submission_token'] ?? null));
    }

    private function sent(Voucher $voucher, Message $message): RedirectResponse
    {
        $redirect = redirect()->route('vouchers.show', $voucher);

        return $message->status === MessageStatus::Failed
            ? $redirect->with('error', 'The SMS to '.$message->recipient.' could not be delivered.')
            : $redirect->with('success', 'Voucher code sent by SMS to '.$message->recipient.'.');
    }
}
