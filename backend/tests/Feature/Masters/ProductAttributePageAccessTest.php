<?php

namespace Tests\Feature\Masters;

use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProductAttributePageAccessTest extends TestCase
{
    use RefreshDatabase;

    private function manager(Store $store, array $pages): User
    {
        $all = ['view' => true, 'add' => true, 'edit' => true, 'delete' => true];

        return User::factory()->create(['username' => 'mgr-'.Str::random(6), 'role' => 'manager', 'store_id' => $store->id, 'is_active' => true,
            'page_permissions' => array_fill_keys($pages, $all)]);
    }

    public function test_the_product_attributes_page_tick_opens_sizes_size_groups_attributes_and_categories(): void
    {
        $store = Store::create(['name' => 'Main', 'code' => 'ATR-'.Str::random(8), 'is_active' => true]);
        $lists = ['/api/sizes', '/api/size-groups', '/api/attributes/productgroups', '/api/attributes/barcodeid', '/api/categories'];

        Sanctum::actingAs($this->manager($store, ['/masters/product', '/masters/tax', '/masters/product-attributes']));
        foreach ($lists as $url) {
            $this->getJson($url)->assertOk();
        }

        Sanctum::actingAs($this->manager($store, ['/masters/product', '/masters/tax']));
        foreach ($lists as $url) {
            $this->getJson($url)->assertForbidden()->assertJsonPath('code', 'PAGE_ACCESS_DENIED');
        }
    }
}
