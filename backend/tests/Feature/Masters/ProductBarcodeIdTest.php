<?php

namespace Tests\Feature\Masters;

use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** "Barcode ID" on the product form is a choice from Product Attributes (EAN13, say), not the product's barcode. */
class ProductBarcodeIdTest extends TestCase
{
    use RefreshDatabase;

    private int $labelId;

    protected function setUp(): void
    {
        parent::setUp();
        $store = Store::create(['name' => 'Barcode store', 'code' => 'BARCODE']);
        Sanctum::actingAs(User::create(['name' => 'Owner', 'username' => 'owner', 'email' => 'owner@example.test', 'password' => 'secret', 'role' => 'admin']));
        $this->withHeader('X-Store-Id', (string) $store->id);
        $this->labelId = $this->postJson('/api/attributes/barcodeid', ['name' => 'EAN13'])->assertCreated()->json('data.id');
    }

    public function test_products_with_the_same_barcode_id_keep_their_own_barcodes(): void
    {
        $first = $this->postJson('/api/products', ['name' => 'Shirt', 'code' => 'SH-1', 'barcode' => null, 'barcode_id' => $this->labelId])->assertCreated();
        $second = $this->postJson('/api/products', ['name' => 'Saree', 'code' => 'SA-1', 'barcode' => '8901234567890', 'barcode_id' => 'EAN13'])->assertCreated();

        $this->getJson('/api/products/'.$first->json('data.id'))->assertOk()
            ->assertJsonPath('data.barcode', 'SH-1')->assertJsonPath('data.barcode_id', $this->labelId);
        $this->getJson('/api/products/barcode/8901234567890')->assertOk()->assertJsonPath('data.code', 'SA-1');

        foreach (['/api/products', '/api/products?all=true'] as $list) {
            $rows = collect($this->getJson($list)->assertOk()->json('data'))->keyBy('code');
            $this->assertSame(['SH-1', 'EAN13'], [$rows['SH-1']['barcode'], $rows['SH-1']['barcode_id_name']]);
            $this->assertSame(['8901234567890', 'EAN13'], [$rows['SA-1']['barcode'], $rows['SA-1']['barcode_id_name']]);
        }

        // Taken off again, and nothing else moves.
        $this->putJson('/api/products/'.$second->json('data.id'), ['barcode_id' => null])->assertOk()
            ->assertJsonPath('data.barcode_id', null)->assertJsonPath('data.barcode', '8901234567890');
    }

    public function test_an_unknown_barcode_id_is_refused_and_a_used_barcode_is_named(): void
    {
        $this->postJson('/api/products', ['name' => 'Shirt', 'code' => 'SH-1', 'barcode_id' => 'EAN-99'])->assertStatus(422)
            ->assertJsonPath('errors.barcode_id.0', 'Barcode ID "EAN-99" is not in Product Attributes. Add it there first, or enter a printed barcode number as the Barcode.');

        $this->postJson('/api/products', ['name' => 'Shirt', 'code' => 'SH-1', 'barcode' => '8901'])->assertCreated();
        $id = $this->postJson('/api/products', ['name' => 'Saree', 'code' => 'SA-1'])->assertCreated()->json('data.id');
        $this->putJson('/api/products/'.$id, ['barcode' => '8901'])->assertStatus(422)
            ->assertJsonPath('errors.barcode.0', 'Another product already has this barcode. Enter a different one.');
    }

    public function test_products_that_already_share_a_label_number_can_be_saved_and_put_right(): void
    {
        $ids = [];
        foreach (['SH-1', 'SA-1'] as $code) {
            $ids[] = $this->postJson('/api/products', ['name' => $code, 'code' => $code])->assertCreated()->json('data.id');
        }
        Product::whereIn('id', $ids)->update(['barcode' => (string) $this->labelId]); // as the old form saved it

        $this->putJson('/api/products/'.$ids[0], ['name' => 'Shirt', 'barcode' => (string) $this->labelId])->assertOk()
            ->assertJsonPath('data.barcode', (string) $this->labelId);
        // An emptied Barcode goes back to the product's own code.
        $this->putJson('/api/products/'.$ids[0], ['barcode' => ''])->assertOk()->assertJsonPath('data.barcode', 'SH-1');
    }
}
