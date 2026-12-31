<?php

namespace App\Http\Controllers\Portal;

use App\Contracts\TicketService;
use App\Models\TicketComment;
use App\Services\Portal\PortalAudit;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class TicketController extends PortalController
{
    private const FIELDS = ['subject', 'description', 'category'];

    public function __construct(private readonly PortalAudit $audit) {}

    public function index(Request $request): View
    {
        return view('portal.tickets', [
            'tickets' => $this->portal($request)->tickets()->latest('id')->paginate((int) config('portal.per_page', 15)),
        ]);
    }

    public function create(): View
    {
        return view('portal.ticket-create', ['categories' => $this->categories()]);
    }

    public function store(Request $request, TicketService $tickets): RedirectResponse
    {
        $portal = $this->portal($request);
        $back = $portal->url('tickets.create');

        $data = $this->validated($request, $back, [
            'subject' => ['required', 'string', 'max:'.(int) config('portal.tickets.subject_max', 150)],
            'description' => ['required', 'string', 'max:'.(int) config('portal.tickets.body_max', 5000)],
            'category' => ['nullable', 'string', Rule::in(array_keys($this->categories()))],
        ], [
            'subject.required' => 'Give your request a short subject.',
            'description.required' => 'Describe what you need help with.',
        ]);

        if ($data instanceof RedirectResponse) {
            return $data;
        }

        try {
            $ticket = $tickets->open(array_filter([
                'subject' => trim($data['subject']),
                'description' => trim($data['description']),
                'category' => $data['category'] ?? null,
            ], fn ($value) => $value !== null), $portal->subscriber(), 'portal');
        } catch (ValidationException $e) {
            $errors = [];

            foreach ($e->errors() as $field => $messages) {
                $errors[in_array($field, self::FIELDS, true) ? $field : 'ticket'] = $messages;
            }

            return $this->failed($request, $back, $errors, self::FIELDS);
        } catch (DomainException $e) {
            return $this->failed($request, $back, ['ticket' => $e->getMessage()], self::FIELDS);
        }

        $this->audit->record($portal, 'ticket.opened', $ticket, [], ['number' => $ticket->number, 'subject' => $ticket->subject]);

        return $this->to($portal, 'tickets.show', ['ticket' => $ticket->getKey()])
            ->with('portal_status', 'Your request has been sent to support.');
    }

    public function show(Request $request, string $ticket): View
    {
        $portal = $this->portal($request);
        $model = $portal->tickets()->findOrFail((int) $ticket);

        return view('portal.ticket', [
            'ticket' => $model,
            'category' => filled($model->category) ? ($this->categories()[$model->category] ?? $model->category) : null,
            'comments' => TicketComment::query()
                ->where('account_id', $portal->account->getKey())
                ->where('ticket_id', $model->getKey())
                ->where('is_internal', false)
                ->orderBy('created_at')
                ->orderBy('id')
                ->get(),
        ]);
    }

    public function reply(Request $request, string $ticket, TicketService $tickets): RedirectResponse
    {
        $portal = $this->portal($request);
        $model = $portal->tickets()->findOrFail((int) $ticket);
        $back = $portal->url('tickets.show', ['ticket' => $model->getKey()]);

        $data = $this->validated($request, $back, [
            'body' => ['required', 'string', 'max:'.(int) config('portal.tickets.body_max', 5000)],
        ], ['body.required' => 'Write your reply.']);

        if ($data instanceof RedirectResponse) {
            return $data;
        }

        try {
            $comment = $tickets->replyAsSubscriber($model, $portal->subscriber(), trim($data['body']));
        } catch (ValidationException $e) {
            return $this->failed($request, $back, ['body' => $this->firstError($e, 'Your reply could not be sent.')], ['body']);
        } catch (DomainException $e) {
            return $this->failed($request, $back, ['body' => $e->getMessage()], ['body']);
        }

        $this->audit->record($portal, 'ticket.replied', $model, [], [], ['ticket_comment_id' => $comment->getKey()]);

        return redirect()->to($back)->with('portal_status', 'Your reply has been sent.');
    }

    /** @return array<string, string> */
    private function categories(): array
    {
        $categories = [];

        foreach ((array) config('support.tickets.categories', []) as $key => $label) {
            if (is_string($label) && mb_strlen((string) $key) <= 32) {
                $categories[(string) $key] = $label;
            }
        }

        return $categories;
    }
}
