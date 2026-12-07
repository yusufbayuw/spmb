<?php

namespace App\Filament\Admin\Resources;

use App\Rules\GraduationYear;
use App\Filament\Admin\Resources\RegistrationResource\Pages;
use App\Filament\Forms\ParentInfoFields;
use App\Filament\Forms\RegionFields;
use App\Models\Registration;
use App\Models\RegistrationOpening;
use App\Models\RegistrationPathway;
use App\Models\UnitConfiguration;
use App\Models\Unit;
use App\Services\ConfiguredRegistrationForm;
use App\Services\AdmissionTerminology;
use App\Services\RegistrationCardService;
use App\Services\RegistrationConsentService;
use App\Services\RegistrationWorkflowService;
use App\Services\RegistrationEmailDeliveryService;
use App\Services\RegistrationManualEmailService;
use App\Services\ApplicantEmailCorrectionService;
use App\Models\MailDeliveryAttempt;
use App\Services\UnitConfigurationService;
use App\Services\RegistrationTableColumnService;
use App\Services\ReRegistrationConfigurationInjectionService;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\Rules\Unique;
use Illuminate\Validation\ValidationException;

class RegistrationResource extends Resource
{
    protected static ?string $model = Registration::class;

    protected static ?string $navigationIcon = 'heroicon-o-clipboard-document-list';

    protected static ?string $navigationLabel = 'Pendaftaran';

    protected static ?string $modelLabel = 'Pendaftaran';

    protected static ?string $pluralModelLabel = 'Pendaftaran';

    protected static ?string $navigationGroup = 'Pendaftaran';

    protected static ?int $navigationSort = 1;

    public static function statusOptions(): array
    {
        return [
            'draft' => 'Draft',
            'submitted' => 'Terkirim',
            'verified' => 'Terverifikasi',
            'payment_pending' => 'Menunggu Pembayaran',
            'payment_uploaded' => 'Bukti Bayar Terupload',
            'payment_verified' => 'Pembayaran Terverifikasi',
            'accepted' => 'Diterima',
            'confirmed' => 'Kursi Dikonfirmasi',
            'enrolled' => 'Terdaftar Resmi',
            'rejected' => 'Ditolak',
            'waiting_list' => 'Daftar Tunggu',
        ];
    }

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Placeholder::make('custom_answers_display')
                ->label('Informasi Tambahan Tersimpan')
                ->content(fn (?Registration $record) => view('registration.custom-answers', ['registration' => $record]))
                ->columnSpanFull(),
            Forms\Components\Section::make('Perbarui Jawaban Tambahan')
                ->description('Isian mengikuti jenis dan opsi pada versi konfigurasi pendaftaran ini. Dokumen dan field lama yang tidak dikenal tetap ditampilkan di ringkasan, bukan diubah otomatis.')
                ->schema(fn (?Registration $record): array => $record
                    ? app(ConfiguredRegistrationForm::class)->staffEditableCustomFields($record)
                    : [])
                ->visible(fn (?Registration $record): bool => (bool) ($record?->configuration
                    && app(ConfiguredRegistrationForm::class)->staffEditableCustomDefinitions($record->configuration) !== []))
                ->hiddenOn('create')
                ->columns(['default' => 1, 'md' => 2])
                ->columnSpanFull(),
            Forms\Components\Placeholder::make('academic_profile_display')
                ->label('Nilai & Prestasi')
                ->content(fn (?Registration $record) => view('registration.academic-profile', ['registration' => $record?->loadMissing(['configuration', 'academicScores', 'achievements'])]))
                ->visible(fn (?Registration $record): bool => (bool) ($record && ($record->academicScores->isNotEmpty() || $record->achievements->isNotEmpty())))
                ->columnSpanFull(),
            Forms\Components\Section::make('Kepemilikan Pendaftaran')
                ->columns(['default' => 1, 'md' => 2])
                ->schema([
                    Forms\Components\Select::make('user_id')
                        ->label('Akun Pendaftar')
                        ->relationship('user', 'name')
                        ->searchable(['name', 'email'])
                        ->preload()
                        ->required(),
                    Forms\Components\Select::make('registration_opening_id')
                        ->label('Pembukaan Pendaftaran')
                        ->relationship(
                            'opening',
                            'academic_year',
                            fn (Builder $query): Builder => $query
                                ->operational()
                                ->when(
                                    auth()->user()?->isTU() && auth()->user()?->unit_id,
                                    fn (Builder $openingQuery): Builder => $openingQuery->where('unit_id', auth()->user()->unit_id),
                                ),
                        )
                        ->getOptionLabelFromRecordUsing(fn (RegistrationOpening $record): string => $record->loadMissing('unit')->label())
                        ->searchable(['academic_year', 'wave'])
                        ->preload()
                        ->live()
                        ->afterStateUpdated(function ($state, Forms\Set $set): void {
                            $opening = RegistrationOpening::query()->find($state);
                            $set('registration_pathway_id', null);
                            if ($opening) {
                                $set('unit_id', $opening->unit_id);
                            }
                        })
                        ->disabled(fn (?Registration $record): bool => filled($record?->registration_opening_id))
                        ->dehydrated()
                        ->required(),
                    Forms\Components\Select::make('unit_id')
                        ->label('Unit / Institusi')
                        ->relationship(
                            'unit',
                            'name',
                            fn (Builder $query): Builder => $query
                                ->operational()
                                ->when(
                                    auth()->user()?->isTU() && auth()->user()?->unit_id,
                                    fn (Builder $unitQuery): Builder => $unitQuery->whereKey(auth()->user()->unit_id),
                                ),
                        )
                        ->default(fn () => auth()->user()?->isTU() ? auth()->user()?->unit_id : null)
                        ->disabled(fn (Forms\Get $get): bool => filled($get('registration_opening_id')) || (auth()->user()?->isTU() ?? false))
                        ->dehydrated()->searchable()->preload()->required(),
                    Forms\Components\Select::make('registration_pathway_id')
                        ->label('Jalur Pendaftaran')
                        ->options(fn (Forms\Get $get, ?Registration $record): array => static::pathwayOptions(
                            $get('registration_opening_id'),
                            $get('unit_id'),
                            $record,
                        ))
                        ->searchable()
                        ->preload()
                        ->required(),
                    Forms\Components\Select::make('registrant_type')
                        ->label('Yang Mendaftarkan')
                        ->options(fn (Forms\Get $get, ?Registration $record): array => [
                            'parent' => 'Orang Tua / Wali',
                            'self' => app(AdmissionTerminology::class)->applicantSelfOption(static::adminIsHigherEducation($get('registration_opening_id'), $get('unit_id'), $record)),
                        ])
                        ->required()->live(),
                    Forms\Components\Select::make('registrant_relationship')
                        ->label(fn (Forms\Get $get, ?Registration $record): string => app(AdmissionTerminology::class)
                            ->applicantRelationshipLabel(static::adminIsHigherEducation($get('registration_opening_id'), $get('unit_id'), $record)))
                        ->options(function (Forms\Get $get, ?Registration $record): array {
                            $configuration = $record?->configuration;

                            if (! $configuration) {
                                $unitId = RegistrationOpening::query()
                                    ->whereKey($get('registration_opening_id'))
                                    ->value('unit_id')
                                    ?: $get('unit_id');

                                $configuration = $unitId
                                    ? app(UnitConfigurationService::class)->current((int) $unitId)
                                    : null;
                            }

                            return $configuration?->registrantRelationshipOptions($record?->registrant_relationship)
                                ?? UnitConfiguration::defaultRegistrantRelationshipOptionMap();
                        })
                        ->visible(fn (Forms\Get $get): bool => $get('registrant_type') === 'parent'),
                    Forms\Components\TextInput::make('registration_number')->label('No. Registrasi')->disabled()->dehydrated(false),
                    Forms\Components\TextInput::make('current_stage')
                        ->label('Tahap Saat Ini')
                        ->formatStateUsing(fn ($state) => Registration::STAGES[$state] ?? $state)
                        ->disabled()->dehydrated(false),
                ]),

            Forms\Components\Section::make(fn (Forms\Get $get, ?Registration $record): string => app(AdmissionTerminology::class)
                ->applicantIdentityHeading(static::adminIsHigherEducation($get('registration_opening_id'), $get('unit_id'), $record)))
                ->columns(['default' => 1, 'md' => 2, 'xl' => 3])
                ->schema(fn (?Registration $record): array => app(ConfiguredRegistrationForm::class)
                    ->applyBuiltinOverridesToSchema([
                    Forms\Components\TextInput::make('nik')
                        ->label('NIK')->validationAttribute('NIK')->required()->length(16)
                        ->unique(
                            ignoreRecord: true,
                            modifyRuleUsing: fn (Unique $rule, Forms\Get $get): Unique => $rule
                                ->where('registration_opening_id', $get('registration_opening_id')),
                        ),
                    Forms\Components\TextInput::make('full_name')->label('Nama Lengkap')->required()->maxLength(150)->columnSpan(['default' => 1, 'md' => 2]),
                    Forms\Components\TextInput::make('nisn')->label('NISN')->rule('digits:10')->maxLength(10),
                    Forms\Components\TextInput::make('nickname')->label('Nama Panggilan')->maxLength(50),
                    Forms\Components\Select::make('gender')->label('Jenis Kelamin')->options(['L' => 'Laki-laki', 'P' => 'Perempuan'])->required(),
                    Forms\Components\Select::make('religion')->label('Agama')->options(['Islam' => 'Islam', 'Kristen' => 'Kristen', 'Katolik' => 'Katolik', 'Hindu' => 'Hindu', 'Buddha' => 'Buddha', 'Konghucu' => 'Konghucu'])->default('Islam'),
                    Forms\Components\TextInput::make('birth_place')->label('Tempat Lahir')->required(),
                    Forms\Components\DatePicker::make('birth_date')->label('Tanggal Lahir')->required()->native(false)->maxDate(now()),
                    Forms\Components\TextInput::make('phone')->label('Telepon')->tel(),
                    Forms\Components\TextInput::make('email')->label('Email')->email(),
                    Forms\Components\Textarea::make('home_address')->label('Alamat Rumah')->required()->columnSpanFull(),
                    ...RegionFields::schema(true),
                    Forms\Components\TextInput::make('previous_school')->label('Sekolah Asal')->columnSpan(['default' => 1, 'md' => 2]),
                    Forms\Components\TextInput::make('graduation_year')->label('Tahun Lulus')->rules([new GraduationYear()])
                        ->numeric(),
                ], $record?->configuration)),

            Forms\Components\Section::make('Data Orang Tua')
                ->description('Data ayah dan ibu dipisahkan agar mudah diperiksa oleh TU.')
                ->relationship('parentInfo')
                ->schema(fn (?Registration $record): array => app(ConfiguredRegistrationForm::class)
                    ->applyBuiltinOverridesToSchema(ParentInfoFields::schema(), $record?->configuration)),

            Forms\Components\Section::make('Persetujuan Data Pribadi')
                ->description('Snapshot naskah yang benar-benar disetujui pendaftar. Riwayat ini tidak berubah ketika template pada konfigurasi berikutnya diperbarui.')
                ->schema([
                    Forms\Components\Placeholder::make('privacy_consent_audit')
                        ->label('')
                        ->content(function (?Registration $record) {
                            $consent = $record?->loadMissing(['consent.configuration'])->consent;

                            return view('registration.consent-summary', [
                                'consent' => $consent,
                                'content' => $consent
                                    ? app(RegistrationConsentService::class)->sanitizeHtml((string) $consent->content_snapshot)
                                    : '',
                            ]);
                        })
                        ->columnSpanFull(),
                ])
                ->hiddenOn('create'),

            Forms\Components\Section::make('Validasi')
                ->description('TU dapat memvalidasi atau meminta revisi langsung dari halaman Edit Pendaftaran.')
                ->columns(['default' => 1, 'md' => 2])
                ->schema([
                    Forms\Components\Select::make('data_validation_status')
                        ->label('Status Validasi')
                        ->options(['pending' => 'Menunggu Validasi', 'valid' => 'Valid', 'revision' => 'Perlu Revisi'])
                        ->required()
                        ->disabled(fn (?Registration $record): bool => ! ($record && $record->isOperational() && $record->current_stage === 'data_validation' && (auth()->user()?->can('validate_data_registration') ?? false))),
                    Forms\Components\DateTimePicker::make('data_validated_at')
                        ->label('Divalidasi pada')
                        ->timezone(config('app.timezone'))
                        ->native(false)
                        ->displayFormat('d/m/Y H:i')
                        ->seconds(false)
                        ->disabled()
                        ->dehydrated(false),
                    Forms\Components\Textarea::make('data_validation_notes')
                        ->label('Catatan Validasi')
                        ->helperText('Wajib diisi bila meminta revisi.')
                        ->required(fn (Forms\Get $get): bool => $get('data_validation_status') === 'revision')
                        ->disabled(fn (?Registration $record): bool => ! ($record && $record->isOperational() && $record->current_stage === 'data_validation' && (auth()->user()?->can('validate_data_registration') ?? false)))
                        ->columnSpanFull(),
                ])
                ->hiddenOn('create'),
        ]);
    }

    private static function adminIsHigherEducation(mixed $openingId, mixed $unitId, ?Registration $record): ?bool
    {
        $targetUnitId = $record?->unit_id
            ?: RegistrationOpening::query()->whereKey($openingId)->value('unit_id')
            ?: $unitId;

        if (! $targetUnitId) {
            return null;
        }

        return Unit::query()->whereKey((int) $targetUnitId)->where('institution_type', 'university')->exists();
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->persistSortInSession()
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->withExists(['continuationLink as is_alumni']))
            ->columns((function () use ($table): array {
                $visibility = app(RegistrationTableColumnService::class);
                $displayUnit = $visibility->activeUnit($table);

                $coreColumns = [
                // Keep the participant's name sticky; NIK is a separate, non-sticky column.
                // The name remains visible so hiding other columns cannot remove the row's identity.
                Tables\Columns\TextColumn::make('full_name')->label('Calon Peserta')
                    ->searchable(['full_name', 'nisn'])
                    ->sortable()
                    ->extraHeaderAttributes(['class' => 'spmb-registration-sticky-identity'])
                    ->extraCellAttributes(['class' => 'spmb-registration-sticky-identity']),
                Tables\Columns\TextColumn::make('nik')->label('NIK')
                    ->searchable()->copyable()->sortable()->toggleable(isToggledHiddenByDefault: ! $visibility->showByDefault($displayUnit, 'nik')),
                Tables\Columns\TextColumn::make('registration_number')->label('No. Registrasi')
                    ->searchable()->copyable()->placeholder('Belum diterbitkan')->sortable()->toggleable(isToggledHiddenByDefault: ! $visibility->showByDefault($displayUnit, 'registration_number')),
                Tables\Columns\TextColumn::make('unit.name')->label('Unit')
                    ->badge()->sortable()->toggleable(isToggledHiddenByDefault: ! $visibility->showByDefault($displayUnit, 'unit.name')),
                Tables\Columns\TextColumn::make('opening.academic_year')->label('Tahun Ajaran')
                    ->placeholder('-')->sortable()->toggleable(isToggledHiddenByDefault: ! $visibility->showByDefault($displayUnit, 'opening.academic_year')),
                Tables\Columns\TextColumn::make('is_alumni')->label('Alumni')
                    ->badge()
                    ->formatStateUsing(fn ($state): string => $state ? 'Alumni' : 'Non-Alumni')
                    ->color(fn ($state): string => $state ? 'success' : 'gray')
                    ->sortable(query: fn (Builder $query, string $direction): Builder => $query->orderBy('is_alumni', $direction))
                    ->toggleable(isToggledHiddenByDefault: ! $visibility->showByDefault($displayUnit, 'is_alumni')),
                Tables\Columns\TextColumn::make('opening.wave')->label('Gelombang')
                    ->placeholder('-')->sortable()->toggleable(isToggledHiddenByDefault: ! $visibility->showByDefault($displayUnit, 'opening.wave')),
                Tables\Columns\TextColumn::make('pathway.name')->label('Jalur')
                    ->badge()->placeholder('-')->sortable()->toggleable(isToggledHiddenByDefault: ! $visibility->showByDefault($displayUnit, 'pathway.name')),
                Tables\Columns\TextColumn::make('opening.registration_fee')->label('Biaya Formulir')
                    ->money('IDR', locale: 'id')->placeholder('-')->sortable()->toggleable(isToggledHiddenByDefault: ! $visibility->showByDefault($displayUnit, 'opening.registration_fee')),
                Tables\Columns\TextColumn::make('current_stage')->label('Tahap')
                    ->badge()->formatStateUsing(fn ($state, Registration $record): string => $record->stageLabel())
                    ->sortable()->toggleable(isToggledHiddenByDefault: ! $visibility->showByDefault($displayUnit, 'current_stage')),
                Tables\Columns\TextColumn::make('lifecycle_status')
                    ->label('Lifecycle')->badge()
                    ->formatStateUsing(fn ($state) => Registration::LIFECYCLE_STATUSES[$state] ?? $state)
                    ->color(fn ($state) => match ($state) {
                        'active' => 'success',
                        'withdrawn' => 'warning',
                        'cancelled' => 'danger',
                        default => 'gray',
                    })
                    ->sortable()->toggleable(isToggledHiddenByDefault: ! $visibility->showByDefault($displayUnit, 'lifecycle_status')),
                Tables\Columns\TextColumn::make('created_at')->label('Tanggal Daftar')
                    ->dateTime('d/m/Y H:i', timezone: config('app.timezone'))
                    ->sortable()->toggleable(isToggledHiddenByDefault: ! $visibility->showByDefault($displayUnit, 'created_at')),
                ];

                $extraColumns = [];
                $options = $displayUnit ? $visibility->options($displayUnit) : RegistrationTableColumnService::LABELS;

                if (! $displayUnit && ! \App\Support\SpmbOperationalMode::allowsHigherEducation()) {
                    unset($options['study_program']);
                }

                if (array_key_exists('study_program', $options)) {
                    $extraColumns[] = Tables\Columns\TextColumn::make('study_program')
                        ->label('Program Studi')
                        ->getStateUsing(fn (Registration $record): string => $record->unit?->isHigherEducation()
                            ? ($record->opening?->studyProgram?->label() ?? '-')
                            : '-')
                        ->toggleable(isToggledHiddenByDefault: ! $visibility->showByDefault($displayUnit, 'study_program'));
                }

                foreach (RegistrationTableColumnService::LABELS as $key => $label) {
                    if (in_array($key, [...RegistrationTableColumnService::DEFAULT_COLUMNS, 'study_program'], true)
                        || ! array_key_exists($key, $options)) {
                        continue;
                    }

                    $column = Tables\Columns\TextColumn::make($key)
                        ->label($label)
                        ->placeholder('-')
                        ->toggleable(isToggledHiddenByDefault: ! $visibility->showByDefault($displayUnit, $key))
                        ->sortable();

                    if (in_array($key, ['nisn', 'nickname', 'phone', 'email', 'previous_school'], true)) {
                        $column->searchable();
                    }

                    if ($key === 'birth_date') {
                        $column->date('d/m/Y');
                    }

                    $extraColumns[] = $column;
                }

                if ($displayUnit) {
                    $configuration = app(UnitConfigurationService::class)->current((int) $displayUnit->id);
                    foreach ($configuration?->fields ?? [] as $definition) {
                        if (! is_array($definition) || ! array_key_exists('custom:'.($definition['key'] ?? ''), $options)) {
                            continue;
                        }

                        $fieldKey = (string) $definition['key'];
                        $fieldType = (string) ($definition['type'] ?? 'text');
                        $extraColumns[] = Tables\Columns\TextColumn::make('custom:'.$fieldKey)
                            ->label((string) ($definition['label'] ?? $fieldKey))
                            ->getStateUsing(function (Registration $record) use ($fieldKey, $fieldType): string {
                                $value = data_get($record->custom_answers, $fieldKey);

                                if ($value === null || $value === '' || $value === []) {
                                    return '-';
                                }

                                if ($fieldType === 'file') {
                                    return 'Sudah diunggah';
                                }

                                if ($fieldType === 'boolean') {
                                    return (string) $value === '1' ? 'Ya' : 'Tidak';
                                }

                                if (is_array($value)) {
                                    return implode(', ', array_map('strval', array_filter($value, 'is_scalar')));
                                }

                                return is_scalar($value) ? (string) $value : '-';
                            })
                            ->limit(65)
                            ->toggleable(isToggledHiddenByDefault: ! $visibility->showByDefault($displayUnit, 'custom:'.$fieldKey));
                    }
                }

                return [...$coreColumns, ...$extraColumns];
            })())
            ->filters([
                Tables\Filters\SelectFilter::make('unit_id')->label('Unit')->relationship('unit', 'name'),
                Tables\Filters\SelectFilter::make('registration_opening_id')
                    ->label('Pembukaan')
                    ->options(fn (): array => RegistrationOpening::query()
                        ->operational()
                        ->with('unit')
                        ->when(auth()->user()?->isTU() && auth()->user()?->unit_id, fn (Builder $query): Builder => $query->where('unit_id', auth()->user()->unit_id))
                        ->latest()->get()
                        ->mapWithKeys(fn (RegistrationOpening $opening): array => [$opening->id => $opening->label()])
                        ->all()),
                Tables\Filters\SelectFilter::make('current_stage')->label('Tahap')->options(Registration::STAGES),
                Tables\Filters\SelectFilter::make('lifecycle_status')
                    ->label('Lifecycle')
                    ->options(Registration::LIFECYCLE_STATUSES),
                Tables\Filters\SelectFilter::make('registrant_type')->label('Pendaftar')->options(['parent' => 'Orang Tua/Wali', 'self' => 'Anak Langsung']),
                Tables\Filters\TernaryFilter::make('alumni')->label('Alumni')
                    ->trueLabel('Alumni')->falseLabel('Non-Alumni')
                    ->queries(
                        true: fn (Builder $query): Builder => $query->whereHas('continuationLink'),
                        false: fn (Builder $query): Builder => $query->whereDoesntHave('continuationLink'),
                    ),
            ])
            ->actions([
                Tables\Actions\Action::make('printRegistrationForm')
                    ->label('Cetak Formulir')
                    ->icon('heroicon-o-printer')
                    ->color('gray')
                    ->visible(fn (Registration $record): bool => (bool) (auth()->user()?->isAdmin()
                        || (auth()->user()?->isTU() && (int) auth()->user()->unit_id === (int) $record->unit_id)))
                    ->url(fn (Registration $record): string => route('registration.printable-form', $record))
                    ->openUrlInNewTab(),
                Tables\Actions\Action::make('viewApplicantCard')
                    ->label('Kartu Pendaftaran')
                    ->icon('heroicon-o-identification')
                    ->color('gray')
                    ->visible(fn (Registration $record): bool => static::canViewApplicantCard($record))
                    ->url(fn (Registration $record): string => route('registration.card', $record))
                    ->openUrlInNewTab(),
                Tables\Actions\Action::make('viewTestCard')
                    ->label('Kartu Tes')
                    ->icon('heroicon-o-academic-cap')
                    ->color('gray')
                    ->visible(fn (Registration $record): bool => static::canViewTestCard($record))
                    ->url(fn (Registration $record): string => route('registration.test-card', $record))
                    ->openUrlInNewTab(),
                Tables\Actions\Action::make('validateData')
                    ->label('Validasi Data')->icon('heroicon-o-check-badge')->color('info')
                    ->visible(fn (Registration $record) => $record->isOperational() && auth()->user()?->can('validate_data_registration') && $record->current_stage === 'data_validation')
                    ->form([
                        Forms\Components\Toggle::make('approved')->label('Data Valid')->default(true),
                        Forms\Components\Textarea::make('notes')->label('Catatan'),
                    ])
                    ->action(function (Registration $record, array $data) {
                        app(RegistrationWorkflowService::class)->validateData($record, auth()->user(), (bool) $data['approved'], $data['notes'] ?? null);
                        $record->refresh();
                        if (! (bool) $data['approved']) {
                            Notification::make()->title('Data dikembalikan untuk revisi')->warning()->send();
                        } elseif ($record->current_stage === 'payment') {
                            Notification::make()->title('Data valid & VA masuk antrean email')->success()->send();
                        } else {
                            Notification::make()->title('Data valid, tetapi pool VA unit kosong')->body('Upload pool VA agar sistem dapat melakukan assignment otomatis.')->warning()->send();
                        }
                    }),
                Tables\Actions\Action::make('assignVa')
                    ->label('Assign VA dari Pool')->icon('heroicon-o-credit-card')->color('warning')->requiresConfirmation()
                    ->visible(fn (Registration $record) => $record->isOperational() && auth()->user()?->can('send_va_registration') && $record->current_stage === 'virtual_account')
                    ->action(function (Registration $record) {
                        $payment = app(RegistrationWorkflowService::class)->assignAvailableVirtualAccount($record, auth()->user());
                        $payment
                            ? Notification::make()->title('VA berhasil di-assign; email masuk queue')->success()->send()
                            : Notification::make()->title('Pool VA unit kosong')->body('Upload nomor VA terlebih dahulu pada menu Pool Virtual Account.')->warning()->send();
                    }),
                Tables\Actions\Action::make('composeApplicantEmail')
                    ->label('Kirim Pesan Email')
                    ->icon('heroicon-o-paper-airplane')
                    ->color('primary')
                    ->visible(fn (Registration $record): bool => auth()->user() !== null
                        && app(RegistrationManualEmailService::class)->canCompose(auth()->user(), $record))
                    ->modalHeading('Kirim email kepada pendaftar')
                    ->modalDescription('Email informasi satu arah. Tidak mengubah status, tahapan pendaftaran, ataupun data seleksi. Pengiriman menggunakan antrean.')
                    ->form([
                        Forms\Components\TextInput::make('subject')
                            ->label('Subjek')
                            ->required()
                            ->maxLength(150),
                        Forms\Components\RichEditor::make('body')
                            ->label('Isi pesan')
                            ->toolbarButtons(['bold', 'italic', 'underline', 'strike', 'link', 'h2', 'h3', 'blockquote', 'bulletList', 'orderedList', 'undo', 'redo'])
                            ->required()
                            ->maxLength(15000)
                            ->columnSpanFull(),
                        Forms\Components\Textarea::make('reason')
                            ->label('Alasan administrasi')
                            ->required()
                            ->maxLength(300),
                    ])
                    ->modalSubmitActionLabel('Antrekan Email')
                    ->requiresConfirmation()
                    ->action(function (Registration $record, array $data): void {
                        app(RegistrationManualEmailService::class)->send(
                            $record, auth()->user(), $data['subject'], $data['body'], $data['reason']
                        );

                        Notification::make()
                            ->title('Pesan masuk antrean email')
                            ->body('Pantau status pengiriman pada Riwayat Email.')
                            ->success()->send();
                    }),
                Tables\Actions\Action::make('resendEmail')
                    ->label('Kirim Ulang Email')
                    ->icon('heroicon-o-envelope')
                    ->color('info')
                    ->visible(fn (Registration $record): bool => auth()->user() !== null
                        && app(RegistrationEmailDeliveryService::class)->canManage(auth()->user(), $record)
                        && app(RegistrationEmailDeliveryService::class)->availableTypes($record) !== [])
                    ->modalHeading('Kirim ulang email pendaftaran')
                    ->modalDescription('Mengirim ulang informasi yang sudah sah, tanpa mengubah tahap pendaftaran, nomor VA, ataupun hasil seleksi.')
                    ->form([
                        Forms\Components\Select::make('type')
                            ->label('Jenis email')
                            ->options(fn (Registration $record): array => app(RegistrationEmailDeliveryService::class)->availableTypes($record))
                            ->required(),
                        Forms\Components\Textarea::make('reason')
                            ->label('Alasan pengiriman ulang')
                            ->required()
                            ->maxLength(500),
                    ])
                    ->action(function (Registration $record, array $data): void {
                        app(RegistrationEmailDeliveryService::class)->resend(
                            $record, auth()->user(), $data['type'], $data['reason']
                        );

                        Notification::make()
                            ->title('Permintaan pengiriman ulang diproses')
                            ->body('Periksa Riwayat Email untuk memantau antrean dan hasil pengiriman.')
                            ->success()->send();
                    }),
                Tables\Actions\Action::make('correctApplicantEmail')
                    ->label('Koreksi Email Akun')
                    ->icon('heroicon-o-shield-check')
                    ->color('warning')
                    ->visible(fn (Registration $record): bool => auth()->user() !== null
                        && app(RegistrationEmailDeliveryService::class)->canManage(auth()->user(), $record)
                        && $record->user?->hasRole('pendaftar'))
                    ->modalHeading('Koreksi email dengan verifikasi identitas')
                    ->modalDescription('Email akun tidak berubah sampai pendaftar masuk dan menyetujui tautan di alamat baru.')
                    ->form([
                        Forms\Components\TextInput::make('nik')->label('NIK sesuai data pendaftaran')->required(),
                        Forms\Components\DatePicker::make('birth_date')->label('Tanggal lahir')->native(false)->required(),
                        Forms\Components\TextInput::make('new_email')->label('Email baru')->email()->required()->maxLength(254),
                        Forms\Components\Textarea::make('reason')->label('Catatan verifikasi identitas')->required()->maxLength(500),
                    ])
                    ->requiresConfirmation()
                    ->action(function (Registration $record, array $data): void {
                        app(ApplicantEmailCorrectionService::class)->request(
                            $record, auth()->user(), $data['new_email'], $data['nik'], $data['birth_date'], $data['reason']
                        );
                        Notification::make()->title('Persetujuan dikirim ke email baru')
                            ->body('Pendaftar harus masuk dan mengonfirmasi sebelum alamat diubah.')
                            ->success()->send();
                    }),
                Tables\Actions\Action::make('emailHistory')
                    ->label('Riwayat Email')
                    ->icon('heroicon-o-clock')
                    ->color('gray')
                    ->visible(fn (Registration $record): bool => auth()->user() !== null
                        && (app(RegistrationEmailDeliveryService::class)->canManage(auth()->user(), $record)
                            || app(RegistrationManualEmailService::class)->canCompose(auth()->user(), $record)))
                    ->modalHeading('Riwayat Pengiriman Email')
                    ->modalContent(fn (Registration $record) => view('filament.admin.registration-email-history', [
                        'attempts' => MailDeliveryAttempt::query()
                            ->with(['requester', 'manualEmail'])
                            ->where('registration_id', $record->id)
                            ->latest('id')->limit(20)->get(),
                    ]))
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Tutup'),
                Tables\Actions\Action::make('cancel')
                    ->label('Batalkan')->icon('heroicon-o-x-circle')->color('danger')
                    ->visible(fn (Registration $record): bool => $record->isOperational() && $record->current_stage !== 'completed' && (auth()->user()?->can('update_registration') ?? false))
                    ->form([Forms\Components\Textarea::make('reason')->label('Alasan pembatalan')->required()])
                    ->requiresConfirmation()
                    ->action(function (Registration $record, array $data): void {
                        $record->changeLifecycle('cancelled', auth()->user(), $data['reason']);
                        Notification::make()->title('Pendaftaran dibatalkan tanpa menghapus data')->warning()->send();
                    }),
                Tables\Actions\Action::make('archive')
                    ->label('Arsipkan')->icon('heroicon-o-archive-box')->color('gray')->requiresConfirmation()
                    ->visible(fn (Registration $record): bool => $record->lifecycle_status !== 'archived' && ($record->current_stage === 'completed' || ! $record->isOperational()) && (auth()->user()?->can('update_registration') ?? false))
                    ->action(function (Registration $record): void {
                        $record->changeLifecycle('archived', auth()->user(), $record->lifecycle_reason ?: 'Diarsipkan setelah proses selesai.');
                        Notification::make()->title('Pendaftaran diarsipkan')->success()->send();
                    }),
                Tables\Actions\Action::make('reactivate')
                    ->label('Aktifkan Kembali')->icon('heroicon-o-arrow-path')->color('success')->requiresConfirmation()
                    ->visible(fn (Registration $record): bool => in_array($record->lifecycle_status, ['withdrawn', 'cancelled'], true) && (auth()->user()?->can('update_registration') ?? false))
                    ->action(function (Registration $record): void {
                        $record->changeLifecycle('active', auth()->user());
                        Notification::make()->title('Pendaftaran diaktifkan kembali')->success()->send();
                    }),
                Tables\Actions\Action::make('deleteTotal')
                    ->label('Hapus Total')
                    ->icon('heroicon-o-trash')
                    ->color('danger')
                    ->visible(fn (Registration $record): bool => auth()->user() !== null
                        && $record->unit !== null
                        && app(\App\Services\ControlledDeletionService::class)->allowed(auth()->user(), $record->unit, 'registration'))
                    ->modalHeading(fn (Registration $record): string => 'Hapus total pendaftaran '.$record->full_name.'?')
                    ->modalDescription(fn (Registration $record): string => app(\App\Services\ControlledDeletionService::class)->registrationImpact($record))
                    ->modalSubmitActionLabel('Hapus Total')
                    ->form([
                        Forms\Components\Textarea::make('reason')
                            ->label('Alasan penghapusan')
                            ->required(),
                        Forms\Components\Checkbox::make('force_test_data')
                            ->label('Mode Data Uji (khusus Super Admin)')
                            ->helperText('Saya telah memeriksa bahwa SELURUH transaksi, bukti pembayaran, kuitansi, dan hasil seleksi untuk pendaftaran ini hanyalah data uji. Pembersihan ini permanen dan tidak dapat dibatalkan.')
                            ->default(false)
                            ->live()
                            ->visible(fn (): bool => auth()->user()?->isAdmin() ?? false),
                        Forms\Components\Placeholder::make('test_data_notice')
                            ->label('Konsekuensi mode data uji')
                            ->content('Relasi termasuk tes, seleksi, kuitansi dan pembayaran akan dihapus bersamaan. Bukti pembayaran dan berkas akan dibersihkan; VA disimpan agar tidak dapat digunakan ulang. Jangan gunakan untuk transaksi bank sungguhan.')
                            ->visible(fn (Forms\Get $get): bool => (bool) $get('force_test_data')),
                        Forms\Components\TextInput::make('confirmation')
                            ->label(fn (Forms\Get $get): string => $get('force_test_data')
                                ? 'Ketik HAPUS DATA UJI untuk melanjutkan'
                                : 'Ketik HAPUS untuk melanjutkan')
                            ->required()
                            ->rule(fn (Forms\Get $get): string => $get('force_test_data')
                                ? 'in:HAPUS DATA UJI'
                                : 'in:HAPUS'),
                    ])
                    ->action(function (Registration $record, array $data): void {
                        $forceTest = (bool) ($data['force_test_data'] ?? false);
                        $deletion = app(\App\Services\ControlledDeletionService::class);
                        try {
                            $result = $forceTest
                                ? $deletion->deleteTestRegistration(
                                    $record, auth()->user(), $data['reason'], $data['confirmation'], true
                                )
                                : $deletion->deleteRegistration(
                                    $record, auth()->user(), $data['reason'], $data['confirmation']
                                );
                        } catch (\Illuminate\Validation\ValidationException $exception) {
                            Notification::make()
                                ->title('Hapus Total ditolak')
                                ->body(collect($exception->errors())->flatten()->implode(' '))
                                ->danger()
                                ->persistent()
                                ->send();

                            return;
                        }

                        Notification::make()
                            ->title($forceTest ? 'Data uji dibersihkan permanen' : 'Data pendaftar dihapus permanen')
                            ->body($result['file_errors'] > 0
                                ? 'Data database terhapus, tetapi beberapa file perlu dibersihkan manual.'
                                : 'Penghapusan berhasil, relasi ditangani dan tercatat dalam audit.')
                            ->success()->send();
                    }),
                Tables\Actions\EditAction::make(),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\BulkAction::make('injectReRegistrationConfiguration')
                        ->label('Inject Konfig Daftar Ulang')
                        ->icon('heroicon-o-arrow-path')
                        ->color('warning')
                        ->visible(fn (): bool => (bool) (auth()->user()?->is_active && auth()->user()?->isAdmin()))
                        ->modalHeading('Inject konfigurasi daftar ulang pendaftar terpilih')
                        ->modalDescription('Setiap pendaftar memakai konfigurasi terpublikasi unitnya sendiri. Tahap tidak berubah. Pendaftar yang tidak memenuhi syarat atau sudah mengerjakan daftar ulang dilewati.')
                        ->form([
                            Forms\Components\Textarea::make('reason')->label('Alasan inject')->required()->maxLength(500),
                        ])
                        ->modalSubmitActionLabel('Inject konfigurasi')
                        ->action(function (Collection $records, array $data): void {
                            $service = app(ReRegistrationConfigurationInjectionService::class);
                            $actor = auth()->user();
                            $service->authorize($actor);
                            $updated = $unchanged = $skipped = 0;
                            $reasons = [];

                            foreach ($records as $record) {
                                try {
                                    if ($service->inject($record, $actor, $data['reason'])) {
                                        $updated++;
                                    } else {
                                        $unchanged++;
                                    }
                                } catch (ValidationException $exception) {
                                    $skipped++;
                                    $reason = (string) collect($exception->errors())->flatten()->first();
                                    $reasons[$reason] = ($reasons[$reason] ?? 0) + 1;
                                }
                            }

                            Notification::make()
                                ->title("{$updated} diinject; {$unchanged} sudah sesuai; {$skipped} dilewati")
                                ->body(collect($reasons)->map(fn (int $count, string $reason): string => "{$count}: {$reason}")->implode(' | '))
                                ->status($skipped > 0 ? 'warning' : 'success')->send();
                        })
                        ->deselectRecordsAfterCompletion(),
                    Tables\Actions\BulkAction::make('archiveCompleted')
                        ->label('Arsipkan pendaftaran selesai')
                        ->icon('heroicon-o-archive-box')
                        ->requiresConfirmation()
                        ->authorize('update_registration')
                        ->action(function (Collection $records): void {
                            $archived = 0;
                            $skipped = 0;
                            foreach ($records as $record) {
                                if ($record->lifecycle_status === 'archived' || ($record->current_stage !== 'completed' && $record->isOperational()) || ! auth()->user()?->can('update', $record)) {
                                    $skipped++;
                                    continue;
                                }
                                $record->changeLifecycle('archived', auth()->user(), $record->lifecycle_reason ?: 'Diarsipkan secara massal setelah proses selesai.');
                                $archived++;
                            }
                            Notification::make()->title("{$archived} pendaftaran diarsipkan; {$skipped} dilewati")->success()->send();
                        })
                        ->deselectRecordsAfterCompletion(),
                ]),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListRegistrations::route('/'),
            'create' => Pages\CreateRegistration::route('/create'),
            'edit' => Pages\EditRegistration::route('/{record}/edit'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery()
            ->whereHas('unit', fn (Builder $unitQuery): Builder => $unitQuery->operational())
            ->with(['unit', 'user', 'parentInfo', 'opening.unit', 'opening.studyProgram', 'pathway', 'configuration', 'academicScores', 'achievements', 'consent.configuration']);
        if (auth()->user()?->isTU() && auth()->user()->unit_id) {
            $query->where('unit_id', auth()->user()->unit_id);
        }

        return $query;
    }

    public static function canViewApplicantCard(Registration $record): bool
    {
        return $record->isOperational()
            && $record->registrationCardEnabled()
            && filled($record->applicant_card_number)
            && app(RegistrationCardService::class)->hasIdentityPhoto($record);
    }

    public static function canViewTestCard(Registration $record): bool
    {
        return $record->isOperational()
            && $record->testCardEnabled()
            && filled($record->test_schedule_confirmed_at);
    }

    public static function getNavigationBadge(): ?string
    {
        return (string) static::getEloquentQuery()
            ->where('lifecycle_status', 'active')
            ->whereIn('current_stage', ['data_validation', 'virtual_account', 'applicant_card'])
            ->count();
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public static function getGloballySearchableAttributes(): array
    {
        return ['registration_number', 'full_name', 'nik', 'email', 'phone'];
    }

    public static function canDelete($record): bool
    {
        return false;
    }

    public static function pathwayOptions($openingId, $unitId, ?Registration $record = null): array
    {
        $selectedUnitId = RegistrationOpening::query()->whereKey($openingId)->value('unit_id') ?: $unitId;

        if (! $selectedUnitId) {
            return [];
        }

        return RegistrationPathway::query()
            ->where('unit_id', $selectedUnitId)
            ->where(function (Builder $query) use ($record): void {
                $query->where(function (Builder $available): void {
                    $available->where('is_active', true)->whereNull('archived_at');
                });

                if ($record?->registration_pathway_id) {
                    $query->orWhere(
                        fn (Builder $query): Builder => $query->whereKey($record->registration_pathway_id)
                    );
                }
            })
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();
    }
}
