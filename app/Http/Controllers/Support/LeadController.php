<?php

namespace App\Http\Controllers\Support;

use App\Enums\LeadStage;
use App\Enums\Permission;
use App\Enums\SubscriberType;
use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\Lead;
use App\Models\MikrotikDevice;
use App\Models\Package;
use App\Models\Subscriber;
use App\Services\Subscribers\BindingException;
use App\Services\Subscribers\SubscriberActionException;
use App\Services\Support\LeadManager;
use App\Services\Support\SupportWorkspace;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class LeadController extends Controller
{
    private const TYPES = [SubscriberType::Pppoe, SubscriberType::Hotspot, SubscriberType::Binding];

    public function __construct(
        private readonly LeadManager $leads,
        private readonly SupportWorkspace $workspace,
    ) {}

    public function index(): View
    {
        $account = $this->workspace->account();

        return view('support.leads.index', [
            'leads' => Lead::query()->with(['assignee', 'subscriber', 'package'])->latest('id')->paginate((int) config('support.per_page')),
            'timezone' => $this->workspace->timezone($account),
        ]);
    }

    public function create(): View
    {
        return view('support.leads.form', $this->formData(null));
    }

    public function store(Request $request): RedirectResponse
    {
        $lead = $this->leads->create($this->input($request, $this->workspace->account(), null));

        return redirect()->route('leads.show', $lead)->with('success', "Lead {$lead->name} added.");
    }

    public function show(Request $request, Lead $lead): View
    {
        $account = $this->workspace->account();
        $lead->load(['assignee', 'subscriber', 'package']);
        $user = $request->user();

        $open = ! $lead->isConverted() && $user->can(Permission::LeadsManage->value);
        $canConvert = $open && $user->can(Permission::SubscribersCreate->value);
        $canLink = $open && $user->can(Permission::SubscribersView->value);

        $match = $canLink ? Subscriber::query()->where('phone', $lead->phone)->orderBy('id')->first() : null;
        $selectedId = $request->old('subscriber_id');
        $selected = $canLink && is_numeric($selectedId) && strlen((string) $selectedId) <= 18 ? Subscriber::query()->find((int) $selectedId) : $match;

        return view('support.leads.show', [
            'lead' => $lead,
            'timezone' => $this->workspace->timezone($account),
            'canConvert' => $canConvert,
            'canLink' => $canLink,
            'types' => self::TYPES,
            'packageOptions' => $canConvert ? $this->packageOptions($account) : [],
            'routers' => $canConvert ? MikrotikDevice::query()->orderBy('name')->get(['id', 'name']) : collect(),
            'subscribers' => $canLink ? $this->workspace->subscriberOptions($account, $selected) : collect(),
            'match' => $match,
        ]);
    }

    public function edit(Lead $lead): View
    {
        return view('support.leads.form', $this->formData($lead->load(['assignee', 'package'])));
    }

    public function update(Request $request, Lead $lead): RedirectResponse
    {
        $this->leads->update($lead, $this->input($request, $this->workspace->account(), $lead));

        return redirect()->route('leads.show', $lead)->with('success', 'Lead updated.');
    }

    public function convert(Request $request, Lead $lead): RedirectResponse
    {
        $fields = ['type', 'package_id', 'mikrotik_device_id', 'username', 'mac_address', 'static_ip'];

        try {
            $subscriber = $this->leads->convert($lead, $request->only($fields));
        } catch (ValidationException $e) {
            return redirect()->route('leads.show', $lead)->withErrors($e->errors(), 'convert')->withInput($request->only($fields));
        } catch (SubscriberActionException|BindingException $e) {
            return redirect()->route('leads.show', $lead)->withErrors(['lead' => $e->getMessage()], 'convert')->withInput($request->only($fields));
        }

        return redirect()->route('leads.show', $lead)->with('success', "{$lead->name} is now subscriber {$subscriber->account_number}.");
    }

    public function link(Request $request, Lead $lead): RedirectResponse
    {
        try {
            $data = $request->validate(['subscriber_id' => ['required', 'integer', 'min:1']], [
                'subscriber_id.required' => 'Choose the subscriber to link.',
            ]);

            $subscriber = $this->workspace->subscriber($this->workspace->account(), $data['subscriber_id']);
            $this->leads->link($lead, $subscriber);
        } catch (ValidationException $e) {
            return redirect()->route('leads.show', $lead)->withErrors($e->errors(), 'link')->withInput($request->only(['subscriber_id']));
        }

        return redirect()->route('leads.show', $lead)->with('success', "Lead linked to {$subscriber->name}.");
    }

    /** @return array<string, mixed> */
    private function input(Request $request, Account $account, ?Lead $lead): array
    {
        $data = $request->validate(['next_action_at' => $this->workspace->localDateRules()]);
        $attributes = $request->only(LeadManager::FIELDS);

        if (array_key_exists('next_action_at', $attributes)) {
            $attributes['next_action_at'] = $this->workspace->fromLocal($account, $data['next_action_at'] ?? null, $lead?->next_action_at);
        }

        return $attributes;
    }

    /** @return array<string, mixed> */
    private function formData(?Lead $lead): array
    {
        $account = $this->workspace->account();
        $packages = $this->workspace->packages($account);

        if ($lead?->package !== null && ! $packages->contains('id', $lead->package->id)) {
            $packages->prepend($lead->package);
        }

        return [
            'lead' => $lead,
            'stages' => $lead?->isConverted() ? [LeadStage::Converted] : LeadManager::pipelineStages(),
            'staff' => $this->workspace->staff($account, $lead?->assignee),
            'packages' => $packages,
            'sources' => (array) config('support.leads.sources'),
            'timezone' => $this->workspace->timezone($account),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function packageOptions(Account $account): array
    {
        return $this->workspace->packages($account)->map(fn (Package $package) => [
            'id' => (string) $package->id,
            'label' => $package->name.' · '.$package->price()->format().' / '.$package->duration_value.' '.Str::plural($package->duration_unit->value, $package->duration_value),
            'types' => collect(self::TYPES)->filter(fn (SubscriberType $type) => $package->supports($type))->map(fn (SubscriberType $type) => $type->value)->values()->all(),
            'routers' => $package->routers->map(fn (MikrotikDevice $router) => (string) $router->id)->values()->all(),
        ])->values()->all();
    }
}
