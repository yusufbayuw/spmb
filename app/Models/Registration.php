<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUuid;
use App\Services\AuditTrail;
use App\Services\RegistrationNumberService;
use App\Services\ReRegistrationConfiguration;
use App\Services\SpmbNotificationService;
use App\Services\TestBookingService;
use App\Services\UnitConfigurationService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class Registration extends Model
{
    use HasFactory;
    use HasPublicUuid;

    public const STAGES = [
        'data_validation' => 'Validasi Data',
        'virtual_account' => 'Penerbitan Virtual Account',
        'payment' => 'Pembayaran Formulir',
        'payment_verification' => 'Verifikasi Pembayaran',
        'applicant_card' => 'Kartu Pendaftar',
        'documents' => 'Melengkapi Berkas',
        'document_verification' => 'Verifikasi Berkas',
        'tests' => 'Rangkaian Tes',
        'selection' => 'Seleksi Peserta',
        'announcement' => 'Pengumuman',
        'waiting_list' => 'Daftar Tunggu',
        'admission_offer' => 'Penawaran Penerimaan',
        're_registration' => 'Daftar Ulang',
        'enrollment' => 'Enrollment',
        'completed' => 'Selesai',
    ];

    public const WORKFLOW_BLOCK_LABELS = [
        'applicant_card' => 'Kartu Pendaftar',
        'documents' => 'Melengkapi & Verifikasi Berkas',
    ];

    public const DEFAULT_WORKFLOW_BLOCKS = ['applicant_card', 'documents'];

    public const LIFECYCLE_STATUSES = [
        'active' => 'Aktif',
        'withdrawn' => 'Mengundurkan Diri',
        'cancelled' => 'Dibatalkan',
        'archived' => 'Diarsipkan',
    ];

    public const STAGE_TRANSITIONS = [
        'data_validation' => ['virtual_account'],
        'virtual_account' => ['payment'],
        'payment' => ['payment_verification'],
        'payment_verification' => ['payment', 'applicant_card'],
        'applicant_card' => ['documents'],
        'documents' => ['document_verification'],
        'document_verification' => ['documents', 'tests', 'selection'],
        'tests' => ['selection'],
        'selection' => ['announcement'],
        'announcement' => ['admission_offer', 'waiting_list', 'completed'],
        'waiting_list' => ['admission_offer'],
        'admission_offer' => ['re_registration', 'completed'],
        're_registration' => ['enrollment'],
        'enrollment' => ['completed'],
        'completed' => [],
    ];

    protected $fillable = [
        're_registration_configuration_id', 're_registration_snapshot', 're_registration_submitted_at', 're_registration_revision', 'post_announcement_enabled_override',
        'unit_configuration_id', 'custom_answers', 'user_id', 'unit_id', 'registration_opening_id', 'registration_pathway_id', 'registrant_type', 'registrant_relationship', 'registration_number', 'nik', 'full_name', 'nisn', 'nickname', 'gender', 'birth_place', 'birth_date', 'religion', 'child_order', 'siblings_count', 'home_address', 'rt', 'rw', 'village', 'district', 'city', 'province', 'province_code', 'city_code', 'district_code', 'village_code', 'postal_code', 'phone', 'email', 'previous_school', 'previous_school_address', 'graduation_year', 'status', 'current_stage', 'lifecycle_status', 'lifecycle_reason', 'lifecycle_changed_by', 'lifecycle_changed_at', 'data_validation_status', 'data_validation_notes', 'data_validated_by', 'data_validated_at', 'applicant_card_number', 'applicant_card_issued_by', 'applicant_card_issued_at', 'documents_completed_at', 'documents_verified_at', 'rejection_reason', 'submitted_at', 'verified_at', 'payment_verified_at', 'accepted_at', 're_registration_completed_at', 'test_schedule_confirmed_at', 'enrolled_at', 'enrolled_by',
    ];

    protected $casts = [
        're_registration_snapshot' => 'array', 're_registration_submitted_at' => 'datetime', 're_registration_revision' => 'integer', 'post_announcement_enabled_override' => 'boolean',
        'custom_answers' => 'array', 'birth_date' => 'date', 'submitted_at' => 'datetime', 'verified_at' => 'datetime', 'payment_verified_at' => 'datetime', 'accepted_at' => 'datetime', 're_registration_completed_at' => 'datetime', 'enrolled_at' => 'datetime', 'data_validated_at' => 'datetime', 'applicant_card_issued_at' => 'datetime', 'documents_completed_at' => 'datetime', 'documents_verified_at' => 'datetime', 'test_schedule_confirmed_at' => 'datetime', 'lifecycle_changed_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (Registration $registration): void {
            $registration->unit_configuration_id ??= app(UnitConfigurationService::class)->current((int) $registration->unit_id)?->id;
        });

        static::saving(function (Registration $registration): void {
            if (! $registration->registration_pathway_id || (! $registration->isDirty('registration_pathway_id') && $registration->exists)) {
                return;
            }

            $isAvailableForUnit = RegistrationPathway::query()
                ->availableForUnit((int) $registration->unit_id)
                ->whereKey($registration->registration_pathway_id)
                ->exists();

            if (! $isAvailableForUnit) {
                throw ValidationException::withMessages([
                    'registration_pathway_id' => 'Jalur pendaftaran tidak aktif atau tidak tersedia untuk unit yang dipilih.',
                ]);
            }
        });

    }

    public function scopeOperational(Builder $query): Builder
    {
        return $query
            ->where('lifecycle_status', 'active')
            ->whereHas('unit', fn (Builder $unitQuery): Builder => $unitQuery->operational());
    }

    public function configuration(): BelongsTo
    {
        return $this->belongsTo(UnitConfiguration::class, 'unit_configuration_id');
    }

    public function reRegistrationConfiguration(): BelongsTo
    {
        return $this->belongsTo(UnitConfiguration::class, 're_registration_configuration_id');
    }

    public function enabledStages(): array
    {
        $stages = self::STAGES;
        $decision = $this->selection?->decision;
        $isAcceptedFlow = $decision === 'accepted'
            || in_array($this->current_stage, ['admission_offer', 're_registration', 'enrollment'], true)
            || in_array($this->status, ['confirmed', 'enrolled'], true);
        $isWaitingListFlow = $decision === 'waiting_list' || $this->current_stage === 'waiting_list';

        if (! $isWaitingListFlow) {
            unset($stages['waiting_list']);
        }

        if (! $isAcceptedFlow) {
            unset($stages['admission_offer'], $stages['re_registration'], $stages['enrollment']);
        }

        if (! $this->postAnnouncementEnabled()) {
            unset($stages['waiting_list'], $stages['admission_offer'], $stages['re_registration'], $stages['enrollment']);
        }

        $configuration = $this->configuration;

        if ($configuration && ! $configuration->payment_enabled) {
            unset($stages['virtual_account'], $stages['payment'], $stages['payment_verification']);
        }

        if ($configuration && ! $configuration->documents_enabled) {
            unset($stages['documents'], $stages['document_verification']);
        }

        if (! $this->registrationCardEnabled()) {
            unset($stages['applicant_card']);
        }

        if ($configuration && (! $configuration->tests_enabled || ! collect($this->configuredTests())->contains('is_required', true))) {
            unset($stages['tests']);
        }

        $unitStageLabels = is_array($configuration?->workflow_stage_labels)
            ? $configuration->workflow_stage_labels
            : [];

        foreach ($stages as $stage => $defaultLabel) {
            if (filled($unitStageLabels[$stage] ?? null)) {
                $stages[$stage] = trim((string) $unitStageLabels[$stage]);
            }
        }

        $orderedKeys = ['data_validation'];

        foreach (['virtual_account', 'payment', 'payment_verification'] as $stage) {
            if (array_key_exists($stage, $stages)) {
                $orderedKeys[] = $stage;
            }
        }

        foreach ($this->workflowBlocks() as $block) {
            if ($block === 'applicant_card' && array_key_exists('applicant_card', $stages)) {
                $orderedKeys[] = 'applicant_card';
            }

            if ($block === 'documents') {
                foreach (['documents', 'document_verification'] as $stage) {
                    if (array_key_exists($stage, $stages)) {
                        $orderedKeys[] = $stage;
                    }
                }
            }
        }

        foreach (['tests', 'selection', 'announcement', 'waiting_list', 'admission_offer', 're_registration', 'enrollment', 'completed'] as $stage) {
            if (array_key_exists($stage, $stages)) {
                $orderedKeys[] = $stage;
            }
        }

        $ordered = [];
        foreach (array_unique($orderedKeys) as $stage) {
            if (array_key_exists($stage, $stages)) {
                $ordered[$stage] = $stages[$stage];
            }
        }

        foreach ($stages as $stage => $label) {
            if (! array_key_exists($stage, $ordered)) {
                $ordered[$stage] = $label;
            }
        }

        $completionStage = $this->completionAfterStage();

        if ($completionStage && array_key_exists($completionStage, $ordered)) {
            $truncated = [];

            foreach ($ordered as $stage => $label) {
                if ($stage === 'completed') {
                    continue;
                }

                $truncated[$stage] = $label;

                if ($stage === $completionStage) {
                    break;
                }
            }

            $truncated['completed'] = $ordered['completed'] ?? self::STAGES['completed'];

            return $truncated;
        }

        return $ordered;
    }

    /** @return list<string> */
    public function workflowBlocks(): array
    {
        $configured = is_array($this->configuration?->workflow_blocks)
            ? $this->configuration->workflow_blocks
            : [];

        $blocks = collect($configured)
            ->map(fn (mixed $block): ?string => is_array($block) ? ($block['key'] ?? null) : (is_string($block) ? $block : null))
            ->filter(fn (?string $block): bool => $block !== null && array_key_exists($block, self::WORKFLOW_BLOCK_LABELS))
            ->unique()
            ->values()
            ->all();

        foreach (self::DEFAULT_WORKFLOW_BLOCKS as $block) {
            if (! in_array($block, $blocks, true)) {
                $blocks[] = $block;
            }
        }

        return $blocks;
    }

    public function usesConfigurableWorkflow(): bool
    {
        return (bool) $this->configuration && ! $this->configuration->legacy;
    }

    public function registrationCardEnabled(): bool
    {
        return $this->configuration?->registrationCardEnabled() ?? true;
    }

    public function testCardEnabled(): bool
    {
        return $this->configuration?->testCardEnabled() ?? true;
    }

    public function nextEnabledStage(string $stage): ?string
    {
        $stages = array_keys($this->enabledStages());
        $index = array_search($stage, $stages, true);

        return $index === false ? null : ($stages[$index + 1] ?? null);
    }

    public function completionAfterStage(): ?string
    {
        $stage = $this->configuration?->completion_after_stage;

        if ($stage === 'applicant_card' && ! $this->registrationCardEnabled()) {
            return null;
        }

        return is_string($stage) && array_key_exists($stage, self::STAGES) && $stage !== 'completed'
            ? $stage
            : null;
    }

    public function shouldCompleteAfter(string $stage): bool
    {
        return $this->completionAfterStage() === $stage;
    }

    /** @return list<string> */
    public function applicantVisibleStageKeys(): array
    {
        $configuration = $this->configuration;
        $visible = is_array($configuration?->applicant_visible_stages)
            ? $configuration->applicant_visible_stages
            : array_keys(self::STAGES);

        $visible = collect($visible)
            ->filter(fn (mixed $stage): bool => is_string($stage) && array_key_exists($stage, self::STAGES))
            ->unique()
            ->values()
            ->all();

        if (! in_array('completed', $visible, true)) {
            $visible[] = 'completed';
        }

        return $visible;
    }

    public function completionTitle(): string
    {
        return trim((string) ($this->presentationConfiguration()?->completion_title ?: 'Pendaftaran Telah Selesai'));
    }

    public function completionMessage(): string
    {
        return trim((string) ($this->presentationConfiguration()?->completion_message
            ?: 'Terima kasih telah mengikuti seluruh proses pendaftaran. Informasi selanjutnya akan disampaikan oleh unit melalui kanal resmi.'));
    }

    private function presentationConfiguration(): ?UnitConfiguration
    {
        $configuration = $this->configuration;

        if (! $configuration || $configuration->status !== 'published') {
            return $configuration;
        }

        return app(UnitConfigurationService::class)->current((int) $this->unit_id) ?: $configuration;
    }

    /**
     * Tahapan yang ditampilkan kepada pendaftar. Workflow internal tetap
     * menggunakan enabledStages(), sedangkan program studi boleh mengatur
     * label, keterangan, dan visibilitas tanpa mengubah urutan runtime.
     */
    public function progressStages(): array
    {
        $enabledStages = $this->enabledStages();
        $stages = $enabledStages;
        $studyProgram = $this->opening?->studyProgram;

        if ($this->unit?->isHigherEducation() && $studyProgram) {
            $configuredStages = [];
            $steps = collect($studyProgram->configuredWorkflowSteps())->keyBy('stage');

            foreach ($enabledStages as $stage => $label) {
                $step = $steps->get($stage);

                if (! $step) {
                    $configuredStages[$stage] = $label;

                    continue;
                }

                if (($step['visible'] ?? true) || $stage === $this->current_stage) {
                    $configuredStages[$stage] = filled($step['label'] ?? null)
                        ? trim((string) $step['label'])
                        : $label;
                }
            }

            $stages = $configuredStages ?: $enabledStages;
        }

        $visible = $this->applicantVisibleStageKeys();

        $filtered = collect($stages)
            ->filter(fn (string $label, string $stage): bool => in_array($stage, $visible, true))
            ->all();

        return $filtered ?: ['completed' => $stages['completed'] ?? self::STAGES['completed']];
    }

    public function currentStageDescription(): ?string
    {
        if (! $this->unit?->isHigherEducation() || ! $this->opening?->studyProgram) {
            return null;
        }

        $description = $this->opening->studyProgram->workflowStep((string) $this->current_stage)['description'] ?? null;

        return filled($description) ? $description : null;
    }

    public function configuredTests(): array
    {
        if (! $this->configuration) {
            return $this->unit->admissionTests()->where('is_active', true)->get()
                ->filter(fn (AdmissionTest $test): bool => $test->appliesToStudyProgram($this->opening?->study_program_id))
                ->map(fn (AdmissionTest $test): array => $test->only(['id', 'name', 'study_program_id', 'is_required', 'passing_score', 'result_type'])
                    + ['study_program_ids' => $test->effectiveProgramIds()])
                ->values()->all();
        }
        if (! $this->configuration->tests_enabled) {
            return [];
        }

        $pathwayUuid = $this->pathway?->uuid
            ?? RegistrationPathway::query()->whereKey($this->registration_pathway_id)->value('uuid');

        return array_values(array_filter($this->configuration->test_definitions, function (array $test) use ($pathwayUuid): bool {
            $matchesProgram = array_key_exists('study_program_ids', $test) && is_array($test['study_program_ids'])
                ? ($test['study_program_ids'] === [] || (
                    $this->opening?->study_program_id !== null
                    && in_array((int) $this->opening->study_program_id, array_map('intval', $test['study_program_ids']), true)
                ))
                : (empty($test['study_program_id'])
                    || (int) $test['study_program_id'] === (int) $this->opening?->study_program_id);

            $pathwayUuids = is_array($test['pathway_uuids'] ?? null)
                ? array_values(array_filter($test['pathway_uuids']))
                : [];
            $matchesPathway = $pathwayUuids === []
                || (filled($pathwayUuid) && in_array($pathwayUuid, $pathwayUuids, true));

            return $matchesProgram && $matchesPathway;
        }));
    }

    public function documentRequirements(): array
    {
        if ($this->configuration && ! $this->configuration->documents_enabled) {
            return [];
        }

        $definitions = $this->configuration?->document_requirements
            ?? app(UnitConfigurationService::class)->defaults($this->unit)['document_requirements'];

        $definitions = $this->withLatestPresentationMetadata(
            $definitions,
            'document_requirements',
            ['label', 'instructions', 'template_path'],
        );

        return array_values(array_filter($definitions, fn (array $definition): bool => (bool) $definition['active']));
    }

    public function documentsComplete(bool $verified = false): bool
    {
        $documents = $this->documents()->get();
        foreach ($this->documentRequirements() as $requirement) {
            if (! $requirement['required']) {
                continue;
            }
            $files = $documents->filter(fn (Document $document): bool => ($document->requirement_key ?: $document->type) === $requirement['key']);
            if ($files->isEmpty() || $files->contains(fn (Document $document): bool => filled($document->rejection_reason) || ($verified && (! $document->is_verified || ! $document->security_scanned_at)))) {
                return false;
            }
        }

        return true;
    }

    public function selectionMode(): string
    {
        $mode = (string) ($this->configuration?->selection_mode ?? 'flexible');

        return in_array($mode, ['manual', 'batch', 'flexible'], true) ? $mode : 'flexible';
    }

    public function usesSelectionBatch(): bool
    {
        return $this->selectionMode() === 'batch';
    }

    public function allowsManualSelection(): bool
    {
        return in_array($this->selectionMode(), ['manual', 'flexible'], true);
    }

    public function postAnnouncementEnabled(): bool
    {
        return $this->post_announcement_enabled_override ?? (bool) ($this->configuration?->post_announcement_enabled ?? false);
    }

    /** @return list<array<string, mixed>> */
    public function reRegistrationRequirements(): array
    {
        if (is_array($this->re_registration_snapshot)) {
            $snapshot = $this->re_registration_snapshot;
            // Legacy forms retain live presentation-only instructions; the builder
            // freezes all of its definitions once re-registration starts.
            if (! collect(app(ReRegistrationConfiguration::class)->normalize($snapshot))
                ->contains(fn (array $definition): bool => ($definition['schema_version'] ?? 1) >= 2)) {
                return $this->withLatestPresentationMetadata($snapshot, 're_registration_requirements', ['instructions']);
            }

            return $snapshot;
        }

        if ($this->post_announcement_enabled_override && $this->reRegistrationConfiguration) {
            return array_values(array_filter(
                $this->reRegistrationConfiguration->re_registration_requirements ?? [],
                fn (array $definition): bool => (bool) ($definition['active'] ?? true),
            ));
        }

        $requirements = $this->configuration?->re_registration_requirements ?? [];
        $requirements = $this->withLatestPresentationMetadata(
            $requirements,
            're_registration_requirements',
            ['label', 'instructions'],
        );

        return array_values(array_filter(
            $requirements,
            fn (array $requirement): bool => (bool) ($requirement['active'] ?? true),
        ));
    }

    /**
     * Existing registrations stay pinned to their workflow/configuration version.
     * Presentation-only metadata may safely follow the latest published version
     * when the same stable key still exists.
     *
     * @param  list<array<string, mixed>>  $definitions
     * @param  list<string>  $displayKeys
     * @return list<array<string, mixed>>
     */
    private function withLatestPresentationMetadata(array $definitions, string $attribute, array $displayKeys): array
    {
        if (! $this->configuration || $this->configuration->status !== 'published') {
            return $definitions;
        }

        $current = app(UnitConfigurationService::class)->current((int) $this->unit_id);

        if (! $current || $current->id === $this->configuration->id) {
            return $definitions;
        }

        $latestByKey = collect($current->{$attribute} ?? [])->keyBy('key');

        return collect($definitions)
            ->map(function (array $definition) use ($latestByKey, $displayKeys): array {
                $latest = $latestByKey->get($definition['key'] ?? null);

                if (! is_array($latest)) {
                    return $definition;
                }

                foreach ($displayKeys as $key) {
                    if (array_key_exists($key, $latest)) {
                        $definition[$key] = $latest[$key];
                    }
                }

                return $definition;
            })
            ->values()
            ->all();
    }

    public function reRegistrationComplete(): bool
    {
        $requirements = $this->reRegistrationRequirements();
        $requiresSubmission = $this->usesNewReRegistrationForm();

        if ($requiresSubmission && ! $this->re_registration_submitted_at) {
            return false;
        }

        $items = $this->reRegistrationItems()->get()->keyBy('requirement_key');

        foreach ($requirements as $requirement) {
            if (($requirement['type'] ?? null) === 'placeholder') {
                continue;
            }

            $item = $items->get($requirement['key'] ?? '');
            if (! ($requirement['required'] ?? false) && ! ($requiresSubmission && $item?->hasAnswer())) {
                continue;
            }

            if (! $item || $item->status !== 'verified') {
                return false;
            }
        }

        return true;
    }

    public function usesNewReRegistrationForm(): bool
    {
        return collect(app(ReRegistrationConfiguration::class)->normalize($this->reRegistrationRequirements()))
            ->contains(fn (array $requirement): bool => ($requirement['schema_version'] ?? 1) >= 2);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function unit()
    {
        return $this->belongsTo(Unit::class);
    }

    public function opening()
    {
        return $this->belongsTo(RegistrationOpening::class, 'registration_opening_id');
    }

    public function pathway(): BelongsTo
    {
        return $this->belongsTo(RegistrationPathway::class, 'registration_pathway_id');
    }

    public function provinceRegion(): BelongsTo
    {
        return $this->belongsTo(Province::class, 'province_code', 'code');
    }

    public function regencyRegion(): BelongsTo
    {
        return $this->belongsTo(Regency::class, 'city_code', 'code');
    }

    public function districtRegion(): BelongsTo
    {
        return $this->belongsTo(District::class, 'district_code', 'code');
    }

    public function villageRegion(): BelongsTo
    {
        return $this->belongsTo(Village::class, 'village_code', 'code');
    }

    public function parentInfo()
    {
        return $this->hasOne(ParentInfo::class);
    }

    public function continuationLink(): HasOne
    {
        return $this->hasOne(ContinuationRegistrationLink::class);
    }

    public function consent(): HasOne
    {
        return $this->hasOne(RegistrationConsent::class);
    }

    public function documents()
    {
        return $this->hasMany(Document::class)->whereNull('superseded_at');
    }

    public function payments()
    {
        return $this->hasMany(Payment::class);
    }

    public function receipts(): HasManyThrough
    {
        return $this->hasManyThrough(PaymentReceipt::class, Payment::class);
    }

    public function latestPayment()
    {
        return $this->hasOne(Payment::class)->latestOfMany();
    }

    public function virtualAccount()
    {
        return $this->hasOne(VirtualAccount::class);
    }

    public function testBookings(): HasMany
    {
        return $this->hasMany(TestBooking::class);
    }

    public function testResults()
    {
        return $this->hasMany(AdmissionTestResult::class);
    }

    public function academicScores(): HasMany
    {
        return $this->hasMany(RegistrationAcademicScore::class);
    }

    public function achievements(): HasMany
    {
        return $this->hasMany(RegistrationAchievement::class);
    }

    public function selection()
    {
        return $this->hasOne(Selection::class);
    }

    public function announcement()
    {
        return $this->hasOne(Announcement::class);
    }

    public function admissionOffer()
    {
        return $this->hasOne(AdmissionOffer::class);
    }

    public function reRegistrationItems(): HasMany
    {
        return $this->hasMany(ReRegistrationItem::class)->orderBy('sort_order')->orderBy('id');
    }

    public function enrolledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'enrolled_by');
    }

    public function dataValidator()
    {
        return $this->belongsTo(User::class, 'data_validated_by');
    }

    public function cardIssuer()
    {
        return $this->belongsTo(User::class, 'applicant_card_issued_by');
    }

    public function lifecycleChangedBy()
    {
        return $this->belongsTo(User::class, 'lifecycle_changed_by');
    }

    public function generateRegistrationNumber(): string
    {
        return app(RegistrationNumberService::class)->assign($this);
    }

    public function generateApplicantCardNumber(): string
    {
        if (filled($this->registration_number)) {
            return (string) $this->registration_number;
        }

        $year = $this->opening?->academic_year
            ? str_replace(['/', '-'], '', $this->opening->academic_year)
            : ($this->created_at?->format('Y') ?? now()->format('Y'));

        return $this->unit->code.'-'.$year.'-'.str_pad((string) $this->id, 4, '0', STR_PAD_LEFT);
    }

    public function applicantCardDisplayNumber(): string
    {
        $number = trim((string) ($this->applicant_card_number ?: $this->registration_number));

        if ($number === '') {
            return '—';
        }

        return preg_replace('/^KARTU-/i', '', $number) ?: $number;
    }

    public function stageLabel(): string
    {
        if ($this->unit?->isHigherEducation() && $this->opening?->studyProgram) {
            $configuredLabel = $this->opening->studyProgram->workflowStep((string) $this->current_stage)['label'] ?? null;

            if (filled($configuredLabel)) {
                return $configuredLabel;
            }
        }

        $unitConfiguredLabel = $this->configuration?->workflow_stage_labels[$this->current_stage] ?? null;

        if (filled($unitConfiguredLabel)) {
            return trim((string) $unitConfiguredLabel);
        }

        return self::STAGES[$this->current_stage] ?? (string) $this->current_stage;
    }

    public function lifecycleLabel(): string
    {
        $status = $this->lifecycle_status ?: 'active';

        return self::LIFECYCLE_STATUSES[$status] ?? $status;
    }

    public function registrationFee(): float
    {
        return (float) ($this->opening?->registration_fee ?? 0);
    }

    public function isOperational(): bool
    {
        return ($this->lifecycle_status ?: 'active') === 'active'
            && ($this->unit?->isOperational() ?? false);
    }

    public function assertOperational(): void
    {
        if (! ($this->unit?->isOperational() ?? false)) {
            throw ValidationException::withMessages([
                'unit_id' => 'Unit / institusi sedang nonaktif. Seluruh proses pendaftaran untuk unit ini dihentikan sementara.',
            ]);
        }

        if (($this->lifecycle_status ?: 'active') !== 'active') {
            throw ValidationException::withMessages([
                'lifecycle_status' => 'Pendaftaran tidak aktif ('.$this->lifecycleLabel().') dan tidak dapat melanjutkan proses.',
            ]);
        }
    }

    public function changeLifecycle(string $status, User $actor, ?string $reason = null): void
    {
        DB::transaction(function () use ($status, $actor, $reason): void {
            if (! array_key_exists($status, self::LIFECYCLE_STATUSES)) {
                throw ValidationException::withMessages(['lifecycle_status' => 'Status lifecycle tidak valid.']);
            }

            $currentStatus = $this->lifecycle_status ?: 'active';

            if ($status === $currentStatus) {
                return;
            }

            if ($status === 'archived' && $currentStatus === 'active' && $this->current_stage !== 'completed') {
                throw ValidationException::withMessages([
                    'lifecycle_status' => 'Pendaftaran aktif hanya dapat diarsipkan setelah workflow selesai.',
                ]);
            }

            if (in_array($status, ['withdrawn', 'cancelled'], true) && blank($reason)) {
                throw ValidationException::withMessages([
                    'lifecycle_reason' => 'Alasan wajib diisi untuk pengunduran diri atau pembatalan.',
                ]);
            }

            $this->update([
                'lifecycle_status' => $status,
                'lifecycle_reason' => $status === 'active' ? null : $reason,
                'lifecycle_changed_by' => $actor->id,
                'lifecycle_changed_at' => now(),
            ]);

            if (in_array($status, ['cancelled', 'withdrawn'], true)) {
                app(TestBookingService::class)->release($this);
            }

            app(SpmbNotificationService::class)->lifecycleChanged($this->fresh(), $status, $actor, $reason);
        }, 5);
    }

    public function canTransitionTo(string $targetStage): bool
    {
        if (! array_key_exists($targetStage, self::STAGES)) {
            return false;
        }

        if ($this->current_stage === $targetStage) {
            return true;
        }

        if ($this->shouldCompleteAfter((string) $this->current_stage)) {
            return $targetStage === 'completed';
        }

        if (! $this->postAnnouncementEnabled()
            && in_array($this->current_stage, ['announcement', 'waiting_list', 'admission_offer', 're_registration', 'enrollment'], true)) {
            return $targetStage === 'completed';
        }

        if ($this->configuration && ! $this->configuration->legacy) {
            if (in_array($this->current_stage, ['announcement', 'waiting_list', 'admission_offer', 're_registration', 'enrollment'], true)) {
                return in_array($targetStage, self::STAGE_TRANSITIONS[$this->current_stage] ?? [], true);
            }

            $stages = array_keys($this->enabledStages());
            $index = array_search($this->current_stage, $stages, true);
            $next = $index === false ? null : ($stages[$index + 1] ?? null);

            return $targetStage === $next
                || ($this->current_stage === 'payment_verification' && $targetStage === 'payment')
                || ($this->current_stage === 'document_verification' && $targetStage === 'documents')
                || ($this->current_stage === 'document_verification' && $targetStage === 'selection' && ! collect($this->configuredTests())->contains('is_required', true));
        }

        return in_array($targetStage, self::STAGE_TRANSITIONS[$this->current_stage] ?? [], true);
    }

    public function assertCurrentStage(string|array $expectedStages): void
    {
        $this->assertOperational();
        $expectedStages = (array) $expectedStages;

        if (in_array($this->current_stage, $expectedStages, true)) {
            return;
        }

        $expectedLabels = collect($expectedStages)
            ->map(fn (string $stage): string => self::STAGES[$stage] ?? $stage)
            ->implode(' / ');

        throw ValidationException::withMessages([
            'current_stage' => "Tahap pendaftaran sudah berubah. Proses ini hanya dapat dilakukan pada tahap {$expectedLabels}. Tahap saat ini: {$this->stageLabel()}.",
        ]);
    }

    public function transitionTo(string $targetStage, array $attributes = []): void
    {
        $this->assertOperational();
        $sourceStage = (string) $this->current_stage;

        if ($targetStage !== $sourceStage
            && $targetStage !== 'completed'
            && $this->shouldCompleteAfter($sourceStage)) {
            $targetStage = 'completed';
        }

        if (! $this->canTransitionTo($targetStage)) {
            $sourceLabel = self::STAGES[$sourceStage] ?? $sourceStage;
            $targetLabel = self::STAGES[$targetStage] ?? $targetStage;

            throw ValidationException::withMessages([
                'current_stage' => "Perpindahan tahap {$sourceLabel} → {$targetLabel} tidak diizinkan.",
            ]);
        }

        DB::transaction(function () use ($sourceStage, $targetStage, $attributes): void {
            $lockedRegistration = static::query()
                ->whereKey($this->getKey())
                ->where('current_stage', $sourceStage)
                ->where('lifecycle_status', 'active')
                ->lockForUpdate()
                ->first();

            if (! $lockedRegistration) {
                $this->refresh();

                throw ValidationException::withMessages([
                    'current_stage' => 'Tahap atau lifecycle pendaftaran berubah oleh proses lain. Muat ulang data sebelum melanjutkan.',
                ]);
            }

            $oldValues = ['current_stage' => $sourceStage];
            foreach (array_keys($attributes) as $key) {
                $oldValues[$key] = $lockedRegistration->getRawOriginal($key);
            }

            static::query()
                ->whereKey($lockedRegistration->getKey())
                ->update(array_merge($attributes, ['current_stage' => $targetStage]));

            $this->refresh();

            $newValues = ['current_stage' => $targetStage];
            foreach (array_keys($attributes) as $key) {
                $newValues[$key] = $this->getRawOriginal($key);
            }

            app(AuditTrail::class)->record(
                'registration.stage_transition',
                $this,
                oldValues: $oldValues,
                newValues: $newValues,
                metadata: ['from_stage' => $sourceStage, 'to_stage' => $targetStage],
                description: (self::STAGES[$sourceStage] ?? $sourceStage).' → '.(self::STAGES[$targetStage] ?? $targetStage),
            );
        }, 5);
    }
}
