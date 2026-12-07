<?php

namespace App\Filament\Admin\Pages;

use App\Filament\Applicant\Resources\RegistrationResource;
use App\Models\AdmissionTest;
use App\Models\Registration;
use App\Models\StudyProgram;
use App\Models\TestSession;
use App\Models\Unit;
use App\Models\UnitConfiguration;
use App\Services\BrandMediaService;
use App\Services\ConfiguredRegistrationForm;
use App\Services\ConfiguredReRegistrationForm;
use App\Services\ReRegistrationBuilder;
use App\Services\RegistrationTableColumnService;
use App\Services\TestBookingService;
use App\Services\UnitConfigurationService;
use Filament\Forms;
use Filament\Forms\Components\Actions\Action;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Enums\MaxWidth;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

class UnitRegistrationSettings extends Page implements Forms\Contracts\HasForms
{
    use Forms\Concerns\InteractsWithForms;

    protected static ?string $navigationIcon = 'heroicon-o-adjustments-horizontal';

    protected static ?string $navigationLabel = 'Pengaturan Pendaftaran Unit';

    protected static ?string $title = 'Pengaturan Pendaftaran Unit';

    protected static ?string $navigationGroup = null;

    public static function getNavigationGroup(): ?string
    {
        return app(\App\Services\AdmissionTerminology::class)->configurationNavigation();
    }

    protected static ?int $navigationSort = 1;

    protected static string $view = 'filament.admin.pages.unit-registration-settings';

    public ?string $unitUuid = null;

    #[Locked]
    public ?string $configurationUuid = null;

    public array $data = [];

    public array $testSessionPolicyData = [];

    public array $previewData = [];

    public array $reRegistrationPreviewData = [];

    #[Locked]
    public bool $reRegistrationPreview = false;

    public bool $preview = false;

    public string $draftStatus = 'Perubahan belum disimpan';

    #[Locked]
    public ?string $previewToken = null;

    public string $previewDevice = 'desktop';

    public static function canAccess(): bool
    {
        $user = auth()->user();

        return (bool) $user?->is_active
            && ($user->isAdmin() || ($user->isAdminUnit() && $user->hasOperationalUnitAccess()));
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
        $this->unitUuid = auth()->user()->isAdminUnit()
            ? auth()->user()->unit?->uuid
            : Unit::query()->operational()->orderBy('name')->value('uuid');
        if ($this->unitUuid) {
            $this->loadUnit();
        }
    }

    public function units(): array
    {
        return Unit::query()
            ->operational()
            ->when(auth()->user()->isAdminUnit(), fn ($query) => $query->whereKey(auth()->user()->unit_id))
            ->orderBy('name')
            ->pluck('name', 'uuid')
            ->all();
    }

    public function loadUnit(): void
    {
        $unit = Unit::query()->where('uuid', $this->unitUuid)->firstOrFail();
        $draft = app(UnitConfigurationService::class)->draft($unit, auth()->user());
        $this->configurationUuid = $draft->uuid;
        $this->preview = false;
        $this->reRegistrationPreview = false;
        $data = app(UnitConfigurationService::class)->normalizeEditorData($draft->toArray(), $unit);
        $data['unit_logo_path'] = filled($unit->logo_path) ? $unit->logo_path : null;
        $data['registration_table_columns'] = app(RegistrationTableColumnService::class)->visibleColumns($unit);
        $data['workflow_stage_labels'] = array_replace(
            Registration::STAGES,
            is_array($data['workflow_stage_labels'] ?? null) ? $data['workflow_stage_labels'] : [],
        );
        $data['test_definitions'] = collect($data['test_definitions'] ?? [])
            ->map(fn (array $definition): array => [
                'uuid' => AdmissionTest::query()->whereKey($definition['id'] ?? null)->value('uuid'),
                'pathway_uuids' => array_values(array_filter(
                    is_array($definition['pathway_uuids'] ?? null) ? $definition['pathway_uuids'] : [],
                )),
            ])
            ->filter(fn (array $definition): bool => filled($definition['uuid']))
            ->values()
            ->all();

        if (($data['tests_enabled'] ?? false) && $data['test_definitions'] === []) {
            $data['test_definitions'] = $this->activeTestDefinitions();
        }

        $data['academic_score_settings'] = array_replace([
            'required' => false,
            'min_score' => 0,
            'max_score' => 100,
            'pathway_uuids' => [],
            'grades' => [],
            'subjects' => [],
            'assessments' => [],
        ], is_array($data['academic_score_settings'] ?? null) ? $data['academic_score_settings'] : []);
        $data['achievement_settings'] = array_replace([
            'required' => false,
            'max_entries' => 3,
            'pathway_uuids' => [],
            'levels' => ['Sekolah', 'Kecamatan', 'Kabupaten/Kota', 'Provinsi', 'Nasional', 'Internasional'],
            'show_year' => false,
            'show_organizer' => false,
            'show_description' => false,
            'certificate_mode' => UnitConfiguration::ACHIEVEMENT_CERTIFICATE_MODE_OPTIONAL,
        ], is_array($data['achievement_settings'] ?? null) ? $data['achievement_settings'] : []);

        $this->form->fill($data);
        $this->testSessionPolicyForm->fill([
            'allow_test_session_reselection' => $unit->allowsTestSessionReselection(),
        ]);
        $this->draftStatus = 'Gunakan Simpan Draft untuk menyimpan perubahan';
    }

    protected function getForms(): array
    {
        return ['form', 'previewForm', 'reRegistrationPreviewForm', 'testSessionPolicyForm'];
    }

    public function testSessionPolicyForm(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Toggle::make('allow_test_session_reselection')
                ->label('Izinkan pendaftar memilih ulang sesi tes')
                ->helperText('Jika nonaktif, pilihan pertama untuk setiap jenis tes terkunci. Pendaftar dapat memilih pengganti jika sesi dibatalkan; petugas tetap dapat mengatur jadwal sesuai kewenangannya.')
                ->default(true)
                ->required()
                ->rules(['boolean']),
        ])->statePath('testSessionPolicyData');
    }

    public function saveTestSessionPolicy(): void
    {
        abort_unless(static::canAccess() && $this->configurationUuid, 403);
        $configuration = UnitConfiguration::query()->where('uuid', $this->configurationUuid)->firstOrFail();
        $unit = Unit::query()->whereKey($configuration->unit_id)->where('uuid', $this->unitUuid)->first();
        abort_unless($unit, 403);
        app(UnitConfigurationService::class)->authorize(auth()->user(), (int) $unit->id);

        $data = $this->testSessionPolicyForm->getState();

        app(TestBookingService::class)->updateApplicantReselectionPolicy(
            $unit,
            auth()->user(),
            (bool) $data['allow_test_session_reselection'],
        );

        $this->testSessionPolicyForm->fill([
            'allow_test_session_reselection' => $unit->fresh()->allowsTestSessionReselection(),
        ]);

        Notification::make()
            ->title('Kebijakan sesi tes tersimpan')
            ->body('Berlaku langsung bagi pendaftar baru dan existing pada unit ini tanpa publikasi versi formulir.')
            ->success()
            ->send();
    }

    public function previewForm(Form $form): Form
    {
        return RegistrationResource::form($form)
            ->model(Registration::class)->statePath('previewData');
    }

    public function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Section::make('Branding Kartu Peserta')
                ->description('Logo merupakan identitas Unit dan digunakan pada Kartu Pendaftaran maupun Kartu Tes sesuai mode kartu peserta yang dipilih.')
                ->schema([
                    Forms\Components\FileUpload::make('unit_logo_path')
                        ->label('Logo Unit')
                        ->helperText('Gunakan logo PNG/JPG yang bersih. Logo disimpan sebagai branding Unit, bukan sebagai data pendaftar.')
                        ->disk('public')
                        ->directory('units/logos')
                        ->visibility('public')
                        ->acceptedFileTypes(['image/png', 'image/jpeg'])
                        ->maxSize(2048)
                        ->image()
                        ->imagePreviewHeight('140')
                        ->getUploadedFileUsing(
                            fn (string $file): ?array => app(BrandMediaService::class)->fileMetadata($file),
                        )
                        ->openable(),
                ])
                ->columns(1)
                ->collapsible(),
            Forms\Components\Section::make('Nomor Pendaftaran')
                ->description('Atur format nomor pendaftaran yang diterbitkan untuk unit ini. Urutan angka tetap berjalan per unit dan tidak mengubah nomor yang sudah terbit.')
                ->schema([
                    Forms\Components\TextInput::make('registration_number_prefix')
                        ->label('Prefix')
                        ->placeholder('Contoh: SMP')
                        ->helperText('Huruf/angka, tanda hubung, dan underscore diperbolehkan. Prefix otomatis disimpan dalam huruf kapital.')
                        ->maxLength(30)
                        ->live(),
                    Forms\Components\TextInput::make('registration_number_digits')
                        ->label('Jumlah Digit Angka')
                        ->numeric()
                        ->integer()
                        ->minValue(3)
                        ->maxValue(12)
                        ->default(4)
                        ->required()
                        ->live()
                        ->helperText('Minimal 3 digit. Contoh: 3 menghasilkan 001, 002, 003, dan seterusnya.'),
                    Forms\Components\Placeholder::make('registration_number_example')
                        ->label('Contoh Nomor')
                        ->content(function (Forms\Get $get): string {
                            $digits = max(3, min(12, (int) ($get('registration_number_digits') ?: 4)));
                            $prefix = filled($get('registration_number_prefix'))
                                ? strtoupper(trim((string) $get('registration_number_prefix')))
                                : null;

                            if ($prefix) {
                                return $prefix.'-'.str_pad('1', $digits, '0', STR_PAD_LEFT);
                            }

                            $unitCode = Unit::query()->where('uuid', $this->unitUuid)->value('code') ?: 'UNIT';

                            return 'REG-'.$unitCode.'-TAHUN-'.str_pad('1', $digits, '0', STR_PAD_LEFT);
                        })
                        ->columnSpanFull(),
                ])
                ->columns(['default' => 1, 'md' => 2])
                ->collapsible(),
            Forms\Components\Section::make('Kartu Peserta')
                ->description('Pilih kartu yang digunakan unit. Mode Hanya Kartu Tes melewati tahap Kartu Pendaftar secara otomatis dan memerlukan Tes aktif dengan minimal satu tes wajib.')
                ->schema([
                    Forms\Components\Select::make('participant_card_mode')
                        ->label('Jenis Kartu Peserta')
                        ->options(UnitConfiguration::PARTICIPANT_CARD_MODES)
                        ->default(UnitConfiguration::PARTICIPANT_CARD_MODE_BOTH)
                        ->required()
                        ->live()
                        ->afterStateUpdated(function (?string $state, Forms\Get $get, Forms\Set $set): void {
                            if ($state !== UnitConfiguration::PARTICIPANT_CARD_MODE_TEST_ONLY) {
                                return;
                            }

                            $set('tests_enabled', true);

                            if (empty($get('test_definitions'))) {
                                $set('test_definitions', $this->activeTestDefinitions());
                            }

                            $visibleStages = array_values(array_diff(
                                is_array($get('applicant_visible_stages')) ? $get('applicant_visible_stages') : [],
                                ['applicant_card'],
                            ));
                            $set('applicant_visible_stages', $visibleStages);

                            if (in_array($get('completion_after_stage'), [
                                'data_validation',
                                'virtual_account',
                                'payment',
                                'payment_verification',
                                'applicant_card',
                                'documents',
                                'document_verification',
                            ], true)) {
                                $set('completion_after_stage', null);
                            }
                        })
                        ->helperText('Keduanya menampilkan Kartu Pendaftaran dan Kartu Tes. Hanya Kartu Pendaftaran menonaktifkan Kartu Tes. Hanya Kartu Tes menghilangkan tahap dan seluruh tautan Kartu Pendaftaran.'),
                    Forms\Components\TextInput::make('applicant_card_header_label')
                        ->label('Label Header Kartu Pendaftaran')
                        ->helperText('Berlaku untuk Kartu Pendaftaran. Contoh: KARTU PENDAFTARAN, KARTU PESERTA, atau KARTU CALON SISWA.')
                        ->maxLength(80)
                        ->required(),
                    Forms\Components\TextInput::make('applicant_card_header_title')
                        ->label('Judul Header Kartu')
                        ->helperText('Digunakan pada Kartu Pendaftaran dan Kartu Tes. Contoh: SMP Contoh.')
                        ->maxLength(180)
                        ->required(),
                    Forms\Components\Placeholder::make('applicant_card_academic_year_preview')
                        ->label('Baris Tahun Ajaran')
                        ->content('Tahun Ajaran {{ tahun_ajaran }}')
                        ->helperText('Nilai {{ tahun_ajaran }} otomatis memakai Tahun Ajaran dari Pembukaan Pendaftaran.')
                        ->columnSpanFull(),
                ])
                ->columns(['default' => 1, 'md' => 2])
                ->collapsible(),
            Forms\Components\Section::make('Persetujuan Sebelum Formulir')
                ->description('Tampilkan persetujuan wajib sebelum pendaftar mulai mengisi formulir. Isi mengikuti versi konfigurasi sehingga naskah yang disetujui tetap dapat diaudit.')
                ->schema([
                    Forms\Components\Toggle::make('pre_form_consent.enabled')
                        ->label('Aktifkan persetujuan sebelum formulir')
                        ->default(true)
                        ->live(),
                    Forms\Components\TextInput::make('pre_form_consent.title')
                        ->label('Judul Persetujuan')
                        ->maxLength(180)
                        ->required()
                        ->visible(fn (Forms\Get $get): bool => (bool) $get('pre_form_consent.enabled'))
                        ->columnSpanFull(),
                    Forms\Components\RichEditor::make('pre_form_consent.content')
                        ->label('Isi Persetujuan')
                        ->helperText('Gunakan placeholder {{ unit_name }}, {{ academic_year }}, {{ wave }}, dan {{ participant_label }} bila diperlukan.')
                        ->toolbarButtons([
                            'h2',
                            'h3',
                            'bold',
                            'italic',
                            'bulletList',
                            'orderedList',
                            'link',
                            'undo',
                            'redo',
                        ])
                        ->required()
                        ->visible(fn (Forms\Get $get): bool => (bool) $get('pre_form_consent.enabled'))
                        ->columnSpanFull(),
                    Forms\Components\Textarea::make('pre_form_consent.confirmation_text')
                        ->label('Kalimat Konfirmasi')
                        ->helperText('Kalimat ini tampil di samping checkbox yang wajib dicentang pendaftar.')
                        ->rows(3)
                        ->maxLength(1000)
                        ->required()
                        ->visible(fn (Forms\Get $get): bool => (bool) $get('pre_form_consent.enabled'))
                        ->columnSpanFull(),
                ])
                ->columns(1)
                ->collapsible(),
            Forms\Components\Section::make('Tahapan Pendaftaran')->description('Validasi identitas, seleksi, dan publikasi hasil tetap tersedia. Tahap Kartu Pendaftar mengikuti Jenis Kartu Peserta. Tahap setelah pengumuman dapat diaktifkan saat diperlukan. Pada perguruan tinggi, label dan urutan progres ditentukan per Program Studi.')->schema([
                Forms\Components\Toggle::make('payment_enabled')->label('Pembayaran'),
                Forms\Components\Toggle::make('documents_enabled')->label('Dokumen'),
                Forms\Components\Toggle::make('tests_enabled')
                    ->label('Tes')
                    ->helperText('Jika aktif, minimal satu tes wajib harus dipilih pada bagian Tes pada Versi Ini.')
                    ->live()
                    ->afterStateUpdated(function (bool $state, Forms\Get $get, Forms\Set $set): void {
                        if ($state && empty($get('test_definitions'))) {
                            $set('test_definitions', $this->activeTestDefinitions());
                        }
                    }),
                Forms\Components\Select::make('selection_mode')
                    ->label('Metode Penetapan Hasil')
                    ->options([
                        'flexible' => 'Fleksibel — batch opsional',
                        'manual' => 'Manual — tanpa batch',
                        'batch' => 'Batch — wajib ranking',
                    ])
                    ->default('flexible')
                    ->helperText('Fleksibel memungkinkan TU menetapkan hasil langsung atau menggunakan Batch Seleksi untuk ranking.')
                    ->required(),
                Forms\Components\Toggle::make('post_announcement_enabled')
                    ->label('Proses Pasca-Pengumuman')
                    ->helperText('Aktifkan workflow lanjutan setelah pengumuman. Untuk perguruan tinggi, nama dan urutan progres dapat diatur per Program Studi, misalnya Pembayaran Registrasi, Daftar Ulang, lalu Perwalian. Jika nonaktif, setelah pengumuman proses langsung selesai.'),
            ])->columns(['default' => 1, 'md' => 2, 'lg' => 3, 'xl' => 5]),
            Forms\Components\Section::make('Urutan Proses Pra-Seleksi')
                ->description('Atur urutan operasional Kartu Pendaftar dan Berkas. Pembayaran tetap menjadi gate sebelum keduanya, sedangkan Tes dan Seleksi tetap mengikuti seluruh prasyarat. Perubahan hanya berlaku pada versi konfigurasi baru.')
                ->schema([
                    Forms\Components\Repeater::make('workflow_blocks')
                        ->label('Urutan proses')
                        ->schema([
                            Forms\Components\Select::make('key')
                                ->label('Tahap')
                                ->options(Registration::WORKFLOW_BLOCK_LABELS)
                                ->disabled()
                                ->dehydrated()
                                ->required(),
                        ])
                        ->reorderable()
                        ->addable(false)
                        ->deletable(false)
                        ->itemLabel(fn (array $state): string => Registration::WORKFLOW_BLOCK_LABELS[$state['key'] ?? ''] ?? 'Tahap'),
                ])
                ->visible(fn (Forms\Get $get): bool => $get('participant_card_mode') !== UnitConfiguration::PARTICIPANT_CARD_MODE_TEST_ONLY)
                ->collapsible(),
            Forms\Components\Section::make('Tampilan & Akhir Proses di Portal Pendaftar')
                ->description('Atur milestone yang terlihat oleh pendaftar dan tentukan kapan workflow benar-benar selesai. Tahap setelah titik akhir tidak dijalankan.')
                ->schema([
                    Forms\Components\CheckboxList::make('applicant_visible_stages')
                        ->label('Tahapan yang tampil pada progres pendaftar')
                        ->options(fn (Forms\Get $get): array => $get('participant_card_mode') === UnitConfiguration::PARTICIPANT_CARD_MODE_TEST_ONLY
                            ? array_diff_key(Registration::STAGES, ['applicant_card' => true])
                            : Registration::STAGES)
                        ->columns(['default' => 1, 'md' => 2])
                        ->bulkToggleable()
                        ->helperText('Sembunyikan tahap internal yang tidak perlu dilihat pendaftar. Tahap Selesai akan selalu ditampilkan oleh sistem.'),
                    Forms\Components\RichEditor::make('applicant_progress_description')
                        ->label('Keterangan Tahapan Pendaftaran')
                        ->helperText('Opsional. Ditampilkan tepat di bawah judul Tahapan Pendaftaran dan sebelum daftar tahapan pada portal pendaftar. Kosongkan bila tidak diperlukan.')
                        ->toolbarButtons([
                            'h2',
                            'h3',
                            'bold',
                            'italic',
                            'bulletList',
                            'orderedList',
                            'link',
                            'undo',
                            'redo',
                        ])
                        ->columnSpanFull(),
                    Forms\Components\Select::make('completion_after_stage')
                        ->label('Akhiri proses setelah tahap')
                        ->options(fn (Forms\Get $get): array => array_diff_key(
                            Registration::STAGES,
                            $get('participant_card_mode') === UnitConfiguration::PARTICIPANT_CARD_MODE_TEST_ONLY
                                ? [
                                    'completed' => true,
                                    'data_validation' => true,
                                    'virtual_account' => true,
                                    'payment' => true,
                                    'payment_verification' => true,
                                    'applicant_card' => true,
                                    'documents' => true,
                                    'document_verification' => true,
                                ]
                                : ['completed' => true],
                        ))
                        ->placeholder('Ikuti alur penuh')
                        ->searchable()
                        ->native(false)
                        ->helperText('Contoh: pilih Rangkaian Tes agar setelah seluruh tes wajib selesai, pendaftaran langsung masuk Selesai tanpa menjalankan Seleksi/Pengumuman.'),
                    Forms\Components\TextInput::make('completion_title')
                        ->label('Judul saat selesai')
                        ->required()
                        ->maxLength(180),
                    Forms\Components\Textarea::make('completion_message')
                        ->label('Pesan saat selesai')
                        ->required()
                        ->rows(4)
                        ->maxLength(3000)
                        ->columnSpanFull(),
                ])
                ->columns(['default' => 1, 'md' => 2])
                ->collapsible(),
            Forms\Components\Section::make('Tata Letak Portal Pendaftar')
                ->description('Aksi Selanjutnya dan Tahapan Pendaftaran selalu menjadi dua blok pertama agar pendaftar langsung melihat apa yang harus dilakukan dan alur prosesnya. Blok informasi lain dapat diurutkan dan disembunyikan per unit.')
                ->schema([
                    Forms\Components\Placeholder::make('applicant_portal_primary_blocks')
                        ->label('Blok utama tetap')
                        ->content('1. Aksi Selanjutnya  ·  2. Tahapan Pendaftaran'),
                    Forms\Components\Repeater::make('applicant_portal_blocks')
                        ->label('Blok informasi lainnya')
                        ->helperText('Drag & drop untuk mengatur urutan setelah dua blok utama. Matikan Tampilkan bila blok tidak perlu muncul di portal pendaftar.')
                        ->schema([
                            Forms\Components\Select::make('key')
                                ->label('Blok')
                                ->options(UnitConfiguration::APPLICANT_PORTAL_BLOCK_LABELS)
                                ->disabled()
                                ->dehydrated()
                                ->required(),
                            Forms\Components\Toggle::make('active')
                                ->label('Tampilkan')
                                ->default(true)
                                ->required(),
                        ])
                        ->columns(['default' => 1, 'md' => 2])
                        ->reorderable()
                        ->addable(false)
                        ->deletable(false)
                        ->itemLabel(fn (array $state): string => UnitConfiguration::APPLICANT_PORTAL_BLOCK_LABELS[$state['key'] ?? ''] ?? 'Blok portal'),
                ])
                ->collapsible(),
            Forms\Components\Section::make('Nama Tahapan di Portal Pendaftar')
                ->description('Ubah nama tampilan setiap tahapan template tanpa mengubah kunci maupun logika workflow. Pada perguruan tinggi, pengaturan per Program Studi tetap menjadi override yang lebih spesifik.')
                ->schema(
                    collect(Registration::STAGES)
                        ->map(fn (string $label, string $stage) => Forms\Components\TextInput::make('workflow_stage_labels.'.$stage)
                            ->label($label)
                            ->required()
                            ->maxLength(120))
                        ->values()
                        ->all(),
                )
                ->columns(['default' => 1, 'md' => 2])
                ->collapsible(),
            Forms\Components\Section::make('Kolom Tabel Pendaftaran')
                ->description('Kolom tabel adalah pengaturan tampilan, tidak mengubah data atau formulir pendaftar. Semua kolom lama aktif secara default; kolom tambahan tidak aktif.')
                ->schema([
                    Forms\Components\CheckboxList::make('registration_table_columns')
                        ->label('Kolom yang ditampilkan secara default')
                        ->options(fn (): array => ($unit = Unit::query()->where('uuid', $this->unitUuid)->first())
                            ? app(RegistrationTableColumnService::class)->options($unit)
                            : [])
                        ->columns(['default' => 1, 'md' => 2, 'xl' => 3])
                        ->helperText('Nama peserta selalu ditampilkan. Petugas masih dapat menggunakan Hide/Show untuk kolom yang tersedia.')
                ])
                ->collapsible(),
            Forms\Components\Section::make('Formulir Unit')
                ->description('Tentukan kebijakan umum untuk isian bawaan. Repeater di bawah cukup digunakan untuk field yang perlu menjadi pengecualian atau dikustomisasi. Identitas inti tetap wajib.')
                ->schema([
                Forms\Components\Repeater::make('form_groups')
                    ->label('Kelompok Pertanyaan Tambahan')
                    ->helperText('Kelompok memiliki identitas tetap sehingga namanya dapat diubah tanpa memutus relasi field. Urutkan dengan drag & drop. Setelah menambah kelompok baru, simpan draft agar kelompok muncul pada Struktur Formulir.')
                    ->default([
                        ['key' => 'group_additional', 'label' => 'Informasi Tambahan'],
                    ])
                    ->schema([
                        Forms\Components\Hidden::make('key')
                            ->default(fn (): string => 'group_'.strtolower(Str::random(10)))
                            ->required(),
                        Forms\Components\TextInput::make('label')
                            ->label('Nama Kelompok')
                            ->required()
                            ->maxLength(100),
                    ])
                    ->reorderable()
                    ->live()
                    ->itemLabel(fn (array $state): string => $state['label'] ?? 'Kelompok baru'),
                Forms\Components\Repeater::make('form_layout')
                    ->label('Struktur Formulir')
                    ->helperText('Pilihan Pendaftaran selalu dikunci sebagai bagian pertama. Drag & drop bagian lain. Kelompok baru akan ditambahkan otomatis setelah draft disimpan.')
                    ->schema([
                        Forms\Components\Select::make('key')
                            ->label('Bagian')
                            ->options(fn (): array => $this->formLayoutOptions())
                            ->disabled()
                            ->dehydrated()
                            ->required(),
                    ])
                    ->reorderable()
                    ->addable(false)
                    ->deletable(false)
                    ->itemLabel(fn (array $state): string => $this->formLayoutOptions()[$state['key'] ?? ''] ?? 'Bagian formulir'),
                Forms\Components\Repeater::make('registrant_relationship_options')
                    ->label('Opsi Hubungan dengan Calon Peserta Didik')
                    ->helperText('Atur pilihan yang muncul ketika pendaftaran dilakukan oleh Orang Tua / Wali. Label dapat diubah, opsi dapat ditambah/dihapus, dan urutannya mengikuti drag & drop.')
                    ->default(UnitConfiguration::defaultRegistrantRelationshipOptions())
                    ->schema([
                        Forms\Components\Hidden::make('key')
                            ->default(fn (): string => 'relationship_'.strtolower(Str::random(12)))
                            ->required(),
                        Forms\Components\TextInput::make('label')
                            ->label('Nama Hubungan')
                            ->placeholder('Contoh: Kakak, Kakek/Nenek, Paman/Bibi')
                            ->required()
                            ->maxLength(100),
                    ])
                    ->minItems(1)
                    ->maxItems(30)
                    ->reorderable()
                    ->addActionLabel('Tambahkan opsi hubungan')
                    ->itemLabel(fn (array $state): string => $state['label'] ?? 'Hubungan baru')
                    ->columnSpanFull(),
                Forms\Components\Select::make('builtin_field_policy')
                    ->label('Kebijakan Isian Bawaan')
                    ->options(ConfiguredRegistrationForm::BUILTIN_FIELD_POLICIES)
                    ->default('system_default')
                    ->required()
                    ->native(false)
                    ->helperText('Pilih "Wajibkan semua isian bawaan" agar seluruh field bawaan aktif dan wajib tanpa mengatur satu per satu. Tambahkan field pada bagian pengecualian hanya bila perlu dibedakan.'),
                Forms\Components\Repeater::make('core_identity_fields')
                    ->label('Tampilan Identitas Inti')
                    ->helperText('Ubah label, petunjuk, placeholder, dan urutan di dalam bagian Identitas. NIK dan Tanggal Lahir tetap pada tahap identifikasi awal; semua field inti tetap wajib dengan validasi sistem.')
                    ->default(ConfiguredRegistrationForm::defaultCoreIdentityFields())
                    ->schema([
                        Forms\Components\Select::make('key')->label('Isian')->options(ConfiguredRegistrationForm::CORE_PRESENTATION_FIELDS)->disabled()->dehydrated()->required(),
                        Forms\Components\TextInput::make('label')->label('Label pengganti')->placeholder('Kosong = label bawaan')->maxLength(150),
                        Forms\Components\Textarea::make('help')->label('Petunjuk tambahan')->maxLength(1000),
                        Forms\Components\TextInput::make('placeholder')->label('Placeholder')->maxLength(150),
                    ])->reorderable()->addable(false)->deletable(false)->itemLabel(fn (array $state): string => ConfiguredRegistrationForm::CORE_PRESENTATION_FIELDS[$state['key'] ?? ''] ?? 'Identitas inti')
                    ->columns(['default' => 1, 'md' => 2]),
                Forms\Components\Repeater::make('fields')
                    ->label('Kustomisasi / Pengecualian Field')
                    ->helperText('Kosongkan bila semua field cukup mengikuti kebijakan di atas. Field yang ditambahkan di sini akan mengoverride status Aktif/Wajib, label, dan petunjuk untuk field tersebut.')
                    ->default([])->schema([
                    Forms\Components\Select::make('key')
                        ->label('Isian')
                        ->options(fn (Forms\Get $get): array => ConfiguredRegistrationForm::fieldLabels() + [(! in_array($get('key'), ConfiguredRegistrationForm::BUILTIN_FIELDS, true) && $get('key') ? $get('key') : 'custom_'.strtolower(Str::random(8))) => 'Pertanyaan tambahan'])
                        ->default(fn (): string => 'custom_'.strtolower(Str::random(8)))
                        ->searchable()
                        ->live()
                        ->afterStateUpdated(function (?string $state, Forms\Set $set): void {
                            if (! in_array($state, ConfiguredRegistrationForm::REGION_FIELDS, true)) {
                                return;
                            }

                            $set('label', ConfiguredRegistrationForm::fieldLabels()[$state] ?? $state);
                            $set('type', 'select');
                            $set('options', []);
                            $set('required', false);
                        })
                        ->required(),
                    Forms\Components\TextInput::make('label')
                        ->label(fn (Forms\Get $get): string => $get('type') === 'placeholder' ? 'Nama Internal' : 'Label')
                        ->helperText(fn (Forms\Get $get): ?string => $get('type') === 'placeholder'
                            ? 'Hanya untuk identifikasi di admin dan tidak ditampilkan ke pendaftar.'
                            : null)
                        ->required(),
                    Forms\Components\Select::make('type')
                        ->label('Jenis')
                        ->options(['text' => 'Teks', 'textarea' => 'Teks panjang', 'number' => 'Angka', 'date' => 'Tanggal', 'select' => 'Pilihan tunggal', 'multiselect' => 'Pilihan jamak', 'boolean' => 'Ya/Tidak', 'file' => 'Unggah Dokumen', 'placeholder' => 'Keterangan / Placeholder (tanpa input)'])
                        ->default('text')
                        ->live()
                        ->afterStateUpdated(function (?string $state, Forms\Set $set): void {
                            if ($state === 'placeholder') {
                                $set('required', false);
                            }
                        })
                        ->disabled(fn (Forms\Get $get): bool => in_array($get('key'), ConfiguredRegistrationForm::REGION_FIELDS, true))
                        ->dehydrated()
                        ->required(),
                    Forms\Components\Hidden::make('group'),
                    Forms\Components\Select::make('group_key')
                        ->label('Kelompok')
                        ->options(fn (): array => $this->formGroupOptions())
                        ->searchable()
                        ->native(false)
                        ->visible(fn (Forms\Get $get): bool => ! in_array($get('key'), ConfiguredRegistrationForm::BUILTIN_FIELDS, true))
                        ->required(fn (Forms\Get $get): bool => ! in_array($get('key'), ConfiguredRegistrationForm::BUILTIN_FIELDS, true)),
                    Forms\Components\RichEditor::make('placeholder_content')
                        ->label('Isi Keterangan')
                        ->helperText('Konten informatif saja dan tidak menghasilkan jawaban pendaftar. Rich text cocok untuk penekanan, daftar, dan tautan.')
                        ->toolbarButtons([
                            'h2',
                            'h3',
                            'bold',
                            'italic',
                            'bulletList',
                            'orderedList',
                            'link',
                            'undo',
                            'redo',
                        ])
                        ->required(fn (Forms\Get $get): bool => $get('type') === 'placeholder')
                        ->visible(fn (Forms\Get $get): bool => $get('type') === 'placeholder')
                        ->columnSpanFull(),
                    Forms\Components\Textarea::make('help')
                        ->label('Petunjuk')
                        ->hidden(fn (Forms\Get $get): bool => $get('type') === 'placeholder'),
                    Forms\Components\Fieldset::make('Keterangan saat jawaban Ya')
                        ->schema([
                            Forms\Components\Toggle::make('boolean_yes_detail_enabled')
                                ->label('Tampilkan field keterangan')
                                ->default(false)
                                ->live(),
                            Forms\Components\TextInput::make('boolean_yes_detail_label')
                                ->label('Label keterangan')
                                ->default('Keterangan')
                                ->maxLength(150)
                                ->required(fn (Forms\Get $get): bool => (bool) $get('boolean_yes_detail_enabled'))
                                ->visible(fn (Forms\Get $get): bool => (bool) $get('boolean_yes_detail_enabled')),
                            Forms\Components\Toggle::make('boolean_yes_detail_required')
                                ->label('Wajib diisi')
                                ->default(false)
                                ->visible(fn (Forms\Get $get): bool => (bool) $get('boolean_yes_detail_enabled')),
                        ])
                        ->columns(['default' => 1, 'md' => 2])
                        ->visible(fn (Forms\Get $get): bool => $get('type') === 'boolean'
                            && ! in_array($get('key'), ConfiguredRegistrationForm::BUILTIN_FIELDS, true)),
                    Forms\Components\Fieldset::make('Keterangan saat jawaban Tidak')
                        ->schema([
                            Forms\Components\Toggle::make('boolean_no_detail_enabled')
                                ->label('Tampilkan field keterangan')
                                ->default(false)
                                ->live(),
                            Forms\Components\TextInput::make('boolean_no_detail_label')
                                ->label('Label keterangan')
                                ->default('Keterangan')
                                ->maxLength(150)
                                ->required(fn (Forms\Get $get): bool => (bool) $get('boolean_no_detail_enabled'))
                                ->visible(fn (Forms\Get $get): bool => (bool) $get('boolean_no_detail_enabled')),
                            Forms\Components\Toggle::make('boolean_no_detail_required')
                                ->label('Wajib diisi')
                                ->default(false)
                                ->visible(fn (Forms\Get $get): bool => (bool) $get('boolean_no_detail_enabled')),
                        ])
                        ->columns(['default' => 1, 'md' => 2])
                        ->visible(fn (Forms\Get $get): bool => $get('type') === 'boolean'
                            && ! in_array($get('key'), ConfiguredRegistrationForm::BUILTIN_FIELDS, true)),
                    Forms\Components\TagsInput::make('options')
                        ->label('Opsi pilihan')
                        ->helperText(fn (Forms\Get $get): ?string => in_array($get('key'), ConfiguredRegistrationForm::REGION_FIELDS, true) ? 'Opsi wilayah diambil otomatis dari master wilayah Indonesia.' : null)
                        ->hidden(fn (Forms\Get $get): bool => in_array($get('key'), ConfiguredRegistrationForm::REGION_FIELDS, true) || in_array($get('type'), ['file', 'placeholder'], true))
                        ->default([]),
                    Forms\Components\Select::make('formats')
                        ->label('Format dokumen')
                        ->multiple()
                        ->options(['pdf' => 'PDF', 'docx' => 'DOCX', 'jpg' => 'JPG', 'png' => 'PNG'])
                        ->default(['pdf', 'jpg', 'png'])
                        ->required(fn (Forms\Get $get): bool => $get('type') === 'file')
                        ->visible(fn (Forms\Get $get): bool => $get('type') === 'file'),
                    Forms\Components\FileUpload::make('template_path')
                        ->label('Template PDF/DOCX')
                        ->helperText('Opsional. Jika diunggah, pendaftar akan melihat tombol Unduh Template pada field ini sebelum mengunggah dokumen.')
                        ->disk('applicant-private')
                        ->directory(fn (): string => 'templates/'.$this->unitId())
                        ->visibility('private')
                        ->previewable(false)
                        ->fetchFileInformation(false)
                        ->getUploadedFileUsing(fn (string $file): ?array => \Illuminate\Support\Facades\Storage::disk('applicant-private')->exists($file)
                            ? ['name' => basename($file), 'size' => \Illuminate\Support\Facades\Storage::disk('applicant-private')->size($file), 'type' => 'application/octet-stream']
                            : null)
                        ->acceptedFileTypes(['application/pdf', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'])
                        ->maxSize(5120)
                        ->visible(fn (Forms\Get $get): bool => in_array($get('type'), ['file', 'placeholder'], true)),
                    Forms\Components\Toggle::make('active')->label('Aktif')->default(true),
                    Forms\Components\Toggle::make('required')
                        ->label('Wajib')
                        ->default(false)
                        ->visible(fn (Forms\Get $get): bool => $get('type') !== 'placeholder'),
                ])->columns(['default' => 1, 'md' => 2])->collapsible()->itemLabel(fn (array $state): string => $state['label'] ?? 'Field baru'),
            ])->collapsible(),
            Forms\Components\Section::make('Data Nilai')
                ->description('Default nonaktif. Jika diaktifkan, pendaftar mengisi nilai sesuai kelas, mata pelajaran, dan komponen yang ditentukan unit. Dapat dibatasi hanya untuk jalur tertentu.')
                ->schema([
                    Forms\Components\Toggle::make('academic_scores_enabled')
                        ->label('Aktifkan Data Nilai')
                        ->default(false)
                        ->live(),
                    Forms\Components\Toggle::make('academic_score_settings.required')
                        ->label('Semua nilai wajib diisi')
                        ->default(false)
                        ->visible(fn (Forms\Get $get): bool => (bool) $get('academic_scores_enabled')),
                    Forms\Components\Select::make('academic_score_settings.pathway_uuids')
                        ->label('Berlaku untuk Jalur')
                        ->helperText('Kosongkan untuk berlaku pada semua jalur pendaftaran unit.')
                        ->multiple()
                        ->searchable()
                        ->preload()
                        ->options(fn (): array => $this->pathwayOptions())
                        ->visible(fn (Forms\Get $get): bool => (bool) $get('academic_scores_enabled')),
                    Forms\Components\TextInput::make('academic_score_settings.min_score')
                        ->label('Nilai Minimum')
                        ->numeric()
                        ->default(0)
                        ->required()
                        ->visible(fn (Forms\Get $get): bool => (bool) $get('academic_scores_enabled')),
                    Forms\Components\TextInput::make('academic_score_settings.max_score')
                        ->label('Nilai Maksimum')
                        ->numeric()
                        ->default(100)
                        ->required()
                        ->visible(fn (Forms\Get $get): bool => (bool) $get('academic_scores_enabled')),
                    Forms\Components\Repeater::make('academic_score_settings.grades')
                        ->label('Kelas / Tingkat')
                        ->default([])
                        ->live()
                        ->schema([
                            Forms\Components\Hidden::make('key')
                                ->default(fn (): string => 'grade_'.strtolower(Str::random(10)))
                                ->required(),
                            Forms\Components\TextInput::make('label')
                                ->label('Label')
                                ->placeholder('Kelas VII')
                                ->required(),
                        ])
                        ->columns(1)
                        ->itemLabel(fn (array $state): string => $state['label'] ?? 'Kelas / tingkat')
                        ->visible(fn (Forms\Get $get): bool => (bool) $get('academic_scores_enabled')),
                    Forms\Components\Repeater::make('academic_score_settings.subjects')
                        ->label('Mata Pelajaran')
                        ->default([])
                        ->schema([
                            Forms\Components\Hidden::make('key')
                                ->default(fn (): string => 'subject_'.strtolower(Str::random(10)))
                                ->required(),
                            Forms\Components\TextInput::make('label')
                                ->label('Nama Mata Pelajaran')
                                ->required(),
                        ])
                        ->columns(1)
                        ->itemLabel(fn (array $state): string => $state['label'] ?? 'Mata pelajaran')
                        ->visible(fn (Forms\Get $get): bool => (bool) $get('academic_scores_enabled')),
                    Forms\Components\Repeater::make('academic_score_settings.assessments')
                        ->label('Komponen Nilai')
                        ->default([])
                        ->schema([
                            Forms\Components\Hidden::make('key')
                                ->default(fn (): string => 'assessment_'.strtolower(Str::random(10)))
                                ->required(),
                            Forms\Components\TextInput::make('label')
                                ->label('Label')
                                ->placeholder('Nilai Rapor S-1')
                                ->required(),
                            Forms\Components\Select::make('grade_keys')
                                ->label('Berlaku untuk Kelas / Tingkat')
                                ->helperText('Kosongkan untuk menampilkan komponen ini pada semua kelas/tingkat. Pilih kelas tertentu bila, misalnya, Semester 2 hanya berlaku untuk Kelas VII dan VIII.')
                                ->multiple()
                                ->searchable()
                                ->native(false)
                                ->options(fn (): array => $this->academicGradeOptions()),
                        ])
                        ->columns(1)
                        ->itemLabel(fn (array $state): string => $state['label'] ?? 'Komponen nilai')
                        ->visible(fn (Forms\Get $get): bool => (bool) $get('academic_scores_enabled')),
                ])
                ->columns(['default' => 1, 'md' => 2])
                ->collapsible(),

            Forms\Components\Section::make('Prestasi')
                ->description('Default nonaktif. Prestasi menggunakan daftar dinamis dan dapat dibatasi hanya untuk jalur tertentu.')
                ->schema([
                    Forms\Components\Toggle::make('achievements_enabled')
                        ->label('Aktifkan Prestasi')
                        ->default(false)
                        ->live(),
                    Forms\Components\Toggle::make('achievement_settings.required')
                        ->label('Minimal satu prestasi wajib')
                        ->default(false)
                        ->visible(fn (Forms\Get $get): bool => (bool) $get('achievements_enabled')),
                    Forms\Components\TextInput::make('achievement_settings.max_entries')
                        ->label('Maksimal Prestasi')
                        ->numeric()
                        ->minValue(1)
                        ->maxValue(20)
                        ->default(3)
                        ->required()
                        ->visible(fn (Forms\Get $get): bool => (bool) $get('achievements_enabled')),
                    Forms\Components\Select::make('achievement_settings.pathway_uuids')
                        ->label('Berlaku untuk Jalur')
                        ->helperText('Kosongkan untuk berlaku pada semua jalur pendaftaran unit.')
                        ->multiple()
                        ->searchable()
                        ->preload()
                        ->options(fn (): array => $this->pathwayOptions())
                        ->visible(fn (Forms\Get $get): bool => (bool) $get('achievements_enabled')),
                    Forms\Components\TagsInput::make('achievement_settings.levels')
                        ->label('Tingkat Prestasi')
                        ->default(['Sekolah', 'Kecamatan', 'Kabupaten/Kota', 'Provinsi', 'Nasional', 'Internasional'])
                        ->helperText('Contoh: Sekolah, Kabupaten/Kota, Provinsi, Nasional, Internasional.')
                        ->visible(fn (Forms\Get $get): bool => (bool) $get('achievements_enabled')),
                    Forms\Components\Select::make('achievement_settings.certificate_mode')
                        ->label('Sertifikat / Bukti Prestasi')
                        ->options(UnitConfiguration::ACHIEVEMENT_CERTIFICATE_MODES)
                        ->default(UnitConfiguration::ACHIEVEMENT_CERTIFICATE_MODE_OPTIONAL)
                        ->helperText('Tidak digunakan: field upload tidak tampil. Opsional: pendaftar boleh mengunggah satu bukti per prestasi. Wajib: setiap prestasi harus memiliki satu bukti.')
                        ->required()
                        ->visible(fn (Forms\Get $get): bool => (bool) $get('achievements_enabled')),
                    Forms\Components\Toggle::make('achievement_settings.show_year')
                        ->label('Tampilkan Tahun Prestasi')
                        ->default(false)
                        ->visible(fn (Forms\Get $get): bool => (bool) $get('achievements_enabled')),
                    Forms\Components\Toggle::make('achievement_settings.show_organizer')
                        ->label('Tampilkan Penyelenggara')
                        ->default(false)
                        ->visible(fn (Forms\Get $get): bool => (bool) $get('achievements_enabled')),
                    Forms\Components\Toggle::make('achievement_settings.show_description')
                        ->label('Tampilkan Keterangan Prestasi')
                        ->default(false)
                        ->visible(fn (Forms\Get $get): bool => (bool) $get('achievements_enabled')),
                ])
                ->columns(['default' => 1, 'md' => 2])
                ->collapsible(),

            Forms\Components\Section::make('Persyaratan Dokumen')->schema([
                Forms\Components\Repeater::make('document_requirements')->label('Dokumen')->schema([
                    Forms\Components\Hidden::make('key')->default(fn (): string => 'document_'.strtolower(Str::random(10)))->required(),
                    Forms\Components\TextInput::make('label')->label('Nama dokumen')->required(),
                    Forms\Components\Textarea::make('instructions')->label('Petunjuk'),
                    Forms\Components\TextInput::make('max_files')->label('Maksimum lampiran')->integer()->minValue(1)->maxValue(20)->default(1)->required(),
                    Forms\Components\Select::make('formats')->label('Format jawaban')->multiple()->options(['pdf' => 'PDF', 'docx' => 'DOCX', 'jpg' => 'JPG', 'png' => 'PNG'])->default(['pdf', 'jpg', 'png'])->required(),
                    Forms\Components\FileUpload::make('template_path')->label('Template PDF/DOCX')->disk('applicant-private')->directory(fn (): string => 'templates/'.$this->unitId())->visibility('private')->previewable(false)->fetchFileInformation(false)->getUploadedFileUsing(fn (string $file): ?array => \Illuminate\Support\Facades\Storage::disk('applicant-private')->exists($file) ? ['name' => basename($file), 'size' => \Illuminate\Support\Facades\Storage::disk('applicant-private')->size($file), 'type' => 'application/octet-stream'] : null)->acceptedFileTypes(['application/pdf', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'])->maxSize(5120),
                    Forms\Components\Toggle::make('active')->label('Aktif')->default(true),
                    Forms\Components\Toggle::make('required')->label('Wajib')->default(false),
                ])->columns(['default' => 1, 'md' => 2])->collapsible()->itemLabel(fn (array $state): string => $state['label'] ?? 'Dokumen baru'),
            ])->collapsible(),
            Forms\Components\Section::make('Tes pada Versi Ini')
                ->description('Pilih master tes yang berlaku pada versi ini. Sesi tetap merupakan data operasional: dapat ditambah atau diubah tanpa membuat versi konfigurasi baru.')
                ->schema([
                    Forms\Components\Repeater::make('test_definitions')
                        ->label('Daftar tes')
                        ->default([])
                        ->schema([
                            Forms\Components\Select::make('uuid')
                                ->label('Tes')
                                ->options(fn (): array => AdmissionTest::where('unit_id', $this->unitId())
                                    ->where('is_active', true)
                                    ->orderBy('sort_order')
                                    ->get()
                                    ->mapWithKeys(fn (AdmissionTest $test): array => [
                                        $test->uuid => $test->name.' — '.$test->programScopeLabel(),
                                    ])->all())
                                ->searchable()
                                ->preload()
                                ->live()
                                ->createOptionForm($this->admissionTestCreateFields())
                                ->createOptionUsing(fn (array $data): string => $this->createAdmissionTest($data))
                                ->createOptionAction(fn (Action $action): Action => $action
                                    ->modalHeading('Buat Tes Baru')
                                    ->modalWidth(MaxWidth::ThreeExtraLarge))
                                ->required(),
                            Forms\Components\Select::make('pathway_uuids')
                                ->label('Aktif pada Jalur')
                                ->helperText('Kosongkan untuk mengaktifkan tes ini pada semua jalur pendaftaran unit.')
                                ->multiple()
                                ->searchable()
                                ->preload()
                                ->options(fn (): array => $this->pathwayOptions()),
                        ])
                        ->extraItemActions([
                            Action::make('manageSessions')
                                ->label('Kelola Sesi')
                                ->icon('heroicon-m-calendar-days')
                                ->color('gray')
                                ->visible(function (array $arguments, Forms\Components\Repeater $component): bool {
                                    $item = $component->getRawItemState($arguments['item']);

                                    return filled($item['uuid'] ?? null);
                                })
                                ->modalHeading('Kelola Sesi Tes')
                                ->modalDescription('Perubahan sesi berlaku langsung sebagai data operasional dan tidak mengubah versi konfigurasi pendaftaran.')
                                ->modalWidth(MaxWidth::SevenExtraLarge)
                                ->slideOver()
                                ->modalSubmitActionLabel('Simpan Sesi')
                                ->form($this->sessionManagerFields())
                                ->mountUsing(function (Form $form, array $arguments, Forms\Components\Repeater $component): void {
                                    $test = $this->testFromRepeaterItem($arguments, $component);
                                    $form->fill(['sessions' => $this->sessionRows($test)]);
                                })
                                ->action(function (array $data, array $arguments, Forms\Components\Repeater $component): void {
                                    $test = $this->testFromRepeaterItem($arguments, $component);
                                    $this->saveManagedSessions($test, $data['sessions'] ?? []);

                                    Notification::make()
                                        ->title('Sesi tes tersimpan')
                                        ->body('Perubahan sesi '.$test->name.' berlaku langsung tanpa membuat versi konfigurasi baru.')
                                        ->success()
                                        ->send();
                                }),
                        ])
                        ->collapsible(),
                ])->collapsible(),
            app(ReRegistrationBuilder::class)->section(fn (): ?int => $this->unitId()),
        ])->statePath('data');
    }

    public function save(): void
    {
        app(\App\Services\CertificationAccessService::class)
            ->assertSensitiveOperation(auth()->user(), 'menyimpan konfigurasi pendaftaran unit');

        $configuration = UnitConfiguration::query()->where('uuid', $this->configurationUuid)->firstOrFail();
        [$data, $logoPath, $tableColumns] = $this->configurationFormData($configuration);

        DB::transaction(function () use ($configuration, $data, $logoPath, $tableColumns): void {
            app(UnitConfigurationService::class)->save($configuration, auth()->user(), $data);
            Unit::query()->whereKey($configuration->unit_id)->update(['logo_path' => $logoPath, 'registration_table_columns' => $tableColumns]);
        });
        Cache::forget($this->editorDraftKey());
        $this->loadUnit();

        Notification::make()
            ->title('Draft tersimpan')
            ->success()
            ->send();
    }

    public function saveDraftAndExit(): void
    {
        $this->save();

        $this->redirect(\Filament\Facades\Filament::getPanel('admin')->getUrl());
    }

    public function publish(): void
    {
        app(\App\Services\CertificationAccessService::class)
            ->assertSensitiveOperation(auth()->user(), 'mempublikasikan konfigurasi pendaftaran unit');

        $configuration = UnitConfiguration::query()->where('uuid', $this->configurationUuid)->firstOrFail();
        [$data, $logoPath, $tableColumns] = $this->configurationFormData($configuration);
        $service = app(UnitConfigurationService::class);

        try {
            $published = DB::transaction(function () use ($service, $configuration, $data, $logoPath, $tableColumns): UnitConfiguration {
                $draft = $service->save($configuration, auth()->user(), $data);
                $published = $service->save($draft->fresh(), auth()->user(), $data, true);
                Unit::query()->whereKey($configuration->unit_id)->update(['logo_path' => $logoPath, 'registration_table_columns' => $tableColumns]);

                return $published;
            });
        } catch (ValidationException $exception) {
            foreach ($exception->errors() as $key => $messages) {
                foreach ($messages as $message) {
                    $this->addError('data.'.$key, $message);
                }
            }

            Notification::make()
                ->title('Publikasi konfigurasi gagal')
                ->body(collect($exception->errors())->flatten()->first() ?: 'Periksa kembali konfigurasi sebelum mempublikasikan.')
                ->danger()
                ->persistent()
                ->send();

            return;
        }

        $publishedVersion = $published->version;
        Cache::forget($this->editorDraftKey());
        $this->loadUnit();

        Notification::make()
            ->title('Publikasi v'.$publishedVersion.' berhasil')
            ->body('Konfigurasi v'.$publishedVersion.' telah diaktifkan untuk pendaftar baru.')
            ->success()
            ->send();
    }

    /** @return array{0: array<string, mixed>, 1: ?string, 2: list<string>} */
    private function configurationFormData(UnitConfiguration $configuration): array
    {
        $data = $this->form->getState();

        $unit = Unit::query()->findOrFail($configuration->unit_id);
        app(UnitConfigurationService::class)->authorize(auth()->user(), $unit->id);

        $logoState = $data['unit_logo_path'] ?? [];
        $logoPath = is_array($logoState)
            ? (array_values($logoState)[0] ?? null)
            : (is_string($logoState) ? $logoState : null);
        $logoPath = is_string($logoPath) ? $logoPath : null;
        unset($data['unit_logo_path']);

        $tableColumns = app(RegistrationTableColumnService::class)->validateColumns(
            $unit,
            array_values($data['registration_table_columns'] ?? []),
        );
        unset($data['registration_table_columns']);

        $data['test_definitions'] = collect($data['test_definitions'] ?? [])
            ->map(fn (array $definition): array => [
                'id' => AdmissionTest::query()
                    ->where('unit_id', $configuration->unit_id)
                    ->where('uuid', $definition['uuid'] ?? null)
                    ->value('id'),
                'pathway_uuids' => array_values(array_filter(
                    is_array($definition['pathway_uuids'] ?? null) ? $definition['pathway_uuids'] : [],
                )),
            ])
            ->all();

        return [$data, $logoPath, $tableColumns];
    }

    public function enablePostAnnouncementForActiveRegistrations(): void
    {
        $unit = Unit::query()->where('uuid', $this->unitUuid)->firstOrFail();
        $result = app(UnitConfigurationService::class)
            ->enablePostAnnouncementForEligibleRegistrations($unit, auth()->user());
        Notification::make()
            ->title("{$result['updated']} pendaftaran diaktifkan untuk pasca-pengumuman")
            ->body("Versi registrasi awal dan tahap tidak berubah. {$result['skipped']} pendaftaran tidak memenuhi syarat atau sudah aktif.")
            ->success()
            ->send();
    }

    public function applyPublishedToActiveRegistrations(): void
    {
        $unit = Unit::query()->where('uuid', $this->unitUuid)->firstOrFail();

        $result = app(UnitConfigurationService::class)
            ->applyCurrentToEligibleActiveRegistrations($unit, auth()->user());

        Notification::make()
            ->title("{$result['updated']} pendaftaran aktif diperbarui")
            ->body("Perubahan Nilai/Prestasi hanya diterapkan ke pendaftar yang masih di tahap Validasi Data. Konfigurasi workflow lain tetap mengikuti pengaman proses yang sudah ada. {$result['skipped']} pendaftaran dilewati.")
            ->success()
            ->send();
    }

    // Legacy cache is never restored. Clear it only after explicit save/publish.
    private function editorDraftKey(): string
    {
        return 'spmb:unit-editor:'.auth()->id().':'.$this->configurationUuid;
    }

    public function reRegistrationPreviewForm(Form $form): Form
    {
        return $form
            ->schema(function (): array {
                if (! $this->reRegistrationPreview || ! $this->configurationUuid) {
                    return [];
                }

                $configuration = UnitConfiguration::query()->where('uuid', $this->configurationUuid)->firstOrFail();
                app(UnitConfigurationService::class)->authorize(auth()->user(), (int) $configuration->unit_id);
                $definitions = $this->previewConfigurationData($configuration)['re_registration_requirements'] ?? [];

                return app(ConfiguredReRegistrationForm::class)->preview($definitions);
            })
            ->statePath('reRegistrationPreviewData');
    }

    public function showReRegistrationPreview(): void
    {
        $unit = Unit::query()->where('uuid', $this->unitUuid)->firstOrFail();
        $configuration = UnitConfiguration::query()->where('uuid', $this->configurationUuid)->firstOrFail();
        abort_unless((int) $configuration->unit_id === (int) $unit->id, 403);
        app(UnitConfigurationService::class)->authorize(auth()->user(), (int) $unit->id);
        $this->reRegistrationPreview = true;
        $this->reRegistrationPreviewForm->fill();
        $this->dispatch('open-modal', id: 're-registration-preview');
    }

    public function showPreview(): void
    {
        $unit = Unit::query()->where('uuid', $this->unitUuid)->firstOrFail();
        $configuration = UnitConfiguration::query()->where('uuid', $this->configurationUuid)->firstOrFail();
        abort_unless((int) $configuration->unit_id === (int) $unit->id, 403);
        app(UnitConfigurationService::class)->authorize(auth()->user(), (int) $unit->id);
        $previewValues = array_replace($configuration->toArray(), $this->previewConfigurationData($configuration));
        $this->previewToken = (string) Str::uuid();
        Cache::put('spmb:form-preview:'.$this->previewToken, ['user_id' => auth()->id(), 'unit_id' => $configuration->unit_id, 'configuration_uuid' => $configuration->uuid, 'data' => $previewValues], now()->addMinutes(30));
        $configuredPathwayUuid = collect([
            ...($configuration->academic_score_settings['pathway_uuids'] ?? []),
            ...($configuration->achievement_settings['pathway_uuids'] ?? []),
        ])->filter()->first();

        $pathwayUuid = $configuredPathwayUuid
            ?: $unit->registrationPathways()->where('is_active', true)->whereNull('archived_at')->value('uuid');

        $this->preview = true;
        $this->previewForm->fill([
            'unit_uuid' => $unit->uuid,
            'unit_configuration_uuid' => $this->configurationUuid,
            'registration_opening_uuid' => $unit->registrationOpenings()->value('uuid'),
            'registration_pathway_uuid' => $pathwayUuid,
            'registrant_type' => 'parent',
        ]);
        $this->dispatch('open-modal', id: 'registration-preview');
    }

    public function previewConfiguration(): ?UnitConfiguration
    {
        if (! $this->preview || ! $this->configurationUuid) {
            return null;
        }
        $stored = UnitConfiguration::query()->where('uuid', $this->configurationUuid)->first();
        if (! $stored) {
            return null;
        }
        app(UnitConfigurationService::class)->authorize(auth()->user(), (int) $stored->unit_id);
        $snapshot = new UnitConfiguration();
        $snapshot->forceFill(array_replace($stored->toArray(), $this->previewConfigurationData($stored)));
        $snapshot->status = 'draft';
        $snapshot->unit_id = $stored->unit_id;
        return $snapshot;
    }

    private function previewConfigurationData(UnitConfiguration $configuration): array
    {
        // Preview is not an upload operation. Never cache transient Livewire
        // upload objects; serializing SplFileInfo can fail with HTTP 500.
        $data = $this->data;
        $data['unit_logo_path'] = null;
        $savedFields = collect($configuration->fields ?? [])->keyBy('key');
        $data['fields'] = collect($data['fields'] ?? [])
            ->filter(fn ($field): bool => is_array($field) && filled($field['key'] ?? null) && filled($field['label'] ?? null))
            ->map(function (array $field) use ($savedFields): array {
                if (($field['type'] ?? null) === 'placeholder') {
                    // FileUpload keeps stored paths and temporary files in a
                    // keyed array. Only a path already saved for THIS field
                    // may become a working preview download link.
                    unset($field['preview_pending_template_name']);
                    $state = $field['template_path'] ?? null;
                    $files = is_array($state) ? array_values($state) : [$state];
                    $saved = $savedFields->get($field['key']);
                    $savedPath = is_array($saved) && ($saved['type'] ?? null) === 'placeholder'
                        && is_string($saved['template_path'] ?? null)
                        ? $saved['template_path']
                        : null;
                    $pending = collect($files)->first(fn (mixed $file): bool =>
                        $file instanceof UploadedFile
                        || (is_string($file) && filled($file) && $file !== $savedPath)
                    );

                    $isSaved = $pending === null
                        && filled($savedPath)
                        && in_array($savedPath, $files, true)
                        && \Illuminate\Support\Facades\Storage::disk('applicant-private')->exists($savedPath);

                    $field['template_path'] = $isSaved ? $savedPath : null;

                    if ($pending !== null) {
                        $filename = $pending instanceof UploadedFile
                            ? $pending->getClientOriginalName()
                            : basename($pending);
                        $filename = trim(basename(str_replace('\\', '/', $filename)));
                        if ($filename !== '') {
                            $field['preview_pending_template_name'] = Str::limit($filename, 200);
                        }
                    }
                } else {
                    // Preserve existing behavior for all other field types.
                    $field['template_path'] = is_string($field['template_path'] ?? null)
                        ? $field['template_path']
                        : null;
                }

                if (in_array($field['type'] ?? '', ['select', 'multiselect'], true) && empty($field['options'])) {
                    $field['options'] = ['Contoh pilihan'];
                }

                return $field;
            })->values()->all();

        $data['document_requirements'] = collect($data['document_requirements'] ?? [])
            ->filter(fn (mixed $item): bool => is_array($item))
            ->map(function (array $item): array {
                $item['template_path'] = is_string($item['template_path'] ?? null)
                    ? $item['template_path']
                    : null;

                return $item;
            })->values()->all();

        $data['re_registration_requirements'] = collect($data['re_registration_requirements'] ?? [])
            ->filter(fn (mixed $item): bool => is_array($item) && filled($item['key'] ?? null) && filled($item['label'] ?? null))
            ->map(function (array $item): array {
                $item['template_path'] = null;

                return $item;
            })->values()->all();

        return app(UnitConfigurationService::class)->normalizeEditorData($data);
    }

    /** @return list<array{uuid: string}> */
    private function activeTestDefinitions(): array
    {
        $unitId = $this->unitId();

        if (! $unitId) {
            return [];
        }

        return AdmissionTest::query()
            ->where('unit_id', $unitId)
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->get()
            ->map(fn (AdmissionTest $test): array => ['uuid' => $test->uuid, 'pathway_uuids' => []])
            ->values()
            ->all();
    }

    private function admissionTestCreateFields(): array
    {
        return [
            Forms\Components\TextInput::make('name')
                ->label('Nama Tes')
                ->required()
                ->maxLength(150),
            Forms\Components\TextInput::make('code')
                ->label('Kode')
                ->maxLength(50),
            Forms\Components\Textarea::make('description')
                ->label('Deskripsi')
                ->columnSpanFull(),
            Forms\Components\Select::make('study_program_ids')
                ->label('Program Studi yang Mengikuti Tes')
                ->helperText('Kosongkan untuk semua program studi.')
                ->multiple()
                ->options(fn (): array => StudyProgram::query()
                    ->where('unit_id', $this->unitId())
                    ->where('is_active', true)
                    ->orderBy('sort_order')
                    ->get()
                    ->mapWithKeys(fn (StudyProgram $program): array => [$program->id => $program->label()])
                    ->all())
                ->visible(fn (): bool => Unit::query()->whereKey($this->unitId())->where('institution_type', 'university')->exists())
                ->searchable()
                ->preload(),
            Forms\Components\Select::make('result_type')
                ->label('Jenis Hasil')
                ->options(['score' => 'Nilai', 'pass_fail' => 'Lulus/Tidak'])
                ->default('score')
                ->required(),
            Forms\Components\TextInput::make('passing_score')
                ->label('Nilai Minimum')
                ->numeric(),
            Forms\Components\TextInput::make('sort_order')
                ->label('Urutan')
                ->numeric()
                ->default(0),
            Forms\Components\Toggle::make('is_required')
                ->label('Wajib')
                ->default(true),
        ];
    }

    private function createAdmissionTest(array $data): string
    {
        $unitId = $this->unitId();
        abort_unless($unitId, 404);
        app(UnitConfigurationService::class)->authorize(auth()->user(), $unitId);

        $test = AdmissionTest::create($data + ['unit_id' => $unitId, 'is_active' => true]);

        return $test->uuid;
    }

    private function sessionManagerFields(): array
    {
        return [
            Forms\Components\Repeater::make('sessions')
                ->label('Sesi')
                ->default([])
                ->schema([
                    Forms\Components\Hidden::make('uuid'),
                    Forms\Components\DateTimePicker::make('starts_at')
                        ->label('Mulai')
                        ->timezone(config('app.timezone'))
                        ->native(false)
                        ->displayFormat('d/m/Y H:i')
                        ->seconds(false)
                        ->required(),
                    Forms\Components\DateTimePicker::make('ends_at')
                        ->label('Selesai')
                        ->timezone(config('app.timezone'))
                        ->native(false)
                        ->displayFormat('d/m/Y H:i')
                        ->seconds(false)
                        ->required(),
                    Forms\Components\DateTimePicker::make('booking_closes_at')
                        ->label('Batas pemesanan/perpindahan')
                        ->timezone(config('app.timezone'))
                        ->native(false)
                        ->displayFormat('d/m/Y H:i')
                        ->seconds(false)
                        ->helperText('Kosongkan untuk otomatis 24 jam sebelum mulai.'),
                    Forms\Components\TextInput::make('location')
                        ->label('Lokasi')
                        ->required()
                        ->maxLength(255),
                    Forms\Components\TextInput::make('capacity')
                        ->label('Kuota')
                        ->integer()
                        ->minValue(1)
                        ->required(),
                    Forms\Components\Select::make('status')
                        ->label('Status')
                        ->options([
                            'active' => 'Aktif',
                            'closed' => 'Pemesanan ditutup',
                            'cancelled' => 'Dibatalkan',
                        ])
                        ->default('active')
                        ->required(),
                    Forms\Components\Textarea::make('instructions')
                        ->label('Petunjuk Peserta')
                        ->columnSpanFull(),
                ])
                ->columns(['default' => 1, 'md' => 2])
                ->addActionLabel('Tambah Sesi')
                ->deletable(false)
                ->reorderable(false)
                ->collapsible()
                ->itemLabel(fn (array $state): string => filled($state['starts_at'] ?? null)
                    ? Carbon::parse($state['starts_at'])->timezone(config('app.timezone'))->format('d/m/Y H:i').' · '.($state['location'] ?: 'Lokasi belum diisi')
                    : 'Sesi baru'),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function sessionRows(AdmissionTest $test): array
    {
        $timezone = config('app.timezone');

        return $test->sessions()
            ->orderBy('starts_at')
            ->get()
            ->map(fn (TestSession $session): array => [
                'uuid' => $session->uuid,
                'starts_at' => $session->starts_at?->copy()->timezone($timezone)->format('Y-m-d H:i:s'),
                'ends_at' => $session->ends_at?->copy()->timezone($timezone)->format('Y-m-d H:i:s'),
                'booking_closes_at' => $session->booking_closes_at?->copy()->timezone($timezone)->format('Y-m-d H:i:s'),
                'location' => $session->location,
                'capacity' => $session->capacity,
                'status' => $session->status,
                'instructions' => $session->instructions,
            ])
            ->values()
            ->all();
    }

    private function testFromRepeaterItem(array $arguments, Forms\Components\Repeater $component): AdmissionTest
    {
        $item = $component->getRawItemState($arguments['item']);

        return AdmissionTest::query()
            ->where('unit_id', $this->unitId())
            ->where('uuid', $item['uuid'] ?? null)
            ->firstOrFail();
    }

    /** @param list<array<string, mixed>> $rows */
    private function saveManagedSessions(AdmissionTest $test, array $rows): void
    {
        app(UnitConfigurationService::class)->authorize(auth()->user(), (int) $test->unit_id);

        DB::transaction(function () use ($test, $rows): void {
            foreach ($rows as $row) {
                $session = filled($row['uuid'] ?? null)
                    ? TestSession::query()
                        ->where('admission_test_id', $test->id)
                        ->where('uuid', $row['uuid'])
                        ->firstOrFail()
                    : null;

                $payload = [
                    'admission_test_id' => $test->id,
                    'starts_at' => $this->normalizeSessionDate($row['starts_at'] ?? null),
                    'ends_at' => $this->normalizeSessionDate($row['ends_at'] ?? null),
                    'booking_closes_at' => $this->normalizeSessionDate($row['booking_closes_at'] ?? null),
                    'location' => $row['location'] ?? null,
                    'capacity' => $row['capacity'] ?? null,
                    'instructions' => $row['instructions'] ?? null,
                    'status' => $row['status'] ?? 'active',
                ];

                app(TestBookingService::class)->saveSession($session, $payload, auth()->user());
            }
        });
    }

    private function normalizeSessionDate(mixed $value): ?string
    {
        if (blank($value)) {
            return null;
        }

        return Carbon::parse($value)
            ->timezone(config('app.timezone'))
            ->format('Y-m-d H:i:s');
    }

    /**
     * Live repeaters briefly contain rows whose label is still null while the
     * user is adding a new item. Filament Select requires every option label to
     * be a string, so only expose complete rows as selectable options.
     */
    private function formGroupOptions(): array
    {
        return collect($this->data['form_groups'] ?? [])
            ->filter(fn (mixed $group): bool => is_array($group)
                && filled($group['key'] ?? null)
                && filled($group['label'] ?? null))
            ->mapWithKeys(fn (array $group): array => [
                (string) $group['key'] => trim((string) $group['label']),
            ])
            ->all();
    }

    private function academicGradeOptions(): array
    {
        return collect($this->data['academic_score_settings']['grades'] ?? [])
            ->filter(fn (mixed $grade): bool => is_array($grade)
                && filled($grade['key'] ?? null)
                && filled($grade['label'] ?? null))
            ->mapWithKeys(fn (array $grade): array => [
                (string) $grade['key'] => trim((string) $grade['label']),
            ])
            ->all();
    }

    private function formLayoutOptions(): array
    {
        $options = [
            'registration_choice' => 'Pilihan Pendaftaran (tetap pertama)',
            'identity' => 'Identitas Calon Siswa / Mahasiswa',
            'parents' => 'Data Orang Tua',
        ];

        foreach ($this->data['form_groups'] ?? [] as $group) {
            if (filled($group['key'] ?? null) && filled($group['label'] ?? null)) {
                $options['group:'.$group['key']] = $group['label'];
            }
        }

        $options['academic_scores'] = 'Data Nilai';
        $options['achievements'] = 'Prestasi';

        return $options;
    }

    private function pathwayOptions(): array
    {
        $unitId = $this->unitId();

        if (! $unitId) {
            return [];
        }

        return \App\Models\RegistrationPathway::query()
            ->where('unit_id', $unitId)
            ->whereNull('archived_at')
            ->orderBy('name')
            ->pluck('name', 'uuid')
            ->all();
    }

    private function unitId(): ?int
    {
        return Unit::query()->operational()->where('uuid', $this->unitUuid)->value('id');
    }
}
