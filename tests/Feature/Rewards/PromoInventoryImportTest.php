<?php

declare(strict_types=1);

use App\Models\Admin;
use App\Models\AuditLog;
use App\Services\SettingsService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;

function promoWorkbook(array ...$sheets): UploadedFile
{
    $file = tmpfile();

    try {
        $writer = new Writer;
        $writer->openToFile(stream_get_meta_data($file)['uri']);
        foreach ($sheets as $index => $rows) {
            if ($index > 0) {
                $writer->addNewSheetAndMakeItCurrent();
            }
            foreach ($rows as $row) {
                $writer->addRow(Row::fromValues($row));
            }
        }
        $writer->close();

        return UploadedFile::fake()->createWithContent('inventory.xlsx', stream_get_contents($file));
    } finally {
        fclose($file);
    }
}

it('imports a multipart workbook with template rows and a scratch-card worksheet on a cloud configuration', function () {
    config(['filesystems.default' => 's3']);
    $page = '/admin/promo-inventory';
    $this->actingAs(Admin::factory()->owner()->create())->get($page)
        ->assertOk()->assertSee('action="/admin/promo-inventory/import"', false)
        ->assertSee('name="spreadsheet"', false);

    $file = promoWorkbook([
        ['code', 'amount'],
        ['TEST-MIXED', '50.00'],
        ['test-mixed', 50],
        ['NO-FRACTION', '50.5'],
        ['SAMPLE-IGNORE', 50],
    ], [
        [],
        ['Scratch Card Number', 'UserName', 'Created Date', 'Generated ?', 'Active', 'Used ?'],
        ['00078', null, null, false, true, false],
        ['USED-CARD', null, null, true, true, true],
        ['DISABLED-CARD', null, null, true, false, false],
        ['UNKNOWN-STATUS', null, null, true, true, null],
    ]);

    $result = $this->from($page)->post($page.'/import', ['spreadsheet' => $file, 'denomination' => 100]);
    $result->assertRedirect($page)->assertSessionHasNoErrors();
    $this->followRedirects($result)->assertSee('Imported 2 codes. Skipped 1 duplicates and 5 invalid rows.');
    $stored = DB::table('promo_codes')->where('code_hash', hash('sha256', '00078'))->first();
    expect(Crypt::decryptString($stored->code_ciphertext))->toBe('00078')
        ->and($stored->denomination_cents)->toBe(10000)
        ->and(DB::table('promo_codes')->where('denomination_cents', 5000)->count())->toBe(1);
    expect(AuditLog::where('action', 'rewards.codes.imported')->first()->meta)
        ->toMatchArray(['batch' => $stored->import_batch_id, 'imported' => 2, 'duplicates' => 1, 'invalid' => 5]);

    DB::table('promo_codes')->where('id', $stored->id)->update(['status' => 'issued']);
    $this->post($page.'/import', ['spreadsheet' => $file, 'denomination' => 500])
        ->assertSessionHas('promoImport', fn ($stats) => $stats['imported'] === 0 && $stats['duplicates'] === 3);
    expect(DB::table('promo_codes')->count())->toBe(2)
        ->and(DB::table('promo_codes')->where('id', $stored->id)->first())->toMatchObject([
            'status' => 'issued', 'import_batch_id' => $stored->import_batch_id, 'denomination_cents' => 10000,
        ]);
});

it('reads a one-column CSV using the enabled default denomination', function () {
    app(SettingsService::class)->set('rewards.denominations', [100]);
    $page = '/admin/promo-inventory';
    $this->actingAs(Admin::factory()->owner()->create())->get($page)->assertDontSee('value="50"', false);
    $file = UploadedFile::fake()->createWithContent('codes.csv', "\xEF\xBB\xBFcode\n00001234\n");
    $this->from($page)->post($page.'/import', ['spreadsheet' => $file, 'denomination' => 50])
        ->assertSessionHasErrors('denomination');
    $this->post($page.'/import', ['spreadsheet' => $file, 'denomination' => 100])
        ->assertSessionHasNoErrors()->assertSessionHas('promoImport', fn ($stats) => $stats['imported'] === 1);
    expect(Crypt::decryptString(DB::table('promo_codes')->value('code_ciphertext')))->toBe('00001234');
});

it('rolls back earlier batches when a later scratch-card sheet is missing its status columns', function () {
    $rows = [['code']];
    foreach (range(1, 501) as $i) {
        $rows[] = ['TEST-ROLLBACK-'.$i];
    }

    $page = '/admin/promo-inventory';
    $result = $this->actingAs(Admin::factory()->owner()->create())->from($page)->post($page.'/import', [
        'spreadsheet' => promoWorkbook($rows, [['Scratch Card Number', 'Active'], ['TEST-902', true]]),
        'denomination' => 50,
    ]);
    $result->assertRedirect($page)->assertSessionHasErrors('spreadsheet');
    $this->followRedirects($result)->assertSee('The scratch-card export must include the Active and Used columns.');
    expect(DB::table('promo_codes')->count())->toBe(0)
        ->and(AuditLog::where('action', 'rewards.codes.imported')->count())->toBe(0);
});

it('requires an admin session to submit an import', function () {
    $this->post('/admin/promo-inventory/import')->assertRedirect('/admin/login');
    expect(DB::table('promo_codes')->count())->toBe(0);
});

it('denies imports to a non-owner', function (string $role) {
    $this->actingAs(Admin::factory()->create(['role' => $role]))
        ->post('/admin/promo-inventory/import')->assertForbidden();
    expect(DB::table('promo_codes')->count())->toBe(0);
})->with(['marketer', 'viewer']);

it('rejects wrong extensions, corrupt workbooks and oversized uploads', function () {
    $page = '/admin/promo-inventory';
    $this->actingAs(Admin::factory()->owner()->create())->from($page);
    foreach ([
        UploadedFile::fake()->createWithContent('codes.xls', "code,amount\nTEST-FILE,50\n"),
        UploadedFile::fake()->createWithContent('broken.xlsx', 'This is not an Excel workbook.'),
        UploadedFile::fake()->create('large.xlsx', 10241),
    ] as $file) {
        $this->post($page.'/import', ['spreadsheet' => $file, 'denomination' => 50])
            ->assertRedirect($page)->assertSessionHasErrors('spreadsheet');
    }
    expect(DB::table('promo_codes')->count())->toBe(0);
});
