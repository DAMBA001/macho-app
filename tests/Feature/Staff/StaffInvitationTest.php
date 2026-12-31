<?php

namespace Tests\Feature\Staff;

use App\Models\AuditLog;
use App\Models\StaffInvitation;
use App\Models\User;
use App\Notifications\PlatformMailNotification;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Tests\TestCase;

class StaffInvitationTest extends TestCase
{
    use CreatesStaff, RefreshDatabase;

    public function test_invitation_stores_only_a_hash_and_is_accepted_once(): void
    {
        Notification::fake();
        [$owner, $account] = $this->workspace();

        $token = $this->invite($owner, 'New.Hire@Example.com', 'support');

        $this->tenant($account);
        $invitation = StaffInvitation::query()->sole();
        $this->assertSame('new.hire@example.com', $invitation->email);
        $this->assertSame(hash('sha256', $token), $invitation->token_hash);
        $this->assertTrue($invitation->expires_at->isFuture());
        $this->assertStringNotContainsString($token, json_encode(AuditLog::query()->get()));
        $this->get(route('team.index'))->assertSee('new.hire@example.com');

        $this->signOut();

        $this->get(route('staff.invitations.show', $token))
            ->assertOk()
            ->assertSee('Join Acme')
            ->assertHeader('Referrer-Policy', 'no-referrer');

        $this->post(route('staff.invitations.accept', $token), [
            ...$this->details(), 'role' => 'owner', 'account_id' => 999, 'email' => 'evil@example.com',
        ])->assertRedirect(route('login'));

        $user = User::query()->where('email', 'new.hire@example.com')->sole();
        $this->assertSame($account->id, $user->account_id);
        $this->assertSame('support', $user->role);
        $this->assertSame('+256700123456', $user->phone);
        $this->assertTrue($user->hasVerifiedEmail());
        $this->assertTrue($user->is_active);

        $this->get(route('staff.invitations.show', $token))->assertGone();
        $this->post(route('staff.invitations.accept', $token), $this->details())->assertGone();

        $this->tenant($account);
        $this->assertNotNull($invitation->fresh()->accepted_at);
        $this->assertTrue(AuditLog::query()->where('action', 'staff.invitation_accepted')->exists());

        $this->post('/login', ['email' => 'new.hire@example.com', 'password' => 'a-strong-password']);
        $this->assertAuthenticatedAs($user);
    }

    public function test_expired_invitations_can_be_resent_or_revoked(): void
    {
        Notification::fake();
        [$owner, $account] = $this->workspace();
        $first = $this->invite($owner, 'hire@example.com', 'viewer');
        $this->tenant($account);
        $invitation = StaffInvitation::query()->sole();

        $this->travel((int) config('staff.invitations.expires_hours') + 1)->hours();
        $this->signOut();
        $this->get(route('staff.invitations.show', $first))->assertGone();

        $this->actingAs($owner)->post(route('team.invitations.resend', $invitation))->assertSessionHas('success');
        $second = $this->lastToken('hire@example.com');
        $this->assertNotSame($first, $second);

        $this->signOut();
        $this->get(route('staff.invitations.show', $first))->assertGone();
        $this->get(route('staff.invitations.show', $second))->assertOk();

        $this->actingAs($owner)->delete(route('team.invitations.destroy', $invitation))->assertSessionHas('success');
        $this->signOut();
        $this->post(route('staff.invitations.accept', $second), $this->details())->assertGone();

        $this->tenant($account);
        $this->assertSame(0, StaffInvitation::query()->count());
        $this->assertTrue(AuditLog::query()->where('action', 'staff.invitation_resent')->exists());
        $this->assertTrue(AuditLog::query()->where('action', 'staff.invitation_revoked')->exists());
    }

    public function test_duplicate_and_existing_emails_are_rejected(): void
    {
        Notification::fake();
        [$owner] = $this->workspace();
        $this->invite($owner, 'hire@example.com', 'viewer');

        foreach (['hire@example.com', $owner->email] as $email) {
            $this->post(route('team.invitations.store'), ['invite_email' => $email, 'invite_role' => 'viewer'])
                ->assertSessionHasErrors('invite_email');
        }
    }

    public function test_invitations_stop_working_when_the_inviter_loses_access(): void
    {
        Notification::fake();
        [$owner, $account] = $this->workspace();
        $admin = $this->staff($account, 'admin');
        $token = $this->invite($admin, 'hire@example.com', 'viewer');

        $this->actingAs($owner)->patch(route('team.update', $admin), ['role' => 'viewer']);
        $this->signOut();
        $this->get(route('staff.invitations.show', $token))->assertGone();
    }

    public function test_signed_in_users_cannot_accept_an_invitation(): void
    {
        Notification::fake();
        [$owner] = $this->workspace();
        $token = $this->invite($owner, 'hire@example.com', 'viewer');

        $this->get(route('staff.invitations.show', $token))->assertStatus(409);
        $this->post(route('staff.invitations.accept', $token), $this->details())->assertStatus(409);
        $this->assertDatabaseMissing('users', ['email' => 'hire@example.com']);
    }

    public function test_a_mail_outage_keeps_the_invitation(): void
    {
        [$owner, $account] = $this->workspace();
        Mail::extend('broken', fn () => new class extends AbstractTransport
        {
            protected function doSend(SentMessage $message): void
            {
                throw new TransportException('SMTP unavailable');
            }

            public function __toString(): string
            {
                return 'broken://';
            }
        });
        config(['mail.mailers.broken' => ['transport' => 'broken'], 'mail.default' => 'broken']);

        $this->actingAs($owner)
            ->post(route('team.invitations.store'), ['invite_email' => 'hire@example.com', 'invite_role' => 'viewer'])
            ->assertSessionHas('error');

        $this->tenant($account);
        $this->assertSame(1, StaffInvitation::query()->count());
    }

    public function test_invitation_actions_need_permission_and_confirmation(): void
    {
        Notification::fake();
        [$owner, $account] = $this->workspace();
        $admin = $this->staff($account, 'admin');
        $viewer = $this->staff($account, 'viewer');
        $this->invite($owner, 'partner@example.com', 'owner');
        $this->tenant($account);
        $invitation = StaffInvitation::query()->sole();

        foreach ($this->actions($invitation) as [$method, $url, $data]) {
            $this->actingAs($viewer)->call($method, $url, $data)->assertForbidden();
            $this->actingAs($admin)->call($method, $url, $data)->assertForbidden();
            $this->actingAs($owner)->withoutPasswordConfirmation()
                ->call($method, $url, $data)
                ->assertRedirect(route('password.confirm'));
        }

        $this->assertSame(1, StaffInvitation::query()->count());
    }

    public function test_other_accounts_invitations_are_hidden(): void
    {
        Notification::fake();
        [$owner] = $this->workspace();
        [$otherOwner, $otherAccount] = $this->workspace('Other');
        $this->invite($otherOwner, 'theirs@example.com', 'viewer');
        $this->tenant($otherAccount);
        $invitation = StaffInvitation::query()->sole();
        $this->signOut();

        $this->actingAs($owner);
        $this->get(route('team.index'))->assertDontSee('theirs@example.com');
        $this->post(route('team.invitations.resend', $invitation->id))->assertNotFound();
        $this->delete(route('team.invitations.destroy', $invitation->id))->assertNotFound();

        $this->tenant($otherAccount);
        $this->assertNotNull($invitation->fresh());
    }

    private function actions(StaffInvitation $invitation): array
    {
        return [
            ['POST', route('team.invitations.store'), ['invite_email' => 'x@example.com', 'invite_role' => 'owner']],
            ['POST', route('team.invitations.resend', $invitation), []],
            ['DELETE', route('team.invitations.destroy', $invitation), []],
        ];
    }

    private function invite(User $actor, string $email, string $role): string
    {
        $this->actingAs($actor)
            ->post(route('team.invitations.store'), ['invite_email' => $email, 'invite_role' => $role])
            ->assertRedirect(route('team.index'))
            ->assertSessionHas('success');

        return $this->lastToken(strtolower($email));
    }

    private function lastToken(string $email): string
    {
        $url = null;
        Notification::assertSentOnDemand(PlatformMailNotification::class, function ($notification, $channels, $notifiable) use ($email, &$url) {
            if ($notifiable->routes['mail'] !== $email) {
                return false;
            }
            $url = $notification->message->actionUrl;

            return true;
        });

        return basename(parse_url($url, PHP_URL_PATH));
    }

    private function signOut(): void
    {
        Auth::forgetGuards();
        $this->flushSession();
        app(TenantContext::class)->set(null);
    }

    private function details(): array
    {
        return [
            'name' => 'New Hire',
            'phone' => '0700123456',
            'password' => 'a-strong-password',
            'password_confirmation' => 'a-strong-password',
        ];
    }
}
