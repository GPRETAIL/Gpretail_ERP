<?php

namespace Tests\Feature\Warehouse;

use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TransportDuplicateLrTest extends TestCase
{
    use RefreshDatabase;

    public function test_duplicate_lr_lookup_lists_earlier_entries_with_who_entered_them(): void
    {
        $store = Store::create(['name' => 'LR Store', 'code' => 'LR-STORE']);
        Sanctum::actingAs(User::create(['name' => 'Ravi', 'username' => 'ravi', 'email' => 'ravi@example.test',
            'password' => 'secret', 'role' => 'admin', 'store_id' => $store->id]));
        $this->withHeader('X-Company-Scope-Id', (string) $store->id);

        $first = $this->postJson('/api/transport-entries', ['lr_no' => 'LR-777', 'lr_date' => '2026-12-01'])->assertSuccessful()->json('data.id');

        $rows = $this->getJson('/api/transport-entries/duplicates?lrNo=LR-777')->assertOk()->json('data');
        $this->assertCount(1, $rows);
        $this->assertSame($first, $rows[0]['id']);
        $this->assertSame('Ravi', $rows[0]['entered_by']);
        $this->assertSame('2026-12-01', $rows[0]['lr_date']);

        $this->assertSame([], $this->getJson("/api/transport-entries/duplicates?lrNo=LR-777&excludeId={$first}")->assertOk()->json('data'));
        $this->assertSame([], $this->getJson('/api/transport-entries/duplicates?lrNo=LR-000')->assertOk()->json('data'));
    }
}
