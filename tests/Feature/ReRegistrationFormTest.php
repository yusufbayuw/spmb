<?php

namespace Tests\Feature;

use App\Filament\Admin\Resources\ReRegistrationItemResource\Pages\ListReRegistrationItems;
use App\Filament\Applicant\Pages\RegistrationStatus;
use App\Filament\Applicant\Pages\ReRegistration;
use App\Filament\Applicant\Pages\ReRegistrationIndex;
use App\Models\Registration;
use App\Models\RegistrationOpening;
use App\Models\Unit;
use App\Models\UnitConfiguration;
use App\Models\User;
use App\Services\ReRegistrationConfiguration;
use App\Services\ReRegistrationService;
use Database\Seeders\ShieldSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class ReRegistrationFormTest extends TestCase
{
    use RefreshDatabase;

    public function test_applicant_saves_partial_draft_then_submits_typed_answers_with_false_and_zero(): void
    {
        [$registration] = $this->fixture([
            ['key' => 'contact', 'label' => 'Kontak darurat', 'type' => 'text', 'required' => true, 'group' => 'Data tambahan'],
            ['key' => 'transport', 'label' => 'Transportasi', 'type' => 'select', 'options' => ['Jalan kaki', 'Bus'], 'required' => true, 'group' => 'Data tambahan'],
            ['key' => 'clubs', 'label' => 'Kegiatan', 'type' => 'multiselect', 'options' => ['Musik', 'Robotika'], 'required' => true],
            ['key' => 'distance', 'label' => 'Jarak rumah', 'type' => 'number', 'required' => true],
            ['key' => 'arrival', 'label' => 'Tanggal kedatangan', 'type' => 'date', 'required' => true],
            ['key' => 'aid', 'label' => 'Menerima bantuan', 'type' => 'boolean', 'required' => true, 'boolean_no_detail_enabled' => true, 'boolean_no_detail_label' => 'Keterangan bantuan', 'boolean_no_detail_required' => true],
        ]);

        $page = Livewire::test(ReRegistration::class, ['registration' => $registration->uuid])
            ->assertSee('Data tambahan')
            ->fillForm(['contact' => 'Ibu Dewi'])
            ->call('saveDraft')
            ->assertHasNoFormErrors()
            ->assertNotified('Draft daftar ulang tersimpan')
            ->assertNoRedirect();

        $this->assertSame('Ibu Dewi', $registration->reRegistrationItems()->where('requirement_key', 'contact')->first()->value['value']);
        $this->assertSame('re_registration', $registration->fresh()->current_stage);

        $page->fillForm([
            'transport' => 'Jalan kaki',
            'clubs' => ['Musik', 'Robotika'],
            'distance' => '0',
            'arrival' => '2027-07-01',
            'aid' => '0',
            '_details' => ['aid' => 'Belum pernah mengajukan bantuan'],
        ])->call('submit')
            ->assertHasNoFormErrors()
            ->assertRedirect(RegistrationStatus::getUrl(['registration' => $registration->uuid]));

        $items = $registration->reRegistrationItems()->get()->keyBy('requirement_key');
        $this->assertSame(['Musik', 'Robotika'], $items['clubs']->value['value']);
        $this->assertSame('0', (string) $items['distance']->value['value']);
        $this->assertFalse((bool) $items['aid']->value['value']);
        $this->assertSame('Belum pernah mengajukan bantuan', $items['aid']->value['detail']);
        $this->assertSame('submitted', $items['contact']->status);
    }

    public function test_final_submit_requires_boolean_detail_but_draft_does_not(): void
    {
        [$registration] = $this->fixture([
            ['key' => 'boarding', 'label' => 'Tinggal di asrama', 'type' => 'boolean', 'required' => true, 'boolean_yes_detail_enabled' => true, 'boolean_yes_detail_label' => 'Alasan asrama', 'boolean_yes_detail_required' => true],
        ]);

        Livewire::test(ReRegistration::class, ['registration' => $registration->uuid])
            ->fillForm(['boarding' => '1'])
            ->call('saveDraft')
            ->assertHasNoFormErrors()
            ->call('submit')
            ->assertHasFormErrors(['_details.boarding'])
            ->assertNoRedirect();

        $this->assertNotSame('submitted', $registration->reRegistrationItems()->first()->status);
        $this->assertSame('re_registration', $registration->fresh()->current_stage);
    }

    public function test_autosave_preserves_existing_file_and_does_not_store_pending_upload(): void
    {
        Storage::fake('applicant-private');
        [$registration] = $this->fixture([
            ['key' => 'notes', 'label' => 'Catatan', 'type' => 'textarea', 'required' => true],
            ['key' => 'proof', 'label' => 'Bukti', 'type' => 'file', 'upload_mode' => 'required', 'required' => true, 'formats' => ['pdf']],
        ]);
        app(ReRegistrationService::class)->initialize($registration);
        $path = 're-registration/'.$registration->id.'/existing.pdf';
        Storage::disk('applicant-private')->put($path, "%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF");
        $item = $registration->reRegistrationItems()->where('requirement_key', 'proof')->first();
        $item->update(['file_path' => $path, 'original_name' => 'existing.pdf', 'mime_type' => 'application/pdf']);

        Livewire::test(ReRegistration::class, ['registration' => $registration->uuid])
            ->fillForm([
                'notes' => 'Catatan terbaru',
                'proof' => [UploadedFile::fake()->createWithContent('replacement.pdf', "%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF")],
            ])
            ->call('autoSave')
            ->assertHasNoFormErrors()
            ->assertSee('Draft tersimpan');

        $this->assertSame('Catatan terbaru', $registration->reRegistrationItems()->where('requirement_key', 'notes')->first()->value['value']);
        $this->assertSame($path, $item->fresh()->file_path);
        $this->assertSame([$path], Storage::disk('applicant-private')->files('re-registration/'.$registration->id));
    }

    public function test_template_without_upload_uses_acknowledgement_and_generates_saved_pdf(): void
    {
        Storage::fake('applicant-private');
        [$registration] = $this->fixture([
            ['key' => 'letter', 'label' => 'Surat Kesediaan', 'type' => 'file', 'required' => true, 'upload_mode' => 'none', 'template_mode' => 'dynamic', 'template_content' => '<p>Nama: {{ registration.full_name }}</p>'],
        ]);

        Livewire::test(ReRegistration::class, ['registration' => $registration->uuid])
            ->assertSee('Unduh Dokumen PDF')
            ->assertSee('Dokumen ini tidak memerlukan unggah balik.')
            ->fillForm(['letter' => true])
            ->call('submit')
            ->assertHasNoFormErrors();

        $item = $registration->reRegistrationItems()->first();
        $this->assertNull($item->file_path);
        $this->assertTrue((bool) $item->value['value']);
        $this->assertSame('submitted', $item->status);
        Storage::disk('applicant-private')->assertExists($item->generated_path);
    }

    public function test_submitted_answers_remain_locked_when_other_answers_are_saved(): void
    {
        [$registration] = $this->fixture([
            ['key' => 'contact', 'label' => 'Kontak', 'type' => 'text', 'required' => true],
            ['key' => 'notes', 'label' => 'Catatan', 'type' => 'text', 'required' => true],
        ]);
        app(ReRegistrationService::class)->initialize($registration);
        $item = $registration->reRegistrationItems()->where('requirement_key', 'contact')->first();
        $item->update(['status' => 'submitted', 'submitted_at' => now(), 'value' => ['value' => 'Data terkirim']]);

        Livewire::test(ReRegistration::class, ['registration' => $registration->uuid])
            ->assertFormFieldIsDisabled('contact')
            ->set('data.contact', 'Diubah tanpa izin')
            ->fillForm(['notes' => 'Catatan baru'])
            ->call('saveDraft')
            ->assertHasNoFormErrors();

        $this->assertSame('Data terkirim', $item->fresh()->value['value']);
        $this->assertSame('Catatan baru', $registration->reRegistrationItems()->where('requirement_key', 'notes')->first()->value['value']);
    }

    public function test_finished_registration_is_read_only_and_server_rejects_forged_save(): void
    {
        [$registration] = $this->fixture([
            ['key' => 'contact', 'label' => 'Kontak', 'type' => 'text', 'required' => true],
        ]);
        app(ReRegistrationService::class)->initialize($registration);
        $item = $registration->reRegistrationItems()->first();
        $item->update(['status' => 'verified', 'value' => ['value' => 'Kontak lama']]);
        $registration->update(['current_stage' => 'completed']);

        Livewire::test(ReRegistration::class, ['registration' => $registration->uuid])
            ->assertSee('Daftar ulang telah selesai.')
            ->assertFormFieldIsDisabled('contact')
            ->set('data.contact', 'Kontak baru')
            ->call('saveDraft')
            ->assertHasErrors(['current_stage']);

        $this->assertSame('Kontak lama', $item->fresh()->value['value']);
    }

    public function test_other_applicant_cannot_open_re_registration_form(): void
    {
        [$registration] = $this->fixture([
            ['key' => 'contact', 'label' => 'Kontak', 'type' => 'text'],
        ]);
        $other = User::factory()->create(['is_active' => true]);
        $other->assignRole('pendaftar');
        $this->actingAs($other);

        $this->get(ReRegistration::getUrl(['registration' => $registration->uuid]))->assertNotFound();

        $this->assertDatabaseCount('re_registration_items', 0);
    }

    public function test_status_page_keeps_document_link_after_enrollment_is_completed(): void
    {
        [$registration] = $this->fixture([
            ['key' => 'contact', 'label' => 'Kontak', 'type' => 'text', 'required' => true],
        ]);
        app(ReRegistrationService::class)->initialize($registration);
        $registration->update(['current_stage' => 'completed', 'status' => 'enrolled']);

        Livewire::test(RegistrationStatus::class, ['registration' => $registration->uuid])
            ->assertSee('Lihat Daftar Ulang & Dokumen')
            ->assertSee(ReRegistration::getUrl(['registration' => $registration->uuid]), false);
    }

    public function test_early_completed_registration_has_no_empty_re_registration_link(): void
    {
        [$registration] = $this->fixture([
            ['key' => 'contact', 'label' => 'Kontak', 'type' => 'text', 'required' => true],
        ]);
        $registration->update(['current_stage' => 'completed']);

        Livewire::test(RegistrationStatus::class, ['registration' => $registration->uuid])
            ->assertDontSee('Lihat Daftar Ulang & Dokumen');

        $this->assertDatabaseCount('re_registration_items', 0);
    }

    public function test_staff_can_read_escaped_answers_and_boolean_details_in_review_modal(): void
    {
        [$registration] = $this->fixture([
            ['key' => 'aid', 'label' => 'Bantuan', 'type' => 'boolean', 'required' => true, 'boolean_no_detail_enabled' => true],
        ]);
        app(ReRegistrationService::class)->initialize($registration);
        $item = $registration->reRegistrationItems()->first();
        $item->update(['value' => ['value' => false, 'detail' => '<script>alert(1)</script>Permohonan bantuan'], 'status' => 'submitted', 'submitted_at' => now()]);
        $staff = User::factory()->create(['role' => 'admin_unit', 'unit_id' => $registration->unit_id, 'is_active' => true]);
        $staff->assignRole('admin_unit');
        $this->actingAs($staff);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::test(ListReRegistrationItems::class)
            ->mountTableAction('details', $item)
            ->assertSee('Tidak')
            ->assertSee('Permohonan bantuan')
            ->assertDontSee('<script>alert(1)</script>', false);
    }

    public function test_two_open_pages_cannot_overwrite_each_others_drafts(): void
    {
        [$registration] = $this->fixture([
            ['key' => 'notes', 'label' => 'Catatan', 'type' => 'text', 'required' => true],
        ]);
        $first = Livewire::test(ReRegistration::class, ['registration' => $registration->uuid]);
        $second = Livewire::test(ReRegistration::class, ['registration' => $registration->uuid]);
        $first->fillForm(['notes' => 'Data terbaru'])->call('saveDraft')->assertHasNoFormErrors();
        $second->fillForm(['notes' => 'Data tab lama'])->call('autoSave')->assertHasErrors(['draft']);
        $second->call('submit')->assertHasErrors(['draft'])->assertNoRedirect();
        $this->assertSame('Data terbaru', $registration->reRegistrationItems()->firstOrFail()->value['value']);
    }

    public function test_re_registration_navigation_is_only_available_for_owned_eligible_records(): void
    {
        [$registration] = $this->fixture([
            ['key' => 'notes', 'label' => 'Catatan', 'type' => 'text', 'required' => true],
        ]);
        $this->assertTrue(ReRegistrationIndex::canAccess());
        Livewire::test(ReRegistrationIndex::class)->assertSee('Buka Daftar Ulang');
        app(ReRegistrationService::class)->initialize($registration);
        $registration->update(['current_stage' => 'completed']);
        Livewire::test(ReRegistrationIndex::class)->assertSee('Lihat Dokumen dan Jawaban');
        $other = User::factory()->create(['is_active' => true]);
        $other->assignRole('pendaftar');
        $this->actingAs($other);
        $this->assertFalse(ReRegistrationIndex::canAccess());
        $this->get(ReRegistrationIndex::getUrl())->assertForbidden();
    }

    private function fixture(array $definitions): array
    {
        $this->seed(ShieldSeeder::class);
        $unit = Unit::create(['name' => 'SMA Contoh', 'code' => 'SMA', 'is_active' => true]);
        $owner = User::factory()->create(['role' => 'user', 'is_active' => true]);
        $owner->assignRole('pendaftar');
        $configuration = UnitConfiguration::create([
            'unit_id' => $unit->id,
            'version' => 1,
            'status' => 'published',
            'post_announcement_enabled' => true,
            'fields' => [],
            'document_requirements' => [],
            'test_definitions' => [],
            're_registration_requirements' => app(ReRegistrationConfiguration::class)->normalize($definitions),
            'published_at' => now(),
        ]);
        $opening = RegistrationOpening::create(['unit_id' => $unit->id, 'academic_year' => '2027/2028', 'wave' => 'Gelombang 1', 'status' => 'open', 'registration_fee' => 0]);
        $registration = Registration::create([
            'unit_id' => $unit->id,
            'unit_configuration_id' => $configuration->id,
            'registration_opening_id' => $opening->id,
            'user_id' => $owner->id,
            'nik' => '3273010101010001',
            'full_name' => 'Peserta Daftar Ulang',
            'gender' => 'L',
            'birth_place' => 'Bandung',
            'birth_date' => '2010-01-01',
            'home_address' => 'Bandung',
            'status' => 'confirmed',
            'current_stage' => 're_registration',
        ]);
        $this->actingAs($owner);
        Filament::setCurrentPanel(Filament::getPanel('pendaftar'));

        return [$registration, $owner];
    }
}
