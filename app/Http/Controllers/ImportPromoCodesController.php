<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Filament\Pages\PromoInventory;
use App\Services\Rewards\PromoImportService;
use App\Services\Rewards\RewardService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use OpenSpout\Common\Exception\OpenSpoutException;
use Throwable;

final class ImportPromoCodesController
{
    public function __invoke(Request $request, PromoImportService $importer, RewardService $rewards): RedirectResponse
    {
        abort_unless(PromoInventory::canAccess(), 403);

        $allowed = $rewards->denominations();
        $file = $request->file('spreadsheet');
        $isWorkbook = $file instanceof UploadedFile && strtolower($file->getClientOriginalExtension()) === 'xlsx';
        $input = $request->validate([
            'spreadsheet' => [
                'bail', 'required', 'file', 'max:10240', 'extensions:xlsx,csv',
                $isWorkbook ? 'mimes:xlsx,zip' : 'mimes:csv,txt',
            ],
            'denomination' => ['required', 'integer', Rule::in($allowed)],
        ], ['denomination.in' => 'Choose a denomination enabled in Reward Settings.']);

        try {
            $result = $importer->import($input['spreadsheet'], (int) $input['denomination'], $allowed);
        } catch (ValidationException $e) {
            throw $e;
        } catch (Throwable $e) {
            report($e);

            throw ValidationException::withMessages([
                'spreadsheet' => $e instanceof OpenSpoutException
                    ? 'The spreadsheet could not be read. Open it in Excel and save it as XLSX or CSV, then try again.'
                    : 'The import could not be saved. Please try again.',
            ]);
        }

        return redirect(PromoInventory::getUrl())->withInput($request->only('denomination'))
            ->with('promoImport', $result);
    }
}
