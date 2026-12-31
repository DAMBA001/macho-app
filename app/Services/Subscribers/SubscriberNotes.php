<?php

namespace App\Services\Subscribers;

use App\Contracts\AuditLogger;
use App\Models\Subscriber;
use App\Models\SubscriberNote;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SubscriberNotes
{
    public function __construct(
        private readonly TenantContext $tenant,
        private readonly AuditLogger $audit,
    ) {}

    public static function maxLength(): int
    {
        return max(1, (int) config('subscribers.profile.note_max_length', 2000));
    }

    public function add(Subscriber $subscriber, User $author, string $body): SubscriberNote
    {
        $body = trim($body);
        $max = self::maxLength();

        if ($body === '' || mb_strlen($body) > $max) {
            throw ValidationException::withMessages(['body' => "Enter a note of up to {$max} characters."]);
        }

        return DB::transaction(function () use ($subscriber, $author, $body): SubscriberNote {
            $locked = Subscriber::query()
                ->where('account_id', $this->tenant->require())
                ->lockForUpdate()
                ->findOrFail($subscriber->getKey());

            $note = SubscriberNote::query()->create([
                'account_id' => $locked->account_id,
                'subscriber_id' => $locked->id,
                'user_id' => $author->id,
                'body' => $body,
            ]);

            $this->audit->record('subscriber.note_added', $locked, new: ['note' => $body], context: ['subscriber_note_id' => $note->id]);

            return $note;
        });
    }
}
