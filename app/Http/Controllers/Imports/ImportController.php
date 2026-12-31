<?php

namespace App\Http\Controllers\Imports;

use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\SubscriberImport;
use App\Services\Imports\ImportCsv;
use App\Services\Imports\ImportValidator;
use App\Services\Imports\SubscriberImporter;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

class ImportController extends Controller
{
    public function __construct(
        private readonly SubscriberImporter $importer,
        private readonly TenantContext $tenant,
    ) {}

    public function create(): View
    {
        $account = $this->account();
        $this->importer->prune();

        return view('imports.create', [
            'recent' => SubscriberImport::query()
                ->where('account_id', $account->id)
                ->with('user')
                ->latest('id')
                ->limit((int) config('imports.recent'))
                ->get(['id', 'account_id', 'user_id', 'status', 'filename', 'total_rows', 'valid_rows', 'created_rows', 'failed_rows', 'created_at']),
            'timezone' => ImportValidator::timezone($account),
            'maxRows' => ImportCsv::maxRows(),
            'maxKilobytes' => ImportCsv::maxKilobytes(),
        ]);
    }

    public function template(ImportCsv $csv): Response
    {
        $this->account();

        return response($csv->template(), 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="subscriber-import-template.csv"',
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->account();

        $request->validate([
            'file' => ['required', 'file', 'extensions:csv', 'max:'.ImportCsv::maxKilobytes()],
        ], [
            'file.required' => 'Choose a CSV file to upload.',
            'file.extensions' => 'Upload a .csv file.',
        ]);

        $import = $this->importer->upload($request->file('file'), $request->user());

        return redirect()->route('imports.show', $import);
    }

    public function show(Request $request, SubscriberImport $import): View
    {
        $account = $this->account();
        $this->importer->prune();
        $import->refresh();

        $filters = $request->validate(['rows' => ['nullable', Rule::in(['all', 'valid', 'invalid'])]]);
        $filter = $filters['rows'] ?? 'all';
        $rows = [];
        $valid = $import->valid_rows;
        $invalid = $import->skipped_rows;

        if ($import->isPreview()) {
            $all = $this->importer->preview($import, $request->user());

            if ($import->isPreview()) {
                $valid = count(array_filter($all, fn (array $row) => $row['errors'] === []));
                $invalid = count($all) - $valid;
                $rows = match ($filter) {
                    'valid' => array_values(array_filter($all, fn (array $row) => $row['errors'] === [])),
                    'invalid' => array_values(array_filter($all, fn (array $row) => $row['errors'] !== [])),
                    default => $all,
                };
            }
        }

        if ($import->hasRun()) {
            $rows = $import->failures ?? [];
            usort($rows, fn (array $a, array $b) => $a['row'] <=> $b['row']);
        }

        return view('imports.show', [
            'import' => $import->load(['user', 'confirmer']),
            'rows' => $this->paginate($rows, $request),
            'filter' => $filter,
            'valid' => $valid,
            'invalid' => $invalid,
            'timezone' => ImportValidator::timezone($account),
            'refreshSeconds' => max(1, (int) config('imports.refresh_seconds')),
        ]);
    }

    public function progress(SubscriberImport $import): JsonResponse
    {
        $this->account();

        return response()->json([
            'status' => $import->status,
            'active' => $import->isActive(),
            'total' => $import->valid_rows,
            'processed' => $import->processed_rows,
            'created' => $import->created_rows,
            'failed' => $import->failed_rows,
            'percent' => $import->percent(),
        ]);
    }

    public function confirm(Request $request, SubscriberImport $import): RedirectResponse
    {
        $this->account();

        if ($this->importer->confirm($import, $request->user())) {
            return redirect()->route('imports.show', $import)->with('success', 'Import started.');
        }

        if ($import->hasRun()) {
            return redirect()->route('imports.show', $import)->with('success', 'This preview was already imported.');
        }

        return redirect()->route('imports.show', $import)
            ->withErrors(['import' => 'This preview is no longer available. Upload the file again.']);
    }

    public function destroy(SubscriberImport $import): RedirectResponse
    {
        $this->account();

        if (! $this->importer->discard($import)) {
            return redirect()->route('imports.show', $import)
                ->withErrors(['import' => 'Only a preview can be discarded.']);
        }

        return redirect()->route('imports.create')->with('success', 'Preview discarded.');
    }

    private function account(): Account
    {
        abort_if($this->tenant->id() === null, 403);

        return $this->tenant->account();
    }

    private function paginate(array $rows, Request $request): LengthAwarePaginator
    {
        $perPage = max(1, (int) config('imports.per_page'));
        $page = max(1, (int) $request->query('page', 1));
        $page = min($page, max(1, (int) ceil(count($rows) / $perPage)));

        return (new LengthAwarePaginator(array_slice($rows, ($page - 1) * $perPage, $perPage), count($rows), $perPage, $page, [
            'path' => $request->url(),
        ]))->withQueryString();
    }
}
