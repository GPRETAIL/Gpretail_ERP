<?php

namespace Tests\Feature\Masters;

use App\Models\Store;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** A supplier's city and state are shown by name wherever the supplier list is read, and can be emptied. */
class SupplierPlacesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $store = Store::create(['name' => 'Supplier store', 'code' => 'SUPPLACE']);
        Sanctum::actingAs(User::create(['name' => 'Owner', 'username' => 'owner', 'email' => 'owner@example.test', 'password' => 'secret', 'role' => 'admin']));
        $this->withHeader('X-Store-Id', (string) $store->id);
    }

    public function test_chosen_and_typed_places_are_named_in_every_list_and_grouped_by_name(): void
    {
        $city = $this->postJson('/api/configurations/city', ['name' => 'Tiruppur'])->assertCreated()->json('data.id');
        $state = $this->postJson('/api/configurations/state', ['name' => 'Tamil Nadu'])->assertCreated()->json('data.id');
        $form = $this->postJson('/api/suppliers', ['name' => 'Mills', 'code' => 'S-1', 'city' => (string) $city, 'state' => (string) $state, 'codeType' => 'Job Worker'])->assertCreated()->json('data.id');
        $this->postJson('/api/suppliers', ['name' => 'Imported', 'code' => 'S-2', 'city_id' => 'Erode', 'state_id' => 'Kerala'])->assertCreated();
        Supplier::create(['name' => 'Typed', 'code' => 'S-3', 'city' => 'Salem', 'store_id' => Supplier::find($form)->store_id]);

        foreach (['/api/suppliers', '/api/suppliers?all=true&batch=1'] as $list) {
            $rows = collect($this->getJson($list)->assertOk()->json('data'))->sortBy('code')->values();
            $this->assertSame(['Tiruppur', 'Erode', 'Salem'], $rows->pluck('city_name')->all());
            $this->assertSame(['Tamil Nadu', 'Kerala', null], $rows->pluck('state_name')->all());
        }
        // What the form opens with: the number of the choice, or the typed name.
        $this->assertSame([(string) $city, 'Erode', 'Salem'], $rows->pluck('city_id')->map(fn ($id) => (string) $id)->all());
        $this->getJson("/api/suppliers/{$form}")->assertOk()->assertJsonPath('data.city_name', 'Tiruppur')->assertJsonPath('data.code_type', 'Job Worker');

        $groups = collect($this->getJson('/api/suppliers/grouped?group_by=city_id')->assertOk()->json('data'))->pluck('label')->sort()->values()->all();
        $this->assertSame(['Erode', 'Salem', 'Tiruppur'], $groups);
    }

    public function test_an_emptied_city_is_emptied(): void
    {
        $city = $this->postJson('/api/configurations/city', ['name' => 'Tiruppur'])->assertCreated()->json('data.id');
        $id = $this->postJson('/api/suppliers', ['name' => 'Mills', 'city' => (string) $city])->assertCreated()->json('data.id');

        $this->putJson("/api/suppliers/{$id}", ['name' => 'Mills', 'city' => ''])->assertOk();
        $this->getJson("/api/suppliers/{$id}")->assertOk()->assertJsonPath('data.city_id', null)->assertJsonPath('data.city_name', null);
    }
}
