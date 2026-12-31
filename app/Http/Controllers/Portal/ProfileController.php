<?php

namespace App\Http\Controllers\Portal;

use App\Contracts\SubscriberService;
use App\Services\Portal\PortalAudit;
use App\Services\Subscribers\SubscriberActionException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class ProfileController extends PortalController
{
    private const FIELDS = ['name', 'email', 'address'];

    public function edit(): View
    {
        return view('portal.profile');
    }

    public function update(Request $request, SubscriberService $subscribers, PortalAudit $audit): RedirectResponse
    {
        $portal = $this->portal($request);
        $back = $portal->url('profile');

        $data = $this->validated($request, $back, [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['nullable', 'string', 'email', 'max:255'],
            'address' => ['nullable', 'string', 'max:255'],
        ]);

        if ($data instanceof RedirectResponse) {
            return $data;
        }

        $subscriber = $portal->subscriber();
        $before = $subscriber->only(self::FIELDS);

        try {
            $subscribers->update($subscriber, [
                'name' => $data['name'],
                'email' => $data['email'] ?? null,
                'address' => $data['address'] ?? null,
            ]);
        } catch (ValidationException $e) {
            $errors = [];

            foreach ($e->errors() as $field => $messages) {
                $errors[in_array($field, self::FIELDS, true) ? $field : 'profile'] = $messages;
            }

            return $this->failed($request, $back, $errors, self::FIELDS);
        } catch (SubscriberActionException $e) {
            return $this->failed($request, $back, ['profile' => $e->getMessage()], self::FIELDS);
        }

        $subscriber->refresh();
        $after = $subscriber->only(self::FIELDS);
        $changed = array_keys(array_filter($after, fn ($value, $field) => $value !== $before[$field], ARRAY_FILTER_USE_BOTH));

        if ($changed !== []) {
            $only = array_flip($changed);
            $audit->record($portal, 'profile.updated', $subscriber, array_intersect_key($before, $only), array_intersect_key($after, $only));
        }

        return $this->to($portal, 'profile')->with('portal_status', 'Your profile has been saved.');
    }
}
