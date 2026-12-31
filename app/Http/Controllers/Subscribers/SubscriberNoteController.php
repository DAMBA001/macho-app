<?php

namespace App\Http\Controllers\Subscribers;

use App\Http\Controllers\Controller;
use App\Models\Subscriber;
use App\Services\Subscribers\SubscriberNotes;
use App\Services\Subscribers\SubscriberProfile;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class SubscriberNoteController extends Controller
{
    public function store(Request $request, Subscriber $subscriber, SubscriberNotes $notes): RedirectResponse
    {
        $back = SubscriberProfile::url($subscriber, 'notes');

        try {
            $data = $request->validate([
                'body' => ['required', 'string', 'max:'.SubscriberNotes::maxLength()],
            ], [
                'body.required' => 'Write a note first.',
            ]);

            $notes->add($subscriber, $request->user(), $data['body']);
        } catch (ValidationException $e) {
            throw $e->errorBag('notes')->redirectTo($back);
        }

        return redirect()->to($back)->with('success', 'Note added.');
    }
}
