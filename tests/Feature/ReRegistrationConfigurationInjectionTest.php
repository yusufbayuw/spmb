<?php

namespace Tests\Feature;

use App\Filament\Admin\Resources\RegistrationResource\Pages\ListRegistrations;
use App\Models\Registration;
use App\Models\RegistrationOpening;
use App\Models\Unit;
use App\Models\UnitConfiguration;
use App\Models\User;
use App\Services\ReRegistrationConfigurationInjectionService;
use App\Services\ReRegistrationService;
use Database\Seeders\ShieldSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class ReRegistrationConfigurationInjectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_old_registration_keeps_original_version_and_stage(): void
    {
        [$registration, $admin, $latest] = $this->fixture('tests');
        $original = $registration->unit_configuration_id;
        $service = app(ReRegistrationConfigurationInjectionService::class);
        $this->assertTrue($service->inject($registration, $admin, 'Aktifkan daftar ulang lama'));
        $this->assertSame($original, $registration->unit_configuration_id);
        $this->assertSame('tests', $registration->current_stage);
        $this->assertSame('submitted', $registration->status);
        $this->assertSame(['old_field' => 'jawaban lama'], $registration->custom_answers);
        $this->assertEquals($latest->id, $registration->re_registration_configuration_id);
        $this->assertTrue($registration->postAnnouncementEnabled());
        $this->assertSame(['proof', 'statement'], array_column($registration->reRegistrationRequirements(), 'key'));
        $this->assertDatabaseCount('re_registration_items', 0);
        $revision = $registration->re_registration_revision;
        $this->assertFalse($service->inject($registration, $admin, 'Ulang'));
        $this->assertSame($revision, $registration->re_registration_revision);
        $this->assertDatabaseHas('audit_logs', [
            'event' => 'reregistration.configuration_injected', 'registration_id' => $registration->id, 'user_id' => $admin->id,
        ]);
    }

    public function test_active_re_registration_initializes_missing_items_and_is_idempotent(): void
    {
        [$registration, $admin, $latest] = $this->fixture('re_registration', true);
        $registration->update(['re_registration_snapshot' => []]);
        $service = app(ReRegistrationConfigurationInjectionService::class);
        $this->assertTrue($service->inject($registration, $admin, 'Form kosong'));
        $this->assertSame('re_registration', $registration->current_stage);
        $this->assertEquals($latest->id, $registration->re_registration_configuration_id);
        $this->assertSame(['proof', 'statement'], $registration->reRegistrationItems()->pluck('requirement_key')->all());
        $this->assertFalse($registration->reRegistrationComplete());
        $this->assertFalse($service->inject($registration, $admin, 'Ulang'));
        $this->assertDatabaseCount('re_registration_items', 2);
    }

    public function test_untouched_item_is_updated_without_replacing_identity(): void
    {
        [$registration, $admin] = $this->fixture('re_registration', true);
        $this->initializeOldForm($registration);
        $item = $registration->reRegistrationItems()->firstOrFail();
        $this->assertTrue(app(ReRegistrationConfigurationInjectionService::class)->inject($registration, $admin, 'Belum diisi'));
        $this->assertEquals($item->id, $registration->reRegistrationItems()->where('requirement_key', 'proof')->firstOrFail()->id);
        $this->assertDatabaseCount('re_registration_items', 2);
    }

    public function test_existing_answer_prevents_overwrite(): void
    {
        [$registration, $admin] = $this->fixture('re_registration', true);
        $this->initializeOldForm($registration);
        $item = $registration->reRegistrationItems()->firstOrFail();
        $item->update(['file_path' => 'private/proof.pdf', 'drafted_at' => now()]);
        $before = $registration->fresh()->re_registration_snapshot;
        try {
            app(ReRegistrationConfigurationInjectionService::class)->inject($registration, $admin, 'Jangan timpa');
            $this->fail('Existing answer must prevent injection.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('configuration', $exception->errors());
        }
        $this->assertSame($before, $registration->fresh()->re_registration_snapshot);
        $this->assertSame('private/proof.pdf', $item->fresh()->file_path);
        $this->assertDatabaseCount('re_registration_items', 1);
    }

    public function test_completed_registration_is_not_reopened(): void
    {
        [$registration, $admin] = $this->fixture('completed');
        $registration->update(['status' => 'accepted']);
        try {
            app(ReRegistrationConfigurationInjectionService::class)->inject($registration, $admin, 'Jangan buka ulang');
            $this->fail('Completed registration must not be reopened.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('configuration', $exception->errors());
        }
        $this->assertSame('completed', $registration->fresh()->current_stage);
        $this->assertNull($registration->fresh()->re_registration_configuration_id);
    }

    public function test_admin_unit_cannot_call_service_or_see_bulk_action(): void
    {
        [$registration] = $this->fixture('tests');
        $staff = User::factory()->create(['role' => 'admin_unit', 'unit_id' => $registration->unit_id, 'is_active' => true]);
        $staff->assignRole('admin_unit');
        $this->actingAs($staff);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Livewire::test(ListRegistrations::class)->assertTableBulkActionHidden('injectReRegistrationConfiguration');
        try {
            app(ReRegistrationConfigurationInjectionService::class)->inject($registration, $staff, 'Tidak berhak');
            $this->fail('Unit admin must be forbidden.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        $this->assertNull($registration->fresh()->re_registration_configuration_id);
    }

    public function test_super_admin_can_use_bulk_action(): void
    {
        [$registration, $admin, $latest] = $this->fixture('tests');
        $this->actingAs($admin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Livewire::test(ListRegistrations::class)
            ->assertTableBulkActionVisible('injectReRegistrationConfiguration')
            ->callTableBulkAction('injectReRegistrationConfiguration', [$registration], data: ['reason' => 'Inject terpilih']);
        $this->assertEquals($latest->id, $registration->fresh()->re_registration_configuration_id);
    }

    private function initializeOldForm(Registration $registration): void
    {
        $registration->update([
            're_registration_configuration_id' => $registration->unit_configuration_id,
            're_registration_snapshot' => $registration->configuration->re_registration_requirements,
        ]);
        app(ReRegistrationService::class)->initialize($registration);
    }

    private function fixture(string $stage, bool $postAnnouncementEnabled = false): array
    {
        $this->seed(ShieldSeeder::class);
        $unit = Unit::create(['name' => 'SMA Contoh', 'code' => 'SMA', 'is_active' => true]);
        $admin = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);
        $admin->assignRole('super_admin');
        $owner = User::factory()->create(['role' => 'user', 'is_active' => true]);
        $owner->assignRole('pendaftar');
        $old = UnitConfiguration::create([
            'unit_id' => $unit->id, 'version' => 1, 'status' => 'published',
            'post_announcement_enabled' => $postAnnouncementEnabled, 'fields' => [],
            'document_requirements' => [], 'test_definitions' => [],
            're_registration_requirements' => [['key' => 'proof', 'label' => 'Bukti bayar lama', 'type' => 'document', 'required' => true, 'active' => true]],
            'published_at' => now(),
        ]);
        $opening = RegistrationOpening::create(['unit_id' => $unit->id, 'academic_year' => '2027/2028', 'wave' => 'Gelombang 1', 'status' => 'open', 'registration_fee' => 0]);
        $registration = Registration::create([
            'unit_id' => $unit->id, 'unit_configuration_id' => $old->id,
            'registration_opening_id' => $opening->id, 'user_id' => $owner->id,
            'nik' => '3273010101010001', 'full_name' => 'Peserta Lama', 'gender' => 'L',
            'birth_place' => 'Bandung', 'birth_date' => '2010-01-01', 'home_address' => 'Bandung',
            'status' => $stage === 're_registration' ? 'confirmed' : 'submitted',
            'current_stage' => $stage, 'custom_answers' => ['old_field' => 'jawaban lama'],
        ]);
        $latest = UnitConfiguration::create([
            'unit_id' => $unit->id, 'version' => 2, 'status' => 'published',
            'post_announcement_enabled' => true, 'fields' => [],
            'document_requirements' => [], 'test_definitions' => [],
            're_registration_requirements' => [
                ['key' => 'proof', 'label' => 'Bukti bayar baru', 'type' => 'file', 'required' => true, 'active' => true],
                ['key' => 'statement', 'label' => 'Surat pernyataan', 'type' => 'text', 'required' => true, 'active' => true],
                ['key' => 'inactive', 'label' => 'Tidak aktif', 'type' => 'text', 'active' => false],
            ],
            'published_at' => now(),
        ]);
        UnitConfiguration::create([
            'unit_id' => $unit->id, 'version' => 3, 'status' => 'draft',
            'post_announcement_enabled' => true, 'fields' => [],
            'document_requirements' => [], 'test_definitions' => [], 're_registration_requirements' => [],
        ]);

        return [$registration, $admin, $latest];
    }
}
