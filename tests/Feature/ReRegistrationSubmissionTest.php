<?php

namespace Tests\Feature;

use App\Models\Registration;
use App\Models\RegistrationOpening;
use App\Models\ReRegistrationItem;
use App\Models\Unit;
use App\Models\UnitConfiguration;
use App\Models\User;
use App\Services\ApplicantFileStorage;
use App\Services\ReRegistrationDocumentService;
use App\Services\ReRegistrationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class ReRegistrationSubmissionTest extends TestCase
{
    use RefreshDatabase;

    public function test_initialization_preserves_legacy_answers_and_pins_the_form_before_later_publications(): void
    {
        [$registration] = $this->fixture([
            ['key' => 'notes', 'label' => 'Catatan lama', 'type' => 'information', 'required' => true],
        ]);
        $registration->update(['custom_answers' => ['original' => 'Jawaban registrasi awal']]);
        $item = ReRegistrationItem::create([
            'registration_id' => $registration->id, 'requirement_key' => 'notes', 'type' => 'information',
            'label' => 'Catatan lama', 'is_required' => true, 'status' => 'verified', 'value' => ['value' => 'Jawaban lama'],
        ]);
        $service = app(ReRegistrationService::class);

        $service->initialize($registration);
        $this->publishNextVersion($registration, [
            ['key' => 'new_field', 'label' => 'Field baru', 'type' => 'text', 'required' => true],
        ]);
        $service->initialize($registration);

        $this->assertSame(['value' => 'Jawaban lama'], $item->fresh()->value);
        $this->assertSame('verified', $item->fresh()->status);
        $this->assertSame('information', $item->fresh()->type);
        $this->assertSame(['notes'], array_column($registration->reRegistrationRequirements(), 'key'));
        $this->assertSame(['original' => 'Jawaban registrasi awal'], $registration->custom_answers);
        $this->assertSame(1, $registration->configuration->version);
        $this->assertSame(1, $registration->reRegistrationItems()->count());
    }

    public function test_partial_drafts_preserve_omitted_uploads_and_failed_submit_rolls_back_all_answers(): void
    {
        Storage::fake(ApplicantFileStorage::PRIVATE_DISK);
        [$registration, $owner] = $this->fixture([
            ['key' => 'contact', 'label' => 'Kontak', 'type' => 'text', 'required' => true],
            ['key' => 'signed', 'label' => 'Surat', 'type' => 'file', 'required' => true],
        ]);
        $path = 're-registration/'.$registration->id.'/signed.pdf';
        Storage::disk(ApplicantFileStorage::PRIVATE_DISK)->put($path, "%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF");
        $service = app(ReRegistrationService::class);
        $service->saveDraft($registration, $owner, ['signed' => $path]);
        $service->saveDraft($registration, $owner, ['contact' => 'Kontak tersimpan']);

        try {
            $service->submit($registration, $owner, ['contact' => 'Jangan disimpan', 'signed' => 're-registration/999/other.pdf']);
            $this->fail('Cross-registration file was accepted.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('data.signed', $exception->errors());
        }

        $items = $registration->reRegistrationItems()->get()->keyBy('requirement_key');
        $this->assertSame($path, $items['signed']->file_path);
        $this->assertSame('Kontak tersimpan', $items['contact']->value['value']);
        $this->assertSame('draft', $items['signed']->status);
        $this->assertNull($registration->fresh()->re_registration_submitted_at);
        $this->assertSame('re_registration', $registration->current_stage);
        $this->assertDatabaseMissing('audit_logs', ['event' => 'reregistration.submitted', 'registration_id' => $registration->id]);
    }

    public function test_unstarted_form_uses_published_builder_without_changing_the_original_registration_version(): void
    {
        [$registration] = $this->fixture([]);
        $originalConfigurationId = $registration->unit_configuration_id;
        $this->publishNextVersion($registration, [
            ['key' => 'uniform', 'label' => 'Ukuran seragam', 'type' => 'select', 'options' => ['S', 'M'], 'required' => true],
        ]);

        app(ReRegistrationService::class)->initialize($registration);

        $this->assertSame($originalConfigurationId, $registration->unit_configuration_id);
        $this->assertSame(2, $registration->reRegistrationConfiguration->version);
        $this->assertSame(['uniform'], array_column($registration->reRegistrationRequirements(), 'key'));
        $this->assertFalse($registration->reRegistrationComplete());
    }

    public function test_automatic_fields_preserve_false_zero_and_multiple_choices_before_progressing_to_enrollment(): void
    {
        [$registration, $owner] = $this->fixture([
            ['key' => 'aid', 'label' => 'Bantuan', 'type' => 'boolean', 'required' => true, 'verification_mode' => 'automatic'],
            ['key' => 'siblings', 'label' => 'Saudara', 'type' => 'number', 'required' => true, 'verification_mode' => 'automatic'],
            ['key' => 'clubs', 'label' => 'Klub', 'type' => 'multiselect', 'required' => true, 'verification_mode' => 'automatic', 'options' => ['Musik', 'Seni']],
        ]);

        app(ReRegistrationService::class)->submit($registration, $owner, ['aid' => false, 'siblings' => 0, 'clubs' => ['Musik', 'Seni'], 'verified_by' => 999]);

        $items = $registration->reRegistrationItems()->get()->keyBy('requirement_key');
        $this->assertSame(false, $items['aid']->value['value']);
        $this->assertSame(0, $items['siblings']->value['value']);
        $this->assertSame(['Musik', 'Seni'], $items['clubs']->value['value']);
        $this->assertSame(['verified'], $items->pluck('status')->unique()->values()->all());
        $this->assertNull($items['aid']->verified_by);
        $this->assertSame('enrollment', $registration->current_stage);
        $this->assertNotNull($registration->re_registration_submitted_at);
    }

    public function test_inactive_builder_fields_do_not_migrate_an_existing_legacy_form(): void
    {
        [$registration] = $this->fixture([
            ['key' => 'legacy_consent', 'label' => 'Konfirmasi lama', 'type' => 'checklist', 'required' => true],
        ]);
        $this->publishNextVersion($registration, [
            ['key' => 'replacement', 'label' => 'Konfirmasi lain', 'type' => 'checklist', 'required' => true],
            ['key' => 'inactive_builder', 'label' => 'Belum diaktifkan', 'type' => 'text', 'active' => false],
        ]);

        app(ReRegistrationService::class)->initialize($registration);

        $this->assertSame(1, $registration->reRegistrationConfiguration->version);
        $this->assertSame(['legacy_consent'], array_column($registration->reRegistrationRequirements(), 'key'));
        $this->assertFalse($registration->usesNewReRegistrationForm());
    }

    public function test_optional_supplied_document_waits_for_staff_review_and_blank_optional_fields_are_sealed(): void
    {
        Storage::fake(ApplicantFileStorage::PRIVATE_DISK);
        [$registration, $owner, $staff] = $this->fixture([
            ['key' => 'extra', 'label' => 'Lampiran tambahan', 'type' => 'file', 'required' => false],
            ['key' => 'note', 'label' => 'Catatan opsional', 'type' => 'text', 'required' => false],
        ]);
        $path = 're-registration/'.$registration->id.'/extra.pdf';
        Storage::disk(ApplicantFileStorage::PRIVATE_DISK)->put($path, "%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF");
        $service = app(ReRegistrationService::class);

        $service->submit($registration, $owner, ['extra' => $path]);
        $service->saveDraft($registration, $owner, ['note' => 'Tidak boleh berubah setelah kirim']);

        $this->assertSame('re_registration', $registration->current_stage);
        $this->assertNull($registration->reRegistrationItems()->where('requirement_key', 'note')->firstOrFail()->value);
        $item = $registration->reRegistrationItems()->where('requirement_key', 'extra')->firstOrFail();
        $this->assertSame('submitted', $item->status);
        $service->verify($item, $staff, true);
        $this->assertSame('enrollment', $registration->fresh()->current_stage);
    }

    public function test_optional_only_new_form_requires_submission_but_an_unchecked_confirmation_does_not_require_review(): void
    {
        [$registration, $owner] = $this->fixture([
            ['key' => 'optional_consent', 'label' => 'Konfirmasi opsional', 'type' => 'checklist', 'schema_version' => 2, 'required' => false],
        ]);
        $service = app(ReRegistrationService::class);
        $service->initialize($registration);
        $this->assertFalse($registration->reRegistrationComplete());

        $service->submit($registration, $owner, ['optional_consent' => false]);

        $this->assertSame('enrollment', $registration->current_stage);
        $this->assertNotSame('submitted', $registration->reRegistrationItems()->firstOrFail()->status);
    }

    public function test_new_form_cannot_be_verified_before_submission_and_other_applicants_cannot_save_it(): void
    {
        [$registration, , $staff] = $this->fixture([
            ['key' => 'name', 'label' => 'Nama', 'type' => 'text', 'required' => true],
        ]);
        $service = app(ReRegistrationService::class);
        $service->initialize($registration);
        $item = $registration->reRegistrationItems()->firstOrFail();

        try {
            $service->verify($item, $staff, true);
            $this->fail('Pending requirement was verified.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('re_registration', $exception->errors());
        }

        $other = $this->user('pendaftar');
        try {
            $service->saveDraft($registration, $other, ['name' => 'Unauthorized']);
            $this->fail('Other applicant modified the form.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }

        $this->assertNull($item->fresh()->value);
        $this->assertSame('pending', $item->fresh()->status);
    }

    public function test_legacy_submitted_answers_remain_editable_until_verified(): void
    {
        [$registration, $owner, $staff] = $this->fixture([
            ['key' => 'notes', 'label' => 'Catatan', 'type' => 'information', 'required' => true],
        ]);
        $service = app(ReRegistrationService::class);
        $service->submit($registration, $owner, ['notes' => 'Jawaban pertama']);
        $service->submit($registration, $owner, ['notes' => 'Jawaban diperbarui']);

        $item = $registration->reRegistrationItems()->firstOrFail();
        $this->assertSame('Jawaban diperbarui', $item->value['value']);
        $this->assertFalse($registration->usesNewReRegistrationForm());
        $service->verify($item, $staff, true);
        $this->assertSame('enrollment', $registration->fresh()->current_stage);
    }

    public function test_applicant_cannot_verify_their_own_submission(): void
    {
        [$registration, $owner] = $this->fixture([
            ['key' => 'notes', 'label' => 'Catatan', 'type' => 'text', 'required' => true],
        ]);
        $service = app(ReRegistrationService::class);
        $service->submit($registration, $owner, ['notes' => 'Perlu diperiksa']);
        $item = $registration->reRegistrationItems()->firstOrFail();

        try {
            $service->verify($item, $owner, true);
            $this->fail('Applicant verified their own answer.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }

        $this->assertSame('submitted', $item->fresh()->status);
        $this->assertNull($item->fresh()->verified_by);
        $this->assertSame('re_registration', $registration->fresh()->current_stage);
    }

    public function test_rejected_dynamic_document_is_regenerated_when_corrected_answers_are_resubmitted(): void
    {
        Storage::fake(ApplicantFileStorage::PRIVATE_DISK);
        [$registration, $owner, $staff] = $this->fixture([
            ['key' => 'guardian', 'label' => 'Wali', 'type' => 'text', 'required' => true],
            ['key' => 'agreement', 'label' => 'Surat', 'type' => 'file', 'required' => true,
                'template_mode' => 'dynamic', 'template_content' => '<p>Wali: {{ rereg.guardian }}</p>', 'upload_mode' => 'none'],
        ]);
        $service = app(ReRegistrationService::class);
        $service->submit($registration, $owner, ['guardian' => 'Nama awal', 'agreement' => true]);
        $items = $registration->reRegistrationItems()->get()->keyBy('requirement_key');
        $oldHash = $items['agreement']->generated_sha256;
        $service->verify($items['agreement'], $staff, false, 'Perbaiki surat setelah memperbaiki nama wali.');
        $service->verify($items['guardian'], $staff, false, 'Nama wali perlu diperbaiki.');

        $service->saveDraft($registration, $owner, ['guardian' => 'Nama koreksi']);
        $service->submit($registration, $owner, ['agreement' => true]);

        $document = $items['agreement']->fresh();
        $this->assertNotSame($oldHash, $document->generated_sha256);
        $this->assertStringContainsString('(koreksi)', app(ReRegistrationDocumentService::class)->contents($document));
        $this->assertSame('submitted', $document->status);
        $service->verify($items['guardian']->fresh(), $staff, true);
        $service->verify($document, $staff, true);
        $this->assertSame('enrollment', $registration->fresh()->current_stage);
    }

    public function test_changing_boolean_branch_discards_stale_details_and_required_details_fail_atomically(): void
    {
        [$registration, $owner] = $this->fixture([
            ['key' => 'aid', 'label' => 'Bantuan', 'type' => 'boolean', 'required' => true,
                'boolean_yes_detail_enabled' => true, 'boolean_yes_detail_required' => true,
                'boolean_no_detail_enabled' => true, 'boolean_no_detail_required' => true],
        ]);
        $service = app(ReRegistrationService::class);
        $service->saveDraft($registration, $owner, ['aid' => true, '_details' => ['aid' => 'Alasan ya']]);

        try {
            $service->submit($registration, $owner, ['aid' => false]);
            $this->fail('The detail from a different branch was reused.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('data._details.aid', $exception->errors());
        }

        $item = $registration->reRegistrationItems()->firstOrFail();
        $this->assertTrue($item->value['value']);
        $this->assertSame('Alasan ya', $item->value['detail']);
        $this->assertNull($registration->fresh()->re_registration_submitted_at);
    }

    public function test_unchanged_no_answer_preserves_its_draft_detail_when_the_form_sends_string_zero(): void
    {
        [$registration, $owner] = $this->fixture([
            ['key' => 'aid', 'label' => 'Bantuan', 'type' => 'boolean', 'required' => true,
                'boolean_no_detail_enabled' => true, 'boolean_no_detail_required' => true],
        ]);
        $service = app(ReRegistrationService::class);
        $service->saveDraft($registration, $owner, ['aid' => false, '_details' => ['aid' => 'Keterangan tersimpan']]);

        $service->submit($registration, $owner, ['aid' => '0']);

        $item = $registration->reRegistrationItems()->firstOrFail();
        $this->assertFalse($item->value['value']);
        $this->assertSame('Keterangan tersimpan', $item->value['detail']);
        $this->assertSame('submitted', $item->status);
    }

    public function test_dynamic_upload_requires_current_download_and_new_file_after_source_change(): void
    {
        Storage::fake(ApplicantFileStorage::PRIVATE_DISK);
        [$registration, $owner, $staff] = $this->fixture([
            ['key' => 'guardian', 'label' => 'Wali', 'type' => 'text', 'required' => true, 'verification_mode' => 'automatic'],
            ['key' => 'signed', 'label' => 'Surat', 'type' => 'file', 'required' => true,
                'template_mode' => 'dynamic', 'template_content' => '<p>Wali: {{ rereg.guardian }}</p>', 'upload_mode' => 'required'],
        ]);
        $service = app(ReRegistrationService::class);
        $documents = app(ReRegistrationDocumentService::class);
        $disk = Storage::disk(ApplicantFileStorage::PRIVATE_DISK);
        $service->saveDraft($registration, $owner, ['guardian' => 'Nama awal']);
        $item = $registration->reRegistrationItems()->where('requirement_key', 'signed')->firstOrFail();
        $original = $documents->downloadForApplicant($item, $owner);
        $path = 're-registration/'.$registration->id.'/signed-original.pdf';
        $disk->put($path, $original);
        $service->saveDraft($registration, $owner, ['signed' => $path]);
        $this->assertSame(hash('sha256', $original), $item->fresh()->uploaded_source_sha256);

        $service->saveDraft($registration, $owner, ['guardian' => 'Nama koreksi']);
        $this->assertNull($item->fresh()->uploaded_source_sha256);
        $newSource = $documents->downloadForApplicant($item->fresh(), $owner);
        $this->assertNotSame(hash('sha256', $original), hash('sha256', $newSource));

        $oldCopy = 're-registration/'.$registration->id.'/renamed.pdf';
        $disk->put($oldCopy, $original);
        try {
            $service->submit($registration, $owner, ['signed' => $oldCopy]);
            $this->fail('Stale upload accepted');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('data.signed', $exception->errors());
        }

        $path = 're-registration/'.$registration->id.'/signed-current.pdf';
        $disk->put($path, $newSource);
        $service->saveDraft($registration, $owner, ['signed' => $path]);
        try {
            $service->submit($registration, $owner, ['signed' => $oldCopy]);
            $this->fail('Older upload accepted after an intervening valid upload');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('data.signed', $exception->errors());
        }
        $service->submit($registration, $owner, ['signed' => $path]);
        $item->refresh();
        $this->assertSame(hash('sha256', $newSource), $item->generated_sha256);
        $this->assertSame($item->generated_sha256, $item->uploaded_source_sha256);
        try {
            $service->verify($item, $staff, true);
            $this->fail('Comparison was not required');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('compared_upload', $exception->errors());
        }
        $service->verify($item, $staff, true, null, true, $item->generated_sha256, $item->uploaded_file_sha256);
        $this->assertSame('enrollment', $registration->fresh()->current_stage);
    }

    public function test_explicit_post_announcement_activation_preserves_original_configuration_and_skips_completed(): void
    {
        [$registration, , $staff] = $this->fixture([]);
        $registration->configuration->update(['post_announcement_enabled' => false]);
        $registration->update(['current_stage' => 'selection', 'status' => 'verified', 'custom_answers' => ['old' => 'value']]);
        $original = $registration->unit_configuration_id;
        $this->publishNextVersion($registration, [
            ['key' => 'notes', 'label' => 'Catatan', 'type' => 'text', 'required' => true],
        ]);
        $completed = $registration->replicate(['uuid', 'registration_number']);
        $completed->nik = '3273010101010002';
        $completed->current_stage = 'completed';
        $completed->save();
        $this->assertFalse($registration->fresh()->postAnnouncementEnabled());

        $result = app(\App\Services\UnitConfigurationService::class)
            ->enablePostAnnouncementForEligibleRegistrations($registration->unit, $staff);
        $this->assertSame(1, $result['updated']);
        $registration->refresh();
        $this->assertTrue($registration->postAnnouncementEnabled());
        $this->assertSame($original, $registration->unit_configuration_id);
        $this->assertSame('selection', $registration->current_stage);
        $this->assertSame(['old' => 'value'], $registration->custom_answers);
        $this->assertSame(['notes'], array_column($registration->reRegistrationRequirements(), 'key'));
        $this->assertFalse($completed->fresh()->postAnnouncementEnabled());
    }

    public function test_revision_rejects_stale_autosave_and_final_submission(): void
    {
        [$registration, $owner] = $this->fixture([
            ['key' => 'notes', 'label' => 'Catatan', 'type' => 'text', 'required' => true],
        ]);
        $service = app(ReRegistrationService::class);
        $service->saveDraft($registration, $owner, ['notes' => 'Terbaru'], 0);
        $this->assertSame(1, $registration->re_registration_revision);

        foreach (['saveDraft', 'submit'] as $method) {
            try {
                $service->{$method}($registration, $owner, ['notes' => 'Kedaluwarsa'], 0);
                $this->fail('Stale revision accepted');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('draft', $exception->errors());
            }
        }
        $this->assertSame('Terbaru', $registration->reRegistrationItems()->firstOrFail()->value['value']);
        $service->submit($registration, $owner, ['notes' => 'Terbaru'], 1);
        $this->assertSame(2, $registration->re_registration_revision);
    }

    public function test_legacy_instructions_can_change_without_changing_pinned_structure(): void
    {
        [$registration, $owner] = $this->fixture([
            ['key' => 'notes', 'label' => 'Catatan', 'type' => 'information', 'required' => true, 'instructions' => 'Lama'],
        ]);
        $service = app(ReRegistrationService::class);
        $service->saveDraft($registration, $owner, ['notes' => 'Jawaban']);
        $this->publishNextVersion($registration, [
            ['key' => 'notes', 'label' => 'Berubah', 'type' => 'text', 'required' => false, 'instructions' => 'Petunjuk baru'],
        ]);
        $item = $registration->reRegistrationItems()->firstOrFail();
        $this->assertSame('Petunjuk baru', $item->definitionData()['instructions']);
        $this->assertSame('information', $item->type);
        $this->assertTrue($item->is_required);
        $this->assertSame('Jawaban', $item->value['value']);
    }

    /** @return array{Registration, User, User} */
    private function fixture(array $requirements): array
    {
        Queue::fake();
        $unit = Unit::create(['name' => 'SMA Contoh', 'code' => 'SMA', 'is_active' => true]);
        $owner = $this->user('pendaftar');
        $staff = $this->user('super_admin');
        $configuration = UnitConfiguration::create([
            'unit_id' => $unit->id, 'version' => 1, 'status' => 'published', 'published_at' => now(),
            'post_announcement_enabled' => true, 'fields' => [], 'document_requirements' => [], 'test_definitions' => [], 're_registration_requirements' => $requirements,
        ]);
        $opening = RegistrationOpening::create([
            'unit_id' => $unit->id, 'academic_year' => '2027/2028', 'wave' => 'Gelombang 1', 'status' => 'open', 'registration_fee' => 0,
        ]);
        $registration = Registration::create([
            'unit_id' => $unit->id, 'unit_configuration_id' => $configuration->id, 'registration_opening_id' => $opening->id,
            'user_id' => $owner->id, 'nik' => '3273010101010001', 'full_name' => 'Peserta Daftar Ulang',
            'gender' => 'L', 'birth_place' => 'Bandung', 'birth_date' => '2010-01-01', 'home_address' => 'Bandung',
            'status' => 'confirmed', 'current_stage' => 're_registration',
        ]);

        return [$registration, $owner, $staff];
    }

    private function user(string $role): User
    {
        Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole($role);

        return $user;
    }

    private function publishNextVersion(Registration $registration, array $requirements): void
    {
        UnitConfiguration::create([
            'unit_id' => $registration->unit_id, 'version' => 2, 'status' => 'published', 'published_at' => now(),
            'post_announcement_enabled' => true, 'fields' => [], 'document_requirements' => [], 'test_definitions' => [], 're_registration_requirements' => $requirements,
        ]);
    }
}
