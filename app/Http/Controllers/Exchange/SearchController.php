<?php

namespace App\Http\Controllers\Exchange;

use App\Http\Controllers\Controller;
use App\Services\Exchange\GlobalSearch;
use App\Services\Exchange\RecordFilters;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\View\View;

class SearchController extends Controller
{
    public function index(Request $request, TenantContext $tenant, GlobalSearch $search): View
    {
        abort_if($tenant->id() === null, 403);

        $user = $request->user();
        $timezone = RecordFilters::timezone($tenant->account());

        $validator = Validator::make($request->query(), [
            'q' => ['nullable', 'string', 'max:100', 'not_regex:/\x00/'],
        ], [
            'q.not_regex' => 'The search contains characters that cannot be used.',
        ], ['q' => 'search']);

        $term = $validator->fails() ? '' : trim((string) ($validator->validated()['q'] ?? ''));

        return view('exchange.search', [
            'term' => $term,
            'problem' => $validator->errors()->first('q') ?: null,
            'groups' => $search->groups($user),
            'results' => $term === '' ? [] : $search->search($user, $term, $timezone),
            'limit' => $search->limit(),
            'timezone' => $timezone,
        ]);
    }
}
