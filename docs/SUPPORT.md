# Tickets and leads

The support module tracks customer support tickets and prospective customers.

## Pages

| Route | Permission | Purpose |
| --- | --- | --- |
| `tickets.index`, `tickets.show` | `tickets.view` | List and view tickets |
| `tickets.create`, `tickets.store`, `tickets.update`, `tickets.comments.store` | `tickets.manage` | Open, update and comment on tickets |
| `leads.index`, `leads.show` | `leads.view` | List and view leads |
| `leads.create`, `leads.store`, `leads.edit`, `leads.update` | `leads.manage` | Add and edit leads |
| `leads.convert` | `leads.manage` and `subscribers.create` | Create a subscriber from a lead |
| `leads.link` | `leads.manage` and `subscribers.view` | Link a lead to an existing subscriber |

`/tickets?subscriber_id=<id>` lists one subscriber's tickets. The list also filters by search, status, priority, category and assignee.

## Tickets

- Numbers come from the `ticket` sequence with the `TKT-` prefix, such as `TKT-000001`.
- `TicketService::open` accepts `subject`, `description`, `category`, `priority`, `assigned_to` and `due_at`. Sources other than `console` need a subscriber and keep only `subject`, `description` and `category`.
- Categories are the keys in `config/support.php`. Other values up to 32 characters are stored as given.
- A new ticket without a due date gets one based on its priority. An active ticket past `due_at` is highlighted as overdue.
- Resolving a ticket requires a resolution. `resolved_at` is set on resolve or close and cleared when the ticket is reopened.
- Assignees must be active staff of the same workspace.
- Invalid input raises `ValidationException`.

## Comments

- Staff add public replies or internal notes. Internal notes have `is_internal` set.
- Subscriber-facing pages must read `Ticket::publicComments()` or `TicketComment::visibleToSubscriber()`.
- `TicketService::replyAsSubscriber` stores a public comment on the subscriber's own ticket and reopens a resolved ticket. Another subscriber's ticket fails on `ticket`. A closed ticket fails on `body`.

## Leads

- Leads move through `new`, `contacted`, `qualified`, `survey` and `lost`, with an owner, source, interested package and next action.
- `converted` is reached only by converting or linking. A converted lead cannot be converted or linked again.
- Conversion calls `SubscriberService::create` with the lead's contact details and the chosen type and package. Only unarchived `live` or `hidden` packages can be chosen.
- Phone numbers are stored in E.164.

Deleted subscribers remain visible on tickets, comments and leads.

## Settings

| Variable | Default | Meaning |
| --- | --- | --- |
| `SUPPORT_DEFAULT_DUE_DATES` | `true` | Give new tickets a due date when none is set |
| `SUPPORT_DUE_HOURS_URGENT` | `4` | Hours until an urgent ticket is due |
| `SUPPORT_DUE_HOURS_HIGH` | `12` | Hours until a high priority ticket is due |
| `SUPPORT_DUE_HOURS_NORMAL` | `24` | Hours until a normal ticket is due |
| `SUPPORT_DUE_HOURS_LOW` | `72` | Hours until a low priority ticket is due |
