<?php

namespace Tests\Feature\Masters;

use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Every list on Masters > Product Attributes opens, adds, edits and deletes for a store user with that page ticked. */
class ProductAttributeTypesAccessTest extends TestCase
{
    use RefreshDatabase;

    /** The types ProductAttributes.jsx offers, as it calls them (Size and Size Group have their own endpoints). */
    private const TYPES = ['pattern', 'style', 'type', 'colour', 'material', 'sleeve', 'fit', 'marker', 'ageset', 'units', 'productgroups',
        'producthierarchy', 'suppliergroup', 'customergroup', 'buyersgroup', 'barcodeid', 'section', 'division', 'productdivision', 'itemgroups',
        'pricetags', 'sellingnames', 'productcoverage', 'dailypricegroup', 'coreproductgroup', 'dumpinggroup', 'customfields', 'companytype'];

    public static function roles(): array
    {
        return ['manager' => ['manager'], 'store user' => ['user']];
    }

    #[DataProvider('roles')]
    public function test_every_attribute_list_works_with_the_page_ticked(string $role): void
    {
        $store = Store::create(['name' => 'Main', 'code' => 'ATT-'.Str::random(6), 'is_active' => true]);
        Sanctum::actingAs(User::factory()->create(['username' => $role.'-'.Str::random(6), 'role' => $role, 'store_id' => $store->id, 'is_active' => true,
            'page_permissions' => ['/masters/product-attributes' => ['view' => true, 'add' => true, 'edit' => true, 'delete' => true]]]));

        $failures = [];
        foreach (self::TYPES as $type) {
            $steps = ['list' => $this->getJson("/api/attributes/$type")];
            $steps['create'] = $this->postJson("/api/attributes/$type", ['name' => "Test $type", 'code' => 'T'.strtoupper(substr($type, 0, 4)), 'value' => 'T1', 'sort_order' => 1, 'is_active' => true]);
            $id = $steps['create']->json('data.id');
            if ($id) {
                $steps['show'] = $this->getJson("/api/attributes/$type/$id");
                $steps['update'] = $this->putJson("/api/attributes/$type/$id", ['name' => "Test $type 2", 'code' => 'T'.strtoupper(substr($type, 0, 4)), 'value' => 'T2', 'sort_order' => 1, 'is_active' => true]);
                $steps['delete'] = $this->deleteJson("/api/attributes/$type/$id");
            }
            foreach ($steps as $step => $response) {
                if ($response->status() >= 400) {
                    $failures[] = "$type $step: ".$response->status().' '.($response->json('message') ?? '');
                }
            }
        }
        foreach (['/api/sizes', '/api/size-groups'] as $url) {
            if ($this->getJson($url)->status() >= 400) {
                $failures[] = "$url list";
            }
        }
        $this->assertSame([], $failures);
    }
}
