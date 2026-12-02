<?php

namespace App\Services;

use App\Models\Registration;
use App\Models\ReRegistrationItem;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ReRegistrationService
{
    public function initialize(Registration $registration): void
    {
        DB::transaction(function () use ($registration): void {
            $lockedRegistration = Registration::query()->lockForUpdate()->findOrFail($registration->id);
            $existing = $lockedRegistration->reRegistrationItems()->lockForUpdate()->get()->keyBy('requirement_key');
            $requirements = app(ReRegistrationConfiguration::class)->normalize($lockedRegistration->reRegistrationRequirements());
            $sourceConfigurationId = $lockedRegistration->re_registration_configuration_id ?? $lockedRegistration->unit_configuration_id;

            if ($lockedRegistration->re_registration_snapshot === null && $existing->isEmpty() && ! $lockedRegistration->post_announcement_enabled_override) {
                $current = app(UnitConfigurationService::class)->current((int) $lockedRegistration->unit_id);
                $currentRequirements = array_values(array_filter(
                    app(ReRegistrationConfiguration::class)->normalize($current?->re_registration_requirements ?? []),
                    fn (array $definition): bool => (bool) ($definition['active'] ?? true),
                ));
                $usesBuilder = collect($currentRequirements)->contains(fn (array $definition): bool => ($definition['schema_version'] ?? 1) >= 2);

                if ($current?->post_announcement_enabled && $usesBuilder) {
                    $requirements = $currentRequirements;
                    $sourceConfigurationId = $current->id;
                }
            }

            foreach ($requirements as $position => &$requirement) {
                $item = $existing->get($requirement['key']);

                if ($item) {
                    $requirement = $item->definition ?? array_replace($requirement, [
                        'label' => $item->label,
                        'type' => $item->type,
                        'required' => $item->is_required,
                    ]);

                    if ($item->definition === null) {
                        $item->update(['definition' => $requirement, 'sort_order' => $position]);
                    }

                    continue;
                }

                $placeholder = $requirement['type'] === 'placeholder';
                ReRegistrationItem::create([
                    'registration_id' => $lockedRegistration->id,
                    'requirement_key' => $requirement['key'],
                    'label' => $requirement['label'],
                    'type' => $requirement['type'],
                    'is_required' => (bool) ($requirement['required'] ?? false),
                    'definition' => $requirement,
                    'sort_order' => $position,
                    'status' => $placeholder ? 'verified' : 'pending',
                    'verified_at' => $placeholder ? now() : null,
                ]);
            }
            unset($requirement);

            if ($lockedRegistration->re_registration_snapshot === null) {
                $lockedRegistration->update([
                    're_registration_configuration_id' => $sourceConfigurationId,
                    're_registration_snapshot' => $requirements,
                ]);
            }
        }, 5);

        $registration->refresh();
    }

    /** @param array<string, mixed> $data */
    public function saveDraft(Registration $registration, User $applicant, array $data, ?int $expectedRevision = null): void
    {
        $this->saveAnswers($registration, $applicant, $data, false, $expectedRevision);
    }

    /** @param array<string, mixed> $data */
    public function submit(Registration $registration, User $applicant, array $data, ?int $expectedRevision = null): void
    {
        $this->saveAnswers($registration, $applicant, $data, true, $expectedRevision);
    }

    /** @param array<string, mixed> $data */
    private function saveAnswers(Registration $registration, User $applicant, array $data, bool $submit, ?int $expectedRevision): void
    {
        $submitted = false;
        $completed = false;

        DB::transaction(function () use ($registration, $applicant, $data, $submit, $expectedRevision, &$submitted, &$completed): void {
            $lockedRegistration = Registration::query()->lockForUpdate()->findOrFail($registration->id);
            abort_unless($applicant->is_active && $applicant->isUser() && (int) $lockedRegistration->user_id === (int) $applicant->id, 403);
            $lockedRegistration->assertCurrentStage('re_registration');
            if ($expectedRevision !== null && (int) $lockedRegistration->re_registration_revision !== $expectedRevision) {
                throw ValidationException::withMessages([
                    'draft' => 'Daftar ulang telah berubah di tab/perangkat lain atau diperiksa petugas. Muat ulang halaman sebelum menyimpan.',
                ]);
            }
            $this->initialize($lockedRegistration);

            $items = $lockedRegistration->reRegistrationItems()->lockForUpdate()->get();
            $items->each(fn (ReRegistrationItem $item) => $item->setRelation('registration', $lockedRegistration));
            $editableDocumentIds = $items->reject(fn (ReRegistrationItem $item): bool => $item->isAnswerLocked())
                ->pluck('id')->all();
            $answers = $this->validatedAnswers($items, $data, $submit);
            $changedKeys = [];

            foreach ($items as $item) {
                if (! array_key_exists($item->requirement_key, $answers)) {
                    continue;
                }

                $answer = $answers[$item->requirement_key];
                $definition = $item->definitionData();
                $uploads = $this->acceptsUpload($definition);
                $answerValue = $answer['value'] === null && $answer['detail'] === null
                    ? null
                    : ['value' => $answer['value'], 'detail' => $answer['detail']];
                $attributes = $uploads
                    ? ['file_path' => $answer['value'], 'value' => null]
                    : ['value' => $answerValue];

                if ($uploads && filled($answer['value'])) {
                    $attributes['original_name'] = basename($answer['value']);
                    $attributes['mime_type'] = $answer['mime_type'];
                } elseif ($uploads) {
                    $attributes['original_name'] = null;
                    $attributes['mime_type'] = null;
                }

                $item->fill($attributes);
                $answerChanged = $item->isDirty();

                if ($submit) {
                    $hasValue = $item->hasAnswer();
                    if (! $hasValue && ! $item->is_required) {
                        if ($answerChanged) {
                            $item->fill(['status' => 'draft', 'drafted_at' => now()])->save();
                            $changedKeys[] = $item->requirement_key;
                        }

                        continue;
                    }

                    $automatic = ($definition['verification_mode'] ?? 'manual') === 'automatic'
                        && ! in_array($item->type, ['file', 'document', 'payment'], true);
                    $item->fill([
                        'status' => $automatic ? 'verified' : 'submitted',
                        'submitted_at' => now(),
                        'verified_by' => null,
                        'verified_at' => $automatic ? now() : null,
                        'rejection_reason' => null,
                    ]);
                    $submitted = true;
                } elseif ($answerChanged) {
                    $item->fill(['status' => 'draft', 'drafted_at' => now()]);
                }

                if ($item->isDirty()) {
                    $item->save();
                    $changedKeys[] = $item->requirement_key;
                }
            }

            if ($changedKeys !== []) {
                $this->invalidateEditableDocuments($items, $changedKeys, $editableDocumentIds);
            }

            $documents = app(ReRegistrationDocumentService::class);
            foreach ($items as $item) {
                if (in_array($item->id, $editableDocumentIds, true)) {
                    $documents->syncUploadedSource($item, $submit);
                }
            }

            if ($changedKeys !== [] || $submit) {
                $lockedRegistration->increment('re_registration_revision');
            }

            if (! $submit) {
                return;
            }

            if (! $lockedRegistration->re_registration_submitted_at) {
                $lockedRegistration->update(['re_registration_submitted_at' => now()]);
                $submitted = true;
            }

            foreach ($items as $item) {
                if (($item->definitionData()['template_mode'] ?? 'none') === 'dynamic'
                    && in_array($item->status, ['submitted', 'verified'], true)) {
                    app(ReRegistrationDocumentService::class)->freeze($item);
                }
            }

            if ($submitted) {
                app(AuditTrail::class)->record('reregistration.submitted', $lockedRegistration, actor: $applicant,
                    metadata: ['requirement_keys' => $changedKeys], description: 'Formulir daftar ulang dikirim untuk verifikasi');
            }

            if ($lockedRegistration->reRegistrationComplete()) {
                $lockedRegistration->transitionTo('enrollment', ['re_registration_completed_at' => now()]);
                app(AuditTrail::class)->record('reregistration.completed', $lockedRegistration, actor: $applicant,
                    description: 'Daftar ulang lengkap setelah validasi otomatis atas isian');
                $completed = true;
            }
        }, 5);

        $registration->refresh();
        if ($completed) {
            app(SpmbNotificationService::class)->reRegistrationCompleted($registration->load('user'));
        } elseif ($submitted) {
            app(SpmbNotificationService::class)->workflowEvent($registration, 'reregistration.submitted',
                'Daftar ulang dikirim', 'Persyaratan daftar ulang telah dikirim untuk diverifikasi.', false, true);
        }
    }

    /**
     * @param  Collection<int, ReRegistrationItem>  $items
     * @param  array<string, mixed>  $data
     * @return array<string, array{value: mixed, detail: ?string, mime_type: ?string}>
     */
    private function validatedAnswers(Collection $items, array $data, bool $submit): array
    {
        Validator::make(['data' => $data], ['data._details' => ['nullable', 'array', 'max:100']])->validate();
        $values = [];
        $rules = [];
        $attributes = [];
        $editable = [];

        foreach ($items as $item) {
            if ($item->isAnswerLocked() || $item->type === 'placeholder') {
                continue;
            }

            $key = $item->requirement_key;
            if (! $submit && ! array_key_exists($key, $data) && ! array_key_exists($key, $data['_details'] ?? [])) {
                continue;
            }

            $definition = $item->definitionData();
            $uploads = $this->acceptsUpload($definition);
            $value = array_key_exists($key, $data)
                ? $data[$key]
                : ($uploads ? $item->file_path : ($item->value['value'] ?? null));
            $value = $value === '' ? null : $value;
            $values[$key] = $value;
            $required = $submit && $item->is_required;
            $fieldRules = [$required ? 'required' : 'nullable'];

            if ($uploads) {
                $fieldRules = [...$fieldRules, 'string', 'max:255'];
            } elseif ($item->type === 'checklist' || in_array($item->type, ['document', 'file'], true)) {
                $fieldRules = [...$fieldRules, 'boolean'];
                if ($required) {
                    $fieldRules[] = 'accepted';
                }
            } else {
                $fieldRules = [...$fieldRules, ...match ($item->type) {
                    'boolean' => ['boolean'],
                    'number' => ['numeric', 'between:-999999999999999,999999999999999'],
                    'date' => ['date_format:Y-m-d'],
                    'select' => ['string', Rule::in($definition['options'] ?? [])],
                    'multiselect' => ['array', 'max:100'],
                    'text' => ['string', 'max:1000'],
                    'payment', 'information' => ['string', 'max:2000'],
                    default => ['string', 'max:5000'],
                }];
            }

            $rules['data.'.$key] = $fieldRules;
            $attributes['data.'.$key] = $item->label;
            if ($item->type === 'multiselect') {
                $rules['data.'.$key.'.*'] = ['required', 'string', 'distinct', Rule::in($definition['options'] ?? [])];
            }

            $branch = match (true) {
                in_array($value, [true, 1, '1'], true) => 'yes',
                in_array($value, [false, 0, '0'], true) => 'no',
                default => null,
            };
            $detailEnabled = $item->type === 'boolean' && $branch !== null
                && ($definition['boolean_'.$branch.'_detail_enabled'] ?? false);
            if ($detailEnabled) {
                $previousValue = $item->value['value'] ?? null;
                $previousBranch = match (true) {
                    in_array($previousValue, [true, 1, '1'], true) => 'yes',
                    in_array($previousValue, [false, 0, '0'], true) => 'no',
                    default => null,
                };
                $answerChanged = $branch !== $previousBranch;
                $values['_details'][$key] = array_key_exists($key, $data['_details'] ?? [])
                    ? $data['_details'][$key]
                    : ($answerChanged ? null : ($item->value['detail'] ?? null));
                $rules['data._details.'.$key] = [
                    $submit && ($definition['boolean_'.$branch.'_detail_required'] ?? false) ? 'required' : 'nullable',
                    'string', 'max:5000',
                ];
                $attributes['data._details.'.$key] = $definition['boolean_'.$branch.'_detail_label'] ?? 'Keterangan '.$item->label;
            }
            $editable[$key] = $item;
        }

        $validated = Validator::make(['data' => $values], $rules, [], $attributes)->validate()['data'] ?? [];
        $answers = [];
        foreach ($editable as $key => $item) {
            $definition = $item->definitionData();
            $value = $validated[$key] ?? null;
            $mimeType = null;
            if ($this->acceptsUpload($definition) && filled($value)) {
                if (! str_starts_with($value, 're-registration/'.$item->registration_id.'/')) {
                    throw ValidationException::withMessages(['data.'.$key => 'Berkas daftar ulang tidak valid untuk pendaftaran ini.']);
                }

                try {
                    $mimeType = app(ApplicantUploadSecurity::class)->inspect($value, $definition['formats'])['mime_type'];
                } catch (ValidationException $exception) {
                    throw ValidationException::withMessages(['data.'.$key => collect($exception->errors())->flatten()->first()]);
                }
            }

            if ($value !== null && ($item->type === 'boolean' || $item->type === 'checklist'
                || (in_array($item->type, ['document', 'file'], true) && ! $this->acceptsUpload($definition)))) {
                $value = in_array($value, [true, 1, '1'], true);
            }

            $answers[$key] = ['value' => $value, 'detail' => $validated['_details'][$key] ?? null, 'mime_type' => $mimeType];
        }

        return $answers;
    }

    /** @param array<string, mixed> $definition */
    private function acceptsUpload(array $definition): bool
    {
        return in_array($definition['type'], ['document', 'file'], true)
            && ($definition['upload_mode'] ?? 'required') !== 'none';
    }

    /**
     * @param  Collection<int, ReRegistrationItem>  $items
     * @param  list<string>  $changedKeys
     * @param  list<int>  $editableDocumentIds
     */
    private function invalidateEditableDocuments(Collection $items, array $changedKeys, array $editableDocumentIds): void
    {
        foreach ($items as $item) {
            if (! $item->generated_path || ! in_array($item->id, $editableDocumentIds, true)) {
                continue;
            }

            $content = (string) ($item->definitionData()['template_content'] ?? '');
            $dependsOnChanges = in_array($item->requirement_key, $changedKeys, true);
            foreach ($changedKeys as $key) {
                $dependsOnChanges = $dependsOnChanges || (bool) preg_match('/\{\{\s*rereg(?:_detail)?\.'.preg_quote($key, '/').'\s*\}\}/', $content);
            }

            if ($dependsOnChanges) {
                $item->update(['generated_path' => null, 'generated_sha256' => null, 'generated_at' => null]);
            }
        }
    }

    public function verify(ReRegistrationItem $item, User $staff, bool $approved, ?string $reason = null, bool $comparedUpload = false, ?string $reviewSourceSha256 = null, ?string $reviewFileSha256 = null): void
    {
        if (! $approved && blank($reason)) {
            throw ValidationException::withMessages(['reason' => 'Alasan penolakan wajib diisi.']);
        }

        $reviewed = null;

        $completed = DB::transaction(function () use ($item, $staff, $approved, $reason, $comparedUpload, $reviewSourceSha256, $reviewFileSha256, &$reviewed): ?Registration {
            $registration = Registration::query()->lockForUpdate()->findOrFail($item->registration_id);
            $lockedItem = $registration->reRegistrationItems()->whereKey($item->id)->lockForUpdate()->firstOrFail();
            $this->authorizeStaff($staff, $registration, 'update_reregistrationitem');
            $registration->assertCurrentStage('re_registration');
            $definition = $lockedItem->definitionData();
            if ($registration->usesNewReRegistrationForm() && ($lockedItem->status !== 'submitted' || ! $lockedItem->submitted_at)) {
                throw ValidationException::withMessages(['re_registration' => 'Persyaratan harus dikirim pendaftar sebelum diverifikasi.']);
            }

            if ($lockedItem->status === 'verified') {
                throw ValidationException::withMessages(['re_registration' => 'Persyaratan ini sudah diverifikasi.']);
            }

            if ($approved && ($definition['template_mode'] ?? 'none') === 'dynamic') {
                $documents = app(ReRegistrationDocumentService::class);
                $documents->assertReadyForApproval($lockedItem);
                if ($documents->requiresUploadBinding($lockedItem) && $lockedItem->file_path) {
                    if (! $comparedUpload
                        || ! hash_equals((string) $lockedItem->generated_sha256, (string) $reviewSourceSha256)
                        || ! hash_equals((string) $lockedItem->uploaded_file_sha256, (string) $reviewFileSha256)) {
                        throw ValidationException::withMessages([
                            'compared_upload' => 'Buka dan bandingkan PDF sumber dengan unggahan terbaru, lalu konfirmasi pemeriksaan.',
                        ]);
                    }
                    app(AuditTrail::class)->record('reregistration.upload_compared', $lockedItem, actor: $staff,
                        metadata: ['source_sha256' => $reviewSourceSha256, 'uploaded_file_sha256' => $reviewFileSha256],
                        description: 'Petugas mengonfirmasi pemeriksaan kesesuaian isi unggahan terhadap PDF sumber');
                }
            }

            $lockedItem->update([
                'status' => $approved ? 'verified' : 'rejected',
                'verified_by' => $staff->id,
                'verified_at' => now(),
                'rejection_reason' => $approved ? null : trim((string) $reason),
            ]);

            $registration->increment('re_registration_revision');
            $reviewed = $lockedItem->fresh(['registration.user']);

            if (! $registration->reRegistrationComplete()) {
                return null;
            }

            $registration->transitionTo('enrollment', ['re_registration_completed_at' => now()]);
            app(AuditTrail::class)->record('reregistration.completed', $registration, actor: $staff, description: 'Seluruh persyaratan daftar ulang telah diverifikasi');

            return $registration->fresh('user');
        }, 5);

        if ($reviewed && (! $completed || ! $approved)) {
            app(SpmbNotificationService::class)->reRegistrationItemReviewed(
                $reviewed,
                $approved,
                $approved ? null : trim((string) $reason),
            );
        }

        if ($completed) {
            app(SpmbNotificationService::class)->reRegistrationCompleted($completed);
        }
    }

    public function enroll(Registration $registration, User $staff): void
    {
        DB::transaction(function () use ($registration, $staff): void {
            $lockedRegistration = Registration::query()->lockForUpdate()->findOrFail($registration->id);
            $this->authorizeStaff($staff, $lockedRegistration, 'enroll_registration');
            $lockedRegistration->assertCurrentStage('enrollment');
            if (! $lockedRegistration->reRegistrationComplete()) {
                throw ValidationException::withMessages(['re_registration' => 'Daftar ulang belum lengkap dan terverifikasi.']);
            }

            $lockedRegistration->transitionTo('completed', [
                'status' => 'enrolled',
                'enrolled_at' => now(),
                'enrolled_by' => $staff->id,
            ]);
            app(AuditTrail::class)->record('enrollment.completed', $lockedRegistration, actor: $staff, description: 'Pendaftar resmi dienroll');
        }, 5);

        app(SpmbNotificationService::class)->enrollmentCompleted($registration->fresh('user'));
    }

    private function authorizeStaff(User $staff, Registration $registration, string $permission): void
    {
        abort_unless($staff->is_active && ($staff->isAdmin()
            || ($staff->isTU() && (int) $staff->unit_id === (int) $registration->unit_id && $staff->can($permission))), 403);
        abort_unless(app(CertificationAccessService::class)->allowsResourceMutation($staff, 'reregistrationitem', 'update'), 403);
    }
}
