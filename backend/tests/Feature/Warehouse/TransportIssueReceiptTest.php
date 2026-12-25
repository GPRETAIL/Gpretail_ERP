<?php

namespace Tests\Feature\Warehouse;

use App\Models\Employee;
use App\Models\Store;
use App\Models\Transport;
use App\Models\TransportEntryAttachment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Support\PosPerformanceFixture;
use Tests\TestCase;

/** What is typed on Transport Issue, Transport Receipt and the entry's files is there again when the entry is opened. */
class TransportIssueReceiptTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;

    private int $entryId;

    private int $supplierId;

    protected function setUp(): void
    {
        parent::setUp();
        $fixture = PosPerformanceFixture::create(1);
        $this->store = $fixture['store'];
        Sanctum::actingAs($fixture['user']);
        $this->supplierId = $this->postJson('/api/suppliers', ['name' => 'Surat Mill', 'code' => 'SURAT'])->assertCreated()->json('data.id');
        $transport = Transport::create(['name' => 'KPN Parcel', 'store_id' => $this->store->id]);
        $this->entryId = $this->postJson('/api/transport-entries', ['transportId' => $transport->id, 'lrNo' => 'LR-501', 'lrDate' => '2026-12-18', 'lrMode' => 'lorry',
            'supplierId' => (string) $this->supplierId, 'noOfBundles' => 4])->assertCreated()->json('data.id');
    }

    private function employee(string $name): int
    {
        return Employee::firstOrCreate(['code' => strtoupper($name), 'store_id' => $this->store->id], ['name' => $name])->id;
    }

    /** TransportIssueEntry.jsx persistIssue(). */
    private function saveIssue(array $typed = []): array
    {
        return $this->putJson("/api/transport-entries/{$this->entryId}", ['issueNo' => 'shown on the page', 'issueDate' => '2026-12-19', 'issueCollectedById' => (string) $this->employee('Mani'),
            'issueItems' => [['transportEntryId' => $this->entryId, 'lrNo' => 'LR-501', 'bundles' => 4]], 'status' => 'issue_generated', ...$typed])->assertOk()->json('data');
    }

    public function test_issue_and_receipt_are_there_again_when_the_entry_is_opened(): void
    {
        $issue = $this->saveIssue();
        $entry = $this->getJson("/api/transport-entries/{$this->entryId}")->assertOk()->json('data');
        $this->assertStringStartsWith('ISSUE-', $entry['issue_no']);
        $this->assertSame([$issue['issue_no'], '2026-12-19', 'LR-501', 'issue_generated', 'issued'],
            [$entry['issue_no'], $entry['issue_date'], $entry['issue_items'][0]['lrNo'], $entry['status'], $entry['issue_status']]);
        $this->assertSame('Mani', DB::table('transport_issues')->value('recipient_name'));

        $received = $this->employee('Selvi');
        $this->putJson("/api/transport-entries/{$this->entryId}", ['receiptNo' => 'x', 'receiptDate' => '2026-12-20', 'receiptReceivedById' => $received,
            'receiptSecurityInwardNo' => 'SI-9', 'receiptSecurityInwardDate' => '2026-12-20', 'receiptBundles' => 4, 'receiptBoxes' => 1, 'receiptWeight' => 82.5, 'receiptFreight' => 300,
            'receiptLoadingChargeAmount' => 40, 'receiptLoadingChargePaid' => true, 'receiptFreightChargeAmount' => 300, 'receiptFreightChargePaid' => false,
            'receiptOtherCharges' => 10, 'receiptTotalCharges' => 350, 'receiptItems' => [['lrNo' => 'LR-501']], 'status' => 'receipt_generated'])->assertOk();
        $entry = $this->getJson("/api/transport-entries/{$this->entryId}")->assertOk()->json('data');
        $this->assertStringStartsWith('RCPT-', $entry['receipt_no']);
        $this->assertSame(['2026-12-20', $received, 'SI-9', '2026-12-20', true, false, 'LR-501', 'receipt_generated', 'closed'], [$entry['receipt_date'], $entry['receipt_received_by_id'],
            $entry['receipt_security_inward_no'], $entry['receipt_security_inward_date'], $entry['receipt_loading_charge_paid'], $entry['receipt_freight_charge_paid'],
            $entry['receipt_items'][0]['lrNo'], $entry['status'], $entry['issue_status']]);
        $this->assertEquals([4, 1, 82.5, 300, 40, 300, 10, 350], array_map(floatval(...), [$entry['receipt_bundles'], $entry['receipt_boxes'], $entry['receipt_weight'], $entry['receipt_freight'],
            $entry['receipt_loading_charge_amount'], $entry['receipt_freight_charge_amount'], $entry['receipt_other_charges'], $entry['receipt_total_charges']]));

        // Saved again: the same paper with the same number, and the goods stay received.
        $again = $this->saveIssue(['issueCollectedById' => null]);
        $this->assertSame([$issue['issue_no'], 'receipt_generated', 'closed'], [$again['issue_no'], $again['status'], $again['issue_status']]);
        $this->assertSame([1, 1], [DB::table('transport_issues')->count(), DB::table('transport_receipts')->count()]);
        // The LR itself is as it was typed.
        $this->assertSame(['LR-501', 'lorry', 4], [$again['lr_no'], $again['lr_mode'], $again['packages_count']]);
    }

    public function test_saving_the_entry_itself_makes_no_issue_and_a_wrong_employee_is_refused(): void
    {
        $this->putJson("/api/transport-entries/{$this->entryId}", ['remark' => 'Late'])->assertOk();
        $this->putJson("/api/transport-entries/{$this->entryId}", ['issueDate' => '2026-12-19', 'issueCollectedById' => 999999])->assertUnprocessable();
        $this->assertSame(0, DB::table('transport_issues')->count());
    }

    public function test_issue_search_lists_the_saved_issues(): void
    {
        $this->saveIssue();
        $row = $this->getJson('/api/transport-entries/issues')->assertOk()->json('data.0');
        $this->assertSame(['LR-501', 'KPN Parcel', 'Surat Mill', 'Mani', '2026-12-19', 'issued', $this->entryId], [$row['lr_no'], $row['booking_office'], $row['supplier'], $row['collected_by'],
            $row['issue_date'], $row['status'], $row['transport_entry_id']]);
        $this->assertCount(1, $this->getJson('/api/transport-entries/issues?all=true&batch=1')->assertOk()->json('data'));
        $found = fn (string $field, string $text) => count($this->getJson("/api/transport-entries/issues?field=$field&search=".urlencode($text))->assertOk()->json('data'));
        $this->assertSame([1, 0, 1, 1, 0], [$found('supplier', 'surat'), $found('lr_no', 'surat'), $found('all', 'surat'), $found('issue_date', '19-12-2026'), $found('issue_date', '20-12-2026')]);
    }

    public function test_the_entry_list_searches_the_chosen_column(): void
    {
        $found = fn (string $field, string $text) => count($this->getJson("/api/transport-entries?field=$field&search=".urlencode($text))->assertOk()->json('data'));
        $this->assertSame([1, 0, 1, 1, 1, 0, 1], [$found('supplier', 'surat'), $found('transport', 'surat'), $found('all', 'surat'), $found('lr_mode', 'lorry'),
            $found('lr_date', '2026-12-18'), $found('lr_date', '2026-12-19'), $found('lr_entry_no', (string) $this->entryId)]);
    }

    public function test_every_file_is_kept_opened_and_removed(): void
    {
        Storage::fake('local');
        $files = [UploadedFile::fake()->create('lr copy.pdf', 20, 'application/pdf'), UploadedFile::fake()->create('slip.png', 10, 'image/png')];
        $this->post("/api/transport-entries/{$this->entryId}/attachments", ['files' => $files, 'file_type' => 'LR Copy'], ['Accept' => 'application/json'])->assertOk()->assertJsonCount(2, 'data');

        $kept = $this->getJson("/api/transport-entries/{$this->entryId}")->assertOk()->json('data.attachments');
        $this->assertSame([['lr copy.pdf', 'LR Copy'], ['slip.png', 'LR Copy']], array_map(fn ($file) => [$file['file_name'], $file['file_type']], $kept));
        $this->assertArrayNotHasKey('file_path', $kept[0]);
        $this->get("/api/transport-entries/attachments/{$kept[0]['id']}")->assertOk()->assertHeader('Content-Type', 'application/pdf');

        $path = TransportEntryAttachment::findOrFail($kept[0]['id'])->file_path;
        $this->deleteJson("/api/transport-entries/attachments/{$kept[0]['id']}")->assertOk();
        Storage::disk('local')->assertMissing($path);
        $this->getJson("/api/transport-entries/attachments/{$kept[0]['id']}")->assertNotFound();
        $this->assertCount(1, $this->getJson("/api/transport-entries/{$this->entryId}")->json('data.attachments'));

        $this->post("/api/transport-entries/{$this->entryId}/attachments", ['files' => [UploadedFile::fake()->create('run.exe', 5)]], ['Accept' => 'application/json'])->assertUnprocessable();

        $this->deleteJson("/api/transport-entries/{$this->entryId}")->assertOk();
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_another_store_cannot_open_or_remove_a_file(): void
    {
        Storage::fake('local');
        $this->post("/api/transport-entries/{$this->entryId}/attachments", ['files' => [UploadedFile::fake()->create('lr.pdf', 20, 'application/pdf')]], ['Accept' => 'application/json'])->assertOk();
        $id = TransportEntryAttachment::query()->value('id');
        User::query()->update(['role' => 'super_admin', 'store_id' => null]); // Someone who may open both stores.
        Sanctum::actingAs(User::query()->firstOrFail());
        $other = Store::create(['name' => 'Second Store', 'code' => 'ST-2', 'is_active' => true]);

        $this->withHeader('X-Company-Scope-Id', (string) $other->id)->getJson("/api/transport-entries/attachments/$id")->assertNotFound();
        $this->withHeader('X-Company-Scope-Id', (string) $other->id)->deleteJson("/api/transport-entries/attachments/$id")->assertNotFound();
        $this->assertSame(1, DB::table('transport_entry_attachments')->count());
        $this->withHeader('X-Company-Scope-Id', (string) $this->store->id)->getJson("/api/transport-entries/attachments/$id")->assertOk();
    }

    /** Before 26 Dec 2026 the files were public, and nothing but their folder said which entry they belong to. */
    public function test_files_from_the_public_disk_become_private_and_open_from_their_entry(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        $pdf = "transport-entries/{$this->entryId}/a1b2.pdf";
        Storage::disk('public')->put($pdf, '%PDF-1.4 lr copy');
        Storage::disk('public')->put('transport-entries/999999/gone.jpg', 'entry deleted since');
        Storage::disk('public')->put('brands/logo.png', 'logo');
        $migration = require database_path('migrations/2026_12_26_100000_move_transport_entry_files_to_private_disk.php');

        $migration->up();
        $migration->up(); // Again changes nothing.

        $this->assertSame(['brands/logo.png'], Storage::disk('public')->allFiles());
        Storage::disk('local')->assertExists([$pdf, 'transport-entries/999999/gone.jpg']);
        $files = $this->getJson("/api/transport-entries/{$this->entryId}")->assertOk()->assertJsonCount(1, 'data.attachments')->json('data.attachments');
        $this->assertSame('File 1.pdf', $files[0]['file_name']);
        $opened = $this->get("/api/transport-entries/attachments/{$files[0]['id']}")->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertSame('%PDF-1.4 lr copy', $opened->streamedContent());
    }

    public function test_a_new_database_leaves_the_files_of_another_one_alone(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        Storage::disk('public')->put('transport-entries/3/a.pdf', 'x');
        DB::statement('PRAGMA defer_foreign_keys = ON');
        DB::table('stores')->delete();

        (require database_path('migrations/2026_12_26_100000_move_transport_entry_files_to_private_disk.php'))->up();

        Storage::disk('public')->assertExists('transport-entries/3/a.pdf');
    }
}
