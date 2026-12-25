<?php

namespace Tests\Feature\Settings;

use App\Models\Backup;
use App\Models\Store;
use App\Models\User;
use App\Services\Backup\BackupService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** A backup has every table of the shop, and a restore brings each one back without spoiling what is there. */
class BackupCoverageTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;

    private BackupService $backups;

    /** @var list<string> */
    private array $files = [];

    private int $texts = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->store = Store::create(['name' => 'Backup shop', 'code' => 'BKC', 'is_active' => true]);
        Sanctum::actingAs(User::factory()->create(['username' => 'backup-cover', 'role' => 'admin', 'store_id' => $this->store->id]));
        $this->backups = app(BackupService::class);
    }

    protected function tearDown(): void
    {
        array_map(fn ($file) => @unlink($file), $this->files);
        parent::tearDown();
    }

    /** A new table must be put in BackupService: in the backup, or in the list of tables left out with the reason. */
    public function test_every_table_is_in_the_backup_or_left_out_for_a_reason(): void
    {
        $tables = array_values(array_filter(Schema::getTableListing(schemaQualified: false), fn ($table) => ! str_starts_with($table, 'sqlite_')));
        $backedUp = array_keys($this->backups->fullTableManifest());
        $leftOut = array_keys(BackupService::NOT_BACKED_UP);

        $this->assertSame([], array_values(array_diff($tables, $backedUp, $leftOut)), 'Add these tables to BackupService::MODULE_MAP, or to NOT_BACKED_UP with the reason');
        $this->assertSame([], array_values(array_intersect($backedUp, $leftOut)), 'Both backed up and left out');
        $this->assertSame([], array_values(array_diff([...$backedUp, ...$leftOut], $tables)), 'BackupService names a table that does not exist');
    }

    public function test_every_table_comes_back_after_its_rows_were_lost(): void
    {
        $manifest = $this->backups->fullTableManifest();
        $ids = $this->oneRowInEach($manifest);
        $exported = $this->backups->exportTablesToJson($manifest, $this->store->id, null);
        $this->assertSame([], array_keys(array_filter($exported, fn ($rows) => ! $rows)), 'No row of these tables reached the backup');
        $file = $this->files[] = $this->backups->writeBackupArchive($exported, $manifest, 'coverage-'.bin2hex(random_bytes(6)));

        // Installation-wide lists are never written by a store's restore, and the store itself stays as it is.
        $kept = ['stores', 'users', 'roles', 'permissions', 'role_permissions'];
        $lost = array_diff(array_keys($ids), $kept);
        foreach (array_reverse($lost) as $table) {
            DB::table($table)->delete();
        }

        $this->backups->restoreTablesFromArchive($file, null, $this->store->id, $this->store->id);

        foreach ($lost as $table) {
            $back = DB::table($table)->get()->map(fn ($row) => (array) $row)->all();
            $without = isset($exported[$table][0]['id']) ? ['id'] : []; // Some rows are known by other columns than the id.
            $this->assertEquals(array_map(fn ($row) => Arr::except($row, $without), $exported[$table]),
                array_map(fn ($row) => Arr::except(array_intersect_key($row, $exported[$table][0]), $without), $back), $table);
        }
    }

    public function test_dealer_receipts_come_back_with_the_invoices_they_paid(): void
    {
        $receipt = DB::table('dealer_receipts')->insertGetId([...$this->required('dealer_receipts'), 'store_id' => $this->store->id, 'receipt_no' => 'DR-1', 'amount' => 1000]);
        DB::table('dealer_receipt_items')->insert([...$this->required('dealer_receipt_items'), 'dealer_receipt_id' => $receipt, 'amount' => 1000]);
        $file = $this->fullBackup();
        DB::table('dealer_receipt_items')->delete();
        DB::table('dealer_receipts')->delete();

        $this->backups->restoreTablesFromArchive($file, null, $this->store->id, $this->store->id);

        $this->assertDatabaseHas('dealer_receipts', ['id' => $receipt, 'receipt_no' => 'DR-1', 'amount' => 1000]);
        $this->assertDatabaseHas('dealer_receipt_items', ['dealer_receipt_id' => $receipt, 'amount' => 1000]);
    }

    public function test_a_stock_transfer_comes_back_but_never_one_with_another_company(): void
    {
        $sister = Store::create(['name' => 'Second shop', 'code' => 'BKS', 'is_active' => true]);
        $stranger = Store::create(['name' => 'Another company', 'code' => 'BKX', 'is_active' => true, 'platform_company_code' => 'CMP-OTHER']);
        $transfer = fn (Store $to) => DB::table('stock_outwards')->insertGetId([...$this->required('stock_outwards'), 'source_store_id' => $this->store->id, 'target_store_id' => $to->id]);
        $id = $transfer($sister);
        $file = $this->fullBackup();
        DB::table('stock_outwards')->delete();
        $this->backups->restoreTablesFromArchive($file, null, $this->store->id, $this->store->id);
        $this->assertDatabaseHas('stock_outwards', ['id' => $id, 'target_store_id' => $sister->id]);

        $transfer($stranger);
        $file = $this->fullBackup();
        DB::table('stock_outwards')->delete();
        $this->expectExceptionMessage('another company');
        $this->backups->restoreTablesFromArchive($file, null, $this->store->id, $this->store->id);
    }

    public function test_a_restore_never_moves_a_document_number_back(): void
    {
        $counter = fn (string $prefix) => ['store_id' => $this->store->id, 'prefix' => $prefix, 'period' => '20261225', 'origin' => 'normal'];
        DB::table('document_number_counters')->insert([$counter('INV') + ['last_seq' => 10], $counter('PO') + ['last_seq' => 4]]);
        $file = $this->fullBackup();
        // After the backup: ten more bills. The purchase order counter is lost, and its row number is used by another counter.
        DB::table('document_number_counters')->where($counter('INV'))->update(['last_seq' => 20]);
        $lost = DB::table('document_number_counters')->where($counter('PO'))->value('id');
        DB::table('document_number_counters')->where('id', $lost)->delete();
        DB::table('document_number_counters')->insert(['id' => $lost, 'last_seq' => 7] + $counter('GRN'));

        $this->backups->restoreTablesFromArchive($file, null, $this->store->id, $this->store->id);

        $this->assertSame(['GRN' => 7, 'INV' => 20, 'PO' => 4],
            DB::table('document_number_counters')->orderBy('prefix')->pluck('last_seq', 'prefix')->map(fn ($seq) => (int) $seq)->all());
    }

    public function test_a_document_edited_after_the_backup_gets_its_old_lines_back_and_not_both_sets(): void
    {
        $other = Store::create(['name' => 'Other shop', 'code' => 'BKO', 'is_active' => true]);
        $voucher = fn (Store $store, string $no) => DB::table('vouchers')->insertGetId([...$this->required('vouchers'), 'store_id' => $store->id, 'voucher_no' => $no]);
        $line = fn (Store $store, int $voucher, float $debit) => DB::table('voucher_lines')->insert([...$this->required('voucher_lines'),
            'store_id' => $store->id, 'voucher_id' => $voucher, 'ledger_account_id' => $this->account($store), 'debit' => $debit, 'credit' => 0]);
        [$edited, $new, $theirs] = [$voucher($this->store, 'V-1'), $voucher($this->store, 'V-2'), $voucher($other, 'V-1')];
        $line($this->store, $edited, 100);
        $line($other, $theirs, 55);
        DB::table('loyalty_tiers')->insert(['store_id' => $this->store->id, 'name' => 'Silver', 'min_spend' => 1000, 'multiplier' => 1]);
        $full = $this->fullBackup();
        $changesOnly = $this->fullBackup(changesOnly: true);

        // Saving a voucher or the tier list again deletes its rows and writes new ones.
        DB::table('voucher_lines')->where('voucher_id', $edited)->update(['id' => 900, 'debit' => 250]);
        $line($this->store, $new, 70);
        DB::table('loyalty_tiers')->update(['id' => 900, 'name' => 'Gold']);

        $lines = fn (int $id) => DB::table('voucher_lines')->where('voucher_id', $id)->orderBy('debit')->pluck('debit')->map(fn ($debit) => (float) $debit)->all();
        $this->backups->restoreTablesFromArchive($changesOnly, null, $this->store->id, $this->store->id);
        $this->assertSame([100.0, 250.0], $lines($edited), 'An incremental backup does not have every line, so it takes none away');

        $this->backups->restoreTablesFromArchive($full, null, $this->store->id, $this->store->id);
        $this->assertSame([100.0], $lines($edited));
        $this->assertSame([70.0], $lines($new), 'A voucher made after the backup stays');
        $this->assertSame([55.0], $lines($theirs));
        $this->assertSame(['Silver'], DB::table('loyalty_tiers')->pluck('name')->all());
    }

    public function test_a_restore_asks_first_when_bills_were_saved_after_the_backup(): void
    {
        $stock = DB::table('stocks')->insertGetId([...$this->oneStock(), 'quantity' => 5]);
        $response = $this->postJson('/api/backups', ['backupType' => 'module', 'moduleNames' => ['warehouse', 'masters'], 'storageMode' => 'local'])
            ->assertCreated()->assertJsonPath('data.status', 'success');
        $backup = Backup::findOrFail($response->json('data.id'));
        $file = $this->files[] = storage_path('app/private/'.$backup->file_path);
        $restore = fn (array $extra = []) => $this->postJson("/api/backups/{$backup->id}/restore", ['restoreType' => 'full', ...$extra]);

        $this->travel(5)->minutes();
        DB::table('stocks')->where('id', $stock)->update(['quantity' => 3]);
        DB::table('pos_sales')->insert([...$this->required('pos_sales'), 'store_id' => $this->store->id, 'user_id' => auth()->id(), 'created_at' => now()]);

        $question = $restore()->assertStatus(409)->assertJsonPath('code', 'NEWER_RECORDS')->json('message');
        $this->assertStringContainsString('Saved since then: POS bills (1).', $question);
        $this->assertStringContainsString('stock quantities', $question);
        $this->assertStringNotContainsString('logins', $question, 'This backup has no logins');
        $this->assertEquals(3, DB::table('stocks')->where('id', $stock)->value('quantity'));
        $this->assertDatabaseCount('backup_restores', 0);

        // The same file brought in from outside asks too, and leaves nothing behind.
        $imported = glob(storage_path('app/private/backups/imported_*')) ?: [];
        $upload = fn () => new UploadedFile(tap(tempnam(sys_get_temp_dir(), 'bkc'), fn ($copy) => copy($file, $copy)), 'shop.zip', 'application/zip', null, true);
        $this->post('/api/backups/import', ['backupFile' => $upload()], ['Accept' => 'application/json'])->assertStatus(409)->assertJsonPath('message', $question);
        $this->assertDatabaseCount('backups', 1);
        $this->assertSame($imported, glob(storage_path('app/private/backups/imported_*')) ?: []);

        $restore(['confirmNewer' => true])->assertCreated()->assertJsonPath('data.status', 'success');
        $this->assertEquals(5, DB::table('stocks')->where('id', $stock)->value('quantity'));
        $this->assertDatabaseCount('pos_sales', 1);
    }

    public function test_an_incremental_backup_never_builds_on_a_module_backup(): void
    {
        $make = fn (string $type, int $daysAgo, string $file = 'backup.zip') => Backup::create(['company_id' => $this->store->id, 'file_name' => $file, 'backup_type' => $type,
            'storage_mode' => 'local', 'module_names' => [], 'status' => 'success', 'file_size' => 1, 'encryption_enabled' => false,
            'started_at' => now()->subDays($daysAgo), 'completed_at' => now()->subDays($daysAgo)]);
        $full = $make('full', 3);
        $make('module', 2);
        $make('full', 1, 'imported_20261224.zip');

        $this->assertSame($full->id, $this->backups->findLatestSuccessfulBackup($this->store->id)?->id);
    }

    private function fullBackup(bool $changesOnly = false): string
    {
        $manifest = $this->backups->fullTableManifest();

        return $this->files[] = $this->backups->writeBackupArchive($this->backups->exportTablesToJson($manifest, $this->store->id, null), $manifest,
            'coverage-'.bin2hex(random_bytes(6)), now(), $changesOnly);
    }

    /** @return array<string, int|null> table => the id of its row */
    private function oneRowInEach(array $manifest): array
    {
        $ids = ['stores' => $this->store->id, 'users' => (int) auth()->id()];
        $waiting = array_diff(array_keys($manifest), array_keys($ids));
        while ($waiting) {
            $before = count($waiting);
            foreach ($waiting as $index => $table) {
                $parents = [];
                foreach (Schema::getForeignKeys($table) as $key) {
                    $parents[$key['columns'][0]] = $key['foreign_table'];
                }
                $spec = $manifest[$table];
                if ($spec['scope'] === 'via_parent') {
                    $parents[$spec['local_fk']] = $spec['parent'];
                }
                if (array_diff($parents, array_keys($ids), [$table])) {
                    continue;
                }
                $row = $this->required($table);
                foreach ($parents as $column => $parent) {
                    if ($parent !== $table) {
                        $row[$column] = $ids[$parent];
                    }
                }
                foreach (array_intersect(['store_id', 'company_id', 'source_store_id', 'target_store_id'], Schema::getColumnListing($table)) as $column) {
                    $row[$column] = $this->store->id;
                }
                Schema::hasColumn($table, 'id') ? $ids[$table] = DB::table($table)->insertGetId($row) : $ids[$table] = (int) DB::table($table)->insert($row);
                unset($waiting[$index]);
            }
            $this->assertLessThan($before, count($waiting), 'These tables wait for each other: '.implode(', ', $waiting));
        }

        return $ids;
    }

    private function account(Store $store): int
    {
        return DB::table('ledger_accounts')->where('store_id', $store->id)->value('id')
            ?? DB::table('ledger_accounts')->insertGetId([...$this->required('ledger_accounts'), 'store_id' => $store->id, 'name' => 'Cash']);
    }

    private function oneStock(): array
    {
        $product = DB::table('products')->insertGetId([...$this->required('products'), 'company_id' => $this->store->id, 'name' => 'Shirt', 'updated_at' => now()]);
        $variant = DB::table('product_variants')->insertGetId([...$this->required('product_variants'), 'product_id' => $product]);

        return [...$this->required('stocks'), 'store_id' => $this->store->id, 'product_id' => $product, 'variant_id' => $variant];
    }

    /** A value for every column the table insists on. */
    private function required(string $table): array
    {
        $row = [];
        foreach (Schema::getColumns($table) as $column) {
            if ($column['nullable'] || $column['default'] !== null || $column['auto_increment']) {
                continue;
            }
            $row[$column['name']] = match (true) {
                $column['type'] === 'uuid', $column['name'] === 'uuid' => (string) Str::uuid(),
                str_contains($column['type'], 'date'), str_contains($column['type'], 'timestamp') => '2026-12-01',
                (bool) preg_match("/^enum\('([^']+)'/", $column['type'], $first) => $first[1],
                (bool) preg_match('/int|numeric|decimal|float|double/', $column['type']) => 1,
                str_contains($column['type'], 'time') => '10:00:00',
                str_contains($column['type'], 'json'), str_contains($column['type'], 'longtext') => '{}',
                default => substr('x'.(++$this->texts), -(int) (preg_match('/char\((\d+)\)/', $column['type'], $size) ? $size[1] : 20)),
            };
        }

        return $row;
    }
}
