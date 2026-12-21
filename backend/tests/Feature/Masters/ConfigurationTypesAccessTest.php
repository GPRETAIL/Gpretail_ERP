<?php

namespace Tests\Feature\Masters;

use App\Models\Store;
use App\Models\User;
use App\Services\Tenancy\BusinessPermissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClassConstant;
use Tests\TestCase;

/** Every list on Masters > Configuration opens, adds, edits and deletes for a store manager with that page ticked. */
class ConfigurationTypesAccessTest extends TestCase
{
    use RefreshDatabase;

    public static function roles(): array
    {
        return ['manager' => ['manager'], 'store user' => ['user']];
    }

    #[DataProvider('roles')]
    public function test_every_configuration_list_works_for_a_store_user_with_the_page_ticked(string $role): void
    {
        $store = Store::create(['name' => 'Main', 'code' => 'CFG-'.Str::random(6), 'is_active' => true]);
        Sanctum::actingAs(User::factory()->create(['username' => $role.'-'.Str::random(6), 'role' => $role, 'store_id' => $store->id, 'is_active' => true,
            'page_permissions' => ['/masters/configuration' => ['view' => true, 'add' => true, 'edit' => true, 'delete' => true]]]));

        $types = (new ReflectionClassConstant(BusinessPermissions::class, 'MASTER_LISTS'))->getValue();
        $failures = [];
        foreach ($types as $type) {
            $steps = [];
            $steps['list'] = $this->getJson("/api/configurations/$type");
            $steps['create'] = $this->postJson("/api/configurations/$type", ['code' => 'T1', 'name' => "Test $type", 'sort_order' => 1, 'is_active' => true]);
            $id = $steps['create']->json('data.id');
            if ($id) {
                $steps['show'] = $this->getJson("/api/configurations/$type/$id");
                $steps['update'] = $this->putJson("/api/configurations/$type/$id", ['code' => 'T1', 'name' => "Test $type 2", 'sort_order' => 1, 'is_active' => true]);
                $steps['delete'] = $this->deleteJson("/api/configurations/$type/$id");
            }
            foreach ($steps as $step => $response) {
                if ($response->status() >= 400) {
                    $failures[] = "$type $step: ".$response->status().' '.($response->json('message') ?? '');
                }
            }
        }
        $this->assertSame([], $failures);
        $this->getJson('/api/configurations/counter')->assertOk();
    }

    public function test_without_the_page_the_lists_stay_closed_and_settings_keys_stay_admin_only(): void
    {
        $store = Store::create(['name' => 'Main', 'code' => 'CFG-'.Str::random(6), 'is_active' => true]);
        Sanctum::actingAs(User::factory()->create(['username' => 'u-'.Str::random(6), 'role' => 'user', 'store_id' => $store->id, 'is_active' => true,
            'page_permissions' => ['/masters/product' => ['view' => true, 'add' => true, 'edit' => true, 'delete' => true]]]));
        $this->getJson('/api/configurations/sale_reason')->assertForbidden();
        $this->getJson('/api/configurations/counter')->assertForbidden();

        Sanctum::actingAs(User::factory()->create(['username' => 'u-'.Str::random(6), 'role' => 'user', 'store_id' => $store->id, 'is_active' => true,
            'page_permissions' => ['/masters/configuration' => ['view' => true, 'add' => true, 'edit' => true, 'delete' => true]]]));
        $this->getJson('/api/configurations/rustdesk_server_key')->assertForbidden();
        $this->postJson('/api/configurations/openai_api_key', ['name' => 'x'])->assertForbidden();
    }
}
