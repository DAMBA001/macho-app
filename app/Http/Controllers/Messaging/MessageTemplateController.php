<?php

namespace App\Http\Controllers\Messaging;

use App\Enums\MessageEvent;
use App\Http\Controllers\Controller;
use App\Services\Messaging\ExpiryReminders;
use App\Services\Messaging\MessageTemplates;
use App\Services\Messaging\TemplateRenderer;
use App\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class MessageTemplateController extends Controller
{
    public function __construct(
        private readonly MessageTemplates $templates,
        private readonly ExpiryReminders $reminders,
        private readonly TenantContext $tenant,
    ) {}

    public function index(TemplateRenderer $renderer): View
    {
        $account = $this->tenant->account();
        $sample = [
            'company' => $account->displayName(),
            'name' => 'Jane',
            'account_number' => 'SUB-000001',
            'username' => 'jane',
            'package' => 'Home 10 Mbps',
            'expires_at' => $this->templates->time(now()->addDay(), $account),
            'support_phone' => $account->support_phone ?? $account->phone ?? '+256700000000',
            'amount' => $account->currency.' 50,000',
            'reference' => 'PAY-0001',
            'voucher_code' => 'ABCD1234',
            'password' => '********',
            'invoice_number' => 'INV-000001',
            'due_at' => $this->templates->time(now()->addDays(3), $account),
        ];

        $items = [];

        foreach ($this->templates->events() as $event) {
            $template = $this->templates->for($event);
            $items[] = [
                'event' => $event->value,
                'label' => config("messaging.templates.{$event->value}.label"),
                'description' => config("messaging.templates.{$event->value}.description"),
                'body' => $template->body,
                'default' => config("messaging.templates.{$event->value}.body"),
                'enabled' => (bool) $template->is_enabled,
                'variables' => $this->templates->variables($event),
                'preview' => $renderer->render($template->body, $sample),
            ];
        }

        return view('messaging.templates', [
            'templates' => $items,
            'reminderHours' => $this->reminders->hours($account)[0] ?? 0,
        ]);
    }

    public function update(Request $request, string $event): RedirectResponse
    {
        $type = MessageEvent::tryFrom($event);
        abort_unless($type !== null && $this->templates->supports($type), 404);

        $data = $request->validateWithBag($event, [
            'body' => ['required', 'string', 'max:'.(int) config('messaging.max_body_length')],
            'is_enabled' => ['nullable', 'boolean'],
        ]);

        try {
            $this->templates->save($type, $data['body'], $request->boolean('is_enabled'));
        } catch (ValidationException $exception) {
            throw $exception->errorBag($event)->redirectTo(route('messages.templates.index').'#'.$event);
        }

        return redirect()->to(route('messages.templates.index').'#'.$event)
            ->with('success', config("messaging.templates.{$event}.label").' template saved.');
    }

    public function reminders(Request $request): RedirectResponse
    {
        $data = $request->validateWithBag('reminders', [
            'reminder_hours' => ['required', 'integer', 'min:0', 'max:'.(int) config('messaging.reminders.max_hours')],
        ]);

        $this->reminders->update((int) $data['reminder_hours']);

        return redirect()->route('messages.templates.index')->with('success', 'Reminder timing saved.');
    }
}
