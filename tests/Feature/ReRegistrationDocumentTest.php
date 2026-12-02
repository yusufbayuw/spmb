<?php

namespace Tests\Feature;

use App\Models\Registration;
use App\Models\ReRegistrationItem;
use App\Models\Unit;
use App\Models\UnitConfiguration;
use App\Models\User;
use App\Services\ApplicantFileStorage;
use App\Services\ReRegistrationDocumentService;
use App\Services\ReRegistrationPdf;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ReRegistrationDocumentTest extends TestCase
{
    use RefreshDatabase;

    public function test_document_routes_require_authentication(): void
    {
        [, $item] = $this->document();

        $this->get(route('files.applicant.re-registration.generated', $item))->assertRedirect();
        $this->get(route('files.applicant.re-registration.template', $item))->assertRedirect();
    }

    public function test_owner_downloads_a_private_pdf_with_saved_answers_without_uploading_a_file(): void
    {
        [$owner, $item] = $this->document();
        $item->registration->update(['custom_answers' => ['transport' => 'Sepeda']]);
        ReRegistrationItem::create([
            'registration_id' => $item->registration_id,
            'requirement_key' => 'meal',
            'label' => 'Makan siang',
            'type' => 'boolean',
            'status' => 'pending',
            'value' => ['value' => false, 'detail' => 'Alergi'],
            'definition' => ['key' => 'meal', 'label' => 'Makan siang', 'type' => 'boolean'],
        ]);
        $definition = $item->definition;
        $definition['template_content'] = '<p>{{ registration.full_name }}</p><p>{{ custom.transport }}</p><p>{{ rereg.meal }}: {{ rereg_detail.meal }}</p>';
        $item->update(['definition' => $definition]);

        $response = $this->actingAs($owner)->get(route('files.applicant.re-registration.generated', $item));

        $response->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-1.4', $response->getContent());
        $this->assertStringContainsString('(Sepeda)', $response->getContent());
        $this->assertStringContainsString('(Tidak:', $response->getContent());
        $this->assertStringContainsString('(Alergi)', $response->getContent());
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertNull($item->fresh()->file_path);
        $this->assertNull($item->fresh()->generated_path);
    }

    public function test_other_applicant_cannot_download_generated_documents_or_templates(): void
    {
        [, $item] = $this->document();
        $other = $this->user('pendaftar');

        $this->actingAs($other)->get(route('files.applicant.re-registration.generated', $item))->assertForbidden();
        $this->actingAs($other)->get(route('files.applicant.re-registration.template', $item))->assertForbidden();
    }

    public function test_unit_staff_need_permission_and_cannot_cross_the_unit_boundary(): void
    {
        [, $item] = $this->document();
        $staff = $this->user('tu', $item->registration->unit_id);

        $this->actingAs($staff)->get(route('files.applicant.re-registration.generated', $item))->assertForbidden();

        $permission = Permission::firstOrCreate(['name' => 'view_reregistrationitem', 'guard_name' => 'web']);
        $staff->givePermissionTo($permission);
        $this->actingAs($staff->fresh())->get(route('files.applicant.re-registration.generated', $item))->assertOk();

        $otherUnit = Unit::create(['name' => 'Unit Lain', 'code' => 'LAIN', 'is_active' => true]);
        $staff->update(['unit_id' => $otherUnit->id]);
        $this->actingAs($staff->fresh())->get(route('files.applicant.re-registration.generated', $item))->assertForbidden();
    }

    public function test_applicant_cannot_download_before_daftar_ulang_or_after_cancellation(): void
    {
        [$owner, $item] = $this->document();
        $item->registration->update(['current_stage' => 'admission_offer']);

        $this->actingAs($owner)->get(route('files.applicant.re-registration.generated', $item))->assertForbidden();

        $item->registration->update(['current_stage' => 're_registration', 'lifecycle_status' => 'cancelled']);
        $this->actingAs($owner)->get(route('files.applicant.re-registration.generated', $item))->assertNotFound();
    }

    public function test_static_template_is_downloadable_without_a_submitted_file(): void
    {
        Storage::fake(ApplicantFileStorage::PRIVATE_DISK);
        [$owner, $item] = $this->document();
        $path = 'templates/'.$item->registration->unit_id.'/consent.pdf';
        Storage::disk(ApplicantFileStorage::PRIVATE_DISK)->put($path, "%PDF-1.4\ntemplate");
        $item->update(['definition' => [
            ...$item->definition,
            'template_mode' => 'upload',
            'template_path' => $path,
            'upload_mode' => 'none',
        ]]);

        $response = $this->actingAs($owner)->get(route('files.applicant.re-registration.template', $item));

        $response->assertOk()->assertDownload('surat-persetujuan.pdf');
        $this->assertSame("%PDF-1.4\ntemplate", $response->streamedContent());
        $this->assertNull($item->fresh()->file_path);
    }

    public function test_static_template_cannot_read_another_units_file_or_traverse_directories(): void
    {
        Storage::fake(ApplicantFileStorage::PRIVATE_DISK);
        [$owner, $item] = $this->document();
        $unitId = $item->registration->unit_id;
        Storage::disk(ApplicantFileStorage::PRIVATE_DISK)->put('templates/999/secret.pdf', '%PDF-1.4 secret');
        $item->update(['definition' => [...$item->definition, 'template_mode' => 'upload', 'template_path' => 'templates/999/secret.pdf']]);

        $this->actingAs($owner)->get(route('files.applicant.re-registration.template', $item))->assertNotFound();

        $item->update(['definition' => [...$item->definition, 'template_path' => 'templates/'.$unitId.'/../999/secret.pdf']]);
        $this->actingAs($owner)->get(route('files.applicant.re-registration.template', $item))->assertNotFound();
    }

    public function test_template_values_are_escaped_and_php_or_blade_is_never_executed(): void
    {
        [, $item] = $this->document();
        $item->registration->update(['full_name' => '<script>alert(1)</script> {{ unit.name }}']);
        $item->update(['definition' => [...$item->definition, 'template_content' => '<p>{{ registration.full_name }}</p><script>alert(2)</script><p>@php echo "must remain text"; @endphp</p>']]);

        $html = app(ReRegistrationDocumentService::class)->renderHtml($item);

        $this->assertStringContainsString('&lt;script&gt;', $html);
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringNotContainsString('alert(2)', $html);
        $this->assertStringContainsString('{{ unit.name }}', $html);
        $this->assertStringContainsString('@php echo', $html);
    }

    public function test_configured_builtin_tokens_use_registration_and_parent_records(): void
    {
        [, $item] = $this->document();
        $item->registration->update(['province_code' => '32', 'province' => 'Jawa Barat']);
        $item->registration->parentInfo()->create(['father_name' => 'Ayah Contoh', 'father_birth_date' => '1980-03-04']);
        $item->update(['definition' => [...$item->definition, 'template_content' => '<p>{{ custom.father_name }} / {{ custom.father_birth_date }} / {{ custom.province_code }}</p>']]);

        $html = app(ReRegistrationDocumentService::class)->renderHtml($item);

        $this->assertStringContainsString('Ayah Contoh / 04/03/1980 / Jawa Barat', $html);
    }

    #[DataProvider('unavailableHistoricalFields')]
    public function test_latest_template_can_reference_a_field_unavailable_in_the_original_registration(string $type, bool $active): void
    {
        [, $item] = $this->document([
            ['key' => 'transport', 'label' => 'Transportasi', 'type' => $type, 'active' => $active],
        ]);
        $latest = UnitConfiguration::create([
            'unit_id' => $item->registration->unit_id,
            'version' => 2,
            'status' => 'published',
            'post_announcement_enabled' => true,
            'fields' => [['key' => 'transport', 'label' => 'Transportasi', 'type' => 'text', 'active' => true]],
            'document_requirements' => [],
            'test_definitions' => [],
            're_registration_requirements' => [],
        ]);
        $item->registration->update([
            're_registration_configuration_id' => $latest->id,
            'custom_answers' => ['transport' => 'pre-registration/999/private.pdf'],
        ]);
        $item->update(['definition' => [...$item->definition, 'template_content' => '<p>Transportasi: {{ custom.transport }}</p>']]);

        $html = app(ReRegistrationDocumentService::class)->renderHtml($item);

        $this->assertStringContainsString('Transportasi: —', $html);
        $this->assertStringNotContainsString('pre-registration/', $html);
    }

    public static function unavailableHistoricalFields(): array
    {
        return [
            'inactive original field' => ['text', false],
            'original uploaded file' => ['file', true],
        ];
    }

    #[DataProvider('invalidTemplates')]
    public function test_invalid_template_variables_are_rejected(string $content): void
    {
        $this->expectException(ValidationException::class);

        app(ReRegistrationDocumentService::class)->validateTemplate($content);
    }

    public static function invalidTemplates(): array
    {
        return [
            'unknown attribute' => ['<p>{{ registration.password }}</p>'],
            'unknown custom answer' => ['<p>{{ custom.secret }}</p>'],
            'expression' => ['<p>{{ system("whoami") }}</p>'],
            'unclosed token' => ['<p>{{ registration.full_name</p>'],
            'empty content after sanitizing' => ['<script>bad()</script>'],
        ];
    }

    public function test_final_document_is_frozen_and_integrity_checked_on_every_download(): void
    {
        Storage::fake(ApplicantFileStorage::PRIVATE_DISK);
        [$owner, $item] = $this->document();
        $documents = app(ReRegistrationDocumentService::class);
        $documents->freeze($item);
        $frozen = $documents->contents($item);
        $item->registration->update(['full_name' => 'Nama Diubah Kemudian']);

        $documents->freeze($item);
        $response = $this->actingAs($owner)->get(route('files.applicant.re-registration.generated', $item));

        $this->assertSame($frozen, $response->getContent());
        Storage::disk(ApplicantFileStorage::PRIVATE_DISK)->put($item->generated_path, '%PDF-1.4 modified');
        $this->expectException(ValidationException::class);
        $documents->contents($item);
    }

    public function test_dynamic_document_cannot_be_approved_before_its_answer_sources(): void
    {
        Storage::fake(ApplicantFileStorage::PRIVATE_DISK);
        [, $item] = $this->document();
        $this->documentSource($item, 'submitted');
        app(ReRegistrationDocumentService::class)->freeze($item);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Verifikasi Makan siang terlebih dahulu');
        app(ReRegistrationDocumentService::class)->assertReadyForApproval($item);
    }

    public function test_document_approval_rejects_a_pdf_from_answers_before_a_correction(): void
    {
        Storage::fake(ApplicantFileStorage::PRIVATE_DISK);
        [, $item] = $this->document();
        $source = $this->documentSource($item, 'verified');
        app(ReRegistrationDocumentService::class)->freeze($item);
        $source->update(['value' => ['value' => false, 'detail' => 'Alergi']]);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Isi dokumen berbeda dari jawaban terbaru');
        app(ReRegistrationDocumentService::class)->assertReadyForApproval($item);
    }

    public function test_optional_unchecked_confirmation_does_not_block_document_approval(): void
    {
        Storage::fake(ApplicantFileStorage::PRIVATE_DISK);
        [, $item] = $this->document();
        $source = $this->documentSource($item, 'pending');
        $source->update([
            'is_required' => false,
            'type' => 'checklist',
            'value' => ['value' => false],
            'definition' => ['key' => 'meal', 'label' => 'Makan siang', 'type' => 'checklist', 'required' => false],
        ]);
        $documents = app(ReRegistrationDocumentService::class);
        $documents->freeze($item);
        $contents = $documents->contents($item);

        $documents->assertReadyForApproval($item);

        $this->assertSame($contents, $documents->contents($item));
    }

    public function test_approval_uses_frozen_document_date_when_reviewed_on_a_later_day(): void
    {
        Storage::fake(ApplicantFileStorage::PRIVATE_DISK);
        $this->freezeTime();
        [, $item] = $this->document();
        $item->update(['definition' => [...$item->definition, 'template_content' => '<p>{{ registration.full_name }} / {{ date }}</p>']]);
        $documents = app(ReRegistrationDocumentService::class);
        $documents->freeze($item);
        $contents = $documents->contents($item);
        $this->travel(2)->days();

        $documents->assertReadyForApproval($item);

        $this->assertSame($contents, $documents->contents($item));
    }

    public function test_higher_education_document_can_use_program_opening_and_pathway_tokens(): void
    {
        config(['spmb.operations.mode' => 'MIXED']);
        $owner = $this->user('pendaftar');
        $unit = Unit::create(['name' => 'Perguruan Tinggi Contoh', 'code' => 'PT', 'institution_type' => 'university', 'is_active' => true]);
        $program = \App\Models\StudyProgram::create(['unit_id' => $unit->id, 'code' => 'S1-IF', 'name' => 'Informatika', 'degree_level' => 'S1', 'is_active' => true]);
        $opening = \App\Models\RegistrationOpening::create([
            'unit_id' => $unit->id, 'study_program_id' => $program->id, 'academic_year' => '2027/2028',
            'wave' => 'Gelombang 1', 'status' => 'open', 'registration_fee' => 0,
        ]);
        $pathway = \App\Models\RegistrationPathway::create(['unit_id' => $unit->id, 'name' => 'Reguler', 'is_active' => true]);
        $definition = [
            'key' => 'letter', 'label' => 'Surat', 'type' => 'file', 'required' => true,
            'template_mode' => 'dynamic', 'upload_mode' => 'none',
            'template_content' => '<p>{{ opening.study_program }} | {{ opening.study_program_code }} | {{ opening.academic_year }} | {{ opening.wave }} | {{ registration.pathway }}</p>',
        ];
        $configuration = UnitConfiguration::create([
            'unit_id' => $unit->id, 'version' => 1, 'status' => 'published', 'published_at' => now(),
            'post_announcement_enabled' => true, 'fields' => [], 'document_requirements' => [],
            'test_definitions' => [], 're_registration_requirements' => [$definition],
        ]);
        $registration = Registration::create([
            'unit_id' => $unit->id, 'user_id' => $owner->id, 'unit_configuration_id' => $configuration->id,
            'registration_opening_id' => $opening->id, 'registration_pathway_id' => $pathway->id,
            'nik' => '1234567890123456', 'full_name' => 'Calon Mahasiswa', 'gender' => 'L',
            'birth_place' => 'Bandung', 'birth_date' => '2008-01-01', 'home_address' => 'Bandung',
            'status' => 'confirmed', 'current_stage' => 're_registration',
        ]);
        app(\App\Services\ReRegistrationService::class)->initialize($registration);
        $html = app(ReRegistrationDocumentService::class)->renderHtml($registration->reRegistrationItems()->firstOrFail());

        $this->assertStringContainsString('Informatika | S1-IF | 2027/2028 | Gelombang 1 | Reguler', $html);
    }

    public function test_long_documents_have_multiple_pages_and_valid_cross_reference_offsets(): void
    {
        $pdf = app(ReRegistrationPdf::class)->render('Surat Panjang', str_repeat('<p>Paragraf panjang dengan <strong>teks tebal</strong> untuk dokumen daftar ulang.</p>', 100));

        $this->assertStringStartsWith('%PDF-1.4', $pdf);
        $this->assertStringEndsWith('%%EOF', $pdf);
        $this->assertGreaterThan(1, substr_count($pdf, '/Type /Page /'));
        preg_match('/startxref\n(\d+)\n/', $pdf, $xref);
        $this->assertSame('xref', substr($pdf, (int) $xref[1], 4));
        $this->assertStringNotContainsString('/JavaScript', $pdf);
        $this->assertStringNotContainsString('/OpenAction', $pdf);
    }

    public function test_native_pdf_preserves_latin_accents_and_transliterates_unsupported_scripts(): void
    {
        $pdf = app(ReRegistrationPdf::class)->render('Dokumen', '<p>José 東京</p>');

        $this->assertStringContainsString("Jos\xe9", $pdf);
        $this->assertStringContainsString('/WinAnsiEncoding', $pdf);
        $this->assertStringNotContainsString('東京', $pdf);
    }

    /**
     * @return array{User, ReRegistrationItem}
     */
    private function document(?array $fields = null): array
    {
        $owner = $this->user('pendaftar');
        $unit = Unit::create(['name' => 'SMA Contoh', 'code' => 'SMA', 'is_active' => true]);
        $definition = [
            'key' => 'consent',
            'label' => 'Surat persetujuan',
            'type' => 'document',
            'active' => true,
            'required' => true,
            'template_mode' => 'dynamic',
            'template_content' => '<p>Saya, {{ registration.full_name }}, menyetujui daftar ulang di {{ unit.name }}.</p>',
            'document_title' => 'Surat Persetujuan',
            'upload_mode' => 'none',
        ];
        $configuration = UnitConfiguration::create([
            'unit_id' => $unit->id,
            'version' => 1,
            'status' => 'published',
            'post_announcement_enabled' => true,
            'fields' => $fields ?? [
                ['key' => 'transport', 'label' => 'Transportasi', 'type' => 'text', 'active' => true],
                ['key' => 'father_name', 'label' => 'Nama ayah', 'type' => 'text', 'active' => true],
                ['key' => 'father_birth_date', 'label' => 'Tanggal lahir ayah', 'type' => 'date', 'active' => true],
                ['key' => 'province_code', 'label' => 'Provinsi', 'type' => 'select', 'active' => true],
            ],
            'document_requirements' => [],
            'test_definitions' => [],
            're_registration_requirements' => [$definition],
        ]);
        $registration = Registration::create([
            'unit_configuration_id' => $configuration->id,
            'user_id' => $owner->id,
            'unit_id' => $unit->id,
            'registrant_type' => 'parent',
            'registrant_relationship' => 'father',
            'nik' => '1234567890123456',
            'full_name' => 'Calon Siswa',
            'gender' => 'L',
            'birth_place' => 'Bandung',
            'birth_date' => '2010-01-01',
            'home_address' => 'Bandung',
            'status' => 'confirmed',
            'current_stage' => 're_registration',
        ]);
        $item = ReRegistrationItem::create([
            'registration_id' => $registration->id,
            'requirement_key' => 'consent',
            'label' => 'Surat persetujuan',
            'type' => 'document',
            'status' => 'pending',
            'is_required' => true,
            'definition' => $definition,
        ]);

        return [$owner, $item];
    }

    private function documentSource(ReRegistrationItem $document, string $status): ReRegistrationItem
    {
        $document->update(['definition' => [...$document->definition, 'template_content' => '<p>{{ rereg.meal }}</p>']]);

        return ReRegistrationItem::create([
            'registration_id' => $document->registration_id,
            'requirement_key' => 'meal',
            'label' => 'Makan siang',
            'type' => 'boolean',
            'is_required' => true,
            'status' => $status,
            'value' => ['value' => true, 'detail' => null],
            'definition' => ['key' => 'meal', 'type' => 'boolean', 'label' => 'Makan siang'],
        ]);
    }

    private function user(string $role, ?int $unitId = null): User
    {
        $user = User::factory()->create(['unit_id' => $unitId, 'is_active' => true]);
        $user->assignRole(Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']));

        return $user;
    }
}
