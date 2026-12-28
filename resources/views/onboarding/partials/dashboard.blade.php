@can('workspace.manage')
    @if (auth()->user()->account_id !== null && \Illuminate\Support\Facades\Route::has('getting-started.index'))
        <x-ui.card data-onboarding-link>
            <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
                <div>
                    <p class="macho-section-title">ISP billing</p>
                    <h3 class="mt-1 text-base font-bold text-slate-950">Get your first paid subscriber</h3>
                    <p class="mt-1 text-sm text-slate-600">Work through the launch checklist, from your first package to a test payment.</p>
                </div>
                <a href="{{ route('getting-started.index') }}" class="macho-primary-action shrink-0">Open launch checklist</a>
            </div>
        </x-ui.card>
    @endif
@endcan
