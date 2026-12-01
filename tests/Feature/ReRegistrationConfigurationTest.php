<?php

namespace Tests\Feature;

use App\Filament\Admin\Pages\UnitRegistrationSettings;
use App\Models\Unit;
use App\Models\User;
use App\Services\ReRegistrationConfiguration;
use App\Services\UnitConfigurationService;
use Database\Seeders\ShieldSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ReRegistrationConfigurationTest extends TestCase
{
    use RefreshDatabase;

    public function test_legacy_requirements_keep_their_types_and_review_behavior(): void
    {
        $definitions = app(ReRegistrationConfiguration::class)->validate([
            $this->definition('checklist', ['key' => 'consent']),
            $this->definition('document', ['key' => 'signed_letter']),
            $this->definition('payment', ['key' => 'payment_reference']),
            $this->definition('information', ['key' => 'notes', 'required' => false]),
        ], 1);

        $this->assertSame(['checklist', 'document', 'payment', 'information'], array_column($definitions, 'type'));
        $this->assertSame([1, 1, 1, 1], array_column($definitions, 'schema_version'));
        $this->assertSame(['manual', 'manual', 'manual', 'manual'], array_column($definitions, 'verification_mode'));
        $this->assertSame('required', $definitions[1]['upload_mode']);
        $this->assertSame(['pdf', 'docx', 'jpg', 'png'], $definitions[1]['formats']);
        $this->assertSame(false, $definitions[3]['required']);
    }

    public function test_new_field_types_and_safe_dynamic_templates_are_saved_in_the_configuration(): void
    {
        [$unit, $admin] = $this->fixture();
        $service = app(UnitConfigurationService::class);
        $published = $service->current($unit->id);
        $draft = $service->draft($unit, $admin);
        $data = $draft->toArray();
        $data['re_registration_requirements'] = [
            $this->definition('text', ['key' => 'guardian_name', 'group' => 'Data wali']),
            $this->definition('textarea', ['key' => 'address']),
            $this->definition('number', ['key' => 'siblings']),
            $this->definition('date', ['key' => 'arrival_date']),
            $this->definition('select', ['key' => 'uniform', 'options' => ['S', 'M', 'L']]),
            $this->definition('multiselect', ['key' => 'clubs', 'options' => ['Musik', 'Olahraga']]),
            $this->definition('boolean', [
                'key' => 'allergy',
                'boolean_yes_detail_enabled' => true,
                'boolean_yes_detail_label' => 'Jelaskan alergi',
                'boolean_yes_detail_required' => true,
            ]),
            $this->definition('placeholder', ['key' => 'notice', 'placeholder_content' => '<p>Petunjuk <strong>penting</strong></p><script>alert(1)</script>']),
            $this->definition('file', [
                'key' => 'agreement',
                'template_mode' => 'dynamic',
                'template_content' => '<h2>Surat Pernyataan</h2><p>Nama: {{ registration.full_name }}</p><p>Wali: {{ rereg.guardian_name }}</p>',
                'upload_mode' => 'none',
                'document_title' => 'Surat Pernyataan',
            ]),
        ];

        $saved = $service->save($draft, $admin, $data);

        $this->assertSame('draft', $saved->status);
        $this->assertCount(9, $saved->re_registration_requirements);
        $this->assertSame('Data wali', $saved->re_registration_requirements[0]['group']);
        $this->assertSame(['S', 'M', 'L'], $saved->re_registration_requirements[4]['options']);
        $this->assertSame(true, $saved->re_registration_requirements[6]['boolean_yes_detail_required']);
        $this->assertSame(false, $saved->re_registration_requirements[7]['required']);
        $this->assertStringNotContainsString('script', $saved->re_registration_requirements[7]['placeholder_content']);
        $this->assertSame('dynamic', $saved->re_registration_requirements[8]['template_mode']);
        $this->assertSame([], $published->fresh()->re_registration_requirements);
    }

    #[DataProvider('uploadModes')]
    public function test_static_template_can_be_configured_with_or_without_an_applicant_upload(string $mode, bool $required): void
    {
        Storage::fake('applicant-private');
        $path = 'templates/7/statement.pdf';
        Storage::disk('applicant-private')->put($path, "%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF");

        $definitions = app(ReRegistrationConfiguration::class)->validate([
            $this->definition('file', [
                'template_mode' => 'upload',
                'template_path' => $path,
                'upload_mode' => $mode,
                'required' => true,
            ]),
        ], 7);

        $this->assertSame($path, $definitions[0]['template_path']);
        $this->assertSame($mode, $definitions[0]['upload_mode']);
        $this->assertSame($required, $definitions[0]['required']);
        Storage::disk('applicant-private')->assertExists($path);
    }

    public static function uploadModes(): array
    {
        return [
            'required upload' => ['required', true],
            'optional upload' => ['optional', false],
            'read acknowledgement without upload' => ['none', true],
        ];
    }

    #[DataProvider('invalidDefinitions')]
    public function test_invalid_field_configuration_is_rejected(array $overrides, string $attribute): void
    {
        try {
            app(ReRegistrationConfiguration::class)->validate([
                $this->definition('text', $overrides),
            ], 7);
            $this->fail('Invalid re-registration configuration was accepted.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('re_registration_requirements.0'.$attribute, $exception->errors());
        }
    }

    public static function invalidDefinitions(): array
    {
        return [
            'unsupported type' => [['type' => 'script'], '.type'],
            'choice without options' => [['type' => 'select'], '.options'],
            'duplicate choices' => [['type' => 'multiselect', 'options' => ['A', ' A ']], '.options'],
            'boolean without detail label' => [['type' => 'boolean', 'boolean_no_detail_enabled' => true, 'boolean_no_detail_label' => ''], '.boolean_no_detail_label'],
            'file without format' => [['type' => 'file', 'formats' => []], '.formats'],
            'forbidden upload format' => [['type' => 'file', 'formats' => ['php']], '.formats.0'],
            'file automatic verification' => [['type' => 'file', 'verification_mode' => 'automatic'], '.verification_mode'],
            'payment automatic verification' => [['type' => 'payment', 'verification_mode' => 'automatic'], '.verification_mode'],
            'document without template or upload' => [['type' => 'file', 'upload_mode' => 'none'], '.template_mode'],
            'foreign unit template' => [['type' => 'file', 'template_mode' => 'upload', 'template_path' => 'templates/8/statement.pdf'], '.template_path'],
            'blank placeholder' => [['type' => 'placeholder', 'placeholder_content' => '<script>unsafe()</script>'], '.placeholder_content'],
            'unexpected control key' => [['verified_by' => 999], ''],
        ];
    }

    public function test_template_path_traversal_is_rejected_before_any_file_is_read(): void
    {
        Storage::fake('applicant-private');

        try {
            app(ReRegistrationConfiguration::class)->validate([
                $this->definition('file', ['template_mode' => 'upload', 'template_path' => 'templates/7/../8/statement.pdf']),
            ], 7);
            $this->fail('Traversal path was accepted.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('re_registration_requirements.0.template_path', $exception->errors());
        }

        Storage::disk('applicant-private')->assertDirectoryEmpty('templates');
    }

    public function test_admin_can_preview_new_fields_without_persisting_answers_or_pending_uploads(): void
    {
        Storage::fake('applicant-private');
        [$unit, $admin] = $this->fixture();
        $this->actingAs($admin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $page = Livewire::test(UnitRegistrationSettings::class)
            ->fillForm(['re_registration_requirements' => [
                $this->definition('select', ['key' => 'uniform', 'label' => 'Ukuran Seragam', 'options' => ['S', 'M']]),
                $this->definition('file', [
                    'key' => 'agreement',
                    'template_mode' => 'upload',
                    'template_path' => [UploadedFile::fake()->create('pending.pdf', 4, 'application/pdf')],
                ]),
            ]])
            ->call('showReRegistrationPreview')
            ->assertSet('reRegistrationPreview', true)
            ->assertSee('Ukuran Seragam')
            ->call('showPreview');

        $cached = Cache::get('spmb:form-preview:'.$page->get('previewToken'));
        $this->assertNull($cached['data']['re_registration_requirements'][1]['template_path']);
        $this->assertDatabaseCount('re_registration_items', 0);
        $this->assertSame([], app(UnitConfigurationService::class)->current($unit->id)->re_registration_requirements);
        Storage::disk('applicant-private')->assertDirectoryEmpty('templates');
    }

    public function test_admin_can_save_a_dynamic_document_from_the_builder_and_reload_its_settings(): void
    {
        [, $admin] = $this->fixture();
        $this->actingAs($admin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $page = Livewire::test(UnitRegistrationSettings::class)
            ->set('data.re_registration_requirements', [
                $this->definition('file', [
                    'schema_version' => 2,
                    'key' => 'agreement',
                    'label' => 'Surat Pernyataan',
                    'template_mode' => 'dynamic',
                    'template_content' => '<p>Saya, {{ registration.full_name }}, menyetujui ketentuan daftar ulang.</p>',
                    'upload_mode' => 'none',
                    'document_title' => 'Pernyataan Pendaftar',
                    'group' => 'Persetujuan',
                ]),
            ])
            ->call('save')
            ->assertHasNoFormErrors()
            ->call('loadUnit');

        $rows = array_values($page->get('data.re_registration_requirements'));
        $this->assertSame('dynamic', $rows[0]['template_mode']);
        $this->assertSame('none', $rows[0]['upload_mode']);
        $this->assertSame('manual', $rows[0]['verification_mode']);
        $this->assertSame(true, $rows[0]['required']);
        $this->assertSame('Pernyataan Pendaftar', $rows[0]['document_title']);
    }

    private function definition(string $type, array $overrides = []): array
    {
        return array_replace([
            'key' => 'field_example',
            'label' => 'Field contoh',
            'type' => $type,
            'active' => true,
            'required' => true,
        ], $overrides);
    }

    private function fixture(): array
    {
        $this->seed(ShieldSeeder::class);
        $unit = Unit::create(['name' => 'SMA Daftar Ulang', 'code' => 'SMA', 'is_active' => true]);
        $admin = User::factory()->create(['role' => 'admin_unit', 'unit_id' => $unit->id, 'is_active' => true]);
        $admin->assignRole('admin_unit');
        app(UnitConfigurationService::class)->initialize($unit);

        return [$unit, $admin];
    }
}
