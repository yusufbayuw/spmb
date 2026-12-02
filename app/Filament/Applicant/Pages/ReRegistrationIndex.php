<?php

namespace App\Filament\Applicant\Pages;

use App\Models\Registration;
use Filament\Pages\Page;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

class ReRegistrationIndex extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-document-check';
    protected static ?string $navigationLabel = 'Daftar Ulang';
    protected static ?string $title = 'Daftar Ulang';
    protected static ?string $slug = 'daftar-ulang';
    protected static ?int $navigationSort = 3;
    protected static string $view = 'filament.applicant.pages.re-registration-index';

    private static function eligible(): Builder
    {
        return Registration::query()->operational()->where('user_id', auth()->id())
            ->where(function (Builder $query): void {
                $query->where('current_stage', 're_registration')
                    ->orWhere(fn (Builder $finished) => $finished->whereIn('current_stage', ['enrollment', 'completed'])
                        ->whereHas('reRegistrationItems'));
            });
    }

    public static function canAccess(): bool
    {
        return (bool) (auth()->user()?->is_active && auth()->user()?->isUser() && self::eligible()->exists());
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canAccess();
    }

    public function registrations(): Collection
    {
        abort_unless(static::canAccess(), 403);

        return self::eligible()->with(['unit', 'opening.studyProgram'])->latest()->get();
    }
}
