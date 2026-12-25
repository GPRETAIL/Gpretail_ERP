<?php

namespace Tests\Feature\Masters;

use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MasterFormFixesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $store = Store::create(['name' => 'Form store', 'code' => 'FORMFIX']);
        Sanctum::actingAs(User::create(['name' => 'Owner', 'username' => 'owner', 'email' => 'owner@example.test', 'password' => 'secret', 'role' => 'admin']));
        $this->withHeader('X-Store-Id', (string) $store->id);
    }

    public function test_an_agent_commission_in_letters_is_explained(): void
    {
        $this->postJson('/api/agents', ['name' => 'Selvam', 'commissionPct' => 'ten'])->assertStatus(422);
        $id = $this->postJson('/api/agents', ['name' => 'Selvam', 'commissionPct' => '10', 'commissionAmt' => ''])->assertCreated()->json('data.id');
        $this->putJson("/api/agents/{$id}", ['commissionAmt' => 'many'])->assertStatus(422);
    }

    public function test_a_size_group_keeps_the_sizes_chosen_on_its_form(): void
    {
        [$small, $large] = array_map(fn (string $name) => $this->postJson('/api/sizes', ['name' => $name])->assertCreated()->json('data.id'), ['S', 'L']);
        $id = $this->postJson('/api/size-groups', ['name' => 'Adults', 'size_ids' => [$small, $large]])->assertCreated()->assertJsonCount(2, 'data.sizes')->json('data.id');

        $this->putJson("/api/size-groups/{$id}", ['size_ids' => [$large]])->assertOk()->assertJsonCount(1, 'data.sizes')->assertJsonPath('data.sizes.0.id', $large);
        $this->putJson("/api/size-groups/{$id}", ['name' => 'Grown-ups'])->assertOk()->assertJsonCount(1, 'data.sizes');
        // Taken off, not lost.
        $this->getJson("/api/sizes/{$small}")->assertOk()->assertJsonPath('data.size_group.name', 'Standard Sizes');
    }

    public function test_the_item_export_has_every_item_and_no_services(): void
    {
        $item = $this->postJson('/api/items', ['item_code' => 'IT-1', 'selling_name' => 'Shirt'])->assertCreated()->json('data.id');
        $service = $this->postJson('/api/items', ['item_code' => 'SV-1', 'selling_name' => 'Tailoring'])->assertCreated()->json('data.id');
        Product::whereKey($service)->update(['is_service' => true]);

        $this->assertSame([$item], array_column($this->getJson('/api/items?all=true&batch=1')->assertOk()->json('data'), 'id'));
    }
}
