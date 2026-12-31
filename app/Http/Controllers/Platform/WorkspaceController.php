<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Services\Platform\WorkspaceDirectory;
use App\Services\Platform\WorkspaceSuspension;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class WorkspaceController extends Controller
{
    public function __construct(
        private readonly WorkspaceDirectory $directory,
        private readonly WorkspaceSuspension $suspension,
    ) {}

    public function index(Request $request): View
    {
        $search = $request->query('q');
        $search = is_string($search) ? mb_substr(trim($search), 0, 100) : '';
        $workspaces = $this->directory->paginate($search);
        $admin = $request->user();

        return view('platform.index', [
            'workspaces' => $workspaces,
            'summaries' => $this->directory->summaries($workspaces->items()),
            'search' => $search,
            'isOwn' => fn (Account $workspace) => $this->suspension->isOwnWorkspace($workspace, $admin),
        ]);
    }

    public function confirmSuspend(Request $request, int $workspace): View|RedirectResponse
    {
        $account = $this->directory->find($workspace);

        if ($this->suspension->isOwnWorkspace($account, $request->user())) {
            return $this->refuse('You cannot suspend your own workspace.');
        }

        if ($account->status === WorkspaceSuspension::SUSPENDED) {
            return $this->refuse('This workspace is already suspended.');
        }

        return $this->form($account, 'suspend');
    }

    public function suspend(Request $request, int $workspace): RedirectResponse
    {
        $account = $this->directory->find($workspace);
        $this->suspension->suspend($account, $request->user(), $this->reason($request));

        return redirect()->route('platform.index')->with('success', $account->company_name.' was suspended.');
    }

    public function confirmRestore(int $workspace): View|RedirectResponse
    {
        $account = $this->directory->find($workspace);

        if ($account->status !== WorkspaceSuspension::SUSPENDED) {
            return $this->refuse('This workspace is not suspended.');
        }

        return $this->form($account, 'restore', [
            'restoreStatus' => $this->suspension->restoreStatus($account),
            'suspension' => $this->suspension->suspension($account),
        ]);
    }

    public function restore(Request $request, int $workspace): RedirectResponse
    {
        $account = $this->directory->find($workspace);
        $restored = $this->suspension->restore($account, $this->reason($request));

        return redirect()->route('platform.index')
            ->with('success', $account->company_name.' was restored to '.$restored->status.'.');
    }

    /** @param  array<string, mixed>  $extra */
    private function form(Account $account, string $action, array $extra = []): View
    {
        return view('platform.status', [
            'account' => $account,
            'summary' => $this->directory->summaries([$account])[$account->getKey()],
            'action' => $action,
            'maxReason' => (int) config('platform.max_reason', 500),
            ...$extra,
        ]);
    }

    private function reason(Request $request): string
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'max:'.(int) config('platform.max_reason', 500)],
        ]);

        return trim($data['reason']);
    }

    private function refuse(string $message): RedirectResponse
    {
        return redirect()->route('platform.index')->with('error', $message);
    }
}
