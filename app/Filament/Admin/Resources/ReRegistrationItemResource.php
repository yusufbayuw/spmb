<?php

namespace App\Filament\Admin\Resources;

use App\Filament\Admin\Resources\ReRegistrationItemResource\Pages;
use App\Models\ReRegistrationItem;
use App\Models\UnitConfiguration;
use App\Services\ConfiguredReRegistrationForm;
use App\Services\ReRegistrationService;
use App\Services\ReRegistrationDocumentService;
use Filament\Forms;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class ReRegistrationItemResource extends Resource
{
    protected static ?string $model = ReRegistrationItem::class;

    protected static ?string $navigationIcon = 'heroicon-o-document-check';

    protected static ?string $navigationLabel = 'Daftar Ulang';

    protected static ?string $navigationGroup = 'Pasca-Pengumuman';

    protected static ?int $navigationSort = 1;

    public static function shouldRegisterNavigation(): bool
    {
        $user = auth()->user();

        if (! $user) {
            return false;
        }

        $latestPublishedConfigurationIds = UnitConfiguration::query()
            ->selectRaw('MAX(id)')
            ->where('status', 'published')
            ->groupBy('unit_id');

        return UnitConfiguration::query()
            ->whereIn('id', $latestPublishedConfigurationIds)
            ->where('post_announcement_enabled', true)
            ->when($user->isTU(), fn (Builder $query): Builder => $query->where('unit_id', $user->unit_id))
            ->exists();
    }

    public static function form(Forms\Form $form): Forms\Form
    {
        return $form->schema([
            Forms\Components\TextInput::make('registration.registration_number')->label('Pendaftaran')->disabled(),
            Forms\Components\TextInput::make('label')->label('Persyaratan')->disabled(),
            Forms\Components\TextInput::make('status')->label('Status')->disabled(),
            Forms\Components\Textarea::make('rejection_reason')->label('Alasan penolakan')->disabled(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('created_at', 'desc')->columns([
            Tables\Columns\TextColumn::make('registration.registration_number')->label('No. Registrasi'),
            Tables\Columns\TextColumn::make('registration.full_name')->label('Pendaftar')->searchable(),
            Tables\Columns\TextColumn::make('registration.unit.name')->label('Unit')->badge(),
            Tables\Columns\TextColumn::make('label')->label('Persyaratan'),
            Tables\Columns\TextColumn::make('answer')
                ->label('Jawaban')
                ->getStateUsing(fn (ReRegistrationItem $record): string => app(ConfiguredReRegistrationForm::class)->displayValue($record))
                ->wrap()
                ->limit(70),
            Tables\Columns\TextColumn::make('original_name')->label('Berkas')->url(fn (ReRegistrationItem $record): ?string => $record->file_path ? route('files.applicant.re-registration.show', $record) : null)->openUrlInNewTab()->placeholder('-'),
            Tables\Columns\TextColumn::make('type')->badge(),
            Tables\Columns\TextColumn::make('status')->badge(),
            Tables\Columns\TextColumn::make('verified_at')->label('Diperiksa')->dateTime('d/m/Y H:i', timezone: config('app.timezone'))->placeholder('-'),
        ])->actions([
            Tables\Actions\Action::make('details')
                ->label('Lihat Jawaban')
                ->icon('heroicon-o-eye')
                ->modalHeading(fn (ReRegistrationItem $record): string => $record->label)
                ->modalContent(fn (ReRegistrationItem $record) => view('filament.admin.re-registration-answer', [
                    'item' => $record,
                    'answer' => app(ConfiguredReRegistrationForm::class)->displayValue($record),
                    'templateUrl' => app(ConfiguredReRegistrationForm::class)->templateUrl($record),
                ]))
                ->modalSubmitAction(false)
                ->modalCancelActionLabel('Tutup'),
            Tables\Actions\Action::make('verify')
                ->label('Verifikasi')
                ->visible(fn (ReRegistrationItem $record): bool => $record->registration?->current_stage === 're_registration'
                    && (bool) auth()->user()?->can('update', $record)
                    && ($record->status === 'submitted'
                        || (! $record->registration->usesNewReRegistrationForm()
                            && in_array($record->status, ['pending', 'rejected'], true))))
                ->form([
                    Forms\Components\Placeholder::make('answer_summary')
                        ->label('Jawaban pendaftar')
                        ->content(fn (ReRegistrationItem $record): string => app(ConfiguredReRegistrationForm::class)->displayValue($record)),
                    Forms\Components\Placeholder::make('answer_detail')
                        ->label('Keterangan')
                        ->content(fn (ReRegistrationItem $record): string => (string) ($record->value['detail'] ?? '-')),
                    Forms\Components\Placeholder::make('document_comparison')
                        ->label('Bandingkan kedua dokumen')
                        ->content(fn (ReRegistrationItem $record) => view('filament.admin.re-registration-answer', [
                            'item' => $record,
                            'answer' => app(ConfiguredReRegistrationForm::class)->displayValue($record),
                            'templateUrl' => app(ConfiguredReRegistrationForm::class)->templateUrl($record),
                        ]))
                        ->visible(fn (ReRegistrationItem $record): bool => app(ReRegistrationDocumentService::class)->requiresUploadBinding($record) && filled($record->file_path)),
                    Forms\Components\Hidden::make('review_source_sha256')->default(fn (ReRegistrationItem $record) => $record->generated_sha256),
                    Forms\Components\Hidden::make('review_file_sha256')->default(fn (ReRegistrationItem $record) => $record->uploaded_file_sha256),
                    Forms\Components\Toggle::make('approved')->label('Disetujui')->default(true)->live(),
                    Forms\Components\Toggle::make('compared_upload')
                        ->label('Saya telah membandingkan isi unggahan dengan PDF sumber terbaru')
                        ->helperText('Konfirmasi pemeriksaan manual, bukan validasi tanda tangan elektronik.')
                        ->default(false)
                        ->visible(fn (ReRegistrationItem $record, Forms\Get $get): bool => (bool) $get('approved')
                            && app(ReRegistrationDocumentService::class)->requiresUploadBinding($record) && filled($record->file_path)),
                    Forms\Components\Textarea::make('reason')->label('Alasan penolakan')->required(fn (Forms\Get $get): bool => ! $get('approved')),
                ])
                ->action(fn (ReRegistrationItem $record, array $data) => app(ReRegistrationService::class)->verify($record, auth()->user(), (bool) $data['approved'], $data['reason'] ?? null,
                    (bool) ($data['compared_upload'] ?? false), $data['review_source_sha256'] ?? null, $data['review_file_sha256'] ?? null)),
            Tables\Actions\Action::make('enroll')
                ->label('Selesaikan Enrollment')
                ->color('success')
                ->visible(fn (ReRegistrationItem $record): bool => $record->registration?->current_stage === 'enrollment' && (bool) auth()->user()?->can('enroll_registration'))
                ->requiresConfirmation()
                ->action(fn (ReRegistrationItem $record) => app(ReRegistrationService::class)->enroll($record->registration, auth()->user())),
        ])->bulkActions([]);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit($record): bool
    {
        return false;
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->whereHas('registration', fn (Builder $registration): Builder => $registration->operational())
            ->with(['registration.unit', 'registration.configuration'])
            ->when(auth()->user()?->isTU(), fn (Builder $q) => $q->whereHas('registration', fn (Builder $registration) => $registration->where('unit_id', auth()->user()->unit_id)));
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListReRegistrationItems::route('/')];
    }
}
