<?php

namespace App\Services;

use App\Models\Registration;
use App\Models\ReRegistrationItem;
use App\Models\User;
use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ReRegistrationDocumentService
{
    public function __construct(
        private RegistrationConsentService $sanitizer,
        private ReRegistrationPdf $renderer,
        private ApplicantFileStorage $storage,
    ) {}

    /**
     * @return array<string, string>
     */
    public static function tokenLabels(): array
    {
        return [
            'registration.full_name' => 'Nama lengkap pendaftar',
            'registration.registration_number' => 'Nomor pendaftaran',
            'registration.nik' => 'NIK pendaftar',
            'registration.birth_place' => 'Tempat lahir',
            'registration.birth_date' => 'Tanggal lahir',
            'registration.address' => 'Alamat rumah',
            'unit.name' => 'Nama unit',
            'opening.study_program' => 'Nama program studi (perguruan tinggi)',
            'opening.study_program_code' => 'Kode program studi',
            'opening.academic_year' => 'Tahun akademik',
            'opening.wave' => 'Gelombang pendaftaran',
            'registration.pathway' => 'Jalur pendaftaran',
            'date' => 'Tanggal dokumen',
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $customDefinitions
     * @param  array<int, array<string, mixed>>  $requirements
     */
    public function validateTemplate(
        string $content,
        array $customDefinitions = [],
        array $requirements = [],
        string $errorKey = 'template_content',
    ): string {
        if (mb_strlen($content) > 50000) {
            throw ValidationException::withMessages([$errorKey => 'Isi template maksimal 50.000 karakter.']);
        }

        $allowed = array_fill_keys(array_keys(self::tokenLabels()), true);

        foreach ($customDefinitions as $definition) {
            if ($this->isValueField($definition)) {
                $allowed['custom.'.$definition['key']] = true;
            }
        }

        foreach ($requirements as $definition) {
            if ($this->isValueField($definition)) {
                $allowed['rereg.'.$definition['key']] = true;

                if (($definition['type'] ?? '') === 'boolean') {
                    $allowed['rereg_detail.'.$definition['key']] = true;
                }
            }
        }

        $withoutTokens = preg_replace_callback('/\{\{(.*?)\}\}/s', function (array $match) use ($allowed, $errorKey): string {
            $token = trim($match[1]);

            if (! isset($allowed[$token])) {
                throw ValidationException::withMessages([
                    $errorKey => 'Variabel template tidak dikenal: '.$token.'. Gunakan variabel yang tersedia.',
                ]);
            }

            return '';
        }, $content);

        if (str_contains((string) $withoutTokens, '{{') || str_contains((string) $withoutTokens, '}}')) {
            throw ValidationException::withMessages([$errorKey => 'Penulisan variabel template belum lengkap. Gunakan {{ nama_variabel }}.']);
        }

        $safe = $this->sanitizer->sanitizeHtml(mb_encode_numericentity($content, [0x80, 0x10FFFF, 0, 0x1FFFFF], 'UTF-8'));

        if (trim(html_entity_decode(strip_tags($safe), ENT_QUOTES | ENT_HTML5, 'UTF-8')) === '') {
            throw ValidationException::withMessages([$errorKey => 'Isi template dokumen tidak boleh kosong.']);
        }

        return $safe;
    }

    public function renderHtml(ReRegistrationItem $item): string
    {
        $registration = $item->registration;
        $registration->loadMissing(['unit', 'configuration', 'reRegistrationConfiguration', 'parentInfo', 'opening.studyProgram', 'pathway']);
        $registration->load('reRegistrationItems');
        $definition = $item->definitionData();

        if (($definition['template_mode'] ?? 'none') !== 'dynamic') {
            throw ValidationException::withMessages(['document' => 'Persyaratan ini tidak menggunakan dokumen dinamis.']);
        }

        $requirements = $registration->reRegistrationItems
            ->map(fn (ReRegistrationItem $requirement): array => $requirement->definitionData())
            ->all();
        $content = $this->validateTemplate(
            (string) ($definition['template_content'] ?? ''),
            $this->customDefinitions($registration),
            $requirements,
        );
        $tokens = $this->tokens($registration, $item);

        $rendered = (string) preg_replace_callback('/\{\{\s*(.*?)\s*\}\}/s', function (array $match) use ($tokens): string {
            return nl2br(e($tokens[trim($match[1])] ?? '—'), false);
        }, $content);

        if (mb_strlen($rendered) > 200000) {
            throw ValidationException::withMessages(['document' => 'Dokumen terlalu panjang. Kurangi pengulangan variabel dalam template.']);
        }

        return $rendered;
    }

    public function pdf(ReRegistrationItem $item): string
    {
        $definition = $item->definitionData();
        $title = trim((string) ($definition['document_title'] ?? '')) ?: $item->label;

        return $this->renderer->render($title, $this->renderHtml($item));
    }

    public function requiresUploadBinding(ReRegistrationItem $item): bool
    {
        $definition = $item->definitionData();

        return ($definition['template_mode'] ?? 'none') === 'dynamic'
            && in_array($item->type, ['file', 'document'], true)
            && ($definition['upload_mode'] ?? 'none') !== 'none';
    }

    /**
     * Track the exact PDF served to the applicant. Staff previews never change
     * the applicant's downloaded revision. Use the same lock order as submit.
     */
    public function downloadForApplicant(ReRegistrationItem $item, User $owner): string
    {
        return DB::transaction(function () use ($item, $owner): string {
            $registration = Registration::query()->lockForUpdate()->findOrFail($item->registration_id);
            abort_unless($owner->is_active && $owner->isUser() && (int) $registration->user_id === (int) $owner->id, 403);
            abort_unless($registration->isOperational()
                && in_array($registration->current_stage, ['re_registration', 'enrollment', 'completed'], true), 403);
            $locked = $registration->reRegistrationItems()->whereKey($item->id)->lockForUpdate()->firstOrFail();
            $locked->setRelation('registration', $registration);
            if ($registration->current_stage !== 're_registration' || $locked->isAnswerLocked()
                || ! $this->requiresUploadBinding($locked)) {
                return $this->contents($locked);
            }

            // Keep the source date reproducible when the final copy is frozen.
            $locked->source_downloaded_at ??= $locked->generated_at ?? now();
            $bytes = $this->pdf($locked);
            $locked->downloaded_source_sha256 = hash('sha256', $bytes);
            $locked->save();

            return $bytes;
        }, 5);
    }

    /**
     * Called under the registration lock after all answers are persisted.
     * A previously uploaded file cannot be rebound to a different PDF just
     * by reusing its path or bytes. Drafts may be saved while awaiting a new
     * upload; final submission may not proceed with an unbound file.
     */
    public function syncUploadedSource(ReRegistrationItem $item, bool $final): void
    {
        if (! $this->requiresUploadBinding($item) || ! $item->file_path) {
            return;
        }

        $source = hash('sha256', $this->pdf($item));
        $file = $this->uploadedFileDigest($item);
        $history = $item->upload_source_history ?? [];
        if ($item->uploaded_file_sha256 && ! array_key_exists($item->uploaded_file_sha256, $history)) {
            $history[$item->uploaded_file_sha256] = $item->uploaded_source_sha256;
        }
        $knownFile = array_key_exists($file, $history);
        $downloadMatches = $item->source_downloaded_at
            && hash_equals((string) $item->downloaded_source_sha256, $source);
        $valid = $downloadMatches && (! $knownFile || hash_equals((string) $history[$file], $source));

        if ($final && ! $valid) {
            throw ValidationException::withMessages([
                'data.'.$item->requirement_key => 'Dokumen sumber berubah atau belum diunduh. Simpan draft, unduh PDF terbaru, lalu unggah kembali dokumen yang sesuai. Jangan memakai file lama.',
            ]);
        }

        if (! $knownFile) {
            if (count($history) >= 256) {
                throw ValidationException::withMessages([
                    'data.'.$item->requirement_key => 'Batas riwayat versi unggahan tercapai. Hubungi petugas.',
                ]);
            }
            $history[$file] = $valid ? $source : null;
        }

        $item->update([
            'uploaded_file_sha256' => $file,
            'uploaded_source_sha256' => $valid ? $source : null,
            'upload_source_history' => $history,
        ]);
    }

    public function assertUploadedSource(ReRegistrationItem $item): void
    {
        if (! $this->requiresUploadBinding($item) || ! $item->file_path) {
            return;
        }

        if (! $item->generated_sha256 || ! $item->source_downloaded_at
            || ! hash_equals((string) $item->generated_sha256, (string) $item->uploaded_source_sha256)
            || ! hash_equals((string) $item->uploaded_file_sha256, $this->uploadedFileDigest($item))) {
            throw ValidationException::withMessages([
                're_registration' => 'Unggahan tidak terikat pada PDF final atau isi file telah berubah. Tolak persyaratan dan minta unggahan terbaru.',
            ]);
        }
    }

    private function uploadedFileDigest(ReRegistrationItem $item): string
    {
        $path = (string) $item->file_path;
        $disk = $this->storage->privateDisk();
        if (! str_starts_with($path, 're-registration/'.$item->registration_id.'/')
            || str_contains($path, '\\') || in_array('..', explode('/', $path), true)
            || in_array('.', explode('/', $path), true) || ! $disk->exists($path)) {
            throw ValidationException::withMessages([
                'data.'.$item->requirement_key => 'Berkas daftar ulang tidak ditemukan atau tidak valid.',
            ]);
        }

        return hash('sha256', $disk->get($path));
    }

    /**
     * Called with the registration locked, after all submitted answers have been saved.
     */
    public function freeze(ReRegistrationItem $item): void
    {
        if (($item->definitionData()['template_mode'] ?? 'none') !== 'dynamic') {
            return;
        }

        if ($item->generated_path) {
            $this->contents($item);

            return;
        }

        $bytes = $this->pdf($item);
        $hash = hash('sha256', $bytes);
        $path = 're-registration-generated/'.$item->registration_id.'/'.$item->uuid.'/'.$hash.'.pdf';

        if (! $this->storage->privateDisk()->put($path, $bytes)) {
            throw ValidationException::withMessages(['document' => 'Dokumen tidak dapat disimpan. Silakan coba kembali.']);
        }

        $item->update([
            'generated_path' => $path,
            'generated_sha256' => $hash,
            'generated_at' => $item->source_downloaded_at ?? now(),
        ]);
    }

    public function contents(ReRegistrationItem $item): string
    {
        if (! $item->generated_path) {
            return $this->pdf($item);
        }

        $prefix = 're-registration-generated/'.$item->registration_id.'/'.$item->uuid.'/';
        $hash = (string) $item->generated_sha256;
        $disk = $this->storage->privateDisk();

        if (! preg_match('/^[a-f0-9]{64}$/', $hash)
            || $item->generated_path !== $prefix.$hash.'.pdf'
            || ! $disk->exists($item->generated_path)) {
            throw $this->integrityException();
        }

        $bytes = $disk->get($item->generated_path);

        if (! hash_equals($hash, hash('sha256', $bytes))) {
            throw $this->integrityException();
        }

        return $bytes;
    }

    public function assertReadyForApproval(ReRegistrationItem $item): void
    {
        if (($item->definitionData()['template_mode'] ?? 'none') !== 'dynamic') {
            return;
        }

        $sources = $item->registration->reRegistrationItems()->get()->keyBy('requirement_key');

        foreach ($this->referencedRequirementKeys($item) as $key) {
            $source = $sources->get($key);

            if ($source && ($source->is_required || $source->hasAnswer()) && $source->status !== 'verified') {
                throw ValidationException::withMessages([
                    're_registration' => 'Verifikasi '.$source->label.' terlebih dahulu sebelum menyetujui dokumen ini.',
                ]);
            }
        }

        if (! $item->generated_path) {
            throw ValidationException::withMessages([
                're_registration' => 'Dokumen harus dibuat saat pendaftar mengirim daftar ulang sebelum dapat diverifikasi.',
            ]);
        }

        $this->contents($item);
        $this->assertUploadedSource($item);

        if (! hash_equals((string) $item->generated_sha256, hash('sha256', $this->pdf($item)))) {
            throw ValidationException::withMessages([
                're_registration' => 'Isi dokumen berbeda dari jawaban terbaru. Tolak dokumen dan minta pendaftar mengirim ulang.',
            ]);
        }
    }

    /**
     * @return list<string>
     */
    public function referencedRequirementKeys(ReRegistrationItem $item): array
    {
        preg_match_all('/\{\{\s*rereg(?:_detail)?\.([a-z][a-z0-9_]*)\s*\}\}/', (string) ($item->definitionData()['template_content'] ?? ''), $matches);

        return array_values(array_unique($matches[1]));
    }

    public function filename(ReRegistrationItem $item, string $extension = 'pdf'): string
    {
        $definition = $item->definitionData();
        $title = trim((string) ($definition['document_title'] ?? '')) ?: $item->label;

        return (Str::slug($title) ?: 'dokumen-daftar-ulang').'.'.$extension;
    }

    /**
     * @param  array<string, mixed>  $definition
     */
    private function isValueField(array $definition): bool
    {
        return is_string($definition['key'] ?? null)
            && preg_match('/^[a-z][a-z0-9_]*$/', $definition['key'])
            && (bool) ($definition['active'] ?? true)
            && ! in_array($definition['type'] ?? '', ['file', 'document', 'placeholder'], true);
    }

    /**
     * @return array<string, string>
     */
    private function tokens(Registration $registration, ReRegistrationItem $document): array
    {
        $tokens = [
            'registration.full_name' => (string) $registration->full_name,
            'registration.registration_number' => (string) ($registration->registration_number ?? '—'),
            'registration.nik' => (string) $registration->nik,
            'registration.birth_place' => (string) $registration->birth_place,
            'registration.birth_date' => $registration->birth_date?->format('d/m/Y') ?? '—',
            'registration.address' => (string) $registration->home_address,
            'unit.name' => (string) $registration->unit?->name,
            'opening.study_program' => $registration->opening?->studyProgram?->name ?? '—',
            'opening.study_program_code' => $registration->opening?->studyProgram?->code ?? '—',
            'opening.academic_year' => $registration->opening?->academic_year ?? '—',
            'opening.wave' => $registration->opening?->wave ?? '—',
            'registration.pathway' => $registration->pathway?->name ?? '—',
            'date' => ($document->generated_at ?? $document->source_downloaded_at ?? now())->timezone(config('app.timezone'))->format('d/m/Y'),
        ];
        $originalDefinitions = collect($registration->configuration?->fields ?? [])->keyBy('key');

        foreach ($this->customDefinitions($registration) as $definition) {
            if ($this->isValueField($definition)) {
                $key = $definition['key'];
                $originalDefinition = $originalDefinitions->get($key);

                if (is_array($originalDefinition) && ! $this->isValueField($originalDefinition)) {
                    $tokens['custom.'.$key] = '—';

                    continue;
                }

                $value = $registration->custom_answers[$key] ?? null;

                if (in_array($key, ConfiguredRegistrationForm::BUILTIN_FIELDS, true)) {
                    $value = Str::startsWith($key, ['father_', 'mother_'])
                        ? $registration->parentInfo?->getAttribute($key)
                        : $registration->getAttribute($key);

                    if (in_array($key, ConfiguredRegistrationForm::REGION_FIELDS, true)) {
                        $value = $registration->getAttribute(substr($key, 0, -5)) ?: $value;
                    }
                }

                $tokens['custom.'.$definition['key']] = $this->formatValue(
                    $value,
                    (string) ($definition['type'] ?? 'text'),
                );
            }
        }

        foreach ($registration->reRegistrationItems as $item) {
            $definition = $item->definitionData();

            if (! $this->isValueField($definition)) {
                continue;
            }

            $tokens['rereg.'.$item->requirement_key] = $this->formatValue($item->value['value'] ?? null, $item->type);
            $tokens['rereg_detail.'.$item->requirement_key] = $this->formatValue($item->value['detail'] ?? null, 'text');
        }

        return $tokens;
    }

    /** @return list<array<string, mixed>> */
    private function customDefinitions(Registration $registration): array
    {
        return collect(array_merge(
            $registration->reRegistrationConfiguration?->fields ?? [],
            $registration->configuration?->fields ?? [],
        ))->filter(fn (array $definition): bool => $this->isValueField($definition))
            ->keyBy('key')->values()->all();
    }

    private function formatValue(mixed $value, string $type): string
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format('d/m/Y');
        }

        if ($value === null || $value === '' || $value === []) {
            return '—';
        }

        if (in_array($type, ['boolean', 'checklist'], true)) {
            return in_array($value, [true, 1, '1'], true) ? 'Ya' : 'Tidak';
        }

        if (is_array($value)) {
            return implode(', ', array_map(static fn (mixed $option): string => is_scalar($option) ? (string) $option : '', $value));
        }

        if ($type === 'date' && is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);

            if ($date && $date->format('Y-m-d') === $value) {
                return $date->format('d/m/Y');
            }
        }

        return is_scalar($value) ? (string) $value : '—';
    }

    private function integrityException(): ValidationException
    {
        return ValidationException::withMessages([
            'document' => 'Dokumen tersimpan tidak lolos pemeriksaan integritas. Hubungi petugas.',
        ]);
    }
}
