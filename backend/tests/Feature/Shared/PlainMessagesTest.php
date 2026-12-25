<?php

namespace Tests\Feature\Shared;

use App\Exceptions\InsufficientStockException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Validator;
use Laravel\Sanctum\Sanctum;
use Tests\Support\PosPerformanceFixture;
use Tests\TestCase;

/** A refused form says which field is wrong in the words of the page, and a deleted record says so. */
class PlainMessagesTest extends TestCase
{
    use RefreshDatabase;

    public function test_fields_are_named_in_plain_words(): void
    {
        $messages = Validator::make(['items' => [['qty' => 1], []]], [
            'items.*.product_id' => 'required', 'items.*.qty' => 'required', 'supplier_id' => 'required', 'billIds' => 'required',
            'lr_no' => 'required', 'name' => 'required', 'storeId' => 'required',
        ])->messages();
        $this->assertSame('The product on line 1 field is required.', $messages->first('items.0.product_id'));
        $this->assertSame('The quantity on line 2 field is required.', $messages->first('items.1.qty'));
        $this->assertSame('The supplier field is required.', $messages->first('supplier_id'));
        $this->assertSame('The bills field is required.', $messages->first('billIds'));
        $this->assertSame('The LR number field is required.', $messages->first('lr_no'));
        $this->assertSame('The store field is required.', $messages->first('storeId'));
        $this->assertSame('The name field is required.', $messages->first('name'));
        $this->assertSame('The bill date field is required.', Validator::make([], ['bill_dt' => 'required'], [], ['bill_dt' => 'bill date'])->messages()->first());
    }

    public function test_a_used_code_and_a_deleted_record_are_explained(): void
    {
        ['user' => $user] = PosPerformanceFixture::create(1);
        Sanctum::actingAs($user);
        $this->postJson('/api/suppliers', ['code' => 'S1', 'name' => 'TEMP Mills'])->assertCreated();
        $this->postJson('/api/suppliers', ['code' => 'S1', 'name' => 'TEMP Other'])->assertUnprocessable()
            ->assertJsonPath('errors.code.0', 'This code is already used. Enter another one.');
        $this->getJson('/api/suppliers/999999')->assertNotFound()
            ->assertJsonPath('message', 'This record no longer exists. It may have been deleted. Refresh the list.');
        $this->getJson('/api/no-such-page')->assertNotFound()->assertJsonMissing(['message' => 'This record no longer exists. It may have been deleted. Refresh the list.']);
        $this->assertSame('Not enough stock for product 999999: 1 available, 2 requested.', (new InsufficientStockException(999999, 1, 2))->getMessage());
    }
}
