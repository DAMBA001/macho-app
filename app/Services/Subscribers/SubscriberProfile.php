<?php

namespace App\Services\Subscribers;

use App\Enums\Permission;
use App\Models\Subscriber;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Route;

/** The record tabs on a subscriber's profile page. */
class SubscriberProfile
{
    private const TABS = [
        'sessions' => ['Sessions', Permission::SessionsView, 'sessions.index'],
        'payments' => ['Payments', Permission::PaymentsView, 'payments.index'],
        'invoices' => ['Invoices', Permission::InvoicesView, 'invoices.index'],
        'messages' => ['Messages', Permission::MessagesView, 'messages.index'],
        'notes' => ['Notes', Permission::SubscribersView, null],
    ];

    /**
     * @return array{tabs: array<string, array{label: string, count: int, href: string}>, active: ?string, records: ?LengthAwarePaginator, more: ?string}
     */
    public function for(Subscriber $subscriber, User $viewer, mixed $requested): array
    {
        $allowed = array_filter(self::TABS, fn (array $tab) => $viewer->can($tab[1]->value));

        if ($allowed === []) {
            return ['tabs' => [], 'active' => null, 'records' => null, 'more' => null];
        }

        $active = is_string($requested) && isset($allowed[$requested]) ? $requested : array_key_first($allowed);

        $subscriber->loadCount(array_keys($allowed));

        $tabs = [];
        foreach ($allowed as $key => [$label]) {
            $tabs[$key] = [
                'label' => $label,
                'count' => (int) $subscriber->getAttribute($key.'_count'),
                'href' => self::url($subscriber, $key),
            ];
        }

        $route = $allowed[$active][2];
        $params = ['subscriber_id' => $subscriber->id] + ($active === 'sessions' ? ['state' => 'all'] : []);

        return [
            'tabs' => $tabs,
            'active' => $active,
            'records' => $this->records($subscriber, $active)
                ->paginate(max(1, (int) config('subscribers.profile.per_page', 10)))
                ->appends(['tab' => $active])
                ->fragment('profile'),
            'more' => $route !== null && Route::has($route) ? route($route, $params) : null,
        ];
    }

    public static function url(Subscriber $subscriber, string $tab): string
    {
        return route('subscribers.show', [$subscriber, 'tab' => $tab]).'#profile';
    }

    private function records(Subscriber $subscriber, string $tab): HasMany
    {
        $query = $subscriber->{$tab}()->where('account_id', $subscriber->account_id);

        return match ($tab) {
            'sessions' => $query->with('router')->latest('started_at')->latest('id'),
            'payments', 'invoices' => $query->with('package')->latest('created_at')->latest('id'),
            'messages' => $query->with('integration')->latest('created_at')->latest('id'),
            'notes' => $query->with('user')->latest('created_at')->latest('id'),
        };
    }
}
