<?php

namespace Tests\Feature\Admin;

use Illuminate\Support\Facades\DB;

/** Editing a ticket and its messages (Admin\TicketApiController::update / updateMessage). */
class TicketEditTest extends AdminTestCase
{
    private function ticket(int $userId, array $attrs = []): int
    {
        return DB::table('tickets')->insertGetId($attrs + ['user_id' => $userId, 'subject' => 'عنوان اول', 'service' => '1', 'status' => 'User-Ticket',
            'new_for_admin' => 0, 'new_for_user' => 0, 'created_at' => '2026-01-01 10:00:00', 'updated_at' => '2026-01-01 10:00:00']);
    }

    private function message(int $ticketId, array $attrs = []): int
    {
        return DB::table('ticket_details')->insertGetId($attrs + ['ticket_id' => $ticketId, 'type' => 'user', 'detail' => 'متن اول', 'created_at' => now()]);
    }

    public function test_ticket_fields_are_edited_and_logged_without_moving_it(): void
    {
        $this->actingAsAdmin();
        $user = $this->user();
        $id = $this->ticket($user->id);
        $order = $this->order($user);
        $foreign = $this->order($this->user());
        $url = "/admin/api/tickets/$id/edit";

        $this->postJson($url, ['subject' => '', 'department' => '9'])->assertStatus(422)->assertJsonValidationErrors(['subject', 'department']);
        $this->postJson($url, ['subject' => 'x', 'department' => '1', 'order_id' => $foreign])->assertStatus(422)->assertJsonValidationErrors('order_id');
        $this->assertSame('عنوان اول', DB::table('tickets')->where('id', $id)->value('subject'));

        $this->postJson($url, ['subject' => 'عنوان دوم', 'department' => '4', 'order_id' => $order])->assertOk();
        $t = DB::table('tickets')->find($id);
        $this->assertSame(['عنوان دوم', '4', $order], [$t->subject, $t->service, (int) $t->order_id]);
        $this->assertSame(['User-Ticket', 0, '2026-01-01 10:00:00'], [$t->status, (int) $t->new_for_user, $t->updated_at]);

        $this->postJson($url, ['subject' => 'عنوان دوم', 'department' => '4', 'order_id' => $order])->assertOk(); // nothing changed: not logged
        $edits = $this->getJson("/admin/api/tickets/$id")->assertJsonPath('ticket.departmentValue', '4')->assertJsonCount(1, 'edits')->json('edits.0.changes');
        $this->assertSame(['عنوان: از «عنوان اول» به «عنوان دوم»', 'دپارتمان: از سفارشات به حسابداری', "سفارش: از — به #$order"], $edits);
    }

    public function test_message_edit_keeps_the_first_text_and_reaches_the_customer(): void
    {
        $this->actingAsAdmin();
        $user = $this->user();
        $id = $this->ticket($user->id);
        $message = $this->message($id);
        $withFile = $this->message($id, ['type' => 'admin', 'file' => 'tickets/x.png']);
        $elsewhere = $this->message($this->ticket($user->id));

        $this->postJson("/admin/api/tickets/$id/messages/$message", ['message' => ' '])->assertStatus(422)->assertJsonValidationErrors('message');
        $this->postJson("/admin/api/tickets/$id/messages/$elsewhere", ['message' => 'x'])->assertNotFound();
        $this->postJson("/admin/api/tickets/$id/messages/$withFile", ['message' => ''])->assertOk();

        $this->postJson("/admin/api/tickets/$id/messages/$message", ['message' => 'متن دوم'])->assertOk();
        $this->postJson("/admin/api/tickets/$id/messages/$message", ['message' => 'متن سوم'])->assertOk();
        $this->getJson("/admin/api/tickets/$id")->assertJsonPath('messages.0.text', 'متن سوم')
            ->assertJsonPath('messages.0.edited.original', 'متن اول')->assertJsonPath('messages.0.from', 'user');
        $this->assertSame([0, '2026-01-01 10:00:00'], array_values((array) DB::table('tickets')->where('id', $id)->first(['new_for_user', 'updated_at'])));

        // The customer's panel shows the new text and nothing of the old one.
        $this->actingAs($user, 'user');
        $panel = $this->getJson('/api/v1/storefront/account/panel')->assertOk()->json('data.tickets');
        $this->assertStringNotContainsString('متن اول', json_encode(collect($panel)->firstWhere('id', $id), JSON_UNESCAPED_UNICODE));
    }

    public function test_emoji_is_saved_in_subject_replies_edits_and_the_original_text(): void
    {
        $this->actingAsAdmin();
        $id = $this->ticket($this->user()->id);
        $message = $this->message($id);

        $this->postJson("/admin/api/tickets/$id/edit", ['subject' => 'ممنون 🙏', 'department' => '1'])->assertOk();
        $this->postJson("/admin/api/tickets/$id/reply", ['message' => 'انجام شد ✅🎉'])->assertOk();
        DB::table('ticket_details')->where('id', $message)->update(['detail' => 'سلام 😀']);
        $this->postJson("/admin/api/tickets/$id/messages/$message", ['message' => 'سلام 👨‍👩‍👧'])->assertOk();

        $this->getJson("/admin/api/tickets/$id")->assertJsonPath('ticket.subject', 'ممنون 🙏')
            ->assertJsonPath('messages.0.text', 'سلام 👨‍👩‍👧')->assertJsonPath('messages.0.edited.original', 'سلام 😀')
            ->assertJsonPath('messages.1.text', 'انجام شد ✅🎉');
    }

    public function test_editing_needs_the_tickets_permission(): void
    {
        $id = $this->ticket($this->user()->id);
        $message = $this->message($id);
        $this->actingAsAdmin($this->admin(false));
        $this->postJson("/admin/api/tickets/$id/edit", ['subject' => 'x', 'department' => '1'])->assertForbidden();
        $this->postJson("/admin/api/tickets/$id/messages/$message", ['message' => 'x'])->assertForbidden();
    }
}
