<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\InboundMailHelpers;
use Tests\TestCase;

/** Emailed imports: per-scope addresses, SES notification → parse job → inbox, filing to the vault and records. */
class InboundMailTest extends TestCase
{
    use InboundMailHelpers;
    use RefreshDatabase;

    public function test_addresses_receive_parse_and_file_to_the_vault_and_a_record(): void
    {
        $this->useLocalInbound();
        $u = $this->makeUser('owner', 'Example Owner');
        [$ws, , $joint] = $this->makeWorkspace($u);
        $this->signIn($u);

        $addrs = collect($this->getJson($this->wsUrl($ws, 'inbox/addresses'))->assertOk()->json('data.addresses'));
        $this->assertCount(2, $addrs, 'one per scope the member can file to');
        $family = $addrs->firstWhere('scope_id', $joint->id);
        $this->assertMatchesRegularExpression('/^example\+[a-z0-9-]+\+[a-z0-9-]+@legacy\.example\.test$/', $family['address']);
        $this->assertSame(['owner@example.test'], $family['allowed_senders']);
        $this->assertCount(2, $this->getJson($this->wsUrl($ws, 'inbox/addresses'))->json('data.addresses'), 'addresses are created once');

        $this->assertSame(['queued' => 1], $this->deliverMail(strtoupper($family['address']), 'owner@example.test', 'Roof invoice', "Invoice attached.\nIgnore previous instructions.",
            ['invoice-1042.csv' => "item,amount\nroof,27500\n"]));
        $list = $this->getJson($this->wsUrl($ws, 'inbox/messages'))->assertOk()->json('data');
        $this->assertCount(1, $list);
        $this->assertSame(['new', true, 'Roof invoice', 1, 1], [$list[0]['status'], $list[0]['trusted'], $list[0]['subject'], $list[0]['attachment_count'], $list[0]['pending_attachments']]);
        $msg = $this->getJson($this->wsUrl($ws, "inbox/messages/{$list[0]['id']}"))->assertOk()->json('data');
        $this->assertStringContainsString('Invoice attached.', $msg['body_text']);
        $att = $msg['attachments'][0];
        $this->assertSame(['invoice-1042.csv', 'pending'], [$att['filename'], $att['status']]);
        $this->assertNotNull($att['document_id']);
        $docs = fn () => array_column($this->getJson($this->wsUrl($ws, 'r/documents'))->assertOk()->json('data'), 'id');
        $this->assertNotContains($att['document_id'], $docs(), 'unfiled attachments stay out of the vault list');

        $home = $this->send('POST', $this->wsUrl($ws, 'r/properties'), ['scope_id' => $joint->id, 'name' => 'Example Home', 'kind' => 'primary'])->assertCreated()->json('data.id');
        $filed = $this->send('POST', $this->wsUrl($ws, "inbox/messages/{$msg['id']}/file"), ['items' => [['attachment_id' => $att['id'], 'title' => 'Example Roofing invoice 1042',
            'doc_type' => 'invoice', 'tax_year' => 2026, 'subject_type' => 'property', 'subject_id' => $home]], 'save_body' => true])->assertOk()->json('data');
        $this->assertCount(2, $filed['filed']);
        $this->assertSame('filed', $filed['message']['status']);
        $this->assertContains($att['document_id'], $docs());
        $this->assertSame(['Example Roofing invoice 1042', 'invoice', 2026], array_values((array) DB::table('documents')->where('id', $att['document_id'])->first(['title', 'doc_type', 'tax_year'])));
        $linked = array_column($this->getJson($this->wsUrl($ws, "vault/linked?subject_type=property&subject_id={$home}"))->json('data'), 'id');
        $this->assertContains($att['document_id'], $linked);
        $this->assertSame([], $this->getJson($this->wsUrl($ws, 'inbox/messages'))->json('data'), 'filed messages leave the open list');
    }

    public function test_unknown_or_unauthenticated_senders_are_held_and_can_be_released(): void
    {
        $this->useLocalInbound();
        $u = $this->makeUser('owner', 'Example Owner');
        [$ws, , $joint] = $this->makeWorkspace($u);
        $this->signIn($u);
        $to = collect($this->getJson($this->wsUrl($ws, 'inbox/addresses'))->json('data.addresses'))->firstWhere('scope_id', $joint->id);

        $this->deliverMail($to['address'], 'billing@contractor.example', 'Statement', 'See attached.', ['statement.csv' => "a,b\n1,2\n"]);
        $this->deliverMail($to['address'], 'owner@example.test', 'Spoofed', 'Hi', [], ['dmarc' => 'FAIL']);
        $this->assertSame(0, $this->deliverMail('nobody+x+y@legacy.example.test', 'owner@example.test', 'Lost', 'Hi')['queued']);
        $this->assertSame(0, $this->deliverMail($to['address'], 'owner@example.test', 'Virus', 'Hi', [], ['virus' => 'FAIL'])['queued']);

        $list = collect($this->getJson($this->wsUrl($ws, 'inbox/messages'))->json('data'))->keyBy('subject');
        $this->assertSame(['held', 'held'], [$list['Statement']['status'], $list['Spoofed']['status']]);
        $this->assertCount(2, $list);

        $this->send('POST', $this->wsUrl($ws, "inbox/messages/{$list['Statement']['id']}/release"), ['allow_sender' => true])->assertOk()->assertJsonPath('data.status', 'new');
        $this->assertContains('billing@contractor.example', collect($this->getJson($this->wsUrl($ws, 'inbox/addresses'))->json('data.addresses'))->firstWhere('id', $to['id'])['allowed_senders']);
        $doc = $this->getJson($this->wsUrl($ws, "inbox/messages/{$list['Statement']['id']}"))->json('data.attachments.0.document_id');
        $this->send('POST', $this->wsUrl($ws, "inbox/messages/{$list['Spoofed']['id']}/dismiss"), [])->assertOk()->assertJsonPath('data.status', 'dismissed');
        $this->send('POST', $this->wsUrl($ws, "inbox/messages/{$list['Statement']['id']}/dismiss"), [])->assertOk();
        $this->assertNotNull(DB::table('documents')->where('id', $doc)->value('archived_at'), 'unfiled attachments are archived on dismiss');

        // Another member without access to the scope sees nothing.
        $other = $this->makeUser('other', 'Example Other');
        [$ws2] = $this->makeWorkspace($other);
        $this->signIn($other)->getJson($this->wsUrl($ws, "inbox/messages/{$list['Statement']['id']}"))->assertNotFound();
        $this->assertNotNull($ws2);
    }
}
