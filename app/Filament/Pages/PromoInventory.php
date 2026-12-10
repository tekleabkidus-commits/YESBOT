<?php

namespace App\Filament\Pages;

use App\Http\Controllers\ImportPromoCodesController;
use App\Services\AuditLogger;
use App\Services\Rewards\RewardService;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Pages\PageConfiguration;
use Filament\Panel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Livewire\WithPagination;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;

class PromoInventory extends Page
{
    use WithPagination;

    protected string $view = 'filament.pages.promo-inventory';
    protected static ?string $navigationLabel = 'Promo Codes';
    protected static string|\UnitEnum|null $navigationGroup = 'Rewards';
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-ticket';
    protected static ?int $navigationSort = 2;
    public string $filter = 'all';
    public string $searchTerm = '';

    public static function canAccess(): bool
    {
        return auth()->user()?->isOwner() === true;
    }

    public static function routes(Panel $panel, ?PageConfiguration $configuration = null): void
    {
        parent::routes($panel, $configuration);

        Route::post(static::getRoutePath($panel).'/import', ImportPromoCodesController::class)
            ->middleware(static::getRouteMiddleware($panel))
            ->name(static::getRelativeRouteName($panel).'.import');
    }

    public function setFilter(string $value): void
    {
        abort_unless(in_array($value, ['all', 'available', 'issued', 'disabled'], true), 422);
        $this->filter = $value;
        $this->resetPage();
    }

    public function searchInventory(): void
    {
        abort_unless(static::canAccess(), 403);
        $this->searchTerm = mb_substr(trim($this->searchTerm), 0, 80);
        $this->resetPage();
    }

    public function setStatus(int $id, string $status): void
    {
        abort_unless(static::canAccess(), 403);
        abort_unless(in_array($status, ['disabled', 'available'], true), 422);
        $original = $status === 'disabled' ? 'available' : 'disabled';
        $updated = DB::table('promo_codes')->where('id', $id)->where('status', $original)
            ->update(['status' => $status, 'updated_at' => now()]);
        if ($updated) {
            app(AuditLogger::class)->log('rewards.code.status_changed', null, ['code_id' => $id, 'to' => $status]);
            Notification::make()->title('Promo code updated')->success()->send();
        }
    }

    public function template(): \Symfony\Component\HttpFoundation\BinaryFileResponse
    {
        abort_unless(static::canAccess(), 403);
        $path = tempnam(sys_get_temp_dir(), 'yesbot-promo-').'.xlsx';
        $writer = new Writer;
        $writer->openToFile($path);
        $writer->addRow(Row::fromValues(['code', 'amount']));
        $writer->addRow(Row::fromValues(['YOUR-UNUSED-PROMO-001', 50]));
        $writer->addRow(Row::fromValues(['YOUR-UNUSED-PROMO-002', 100]));
        $writer->addRow(Row::fromValues(['YOUR-UNUSED-PROMO-003', 500]));
        $writer->close();

        return response()->download($path, 'yesbot-promo-template.xlsx')->deleteFileAfterSend(true);
    }

    protected function getViewData(): array
    {
        $stock = DB::table('promo_codes')->select('denomination_cents', 'status')
            ->selectRaw('count(*) as count')->groupBy('denomination_cents', 'status')
            ->orderBy('denomination_cents')->get();
        $codes = DB::table('promo_codes as p')
            ->leftJoin('users as u', 'u.id', '=', 'p.issued_to_user_id')
            ->when($this->filter !== 'all', fn ($q) => $q->where('p.status', $this->filter))
            ->when(ctype_digit($this->searchTerm), function ($q) {
                $id = (int) $this->searchTerm;
                $q->where(fn ($q) => $q->where('p.id', $id)->orWhere('u.tg_chat_id', $id));
            })
            ->when($this->searchTerm !== '' && ! ctype_digit($this->searchTerm), fn ($q) => $q->whereRaw('1=0'))
            ->select('p.id', 'p.denomination_cents', 'p.status', 'p.import_batch_id', 'p.issued_at', 'p.created_at', 'u.tg_chat_id')
            ->orderByDesc('p.id')->paginate(25);
        return [
            'denominations' => app(RewardService::class)->denominations(),
            'stock' => $stock, 'codes' => $codes,
            'inventoryTotal' => DB::table('promo_codes')->count(),
            'inventoryAvailable' => DB::table('promo_codes')->where('status', 'available')->count(),
            'inventoryIssued' => DB::table('promo_codes')->where('status', 'issued')->count(),
            'inventoryDisabled' => DB::table('promo_codes')->where('status', 'disabled')->count(),
        ];
    }
}
