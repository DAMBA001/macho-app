<?php

use App\Services\Workspace\WorkspaceSlug;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $slugs = new WorkspaceSlug;

        DB::table('accounts')
            ->where(fn ($query) => $query->whereNull('slug')->orWhere('slug', ''))
            ->select(['id', 'company_name'])
            ->chunkById(500, function ($accounts) use ($slugs): void {
                foreach ($accounts as $account) {
                    DB::table('accounts')
                        ->where('id', $account->id)
                        ->update(['slug' => $slugs->generate((string) $account->company_name)]);
                }
            });
    }

    public function down(): void
    {
        // Slugs are kept; backfilled ones cannot be told apart from the rest.
    }
};
