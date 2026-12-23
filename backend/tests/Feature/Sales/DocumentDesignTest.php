<?php

namespace Tests\Feature\Sales;

use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DocumentDesignTest extends TestCase
{
    use RefreshDatabase;

    private function store(string $code = 'DESIGN'): Store
    {
        return Store::create(['name' => "Store {$code}", 'code' => $code, 'receipt_customization' => ['receiptWidthInches' => 'A4', 'billNumberReset' => 'yearly']]);
    }

    private function signIn(Store $store): void
    {
        Sanctum::actingAs(User::create(['name' => 'Owner', 'username' => 'designowner', 'email' => 'design@example.test', 'password' => 'secret', 'role' => 'admin']));
        $this->withHeader('X-Store-Id', (string) $store->id);
    }

    public function test_the_design_is_kept_for_the_whole_store_and_leaves_other_settings_alone(): void
    {
        [$store, $other] = [$this->store(), $this->store('OTHER')];
        $this->signIn($store);
        $design = ['template' => 'tally', 'pageSize' => 'A5', 'orientation' => 'landscape', 'accentColor' => '#059669',
            'columns' => ['hsn_sac' => false], 'footer' => ['showTerms' => true, 'termsText' => 'Goods once sold are not taken back.']];

        $this->putJson('/api/sales-customization', ['companyId' => $store->id, 'settingsSection' => 'documents', 'documentDesign' => $design, 'receiptWidthInches' => '2.5'])
            ->assertOk()->assertJsonPath('data.documentDesign.template', 'tally')->assertJsonPath('data.receiptWidthInches', 'A4');
        $this->getJson('/api/sales-customization?companyId='.$store->id)->assertOk()
            ->assertJsonPath('data.documentDesign.pageSize', 'A5')
            ->assertJsonPath('data.documentDesign.columns.hsn_sac', false)
            ->assertJsonPath('data.documentDesign.footer.termsText', 'Goods once sold are not taken back.')
            ->assertJsonPath('data.billNumberReset', 'yearly');
        $this->assertArrayNotHasKey('documentDesign', $other->fresh()->receipt_customization);

        // The other editors neither change nor drop it.
        $this->putJson('/api/sales-customization', ['companyId' => $store->id, 'settingsSection' => 'receipt', 'receiptWidthInches' => 'A4', 'documentDesign' => null])
            ->assertOk()->assertJsonPath('data.documentDesign.template', 'tally');
    }

    public function test_only_known_choices_are_stored(): void
    {
        $store = $this->store();
        $this->signIn($store);
        $saved = $this->putJson('/api/sales-customization', ['companyId' => $store->id, 'settingsSection' => 'documents', 'documentDesign' => [
            'template' => 'landscape_dual', 'orientation' => 'portrait', 'pageSize' => 'Letter', 'accentColor' => 'red;}body{display:none',
            'margins' => ['top' => 500, 'left' => 'x'], 'watermark' => ['enabled' => 'yes', 'text' => str_repeat('W', 90), 'opacity' => 99],
            'header' => ['showPan' => true, 'script' => true], 'columns' => ['qty' => 'no'], 'footer' => 'x', 'extra' => ['a' => 1],
        ]])->assertOk()->json('data.documentDesign');

        $this->assertSame('landscape', $saved['orientation']);
        $this->assertSame('A4', $saved['pageSize']);
        $this->assertArrayNotHasKey('accentColor', $saved);
        $this->assertArrayNotHasKey('extra', $saved);
        $this->assertEquals(['top' => 40, 'bottom' => 10, 'left' => 10, 'right' => 10], $saved['margins']);
        $this->assertEquals(['enabled' => false, 'text' => str_repeat('W', 40), 'opacity' => 40], $saved['watermark']);
        $this->assertSame(['showPan' => true], $saved['header']);
        $this->assertSame([], $saved['columns']);
        $this->assertSame('', $saved['footer']['termsText']);
    }

    public function test_the_standard_layout_can_be_restored(): void
    {
        $store = $this->store();
        $this->signIn($store);
        $save = fn ($design) => $this->putJson('/api/sales-customization', ['companyId' => $store->id, 'settingsSection' => 'documents', 'documentDesign' => $design])->assertOk();

        $save(['template' => 'glass']);
        $save(null)->assertJsonPath('data.documentDesign', null)->assertJsonPath('data.receiptWidthInches', 'A4');
        $save(['template' => 'unknown'])->assertJsonPath('data.documentDesign', null);
    }
}
